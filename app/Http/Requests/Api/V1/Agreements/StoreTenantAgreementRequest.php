<?php

namespace App\Http\Requests\Api\V1\Agreements;

use App\Enums\PaymentFrequency;
use App\Http\Requests\Api\V1\Agreements\Concerns\ValidatesAgreementInstallments;
use App\Support\AgreementPurpose;
use App\Support\AgreementSheetFields;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantAgreementRequest extends FormRequest
{
    use ValidatesAgreementInstallments;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $branchId = app(BranchContext::class)->id();

        return [
            'agreement_no' => ['sometimes', 'nullable', 'string', 'max:64', Rule::unique('tenant_agreements', 'agreement_no')->where(fn ($query) => $query->where('branch_id', $branchId))],
            'file_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tenant_customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('branch_id', $branchId)->where('status', 'active'))],
            'properties' => ['required', 'array', 'min:1'],
            'properties.*.property_id' => ['required', 'integer', 'distinct', Rule::exists('properties', 'id')->where(fn ($query) => $query->where('branch_id', $branchId)->where('status', 'active'))],
            'properties.*.source_owner_agreement_id' => ['required', 'integer', Rule::exists('owner_agreements', 'id')->where(fn ($query) => $query->where('branch_id', $branchId))],
            'properties.*.room_ids' => ['sometimes', 'array', 'min:1'],
            'properties.*.room_ids.*' => ['integer', 'distinct', Rule::exists('property_rooms', 'id')->where(fn ($query) => $query->where('branch_id', $branchId))],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'total_amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'currency_code' => ['required', 'string', 'size:3'],
            'payment_count' => ['required', 'integer', 'min:1'],
            'payment_frequency' => ['nullable', Rule::enum(PaymentFrequency::class)],
            'payment_mode' => ['required', 'in:cash,cheque,bank_transfer'],
            ...AgreementSheetFields::rules(),
            'utilities_paid_by' => ['nullable', Rule::in(['owner', 'tenant'])],
            'purpose' => ['nullable', Rule::in(AgreementPurpose::values())],
            'furniture_provided' => ['nullable', 'string', 'max:5000'],
            'coverage_override' => ['boolean'],
            'coverage_override_reason' => ['nullable', 'string', 'max:2000', 'required_if:coverage_override,true'],
            'installments' => ['required', 'array'],
            'installments.*.installment_no' => ['required', 'integer', 'distinct', 'min:1'],
            'installments.*.due_date' => ['sometimes', 'date_format:Y-m-d'],
            'installments.*.amount' => ['sometimes', 'numeric', 'min:0.01', 'decimal:0,2'],
            'installments.*.category' => ['required', 'in:rent,security,commission,office_charges,sewage_charges'],
            'installments.*.particulars' => ['required', 'string', 'max:255'],
            'installments.*.payment_mode' => ['sometimes', 'in:cash,cheque,bank_transfer'],
            'terms_text' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'currency_code' => $this->input('currency_code') ?: 'AED',
            'coverage_override' => $this->boolean('coverage_override'),
        ]);
    }

    protected function passedValidation(): void
    {
        $this->merge(['currency_code' => strtoupper($this->currency_code)]);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $this->validateInstallmentSchedule($validator, (int) $this->input('payment_count'), $this->input('total_amount'), $this->input('start_date'), $this->input('end_date'), true);
        });
    }
}
