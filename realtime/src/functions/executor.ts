import { randomUUID } from 'node:crypto';
import { Worker } from 'node:worker_threads';
import type {
    JsFunctionExecutorStats,
    JsFunctionResumePayload,
    JsFunctionRpcCall,
    JsFunctionStartPayload,
    JsFunctionStepResponse,
    RealtimeServerConfig,
} from '../types.js';
import { validateAndTransformJsFunction } from './validator.js';

interface WorkerMessageRpcBatch {
    type: 'rpc_batch';
    calls: JsFunctionRpcCall[];
}

interface WorkerMessageCompleted {
    type: 'completed';
    status: number;
    data: unknown;
    stdout: string | null;
    error: string | null;
}

type WorkerMessage = WorkerMessageRpcBatch | WorkerMessageCompleted;

interface ActiveSession {
    id: string;
    worker: Worker;
    startedAt: number;
    timeoutMs: number;
    timer: ReturnType<typeof setTimeout>;
    resolvePending: ((step: JsFunctionStepResponse) => void) | null;
    finished: boolean;
}

export class TooManyConcurrentFunctionsError extends Error {
    constructor(message: string) {
        super(message);
        this.name = 'TooManyConcurrentFunctionsError';
    }
}

export class JsFunctionsDisabledError extends Error {
    constructor(message: string) {
        super(message);
        this.name = 'JsFunctionsDisabledError';
    }
}

export class JsFunctionExecutor {
    private readonly enabled: boolean;
    private readonly maxConcurrent: number;
    private readonly defaultTimeoutMs: number;
    private readonly maxMemoryMb: number;
    private readonly maxCodeBytes: number;
    private readonly workerScriptUrl: URL;

    private readonly sessions = new Map<string, ActiveSession>();
    private totalInvocations = 0;
    private totalErrors = 0;
    private totalTimeouts = 0;

    constructor(config: RealtimeServerConfig) {
        this.enabled = config.jsFunctionsEnabled ?? true;
        this.maxConcurrent = Math.max(1, config.jsFunctionsMaxConcurrent ?? 8);
        this.defaultTimeoutMs = Math.max(
            250,
            Math.min(30_000, config.jsFunctionsDefaultTimeoutMs ?? 5000),
        );
        this.maxMemoryMb = Math.max(16, Math.min(512, config.jsFunctionsMaxMemoryMb ?? 64));
        this.maxCodeBytes = Math.max(1024, config.jsFunctionsMaxCodeBytes ?? 131_072);
        this.workerScriptUrl = new URL('./worker-script.js', import.meta.url);
    }

    getStats(): JsFunctionExecutorStats {
        return {
            enabled: this.enabled,
            active_sessions: this.sessions.size,
            max_concurrent: this.maxConcurrent,
            total_invocations: this.totalInvocations,
            total_errors: this.totalErrors,
            total_timeouts: this.totalTimeouts,
        };
    }

