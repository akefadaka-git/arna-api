<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardNodeManifest
{
    public const LIFECYCLE_STATES = ['draft', 'active', 'suspended', 'retired'];

    /**
     * @param list<string>                  $audienceProfiles
     * @param list<DashboardWidgetManifest> $widgets
     * @param list<string>                  $tags
     */
    public function __construct(
        public DashboardNodeIdentity $identity,
        public string $labelKey,
        public string $ownerApplicationSlug,
        public array $audienceProfiles,
        public string $entryPermission,
        public string $lifecycleState,
        public string $manifestVersion,
        public string $childrenDiscovery,
        public array $widgets = [],
        public ?string $descriptionKey = null,
        public ?string $dashboardFamilyId = null,
        public ?string $routeName = null,
        public ?string $iconKey = null,
        public ?string $layoutProfile = null,
        public array $tags = [],
        public ?int $sortOrder = null,
    ) {
        foreach ([
            'label key' => $this->labelKey,
            'owner application slug' => $this->ownerApplicationSlug,
            'entry permission' => $this->entryPermission,
            'manifest version' => $this->manifestVersion,
        ] as $label => $value) {
            if (trim($value) === '' || strlen($value) > 160) {
                throw new InvalidArgumentException('Invalid dashboard '.$label.'.');
            }
        }

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $this->ownerApplicationSlug) === false) {
            throw new InvalidArgumentException('Owner application slug must be a stable lowercase key.');
        }

        if (in_array($this->lifecycleState, self::LIFECYCLE_STATES, true) === false) {
            throw new InvalidArgumentException('Unsupported dashboard node lifecycle state.');
        }

        if (in_array($this->childrenDiscovery, ['allowed', 'denied'], true) === false) {
            throw new InvalidArgumentException('Unsupported children discovery policy.');
        }

        if ($this->audienceProfiles === [] || count(array_unique($this->audienceProfiles)) !== count($this->audienceProfiles)) {
            throw new InvalidArgumentException('Node audience profiles must be non-empty and unique.');
        }

        foreach ($this->audienceProfiles as $audience) {
            if (is_string($audience) === false || trim($audience) === '' || strlen($audience) > 80) {
                throw new InvalidArgumentException('Invalid node audience profile.');
            }
        }

        $widgetIds = [];
        foreach ($this->widgets as $widget) {
            if (($widget instanceof DashboardWidgetManifest) === false) {
                throw new InvalidArgumentException('Node widgets must be typed v2 widget manifests.');
            }
            if (isset($widgetIds[$widget->widgetId])) {
                throw new InvalidArgumentException('Widget IDs must be unique within a node.');
            }
            $widgetIds[$widget->widgetId] = true;
        }

        foreach (['description key' => $this->descriptionKey, 'dashboard family ID' => $this->dashboardFamilyId, 'route name' => $this->routeName, 'icon key' => $this->iconKey, 'layout profile' => $this->layoutProfile] as $label => $value) {
            if ($value !== null && (trim($value) === '' || strlen($value) > 160)) {
                throw new InvalidArgumentException('Invalid dashboard '.$label.'.');
            }
        }

        if (count($this->tags) > 20 || count(array_unique($this->tags)) !== count($this->tags)) {
            throw new InvalidArgumentException('Dashboard tags must be unique and bounded.');
        }

        foreach ($this->tags as $tag) {
            if (is_string($tag) === false || trim($tag) === '' || strlen($tag) > 60) {
                throw new InvalidArgumentException('Invalid dashboard tag.');
            }
        }

        if ($this->sortOrder !== null && ($this->sortOrder < 0 || $this->sortOrder > 10000)) {
            throw new InvalidArgumentException('Dashboard sort order is outside the allowed range.');
        }
    }
}
