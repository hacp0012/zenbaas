<?php

namespace App\Mcp\Tools\Auth;

use App\Mcp\Support\McpAppContext;
use App\Modules\Auth\Actions\AuthManager;
use App\Services\TenantManagerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

#[Name('create_tenant_user')]
#[Description('Create an end-user in the application\'s isolated Auth table (auth_users) with a bcrypt-hashed password so they appear in the Auth dashboard and can sign in via zb.auth. Never store Auth users or passwords in a NoSQL collection via create_record.')]
class CreateTenantUserTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public AuthManager $authManager,
    ) {}

    /**
     * Only expose this tool when auth management is explicitly allowed.
     */
    public function shouldRegister(): bool
    {
        return $this->context->canManageAuth();
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:6', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $this->tenantManager->connect($this->context->app());

        try {
            $signedUp = $this->authManager->signUp(
                email: (string) $validated['email'],
                password: (string) $validated['password'],
                name: isset($validated['name']) ? (string) $validated['name'] : null,
            );
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage());
        }

        $user = $signedUp['user'];
        $user->update(['access_token' => null]);

        return Response::text(json_encode([
            'created' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'auth_method' => $user->auth_method,
                'is_blocked' => $user->is_blocked,
                'created_at' => $user->created_at?->toIso8601String(),
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()
                ->description('Unique end-user email address (normalized to lowercase).')
                ->required(),
            'password' => $schema->string()
                ->description('Initial password (min 6 characters; securely hashed with bcrypt and never returned).')
                ->required(),
            'name' => $schema->string()
                ->description('Optional display name for the end-user.'),
        ];
    }
}
