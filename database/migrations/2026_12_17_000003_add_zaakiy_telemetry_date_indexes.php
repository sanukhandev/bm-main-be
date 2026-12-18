<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zaakiy_messages', function (Blueprint $table): void {
            $table->index(['role', 'created_at', 'branch_id'], 'idx_zaakiy_messages_role_date_branch');
            $table->index(['role', 'branch_id', 'created_at'], 'idx_zaakiy_messages_role_branch_date');
        });

        Schema::table('zaakiy_tool_runs', function (Blueprint $table): void {
            $table->index(['created_at', 'branch_id'], 'idx_zaakiy_tool_runs_date_branch');
        });

        Schema::table('zaakiy_action_proposals', function (Blueprint $table): void {
            $table->index(['created_at', 'branch_id'], 'idx_zaakiy_proposals_date_branch');
            $table->index(['branch_id', 'created_at'], 'idx_zaakiy_proposals_branch_date');
        });
    }

    public function down(): void
    {
        Schema::table('zaakiy_action_proposals', function (Blueprint $table): void {
            $table->dropIndex('idx_zaakiy_proposals_branch_date');
            $table->dropIndex('idx_zaakiy_proposals_date_branch');
        });

        Schema::table('zaakiy_tool_runs', function (Blueprint $table): void {
            $table->dropIndex('idx_zaakiy_tool_runs_date_branch');
        });

        Schema::table('zaakiy_messages', function (Blueprint $table): void {
            $table->dropIndex('idx_zaakiy_messages_role_branch_date');
            $table->dropIndex('idx_zaakiy_messages_role_date_branch');
        });
    }
};
