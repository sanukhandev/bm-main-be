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
                $table->string('purpose', 64)->nullable()->after('utilities_paid_by');
                $table->text('furniture_provided')->nullable()->after('purpose');
            });
        }
    }

    public function down(): void
    {
        foreach (['tenant_agreements', 'owner_agreements'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn(['furniture_provided', 'purpose']);
            });
        }
    }
};
