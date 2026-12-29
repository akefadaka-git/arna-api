<?php

declare(strict_types=1);

namespace Database\Factories\MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Authorization\Models\Role;

/**
 * @extends Factory<Role>
 */
final class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function definition(): array
    {
        $token = Str::lower(Str::random(10));

        return [
            'name_am' => 'የሙከራ ሚና',
            'name_en' => 'Test Role',
            'slug' => 'test-role-'.$token,
            'description_am' => null,
            'description_en' => null,
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ];
    }
}
