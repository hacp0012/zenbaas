/**
 * ============================================================================
 * ZENBASE SERVERLESS WEB FUNCTIONS — JAVASCRIPT / TYPESCRIPT DEFINITIONS
 * ============================================================================
 *
 * Placez ce fichier à la racine de votre éditeur (VS Code / Cursor / WebStorm)
 * pour bénéficier de l'autocomplétion complète sur `event` et `context`.
 *
 * Signature attendue d'une Web Function JavaScript (Node.js worker_threads) :
 *
 *   /**
 *    * @param {ZenbaseEvent} event
 *    * @param {ZenbaseContext} context
 *    *\/
 *   export default async function (event, context) {
 *       return {
 *           status: 200,
 *           data: { ok: true },
 *       };
 *   }
 */

export interface ZenbaseEvent<TPayload extends Record<string, unknown> = Record<string, unknown>> {
    payload: TPayload;
    headers: Record<string, string | string[]>;
    [key: string]: unknown;
}

export interface ZenbaseFunctionResponse<TData = unknown> {
    status: number;
    data: TData;
}

export interface ZenbaseTenantUserSnapshot {
    id: string;
    email: string;
    auth_method: string;
    created_at: string | null;
}

export interface ZenbaseForgotPasswordOptions {
    redirectUrl?: string | null;
    redirect_url?: string | null;
}

export interface ZenbaseForgotPasswordResult {
    sent: boolean;
    expires_in_minutes: number;
}

export interface ZenbaseGeneratePasswordResetResult {
    generated: boolean;
    email: string;
    code: string | null;
    token: string | null;
    reset_url: string | null;
    expires_at: string | null;
    expires_in_minutes: number;
}

export interface ZenbaseVerifyPasswordResetParams {
    email?: string | null;
    code?: string | null;
    token?: string | null;
}

export interface ZenbaseVerifyPasswordResetResult {
    valid: boolean;
    email: string;
    expires_at: string | null;
}

export interface ZenbaseResetPasswordParams {
    email?: string | null;
    code?: string | null;
    token?: string | null;
    newPassword?: string;
    new_password?: string;
    signIn?: boolean;
    sign_in?: boolean;
}

export interface ZenbaseResetPasswordResult {
    reset: boolean;
    user: ZenbaseTenantUserSnapshot;
    token: string | null;
}

export interface ZenbaseAuthContext {
    /** Synchrone (0 RPC) — vérifie si l'appelant porte un jeton utilisateur valide. */
    check(): boolean;
    /** Synchrone (0 RPC) — retourne le profil de l'utilisateur authentifié ou null. */
    user(): ZenbaseTenantUserSnapshot | null;
    /** Synchrone (0 RPC) — retourne l'UUID de l'utilisateur authentifié ou null. */
    id(): string | null;
    /** Synchrone (0 RPC) — retourne l'e-mail de l'utilisateur authentifié ou null. */
    email(): string | null;
    /** Asynchrone (RPC) — envoie l'e-mail Zenbase standard de réinitialisation (code 6 chiffres + lien optionnel validé CORS). Réponse neutre anti-énumération. */
    forgotPassword(
        email: string,
        options?: ZenbaseForgotPasswordOptions | string | null,
    ): Promise<ZenbaseForgotPasswordResult>;
    /** Asynchrone (RPC) — génère code 6 chiffres + token + reset_url SANS envoyer l'e-mail par défaut, pour envoyer un template personnalisé via `context.mail` ou SMS/WhatsApp via `context.http`. */
    generatePasswordReset(
        email: string,
        options?: ZenbaseForgotPasswordOptions | string | null,
    ): Promise<ZenbaseGeneratePasswordResetResult>;
    /** Asynchrone (RPC) — pré-valide un code 6 chiffres ou un token de réinitialisation sans le consommer. */
    verifyPasswordReset(
        params: ZenbaseVerifyPasswordResetParams,
    ): Promise<ZenbaseVerifyPasswordResetResult>;
    /** Asynchrone (RPC) — consomme le code ou token, met à jour le mot de passe, révoque l'ancienne session et émet un nouveau jeton si `signIn !== false`. */
    resetPassword(params: ZenbaseResetPasswordParams): Promise<ZenbaseResetPasswordResult>;
}

export type ZenbaseQueryOperator =
    | '='
    | '=='
    | '!='
    | '<>'
    | '>'
    | '>='
    | '<'
    | '<='
    | 'like'
    | 'contains'
    | 'in';

export interface ZenbaseCollectionQueryBuilder<TRecord extends Record<string, unknown> = Record<string, unknown>> {
    where(field: string, value: unknown): ZenbaseCollectionQueryBuilder<TRecord>;
    where(
        field: string,
        operator: ZenbaseQueryOperator,
        value: unknown,
    ): ZenbaseCollectionQueryBuilder<TRecord>;
    orderBy(field: string, direction?: 'asc' | 'desc'): ZenbaseCollectionQueryBuilder<TRecord>;
    limit(count: number): ZenbaseCollectionQueryBuilder<TRecord>;
    offset(count: number): ZenbaseCollectionQueryBuilder<TRecord>;
    get(): Promise<TRecord[]>;
    select(): Promise<TRecord[]>;
    find(id: string): Promise<TRecord | null>;
    create(data: Record<string, unknown>): Promise<TRecord>;
    update(id: string, data: Record<string, unknown>): Promise<TRecord | null>;
    delete(id: string): Promise<boolean>;
}

