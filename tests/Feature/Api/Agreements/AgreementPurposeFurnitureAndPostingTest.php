<?php

namespace Tests\Feature\Api\Agreements;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class AgreementPurposeFurnitureAndPostingTest extends TestCase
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

    public function test_owner_and_tenant_agreements_persist_and_return_purpose_and_furniture_provided(): void
    {
        $owner = $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '12000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'purpose' => 'office',
            'furniture_provided' => '6 desks, 6 chairs, conference table',
            'installments' => $this->agreementInstallments(1, '12000.00', '2026-01-01'),
        ])->assertCreated()
            ->assertJsonPath('data.purpose', 'office')
            ->assertJsonPath('data.furniture_provided', '6 desks, 6 chairs, conference table')
            ->json('data');

        $this->assertDatabaseHas('owner_agreements', [
            'id' => $owner['id'],
            'purpose' => 'office',
            'furniture_provided' => '6 desks, 6 chairs, conference table',
        ]);

        $this->branchRequest()->patchJson('/api/v1/owner-agreements/'.$owner['id'], [
            'purpose' => 'commercial_other',
            'furniture_provided' => 'Updated office pantry and cabinets',
        ])->assertOk()
            ->assertJsonPath('data.purpose', 'commercial_other')
            ->assertJsonPath('data.furniture_provided', 'Updated office pantry and cabinets');

        $this->branchRequest()->getJson('/api/v1/owner-agreements/'.$owner['id'])
            ->assertOk()
            ->assertJsonPath('data.purpose', 'commercial_other')
            ->assertJsonPath('data.furniture_provided', 'Updated office pantry and cabinets');

        $tenant = $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $owner['id'],
            ]],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '24000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'purpose' => 'family_accommodation',
            'furniture_provided' => '2 beds, sofa set, refrigerator',
            'installments' => $this->agreementInstallments(1, '24000.00', '2026-01-01'),
        ])->assertCreated()
            ->assertJsonPath('data.purpose', 'family_accommodation')
            ->assertJsonPath('data.furniture_provided', '2 beds, sofa set, refrigerator')
            ->json('data');

        $this->assertDatabaseHas('tenant_agreements', [
            'id' => $tenant['id'],
            'purpose' => 'family_accommodation',
            'furniture_provided' => '2 beds, sofa set, refrigerator',
        ]);

        $this->branchRequest()->patchJson('/api/v1/tenant-agreements/'.$tenant['id'], [
            'purpose' => 'residential_other',
            'furniture_provided' => 'Updated bedroom wardrobes',
        ])->assertOk()
            ->assertJsonPath('data.purpose', 'residential_other')
            ->assertJsonPath('data.furniture_provided', 'Updated bedroom wardrobes');

        $this->branchRequest()->getJson('/api/v1/tenant-agreements/'.$tenant['id'])
            ->assertOk()
            ->assertJsonPath('data.purpose', 'residential_other')
            ->assertJsonPath('data.furniture_provided', 'Updated bedroom wardrobes');
    }

    public function test_invalid_purpose_returns_unprocessable_entity(): void
    {
        $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '12000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'purpose' => 'invalid_purpose_slug',
            'installments' => $this->agreementInstallments(1, '12000.00', '2026-01-01'),
        ])->assertStatus(422)->assertJsonValidationErrors(['purpose']);

        $owner = $this->createOwner();

        $this->branchRequest()->patchJson('/api/v1/owner-agreements/'.$owner['id'], [
            'purpose' => 'not_allowed',
        ])->assertStatus(422)->assertJsonValidationErrors(['purpose']);

        $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $owner['id'],
            ]],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '24000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'purpose' => 'unknown_usage',
            'installments' => $this->agreementInstallments(1, '24000.00', '2026-01-01'),
        ])->assertStatus(422)->assertJsonValidationErrors(['purpose']);

        $tenant = $this->createTenant($owner['id']);

        $this->branchRequest()->patchJson('/api/v1/tenant-agreements/'.$tenant['id'], [
            'purpose' => 'unknown_usage',
        ])->assertStatus(422)->assertJsonValidationErrors(['purpose']);
    }

    public function test_sewage_charges_and_office_charges_installments_serialize_authoritative_directions(): void
    {
        $ownerInstallments = [
            [
                'installment_no' => 1,
                'due_date' => '2026-01-01',
                'amount' => '12000.00',
                'category' => 'rent',
                'particulars' => 'Owner Rent 1',
                'payment_mode' => 'cash',
            ],
            [
                'installment_no' => 2,
                'due_date' => '2026-01-05',
                'amount' => '500.00',
                'category' => 'sewage_charges',
                'particulars' => 'Municipality sewage charge',
                'payment_mode' => 'cash',
            ],
            [
                'installment_no' => 3,
                'due_date' => '2026-01-10',
                'amount' => '350.00',
                'category' => 'office_charges',
                'particulars' => 'Owner office fee',
                'payment_mode' => 'cash',
            ],
        ];

        $owner = $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '12000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => $ownerInstallments,
        ])->assertCreated()->json('data');

        $ownerByCategory = collect($owner['installments'])->keyBy('category');
        $this->assertSame('outward', $ownerByCategory['rent']['direction']);
        $this->assertStringContainsString('/OUTWARD/RENT/', $ownerByCategory['rent']['transaction_reference']);
        $this->assertSame('outward', $ownerByCategory['sewage_charges']['direction']);
        $this->assertStringContainsString('/OUTWARD/SEWAGE_CHARGES/', $ownerByCategory['sewage_charges']['transaction_reference']);
        $this->assertSame('inward', $ownerByCategory['office_charges']['direction']);
        $this->assertStringContainsString('/INWARD/OFFICE_CHARGES/', $ownerByCategory['office_charges']['transaction_reference']);

        $tenantInstallments = [
            [
                'installment_no' => 1,
                'due_date' => '2026-01-01',
                'amount' => '24000.00',
                'category' => 'rent',
                'particulars' => 'Tenant Rent 1',
                'payment_mode' => 'cash',
            ],
            [
                'installment_no' => 2,
                'due_date' => '2026-01-05',
                'amount' => '450.00',
                'category' => 'sewage_charges',
                'particulars' => 'Tenant sewage charge',
                'payment_mode' => 'cash',
            ],
            [
                'installment_no' => 3,
                'due_date' => '2026-01-10',
                'amount' => '300.00',
                'category' => 'office_charges',
                'particulars' => 'Tenant office fee',
                'payment_mode' => 'cash',
            ],
        ];

        $tenant = $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $owner['id'],
            ]],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '24000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => $tenantInstallments,
        ])->assertCreated()->json('data');

        $tenantByCategory = collect($tenant['installments'])->keyBy('category');
        $this->assertSame('inward', $tenantByCategory['rent']['direction']);
        $this->assertStringContainsString('/INWARD/RENT/', $tenantByCategory['rent']['transaction_reference']);
        $this->assertSame('outward', $tenantByCategory['sewage_charges']['direction']);
        $this->assertStringContainsString('/OUTWARD/SEWAGE_CHARGES/', $tenantByCategory['sewage_charges']['transaction_reference']);
        $this->assertSame('inward', $tenantByCategory['office_charges']['direction']);
        $this->assertStringContainsString('/INWARD/OFFICE_CHARGES/', $tenantByCategory['office_charges']['transaction_reference']);

        $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/additional-payments', [
            'direction' => 'outward',
            'category' => 'sewage_charges',
            'particulars' => 'Extra sewage tanker bill',
            'amount' => '250.00',
            'due_date' => '2026-02-01',
            'payment_mode' => 'cash',
        ])->assertOk()->assertJsonPath('data.category', 'sewage_charges');
    }

    public function test_renewing_agreement_carries_forward_purpose_furniture_provided_and_utilities_paid_by(): void
    {
        $owner = $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'total_amount' => '12000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'utilities_paid_by' => 'owner',
            'purpose' => 'warehouse',
            'furniture_provided' => 'Heavy duty shelving racks',
            'installments' => $this->agreementInstallments(1, '12000.00', '2025-01-01'),
        ])->assertCreated()->json('data');

        $renewedOwner = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/renew', [
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ])->assertOk()
            ->assertJsonPath('data.utilities_paid_by', 'owner')
            ->assertJsonPath('data.purpose', 'warehouse')
            ->assertJsonPath('data.furniture_provided', 'Heavy duty shelving racks')
            ->json('data');

        $this->assertSame($owner['id'], $renewedOwner['renewed_from_agreement_id']);

        $tenant = $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $owner['id'],
            ]],
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'total_amount' => '24000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'utilities_paid_by' => 'tenant',
            'purpose' => 'staff_accommodation',
            'furniture_provided' => 'Bunk beds and lockers',
            'installments' => $this->agreementInstallments(1, '24000.00', '2025-01-01'),
        ])->assertCreated()->json('data');

        $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/extend', [
            'new_end_date' => '2027-12-31',
            'reason' => 'Cover tenant renewal period',
        ])->assertOk();

        $renewedTenant = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/renew', [
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ])->assertOk()
            ->assertJsonPath('data.utilities_paid_by', 'tenant')
            ->assertJsonPath('data.purpose', 'staff_accommodation')
            ->assertJsonPath('data.furniture_provided', 'Bunk beds and lockers')
            ->json('data');

        $this->assertSame($tenant['id'], $renewedTenant['renewed_from_agreement_id']);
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
