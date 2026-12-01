export type ChannelKind = 'db' | 'presence' | 'broadcast' | 'push';

export type FilterOperator =
    | '='
    | '=='
    | '!='
    | '<>'
    | '>'
    | '>='
    | '<'
    | '<='
    | 'contains'
    | 'like'
    | 'in';

export interface SubscriptionFilter {
    field: string;
    operator: FilterOperator;
    value: unknown;
}

export interface TokenUserClaim {
    id: string;
    email: string;
    name: string | null;
}

export interface RealtimeTokenClaims {
    iss: string;
    iat: number;
    exp: number;
    app_id: string;
    role: 'public' | 'secret';
    user: TokenUserClaim | null;
    perms: {
        db: boolean;
        presence: boolean;
        broadcast: boolean;
        push?: boolean;
        push_device_token?: string | null;
        allowed_collections: string[];
        denied_collections?: string[];
    };
    limits: {
        max_connections: number;
        max_payload_bytes: number;
    };
    origins: string[];
}

export interface ParsedChannel {
    raw: string;
    kind: ChannelKind;
    topic: string;
    recordId: string | null;
    internalKey: string;
}

export interface PresenceMember {
    key: string;
    connection_id: string;
    user: TokenUserClaim | null;
    state: Record<string, unknown>;
    joined_at: string;
}

export interface InternalDbPublishPayload {
    kind: 'db';
    app_id: string;
    event: 'record.created' | 'record.updated' | 'record.deleted' | 'collection.deleted';
    collection: string;
    record_id: string | null;
    record: Record<string, unknown> | null;
    timestamp: string;
}

export interface InternalBroadcastPublishPayload {
    kind: 'broadcast';
    app_id: string;
    channel: string;
    event: string;
    payload: Record<string, unknown>;
    sender: {
        connection_id: string;
        user_id: string | null;
    };
    timestamp: string;
}

export type InternalPublishPayload =
    | InternalDbPublishPayload
    | InternalBroadcastPublishPayload;

export interface WebPushSubscriptionInput {
    endpoint: string;
    keys: {
        p256dh: string;
        auth: string;
    };
}

export interface VapidCredentialsInput {
    subject: string;
    public_key: string;
    private_key: string;
}

export interface InternalPushDeliveryItem {
    message_id: string;
    seq: number;
    device_token: string;
    platform: 'web' | 'ws' | 'sse' | 'android' | 'desktop' | 'unifiedpush' | string;
    subscription: WebPushSubscriptionInput | null;
    notification: {
        title: string | null;
        body: string | null;
        icon: string | null;
        click_action: string | null;
    };
    data: Record<string, unknown>;
    priority: 'normal' | 'high';
    ttl: number;
    timestamp: string;
}

export interface InternalPushDeliverPayload {
    app_id: string;
    vapid: VapidCredentialsInput | null;
    items: InternalPushDeliveryItem[];
}

export interface InternalPushDeliverResult {
    ok: boolean;
    delivered_live_ids: string[];
    webpush_sent_ids: string[];
    offline_ids: string[];
    gone_tokens: string[];
    failed: Record<string, string>;
}

export interface ClientMessage {
    type:
        | 'subscribe'
        | 'unsubscribe'
        | 'broadcast'
        | 'presence.track'
        | 'presence.untrack'
        | 'ping';
    channel?: string;
    record_id?: string | null;
    filters?: SubscriptionFilter[];
    state?: Record<string, unknown>;
    event?: string;
    payload?: unknown;
    self?: boolean;
}

export interface JsFunctionAuthSnapshot {
    id: string;
    email?: string | null;
    name?: string | null;
    [key: string]: unknown;
}

export interface JsFunctionStartPayload {
    code: string;
    event: Record<string, unknown>;
    env: Record<string, string>;
    auth: JsFunctionAuthSnapshot | null;
    timeout_ms?: number;
}

export type JsFunctionRpcService =
    | 'auth'
    | 'database'
    | 'storage'
    | 'mail'
    | 'http'
    | 'realtime'
    | 'push';

export interface JsFunctionRpcCall {
    call_id: string;
    service: JsFunctionRpcService;
    method: string;
    args: Record<string, unknown>;
}

export interface JsFunctionRpcResult {
    call_id: string;
    ok: boolean;
    data?: unknown;
    error?: string | null;
}

export interface JsFunctionResumePayload {
    session_id: string;
    results: JsFunctionRpcResult[];
}

export type JsFunctionStepResponse =
    | {
          state: 'rpc_batch';
          session_id: string;
          calls: JsFunctionRpcCall[];
      }
    | {
          state: 'completed';
          status: number;
          data: unknown;
          stdout: string | null;
          error: string | null;
          duration_ms: number;
      };

export interface JsFunctionExecutorStats {
    enabled: boolean;
    active_sessions: number;
    max_concurrent: number;
    total_invocations: number;
    total_errors: number;
    total_timeouts: number;
}

export interface RealtimeServerConfig {
    port: number;
    host: string;
    secret: string;
    heartbeatIntervalMs: number;
    sseKeepaliveIntervalMs: number;
    maxChannelsPerConnection: number;
    maxMessagesPerSecond: number;
    internalTimestampToleranceSeconds: number;
    jsFunctionsEnabled?: boolean;
    jsFunctionsMaxConcurrent?: number;
    jsFunctionsDefaultTimeoutMs?: number;
    jsFunctionsMaxMemoryMb?: number;
    jsFunctionsMaxCodeBytes?: number;
}
