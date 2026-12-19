<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zaakiy_threads', function (Blueprint $table): void {
            $table->json('access_permissions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zaakiy_threads', function (Blueprint $table): void {
            $table->dropColumn('access_permissions');
        });
    }
};
