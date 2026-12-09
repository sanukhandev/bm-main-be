<?php

namespace App\Http\Requests\Api\V1\Properties;

use App\Enums\PropertyType;
use App\Enums\PropertyUsage;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexPropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $branchId = app(BranchContext::class)->id();

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,archived'],
            'property_type' => ['nullable', Rule::enum(PropertyType::class)],
            'usage' => ['nullable', Rule::enum(PropertyUsage::class)],
            'owner_customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('branch_id', $branchId))],
            'building_name' => ['nullable', 'string', 'max:255'],
            'unit_number' => ['nullable', 'string', 'max:100'],
            'plot_number' => ['nullable', 'string', 'max:100'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'state_or_emirate' => ['nullable', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'utilities_paid_by' => ['nullable', Rule::in(['owner', 'tenant'])],
            'area_min' => ['nullable', 'numeric', 'min:0'],
            'area_max' => ['nullable', 'numeric', 'min:0'],
            'occupancy_status' => ['nullable', Rule::in(['vacant', 'partially_occupied', 'occupied'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'in:created_at,-created_at,name,-name,property_code,-property_code,unit_number,-unit_number'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->filled('area_min') && $this->filled('area_max') && (float) $this->input('area_min') > (float) $this->input('area_max')) {
                $validator->errors()->add('area_max', 'Maximum area must be greater than or equal to minimum area.');
            }
        });
    }
}
