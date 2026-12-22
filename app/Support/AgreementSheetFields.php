<?php

namespace App\Support;

use Illuminate\Validation\Rule;

final class AgreementSheetFields
{
    public static function rules(): array
    {
        return [
            'electricity_water_payer' => ['nullable', Rule::in(['owner', 'tenant'])],
            'sewage_payer' => ['nullable', Rule::in(['owner', 'tenant'])],
            'air_conditioning' => ['nullable', Rule::in(['included', 'excluded'])],
            'furnishing_status' => ['nullable', Rule::in(['furnished', 'unfurnished'])],
            'cheque_type' => ['nullable', Rule::in(['dated', 'undated'])],
            'electricity_account_no' => ['nullable', 'string', 'max:100'],
            'premise_id' => ['nullable', 'string', 'max:100'],
            'parking_no' => ['nullable', 'string', 'max:100'],
        ];
    }
}
