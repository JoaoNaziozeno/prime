<?php

namespace App\Services\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeeDataMigrationService
{
    /**
     * Migrate drivers, mechanic/electrician users, and service line assignments into employees.
     *
     * @return array{drivers_migrated: int, users_linked: int, users_created: int, lines_migrated: int}
     */
    public function migrateCurrentTenant(): array
    {
        $stats = [
            'drivers_migrated' => 0,
            'users_linked' => 0,
            'users_created' => 0,
            'lines_migrated' => 0,
        ];

        if (!Schema::connection('tenant')->hasTable('employees')) {
            return $stats;
        }

        $driverEmailMap = [];

        // 1. Copy records from drivers to employees
        if (Schema::connection('tenant')->hasTable('drivers')) {
            $drivers = DB::connection('tenant')
                ->table('drivers')
                ->orderBy('id')
                ->get();

            foreach ($drivers as $driver) {
                $normalizedCpf = Employee::normalizeCpf($driver->cpf ?? null);
                $driverEmail = isset($driver->email) && trim((string) $driver->email) !== ''
                    ? strtolower(trim((string) $driver->email))
                    : null;

                $existing = Employee::where('legacy_driver_id', $driver->id)->first();

                if (!$existing && $normalizedCpf !== null) {
                    $existing = Employee::where('cpf', $normalizedCpf)->first();
                }

                if (!$existing) {
                    $isActive = ($driver->status ?? 'active') === 'active' && empty($driver->deleted_at);

                    $existing = Employee::create([
                        'name' => $driver->name,
                        'nickname' => null,
                        'whatsapp' => $driver->phone ?? null,
                        'cpf' => $normalizedCpf,
                        'function' => Employee::FUNCTION_OTHER,
                        'status' => $isActive ? Employee::STATUS_ACTIVE : Employee::STATUS_INACTIVE,
                        'hired_at' => $driver->hired_at ?? null,
                        'legacy_driver_id' => $driver->id,
                    ]);

                    $stats['drivers_migrated']++;
                } elseif (!$existing->legacy_driver_id) {
                    $existing->update(['legacy_driver_id' => $driver->id]);
                }

                if ($driverEmail !== null) {
                    $driverEmailMap[$driverEmail] = $existing;
                }
            }
        }

        // 2. Link or create employees for tenant users with role "Mecânico" or "Eletricista"
        if (
            Schema::connection('tenant')->hasTable('tenant_user_roles') &&
            Schema::connection('tenant')->hasTable('roles')
        ) {
            $userRoles = DB::connection('tenant')
                ->table('tenant_user_roles')
                ->join('roles', 'roles.id', '=', 'tenant_user_roles.role_id')
                ->select('tenant_user_roles.user_id', 'roles.name as role_name')
                ->get();

            foreach ($userRoles as $userRole) {
                $targetFunction = $this->mapRoleNameToEmployeeFunction((string) $userRole->role_name);
                if ($targetFunction === null) {
                    continue;
                }

                $user = User::withTrashed()->find($userRole->user_id);
                if (!$user) {
                    continue;
                }

                // Already linked by user_id?
                $alreadyLinked = Employee::where('user_id', $user->id)->first();
                if ($alreadyLinked) {
                    if ($alreadyLinked->function === Employee::FUNCTION_OTHER) {
                        $alreadyLinked->update(['function' => $targetFunction]);
                    }
                    continue;
                }

                $matchedEmployee = null;

                // Try matching by CPF if the user object/attributes have cpf
                $userCpf = Employee::normalizeCpf($user->getAttribute('cpf'));
                if ($userCpf !== null) {
                    $matchedEmployee = Employee::where('cpf', $userCpf)
                        ->whereNull('user_id')
                        ->first();
                }

                // Try matching by email against migrated drivers
                $userEmail = strtolower(trim((string) $user->email));
                if (!$matchedEmployee && $userEmail !== '') {
                    if (isset($driverEmailMap[$userEmail]) && $driverEmailMap[$userEmail]->user_id === null) {
                        $matchedEmployee = $driverEmailMap[$userEmail];
                    } elseif (Schema::connection('tenant')->hasTable('drivers')) {
                        $matchingDriver = DB::connection('tenant')
                            ->table('drivers')
                            ->whereRaw('LOWER(TRIM(email)) = ?', [$userEmail])
                            ->first();

                        if ($matchingDriver) {
                            $matchedEmployee = Employee::where('legacy_driver_id', $matchingDriver->id)
                                ->whereNull('user_id')
                                ->first();

                            if (!$matchedEmployee && !empty($matchingDriver->cpf)) {
                                $driverCpf = Employee::normalizeCpf($matchingDriver->cpf);
                                if ($driverCpf !== null) {
                                    $matchedEmployee = Employee::where('cpf', $driverCpf)
                                        ->whereNull('user_id')
                                        ->first();
                                }
                            }
                        }
                    }
                }

                if ($matchedEmployee) {
                    $matchedEmployee->update([
                        'user_id' => $user->id,
                        'function' => $matchedEmployee->function === Employee::FUNCTION_OTHER
                            ? $targetFunction
                            : $matchedEmployee->function,
                        'whatsapp' => $matchedEmployee->whatsapp ?: ($user->phone ?? null),
                    ]);
                    $stats['users_linked']++;
                } else {
                    Employee::create([
                        'name' => $user->name,
                        'nickname' => null,
                        'whatsapp' => $user->phone ?? null,
                        'cpf' => $userCpf,
                        'function' => $targetFunction,
                        'status' => ($user->is_active && !$user->trashed())
                            ? Employee::STATUS_ACTIVE
                            : Employee::STATUS_INACTIVE,
                        'user_id' => $user->id,
                    ]);
                    $stats['users_created']++;
                }
            }
        }

        // 3. Migrate order_service_lines.assigned_to -> employee_id if column exists
        $stats['lines_migrated'] = $this->migrateOrderServiceLinesAssignedTo();

        return $stats;
    }

