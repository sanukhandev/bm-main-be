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
                $table->string('parking_no', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['tenant_agreements', 'owner_agreements'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('parking_no');
            });
        }
    }
};
