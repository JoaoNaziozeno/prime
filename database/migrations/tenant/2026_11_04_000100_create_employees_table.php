<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees')) {
            return;
        }

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('nickname')->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->string('cpf', 14)->nullable()->unique();
            $table->string('function', 30)->default('other'); // mechanic, electrician, bodyworker, attendant, other
            $table->string('status', 20)->default('active'); // active, inactive
            $table->date('hired_at')->nullable();
            $table->string('color', 20)->nullable()->default('#3B82F6');
            $table->unsignedBigInteger('user_id')->nullable()->unique();
            $table->string('invite_token_hash', 64)->nullable()->unique();
            $table->timestamp('invite_token_expires_at')->nullable();
            $table->timestamp('invite_sent_at')->nullable();
            $table->unsignedBigInteger('legacy_driver_id')->nullable()->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('function');
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};

