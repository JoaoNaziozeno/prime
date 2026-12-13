<?php

use App\Services\Tenant\EmployeeDataMigrationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_service_lines') && !Schema::hasColumn('order_service_lines', 'employee_id')) {
            Schema::table('order_service_lines', function (Blueprint $table) {
                $table->foreignId('employee_id')
                    ->nullable()
                    ->after('service_id')
                    ->constrained('employees')
                    ->nullOnDelete();

                $table->index('employee_id');
            });
        }

        app(EmployeeDataMigrationService::class)->migrateOrderServiceLinesAssignedTo();
    }

    public function down(): void
    {
        if (Schema::hasTable('order_service_lines') && Schema::hasColumn('order_service_lines', 'employee_id')) {
            Schema::table('order_service_lines', function (Blueprint $table) {
                $table->dropForeign(['employee_id']);
                $table->dropIndex(['employee_id']);
                $table->dropColumn('employee_id');
            });
        }
    }
};

