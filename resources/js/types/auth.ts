export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    is_admin?: boolean;
    is_suspended?: boolean;
    max_apps?: number;
    max_storage_mb?: number | null;
    max_connections_per_app?: number;
    max_functions_per_app?: number | null;
    used_storage_bytes?: number;
    expires_at?: string | null;
    apps_count?: number;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};

export type ZenbaseCorsOrigin = {
    id: number;
    app_id: string;
    origin: string;
    created_at: string;
};

export type ZenbaseFile = {
    id: string;
    app_id: string;
    disk: string;
    folder: string;
    path: string;
    original_name: string;
    size: number;
    mime_type: string;
    url: string;
    created_at: string;
};

export type ZenbaseFunctionLog = {
    timestamp: string;
    status: number;
    duration_ms: number;
    output: string | null;
    error: string | null;
};

export type ZenbaseFunctionRuntime = 'php' | 'js';

export type ZenbaseFunction = {
    id: string;
    app_id: string;
    name: string;
    runtime?: ZenbaseFunctionRuntime;
    description: string | null;
    code: string;
    env_variables: Record<string, string> | null;
    logs: ZenbaseFunctionLog[] | null;
    is_active: boolean;
    created_at: string;
    updated_at?: string | null;
};

export type ZenbaseMcpSettings = {
    enabled: boolean;
    read_only: boolean;
    allow_functions: boolean;
    allow_auth_management: boolean;
    allow_storage_write: boolean;
    allow_realtime_push: boolean;
};

export type ZenbaseRealtimeSettings = {
    enabled: boolean;
    allow_db_events: boolean;
    allow_presence: boolean;
    allow_broadcast: boolean;
    require_auth: boolean;
    allowed_collections: string[];
    max_connections: number;
    max_payload_kb: number;
};

export type ZenbaseRealtimeStats = {
    ws_connections: number;
    sse_connections: number;
    total_connections: number;
    channels_count: number;
    presence_members_count: number;
    uptime_seconds: number;
};

export type ZenbaseRealtimeServerStatus = {
    configured: boolean;
    online: boolean;
    ws_url: string;
    sse_url: string;
    stats: ZenbaseRealtimeStats | null;
};

export type ZenbasePushSettings = {
    enabled: boolean;
    require_auth_to_register: boolean;
    allow_secret_key_send: boolean;
    allow_public_key_send: boolean;
    allow_web_push: boolean;
    allow_ws_push: boolean;
    allow_unifiedpush: boolean;
    default_ttl_seconds: number;
    max_devices: number;
    vapid_subject: string;
    vapid_public_key: string | null;
};

export type ZenbasePushDevice = {
    id: string;
    token: string;
    user_id: string | null;
    platform: string;
    device_name: string | null;
    topics: string[];
    last_seq_acked: number;
    last_seen_at: string | null;
    created_at: string | null;
};

export type ZenbasePushTopic = {
    topic: string;
    subscribers_count: number;
};

export type ZenbasePushMessageRecord = {
    id: string;
    seq: number;
    batch_id: string;
    device_token: string;
    notification: {
        title: string | null;
        body: string | null;
        icon: string | null;
        click_action: string | null;
    };
    data: Record<string, unknown>;
    priority: string;
    status: string;
    transport_used: string | null;
    error_message: string | null;
    expires_at: string | null;
    delivered_at: string | null;
    acked_at: string | null;
    created_at: string | null;
};

export type ZenbasePushOverview = {
    stats: {
        devices_count: number;
        topics_count: number;
        delivered_count: number;
        queued_count: number;
        failed_count: number;
    };
    devices: ZenbasePushDevice[];
    topics: ZenbasePushTopic[];
    recent_messages: ZenbasePushMessageRecord[];
};

export type ZenbaseRateLimitSettings = {
    enabled: boolean;
    key_by: 'app' | 'ip';
    api_per_minute: number;
    auth_per_minute: number;
    functions_per_minute: number;
    storage_per_minute: number;
    mcp_per_minute: number;
    function_mail_per_minute: number;
    function_mail_per_invocation: number;
    function_mail_max_recipients: number;
    function_http_per_invocation: number;
    function_http_timeout_seconds: number;
};

export type ZenbaseMcpToolInfo = {
    name: string;
    module: string;
    access: 'read' | 'write' | 'destructive';
    active: boolean;
    description: string;
};

export type ZenbaseMcpResourceInfo = {
    uri: string;
    mime_type: string;
    is_template: boolean;
    description: string;
    usage_example: string;
};

export type ZenbaseMcpPromptArgumentInfo = {
    name: string;
    required: boolean;
    description: string;
};

export type ZenbaseMcpPromptInfo = {
    name: string;
    description: string;
    use_case: string;
    arguments: ZenbaseMcpPromptArgumentInfo[];
};

export type ZenbaseMcpOAuthSession = {
    id: string;
    client_name: string;
    client_uri: string | null;
    scope: string;
    resource: string | null;
    created_at: string | null;
    last_used_at: string | null;
    access_expires_at: string;
    refresh_expires_at: string | null;
};

export type ZenbaseAgentSkillInfo = {
    slug: string;
    title: string;
    description: string;
    target_path: string;
    content: string;
};

export type ZenbaseApp = {
    id: string;
    name: string;
    description: string | null;
    public_key: string;
    secret_key?: string;
    push_key?: string | null;
    api_calls_count: number;
    collections_count?: number;
    tenant_users_count?: number;
    files_count?: number;
    functions_count?: number;
    cors_origins_count?: number;
    logs_count?: number;
    error_logs_count?: number;
    database_size_bytes: number;
    created_at: string | null;
    user?: {
        id: number;
        name: string;
        email: string;
        is_suspended: boolean;
    } | null;
    cors_origins?: ZenbaseCorsOrigin[];
    files?: ZenbaseFile[];
    functions?: ZenbaseFunction[];
    mcp_settings?: ZenbaseMcpSettings;
    realtime_settings?: ZenbaseRealtimeSettings;
    push_settings?: ZenbasePushSettings;
    rate_limits?: ZenbaseRateLimitSettings;
};

export type ZenbaseSchemaFieldType =
    | 'string'
    | 'number'
    | 'boolean'
    | 'object'
    | 'array'
    | 'blob';

export type ZenbaseSchemaField = {
    name: string;
    type: ZenbaseSchemaFieldType;
    required: boolean;
    default?: unknown;
    description?: string | null;
};

export type ZenbaseCollectionSchema = {
    strict: boolean;
    fields: ZenbaseSchemaField[];
};

export type ZenbaseCollectionRules = {
    preset: string;
    list: string;
    get: string;
    create: string;
    update: string;
    delete: string;
};

export type ZenbaseRulePreset = {
    key: string;
    label: string;
    description: string;
    rules: {
        list: string;
        get: string;
        create: string;
        update: string;
        delete: string;
    };
};

export type ZenbaseDatabaseSettings = {
    default_rules_policy: 'open' | 'deny';
};

export type ZenbaseCollectionInfo = {
    name: string;
    count: number;
    schema?: ZenbaseCollectionSchema | null;
    rules?: ZenbaseCollectionRules | null;
    created_at: string | null;
};

export type ZenbaseTenantUser = {
    id: string;
    name?: string | null;
    email: string;
    auth_method: string;
    is_blocked: boolean;
    created_at: string | null;
};
