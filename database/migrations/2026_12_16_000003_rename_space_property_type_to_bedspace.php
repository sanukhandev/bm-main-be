<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('properties')->where('property_type', 'space')->update(['property_type' => 'bedspace']);
    }

    public function down(): void
    {
        DB::table('properties')->where('property_type', 'bedspace')->update(['property_type' => 'space']);
    }
};
