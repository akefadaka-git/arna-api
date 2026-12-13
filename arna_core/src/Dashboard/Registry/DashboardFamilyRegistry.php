<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Registry;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
final class DashboardFamilyRegistry {
    private array $families = [];
    public function __construct(array $manifests, DashboardFamilyManifestValidator $validator) {
        if (!array_is_list($manifests)) throw new InvalidArgumentException('Dashboard family manifests must be a list.');
        foreach ($manifests as $manifest) {
            if (!is_array($manifest)) throw new InvalidArgumentException('Every dashboard family manifest must be an object.');
            $validated = $validator->validate($manifest);
            $id = $validated['family_id'];
            if (isset($this->families[$id])) throw new InvalidArgumentException('Dashboard family identifiers must be unique.');
            $this->families[$id] = $validated;
        }
        ksort($this->families, SORT_STRING);
    }
    public function all(): array { return array_values($this->families); }
    public function find(string $familyId): ?array { return $this->families[$familyId] ?? null; }
}