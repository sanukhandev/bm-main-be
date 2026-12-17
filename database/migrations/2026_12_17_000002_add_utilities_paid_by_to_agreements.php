<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['owner_agreements', 'tenant_agreements'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('utilities_paid_by', 16)->nullable()->after('payment_mode');
            });
        }
    }

    public function down(): void
    {
        foreach (['tenant_agreements', 'owner_agreements'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('utilities_paid_by');
            });
        }
    }
};
