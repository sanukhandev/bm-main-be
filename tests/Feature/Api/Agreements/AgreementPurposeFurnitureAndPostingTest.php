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

    public function test_posting_category_override_and_security_installments_uses_authoritative_direction_and_party(): void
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
            'installments' => [
                [
                    'installment_no' => 1,
                    'due_date' => '2026-01-01',
                    'amount' => '12000.00',
                    'category' => 'rent',
                    'particulars' => 'Owner Rent',
                    'payment_mode' => 'cash',
                ],
                [
                    'installment_no' => 2,
                    'due_date' => '2026-01-05',
                    'amount' => '350.00',
                    'category' => 'office_charges',
                    'particulars' => 'Owner office fee',
                    'payment_mode' => 'cash',
                ],
                [
                    'installment_no' => 3,
                    'due_date' => '2026-01-10',
                    'amount' => '1500.00',
                    'category' => 'security',
                    'particulars' => 'Owner security deposit',
                    'payment_mode' => 'cash',
                ],
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('owner', $owner['id']);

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
            'installments' => [
                [
                    'installment_no' => 1,
                    'due_date' => '2026-01-01',
                    'amount' => '24000.00',
                    'category' => 'rent',
                    'particulars' => 'Tenant Rent',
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
                    'amount' => '2000.00',
                    'category' => 'security',
                    'particulars' => 'Tenant security deposit',
                    'payment_mode' => 'cash',
                ],
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('tenant', $tenant['id']);

        $ownerByCategory = collect($owner['installments'])->keyBy('category');
        $tenantByCategory = collect($tenant['installments'])->keyBy('category');

        // Tenant sewage_charges -> outward (OUTWARD_RECEIPT), party is tenant
        $tenantSewageTx = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/payments', [
            'installment_id' => $tenantByCategory['sewage_charges']['id'],
            'amount' => '450.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-05',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'outward')
            ->assertJsonPath('data.party.id', $this->tenantId)
            ->json('data');
        $this->assertStringContainsString('-OR-', $tenantSewageTx['document_no']);
        $this->assertDatabaseHas('account_transactions', [
            'id' => $tenantSewageTx['id'],
            'direction' => 'outward',
            'party_customer_id' => $this->tenantId,
        ]);

        // Owner office_charges -> inward (INWARD_RECEIPT), party is owner
        $ownerOfficeTx = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/payments', [
            'installment_id' => $ownerByCategory['office_charges']['id'],
            'amount' => '350.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-05',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'inward')
            ->assertJsonPath('data.party.id', $this->customerA)
            ->json('data');
        $this->assertStringContainsString('-IR-', $ownerOfficeTx['document_no']);
        $this->assertDatabaseHas('account_transactions', [
            'id' => $ownerOfficeTx['id'],
            'direction' => 'inward',
            'party_customer_id' => $this->customerA,
        ]);

        // Owner security -> outward (OUTWARD_RECEIPT), party is owner
        $ownerSecurityTx = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/payments', [
            'installment_id' => $ownerByCategory['security']['id'],
            'amount' => '1500.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-10',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'outward')
            ->assertJsonPath('data.party.id', $this->customerA)
            ->json('data');
        $this->assertStringContainsString('-OR-', $ownerSecurityTx['document_no']);
        $this->assertDatabaseHas('account_transactions', [
            'id' => $ownerSecurityTx['id'],
            'direction' => 'outward',
            'party_customer_id' => $this->customerA,
        ]);

        // Tenant security -> inward (INWARD_RECEIPT), party is tenant
        $tenantSecurityTx = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/payments', [
            'installment_id' => $tenantByCategory['security']['id'],
            'amount' => '2000.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-10',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'inward')
            ->assertJsonPath('data.party.id', $this->tenantId)
            ->json('data');
        $this->assertStringContainsString('-IR-', $tenantSecurityTx['document_no']);
        $this->assertDatabaseHas('account_transactions', [
            'id' => $tenantSecurityTx['id'],
            'direction' => 'inward',
            'party_customer_id' => $this->tenantId,
        ]);
    }

    public function test_lump_sum_posting_excludes_opposite_direction_installments(): void
    {
        $owner = $this->createOwner();
        $this->approveAgreement('owner', $owner['id']);

        $tenant = $this->branchRequest()->postJson('/api/v1/tenant-agreements', [
            'tenant_customer_id' => $this->tenantId,
            'properties' => [[
                'property_id' => $this->propertyId,
                'source_owner_agreement_id' => $owner['id'],
            ]],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '1000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => [
                [
                    'installment_no' => 1,
                    'due_date' => '2026-01-01',
                    'amount' => '1000.00',
                    'category' => 'rent',
                    'particulars' => 'Tenant Rent 1',
                    'payment_mode' => 'cash',
                ],
                [
                    'installment_no' => 2,
                    'due_date' => '2026-01-05',
                    'amount' => '200.00',
                    'category' => 'sewage_charges',
                    'particulars' => 'Tenant sewage charge',
                    'payment_mode' => 'cash',
                ],
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('tenant', $tenant['id']);

        $byCategory = collect($tenant['installments'])->keyBy('category');

        // Attempting lump-sum for 1200.00 (rent + sewage) rejects with 422 PAYMENT_EXCEEDS_OUTSTANDING
        $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/payments', [
            'amount' => '1200.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-01',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_EXCEEDS_OUTSTANDING');

        // Lump-sum for 1000.00 allocates only to rent (inward) and leaves sewage_charges pending
        $tx = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/payments', [
            'amount' => '1000.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-01',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'inward')
            ->assertJsonPath('data.party.id', $this->tenantId)
            ->json('data');
        $this->assertStringContainsString('-IR-', $tx['document_no']);

        $this->assertDatabaseHas('tenant_agreement_installments', [
            'id' => $byCategory['rent']['id'],
            'status' => 'paid',
            'paid_amount' => '1000.00',
        ]);
        $this->assertDatabaseHas('tenant_agreement_installments', [
            'id' => $byCategory['sewage_charges']['id'],
            'status' => 'pending',
            'paid_amount' => '0.00',
        ]);
        $this->assertDatabaseCount('account_transaction_allocations', 1);
        $this->assertDatabaseHas('account_transaction_allocations', [
            'account_transaction_id' => $tx['id'],
            'tenant_agreement_installment_id' => $byCategory['rent']['id'],
            'amount' => '1000.00',
        ]);
    }

    public function test_owner_lump_sum_posting_excludes_opposite_direction_installments(): void
    {
        $owner = $this->branchRequest()->postJson('/api/v1/owner-agreements', [
            'owner_customer_id' => $this->customerA,
            'property_ids' => [$this->propertyId],
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'total_amount' => '1000.00',
            'currency_code' => 'AED',
            'payment_count' => 1,
            'payment_mode' => 'cash',
            'installments' => [
                [
                    'installment_no' => 1,
                    'due_date' => '2026-01-01',
                    'amount' => '1000.00',
                    'category' => 'rent',
                    'particulars' => 'Owner Rent 1',
                    'payment_mode' => 'cash',
                ],
                [
                    'installment_no' => 2,
                    'due_date' => '2026-01-05',
                    'amount' => '200.00',
                    'category' => 'office_charges',
                    'particulars' => 'Owner office charge',
                    'payment_mode' => 'cash',
                ],
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('owner', $owner['id']);

        $byCategory = collect($owner['installments'])->keyBy('category');

        // Attempting lump-sum for 1200.00 (rent + office_charges) rejects with 422 PAYMENT_EXCEEDS_OUTSTANDING
        $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/payments', [
            'amount' => '1200.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-01',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_EXCEEDS_OUTSTANDING');

        // Lump-sum for 1000.00 allocates only to rent (outward) and leaves office_charges pending
        $tx = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/payments', [
            'amount' => '1000.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-01',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'outward')
            ->assertJsonPath('data.party.id', $this->customerA)
            ->json('data');
        $this->assertStringContainsString('-OR-', $tx['document_no']);

        $this->assertDatabaseHas('owner_agreement_installments', [
            'id' => $byCategory['rent']['id'],
            'status' => 'paid',
            'paid_amount' => '1000.00',
        ]);
        $this->assertDatabaseHas('owner_agreement_installments', [
            'id' => $byCategory['office_charges']['id'],
            'status' => 'pending',
            'paid_amount' => '0.00',
        ]);
        $this->assertDatabaseCount('account_transaction_allocations', 1);
        $this->assertDatabaseHas('account_transaction_allocations', [
            'account_transaction_id' => $tx['id'],
            'owner_agreement_installment_id' => $byCategory['rent']['id'],
            'amount' => '1000.00',
        ]);
    }

    public function test_voiding_flipped_direction_installment_payment_restores_pending_status(): void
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
            'installments' => [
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
                    'amount' => '350.00',
                    'category' => 'office_charges',
                    'particulars' => 'Owner office fee',
                    'payment_mode' => 'cash',
                ],
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('owner', $owner['id']);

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
            'installments' => [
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
            ],
        ])->assertCreated()->json('data');

        $this->approveAgreement('tenant', $tenant['id']);

        $ownerOfficeId = collect($owner['installments'])->firstWhere('category', 'office_charges')['id'];
        $tenantSewageId = collect($tenant['installments'])->firstWhere('category', 'sewage_charges')['id'];

        $ownerOfficeTx = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/payments', [
            'installment_id' => $ownerOfficeId,
            'amount' => '350.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-05',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'inward')
            ->json('data');

        $tenantSewageTx = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/payments', [
            'installment_id' => $tenantSewageId,
            'amount' => '450.00',
            'payment_mode' => 'cash',
            'payment_date' => '2026-01-05',
        ])->assertCreated()
            ->assertJsonPath('data.direction', 'outward')
            ->json('data');

        $this->branchRequest()->postJson('/api/v1/accounts/transactions/'.$ownerOfficeTx['id'].'/void', [
            'reason' => 'Reversed duplicate office fee',
        ])->assertOk()
            ->assertJsonPath('data.status', 'void');

        $this->branchRequest()->postJson('/api/v1/accounts/transactions/'.$tenantSewageTx['id'].'/void', [
            'reason' => 'Reversed duplicate sewage charge',
        ])->assertOk()
            ->assertJsonPath('data.status', 'void');

        $this->assertDatabaseHas('account_transactions', [
            'id' => $ownerOfficeTx['id'],
            'status' => 'void',
        ]);
        $this->assertDatabaseHas('owner_agreement_installments', [
            'id' => $ownerOfficeId,
            'status' => 'pending',
            'paid_amount' => '0.00',
        ]);

        $this->assertDatabaseHas('account_transactions', [
            'id' => $tenantSewageTx['id'],
            'status' => 'void',
        ]);
        $this->assertDatabaseHas('tenant_agreement_installments', [
            'id' => $tenantSewageId,
            'status' => 'pending',
            'paid_amount' => '0.00',
        ]);
    }

    public function test_additional_payment_lines_enforce_authoritative_direction_on_create_and_post(): void
    {
        $owner = $this->createOwner();
        $this->approveAgreement('owner', $owner['id']);
        $tenant = $this->createTenant($owner['id']);
        $this->approveAgreement('tenant', $tenant['id']);

        // sewage_charges on tenant (client sends inward) -> stored & posted as outward (OUTWARD_RECEIPT)
        $sewageLine = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/additional-payments', [
            'direction' => 'inward',
            'category' => 'sewage_charges',
            'particulars' => 'Municipality sewage charge',
            'amount' => '250.00',
            'due_date' => '2026-02-01',
            'payment_mode' => 'cash',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'outward')
            ->json('data');

        $sewageTx = $this->branchRequest()->patchJson('/api/v1/tenant-agreements/'.$tenant['id'].'/additional-payments/'.$sewageLine['id'].'/status', [
            'status' => 'paid',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'outward')
            ->assertJsonPath('data.party_customer_id', $this->tenantId)
            ->json('data');
        $this->assertStringContainsString('-OR-', $sewageTx['document_no']);

        // office_charges on owner (client sends outward) -> stored & posted as inward (INWARD_RECEIPT)
        $officeLine = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/additional-payments', [
            'direction' => 'outward',
            'category' => 'office_charges',
            'particulars' => 'Admin office charge',
            'amount' => '300.00',
            'due_date' => '2026-02-01',
            'payment_mode' => 'cash',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'inward')
            ->json('data');

        $officeTx = $this->branchRequest()->patchJson('/api/v1/owner-agreements/'.$owner['id'].'/additional-payments/'.$officeLine['id'].'/status', [
            'status' => 'paid',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'inward')
            ->assertJsonPath('data.party_customer_id', $this->customerA)
            ->json('data');
        $this->assertStringContainsString('-IR-', $officeTx['document_no']);

        // security_deposit on owner (client sends inward) -> stored & posted as outward (OUTWARD_RECEIPT)
        $ownerSecurityLine = $this->branchRequest()->postJson('/api/v1/owner-agreements/'.$owner['id'].'/additional-payments', [
            'direction' => 'inward',
            'category' => 'security_deposit',
            'particulars' => 'Owner security deposit',
            'amount' => '1000.00',
            'due_date' => '2026-02-01',
            'payment_mode' => 'cash',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'outward')
            ->json('data');

        $ownerSecurityTx = $this->branchRequest()->patchJson('/api/v1/owner-agreements/'.$owner['id'].'/additional-payments/'.$ownerSecurityLine['id'].'/status', [
            'status' => 'paid',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'outward')
            ->assertJsonPath('data.party_customer_id', $this->customerA)
            ->json('data');
        $this->assertStringContainsString('-OR-', $ownerSecurityTx['document_no']);

        // security_deposit on tenant (client sends outward) -> stored & posted as inward (INWARD_RECEIPT)
        $tenantSecurityLine = $this->branchRequest()->postJson('/api/v1/tenant-agreements/'.$tenant['id'].'/additional-payments', [
            'direction' => 'outward',
            'category' => 'security_deposit',
            'particulars' => 'Tenant security deposit',
            'amount' => '1500.00',
            'due_date' => '2026-02-01',
            'payment_mode' => 'cash',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'inward')
            ->json('data');

        $tenantSecurityTx = $this->branchRequest()->patchJson('/api/v1/tenant-agreements/'.$tenant['id'].'/additional-payments/'.$tenantSecurityLine['id'].'/status', [
            'status' => 'paid',
        ])->assertOk()
            ->assertJsonPath('data.direction', 'inward')
            ->assertJsonPath('data.party_customer_id', $this->tenantId)
            ->json('data');
        $this->assertStringContainsString('-IR-', $tenantSecurityTx['document_no']);
    }

    private function approveAgreement(string $type, int $id): void
    {
        $prefix = $type === 'owner' ? 'owner-agreements' : 'tenant-agreements';
        $this->branchRequest()->postJson("/api/v1/{$prefix}/{$id}/submit")->assertOk();
        $this->branchRequest()->postJson("/api/v1/{$prefix}/{$id}/approve")->assertOk();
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