    public function migrateOrderServiceLinesAssignedTo(): int
    {
        if (
            !Schema::connection('tenant')->hasTable('order_service_lines') ||
            !Schema::connection('tenant')->hasColumn('order_service_lines', 'employee_id')
        ) {
            return 0;
        }

        $lines = DB::connection('tenant')
            ->table('order_service_lines')
            ->whereNotNull('assigned_to')
            ->whereNull('employee_id')
            ->get(['id', 'assigned_to']);

        $migrated = 0;

        foreach ($lines as $line) {
            $raw = trim((string) $line->assigned_to);
            if ($raw === '') {
                continue;
            }

            $employee = null;

            if (ctype_digit($raw)) {
                $numericId = (int) $raw;
                $employee = Employee::where('legacy_driver_id', $numericId)->first()
                    ?? Employee::where('user_id', $numericId)->first()
                    ?? Employee::where('id', $numericId)->first();
            }

            if ($employee) {
                DB::connection('tenant')
                    ->table('order_service_lines')
                    ->where('id', $line->id)
                    ->update(['employee_id' => $employee->id]);
                $migrated++;
            }
        }

        return $migrated;
    }

    protected function mapRoleNameToEmployeeFunction(string $roleName): ?string
    {
        $normalized = mb_strtolower(trim($roleName), 'UTF-8');

        return match ($normalized) {
            'mecânico', 'mecanico', 'mechanic' => Employee::FUNCTION_MECHANIC,
            'eletricista', 'electrician' => Employee::FUNCTION_ELECTRICIAN,
            default => null,
        };
    }

    protected function inferFunctionFromText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $lower = mb_strtolower($text, 'UTF-8');

        if (str_contains($lower, 'mecânico') || str_contains($lower, 'mecanico')) {
            return Employee::FUNCTION_MECHANIC;
        }
        if (str_contains($lower, 'eletricista')) {
            return Employee::FUNCTION_ELECTRICIAN;
        }
        if (str_contains($lower, 'funileiro')) {
            return Employee::FUNCTION_BODYWORKER;
        }
        if (str_contains($lower, 'atendente')) {
            return Employee::FUNCTION_ATTENDANT;
        }

        return null;
    }
}
