<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id');
            $table->foreignId('branch_id');
            $table->string('room_number', 100);
            $table->text('details')->nullable();
            $table->text('utilities')->nullable();
            $table->timestamps();
            $table->unique(['property_id', 'room_number'], 'uq_property_rooms_property_room_number');
            $table->foreign(['property_id', 'branch_id'], 'fk_property_rooms_property_branch')
                ->references(['id', 'branch_id'])->on('properties')->cascadeOnDelete();
            $table->index(['branch_id', 'property_id'], 'idx_property_rooms_branch_property');
        });

        Schema::table('properties', function (Blueprint $table): void {
            $table->dropColumn([
                'electricity_provider',
                'electricity_account_number',
                'cooling_provider',
                'cooling_account_number',
                'gas_provider',
                'gas_connection_type',
                'gas_connection_number',
                'utility_details_json',
            ]);
        });
    }

    public function down(): void
    {
        throw new LogicException('Property room data cannot be restored to the removed property-level utility structure.');
    }
};
