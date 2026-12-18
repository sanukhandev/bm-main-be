<?php

namespace App\Support;

final class AgreementPurpose
{
    /** @var array<int, string> */
    public const VALUES = [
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

    /**
     * Return all supported agreement purpose slugs.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return self::VALUES;
    }
}
