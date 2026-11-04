<?php

namespace App\Console\Commands;

use App\Models\Master\Tenant;
use App\Services\Tenant\EmployeeDataMigrationService;
use Illuminate\Console\Command;

class MigrateTenantEmployeesCommand extends Command
{
    protected $signature = 'tenant:migrate-employees {--tenant= : Slug ou ID específico do tenant}';

    protected $description = 'Migra registros de drivers e usuários Mecânico/Eletricista para a tabela employees sem duplicar';

    public function handle(EmployeeDataMigrationService $migrationService): int
    {
        $tenantFilter = $this->option('tenant');

        // If tenancy is already initialized (e.g., inside a tenant test or context) and no explicit filter was passed
        if (!$tenantFilter && function_exists('tenant') && tenant()) {
            $stats = $migrationService->migrateCurrentTenant();
            $this->info(sprintf(
                'Tenant [%s]: %d drivers migrados, %d usuários vinculados, %d usuários criados, %d linhas de OS migradas.',
                tenant()->slug ?? tenant()->id,
                $stats['drivers_migrated'],
                $stats['users_linked'],
                $stats['users_created'],
                $stats['lines_migrated']
            ));

            return self::SUCCESS;
        }

        $query = Tenant::query()->where('status', 'active');
        if ($tenantFilter) {
            $query->where(function ($q) use ($tenantFilter) {
                $q->where('slug', $tenantFilter)->orWhere('id', $tenantFilter);
            });
        }

        $tenants = $query->get();

        foreach ($tenants as $tenant) {
            tenancy()->initialize($tenant);
            $stats = $migrationService->migrateCurrentTenant();

            $this->info(sprintf(
                'Tenant [%s]: %d drivers migrados, %d usuários vinculados, %d usuários criados, %d linhas de OS migradas.',
                $tenant->slug ?? $tenant->id,
                $stats['drivers_migrated'],
                $stats['users_linked'],
                $stats['users_created'],
                $stats['lines_migrated']
            ));
        }

        return self::SUCCESS;
    }
}

