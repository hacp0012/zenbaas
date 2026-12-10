<?php

namespace App\Services;

use App\Models\App;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantManagerService
{
    public const SCHEMA_VERSION = 1;

    private ?App $currentApp = null;

    private ?string $connectedDatabasePath = null;

    /**
     * In-memory cache of tenant SQLite paths already verified at the current schema version.
     *
     * @var array<string, int>
     */
    private array $verifiedSchemaPaths = [];

    /**
     * Return the currently connected tenant application, if any.
     */
    public function currentApp(): ?App
    {
        return $this->currentApp;
    }

    /**
     * Clear the in-memory verified schema cache for one path or all paths.
     */
    public function forgetVerifiedSchemaCache(?string $dbPath = null): void
    {
        if ($dbPath === null) {
            $this->verifiedSchemaPaths = [];

            return;
        }

        unset($this->verifiedSchemaPaths[$dbPath]);
    }

    /**
     * Get the absolute path to the tenant SQLite database file for the given app.
     */
    public function getDatabasePath(App $app): string
    {
        $customPath = $app->database_config['database'] ?? null;

        if (is_string($customPath) && $customPath !== '') {
            return $customPath;
        }

        $directory = storage_path('app/tenants');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        return $directory.DIRECTORY_SEPARATOR."app_{$app->id}.sqlite";
    }

    /**
     * Get the total size in bytes of the tenant SQLite database file (including WAL/SHM sidecar files).
     */
    public function getDatabaseSizeBytes(App $app): int
    {
        $path = $this->getDatabasePath($app);

        if (! file_exists($path)) {
            return 0;
        }

        $totalBytes = (int) filesize($path);

        foreach (['-wal', '-shm'] as $suffix) {
            $sidecarPath = $path.$suffix;
            if (file_exists($sidecarPath)) {
                $totalBytes += (int) filesize($sidecarPath);
            }
        }

        return $totalBytes;
    }

    /**
     * Provision and connect to the isolated SQLite database for the given application.
     */
    public function connect(App $app): Connection
    {
        $dbPath = $this->getDatabasePath($app);
        $isNewFile = ! file_exists($dbPath);

        if ($isNewFile) {
            $dir = dirname($dbPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            touch($dbPath);
            unset($this->verifiedSchemaPaths[$dbPath]);
        }

        $isEmptyFile = ! $isNewFile && filesize($dbPath) === 0;
        if ($isEmptyFile) {
            unset($this->verifiedSchemaPaths[$dbPath]);
        }

        $canReuseConnection = ! $isNewFile
            && ! $isEmptyFile
            && $this->connectedDatabasePath === $dbPath
            && config('database.connections.tenant.database') === $dbPath;

        if (! $canReuseConnection) {
            Config::set('database.connections.tenant', [
                'driver' => 'sqlite',
                'database' => $dbPath,
                'prefix' => '',
                'foreign_key_constraints' => true,
                'busy_timeout' => config('database.connections.sqlite.busy_timeout', 5000),
                'journal_mode' => config('database.connections.sqlite.journal_mode', 'WAL'),
                'synchronous' => config('database.connections.sqlite.synchronous', 'NORMAL'),
                'transaction_mode' => config('database.connections.sqlite.transaction_mode', 'IMMEDIATE'),
                'pragmas' => config('database.connections.sqlite.pragmas', [
                    'temp_store' => 'MEMORY',
                    'cache_size' => -20000,
                ]),
            ]);

            DB::purge('tenant');
        }

        $connection = DB::connection('tenant');
        $this->currentApp = $app;
        $this->connectedDatabasePath = $dbPath;

        if ($isNewFile || $isEmptyFile || ($this->verifiedSchemaPaths[$dbPath] ?? null) !== self::SCHEMA_VERSION) {
            if ($this->readSchemaVersion($connection) < self::SCHEMA_VERSION) {
                $this->ensureSchemaInitialized();
            }

            $this->rememberVerifiedSchemaPath($dbPath);
        }

        return $connection;
    }

    /**
     * Alias matching the conceptual method name from the architecture specification.
     */
    public function setTenantDatabase(App $app): Connection
    {
        return $this->connect($app);
    }

    /**
     * Ensure that the tenant SQLite database has the required tables (`collections`, `records`, `auth_users`).
     */
    public function ensureSchemaInitialized(): void
    {
        $schema = Schema::connection('tenant');

        if (! $schema->hasTable('collections')) {
            $schema->create('collections', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->json('schema')->nullable();
                $table->json('rules')->nullable();
                $table->timestamps();
            });
        } else {
            if (! $schema->hasColumn('collections', 'schema')) {
                $schema->table('collections', function (Blueprint $table): void {
                    $table->json('schema')->nullable();
                });
            }

            if (! $schema->hasColumn('collections', 'rules')) {
                $schema->table('collections', function (Blueprint $table): void {
                    $table->json('rules')->nullable();
                });
            }
        }

        if (! $schema->hasTable('records')) {
            $schema->create('records', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('collection')->index();
                $table->json('data');
                $table->timestamps();

                $table->index(['collection', 'created_at']);
            });
        }

        if (! $schema->hasTable('auth_users')) {
            $schema->create('auth_users', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name')->nullable();
                $table->string('email')->unique();
                $table->string('password_hash')->nullable();
                $table->string('auth_method')->default('password');
                $table->boolean('is_blocked')->default(false);
                $table->string('otp_code')->nullable();
                $table->timestamp('otp_expires_at')->nullable();
                $table->timestamp('otp_verified_at')->nullable();
                $table->string('password_reset_code_hash')->nullable();
                $table->string('password_reset_token_hash')->nullable()->index();
                $table->timestamp('password_reset_expires_at')->nullable();
                $table->unsignedTinyInteger('password_reset_attempts')->default(0);
                $table->string('access_token')->nullable()->index();
                $table->timestamps();
            });
        } else {
            if (! $schema->hasColumn('auth_users', 'name')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->string('name')->nullable();
                });
            }
            if (! $schema->hasColumn('auth_users', 'otp_verified_at')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->timestamp('otp_verified_at')->nullable();
                });
            }
            if (! $schema->hasColumn('auth_users', 'password_reset_code_hash')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->string('password_reset_code_hash')->nullable();
                });
            }
            if (! $schema->hasColumn('auth_users', 'password_reset_token_hash')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->string('password_reset_token_hash')->nullable()->index();
                });
            }
            if (! $schema->hasColumn('auth_users', 'password_reset_expires_at')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->timestamp('password_reset_expires_at')->nullable();
                });
            }
            if (! $schema->hasColumn('auth_users', 'password_reset_attempts')) {
                $schema->table('auth_users', function (Blueprint $table): void {
                    $table->unsignedTinyInteger('password_reset_attempts')->default(0);
                });
            }
        }

        if (! $schema->hasTable('push_devices')) {
            $schema->create('push_devices', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('token')->unique();
                $table->uuid('user_id')->nullable()->index();
                $table->string('platform', 32)->default('ws')->index();
                $table->string('device_name', 160)->nullable();
                $table->json('subscription_json')->nullable();
                $table->json('metadata')->nullable();
                $table->unsignedBigInteger('last_seq_acked')->default(0);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('push_topics')) {
            $schema->create('push_topics', function (Blueprint $table): void {
                $table->id();
                $table->uuid('device_id')->index();
                $table->string('topic', 64)->index();
                $table->timestamp('created_at')->nullable();

                $table->unique(['device_id', 'topic']);
            });
        }

        if (! $schema->hasTable('push_messages')) {
            $schema->create('push_messages', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('seq')->index();
                $table->uuid('batch_id')->index();
                $table->uuid('device_id')->index();
                $table->string('device_token')->index();
                $table->string('title', 255)->nullable();
                $table->text('body')->nullable();
                $table->string('icon', 512)->nullable();
                $table->string('click_action', 512)->nullable();
                $table->json('data')->nullable();
                $table->string('priority', 16)->default('normal');
                $table->string('status', 24)->default('queued')->index();
                $table->string('transport_used', 24)->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('expires_at')->index();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('acked_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        DB::connection('tenant')->statement('PRAGMA user_version = '.self::SCHEMA_VERSION);
    }

    /**
     * Read the SQLite PRAGMA user_version integer for a tenant connection.
     */
    public function readSchemaVersion(Connection $connection): int
    {
        $row = $connection->selectOne('PRAGMA user_version');

        if (is_object($row) && isset($row->user_version)) {
            return (int) $row->user_version;
        }

        return 0;
    }

    /**
     * Delete the tenant SQLite database file (and any WAL/SHM sidecar files) when an application is removed.
     */
    public function deleteDatabase(App $app): void
    {
        $dbPath = $this->getDatabasePath($app);

        DB::purge('tenant');

        unset($this->verifiedSchemaPaths[$dbPath]);

        if ($this->connectedDatabasePath === $dbPath) {
            $this->connectedDatabasePath = null;
        }

        if ($this->currentApp?->id === $app->id) {
            $this->currentApp = null;
        }

        foreach (['', '-wal', '-shm'] as $suffix) {
            $filePath = $dbPath.$suffix;
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
        }
    }

    /**
     * Remember that a tenant SQLite path has been verified at the current schema version, with bounded memory.
     */
    private function rememberVerifiedSchemaPath(string $dbPath): void
    {
        $maxEntries = max(50, (int) config('zenbase.performance.tenant_schema_memory_cache_max', 1000));

        if (! isset($this->verifiedSchemaPaths[$dbPath]) && count($this->verifiedSchemaPaths) >= $maxEntries) {
            array_shift($this->verifiedSchemaPaths);
        }

        $this->verifiedSchemaPaths[$dbPath] = self::SCHEMA_VERSION;
    }
}
