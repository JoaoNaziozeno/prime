<?php

use App\Services\Tenant\EmployeeDataMigrationService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(EmployeeDataMigrationService::class)->migrateCurrentTenant();
    }

    public function down(): void
    {
        // Data migration is non-destructive; drivers table remains intact.
    }
};

