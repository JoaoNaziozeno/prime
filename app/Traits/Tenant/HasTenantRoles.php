<?php

namespace App\Traits\Tenant;

use App\Models\Tenant\Employee;
use App\Models\Tenant\Role;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait HasTenantRoles
{
    /**
     * Get user's roles within the current tenant context.
     */
    public function tenantRoles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'tenant_user_roles', 'user_id', 'role_id')
            ->where($this->qualifyColumn('id'), '=', $this->id); // Workaround to force cross-connection pivot
    }

    /**
     * Return all role names assigned to this user in the current tenant.
     *
     * @return array<int, string>
     */
    public function getTenantRoleNames(): array
    {
        if (!function_exists('tenant') || !tenant()) {
            return [];
        }

        if (!Schema::connection('tenant')->hasTable('tenant_user_roles')) {
            return [];
        }

        return DB::connection('tenant')
            ->table('tenant_user_roles')
            ->join('roles', 'roles.id', '=', 'tenant_user_roles.role_id')
            ->where('tenant_user_roles.user_id', $this->id)
            ->pluck('roles.name')
            ->toArray();
    }

    /**
     * Check if the user has one of the given tenant role names.
     *
     * @param string|array<int, string> $roles
     */
    public function hasTenantRole(string|array $roles): bool
    {
        $targets = array_map(
            fn (string $r) => mb_strtolower(trim($r), 'UTF-8'),
            (array) $roles
        );

        foreach ($this->getTenantRoleNames() as $assigned) {
            if (in_array(mb_strtolower(trim($assigned), 'UTF-8'), $targets, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user is an Owner (Dono / Admin) in the current tenant.
     */
    public function isOwnerInTenant(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $roleNames = $this->getTenantRoleNames();

        if (!empty($roleNames)) {
            foreach ($roleNames as $roleName) {
                $normalized = mb_strtolower(trim($roleName), 'UTF-8');
                if (in_array($normalized, ['dono', 'owner', 'admin', 'administrador'], true)) {
                    return true;
                }
            }

            // User has explicit non-owner tenant roles (e.g. Balcão or Mecânico)
            return false;
        }

        return $this->role === 'admin';
    }

    /**
     * Determine whether the user has the Counter (Balcão) profile in the current tenant.
     */
    public function isCounterInTenant(): bool
    {
        if ($this->isOwnerInTenant()) {
            return false;
        }

        return $this->hasTenantRole(['Balcão', 'Balcao', 'Atendente', 'Recepção', 'Recepcao']);
    }

    /**
     * Determine whether the user has the Mechanic (Mecânico / Eletricista) profile in the current tenant.
     */
    public function isMechanicInTenant(): bool
    {
        if ($this->isOwnerInTenant() || $this->isCounterInTenant()) {
            return false;
        }

        return $this->hasTenantRole(['Mecânico', 'Mecanico', 'Eletricista', 'Funileiro']);
    }

    /**
     * Determine whether the user can view cost prices and profit margins.
     */
    public function canViewCostAndMargin(): bool
    {
        if ($this->isOwnerInTenant()) {
            return true;
        }

        if ($this->isCounterInTenant() || $this->isMechanicInTenant()) {
            return false;
        }

        return $this->hasTenantPermission('financial.view_cost');
    }

    /**
     * Get the Employee record linked to this user in the current tenant.
     */
    public function currentEmployee(): ?Employee
    {
        if (!function_exists('tenant') || !tenant()) {
            return null;
        }

        if (!Schema::connection('tenant')->hasTable('employees')) {
            return null;
        }

        return Employee::where('user_id', $this->id)->first();
    }

    /**
     * Check if user has permission in the current tenant.
     * Owners and Super Admins bypass checks.
     */
    public function hasTenantPermission(string $permissionName): bool
    {
        if ($this->isOwnerInTenant()) {
            return true;
        }

        $roleIds = DB::connection('tenant')
            ->table('tenant_user_roles')
            ->where('user_id', $this->id)
            ->pluck('role_id')
            ->toArray();

        if (empty($roleIds)) {
            return false;
        }

        return DB::connection('tenant')
            ->table('role_permission')
            ->join('permissions', 'role_permission.permission_id', '=', 'permissions.id')
            ->whereIn('role_permission.role_id', $roleIds)
            ->whereIn('permissions.name', [$permissionName, '*'])
            ->exists();
    }

    /**
     * Assign a tenant role to the user.
     */
    public function assignTenantRole(Role|string $role): void
    {
        if (is_string($role)) {
            if (class_exists(\Database\Seeders\Tenant\WorkshopRbacSeeder::class)) {
                \Database\Seeders\Tenant\WorkshopRbacSeeder::ensureSeeded();
            }

            $roleModel = Role::where('name', $role)->first();
            if (!$roleModel) {
                $roleModel = Role::firstOrCreate(
                    ['name' => $role],
                    ['description' => "Perfil {$role}"]
                );
            }
            $role = $roleModel;
        }

        DB::connection('tenant')
            ->table('tenant_user_roles')
            ->updateOrInsert([
                'user_id' => $this->id,
                'role_id' => $role->id,
            ]);
    }

    /**
     * Synchronize the user's single tenant role.
     */
    public function syncTenantRole(Role|string $role): void
    {
        DB::connection('tenant')
            ->table('tenant_user_roles')
            ->where('user_id', $this->id)
            ->delete();

        $this->assignTenantRole($role);
    }

    /**
     * Revoke a tenant role from the user.
     */
    public function revokeTenantRole(Role|string $role): void
    {
        if (is_string($role)) {
            $role = Role::where('name', $role)->firstOrFail();
        }

        DB::connection('tenant')
            ->table('tenant_user_roles')
            ->where('user_id', $this->id)
            ->where('role_id', $role->id)
            ->delete();
    }
}
