<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['owner_agreements', 'tenant_agreements'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete());
        }
    }

    public function down(): void
    {
        foreach (['tenant_agreements', 'owner_agreements'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropConstrainedForeignId('submitted_by_user_id'));
        }
    }
};
