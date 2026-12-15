<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\FirstPartySpaOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use MaaleArna\Arna\Core\Auth\Services\AuthenticationService;
use MaaleArna\Arna\Core\Auth\Services\LoginIdentifierResolver;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use MaaleArna\Arna\Core\Auth\Services\TotpMfaService;
use MaaleArna\Arna\Core\Auth\Services\DeviceSessionService;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpService;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;

/**
 * Handles authentication, registration, password reset and token lifecycle.
 * Login identifiers are resolved tenant-safely; password-reset responses stay
 * neutral to prevent account enumeration. Sensitive values are never logged.
 */
final class AuthController extends Controller
{
    private const SSO_COOKIE_NAME = 'arna_sso_token';

    /** Authentication and identifier-resolution services. */
    private AuthenticationService $authService;
    private LoginIdentifierResolver $identifierResolver;
    private TotpMfaService $totpMfaService;

 
    public function __construct(
        AuthenticationService $authService,
        LoginIdentifierResolver $identifierResolver,
        TotpMfaService $totpMfaService,
    ) {
        $this->authService = $authService;
        $this->identifierResolver = $identifierResolver;
        $this->totpMfaService = $totpMfaService;
    }

    // Login and registration

    /** Authenticates a tenant-resolved identifier and password. */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // The legacy field accepts all supported login identifier types.
            'email'     => ['required', 'string', 'max:255'],
            'password'  => ['required', 'string'],
            'remember'  => ['sometimes', 'boolean'],
            'tenant_id' => ['sometimes', 'integer', 'exists:tenants,id'],
            'mfa_challenge_token' => ['sometimes', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'mfa_code' => ['sometimes', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'client_type' => ['sometimes', 'string', 'in:android'],
            'device_installation_id' => ['required_if:client_type,android', 'string', 'min:16', 'max:128'],
            'device_label' => ['sometimes', 'string', 'max:100'],
            'app_version' => ['sometimes', 'string', 'max:40'],
        ]);

        // Resolve the requested tenant; membership is verified before token issuance.
        $trustedTenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $trustedTenantId = is_numeric($trustedTenantId) && (int) $trustedTenantId > 0
            ? (int) $trustedTenantId
            : null;
        $bodyTenantId = isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : null;
        // The verified request context remains authoritative for security-event attribution.
        $requestedTenantId = $bodyTenantId ?? $trustedTenantId;

        $resolution = $this->identifierResolver->resolve($validated['email'], $requestedTenantId);

        $isAndroidClient = ($validated['client_type'] ?? null) === 'android';
        $deviceContext = $isAndroidClient ? [
            'device_installation_id' => $validated['device_installation_id'],
            'device_label' => $validated['device_label'] ?? null,
            'app_version' => $validated['app_version'] ?? null,
        ] : null;
        $deviceSessions = $isAndroidClient ? app(DeviceSessionService::class) : null;

        if ($isAndroidClient && isset($validated['mfa_challenge_token'])) {
            $challengeUser = $resolution['user'] ?? null;
            if (! $challengeUser instanceof CoreUser || ! $deviceSessions->loginChallengeMatches(
                $validated['mfa_challenge_token'],
                $challengeUser,
                $resolution['tenant_id'] ?? $requestedTenantId,
                $deviceContext['device_installation_id'],
            )) {
                throw new AuthenticationException('Invalid authentication challenge.', 'AUTH_MFA_INVALID', 401);
            }
        }

        // Unresolved identifiers use a sentinel; only the canonical resolver can authorize login.
        $normalizedIdentifier = strtolower(trim($validated['email']));
        $uniqueEmailFallback = false;

        if (
            $requestedTenantId !== null
            && filter_var($normalizedIdentifier, FILTER_VALIDATE_EMAIL) !== false
        ) {
            $identityCandidates = \MaaleArna\Arna\Core\Auth\Models\User::query()
                ->where('is_active', true)
                ->where(function ($query) use ($normalizedIdentifier, $validated): void {
                    $query->where('email', $normalizedIdentifier)
                        ->orWhere('username', $normalizedIdentifier)
                        ->orWhere('phone', trim($validated['email']));
                })
                ->limit(2)
                ->get(['id', 'email']);

            $uniqueEmailFallback = $identityCandidates->count() === 1
                && strtolower((string) $identityCandidates->first()->email) === $normalizedIdentifier;
        }

        $resolvedEmail = $resolution['user']->email
            ?? ($uniqueEmailFallback ? $normalizedIdentifier : '__invalid_login_identifier__');
        $effectiveTenantId = $resolution['tenant_id'] ?? $requestedTenantId;

        // Stable, non-reversible identifier hash for audit correlation.
        $identifierHash = hash(
            'sha256',
            strtolower(trim($validated['email'])),
        );

        try {
            $result = $this->authService->login(
                email:    $resolvedEmail,
                password: $validated['password'],
                remember: $validated['remember'] ?? false,
                tenantId: $effectiveTenantId,
                mfaChallengeToken: $validated['mfa_challenge_token'] ?? null,
                mfaCode: $validated['mfa_code'] ?? null,
            );
        } catch (\Throwable $e) {
            // Log masked identifiers only; exception messages may contain secrets.
            Log::info('Login attempt failed', [
                'identifier_masked' => $this->maskIdentifier($validated['email']),
                'identifier_hash'   => $identifierHash,
                'ip'                => $request->ip(),
                'user_agent'        => $request->userAgent(),
                'exception_class'   => $e::class,
            ]);

            throw $e;
        }

        if (($result['mfa_required'] ?? false) === true) {
            if ($isAndroidClient) {
                $deviceSessions->bindLoginChallenge(
                    $result['challenge_token'],
                    $result['user'],
                    $effectiveTenantId,
                    $deviceContext['device_installation_id'],
                );
            }
            return response()->json([
                'success' => true,
                'data' => [
                    'mfa_required' => true,
                    'challenge_token' => $result['challenge_token'],
                    'methods' => ['totp', 'recovery_code'],
                ],
            ]);
        }

        $result['user']->recordSuccessfulLogin((string) $request->ip());

        $mobileSession = null;
        if ($isAndroidClient) {
            $mobileSession = $deviceSessions->establish(
                $result['user'],
                $result['token'],
                $deviceContext,
                isset($effectiveTenantId) ? (int) $effectiveTenantId : null,
            );
            if (isset($validated['mfa_challenge_token'])) {
                $deviceSessions->consumeLoginChallenge($validated['mfa_challenge_token']);
            }
        }

        Log::info('Login attempt succeeded', [
            'identifier_masked' => $this->maskIdentifier($validated['email']),
            'identifier_hash'   => $identifierHash,
            'user_id'           => $result['user']->id,
            'ip'                => $request->ip(),
        ]);

        $response = response()->json([
            'success' => true,
            'data'    => [
                'user'       => $result['user']->only(['id', 'name', 'email', 'locale', 'default_tenant_id', 'must_change_password']),
                'token'      => $mobileSession['token'] ?? $result['token'],
                'token_type' => 'Bearer',
                ...($mobileSession !== null ? ['session_id' => $mobileSession['session_id'], 'expires_at' => $mobileSession['expires_at']] : []),
            ],
        ]);

