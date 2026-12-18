<?php

namespace App\Support;

use InvalidArgumentException;

final class AgreementPaymentDirection
{
    private const DEFAULTS = [
        'owner' => 'outward',
        'tenant' => 'inward',
    ];

    private const CATEGORY_OVERRIDES = [
        'sewage_charges' => 'outward',
        'office_charges' => 'inward',
    ];

    /**
     * Return the default payment direction for an agreement type.
     */
    public static function defaultFor(string $agreementType): string
    {
        if (! isset(self::DEFAULTS[$agreementType])) {
            throw new InvalidArgumentException("Unknown agreement type [{$agreementType}].");
        }

        return self::DEFAULTS[$agreementType];
    }

    /**
     * Resolve the authoritative payment direction for an agreement type and category.
     */
    public static function resolve(string $agreementType, ?string $category): string
    {
        $defaultDirection = self::defaultFor($agreementType);

        if ($category !== null && isset(self::CATEGORY_OVERRIDES[$category])) {
            return self::CATEGORY_OVERRIDES[$category];
        }

        return $defaultDirection;
    }
}
