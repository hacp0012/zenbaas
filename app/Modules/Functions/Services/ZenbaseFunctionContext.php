<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Push\Services\PushService;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Storage\Services\StorageManagerService;

class ZenbaseFunctionContext
{
    public NoSqlDatabaseEngine $database;

    public FunctionStorageService $storage;

    /**
     * @var array<string, string>
     */
    public array $env;

    public FunctionAuthContext $auth;

    public FunctionMailService $mail;

    public FunctionHttpClient $http;

    public FunctionRealtimeService $realtime;

    public FunctionPushService $push;

    /**
     * @param  array<string, string>  $envVariables
     */
    public function __construct(
        App $app,
        NoSqlDatabaseEngine $databaseEngine,
        StorageManagerService $storageManager,
        array $envVariables = [],
        ?TenantUser $tenantUser = null,
        ?RealtimePublisherService $realtimePublisher = null,
        ?PushService $pushService = null,
    ) {
        $rateLimits = $app->rateLimitSettings();

        $this->database = $databaseEngine;
        $this->env = $envVariables;
        $this->mail = new FunctionMailService($app);
        $this->http = new FunctionHttpClient(
            maxRequestsPerInvocation: $rateLimits['function_http_per_invocation'],
            maxTimeoutSeconds: $rateLimits['function_http_timeout_seconds'],
        );
        $this->realtime = new FunctionRealtimeService(
            $app,
            $realtimePublisher ?? app(RealtimePublisherService::class),
        );
        $this->push = new FunctionPushService(
            $app,
            $pushService ?? app(PushService::class),
        );
        $this->storage = new FunctionStorageService($app, $storageManager);
        $this->auth = new FunctionAuthContext($tenantUser, $app);
    }
}
