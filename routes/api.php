<?php

use App\Modules\Auth\Http\Controllers\AuthApiController;
use App\Modules\Database\Http\Controllers\DatabaseApiController;
use App\Modules\Functions\Http\Controllers\FunctionApiController;
use App\Modules\Push\Http\Controllers\PushApiController;
use App\Modules\Realtime\Http\Controllers\RealtimeApiController;
use App\Modules\Storage\Http\Controllers\StorageApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['zenbase.log', 'zenbase.cors'])->group(function (): void {
    Route::options('{any}', fn () => response('', 204))->where('any', '.*');

    Route::middleware(['zenbase.apikey', 'throttle:zenbase-api'])->group(function (): void {
        // Module Database (NoSQL Collections, Schemas & JSON/BLOB Documents)
        Route::get('collections', [DatabaseApiController::class, 'indexCollections'])->name('api.v1.collections.index');
        Route::post('collections', [DatabaseApiController::class, 'storeCollection'])->name('api.v1.collections.store');
        Route::get('collections/{collection}/schema', [DatabaseApiController::class, 'showCollectionSchema'])->name('api.v1.collections.schema.show');
        Route::put('collections/{collection}/schema', [DatabaseApiController::class, 'updateCollectionSchema'])->name('api.v1.collections.schema.update');
        Route::get('collections/{collection}/rules', [DatabaseApiController::class, 'showCollectionRules'])->name('api.v1.collections.rules.show');
        Route::put('collections/{collection}/rules', [DatabaseApiController::class, 'updateCollectionRules'])->name('api.v1.collections.rules.update');
        Route::delete('collections/{collection}', [DatabaseApiController::class, 'destroyCollection'])->name('api.v1.collections.destroy');

        Route::get('collections/{collection}', [DatabaseApiController::class, 'indexRecords'])->name('api.v1.collections.records.list');
        Route::post('collections/{collection}', [DatabaseApiController::class, 'storeRecord'])->name('api.v1.collections.records.create');
        Route::get('collections/{collection}/count', [DatabaseApiController::class, 'countRecords'])->name('api.v1.collections.records.count');
        Route::get('collections/{collection}/paginate', [DatabaseApiController::class, 'paginateRecords'])->name('api.v1.collections.records.paginate');
        Route::get('collections/{collection}/records', [DatabaseApiController::class, 'indexRecords'])->name('api.v1.records.index');
        Route::post('collections/{collection}/records', [DatabaseApiController::class, 'storeRecord'])->name('api.v1.records.store');
        Route::get('collections/{collection}/records/{recordId}', [DatabaseApiController::class, 'showRecord'])->name('api.v1.records.show');
        Route::match(['put', 'patch'], 'collections/{collection}/records/{recordId}', [DatabaseApiController::class, 'updateRecord'])->name('api.v1.records.update');
        Route::delete('collections/{collection}/records/{recordId}', [DatabaseApiController::class, 'destroyRecord'])->name('api.v1.records.destroy');

        // Module Auth (Email/Password, OTP & Password Reset)
        Route::middleware(['throttle:zenbase-auth'])->group(function (): void {
            Route::post('auth/signup', [AuthApiController::class, 'signUp'])->name('api.v1.auth.signup');
            Route::post('auth/signin', [AuthApiController::class, 'signIn'])->name('api.v1.auth.signin');
            Route::post('auth/otp/send', [AuthApiController::class, 'sendOtp'])->name('api.v1.auth.otp.send');
            Route::post('auth/otp/verify', [AuthApiController::class, 'verifyOtp'])->name('api.v1.auth.otp.verify');
            Route::post('auth/forgot-password', [AuthApiController::class, 'forgotPassword'])->name('api.v1.auth.forgot_password');
            Route::post('auth/reset-password/verify', [AuthApiController::class, 'verifyPasswordReset'])->name('api.v1.auth.reset_password.verify');
            Route::post('auth/reset-password', [AuthApiController::class, 'resetPassword'])->name('api.v1.auth.reset_password');
            Route::get('auth/user', [AuthApiController::class, 'me'])->name('api.v1.auth.me');
            Route::put('auth/password', [AuthApiController::class, 'updatePassword'])->name('api.v1.auth.password.update');
            Route::post('auth/signout', [AuthApiController::class, 'signOut'])->name('api.v1.auth.signout');
        });

        // Module Storage (Isolated File Storage)
        Route::middleware(['throttle:zenbase-storage'])->group(function (): void {
            Route::get('storage/files', [StorageApiController::class, 'index'])->name('api.v1.storage.index');
            Route::get('storage/usage', [StorageApiController::class, 'usage'])->name('api.v1.storage.usage');
            Route::post('storage/upload', [StorageApiController::class, 'upload'])->name('api.v1.storage.upload');
            Route::delete('storage/files/{file}', [StorageApiController::class, 'destroy'])->name('api.v1.storage.destroy');
        });

        // Module Functions (Serverless PHP Web Functions)
        Route::middleware(['throttle:zenbase-functions'])->group(function (): void {
            Route::get('functions', [FunctionApiController::class, 'index'])->name('api.v1.functions.index');
            Route::post('functions/{functionName}/invoke', [FunctionApiController::class, 'invoke'])->name('api.v1.functions.invoke');
            Route::post('functions/{functionName}', [FunctionApiController::class, 'invoke'])->name('api.v1.functions.call');
        });

        // Module Realtime (WebSocket / SSE Tickets & Server Broadcast)
        Route::middleware(['throttle:zenbase-realtime'])->group(function (): void {
            Route::post('realtime/token', [RealtimeApiController::class, 'issueToken'])->name('api.v1.realtime.token');
            Route::post('realtime/broadcast', [RealtimeApiController::class, 'broadcast'])->name('api.v1.realtime.broadcast');
        });

        // Module Push Notifications (Device Registration, Topics, Store & Forward)
        Route::middleware(['throttle:zenbase-push'])->group(function (): void {
            Route::get('push/config', [PushApiController::class, 'config'])->name('api.v1.push.config');
            Route::post('push/register', [PushApiController::class, 'register'])->name('api.v1.push.register');
            Route::delete('push/devices/{token}', [PushApiController::class, 'unregister'])->name('api.v1.push.unregister');
            Route::post('push/topics/subscribe', [PushApiController::class, 'subscribeTopic'])->name('api.v1.push.topics.subscribe');
            Route::post('push/topics/unsubscribe', [PushApiController::class, 'unsubscribeTopic'])->name('api.v1.push.topics.unsubscribe');
            Route::get('push/pending', [PushApiController::class, 'pending'])->name('api.v1.push.pending');
            Route::post('push/ack', [PushApiController::class, 'ack'])->name('api.v1.push.ack');
        });
    });

    // Dedicated Push Server Key Sender Endpoint (`X-Zenbase-Push-Key: zb_push_key_...`)
    Route::middleware(['zenbase.pushsender', 'throttle:zenbase-push'])->group(function (): void {
        Route::post('push/send', [PushApiController::class, 'send'])->name('api.v1.push.send');
    });

    // Sovereign UnifiedPush Gateway (authenticated via unguessable `zb_push_...` token)
    Route::middleware(['throttle:zenbase-push'])->group(function (): void {
        Route::get('push/up/{app}/{deviceToken}', [PushApiController::class, 'unifiedPushDiscovery'])->name('api.v1.push.up.discovery');
        Route::post('push/up/{app}/{deviceToken}', [PushApiController::class, 'unifiedPushReceive'])->name('api.v1.push.up.receive');
    });
});
