<?php

namespace Tests\Feature\Api\Properties;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ApiScenario;
use Tests\TestCase;

class PropertyBoundaryTest extends TestCase
{
    use ApiScenario, RefreshDatabase;

    public static function propertyTypes(): array
    {
        return [
            ['apartment'],
            ['building'],
            ['flats'],
            ['villa'],
            ['shop'],
            ['office'],
            ['bedspace'],
            ['store'],
            ['workshop'],
            ['labor_camp'],
            ['warehouse'],
            ['land'],
            ['garage'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedApiScenario();
        $this->assignCustomerRole($this->branchA, $this->customerA, 'owner');
        $this->actingAs($this->apiUser, 'web');
    }

    public function test_property_requires_an_owner_in_the_current_branch(): void
    {
        $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerB,
            'property_code' => 'B-001',
            'property_type' => 'apartment',
            'name' => 'Wrong Branch Property',
        ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_property_is_hidden_across_branch_boundaries(): void
    {
        $propertyId = $this->app['db']->table('properties')->insertGetId([
            'branch_id' => $this->branchB,
            'owner_customer_id' => $this->customerB,
            'property_code' => 'B-001',
            'property_type' => 'shop',
            'name' => 'Branch B Shop',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->branchRequest()->getJson('/api/v1/properties/'.$propertyId)
            ->assertNotFound()->assertJsonPath('code', 'RESOURCE_NOT_FOUND');
    }

    public function test_property_profile_returns_server_derived_agreement_actions(): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'PROFILE-001',
            'property_type' => 'apartment',
            'name' => 'Profile Property',
            'building_name' => 'Profile Tower',
            'rooms' => [['room_number' => '1']],
        ])->assertCreated()->json('data');

        $this->branchRequest()->getJson('/api/v1/properties/'.$property['id'].'/profile')
            ->assertOk()
            ->assertJsonPath('data.property.id', $property['id'])
            ->assertJsonPath('data.profile.actions.can_create_owner_agreement', true)
            ->assertJsonPath('data.profile.actions.can_create_tenant_agreement', false)
            ->assertJsonPath('data.profile.owner_agreements', [])
            ->assertJsonPath('data.profile.tenant_agreements', [])
            ->assertJsonPath('data.profile.work_orders', []);
    }

    public function test_property_profile_is_hidden_across_branch_boundaries(): void
    {
        $propertyId = $this->app['db']->table('properties')->insertGetId([
            'branch_id' => $this->branchB,
            'owner_customer_id' => $this->customerB,
            'property_code' => 'PROFILE-B-001',
            'property_type' => 'shop',
            'name' => 'Branch B Profile Property',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->branchRequest()->getJson('/api/v1/properties/'.$propertyId.'/profile')
            ->assertNotFound()->assertJsonPath('code', 'RESOURCE_NOT_FOUND');
    }

    public function test_property_delete_is_soft_delete_only(): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'A-001',
            'property_type' => 'apartment',
            'name' => 'Flat 101',
            'building_name' => 'Delete Tower',
            'rooms' => [['room_number' => '1']],
        ])->assertCreated()->json('data');

        $this->branchRequest()->deleteJson('/api/v1/properties/'.$property['id'])->assertNoContent();
        $this->assertDatabaseHas('properties', ['id' => $property['id'], 'status' => 'archived']);
        $this->assertNotNull($this->app['db']->table('properties')->where('id', $property['id'])->value('deleted_at'));
    }

    #[DataProvider('propertyTypes')]
    public function test_all_supported_property_types_are_accepted_on_create(string $propertyType): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'TYPE-'.strtoupper($propertyType),
            'property_type' => $propertyType,
            'name' => 'Supported '.$propertyType,
            'building_name' => 'Type Tower',
            'rooms' => [['room_number' => '1']],
        ])->assertCreated()->json('data');

        $this->assertSame($propertyType, $property['property_type']);
        $this->assertDatabaseHas('properties', ['id' => $property['id'], 'property_type' => $propertyType]);
    }

    #[DataProvider('propertyTypes')]
    public function test_all_supported_property_types_are_accepted_on_update(string $propertyType): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'UPDATE-'.strtoupper($propertyType),
            'property_type' => 'apartment',
            'name' => 'Update target',
            'building_name' => 'Update Tower',
            'rooms' => [['room_number' => '1']],
        ])->json('data');

        $this->branchRequest()->patchJson('/api/v1/properties/'.$property['id'], [
            'property_type' => $propertyType,
        ])->assertOk()->assertJsonPath('data.property_type', $propertyType);
    }

    public function test_invalid_property_types_are_rejected_on_create_and_update(): void
    {
        $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'INVALID-001',
            'property_type' => 'random_type',
            'name' => 'Invalid property',
            'building_name' => 'Invalid Tower',
        ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');

        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_code' => 'VALID-001',
            'property_type' => 'apartment',
            'name' => 'Valid property',
            'building_name' => 'Valid Tower',
            'rooms' => [['room_number' => '1']],
        ])->json('data');

        $this->branchRequest()->patchJson('/api/v1/properties/'.$property['id'], [
            'property_type' => 'unit',
        ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_property_type_filter_uses_the_same_enum_validation(): void
    {
        $this->branchRequest()->getJson('/api/v1/properties?property_type=apartment')->assertOk();
        $this->branchRequest()->getJson('/api/v1/properties?property_type=xyz')->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_property_code_is_generated_from_branch_emirate_building_unit_and_type(): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'state_or_emirate' => 'Dubai',
            'building_name' => 'Al Madeena Tower',
            'unit_number' => '101',
            'property_type' => 'apartment',
            'name' => 'Flat 101',
            'rooms' => [['room_number' => '1']],
        ])->assertCreated()->json('data');

        $this->assertSame('E2E-A-DXB-AL-MADEENA-TOWER-101-APT', $property['property_code']);
    }

    public function test_property_rooms_and_utilities_paid_by_are_saved_and_returned(): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_type' => 'apartment',
            'name' => 'Rooms Property',
            'building_name' => 'Rooms Tower',
            'utilities_paid_by' => 'tenant',
            'rooms' => [
                ['room_number' => '101A', 'details' => 'Master bedroom', 'utilities' => 'DEWA included'],
                ['room_number' => '101B', 'details' => 'Studio partition', 'utilities' => 'Shared chiller'],
            ],
        ])->assertCreated()->json('data');

        $this->assertSame('tenant', $property['utilities_paid_by']);
        $this->assertCount(2, $property['rooms']);
        $this->assertSame('101A', $property['rooms'][0]['room_number']);
        $this->assertSame('DEWA included', $property['rooms'][0]['utilities']);
        $this->assertDatabaseHas('properties', [
            'id' => $property['id'],
            'building_name' => 'Rooms Tower',
            'utilities_paid_by' => 'tenant',
        ]);
        $this->assertDatabaseHas('property_rooms', [
            'property_id' => $property['id'],
            'room_number' => '101B',
            'utilities' => 'Shared chiller',
        ]);
    }

    public function test_invalid_utilities_paid_by_is_rejected(): void
    {
        $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_type' => 'apartment',
            'name' => 'Invalid Utility Payer Property',
            'building_name' => 'Utility Tower',
            'utilities_paid_by' => 'shared',
        ])->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_room_land_and_villa_unit_types_can_be_created_and_updated(): void
    {
        $property = $this->branchRequest()->postJson('/api/v1/properties', [
            'owner_customer_id' => $this->customerA,
            'property_type' => 'building',
            'building_name' => 'Unit Type Tower',
            'rooms' => [
                ['room_number' => 'R1', 'unit_type' => 'room'],
                ['room_number' => 'L1', 'unit_type' => 'land'],
                ['room_number' => 'V1', 'unit_type' => 'villa'],
            ],
        ])->assertCreated()->json('data');

        $this->assertEqualsCanonicalizing(['room', 'land', 'villa'], array_column($property['rooms'], 'unit_type'));
        $this->branchRequest()->patchJson('/api/v1/properties/'.$property['id'], [
            'rooms' => [
                ['room_number' => 'R1', 'unit_type' => 'villa'],
                ['room_number' => 'L1', 'unit_type' => 'land'],
                ['room_number' => 'V1', 'unit_type' => 'room'],
            ],
        ])->assertOk();
        $this->assertDatabaseHas('property_rooms', ['property_id' => $property['id'], 'room_number' => 'R1', 'unit_type' => 'villa']);
        $this->branchRequest()->patchJson('/api/v1/properties/'.$property['id'], [
            'rooms' => [['room_number' => 'R1', 'unit_type' => 'invalid']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rooms.0.unit_type']);
    }
}
