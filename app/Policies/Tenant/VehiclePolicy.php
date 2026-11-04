<?php

namespace App\Policies\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Vehicle;

class VehiclePolicy
{
    private function hasPermission(User $user, string ...$permissions): bool
    {
        if ($user->isOwnerInTenant() || $user->isCounterInTenant()) {
            return true;
        }

        if ($user->isMechanicInTenant()) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($user->hasTenantPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, 'vehicles.view');
    }

    public function view(User $user, Vehicle $vehicle): bool
    {
        return $this->hasPermission($user, 'vehicles.view');
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'vehicles.create');
    }

    public function update(User $user, Vehicle $vehicle): bool
    {
        return $this->hasPermission($user, 'vehicles.update', 'vehicles.edit');
    }

    public function delete(User $user, Vehicle $vehicle): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('vehicles.delete');
    }

    public function restore(User $user, Vehicle $vehicle): bool
    {
        return $user->isOwnerInTenant();
    }

    public function forceDelete(User $user, Vehicle $vehicle): bool
    {
        return $user->isSuperAdmin();
    }

    public function maintenance(User $user, Vehicle $vehicle): bool
    {
        return $this->hasPermission($user, 'vehicles.update');
    }
}
