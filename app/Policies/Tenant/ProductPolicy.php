<?php

namespace App\Policies\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Product;

class ProductPolicy
{
    private function hasPermission(User $user, string ...$permissions): bool
    {
        if ($user->isOwnerInTenant()) {
            return true;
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
        return $user->isCounterInTenant() || $user->isMechanicInTenant() || $this->hasPermission($user, 'products.view');
    }

    public function view(User $user, Product $product): bool
    {
        return $user->isCounterInTenant() || $user->isMechanicInTenant() || $this->hasPermission($user, 'products.view');
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'products.create', 'products.manage');
    }

    public function update(User $user, Product $product): bool
    {
        return $this->hasPermission($user, 'products.edit', 'products.update', 'products.manage');
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->isOwnerInTenant() || $this->hasPermission($user, 'products.delete', 'products.manage');
    }

    public function restore(User $user, Product $product): bool
    {
        return $user->isSuperAdmin();
    }

    public function forceDelete(User $user, Product $product): bool
    {
        return $user->isSuperAdmin();
    }
}
