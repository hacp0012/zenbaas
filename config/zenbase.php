<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin CLI Command Authorization
    |--------------------------------------------------------------------------
    |
    | For security reasons, the `php artisan zenbase:admin` console command is
    | disabled by default. Set `ZENBASE_ADMIN_CLI_ENABLED=true` in `.env` to
    | temporarily authorize administrative credential resets or updates, then
    | set it back to `false` once finished.
    |
    */

    'admin_cli_enabled' => filter_var(
        env('ZENBASE_ADMIN_CLI_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN,
    ),

    /*
    |--------------------------------------------------------------------------
    | Realtime Server (Node.js WebSocket & SSE Sidecar / VPS)
    |--------------------------------------------------------------------------
    |
    | Configuration for the standalone Node.js Realtime server handling live DB
    | events, Presence rooms, and Broadcast channels. Laravel signs short-lived
    | client connection tickets and internal publish payloads with HMAC-SHA256.
    |
    */

    'realtime' => [
        'enabled' => filter_var(
            env('ZENBASE_REALTIME_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'public_url' => rtrim((string) env('ZENBASE_REALTIME_PUBLIC_URL', 'http://localhost:6002'), '/'),
        'internal_url' => rtrim((string) env('ZENBASE_REALTIME_INTERNAL_URL', 'http://127.0.0.1:6002'), '/'),
        'secret' => (string) env('ZENBASE_REALTIME_SECRET', ''),
        'token_ttl_seconds' => max(30, (int) env('ZENBASE_REALTIME_TOKEN_TTL', 300)),
        'publish_timeout_ms' => max(200, (int) env('ZENBASE_REALTIME_PUBLISH_TIMEOUT_MS', 1500)),
        'default_max_connections' => max(1, (int) env('ZENBASE_REALTIME_DEFAULT_MAX_CONNECTIONS', 100)),
        'default_max_payload_kb' => max(1, (int) env('ZENBASE_REALTIME_DEFAULT_MAX_PAYLOAD_KB', 32)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Serverless Web Functions (Multi-Runtime: PHP & Node.js worker_threads)
    |--------------------------------------------------------------------------
    |
    | JavaScript Web Functions execute on the existing Node.js Realtime server
    | inside isolated worker_threads with a Suspend/Resume HMAC-signed RPC
    | bridge back to Laravel's ZenbaseFunctionContext.
    |
    */

    'functions' => [
        'js_enabled' => filter_var(
            env('ZENBASE_JS_FUNCTIONS_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'js_runner_url' => rtrim(
            (string) env('ZENBASE_JS_FUNCTIONS_URL', env('ZENBASE_REALTIME_INTERNAL_URL', 'http://127.0.0.1:6002')),
            '/',
        ),
        'js_runner_secret' => (string) env('ZENBASE_JS_FUNCTIONS_SECRET', env('ZENBASE_REALTIME_SECRET', '')),
        'js_timeout_ms' => max(250, min(30000, (int) env('ZENBASE_JS_FUNCTIONS_TIMEOUT_MS', 5000))),
        'js_max_rpc_rounds' => max(1, min(100, (int) env('ZENBASE_JS_FUNCTIONS_MAX_RPC_ROUNDS', 25))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Server-Side Image Optimization & Transformations (Storage)
    |--------------------------------------------------------------------------
    |
    | On-demand & upload-time image compression, resizing, cropping, and format
    | negotiation (WebP / JPEG / PNG) with isolated per-app disk caching.
    | Driver priority in `auto` mode: Imagick -> GD -> graceful passthrough.
    |
    */

    'images' => [
        'enabled' => filter_var(
            env('ZENBASE_IMAGES_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'driver' => (string) env('ZENBASE_IMAGES_DRIVER', 'auto'),
        'max_dimension' => max(64, min(4096, (int) env('ZENBASE_IMAGES_MAX_DIMENSION', 2048))),
        'max_source_pixels' => max(1_000_000, (int) env('ZENBASE_IMAGES_MAX_SOURCE_PIXELS', 25_000_000)),
        'default_quality' => max(10, min(95, (int) env('ZENBASE_IMAGES_DEFAULT_QUALITY', 80))),
        'max_variants_per_file' => max(1, min(100, (int) env('ZENBASE_IMAGES_MAX_VARIANTS_PER_FILE', 20))),
        'rate_limit_per_minute' => max(5, min(600, (int) env('ZENBASE_IMAGES_RATE_LIMIT_PER_MINUTE', 60))),
        'cache_disk' => (string) env('ZENBASE_IMAGES_CACHE_DISK', 'local'),
        'cache_dir' => trim((string) env('ZENBASE_IMAGES_CACHE_DIR', 'image-cache'), '/'),
    ],

];
