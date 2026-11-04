<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Link público de aprovação do orçamento: guarda apenas o hash SHA-256 do token
        Schema::table('orders_of_service', function (Blueprint $table) {
            $table->string('quote_token_hash', 64)->nullable()->unique()->after('reference_number');
            $table->timestamp('quote_token_expires_at')->nullable()->after('quote_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('orders_of_service', function (Blueprint $table) {
            $table->dropUnique(['quote_token_hash']);
            $table->dropColumn(['quote_token_hash', 'quote_token_expires_at']);
        });
    }
};
