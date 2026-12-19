<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Services\IdentityVerificationService;
use App\Services\Zaakiy\Agent\ZaakiyToolRegistry;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class DevReleaseAuditRegressionTest extends TestCase
{
    use ApiScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedApiScenario();
        $this->actingAs($this->apiUser, 'web');
    }

    public function test_used_verification_cannot_be_released_by_a_failed_customer_request(): void
    {
        $identity = '784-1990-1234567-1';
        $token = app(IdentityVerificationService::class)->issue($identity, $this->apiUser, $this->branchA);
        $payload = [
            'customer_type' => 'individual',
            'display_name' => 'Verified customer',
            'identity_no' => $identity,
            'roles' => ['owner'],
            'identity_verification_token' => $token,
        ];

        $this->branchRequest()->postJson('/api/v1/customers', $payload)->assertCreated();
        $this->branchRequest()->postJson('/api/v1/customers', $payload)->assertUnprocessable();
        $this->branchRequest()->postJson('/api/v1/customers', $payload)->assertUnprocessable();
        $this->assertSame(1, DB::table('customers')->where('identity_no', $identity)->count());
    }

    public function test_pending_legacy_reset_refuses_to_delete_business_records(): void
    {
        $id = DB::table('properties')->insertGetId([
            'branch_id' => $this->branchA,
            'owner_customer_id' => $this->customerA,
            'property_code' => 'P-GUARD',
            'property_type' => 'villa',
            'name' => 'Guarded',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_12_09_000001_clear_legacy_property_agreement_data.php');
        try {
            $migration->up();
            $this->fail('Expected the reset to be blocked.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Legacy reset blocked', $exception->getMessage());
        }
        $this->assertDatabaseHas('properties', ['id' => $id]);
    }

    public function test_owner_summary_counts_all_active_agreements(): void
    {
        $this->assignCustomerRole($this->branchA, $this->customerA, 'owner');
        for ($i = 1; $i <= 7; $i++) {
            DB::table('owner_agreements')->insert([
                'branch_id' => $this->branchA,
                'agreement_no' => 'OA-COUNT-'.$i,
                'owner_customer_id' => $this->customerA,
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->addDays($i)->toDateString(),
                'total_amount' => 1000,
                'currency_code' => 'AED',
                'payment_count' => 1,
                'payment_mode' => 'cheque',
                'status' => 'approved',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $branch = new BranchContext;
        $branch->set(Branch::query()->findOrFail($this->branchA));
        $result = app(ZaakiyToolRegistry::class)->execute('get_owner_360', ['owner_id' => $this->customerA], $this->apiUser, $branch);
        $this->assertSame(7, $result->skillResult->summaryMetrics['active_owner_agreement_count']);
        $this->assertSame(7, $result->skillResult->summaryMetrics['agreements_expiring_within_30_days']);
        $this->assertSame(now()->addDay()->toDateString(), $result->skillResult->summaryMetrics['nearest_owner_agreement_expiry_date']);
    }
}
