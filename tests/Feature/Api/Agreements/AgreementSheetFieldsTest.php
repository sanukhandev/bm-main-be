<?php

namespace Tests\Feature\Api\Agreements;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class AgreementSheetFieldsTest extends TestCase
{
    use ApiScenario, RefreshDatabase;

    private int $tenantId;

    private int $propertyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedApiScenario();
        $this->tenantId = $this->customer($this->branchA, 'A-TENANT');
        $this->assignCustomerRole($this->branchA, $this->customerA, 'owner');
        $this->assignCustomerRole($this->branchA, $this->tenantId, 'tenant');
        $this->propertyId = DB::table('properties')->insertGetId([
            'branch_id' => $this->branchA,
            'owner_customer_id' => $this->customerA,
            'property_code' => 'A-PFP-001',
            'property_type' => 'apartment',
            'name' => 'Purpose Furniture Flat',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($this->apiUser, 'web');
    }

    public function test_sheet_fields_round_trip_for_both_agreement_types(): void
    {
        $owner = $this->createOwner();
        $tenant = $this->createTenant($owner['id']);
        $fields = [
            'electricity_water_payer' => 'tenant',
            'sewage_payer' => 'owner',
            'air_conditioning' => 'included',
            'furnishing_status' => 'furnished',
            'cheque_type' => 'dated',
            'electricity_account_no' => 'AC-123',
            'premise_id' => 'P-456',
            'parking_no' => 'PARK-14',
            'terms_text' => 'Additional terms',
        ];

        foreach (['owner' => $owner, 'tenant' => $tenant] as $type => $agreement) {
            $url = '/api/v1/'.$type.'-agreements/'.$agreement['id'];
            $this->branchRequest()->patchJson($url, $fields)->assertOk();
            $response = $this->branchRequest()->getJson($url)->assertOk();
            foreach ($fields as $key => $value) {
                $response->assertJsonPath('data.'.$key, $value);
                $this->assertDatabaseHas($type.'_agreements', ['id' => $agreement['id'], $key => $value]);
            }
            $this->branchRequest()->patchJson($url, ['air_conditioning' => 'invalid'])
                ->assertUnprocessable()->assertJsonValidationErrors(['air_conditioning']);
            $this->branchRequest()->patchJson($url, ['electricity_account_no' => null])
                ->assertOk()->assertJsonPath('data.electricity_account_no', null);
        }
    }

    private function createOwner(): array
    {
        return $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '12000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => $this->agreementInstallments(1, '12000.00', '2026-01-01'),
        ])->assertCreated()->json('data');
    }

    private function createTenant(int $ownerAgreementId): array
    {
        return $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $ownerAgreementId,
            ]],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '24000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => $this->agreementInstallments(1, '24000.00', '2026-01-01'),
        ])->assertCreated()->json('data');
    }
}
