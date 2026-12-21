<?php

namespace App\Http\Requests\Api\V1\Properties;

use App\Enums\PropertyType;
use App\Enums\PropertyUsage;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $branchId = app(BranchContext::class)->id();

        return [
            'owner_customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('branch_id', $branchId)->where('status', 'active'))],
            'property_code' => ['sometimes', 'nullable', 'string', 'max:64', Rule::unique('properties', 'property_code')->where(fn ($query) => $query->where('branch_id', $branchId))],
            'unit_number' => ['nullable', 'string', 'max:100'],
            'unit_number_type' => ['sometimes', Rule::in(['makkani', 'title_deed', 'property', 'unit'])],
            'plot_number' => ['nullable', 'string', 'max:100'],
            'usage' => ['nullable', Rule::enum(PropertyUsage::class)],
            'property_type' => ['required', Rule::enum(PropertyType::class)],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'building_name' => ['required', 'string', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'state_or_emirate' => ['nullable', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'area' => ['nullable', 'numeric', 'min:0', 'required_with:area_unit'],
            'area_unit' => ['nullable', Rule::in(['sqm', 'sqft']), 'required_with:area'],
            'utilities_paid_by' => ['nullable', Rule::in(['owner', 'tenant'])],
            'rooms' => ['required', 'array', 'min:1', 'max:500'],
            'rooms.*.room_number' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'rooms.*.unit_type' => ['sometimes', Rule::in(['flat', 'room', 'land', 'villa', 'shop', 'garage', 'space', 'others'])],
            'rooms.*.details' => ['nullable', 'string', 'max:2000'],
            'rooms.*.utilities' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string'],
            'metadata_json' => ['nullable', 'array'],
        ];
    }

    protected function passedValidation(): void
    {
        $this->merge(['country_code' => $this->country_code ? strtoupper($this->country_code) : null]);
    }

    public function attributes(): array
    {
        return ['rooms' => 'units', 'rooms.*.room_number' => 'unit number'];
    }
}
