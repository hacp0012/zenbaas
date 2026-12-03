<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\OAuth\McpOAuthException;
use App\Mcp\OAuth\McpOAuthService;
use App\Models\App;
use App\Models\McpOAuthClient;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class McpOAuthController extends Controller
{
    public function __construct(public McpOAuthService $oauth) {}

    /**
     * RFC 9728 OAuth Protected Resource Metadata (`/.well-known/oauth-protected-resource/{path?}`).
     */
    public function protectedResourceMetadata(?string $path = null): JsonResponse
    {
        return response()->json(
            $this->oauth->protectedResourceMetadata($path ?? ''),
        );
    }

    /**
     * RFC 8414 OAuth Authorization Server Metadata (`/.well-known/oauth-authorization-server/{path?}`).
     */
    public function authorizationServerMetadata(): JsonResponse
    {
        return response()->json($this->oauth->authorizationServerMetadata());
    }

    /**
     * RFC 7591 Dynamic Client Registration (`POST /oauth/register`).
     */
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'client_name' => ['nullable', 'string', 'min:1', 'max:255'],
            'name' => ['nullable', 'string', 'min:1', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['bail', 'required', 'string', 'max:1024', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! $this->oauth->isValidRedirectUri($value)) {
                    $fail($attribute.' n\'est pas une URI de redirection OAuth 2.1 autorisée.');
                }
            }],
            'client_uri' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'logo_uri' => ['nullable', 'string', 'url:http,https', 'max:2048'],
        ]);

        if ($validator->fails()) {
            $errors = $validator->errors();
            $redirectError = $errors->first('redirect_uris*');

            return response()->json([
                'error' => $redirectError !== '' ? 'invalid_redirect_uri' : 'invalid_client_metadata',
                'error_description' => $redirectError !== '' ? $redirectError : $errors->first(),
            ], 400);
        }

        /** @var array{client_name?: string|null, name?: string|null, redirect_uris: array<int, string>, client_uri?: string|null, logo_uri?: string|null} $validated */
        $validated = $validator->validated();
        $client = $this->oauth->registerClient($validated);

        return response()->json(array_filter([
            'client_id' => $client->id,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'scope' => McpOAuthService::OAUTH_SCOPE,
            'token_endpoint_auth_method' => 'none',
            'client_uri' => $client->client_uri,
            'logo_uri' => $client->logo_uri,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
        ], static fn (mixed $value): bool => $value !== null), 201);
    }

    /**
     * Render the interactive OAuth 2.1 consent screen (`GET /oauth/authorize`).
     */
    public function showAuthorize(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $clientId = trim((string) $request->query('client_id', ''));
        $redirectUri = trim((string) $request->query('redirect_uri', ''));
        $responseType = trim((string) $request->query('response_type', ''));
        $codeChallenge = trim((string) $request->query('code_challenge', ''));
        $codeChallengeMethod = trim((string) $request->query('code_challenge_method', ''));
        $state = $request->query('state');
        $stateString = is_string($state) && $state !== '' ? $state : null;
        $scope = $this->oauth->normalizeScope(is_string($request->query('scope')) ? $request->query('scope') : null);
        $resource = $this->oauth->normalizeResource(is_string($request->query('resource')) ? $request->query('resource') : null);

        $client = $clientId !== '' ? McpOAuthClient::query()->find($clientId) : null;

        if (! $client instanceof McpOAuthClient) {
            return $this->renderConsentError(
                'Client MCP inconnu',
                'Le client OAuth demandé (client_id) est introuvable ou n\'a pas été enregistré.',
            );
        }

        if ($redirectUri === '' || ! $client->hasRedirectUri($redirectUri)) {
            return $this->renderConsentError(
                'URI de redirection non autorisée',
                'L\'URI de redirection fournie ne correspond à aucune URI enregistrée pour ce client MCP.',
            );
        }

        if ($responseType !== 'code') {
            return $this->oauthErrorRedirect($redirectUri, 'unsupported_response_type', 'Seul response_type=code est pris en charge.', $stateString);
        }

        if ($codeChallenge === '' || $codeChallengeMethod !== 'S256') {
            return $this->oauthErrorRedirect($redirectUri, 'invalid_request', 'PKCE avec code_challenge_method=S256 est obligatoire.', $stateString);
        }

        if (! $this->oauth->isValidResource($resource)) {
            return $this->oauthErrorRedirect($redirectUri, 'invalid_target', 'Le paramètre resource ne correspond pas à un endpoint MCP Zenbase valide.', $stateString);
        }

        $requestedAppId = $this->oauth->extractAppIdFromResource($resource);
        $userApps = App::query()
            ->where('user_id', $user->id)
            ->orderBy('name')
            ->get();

        $lockedApp = null;

        if ($requestedAppId !== null) {
            $lockedApp = $userApps->firstWhere('id', $requestedAppId);

            if (! $lockedApp instanceof App) {
                return $this->renderConsentError(
                    'Application Zenbase inaccessible',
                    'L\'URL MCP demandée cible une application introuvable ou qui n\'appartient pas à votre compte connecté.',
                );
            }
        }

        $appsPayload = $userApps->map(static function (App $app): array {
            $settings = $app->mcpSettings();

            return [
                'id' => $app->id,
                'name' => $app->name,
                'description' => $app->description,
                'mcp_enabled' => $settings['enabled'],
                'mcp_read_only' => $settings['read_only'],
                'allow_functions' => $settings['allow_functions'],
                'allow_auth_management' => $settings['allow_auth_management'],
                'allow_storage_write' => $settings['allow_storage_write'],
                'allow_realtime_push' => $settings['allow_realtime_push'],
            ];
        })->values()->all();

        $response = Inertia::render('mcp/oauth-authorize', [
            'errorTitle' => null,
            'errorMessage' => null,
            'handoff' => null,
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'client_uri' => $client->client_uri,
                'logo_uri' => $client->logo_uri,
                'redirect_uri' => $redirectUri,
            ],
            'oauthParams' => [
                'client_id' => $client->id,
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'code_challenge' => $codeChallenge,
                'code_challenge_method' => 'S256',
                'scope' => $scope,
                'state' => $stateString,
                'resource' => $resource,
            ],
            'apps' => $appsPayload,
            'lockedAppId' => $lockedApp?->id,
            'userEmail' => $user->email,
            'userName' => $user->name,
        ])->toResponse($request);

        return $this->applyFramingHeaders($response);
    }

    /**
     * Handle the user's Approve or Deny decision on the consent screen (`POST /oauth/authorize`).
     */
    public function decideAuthorize(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'decision' => ['required', 'in:approve,deny'],
            'client_id' => ['required', 'uuid'],
            'redirect_uri' => ['required', 'string', 'max:1024'],
            'code_challenge' => ['required', 'string', 'min:32', 'max:255'],
            'code_challenge_method' => ['required', 'in:S256'],
            'scope' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:512'],
            'resource' => ['nullable', 'string', 'max:512'],
            'app_id' => ['required_if:decision,approve', 'nullable', 'uuid'],
            'enable_mcp' => ['sometimes', 'boolean'],
        ]);

        $client = McpOAuthClient::query()->find($validated['client_id']);

        if (! $client instanceof McpOAuthClient || ! $client->hasRedirectUri($validated['redirect_uri'])) {
            return $this->renderConsentError(
                'Requête OAuth invalide',
                'Le client OAuth ou son URI de redirection n\'est plus valide.',
            );
        }

        $redirectUri = $validated['redirect_uri'];
        $state = isset($validated['state']) && is_string($validated['state']) && $validated['state'] !== ''
            ? $validated['state']
            : null;
        $resource = $this->oauth->normalizeResource(isset($validated['resource']) && is_string($validated['resource']) ? $validated['resource'] : null);

        if ($validated['decision'] === 'deny') {
            $denyUrl = $this->appendQuery($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => 'L\'utilisateur a refusé la demande d\'autorisation MCP.',
                'state' => $state,
            ], static fn (?string $value): bool => $value !== null));

            return $this->completeAuthorizationRedirect(
                request: $request,
                callbackUrl: $denyUrl,
                status: 'denied',
                client: $client,
                app: null,
            );
        }

        if (! $this->oauth->isValidResource($resource)) {
            $invalidTargetUrl = $this->appendQuery($redirectUri, array_filter([
                'error' => 'invalid_target',
                'error_description' => 'La ressource cible est invalide.',
                'state' => $state,
            ], static fn (?string $value): bool => $value !== null));

            return $this->completeAuthorizationRedirect(
                request: $request,
                callbackUrl: $invalidTargetUrl,
                status: 'denied',
                client: $client,
                app: null,
            );
        }

        $requestedAppId = $this->oauth->extractAppIdFromResource($resource);
        $selectedAppId = (string) ($validated['app_id'] ?? '');

        if ($requestedAppId !== null && $selectedAppId !== $requestedAppId) {
            return back()->withErrors([
                'app_id' => 'L\'application sélectionnée ne correspond pas à l\'URL MCP demandée.',
            ]);
        }

        $app = App::query()
            ->where('id', $selectedAppId)
            ->where('user_id', $user->id)
            ->first();

        if (! $app instanceof App) {
            return back()->withErrors([
                'app_id' => 'Application Zenbase introuvable ou non autorisée.',
            ]);
        }

        $mcpSettings = $app->mcpSettings();

        if (! $mcpSettings['enabled']) {
            if (! (bool) ($validated['enable_mcp'] ?? false)) {
                return back()->withErrors([
                    'app_id' => 'Le serveur MCP est désactivé pour cette application. Activez-le ci-dessous pour autoriser la connexion.',
                ]);
            }

            $settings = is_array($app->settings) ? $app->settings : [];
            $settings['mcp'] = [
                ...$mcpSettings,
                'enabled' => true,
            ];
            $app->update(['settings' => $settings]);
        }

        $scope = $this->oauth->normalizeScope(isset($validated['scope']) && is_string($validated['scope']) ? $validated['scope'] : null);

        $code = $this->oauth->issueAuthorizationCode(
            client: $client,
            user: $user,
            app: $app,
            redirectUri: $redirectUri,
            codeChallenge: $validated['code_challenge'],
            scope: $scope,
            resource: $resource,
        );

        $callbackUrl = $this->appendQuery($redirectUri, array_filter([
            'code' => $code,
            'state' => $state,
        ], static fn (?string $value): bool => $value !== null));

        return $this->completeAuthorizationRedirect(
            request: $request,
            callbackUrl: $callbackUrl,
            status: 'approved',
            client: $client,
            app: $app,
        );
    }

    /**
     * OAuth 2.1 Token Endpoint (`POST /oauth/token`) supporting `authorization_code` (PKCE S256) and `refresh_token`.
     */
    public function token(Request $request): JsonResponse
    {
        $grantType = trim((string) $request->input('grant_type', ''));

        try {
            if ($grantType === 'authorization_code') {
                $code = trim((string) $request->input('code', ''));
                $clientId = trim((string) $request->input('client_id', ''));
                $redirectUri = trim((string) $request->input('redirect_uri', ''));
                $codeVerifier = trim((string) $request->input('code_verifier', ''));
                $resource = is_string($request->input('resource')) ? $request->input('resource') : null;

                if ($code === '' || $clientId === '' || $redirectUri === '' || $codeVerifier === '') {
                    throw new McpOAuthException(
                        'invalid_request',
                        'Les paramètres code, client_id, redirect_uri et code_verifier sont requis.',
                    );
                }

                $payload = $this->oauth->exchangeAuthorizationCode(
                    code: $code,
                    clientId: $clientId,
                    redirectUri: $redirectUri,
                    codeVerifier: $codeVerifier,
                    resource: $resource,
                );

                return $this->noStoreJson($payload, 200);
            }

            if ($grantType === 'refresh_token') {
                $refreshToken = trim((string) $request->input('refresh_token', ''));
                $clientId = is_string($request->input('client_id')) ? $request->input('client_id') : null;
                $resource = is_string($request->input('resource')) ? $request->input('resource') : null;

                if ($refreshToken === '') {
                    throw new McpOAuthException('invalid_request', 'Le paramètre refresh_token est requis.');
                }

                $payload = $this->oauth->refreshAccessToken(
                    refreshToken: $refreshToken,
                    clientId: $clientId,
                    resource: $resource,
                );

                return $this->noStoreJson($payload, 200);
            }

            throw new McpOAuthException(
                'unsupported_grant_type',
                'Seuls les grant_type authorization_code et refresh_token sont supportés.',
            );
        } catch (McpOAuthException $exception) {
            return $this->noStoreJson([
                'error' => $exception->oauthError,
                'error_description' => $exception->oauthDescription,
            ], $exception->statusCode);
        }
    }

    /**
     * RFC 7009 Token Revocation Endpoint (`POST /oauth/revoke`).
     */
    public function revoke(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token', ''));
        $clientId = is_string($request->input('client_id')) ? $request->input('client_id') : null;

        if ($token !== '') {
            $this->oauth->revokeToken($token, $clientId);
        }

        return $this->noStoreJson(['revoked' => true], 200);
    }

    /**
     * Render a standalone OAuth error state without redirecting to an untrusted URI.
     */
    private function renderConsentError(string $title, string $message): Response
    {
        $response = Inertia::render('mcp/oauth-authorize', [
            'errorTitle' => $title,
            'errorMessage' => $message,
            'handoff' => null,
            'client' => null,
            'oauthParams' => null,
            'apps' => [],
            'lockedAppId' => null,
            'userEmail' => null,
            'userName' => null,
        ])->toResponse(request())->setStatusCode(400);

        return $this->applyFramingHeaders($response);
    }

    /**
     * Redirect the browser to the OAuth callback URI, or render a dedicated deep-link handoff state
     * for custom desktop URI schemes (e.g. `cursor://`, `vscode://`, `antigravity://`) during Inertia visits
     * so the web page never stays frozen on the consent form after triggering the OS protocol dialog.
     *
     * @param  'approved'|'denied'  $status
     */
    private function completeAuthorizationRedirect(
        Request $request,
        string $callbackUrl,
        string $status,
        McpOAuthClient $client,
        ?App $app,
    ): Response {
        $scheme = strtolower((string) parse_url($callbackUrl, PHP_URL_SCHEME));
        $isHttpCallback = in_array($scheme, ['http', 'https'], true);

        if ($isHttpCallback || ! $request->header('X-Inertia')) {
            return $this->externalRedirect($callbackUrl);
        }

        $dashboardUrl = $app instanceof App
            ? route('dashboard.apps.mcp', $app)
            : route('dashboard');

        $response = Inertia::render('mcp/oauth-authorize', [
            'errorTitle' => null,
            'errorMessage' => null,
            'handoff' => [
                'status' => $status,
                'callback_url' => $callbackUrl,
                'client_name' => $client->name,
                'app_name' => $app?->name,
                'dashboard_url' => $dashboardUrl,
            ],
            'client' => null,
            'oauthParams' => null,
            'apps' => [],
            'lockedAppId' => null,
            'userEmail' => null,
            'userName' => null,
        ])->toResponse($request);

        return $this->applyFramingHeaders($response);
    }

    private function oauthErrorRedirect(string $redirectUri, string $error, string $description, ?string $state): Response
    {
        $url = $this->appendQuery($redirectUri, array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $state,
        ], static fn (?string $value): bool => $value !== null));

        return $this->externalRedirect($url);
    }

    private function externalRedirect(string $url): Response
    {
        return Inertia::location($url);
    }

    /**
     * Append query parameters safely to an HTTP(S) or custom-scheme redirect URI.
     *
     * @param  array<string, string>  $params
     */
    private function appendQuery(string $uri, array $params): string
    {
        if ($params === []) {
            return $uri;
        }

        $separator = str_contains($uri, '?') ? '&' : '?';

        return $uri.$separator.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function noStoreJson(array $data, int $status): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    private function applyFramingHeaders(Response $response): Response
    {
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", false);

        return $response;
    }
}
