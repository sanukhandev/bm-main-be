<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_agreement_property_rooms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id');
            $table->foreignId('tenant_agreement_id');
            $table->foreignId('property_id');
            $table->foreignId('property_room_id');
            $table->timestamps();
            $table->unique(['tenant_agreement_id', 'property_room_id'], 'uq_tenant_agreement_rooms_pair');
            $table->foreign(['tenant_agreement_id', 'property_id'], 'fk_tenant_agreement_rooms_property')
                ->references(['tenant_agreement_id', 'property_id'])->on('tenant_agreement_properties')->cascadeOnDelete();
            $table->foreign('property_room_id', 'fk_tenant_agreement_rooms_room')->references('id')->on('property_rooms')->restrictOnDelete();
            $table->foreign('branch_id', 'fk_tenant_agreement_rooms_branch')->references('id')->on('branches')->restrictOnDelete();
            $table->index(['branch_id', 'property_id', 'property_room_id'], 'idx_tenant_agreement_rooms_occupancy');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_agreement_property_rooms');
    }
};