        return $mobileSession !== null ? $response : $this->withSsoTokenCookie($response, $request, $result['token']);
    }

    /**
     * Request an OTP for returning-user login. The response is deliberately
     * indistinguishable for unknown, inactive, first-login, or undeliverable
     * accounts to prevent account enumeration.
     */
    public function requestLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'tenant_id' => ['sometimes', 'integer', 'exists:tenants,id'],
            'channel' => ['required', 'string', 'in:email,sms'],
            'client_type' => ['sometimes', 'string', 'in:android'],
            'device_installation_id' => ['required_if:client_type,android', 'string', 'min:16', 'max:128'],
        ]);

        $trustedTenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $trustedTenantId = is_numeric($trustedTenantId) && (int) $trustedTenantId > 0 ? (int) $trustedTenantId : null;
        $requestedTenantId = isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : $trustedTenantId;
        try {
            $resolution = $this->identifierResolver->resolve($validated['identifier'], $requestedTenantId);
        } catch (AuthenticationException) {
            $resolution = null;
        }
        $challengeToken = bin2hex(random_bytes(32));

        if (is_array($resolution) && ($resolution['user'] ?? null) instanceof CoreUser
            && $resolution['user']->last_login_at !== null) {
            $tenantId = (int) $resolution['tenant_id'];
            $context = ['tenant_id' => (string) $tenantId];
            if (($validated['client_type'] ?? null) === 'android') {
                $context['device_installation_id'] = $validated['device_installation_id'];
            }

            try {
                $challenge = app(AdaptiveStepUpService::class)->issueOtp(
                    $resolution['user'],
                    $tenantId,
                    'login',
                    $validated['channel'],
                    $context,
                );
                $challengeToken = $challenge['challenge_token'];
            } catch (\Throwable $exception) {
                // Return the same response shape; do not disclose account or channel state.
                Log::notice('Returning-user OTP login challenge could not be issued', [
                    'user_id' => $resolution['user']->getKey(),
                    'channel' => $validated['channel'],
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'challenge_required' => true,
                'challenge_token' => $challengeToken,
                'methods' => ['otp'],
            ],
        ]);
    }

    /**
     * Authenticate a returning user with OTP or Google Authenticator alone.
     * First-time authentication is always routed through password login.
     */
    public function loginWithAuthenticator(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'tenant_id' => ['sometimes', 'integer', 'exists:tenants,id'],
            'authenticator' => ['required', 'string', 'in:otp,google_authenticator'],
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'challenge_token' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'client_type' => ['sometimes', 'string', 'in:android'],
            'device_installation_id' => ['required_if:client_type,android', 'string', 'min:16', 'max:128'],
            'device_label' => ['sometimes', 'string', 'max:100'],
            'app_version' => ['sometimes', 'string', 'max:40'],
        ]);

        $trustedTenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $trustedTenantId = is_numeric($trustedTenantId) && (int) $trustedTenantId > 0 ? (int) $trustedTenantId : null;
        $requestedTenantId = isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : $trustedTenantId;
        $resolution = $this->identifierResolver->resolve($validated['identifier'], $requestedTenantId);

        if (! is_array($resolution) || ! ($resolution['user'] ?? null) instanceof CoreUser
            || $resolution['user']->last_login_at === null) {
            throw new AuthenticationException('Invalid identifier or authenticator.', 'AUTH_INVALID_CREDENTIALS', 401);
        }

        $user = $resolution['user'];
        $tenantId = (int) $resolution['tenant_id'];
        $context = ['tenant_id' => (string) $tenantId];
        $isAndroidClient = ($validated['client_type'] ?? null) === 'android';
        $deviceContext = $isAndroidClient ? [
            'device_installation_id' => $validated['device_installation_id'],
            'device_label' => $validated['device_label'] ?? null,
            'app_version' => $validated['app_version'] ?? null,
        ] : null;
        if ($isAndroidClient) {
            $context['device_installation_id'] = $deviceContext['device_installation_id'];
        }

        $stepUp = app(AdaptiveStepUpService::class);
        $grant = $stepUp->verify(
            $user,
            $tenantId,
            'login',
            $context,
            $validated['authenticator'],
            $validated['code'],
            $validated['challenge_token'] ?? null,
        );

        if (! is_string($grant) || ! $stepUp->consumeGrant($user, $tenantId, 'login', $context, $grant)) {
            throw new AuthenticationException('Invalid identifier or authenticator.', 'AUTH_INVALID_CREDENTIALS', 401);
        }

        $user->recordSuccessfulLogin((string) $request->ip());
        $token = $user->createToken('auth_token', ['*'])->plainTextToken;
        $mobileSession = null;

        if ($isAndroidClient) {
            $mobileSession = app(DeviceSessionService::class)->establish(
                $user,
                $token,
                $deviceContext,
                $tenantId,
            );
            $token = $mobileSession['token'];
        }

        Log::info('Returning-user authenticator login succeeded', [
            'identifier_hash' => hash('sha256', strtolower(trim($validated['identifier']))),
            'user_id' => $user->getKey(),
            'authenticator' => $validated['authenticator'],
            'ip' => $request->ip(),
        ]);

        $response = response()->json([
            'success' => true,
            'data' => [
                'user' => $user->only(['id', 'name', 'email', 'locale', 'default_tenant_id']),
                'token' => $token,
                'token_type' => 'Bearer',
                ...($mobileSession !== null ? [
                    'session_id' => $mobileSession['session_id'],
                    'expires_at' => $mobileSession['expires_at'],
                ] : []),
            ],
        ]);

        return $mobileSession !== null ? $response : $this->withSsoTokenCookie($response, $request, $token);
    }

    /**
     * Resume an already recognized Android device with its enrolled PIN.
     * First authentication always goes through the password login endpoint.
     */
    public function loginWithPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'pin' => ['required', 'string', 'regex:/^\d{6}$/'],
            'device_installation_id' => ['required', 'string', 'min:16', 'max:128'],
            'tenant_id' => ['sometimes', 'integer', 'exists:tenants,id'],
        ]);

        $trustedTenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $trustedTenantId = is_numeric($trustedTenantId) && (int) $trustedTenantId > 0 ? (int) $trustedTenantId : null;
        $tenantId = isset($validated['tenant_id']) ? (int) $validated['tenant_id'] : $trustedTenantId;
        $resolution = $this->identifierResolver->resolve($validated['identifier'], $tenantId);

        if (! is_array($resolution) || ! $resolution['user'] instanceof CoreUser) {
            throw new AuthenticationException('Invalid identifier or authenticator.', 'AUTH_INVALID_CREDENTIALS', 401);
        }

        $user = $resolution['user'];
        if ($user->last_login_at === null) {
            throw new AuthenticationException('Invalid identifier or authenticator.', 'AUTH_INVALID_CREDENTIALS', 401);
        }

        $session = app(DeviceSessionService::class)->resumeWithPin(
            $user,
            (int) $resolution['tenant_id'],
            $validated['device_installation_id'],
            $validated['pin'],
        );

        if ($session === null) {
            throw new AuthenticationException('Invalid identifier or authenticator.', 'AUTH_INVALID_CREDENTIALS', 401);
        }

        $user->recordSuccessfulLogin((string) $request->ip());

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $user->only(['id', 'name', 'email', 'locale', 'default_tenant_id']),
                ...$session,
            ],
        ]);
    }

    /**
     * List only the authenticated user's recognized device sessions.
     */
    public function deviceSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof CoreUser, 401);
        $token = $user->currentAccessToken();

        return response()->json([
            'success' => true,
            'data' => [
                'sessions' => app(DeviceSessionService::class)->listFor(
                    $user,
                    $token instanceof PersonalAccessToken ? $token->getKey() : null,
                ),
            ],
        ]);
    }

    /**
     * Revoke one recognized device session owned by the authenticated user.
     */
    public function revokeDeviceSession(Request $request, string $sessionId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof CoreUser, 401);
        abort_unless((bool) preg_match('/^[0-9a-f-]{36}$/i', $sessionId), 404);
        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? $currentToken->getKey() : null;
        app(DeviceSessionService::class)->revoke($user, $sessionId, $currentTokenId);

        return response()->json(['success' => true, 'data' => ['revoked' => true]]);
    }

    /**
     * Issue a short-lived OTP challenge for a registered sensitive action.
     * Delivery is restricted to an already verified email address or phone.
     */
    public function requestStepUpChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'max:100'],
            'channel' => ['required', 'string', 'in:email,sms'],
            'context' => ['required', 'array'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($user->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified tenant membership is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $challenge = app(AdaptiveStepUpService::class)->issueOtp(
            $user,
            $tenantId,
            $validated['action'],
            $validated['channel'],
            $validated['context'],
        );

        return response()->json(['success' => true, 'data' => $challenge]);
    }

    /**
     * Verify OTP or Google Authenticator proof and issue a single-use grant.
     * Critical operations additionally require a password or recognized PIN.
     */
    public function verifyStepUpChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'max:100'],
            'context' => ['required', 'array'],
            'authenticator' => ['required', 'string', 'in:otp,google_authenticator'],
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'challenge_token' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'knowledge_factor_type' => ['sometimes', 'nullable', 'string', 'in:password,pin'],
            'knowledge_proof' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($user->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified tenant membership is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $grant = app(AdaptiveStepUpService::class)->verify(
            $user,
            $tenantId,
            $validated['action'],
            $validated['context'],
            $validated['authenticator'],
            $validated['code'],
            $validated['challenge_token'] ?? null,
            $validated['knowledge_factor_type'] ?? null,
            $validated['knowledge_proof'] ?? null,
        );

        if (! is_string($grant)) {
            throw new AuthenticationException('The additional authentication proof is invalid or expired.', 'AUTH_STEP_UP_INVALID', 401);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'step_up_token' => $grant,
                'expires_in' => max(1, (int) config('auth-step-up.grant_expiry_minutes', 5)) * 60,
                'single_use' => true,
            ],
        ]);
    }

    /**
     * Enroll a PIN only for the currently authenticated Android device.
     * The route requires an identity_change step-up grant before this runs.
     */
    public function enrollDevicePin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'pin' => ['required', 'string', 'regex:/^\\d{6}$/'],
            'pin_confirmation' => ['required', 'same:pin'],
        ]);

        $user = $request->user();
        $token = $user?->currentAccessToken();
        if (! $user instanceof CoreUser || ! $token instanceof PersonalAccessToken
            || ! app(DeviceSessionService::class)->isMobileToken($token)) {
            throw new AuthenticationException('A recognized Android device session is required.', 'AUTH_DEVICE_SESSION_REQUIRED', 403);
        }

        $session = app(DeviceSessionService::class)->validateToken($user, $token);
        if ($session === null || ! hash_equals($session->public_id, $validated['session_id'])) {
            throw new AuthenticationException('The requested device session is not current.', 'AUTH_DEVICE_SESSION_INVALID', 403);
        }

        app(DeviceSessionService::class)->enrollPin($user, $session->public_id, $validated['pin']);

        return response()->json(['success' => true, 'data' => ['pin_enrolled' => true]]);
    }

    /**
     * Register a new user.
     *
     * Accepts Ethiopian bilingual name components directly (see the
     * class docblock) and forwards them to the authentication
     * service. The legacy single-string `name` field remains accepted
     * for backward compatibility.
     *
     * On success, the user is automatically logged in. The optional
     * `remember` flag is honored for that auto-login, matching the
     * login endpoint's behavior.
     *
     * Duplicate email detection is delegated to the service layer;
     * this controller deliberately omits `unique:users,email` so the
     * service can raise the contract-specific 409 AUTH_EMAIL_TAKEN
     * error.
     *
     * @param  Request $request
     * @return JsonResponse
     *
     * @throws ValidationException       when input is missing or malformed
     * @throws AuthenticationException   when the email is already taken
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Legacy single-field name. Optional if structured name is given.
            'name'                => ['sometimes', 'string', 'max:255'],

            // Structured bilingual name components (Ethiopian naming convention).
            // `first_name_en` is required unless at least one alternate
            // identifier (first_name_am or the legacy `name`) is provided.
            'first_name_en'       => ['required_without_all:first_name_am,name', 'string', 'max:100'],
            'first_name_am'       => ['nullable', 'string', 'max:100'],
            'father_name_en'      => ['nullable', 'string', 'max:100'],
            'father_name_am'      => ['nullable', 'string', 'max:100'],
            'grandfather_name_en' => ['nullable', 'string', 'max:100'],
            'grandfather_name_am' => ['nullable', 'string', 'max:100'],

            // Contact and authentication.
            'email'               => ['required', 'string', 'email', 'max:255'],
            'password'            => ['required', 'string', 'min:6', 'confirmed'],
            'locale'              => ['sometimes', 'string', 'in:am,en'],
            'tenant_id'           => ['sometimes', 'integer', 'exists:tenants,id'],
            'remember'            => ['sometimes', 'boolean'],
        ]);

        /*
         * Compose a single-string `name` from the structured fields
         * when the caller did not send the legacy field.
         *
         * Preference order per component follows the ARNA
         * Amharic-first policy: use Amharic when present, fall back
         * to English. The order matters — for a user who supplies
         * both, the Amharic name is what ARNA stores as the primary
         * display name, and the English name is a secondary
         * identifier.
         */
        $structuredName = implode(' ', array_filter([
            $validated['first_name_am']       ?? $validated['first_name_en']       ?? null,
            $validated['father_name_am']      ?? $validated['father_name_en']      ?? null,
            $validated['grandfather_name_am'] ?? $validated['grandfather_name_en'] ?? null,
        ]));

        $name = $validated['name'] ?? $structuredName;

        /*
         * Collect the structured bilingual fields for the service.
         * These travel inside `additionalData`, which the service
         * already accepts as an array. Nulls are filtered out so the
         * service receives only the fields the user actually
         * supplied — a null `father_name_am` is different from an
         * empty string `father_name_am`, and the service preserves
         * that distinction when writing to the database.
         */
        $additionalData = array_filter([
            'locale'              => $validated['locale']              ?? null,
            'first_name_en'       => $validated['first_name_en']       ?? null,
            'first_name_am'       => $validated['first_name_am']       ?? null,
            'father_name_en'      => $validated['father_name_en']      ?? null,
            'father_name_am'      => $validated['father_name_am']      ?? null,
            'grandfather_name_en' => $validated['grandfather_name_en'] ?? null,
            'grandfather_name_am' => $validated['grandfather_name_am'] ?? null,
        ], static fn ($value) => $value !== null);

        $user = $this->authService->register(
            name:           $name,
            email:          $validated['email'],
            password:       $validated['password'],
            additionalData: $additionalData,
            tenantId:       $validated['tenant_id'] ?? null,
        );

        /*
         * Automatically log the user in after registration. The
         * `remember` flag mirrors the login endpoint; when omitted
         * the default (no remember) applies.
         */
        $result = $this->authService->login(
            email:    $validated['email'],
            password: $validated['password'],
            remember: $validated['remember'] ?? false,
            tenantId: $validated['tenant_id'] ?? null,
        );

        Log::info('User registered and auto-logged-in', [
            'user_id'         => $user->id,
            'identifier_hash' => hash('sha256', strtolower($validated['email'])),
            'ip'              => $request->ip(),
        ]);

        $response = response()->json([
            'success' => true,
            'message' => 'Registration successful.',
            'data'    => [
                'user'       => $result['user']->only(['id', 'name', 'email', 'locale', 'default_tenant_id']),
                'token'      => $result['token'],
                'token_type' => 'Bearer',
            ],
        ], 201);

        return $this->withSsoTokenCookie($response, $request, $result['token']);
    }

    /**
     * Begin TOTP enrollment for the currently authenticated account.
     * The authenticator secret is returned only to this authenticated caller.
     */
    public function beginTotpEnrollment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'current_mfa_code' => ['sometimes', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
        ]);
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication required.']], 401);
        }

        if (! Hash::check($validated['password'], $user->password)) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_INVALID_CREDENTIALS', 'message' => 'Current password is invalid.']], 401);
        }

        try {
            $enrollment = $this->totpMfaService->beginEnrollment(
                $user,
                $validated['current_mfa_code'] ?? null
            );
        } catch (\RuntimeException) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_MFA_INVALID',
                    'message' => 'Current MFA proof is required to replace an enabled authenticator.',
                ],
            ], 401);
        }

        Log::info('TOTP MFA enrollment started', ['user_id' => $user->id]);

        return response()->json(['success' => true, 'data' => $enrollment]);
    }

    /**
     * Confirm TOTP enrollment and return one-time recovery codes.
     */
    public function confirmTotpEnrollment(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'regex:/^\\d{6}$/']]);
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication required.']], 401);
        }

        $codes = $this->totpMfaService->confirmEnrollment($user, $validated['code']);
        if ($codes === null) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_MFA_INVALID', 'message' => 'Invalid TOTP code or no pending enrollment.']], 422);
        }

        Log::info('TOTP MFA enabled', ['user_id' => $user->id]);

        return response()->json([
            'success' => true,
            'data' => [
                'mfa_enabled' => true,
                'recovery_codes' => $codes,
                'recovery_codes_notice' => 'Store these codes securely. They are shown only once.',
            ],
        ]);
    }

    /**
     * Return MFA state without exposing active or pending authenticator secrets.
     */
    public function totpStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication required.']], 401);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'mfa_enabled' => $this->totpMfaService->isEnabled($user),
                'enabled_at' => $user->totp_enabled_at?->toIso8601String(),
                'pending_enrollment' => is_string($user->totp_pending_secret) && $user->totp_pending_secret !== '',
                'recovery_codes_remaining' => $this->totpMfaService->recoveryCodesRemaining($user),
            ],
        ])->header('Cache-Control', 'no-store, max-age=0, private');
    }

    /**
     * Rotate recovery codes after a valid current TOTP or unused recovery code.
     * New plaintext codes are returned once and are never logged.
     */
    public function regenerateTotpRecoveryCodes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
        ]);
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication required.']], 401);
        }

        $codes = $this->totpMfaService->regenerateRecoveryCodes($user, $validated['code']);
        if ($codes === null) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_MFA_INVALID', 'message' => 'A valid current authenticator or unused recovery code is required.']], 422);
        }

        Log::warning('TOTP recovery codes rotated', ['user_id' => $user->id, 'count' => count($codes)]);

        return response()->json([
            'success' => true,
            'data' => [
                'recovery_codes' => $codes,
                'recovery_codes_notice' => 'Store these codes securely. They are shown only once.',
            ],
        ])->header('Cache-Control', 'no-store, max-age=0, private');
    }

    /**
     * Disable TOTP only after validating a current authenticator code.
     */
    public function disableTotp(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'regex:/^\\d{6}$/']]);
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication required.']], 401);
        }

        if (! $this->totpMfaService->disable($user, $validated['code'])) {
            return response()->json(['success' => false, 'error' => ['code' => 'AUTH_MFA_INVALID', 'message' => 'Invalid TOTP code.']], 422);
        }

        Log::warning('TOTP MFA disabled', ['user_id' => $user->id]);

        return response()->json(['success' => true, 'data' => ['mfa_enabled' => false]]);
    }

    // =========================================================================
    // Logout / Refresh
    // =========================================================================

    /**
     * Log out the currently authenticated user.
     *
     * Performs three redundant deletions for reliability:
     *   1. Explicit ID-based deletion of the incoming bearer token.
     *   2. Bulk revocation (and cache blacklisting) via the service.
     *   3. Clearing of the auth guard cache.
     *
     * The redundancy is deliberate. Each of the three mechanisms has
     * failed in production Laravel deployments at some point in the
     * past: the ID-based deletion fails if the token format changes;
     * the service revocation fails if the user object is stale; the
     * guard-cache clear fails if the auth manager has been swapped.
     * Any one of the three succeeding is enough to log the user out
     * cleanly. All three run in the same request.
     *
     * @param  Request $request
     * @return JsonResponse
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user?->currentAccessToken();

        if ($user instanceof CoreUser && $currentToken instanceof PersonalAccessToken
            && app(DeviceSessionService::class)->isMobileToken($currentToken)) {
            app(DeviceSessionService::class)->logoutCurrent($user, $currentToken);
        } else {
            $this->deleteIncomingBearerToken($request);
            if ($user !== null) {
                $this->authService->logout($user, revokeTokens: true);
            }
        }

        try {
            app('auth')->forgetGuards();
        } catch (\Throwable $e) {
            /*
             * The forgetGuards() call is a defensive measure that
             * rarely fails. When it does — typically because the
             * auth manager has been substituted in a testing or
             * custom configuration — the logout itself has already
             * succeeded via the previous two steps. Log at DEBUG
             * because this is a diagnostic signal, not a failure
             * that requires intervention.
             */
            Log::debug('Failed to forget auth guards on logout', [
                'error' => $e->getMessage(),
            ]);
        }

        Log::debug('User logged out', [
            'user_id' => $user?->id,
        ]);

        $response = response()->json([
            'success' => true,
            'message' => 'Successfully logged out.',
        ]);

        return $this->expireSsoTokenCookie($response, $request);
    }

    /**
     * Refresh the user's authentication token.
     *
     * Revokes the incoming bearer token and every other token, then
     * issues a fresh one. The old token becomes unusable
     * immediately.
     *
     * The endpoint is idempotent — calling it twice in succession
     * produces two different tokens, both valid, with the second
     * one being the only valid one after the second call returns.
     * The frontend uses this endpoint when the current token is
     * nearing its expiration (SANCTUM_TOKEN_EXPIRATION, default 7
     * days).
     *
     * @param  Request $request
     * @return JsonResponse
     */
    public function refreshToken(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            /*
             * The auth middleware should have prevented this — a
             * refresh request without a user never reaches the
             * controller under normal routing. This branch exists as
             * a defensive check for route misconfiguration.
             */
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_UNAUTHENTICATED',
                    'message' => 'Not authenticated.',
                ],
            ], 401);
        }

        $currentToken = $user->currentAccessToken();
        if ($user instanceof CoreUser && $currentToken instanceof PersonalAccessToken
            && app(DeviceSessionService::class)->isMobileToken($currentToken)) {
            return response()->json([
                'success' => true,
                'data' => app(DeviceSessionService::class)->refresh($user, $currentToken),
            ]);
        }

        $this->deleteIncomingBearerToken($request);

        $newToken = $this->authService->refreshToken($user);

        $response = response()->json([
            'success' => true,
            'data'    => [
                'token'      => $newToken,
                'token_type' => 'Bearer',
            ],
        ]);

        return $this->withSsoTokenCookie($response, $request, $newToken);
    }

    // =========================================================================
    // Password Reset
    // =========================================================================

    /**
     * Send a password reset link to the given email address.
     *
     * The response is neutral — it does not distinguish between an
     * email that is registered and one that is not. See the class
     * docblock §"Password reset neutrality".
     *
     * -----------------------------------------------------------------------------
     * Laravel's Password::* status enumeration
     * -----------------------------------------------------------------------------
     * The service's sendPasswordResetLink() returns one of Laravel's
     * Password broker status constants. This controller handles each
     * as follows:
     *
     *   Password::RESET_LINK_SENT      — success. The email was
     *                                    registered and a reset link
     *                                    was dispatched. Neutral
     *                                    response returned.
     *
     *   Password::INVALID_USER         — the email was not
     *                                    registered. Neutral
     *                                    response returned (identical
     *                                    to RESET_LINK_SENT from the
     *                                    client's perspective).
     *
     *   Password::RESET_THROTTLED      — the user has requested a
     *                                    reset too recently. Neutral
     *                                    response returned. Logged
     *                                    at WARNING because this is a
     *                                    signal that either the user
     *                                    is stuck or an attacker is
     *                                    probing.
     *
     *   Anything else                  — an unexpected broker status
     *                                    (typically a transport
     *                                    failure). Neutral response
     *                                    returned. Logged at WARNING.
     *
     * In every case, the HTTP response is 200 with the same body.
     * The only difference is what gets written to the log.
     *
     * @param  Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function sendPasswordResetLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required_without:identifier', 'nullable', 'string', 'max:255'],
            'identifier' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'channel' => ['sometimes', 'string', 'in:email,sms'],
        ]);

        $identifier = trim((string) ($validated['identifier'] ?? $validated['email'] ?? ''));
        $channel = $validated['channel'] ?? (filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'sms');
        $challengeToken = bin2hex(random_bytes(32));
        $user = $this->resolveRecoveryUser($identifier);

        if ($user instanceof CoreUser && $user->is_active) {
            $context = ['identifier_hash' => hash('sha256', strtolower($identifier))];
            $tenantId = is_numeric($user->default_tenant_id) ? (int) $user->default_tenant_id : null;

            try {
                $challenge = app(AdaptiveStepUpService::class)->issueOtp(
                    $user,
                    $tenantId,
                    'password_recovery',
                    $channel,
                    $context,
                );
                $challengeToken = $challenge['challenge_token'];
            } catch (\Throwable $exception) {
                // Keep the response uniform for unknown accounts and unavailable channels.
                Log::notice('Password recovery challenge could not be issued', [
                    'identifier_hash' => hash('sha256', strtolower($identifier)),
                    'channel' => $channel,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'challenge_required' => true,
                'challenge_token' => $challengeToken,
                'message' => 'If an account with a verified recovery method exists, a verification code has been sent.',
            ],
        ]);
    }

    /**
     * Reset the user's password using a token.
     *
     * The response is neutral — it does not distinguish between an
     * invalid token and an unknown email. See the class docblock
     * §"Password reset neutrality".
     *
     * Every failure mode produces the same 422 VALIDATION_ERROR with
     * the same message ("passwords.token"), so the client cannot
     * distinguish the reason. The Laravel status code is logged at
     * INFO for operational diagnosis.
     *
     * @param  Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required_without:identifier', 'nullable', 'string', 'max:255'],
            'identifier' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'authenticator' => ['required', 'string', 'in:otp,google_authenticator'],
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'challenge_token' => ['required_if:authenticator,otp', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);

        $identifier = trim((string) ($validated['identifier'] ?? $validated['email'] ?? ''));
        $user = $this->resolveRecoveryUser($identifier);
        if (! $user instanceof CoreUser || ! $user->is_active) {
            throw ValidationException::withMessages([
                'identifier' => [__('passwords.token')],
            ]);
        }

        $tenantId = is_numeric($user->default_tenant_id) ? (int) $user->default_tenant_id : null;
        $context = ['identifier_hash' => hash('sha256', strtolower($identifier))];
        $stepUp = app(AdaptiveStepUpService::class);
        $grant = $stepUp->verify(
            $user,
            $tenantId,
            'password_recovery',
            $context,
            $validated['authenticator'],
            $validated['code'],
            $validated['challenge_token'] ?? null,
        );

        if (! is_string($grant)
            || ! $stepUp->consumeGrant($user, $tenantId, 'password_recovery', $context, $grant)) {
            Log::info('Password recovery verification failed', [
                'identifier_hash' => hash('sha256', strtolower($identifier)),
                'ip' => $request->ip(),
            ]);
            throw ValidationException::withMessages([
                'identifier' => [__('passwords.token')],
            ]);
        }

        $user->forceFill(['password' => Hash::make($validated['password']), 'must_change_password' => false, 'password_changed_at' => now()])->save();
        app(DeviceSessionService::class)->revokeAllForUser($user, 'password_recovery');

        Log::info('Password recovery completed', [
            'identifier_hash' => hash('sha256', strtolower($identifier)),
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'password_reset' => true,
                'login_required' => true,
            ],
            'message' => 'Password has been reset. Please sign in again.',
        ]);
    }

    /**
     * Issue a one-time Laravel password-broker token for another account.
     *
     * This is deliberately restricted to a platform super-administrator and
     * a target-bound critical-action grant (two distinct factors). The token
     * is returned once to the administrator for secure out-of-band delivery;
     * it is never logged or sent to an unverified contact channel.
     */
    public function issueAdministratorRecoveryToken(Request $request, string $userId): JsonResponse
    {
        $validated = $request->validate([
            'step_up_token' => ['sometimes', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
        ]);

        $actor = $request->user();
        if (! $actor instanceof CoreUser || ! $actor->hasRole('super_admin')) {
            throw new AuthenticationException('Platform super-administrator access is required.', 'AUTH_ROLE_DENIED', 403);
        }

        $target = CoreUser::query()->whereKey($userId)->where('is_active', true)->first();
        if (! $target instanceof CoreUser || (string) $target->getKey() === (string) $actor->getKey()) {
            throw ValidationException::withMessages([
                'user_id' => ['An active, different target account is required.'],
            ]);
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($actor->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $actor->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified administrator tenant context is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $context = ['target_user_id' => (string) $target->getKey()];
        $grant = (string) ($request->header('X-ARNA-Step-Up-Token')
            ?? $validated['step_up_token']
            ?? '');

        if (! app(AdaptiveStepUpService::class)->consumeGrant(
            $actor,
            $tenantId,
            'critical_admin_action',
            $context,
            $grant,
        )) {
            throw new AuthenticationException('A target-bound, two-factor administrator approval is required.', 'AUTH_STEP_UP_REQUIRED', 403);
        }

        $token = Password::broker('users')->createToken($target);

        Log::warning('Administrator recovery token issued', [
            'actor_user_id' => $actor->getKey(),
            'target_user_id' => $target->getKey(),
            'tenant_id' => $tenantId,
            'ip' => $request->ip(),
        ]);

        app(SecurityEventService::class)->log(
            'administrator.password_recovery.issued',
            [
                'user_id' => $actor->getKey(),
                'target_user_id' => $target->getKey(),
                'tenant_id' => $tenantId,
                'ip' => $request->ip(),
            ],
            'warning',
            'A platform administrator issued a single-use password recovery token.',
        );

        return response()->json([
            'success' => true,
            'data' => [
                'email' => $target->email,
                'recovery_token' => $token,
                'expires_in_minutes' => (int) config('auth.passwords.users.expire', 60),
                'single_use' => true,
                'delivery_notice' => 'Deliver this token to the account holder through a separately verified secure channel. It is shown only once.',
            ],
        ], 200, [
            'Cache-Control' => 'no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Redeem an administrator-issued, expiring Laravel password-broker token.
     * The broker enforces token hashing, expiry and single use.
     */
    public function completeAdministratorRecovery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'password_confirmation' => ['required', 'string', 'min:6'],
        ]);

        $normalizedEmail = strtolower(trim($validated['email']));
        $activeTarget = CoreUser::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->where('is_active', true)
            ->first();

        if (! $activeTarget instanceof CoreUser) {
            throw ValidationException::withMessages([
                'token' => [__('passwords.token')],
            ]);
        }

        $status = Password::broker('users')->reset(
            [
                'email' => $normalizedEmail,
                'token' => $validated['token'],
                'password' => $validated['password'],
                'password_confirmation' => $validated['password_confirmation'],
            ],
            function (CoreUser $user, string $password): void {
                $user->forceFill(['password' => Hash::make($password), 'must_change_password' => false, 'password_changed_at' => now()])->save();
                $user->recordPasswordChange();
                app(DeviceSessionService::class)->revokeAllForUser($user, 'administrator_password_recovery');
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            Log::notice('Administrator recovery token redemption rejected', [
                'email_hash' => hash('sha256', strtolower(trim($validated['email']))),
                'broker_status' => $status,
                'ip' => $request->ip(),
            ]);

            throw ValidationException::withMessages([
                'token' => [__('passwords.token')],
            ]);
        }

        Log::warning('Administrator-assisted password recovery completed', [
            'email_hash' => hash('sha256', strtolower(trim($validated['email']))),
            'ip' => $request->ip(),
        ]);

        app(SecurityEventService::class)->log(
            'administrator.password_recovery.completed',
            [
                'user_id' => $activeTarget->getKey(),
                'email_hash' => hash('sha256', $normalizedEmail),
                'ip' => $request->ip(),
            ],
            'warning',
            'An account holder completed administrator-assisted password recovery.',
        );

        return response()->json([
            'success' => true,
            'data' => ['password_reset' => true, 'login_required' => true],
            'message' => 'Password has been reset. Please sign in again.',
        ]);
    }

    /**
     * Start a self-service login-identity change after checking the proposed
     * value and binding the step-up challenge to its normalized hash.
     */
    public function requestIdentityChangeChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'field' => ['required', 'string', 'in:email,username,mobile_number'],
            'value' => ['required', 'string', 'max:255'],
            'channel' => ['required', 'string', 'in:email,sms'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($user->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified tenant membership is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $normalized = $this->normalizeIdentityChangeValue($validated['field'], $validated['value']);
        $this->assertIdentityValueAvailable($user, $validated['field'], $normalized);

        $context = [
            'identity_type' => $validated['field'],
            'new_value_hash' => hash('sha256', $normalized),
        ];
        $challenge = app(AdaptiveStepUpService::class)->issueOtp(
            $user,
            $tenantId,
            'identity_change',
            $validated['channel'],
            $context,
        );

        return response()->json(['success' => true, 'data' => $challenge]);
    }

    /**
     * Verify identity-change proof using the server-normalized proposed value.
     */
    public function verifyIdentityChangeChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'field' => ['required', 'string', 'in:email,username,mobile_number'],
            'value' => ['required', 'string', 'max:255'],
            'authenticator' => ['required', 'string', 'in:otp,google_authenticator'],
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'challenge_token' => ['required_if:authenticator,otp', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'knowledge_factor_type' => ['sometimes', 'nullable', 'string', 'in:password,pin'],
            'knowledge_proof' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($user->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified tenant membership is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $normalized = $this->normalizeIdentityChangeValue($validated['field'], $validated['value']);
        $this->assertIdentityValueAvailable($user, $validated['field'], $normalized);
        $context = [
            'identity_type' => $validated['field'],
            'new_value_hash' => hash('sha256', $normalized),
        ];

        $grant = app(AdaptiveStepUpService::class)->verify(
            $user,
            $tenantId,
            'identity_change',
            $context,
            $validated['authenticator'],
            $validated['code'],
            $validated['challenge_token'] ?? null,
            $validated['knowledge_factor_type'] ?? null,
            $validated['knowledge_proof'] ?? null,
        );

        if (! is_string($grant)) {
            throw new AuthenticationException('The additional authentication proof is invalid or expired.', 'AUTH_STEP_UP_INVALID', 401);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'step_up_token' => $grant,
                'expires_in' => max(1, (int) config('auth-step-up.grant_expiry_minutes', 5)) * 60,
                'single_use' => true,
            ],
        ]);
    }

    /**
     * Apply an email, username or mobile-number change only after the
     * matching OTP/TOTP grant has been consumed. Employee, shareholder and
     * wallet identifiers remain controlled by their owning domains.
     */
    public function changeIdentity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'field' => ['required', 'string', 'in:email,username,mobile_number'],
            'value' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($user->default_tenant_id ?? 0);
        if ($tenantId < 1 || ! $user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException('A verified tenant membership is required.', 'AUTH_TENANT_CONTEXT_REQUIRED', 403);
        }

        $normalized = $this->normalizeIdentityChangeValue($validated['field'], $validated['value']);
        $this->assertIdentityValueAvailable($user, $validated['field'], $normalized);
        $context = [
            'identity_type' => $validated['field'],
            'new_value_hash' => hash('sha256', $normalized),
        ];
        $grant = (string) ($request->header('X-ARNA-Step-Up-Token') ?? $request->input('step_up_token', ''));

        if (! app(AdaptiveStepUpService::class)->consumeGrant($user, $tenantId, 'identity_change', $context, $grant)) {
            throw new AuthenticationException('Additional authentication is required for this identity change.', 'AUTH_STEP_UP_REQUIRED', 403);
        }

        $attributes = match ($validated['field']) {
            'email' => ['email' => $normalized, 'email_verified_at' => null],
            'username' => ['username' => $normalized],
            'mobile_number' => [
                'phone' => $normalized,
                'phone_verified_at' => null,
                'phone_verified_phone_hash' => null,
            ],
        };

        $user->forceFill($attributes)->save();

        if ($validated['field'] === 'email') {
            $user->sendEmailVerificationNotification();
        }

        app(DeviceSessionService::class)->revokeAllForUser($user, 'identity_change');

        Log::info('ARNA login identity changed', [
            'user_id' => $user->getKey(),
            'identity_type' => $validated['field'],
            'new_value_hash' => hash('sha256', $normalized),
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'identity_updated' => true,
                'field' => $validated['field'],
                'verification_required' => in_array($validated['field'], ['email', 'mobile_number'], true),
                'login_required' => true,
            ],
        ]);
    }

    private function normalizeIdentityChangeValue(string $field, string $value): string
    {
        $value = trim($value);

        if ($field === 'email') {
            $normalized = strtolower($value);
            if (! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['value' => ['A valid email address is required.']]);
            }

            return $normalized;
        }

        if ($field === 'username') {
            $normalized = strtolower($value);
            if (! preg_match('/^[a-z0-9._-]{3,50}$/', $normalized)) {
                throw ValidationException::withMessages(['value' => ['Username must be 3–50 characters using letters, numbers, dot, underscore or hyphen.']]);
            }

            return $normalized;
        }

        if (! preg_match('/^\\+[1-9][0-9]{7,14}$/', $value)) {
            throw ValidationException::withMessages(['value' => ['Mobile number must use international E.164 format.']]);
        }

        return $value;
    }

    private function assertIdentityValueAvailable(CoreUser $user, string $field, string $value): void
    {
        $column = match ($field) {
            'email' => 'email',
            'username' => 'username',
            'mobile_number' => 'phone',
        };

        $query = CoreUser::query()->where('id', '!=', $user->getKey());
        if (in_array($field, ['email', 'username'], true)) {
            $query->whereRaw('LOWER('.$column.') = ?', [strtolower($value)]);
        } else {
            $query->where($column, $value);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages(['value' => ['This identifier is already assigned to another account.']]);
        }
    }

    /**
     * Resolve only a verified recovery identifier class: email or phone.
     * Employee, shareholder and wallet identifiers are not recovery channels.
     */
    private function resolveRecoveryUser(string $identifier): ?CoreUser
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return CoreUser::query()
                ->whereRaw('LOWER(email) = ?', [strtolower($identifier)])
                ->first();
        }

        return CoreUser::query()->where('phone', $identifier)->first();
    }

    // =========================================================================
    // Profile
    // =========================================================================

    /**
     * Get the currently authenticated user's profile.
     *
     * Returns the FULL user record — unlike the `->only([...])`
     * projection that login() and register() return, this endpoint
     * includes tenants, roles, and permissions. The frontend's
     * auth service calls this endpoint immediately after login to
     * fill in the fields the login response omitted.
     *
     * The relationships are explicitly loaded here. The original
     * implementation assumed the caller had pre-loaded them; if
     * they had not, Laravel's lazy loading would trigger N+1
     * queries and the response would still contain the data — but
     * on a database that disallows lazy loading
     * (`Model::preventLazyLoading()`), the response would silently
     * return empty arrays instead of the real relationships. The
     * explicit load removes that ambiguity.
     *
     * @param  Request $request
     * @return JsonResponse
     */
    public function profile(Request $request): JsonResponse
    {
        /** @var \MaaleArna\Arna\Core\Auth\Models\User|null $user */
        $user = $request->user();

        if ($user === null) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_UNAUTHENTICATED',
                    'message' => 'Not authenticated.',
                ],
            ], 401);
        }

        /*
         * Load the relationships explicitly. This is a no-op when
         * they were already loaded (e.g., by a route middleware that
         * anticipated this endpoint's needs), and a single query
         * per relationship when they were not.
         */
        $user->loadMissing(['activeTenants', 'roles', 'permissions']);

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                => $user->id,
                'name'              => $user->name,
                'first_name_am'     => $user->first_name_am,
                'first_name_en'     => $user->first_name_en,
                'father_name_am'    => $user->father_name_am,
                'father_name_en'    => $user->father_name_en,
                'grandfather_name_am' => $user->grandfather_name_am,
                'grandfather_name_en' => $user->grandfather_name_en,
                'address'           => $user->address,
                'phone'             => $user->phone,
                'phone_verified_at' => $user->hasVerifiedPhone() ? $user->phone_verified_at?->toIso8601String() : null,
                'phone_is_verified' => $user->hasVerifiedPhone(),
                'avatar_url'        => \App\Http\Controllers\Account\AccountAvatarController::signedUrl($user),
                'email'             => $user->email,
                'locale'            => $user->locale,
                'default_tenant_id' => $user->default_tenant_id,
                'is_active'         => $user->is_active,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at'        => $user->created_at?->toIso8601String(),
                'updated_at'        => $user->updated_at?->toIso8601String(),
                'tenants'           => $user->activeTenants->map(fn ($tenant) => [
                    'id'   => $tenant->id,
                    'slug' => $tenant->slug,
                    'name'      => $tenant->display_name,
                    'is_active' => (bool) $tenant->is_active,
                ]),
                'roles'             => $user->roles->map(fn ($role) => [
                    'id'   => $role->id,
                    'slug' => $role->slug,
                    'name' => $role->name,
                ]),
                'permissions'       => $user->permissions->map(fn ($permission) => [
                    'id'   => $permission->id,
                    'slug' => $permission->slug,
                    'name' => $permission->name,
                ]),
            ],
        ]);
    }

    // =========================================================================
    // Email Verification
    // =========================================================================

    /**
     * Verify the user's email address using a verification token.
     *
     * The verification link's shape is:
     *     /api/verify-email/{id}/{hash}
     *
     * The `id` is the user's primary key. The `hash` is
     * `sha1(user.email)` — Laravel's `MustVerifyEmail` trait uses
     * SHA-1 here, not SHA-256, because the value is a verification
     * token, not a credential. It is compared with `hash_equals`
     * for timing-attack resistance.
     *
     * This endpoint is a GET that mutates state (it marks the email
     * verified). That is unusual REST, but it is the frozen contract
     * that the frontend expects. See the frontend's
     * VerifyEmailPanel.vue docblock for the client-side handling.
     *
     * @param  Request $request
     * @param  string  $id
     * @param  string  $hash
     * @return JsonResponse
     */
    public function verifyEmail(Request $request, string $id, string $hash): JsonResponse
    {
        $user = \MaaleArna\Arna\Core\Auth\Models\User::find($id);

        if (!$user) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_USER_NOT_FOUND',
                    'message' => 'User not found.',
                ],
            ], 404);
        }

        /*
         * hash_equals is the timing-safe comparison Laravel
         * recommends for token comparison. A naive `===` would leak
         * the correct hash byte-by-byte under a sufficiently
         * determined attacker with network access to the endpoint.
         *
         * The order of arguments matters for the timing guarantee:
         * the known value (the user's expected hash) comes first,
         * the user-supplied value second. This is what Laravel's own
         * EmailVerificationRequest does.
         */
        if (!hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_INVALID_VERIFICATION_TOKEN',
                    'message' => 'Invalid verification token.',
                ],
            ], 401);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_EMAIL_ALREADY_VERIFIED',
                    'message' => 'Email already verified.',
                ],
            ], 400);
        }

        $user->markEmailAsVerified();

        Log::info('Email verified', [
            'user_id' => $user->id,
            'ip'      => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully.',
        ]);
    }

    /**
     * Resend the email verification link.
     *
     * Unlike the password-reset endpoints, this endpoint DOES
     * validate `exists:users,email`. The reason: the verification
     * flow has no analogous "check your inbox and spam folder"
     * neutral copy — a user who submits an unregistered email here
     * has no way to distinguish "we sent it but it did not arrive"
     * from "we did not send it because the account does not exist".
     * The 422 is the correct feedback.
     *
     * If the design team decides to make this endpoint neutral for
     * consistency, the change is coordinated with the frontend's
     * VerifyEmailResend.vue — a separate CR.
     *
     * @param  Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', 'exists:users,email'],
        ]);

        $user = \MaaleArna\Arna\Core\Auth\Models\User::where('email', $validated['email'])->first();

        /*
         * The `exists:users,email` rule above already guarantees a
         * user exists, so this branch is unreachable in normal
         * operation. It is a defensive check: if the rule is ever
         * removed without changing this branch, the endpoint will
         * still fail safely with a validation error rather than
         * throwing a null-pointer exception.
         */
        if (!$user) {
            throw ValidationException::withMessages([
                'email' => ['User not found.'],
            ]);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'AUTH_EMAIL_ALREADY_VERIFIED',
                    'message' => 'Email already verified.',
                ],
            ], 400);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Verification email resent successfully.',
        ]);
    }

    // =========================================================================
    // Private helpers
    // =========================================================================

    /**
     * Resolve a login identifier to the email address the auth
     * service expects.
     *
     * Returns:
     *   · the identifier unchanged when it is a valid email format
     *     (after normalization — see below);
     *   · the email of the user whose `phone` column matches the
     *     identifier, when the identifier is not an email;
     *   · null when neither matches.
     *
     * Username is NOT supported. The `users` table has no
     * `username` column; adding one is a CR. When that CR lands,
     * this method gains a third branch above the `phone` lookup.
     *
     * A null return is not an error — the caller (login()) passes
     * the raw identifier through to the service, which produces its
     * standard AUTH_INVALID_CREDENTIALS envelope. The client cannot
     * distinguish "identifier matched no user" from "identifier
     * matched a user but the password was wrong."
     *
     * -----------------------------------------------------------------------------
     * Normalization
     * -----------------------------------------------------------------------------
     * The identifier is normalized to lowercase and trimmed before
     * format checking. Two reasons:
     *
     *   1. Email addresses are case-insensitive per RFC 5321. A user
     *      who registered as "user@example.com" and later types
     *      "User@Example.com" must be able to log in. MySQL's default
     *      collation (utf8mb4_unicode_ci) is case-insensitive, so the
     *      database lookup would work either way — but the resolver's
     *      in-PHP comparison against a hardcoded format must also
     *      accept the mixed-case form.
     *
     *   2. Phone numbers do not have case, but they frequently have
     *      surrounding whitespace from copy-paste. Trimming is
     *      necessary for the phone lookup to match.
     *
     * The phone lookup does NOT normalize the phone number itself
     * (stripping spaces, adding country code). That normalization is
     * the responsibility of whatever process wrote the phone number
     * to the database in the first place, and it is not the login
     * resolver's job to guess the intended format.
     *
     * @param  string $identifier
     * @return string|null
     */
    private function resolveLoginEmail(string $identifier): ?string
    {
        $normalized = strtolower(trim($identifier));

        /*
         * Empty identifier after trimming — the caller's validation
         * required a non-empty string, but " " (whitespace) passes
         * that rule and becomes "" here. Return null so the service
         * produces its standard invalid-credentials envelope rather
         * than looking up an empty email.
         */
        if ($normalized === '') {
            return null;
        }

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false) {
            return $normalized;
        }

        $user = \MaaleArna\Arna\Core\Auth\Models\User::query()
            ->where('phone', $identifier)
            ->first();

        if ($user !== null) {
            /*
             * Phone resolution succeeded. Log the fact at DEBUG (not
             * INFO) — the login() method already logs the attempt
             * with a correlation hash, and this entry is
             * supplementary diagnostics for support engineers
             * investigating a specific login failure.
             *
             * The phone number is masked in the log so that no raw
             * contact information appears anywhere in the log file.
             */
            Log::debug('Login identifier resolved via phone lookup', [
                'phone_masked' => $this->maskIdentifier($identifier),
                'user_id'      => $user->id,
            ]);

            return $user->email;
        }

        return null;
    }

    /**
     * Mask an identifier (email or phone) for safe logging.
     *
     * For emails: keep the first two characters of the local part,
     * replace the rest with asterisks, keep the domain unchanged. A
     * length of "aa***@example.com" reads as an email in the log
     * without exposing the local part.
     *
     * For phone numbers: keep the last four digits, replace the rest
     * with asterisks. This is the PCI-DSS-recommended masking for
     * phone numbers (retain enough to identify, not enough to
     * contact).
     *
     * For anything else (unrecognized identifier shape): return
     * "***" so nothing about the input leaks.
     *
     * The function is deliberately conservative — it would rather
     * mask too much than mask too little. A support engineer reading
     * the log gets enough context to correlate events without ever
     * seeing a raw credential.
     *
     * @param  string $identifier
     * @return string
     */
    private function maskIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);

        if ($trimmed === '') {
            return '***';
        }

        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
            [$local, $domain] = explode('@', $trimmed, 2);
            $visible = substr($local, 0, 2);
            return $visible . str_repeat('*', max(0, strlen($local) - 2)) . '@' . $domain;
        }

        /*
         * Not an email — assume a phone number. Retain the last four
         * digits and mask everything before that. A phone number
         * shorter than four digits is masked entirely, which is the
         * correct conservative behavior.
         */
        $digits = preg_replace('/\D/', '', $trimmed) ?? '';

        if (strlen($digits) < 4) {
            return '***';
        }

        return str_repeat('*', strlen($digits) - 4) . substr($digits, -4);
    }

    /**
     * Attach the revocable Sanctum bearer credential to a parent-domain,
     * HttpOnly cookie for explicitly trusted first-party SPA origins.
     *
     * This does not create a Laravel web session. The cookie is converted
     * back into a bearer header by the ARNA auth middleware, so the normal
     * Sanctum token lookup and revoked-token checks remain authoritative.
     */
    private function withSsoTokenCookie(JsonResponse $response, Request $request, string $token): JsonResponse
    {
        // The SSO credential is deliberately scoped to the ARNA parent domain.
        // The request may arrive through a TLS-terminating Plesk reverse proxy,
        // where Laravel's direct isSecure() check depends on trusted-proxy setup.
        // Trust only the explicit HTTPS SPA-origin allow-lists and always mark
        // the credential Secure; never infer trust from forwarded host headers.
        $domain = config('session.domain');
        $domain = is_string($domain) && trim($domain) !== ''
            ? $domain
            : '.maalearna.com.et';

        if (
            ! FirstPartySpaOrigin::isTrusted($request)
            || strtolower(ltrim($domain, '.')) !== 'maalearna.com.et'
        ) {
            return $response;
        }

        $minutes = max(1, (int) config('sanctum.expiration', 10080));

        return $response->withCookie(cookie(
            self::SSO_COOKIE_NAME,
            $token,
            $minutes,
            '/',
            $domain,
            true,
            true,
            false,
            'lax',
        ));
    }

    /**
     * Expire the shared credential only for an explicitly trusted SPA origin.
     */
    private function expireSsoTokenCookie(JsonResponse $response, Request $request): JsonResponse
    {
        // The SSO credential is deliberately scoped to the ARNA parent domain.
        // The request may arrive through a TLS-terminating Plesk reverse proxy,
        // where Laravel's direct isSecure() check depends on trusted-proxy setup.
        // Trust only the explicit HTTPS SPA-origin allow-lists and always mark
        // the credential Secure; never infer trust from forwarded host headers.
        $domain = config('session.domain');
        $domain = is_string($domain) && trim($domain) !== ''
            ? $domain
            : '.maalearna.com.et';

        if (
            ! FirstPartySpaOrigin::isTrusted($request)
            || strtolower(ltrim($domain, '.')) !== 'maalearna.com.et'
        ) {
            return $response;
        }

        return $response->withCookie(cookie(
            self::SSO_COOKIE_NAME,
            '',
            -262800,
            '/',
            $domain,
            true,
            true,
            false,
            'lax',
        ));
    }

    /**
     * Delete the incoming bearer token from the
     * `personal_access_tokens` table, identified by the ID prefix of
     * the token's `{id}|{plainText}` format.
     *
     * Sanctum's personal access tokens are stored hashed in the
     * database. The plaintext the client holds is
     * `{token_id}|{random_string}`. The `{token_id}` half is a
     * primary key lookup, which is dramatically faster than the
     * hash-based lookup that would otherwise be needed.
     *
     * This method tries the ID-based path first. If the token does
     * not contain a pipe (unusual — Sanctum always produces tokens
     * with the pipe), it falls back to a SHA-256 hash lookup of the
     * whole bearer string.
     *
     * Returns true when a row was deleted, false otherwise. The
     * caller (logout) does not depend on the return value — the
     * service's bulk revocation is the primary mechanism — but the
     * boolean is useful for the log entry.
     *
     * @param  Request $request
     * @return bool
     */
    private function deleteIncomingBearerToken(Request $request): bool
    {
        $bearer = $request->bearerToken();

        if (!is_string($bearer) || $bearer === '') {
            return false;
        }

        if (str_contains($bearer, '|')) {
            [$possibleId] = explode('|', $bearer, 2);

            if (is_numeric($possibleId)) {
                $deleted = PersonalAccessToken::where('id', (int) $possibleId)->delete();

                Log::debug('Deleted incoming bearer token by ID', [
                    'token_id' => (int) $possibleId,
                    'deleted'  => $deleted,
                ]);

                return $deleted > 0;
            }
        }

        /*
         * Fallback: the token did not contain a numeric ID prefix.
         * This is unusual — Sanctum always emits `{id}|{plain}` —
         * but a corrupted or manually-constructed token could reach
         * this branch. Delete by hash.
         */
        $hashed = hash('sha256', $bearer);
        $deleted = PersonalAccessToken::where('token', $hashed)->delete();

        Log::debug('Deleted incoming bearer token by hash', [
            'deleted' => $deleted,
        ]);

        return $deleted > 0;
    }
}