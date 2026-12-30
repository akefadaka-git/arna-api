<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardWidgetManifest
{
    public const CLASSIFICATIONS = ['public', 'internal', 'confidential', 'restricted'];

    public const SCOPES = ['application', 'tenant', 'legal_entity', 'domain', 'resource'];

    public const VISUALIZATIONS = ['metric', 'table', 'line', 'area', 'bar', 'stacked_bar', 'donut', 'heatmap', 'funnel', 'timeline', 'status', 'graph'];

    public function __construct(
        public string $widgetId,
        public string $widgetType,
        public string $titleKey,
        public string $providerKey,
        public string $providerContractVersion,
        public string $permission,
        public array $audienceProfiles,
        public string $dataClassification,
        public array $scopeRequirements,
        public string $visualization,
        public DashboardLineagePolicy $lineagePolicy,
        public DashboardFreshnessPolicy $freshnessPolicy,
        public DashboardLayoutConstraints $layoutConstraints,
        public string $emptyStateKey,
        public string $errorStateKey,
        public string $cachePolicy = 'private_no_store',
        public ?string $descriptionKey = null,
        public ?string $drilldownRouteName = null,
    ) {
        foreach ([
            'widget ID' => $this->widgetId,
            'widget type' => $this->widgetType,
            'title key' => $this->titleKey,
            'provider key' => $this->providerKey,
            'provider contract version' => $this->providerContractVersion,
            'permission' => $this->permission,
            'empty state key' => $this->emptyStateKey,
            'error state key' => $this->errorStateKey,
        ] as $label => $value) {
            if (trim($value) === '' || strlen($value) > 160) {
                throw new InvalidArgumentException('Invalid dashboard '.$label.'.');
            }
        }

        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]*$/', $this->widgetId) || ! preg_match('/^[a-z0-9][a-z0-9-]*$/', $this->widgetType)) {
            throw new InvalidArgumentException('Widget ID and type must be stable identifiers.');
        }

        if (! in_array($this->dataClassification, self::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException('Unsupported dashboard data classification.');
        }

        if (! in_array($this->visualization, self::VISUALIZATIONS, true)) {
            throw new InvalidArgumentException('Unsupported dashboard visualization.');
        }

        if ($this->cachePolicy !== 'private_no_store') {
            throw new InvalidArgumentException('Only private_no_store is supported by the v2 foundation.');
        }

        if ($this->audienceProfiles === [] || count(array_unique($this->audienceProfiles)) !== count($this->audienceProfiles)) {
            throw new InvalidArgumentException('Widget audience profiles must be non-empty and unique.');
        }

        foreach ($this->audienceProfiles as $audience) {
            if (! is_string($audience) || trim($audience) === '' || strlen($audience) > 80) {
                throw new InvalidArgumentException('Invalid widget audience profile.');
            }
        }

        if ($this->scopeRequirements === [] || count(array_unique($this->scopeRequirements)) !== count($this->scopeRequirements)) {
            throw new InvalidArgumentException('Widget scope requirements must be non-empty and unique.');
        }

        foreach ($this->scopeRequirements as $scope) {
            if (! is_string($scope) || ! in_array($scope, self::SCOPES, true)) {
                throw new InvalidArgumentException('Unsupported widget scope requirement.');
            }
        }

        if ($this->drilldownRouteName !== null && (trim($this->drilldownRouteName) === '' || strlen($this->drilldownRouteName) > 160)) {
            throw new InvalidArgumentException('Widget drilldown must use a bounded registered route name.');
        }

        if ($this->descriptionKey !== null && (trim($this->descriptionKey) === '' || strlen($this->descriptionKey) > 160)) {
            throw new InvalidArgumentException('Widget description key is invalid.');
        }
    }

    public function toArray(): array
    {
        return [
            'widget_id' => $this->widgetId,
            'widget_type' => $this->widgetType,
            'title_key' => $this->titleKey,
            'description_key' => $this->descriptionKey,
            'provider_key' => $this->providerKey,
            'provider_contract_version' => $this->providerContractVersion,
            'permission' => $this->permission,
            'audience_profiles' => $this->audienceProfiles,
            'data_classification' => $this->dataClassification,
            'scope_requirements' => $this->scopeRequirements,
            'visualization' => $this->visualization,
            'lineage_policy' => $this->lineagePolicy->toArray(),
            'freshness_policy' => $this->freshnessPolicy->toArray(),
            'layout_constraints' => $this->layoutConstraints->toArray(),
            'empty_state_key' => $this->emptyStateKey,
            'error_state_key' => $this->errorStateKey,
            'cache_policy' => $this->cachePolicy,
            'drilldown_route_name' => $this->drilldownRouteName,
        ];
    }
}
