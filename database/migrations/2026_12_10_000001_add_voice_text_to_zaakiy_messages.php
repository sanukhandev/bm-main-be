<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zaakiy_messages', function (Blueprint $table): void {
            $table->text('voice_text')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('zaakiy_messages', function (Blueprint $table): void {
            $table->dropColumn('voice_text');
        });
    }
};