    async start(payload: JsFunctionStartPayload): Promise<JsFunctionStepResponse> {
        if (!this.enabled) {
            throw new JsFunctionsDisabledError(
                'JavaScript Web Functions execution is disabled on this Node.js runner.',
            );
        }

        const startedAt = Date.now();
        this.totalInvocations++;

        const validation = validateAndTransformJsFunction(payload.code, this.maxCodeBytes);
        if (!validation.ok || !validation.transformedCode) {
            this.totalErrors++;
            return {
                state: 'completed',
                status: 500,
                data: null,
                stdout: null,
                error: validation.error ?? 'Invalid JavaScript function code.',
                duration_ms: Math.max(0, Date.now() - startedAt),
            };
        }

        if (this.sessions.size >= this.maxConcurrent) {
            throw new TooManyConcurrentFunctionsError(
                `Maximum concurrent JavaScript function executions reached (${this.maxConcurrent}).`,
            );
        }

        const requestedTimeout =
            typeof payload.timeout_ms === 'number' && Number.isFinite(payload.timeout_ms)
                ? payload.timeout_ms
                : this.defaultTimeoutMs;
        const timeoutMs = Math.max(250, Math.min(30_000, Math.trunc(requestedTimeout)));

        const sessionId = randomUUID();
        const worker = new Worker(this.workerScriptUrl, {
            workerData: {
                transformedCode: validation.transformedCode,
                event: payload.event ?? {},
                env: payload.env ?? {},
                auth: payload.auth ?? null,
                timeoutMs,
            },
            env: {},
            resourceLimits: {
                maxOldGenerationSizeMb: this.maxMemoryMb,
                maxYoungGenerationSizeMb: Math.max(16, Math.floor(this.maxMemoryMb / 4)),
                stackSizeMb: 4,
            },
        });

        const session: ActiveSession = {
            id: sessionId,
            worker,
            startedAt,
            timeoutMs,
            timer: setTimeout(() => {
                this.handleTimeout(session);
            }, timeoutMs),
            resolvePending: null,
            finished: false,
        };

        this.sessions.set(sessionId, session);

        worker.on('message', (msg: WorkerMessage) => {
            if (session.finished) {
                return;
            }

            if (msg.type === 'rpc_batch') {
                const resolver = session.resolvePending;
                session.resolvePending = null;
                if (resolver) {
                    resolver({
                        state: 'rpc_batch',
                        session_id: session.id,
                        calls: msg.calls,
                    });
                }
                return;
            }

            if (msg.type === 'completed') {
                if (msg.error !== null) {
                    this.totalErrors++;
                }
                this.finishSession(session, {
                    state: 'completed',
                    status: msg.status,
                    data: msg.data,
                    stdout: msg.stdout,
                    error: msg.error,
                    duration_ms: Math.max(0, Date.now() - session.startedAt),
                });
            }
        });

        worker.on('error', (err) => {
            if (session.finished) {
                return;
            }
            this.totalErrors++;
            this.finishSession(session, {
                state: 'completed',
                status: 500,
                data: null,
                stdout: null,
                error: err instanceof Error ? err.message : String(err),
                duration_ms: Math.max(0, Date.now() - session.startedAt),
            });
        });

        worker.on('exit', (code) => {
            if (session.finished) {
                return;
            }
            this.totalErrors++;
            this.finishSession(session, {
                state: 'completed',
                status: 500,
                data: null,
                stdout: null,
                error:
                    code !== 0
                        ? `Le worker JavaScript s'est arrêté de manière inattendue (code ${code}).`
                        : 'Le worker JavaScript s\'est terminé sans retourner de réponse.',
                duration_ms: Math.max(0, Date.now() - session.startedAt),
            });
        });

        return new Promise<JsFunctionStepResponse>((resolve) => {
            session.resolvePending = resolve;
        });
    }

    async resume(payload: JsFunctionResumePayload): Promise<JsFunctionStepResponse | null> {
        const session = this.sessions.get(payload.session_id);
        if (!session || session.finished) {
            return null;
        }

        return new Promise<JsFunctionStepResponse>((resolve) => {
            session.resolvePending = resolve;
            session.worker.postMessage({
                type: 'rpc_results',
                results: payload.results,
            });
        });
    }

    async close(): Promise<void> {
        const sessions = Array.from(this.sessions.values());
        this.sessions.clear();

        await Promise.all(
            sessions.map(async (session) => {
                session.finished = true;
                clearTimeout(session.timer);
                const resolver = session.resolvePending;
                session.resolvePending = null;
                if (resolver) {
                    resolver({
                        state: 'completed',
                        status: 503,
                        data: null,
                        stdout: null,
                        error: 'Le serveur Node.js redémarre ou s\'est arrêté.',
                        duration_ms: Math.max(0, Date.now() - session.startedAt),
                    });
                }
                try {
                    await session.worker.terminate();
                } catch {
                    // Ignore termination errors during shutdown
                }
            }),
        );
    }

    private handleTimeout(session: ActiveSession): void {
        if (session.finished) {
            return;
        }
        this.totalTimeouts++;
        this.totalErrors++;
        this.finishSession(session, {
            state: 'completed',
            status: 504,
            data: null,
            stdout: null,
            error: `Timeout : la fonction JavaScript a dépassé la limite d'exécution (${session.timeoutMs} ms).`,
            duration_ms: Math.max(0, Date.now() - session.startedAt),
        });
    }

    private finishSession(session: ActiveSession, step: JsFunctionStepResponse): void {
        if (session.finished) {
            return;
        }

        session.finished = true;
        clearTimeout(session.timer);
        this.sessions.delete(session.id);

        const resolver = session.resolvePending;
        session.resolvePending = null;

        void session.worker.terminate().catch(() => {
            // Ignore cleanup errors
        });

        if (resolver) {
            resolver(step);
        }
    }
}
