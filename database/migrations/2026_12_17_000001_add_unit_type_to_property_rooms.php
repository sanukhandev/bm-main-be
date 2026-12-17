<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_rooms', function (Blueprint $table): void {
            $table->string('unit_type', 16)->default('others')->after('room_number');
        });
    }

    public function down(): void
    {
        Schema::table('property_rooms', function (Blueprint $table): void {
            $table->dropColumn('unit_type');
        });
    }
};
