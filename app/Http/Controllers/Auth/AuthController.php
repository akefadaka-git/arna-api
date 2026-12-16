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

/** Tenant-safe authentication, recovery, MFA, device-session, and token endpoints. */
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

    /** Request a login OTP with an account-enumeration-neutral response. */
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

    /** Authenticate returning users with OTP or TOTP; first login requires a password. */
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

    /** Resume a recognized Android device with its enrolled PIN. */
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
        app(DeviceSessionService::class)->revoke($user, $sessionId);

        return response()->json(['success' => true, 'data' => ['revoked' => true]]);
    }

    /** Issue a short-lived step-up challenge to a verified recovery channel. */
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

    /** Verify step-up proof and issue a single-use grant for the requested action. */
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

    /** Enroll a PIN for the authenticated device after identity-change step-up. */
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
     * Register with bilingual names and automatically establish the first session.
     * Duplicate-email conflicts remain the authentication service's 409 contract.
     *
     * @throws ValidationException
     * @throws AuthenticationException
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

        // Compose the legacy name using Amharic-first, then English, for each component.
        $structuredName = implode(' ', array_filter([
            $validated['first_name_am']       ?? $validated['first_name_en']       ?? null,
            $validated['father_name_am']      ?? $validated['father_name_en']      ?? null,
            $validated['grandfather_name_am'] ?? $validated['grandfather_name_en'] ?? null,
        ]));

        $name = $validated['name'] ?? $structuredName;

        // Preserve supplied empty strings; omit only fields whose value is null.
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

        // Match login's remember behavior for the registration session.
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

    /** Revoke the active session, clear auth guards, and expire the shared SSO cookie. */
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
            // Token revocation is complete; guard reset is best-effort.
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

    /** Rotate the authenticated user's bearer credential. */
    public function refreshToken(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            // Preserve a safe 401 response if route middleware is misconfigured.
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

    /** Issue a recovery challenge without revealing whether the identifier belongs to an account. */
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

    /** Reset a password only after the account's recovery step-up proof is verified. */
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

    /** Issue a one-time recovery token to a super-admin with target-bound step-up proof. */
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

    /** Redeem an expiring, single-use administrator recovery token. */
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

    /** Start an identity change with step-up proof bound to the normalized new value. */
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

    /** Apply a verified identity change; employee, shareholder, and wallet IDs stay domain-owned. */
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

    /** Resolve recovery accounts by email or phone only. */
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

    /** Return the authenticated profile with tenant, role, and permission relations loaded. */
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

        // 01. Load only relations not already provided by middleware.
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
     * Verify GET /api/verify-email/{id}/{hash}; hash is SHA-1(email) and uses hash_equals.
     * This GET marks the address verified under the frozen frontend contract.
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

        // Use timing-safe comparison with the expected hash as the first argument.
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

    /** Resend verification email; unknown addresses return validation errors, unlike neutral recovery. */
    public function resendVerificationEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255', 'exists:users,email'],
        ]);

        $user = \MaaleArna\Arna\Core\Auth\Models\User::where('email', $validated['email'])->first();

        // Keep a safe validation response if the existence rule changes.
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
     * Resolve normalized email identifiers directly or phone identifiers to their account email.
     * Unknown values return null; usernames are unsupported and phone formatting is not guessed.
     */
    private function resolveLoginEmail(string $identifier): ?string
    {
        $normalized = strtolower(trim($identifier));

        // Reject identifiers that become empty after trimming.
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
            // Log only the masked identifier; login attempts are already correlated.
            Log::debug('Login identifier resolved via phone lookup', [
                'phone_masked' => $this->maskIdentifier($identifier),
                'user_id'      => $user->id,
            ]);

            return $user->email;
        }

        return null;
    }

    /** Mask email and phone identifiers before they enter application logs. */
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

        // For phone identifiers, expose only the last four digits.
        $digits = preg_replace('/\D/', '', $trimmed) ?? '';

        if (strlen($digits) < 4) {
            return '***';
        }

        return str_repeat('*', strlen($digits) - 4) . substr($digits, -4);
    }

    /** Attach a revocable Sanctum token as an HttpOnly cookie for trusted first-party SPAs. */
    private function withSsoTokenCookie(JsonResponse $response, Request $request, string $token): JsonResponse
    {
        // Use the configured ARNA cookie domain and trust only allow-listed HTTPS SPA origins.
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
        // Use the ARNA parent domain and trust only allow-listed HTTPS SPA origins.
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

    /** Delete the incoming Sanctum token by ID prefix, with a SHA-256 hash fallback. */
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

        // Fall back to the stored SHA-256 token hash when no numeric prefix is present.
        $hashed = hash('sha256', $bearer);
        $deleted = PersonalAccessToken::where('token', $hashed)->delete();

        Log::debug('Deleted incoming bearer token by hash', [
            'deleted' => $deleted,
        ]);

        return $deleted > 0;
    }
}