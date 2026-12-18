<?php

namespace Tests\Unit;

use App\Support\AgreementPaymentDirection;
use App\Support\AgreementPurpose;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AgreementPaymentDirectionTest extends TestCase
{
    #[DataProvider('paymentDirectionCases')]
    public function test_resolves_payment_direction_for_agreement_type_and_category(
        string $agreementType,
        ?string $category,
        string $expectedDirection
    ): void {
        $this->assertSame(
            $expectedDirection,
            AgreementPaymentDirection::resolve($agreementType, $category)
        );
    }

    public static function paymentDirectionCases(): array
    {
        return [
            'owner sewage_charges' => ['owner', 'sewage_charges', 'outward'],
            'tenant sewage_charges' => ['tenant', 'sewage_charges', 'outward'],
            'owner office_charges' => ['owner', 'office_charges', 'inward'],
            'tenant office_charges' => ['tenant', 'office_charges', 'inward'],
            'owner security' => ['owner', 'security', 'outward'],
            'owner security_deposit' => ['owner', 'security_deposit', 'outward'],
            'tenant security' => ['tenant', 'security', 'inward'],
            'tenant security_deposit' => ['tenant', 'security_deposit', 'inward'],
            'owner rent' => ['owner', 'rent', 'outward'],
            'tenant rent' => ['tenant', 'rent', 'inward'],
            'owner commission' => ['owner', 'commission', 'outward'],
            'tenant commission' => ['tenant', 'commission', 'inward'],
            'owner maintenance_charges' => ['owner', 'maintenance_charges', 'outward'],
            'tenant maintenance_charges' => ['tenant', 'maintenance_charges', 'inward'],
            'owner others' => ['owner', 'others', 'outward'],
            'tenant others' => ['tenant', 'others', 'inward'],
            'owner null' => ['owner', null, 'outward'],
            'tenant null' => ['tenant', null, 'inward'],
        ];
    }

    public function test_default_direction_for_agreement_types(): void
    {
        $this->assertSame('outward', AgreementPaymentDirection::defaultFor('owner'));
        $this->assertSame('inward', AgreementPaymentDirection::defaultFor('tenant'));
    }

    public function test_default_for_throws_on_unknown_agreement_type(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AgreementPaymentDirection::defaultFor('vendor');
    }

    public function test_resolve_throws_on_unknown_agreement_type(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AgreementPaymentDirection::resolve('vendor', 'sewage_charges');
    }

    public function test_agreement_purpose_values_contains_all_seventeen_exact_slugs(): void
    {
        $expected = [
            'family_accommodation',
            'staff_accommodation',
            'ladies_accommodation',
            'bachelor_accommodation',
            'labour_accommodation',
            'residential_other',
            'office',
            'shop',
            'store',
            'warehouse',
            'garage',
            'restaurant',
            'cafeteria',
            'kitchen',
            'supermarket',
            'grocery',
            'commercial_other',
        ];

        $this->assertCount(17, AgreementPurpose::VALUES);
        $this->assertSame($expected, AgreementPurpose::VALUES);
        $this->assertSame($expected, AgreementPurpose::values());
    }
}
