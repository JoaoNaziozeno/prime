<?php

namespace App\Policies;

use App\Models\Master\User;

class UserPolicy
{
    private function isAdminOrOwner(User $user): bool
    {
        if (function_exists('tenant') && tenant()) {
            return $user->isOwnerInTenant() || $user->hasTenantPermission('team.manage');
        }

        return $user->isAdmin();
    }

    /**
     * Determinar se o usuário pode visualizar qualquer usuário
     */
    public function viewAny(User $user): bool
    {
        return $this->isAdminOrOwner($user);
    }

    /**
     * Determinar se o usuário pode visualizar o usuário
     */
    public function view(User $user, User $target): bool
    {
        if ($this->isAdminOrOwner($user)) {
            return true;
        }

        return $user->id === $target->id;
    }

    /**
     * Determinar se o usuário pode criar usuário
     */
    public function create(User $user): bool
    {
        return $this->isAdminOrOwner($user);
    }

    /**
     * Determinar se o usuário pode atualizar usuário
     */
    public function update(User $user, User $target): bool
    {
        if ($this->isAdminOrOwner($user)) {
            return true;
        }

        return $user->id === $target->id;
    }

    /**
     * Determinar se o usuário pode deletar usuário
     */
    public function delete(User $user, User $target): bool
    {
        return $this->isAdminOrOwner($user) && $user->id !== $target->id;
    }

    /**
     * Determinar se o usuário pode restaurar usuário
     */
    public function restore(User $user, User $target): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Determinar se o usuário pode deletar permanentemente usuário
     */
    public function forceDelete(User $user, User $target): bool
    {
        return $user->isSuperAdmin();
    }
}
