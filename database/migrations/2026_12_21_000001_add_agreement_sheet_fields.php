<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['owner_agreements', 'tenant_agreements'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('electricity_water_payer', 20)->nullable();
                $table->string('sewage_payer', 20)->nullable();
                $table->string('air_conditioning', 20)->nullable();
                $table->string('furnishing_status', 20)->nullable();
                $table->string('cheque_type', 20)->nullable();
                $table->string('electricity_account_no', 100)->nullable();
                $table->string('premise_id', 100)->nullable();
            });
        }
        Schema::table('properties', function (Blueprint $table): void {
            $table->string('area_unit', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn('area_unit');
        });
        foreach (['tenant_agreements', 'owner_agreements'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['electricity_water_payer', 'sewage_payer', 'air_conditioning', 'furnishing_status', 'cheque_type', 'electricity_account_no', 'premise_id']);
            });
        }
    }
};
