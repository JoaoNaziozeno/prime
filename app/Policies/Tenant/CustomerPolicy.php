<?php

namespace App\Policies\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Customer;

class CustomerPolicy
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
        return $this->hasPermission($user, 'customers.view');
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->hasPermission($user, 'customers.view');
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'customers.create');
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->hasPermission($user, 'customers.edit', 'customers.update');
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $user->isOwnerInTenant() || $user->hasTenantPermission('customers.delete');
    }

    public function restore(User $user, Customer $customer): bool
    {
        return $user->isOwnerInTenant();
    }

    public function forceDelete(User $user, Customer $customer): bool
    {
        return $user->isSuperAdmin();
    }
}
