<?php

namespace App\Policies\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Employee;

class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
    }

    public function view(User $user, Employee $employee): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
    }

    public function create(User $user): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
    }

    public function update(User $user, Employee $employee): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
    }

    public function delete(User $user, Employee $employee): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
    }
}

