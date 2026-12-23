<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->updateOrInsert(['key' => 'agreements.disputes'], ['name' => 'Raise and comment on agreement disputes', 'created_at' => $now, 'updated_at' => $now]);
        $permission = DB::table('permissions')->where('key', 'agreements.disputes')->value('id');
        $roles = DB::table('roles')->whereIn('key', ['super_admin', 'branch_admin'])->pluck('id');
        foreach ($roles as $role) {
            DB::table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('key', 'agreements.disputes')->value('id');
        if ($id) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
        }
        DB::table('permissions')->where('key', 'agreements.disputes')->delete();
    }
};
