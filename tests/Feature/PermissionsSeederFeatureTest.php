<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use Database\Seeders\PermissionsSeeder;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * DEPLOYMENT.md re-runs PermissionsSeeder on every upgrade, against a database that already has
 * roles and permissions (the test database was seeded once already). It must converge, not duplicate.
 */
class PermissionsSeederFeatureTest extends TestCase
{
    /**
     * The permission names a role holds, sorted.
     *
     *
     * @return array<int, string>
     */
    private function permissionsOf(UserRole $userRole): array
    {
        return Role::findByName($userRole->value, UserPermission::getApiGuardName())
            ->permissions()
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
    }

    #[Test]
    public function re_running_the_seeder_creates_no_duplicates(): void
    {
        $this->seed(PermissionsSeeder::class);
        $this->seed(PermissionsSeeder::class);

        self::assertSame(count(UserPermission::cases()), Permission::query()->count());
        self::assertSame(count(UserRole::cases()), Role::query()->count());
    }

    #[Test]
    public function re_running_the_seeder_restores_a_roles_missing_permissions(): void
    {
        $role = Role::findByName(UserRole::APP_ADMIN->value, UserPermission::getApiGuardName());
        $role->revokePermissionTo(UserPermission::DELETE_USER->value);

        $this->seed(PermissionsSeeder::class);

        foreach (UserRole::cases() as $userRole) {
            $expected = collect(UserPermission::fromUserRole($userRole))
                ->map(fn (UserPermission $permission): string => $permission->value)
                ->sort()
                ->values()
                ->all();
            self::assertSame($expected, $this->permissionsOf($userRole), "{$userRole->value} must hold exactly its permissions.");
        }
    }

    #[Test]
    public function re_running_the_seeder_revokes_a_grant_the_mapping_does_not_make(): void
    {
        // Stands in for a permission taken out of UserPermission::fromUserRole: the role still holds
        // it in the database, and the deploy-time sync must take it away.
        Permission::create(['name' => 'retired_permission', 'guard_name' => UserPermission::getApiGuardName()]);
        $role = Role::findByName(UserRole::APP_ADMIN->value, UserPermission::getApiGuardName());
        $role->givePermissionTo('retired_permission');

        $this->seed(PermissionsSeeder::class);

        self::assertNotContains('retired_permission', $this->permissionsOf(UserRole::APP_ADMIN));
    }
}