export interface ZenbaseDatabaseContext {
    collection<TRecord extends Record<string, unknown> = Record<string, unknown>>(
        name: string,
    ): ZenbaseCollectionQueryBuilder<TRecord>;
    listCollections(): Promise<
        Array<{
            name: string;
            count: number;
            schema: Record<string, unknown> | null;
            rules: Record<string, string> | null;
            created_at: string | null;
        }>
    >;
}

export interface ZenbaseUploadedFile {
    id: string;
    url: string;
    path: string;
    original_name: string;
    size: number;
}

export interface ZenbaseImageTransformOptions {
    width?: number;
    height?: number;
    scale?: number;
    dpr?: number;
    fit?: 'inside' | 'cover' | 'contain' | 'fill';
    quality?: number;
    format?: 'auto' | 'webp' | 'jpeg' | 'png' | 'original';
    download?: boolean;
}

export interface ZenbaseStorageContext {
    upload(path: string, contents: string, mimeType?: string): Promise<ZenbaseUploadedFile>;
    put(path: string, contents: string, mimeType?: string): Promise<ZenbaseUploadedFile>;
    list(folder?: string | null): Promise<Array<Record<string, unknown>>>;
    delete(fileIdOrPath: string): Promise<boolean>;
    /** Construit une URL d'image optimisée/redimensionnée/recadrée côté serveur Zenbase. */
    getImageUrl(fileIdOrPath: string, options?: ZenbaseImageTransformOptions): Promise<string>;
}

export interface ZenbaseMailOptions {
    to: string | string[];
    subject: string;
    html?: string | null;
    text?: string | null;
    cc?: string | string[] | null;
    bcc?: string | string[] | null;
    reply_to?: string | null;
    from_name?: string | null;
}

export interface ZenbaseMailResult {
    sent: boolean;
    queued: boolean;
    to: string[];
    cc: string[];
    bcc: string[];
    subject: string;
}

export interface ZenbaseMailContext {
    send(options: ZenbaseMailOptions): Promise<ZenbaseMailResult>;
    queue(options: ZenbaseMailOptions): Promise<ZenbaseMailResult>;
}

export interface ZenbaseHttpResponse {
    status: number;
    ok: boolean;
    body: string;
    json: unknown;
    headers: Record<string, string[]>;
}

export interface ZenbaseHttpContext {
    withHeaders(headers: Record<string, string | number>): ZenbaseHttpContext;
    withToken(token: string, type?: string): ZenbaseHttpContext;
    timeout(seconds: number): ZenbaseHttpContext;
    get(
        url: string,
        query?: Record<string, unknown>,
        headers?: Record<string, string | number>,
    ): Promise<ZenbaseHttpResponse>;
    post(
        url: string,
        data?: Record<string, unknown>,
        headers?: Record<string, string | number>,
    ): Promise<ZenbaseHttpResponse>;
    put(
        url: string,
        data?: Record<string, unknown>,
        headers?: Record<string, string | number>,
    ): Promise<ZenbaseHttpResponse>;
    patch(
        url: string,
        data?: Record<string, unknown>,
        headers?: Record<string, string | number>,
    ): Promise<ZenbaseHttpResponse>;
    delete(
        url: string,
        data?: Record<string, unknown>,
        headers?: Record<string, string | number>,
    ): Promise<ZenbaseHttpResponse>;
    request(
        method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE' | 'HEAD',
        url: string,
        options?: {
            query?: Record<string, unknown>;
            json?: Record<string, unknown>;
            body?: string;
            headers?: Record<string, string | number>;
            timeout?: number;
        },
    ): Promise<ZenbaseHttpResponse>;
}

export interface ZenbaseRealtimeContext {
    broadcast(channel: string, event: string, payload?: Record<string, unknown>): Promise<boolean>;
}

export interface ZenbasePushSendOptions {
    to: {
        token?: string;
        tokens?: string[];
        topic?: string;
        user_id?: string;
        broadcast?: boolean;
    };
    notification: {
        title: string;
        body: string;
        icon?: string;
        click_action?: string;
    };
    data?: Record<string, unknown>;
    priority?: 'normal' | 'high';
    ttl?: number;
}

export interface ZenbasePushContext {
    send(options: ZenbasePushSendOptions): Promise<Record<string, unknown>>;
    sendToToken(
        token: string,
        title: string,
        body: string,
        data?: Record<string, unknown>,
    ): Promise<Record<string, unknown>>;
    sendToTopic(
        topic: string,
        title: string,
        body: string,
        data?: Record<string, unknown>,
    ): Promise<Record<string, unknown>>;
    sendToUser(
        userId: string,
        title: string,
        body: string,
        data?: Record<string, unknown>,
    ): Promise<Record<string, unknown>>;
}

export interface ZenbaseContext {
    readonly env: Readonly<Record<string, string>>;
    readonly auth: ZenbaseAuthContext;
    readonly database: ZenbaseDatabaseContext;
    readonly storage: ZenbaseStorageContext;
    readonly mail: ZenbaseMailContext;
    readonly http: ZenbaseHttpContext;
    readonly realtime: ZenbaseRealtimeContext;
    readonly push: ZenbasePushContext;
}

export type ZenbaseWebFunctionHandler<
    TPayload extends Record<string, unknown> = Record<string, unknown>,
    TResult = unknown,
> = (
    event: ZenbaseEvent<TPayload>,
    context: ZenbaseContext,
) => Promise<ZenbaseFunctionResponse<TResult> | TResult> | ZenbaseFunctionResponse<TResult> | TResult;
