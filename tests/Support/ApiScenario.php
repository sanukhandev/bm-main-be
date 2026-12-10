<?php

namespace Tests\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait ApiScenario
{
    protected User $apiUser;

    protected int $branchA;

    protected int $branchB;

    protected int $customerA;

    protected int $customerB;

    protected function seedApiScenario(): void
    {
        $now = now();
        DB::table('roles')->insert([
            ['key' => 'super_admin', 'name' => 'Super Admin', 'scope' => 'global', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'branch_admin', 'name' => 'Branch Admin', 'scope' => 'branch', 'is_system' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'owner', 'name' => 'Owner', 'scope' => 'branch', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tenant', 'name' => 'Tenant', 'scope' => 'branch', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
        foreach (['accounts.view', 'accounts.post', 'accounts.void', 'audit.view', 'agreements.manage', 'agreements.override_coverage', 'billing.manage', 'maintenance.manage', 'customers.manage', 'properties.manage'] as $key) {
            DB::table('permissions')->updateOrInsert(
                ['key' => $key],
                ['name' => $key, 'created_at' => $now, 'updated_at' => $now],
            );
        }
        $branchRole = DB::table('roles')->where('key', 'branch_admin')->value('id');
        foreach (DB::table('permissions')->pluck('id') as $permissionId) {
            DB::table('role_permissions')->insert(['role_id' => $branchRole, 'permission_id' => $permissionId]);
        }

        $this->branchA = $this->branch('E2E-A', 'Test A');
        $this->branchB = $this->branch('E2E-B', 'Test B');
        $this->apiUser = User::query()->create([
            'name' => 'API User',
            'email' => 'api-'.Str::uuid().'@example.com',
            'password' => Hash::make('password'),
        ]);
        DB::table('users')->where('id', $this->apiUser->getKey())->update(['status' => 'active']);
        $this->apiUser->refresh();
        DB::table('branch_user')->insert([
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->getKey(),
            'status' => 'active',
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('branch_user_roles')->insert([
            'branch_id' => $this->branchA,
            'user_id' => $this->apiUser->getKey(),
            'role_id' => DB::table('roles')->where('key', 'branch_admin')->value('id'),
            'created_at' => $now,
        ]);
        $this->customerA = $this->customer($this->branchA, 'A-001');
        $this->customerB = $this->customer($this->branchB, 'B-001');
    }

    protected function branch(string $code, string $name): int
    {
        return DB::table('branches')->insertGetId([
            'code' => $code,
            'name' => $name,
            'status' => 'active',
            'timezone' => 'Asia/Dubai',
            'currency_code' => 'AED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function customer(int $branchId, string $code): int
    {
        return DB::table('customers')->insertGetId([
            'branch_id' => $branchId,
            'customer_code' => $code,
            'customer_type' => 'individual',
            'display_name' => $code,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function assignCustomerRole(int $branchId, int $customerId, string $role): void
    {
        DB::table('customer_role_assignments')->insert([
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'role' => $role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function branchRequest(?string $branchId = null)
    {
        return $this->withHeader('X-Branch-Id', $branchId ?? (string) $this->branchA);
    }

    protected function agreementInstallments(int $count, ?string $totalAmount = null, ?string $startDate = null): array
    {
        $baseCents = $totalAmount !== null ? intdiv((int) round(((float) $totalAmount) * 100), $count) : null;
        $remainderCents = $totalAmount !== null ? ((int) round(((float) $totalAmount) * 100)) - ($baseCents * $count) : 0;
        $start = $startDate !== null ? CarbonImmutable::parse($startDate) : null;

        return array_map(function (int $number) use ($count, $baseCents, $remainderCents, $start): array {
            $line = [
                'installment_no' => $number,
                'category' => 'rent',
                'particulars' => 'Test rent installment '.$number,
            ];
            if ($baseCents !== null) {
                $cents = $baseCents + ($number === $count ? $remainderCents : 0);
                $line['amount'] = number_format($cents / 100, 2, '.', '');
            }
            if ($start !== null) {
                $line['due_date'] = $start->addMonthsNoOverflow($number - 1)->toDateString();
            }

            return $line;
        }, range(1, $count));
    }
}
