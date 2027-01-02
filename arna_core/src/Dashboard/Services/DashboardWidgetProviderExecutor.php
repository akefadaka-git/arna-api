<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Services;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetExecutionAuthorizer;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderStatus;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimeContext;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use Throwable;

/**
 * Executes one already-registered read-only provider after both authorization
 * gates and manifest scope checks have passed.
 *
 * The elapsed-time limit is a result deadline, not an interrupt: provider
 * implementations must also apply database/HTTP client timeouts to blocking I/O.
 */
final class DashboardWidgetProviderExecutor
{
    public function __construct(
        private readonly DashboardFamilyManifestValidator $validator,
        private readonly DashboardWidgetExecutionAuthorizer $authorization,
        private readonly DashboardWidgetProviderRegistry $providers,
        private readonly int $maxExecutionMilliseconds = 750,
        private readonly int $maxResultNodes = 500,
        private readonly int $maxResultDepth = 6,
        private readonly int $maxStringLength = 2048,
    ) {
        if ($maxExecutionMilliseconds < 1 || $maxExecutionMilliseconds > 5000
            || $maxResultNodes < 1 || $maxResultDepth < 1 || $maxStringLength < 1) {
            throw new InvalidArgumentException('Dashboard provider execution limits are invalid.');
        }
    }

    /** @param array<string,mixed> $manifest */
    public function execute(
        User $user,
        DashboardRuntimeContext $context,
        array $manifest,
        string $widgetId,
    ): DashboardWidgetProviderResult {
        // This call performs family-entry authorization first, then the
        // independent widget permission check. Do not resolve provider identity
        // or inspect widget metadata before it succeeds.
        if (!$this->authorization->allowsWidget($user, $context, $manifest, $widgetId)) {
            throw new AuthorizationException('Dashboard widget is unavailable.', 'DASHBOARD_WIDGET_UNAVAILABLE', 404);
        }

        try {
            $validated = $this->validator->validate($manifest);
        } catch (InvalidArgumentException $exception) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Failed);
        }

        $widget = null;
        foreach ($validated['widgets'] as $candidate) {
            if ($candidate['id'] === $widgetId) {
                $widget = $candidate;
                break;
            }
        }

        if ($widget === null || !$this->scopeAllows($widget['scope'], $context)) {
            throw new AuthorizationException('Dashboard widget is unavailable.', 'DASHBOARD_WIDGET_UNAVAILABLE', 404);
        }

        // Provider lookup occurs only after both authorization gates and scope.
        $provider = $this->providers->resolve($widget['provider']);
        if ($provider === null) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::NotConfigured);
        }

        $providerContext = new DashboardWidgetProviderContext(
            tenantId: $widget['scope']['tenant'] === 'platform' ? null : $context->tenantId,
            legalEntityId: $widget['scope']['legal_entity'] === 'not_applicable'
                ? null
                : $context->legalEntityId,
            currencyCode: $widget['scope']['currency'] === 'not_applicable'
                ? null
                : $context->currencyCode,
            asOf: $context->resolvedAt,
        );

        $startedAt = hrtime(true);
        try {
            $result = $provider->provide($providerContext);
        } catch (DashboardWidgetProviderFailure $failure) {
            // Preserve only the stable public code; never retain a provider-supplied
            // previous exception that could expose SQL, credentials, or stack data.
            throw new DashboardWidgetProviderFailure($failure->failureCode);
        } catch (Throwable) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Failed);
        }

        $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
        if ($elapsedMilliseconds > $this->maxExecutionMilliseconds) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout);
        }

        if ($result->status !== DashboardWidgetProviderStatus::Available) {
            return $result;
        }

        $nodes = 0;
        try {
            $safeValue = $this->sanitize($result->value, 0, $nodes);
        } catch (InvalidArgumentException $exception) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Failed);
        }

        return DashboardWidgetProviderResult::available($safeValue, $result->observedAt);
    }

    /** @param array{tenant:string,legal_entity:string,currency:string} $scope */
    private function scopeAllows(array $scope, DashboardRuntimeContext $context): bool
    {
        if (($scope['tenant'] === 'required' && $context->tenantId === null)
            || ($scope['tenant'] === 'platform' && $context->tenantId !== null)) {
            return false;
        }

        if ($scope['legal_entity'] === 'required' && $context->legalEntityId === null) {
            return false;
        }

        if ($scope['currency'] === 'required' && $context->currencyCode === null) {
            return false;
        }

        return true;
    }

    private function sanitize(mixed $value, int $depth, int &$nodes): mixed
    {
        $nodes++;
        if ($nodes > $this->maxResultNodes || $depth > $this->maxResultDepth) {
            throw new InvalidArgumentException('Provider result exceeds the response bounds.');
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Provider result contains a non-finite number.');
            }

            return $value;
        }

        if (is_string($value)) {
            if (mb_strlen($value) > $this->maxStringLength) {
                throw new InvalidArgumentException('Provider result contains an oversized string.');
            }

            return $value;
        }

        if (!is_array($value) || count($value) > 100) {
            throw new InvalidArgumentException('Provider result contains an unsupported value.');
        }

        $safe = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && (preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,63}$/D', $key) !== 1
                || preg_match('/(?:password|secret|token|credential|connection|sql|stack|trace|exception|internal_path)/i', $key) === 1)) {
                throw new InvalidArgumentException('Provider result contains a disallowed field name.');
            }
            if (!is_int($key) && !is_string($key)) {
                throw new InvalidArgumentException('Provider result contains an invalid field key.');
            }

            $safe[$key] = $this->sanitize($item, $depth + 1, $nodes);
        }

        return $safe;
    }
}
