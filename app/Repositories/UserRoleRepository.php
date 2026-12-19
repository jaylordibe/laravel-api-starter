<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

class UserRoleRepository
{
    /**
     * Find a role by id.
     */
    public function findById(int $id, array $relations = []): Role|Model|null
    {
        return Role::with($relations)->firstWhere('id', $id);
    }

    /**
     * Find a role by name.
     */
    public function findByName(string $name, string $guardName = 'api'): ?Role
    {
        $role = Role::findByName($name, $guardName);

        return $role instanceof Role ? $role : null;
    }
}
