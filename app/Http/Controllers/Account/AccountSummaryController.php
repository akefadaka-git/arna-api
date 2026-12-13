<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;

final class AccountSummaryController extends Controller
{
    /**
     * Return the compact, presentation-safe identity read model used by
     * authenticated application shells. This is deliberately separate from
     * the broad legacy profile response, which includes RBAC collections.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication is required.'],
            ], 401);
        }

        $locale = in_array($user->locale, ['am', 'en'], true)
            ? $user->locale
            : (App::getLocale() === 'am' ? 'am' : 'en');

        $emailVerified = $user->email_verified_at !== null;
        $phoneVerified = $user->phone_verified_at !== null
            && is_string($user->phone)
            && is_string($user->phone_verified_phone_hash)
            && hash_equals($user->phone_verified_phone_hash, hash('sha256', $user->phone));

        return response()->json([
            'success' => true,
            'data' => [
                'account' => [
                    'user_id' => (int) $user->getKey(),
                    'display_name' => $this->displayName($user, $locale),
                    'avatar' => ($avatarUrl = AccountAvatarController::signedUrl($user)) === null
                        ? null
                        : ['url' => $avatarUrl],
                    'email' => $this->maskEmail((string) $user->email),
                    'email_verified' => $emailVerified,
                    'phone' => $this->maskPhone($user->phone),
                    'phone_verified' => $phoneVerified,
                    'active_tenant' => $this->activeTenant($user),
                    'account_status' => $user->is_active ? 'active' : 'locked',
                    'locale' => $locale,
                ],
            ],
        ], 200, [
            'Cache-Control' => 'no-store, max-age=0',
            'Vary' => 'Cookie, Authorization, X-Tenant-ID',
        ]);
    }

    private function displayName(CoreUser $user, string $locale): ?string
    {
        $preferred = $locale === 'am' ? ['first_name_am', 'father_name_am', 'grandfather_name_am'] : ['first_name_en', 'father_name_en', 'grandfather_name_en'];
        $fallback = $locale === 'am' ? ['first_name_en', 'father_name_en', 'grandfather_name_en'] : ['first_name_am', 'father_name_am', 'grandfather_name_am'];
        $parts = [];

        foreach (array_map(null, $preferred, $fallback) as [$primary, $secondary]) {
            $value = $user->{$primary} ?: $user->{$secondary};
            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        if ($domain === '') {
            return '••••';
        }

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }

    private function maskPhone(?string $phone): ?string
    {
        if (! is_string($phone) || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        return '••••'.($digits === '' ? '' : substr($digits, -2));
    }

    /**
     * Use the request tenant only when the authenticated principal has an
     * active membership. On platform hosts with no resolved tenant, the
     * active default tenant is the safe fallback.
     *
     * @return array{id:int,name:string,slug:string}|null
     */
    private function activeTenant(CoreUser $user): ?array
    {
        try {
            $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        } catch (\Throwable) {
            $tenantId = null;
        }

        $tenantId ??= $user->default_tenant_id;
        if ($tenantId === null) {
            return null;
        }

        $tenant = $user->activeTenants()
            ->where('tenants.id', $tenantId)
            ->where('tenants.is_active', true)
            ->first();

        if (! $tenant instanceof Tenant) {
            return null;
        }

        return [
            'id' => (int) $tenant->getKey(),
            'name' => $tenant->display_name,
            'slug' => (string) $tenant->slug,
        ];
    }
}
