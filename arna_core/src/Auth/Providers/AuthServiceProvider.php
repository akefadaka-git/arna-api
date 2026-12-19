<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Auth\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/** Resolve raw abilities through AuthorizationService; defer model-aware checks to policies. */
final class AuthServiceProvider extends ServiceProvider
{
    /** No bindings are registered by this provider. */
    public function register(): void
    {
        // Nothing to register.
    }

    /** Register the global raw-permission gate. */
    public function boot(): void
    {
        $this->registerPermissionGate();
    }

    // =========================================================================
    // Private — gate registration
    // =========================================================================

    /** Register the additive gate; it may grant raw abilities but never deny them. */
    private function registerPermissionGate(): void
    {
        Gate::before(
            /**
             * @param User|null    $user
             * @param string       $ability
             * @param array<mixed> $arguments
             * @return bool|null
             */
            static function (
                ?User $user,
                string $ability,
                array $arguments = [],
            ): ?bool {
                // -----------------------------------------------------------------
                // 1. Unauthenticated. Defer.
                // -----------------------------------------------------------------
                if ($user === null) {
                    return null;
                }

                // 02. Defer model-aware abilities to Laravel policies.
                if ($arguments !== []) {
                    return null;
                }

                // 03. Resolve the authorization service only for raw ability checks.
                /** @var AuthorizationService $authorization */
                $authorization = app(AuthorizationService::class);

                if ($authorization->hasPermission($ability, $user)) {
                    return true;
                }

                // 04. Defer denial to explicit gates or Laravel's default policy.
                return null;
            },
        );
    }
}