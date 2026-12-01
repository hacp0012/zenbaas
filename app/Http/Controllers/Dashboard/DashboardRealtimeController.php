<?php

namespace App\Http\Controllers\Dashboard;

use App\Concerns\AuthorizesAppOwnership;
use App\Http\Controllers\Controller;
use App\Models\App;
use App\Models\User;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Services\DashboardRealtimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardRealtimeController extends Controller
{
    use AuthorizesAppOwnership;

    public function __construct(
        public RealtimeTokenService $tokenService,
    ) {}

    /**
     * Issue a signed Realtime ticket strictly scoped to the authenticated client user (Support Live).
     */
    public function issueUserToken(Request $request): JsonResponse
    {
        if (! $this->tokenService->isConfigured()) {
            return $this->unconfiguredResponse();
        }

        /** @var User $user */
        $user = $request->user();

        $ticket = $this->tokenService->issueScopedToken(
            scopeId: DashboardRealtimeService::userScope($user->id),
            ttlSeconds: 300,
            userPayload: [
                'id' => (string) $user->id,
                'email' => $user->email,
                'name' => $user->name,
            ],
        );

        return response()->json([
            'data' => $ticket,
            'error' => null,
        ]);
    }

    /**
     * Issue a signed Realtime ticket strictly scoped to an application's internal Dashboard Live views.
     * Works even when public Realtime is disabled for external end-users of the application.
     */
    public function issueAppToken(Request $request, App $app): JsonResponse
    {
        $this->ensureAppOwnership($request, $app);

        if (! $this->tokenService->isConfigured()) {
            return $this->unconfiguredResponse();
        }

        /** @var User $user */
        $user = $request->user();

        $ticket = $this->tokenService->issueScopedToken(
            scopeId: DashboardRealtimeService::appDashboardScope($app),
            ttlSeconds: 300,
            userPayload: [
                'id' => (string) $user->id,
                'email' => $user->email,
                'name' => $user->name,
            ],
        );

        return response()->json([
            'data' => $ticket,
            'error' => null,
        ]);
    }

    /**
     * Issue a signed Realtime ticket strictly scoped to the global Admin namespace (Supervision & Support).
     */
    public function issueAdminToken(Request $request): JsonResponse
    {
        if (! $this->tokenService->isConfigured()) {
            return $this->unconfiguredResponse();
        }

        /** @var User $admin */
        $admin = $request->user();

        $ticket = $this->tokenService->issueScopedToken(
            scopeId: DashboardRealtimeService::ADMIN_SCOPE,
            ttlSeconds: 300,
            userPayload: [
                'id' => (string) $admin->id,
                'email' => $admin->email,
                'name' => $admin->name,
            ],
        );

        return response()->json([
            'data' => $ticket,
            'error' => null,
        ]);
    }

    private function unconfiguredResponse(): JsonResponse
    {
        return response()->json([
            'data' => null,
            'error' => 'Le serveur Realtime n\'est pas configuré sur cette instance.',
        ], 503);
    }
}
