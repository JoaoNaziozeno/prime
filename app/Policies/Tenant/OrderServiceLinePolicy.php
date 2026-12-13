<?php

namespace App\Policies\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\OrderServiceLine;

class OrderServiceLinePolicy
{
    protected function isAssignedToMechanic(User $user, OrderServiceLine $line): bool
    {
        $employee = $user->currentEmployee();

        if ($employee && (int) $line->employee_id === (int) $employee->id) {
            return true;
        }

        return $line->assigned_to !== null && (string) $line->assigned_to === (string) $user->id;
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant()) {
            return $this->isAssignedToMechanic($user, $line);
        }

        return true;
    }

    public function create(User $user): bool
    {
        if ($user->isMechanicInTenant()) {
            return false;
        }

        return true;
    }

    public function update(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant() && !$this->isAssignedToMechanic($user, $line)) {
            return false;
        }

        $order = $line->order;
        return $order ? ($order->isDraft() || $order->isApproved() || $order->isInProgress()) : true;
    }

    public function delete(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant()) {
            return false;
        }

        $order = $line->order;
        return $order ? ($order->isDraft() || $order->isApproved() || $order->isInProgress()) : true;
    }

    public function restore(User $user, OrderServiceLine $line): bool
    {
        return $user->isSuperAdmin();
    }

    public function forceDelete(User $user, OrderServiceLine $line): bool
    {
        return $user->isSuperAdmin();
    }

    public function start(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant() && !$this->isAssignedToMechanic($user, $line)) {
            return false;
        }

        return $line->canStart();
    }

    public function complete(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant() && !$this->isAssignedToMechanic($user, $line)) {
            return false;
        }

        return $line->canComplete();
    }

    public function cancel(User $user, OrderServiceLine $line): bool
    {
        if ($user->isMechanicInTenant()) {
            return false;
        }

        return $line->canCancel();
    }
}
