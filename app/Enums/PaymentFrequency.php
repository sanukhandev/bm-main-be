<?php

namespace App\Enums;

enum PaymentFrequency: string
{
    case Monthly = 'monthly';
    case EveryTwoMonths = 'every_two_months';
    case ThreePerYear = 'three_per_year';
    case FourPerYear = 'four_per_year';
    case Quarterly = 'quarterly';
    case SemiAnnually = 'semi-annually';
    case Annually = 'annually';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
