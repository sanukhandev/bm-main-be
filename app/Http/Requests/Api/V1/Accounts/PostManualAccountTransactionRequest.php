<?php

namespace App\Http\Requests\Api\V1\Accounts;

use App\Enums\PaymentMode;
use App\Support\Branch\BranchContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PostManualAccountTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $branchId = app(BranchContext::class)->id();

        return [
            'direction' => ['required', 'in:inward,outward'],
            'idempotency_key' => ['required', 'string', 'max:120'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'party_customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where(fn ($query) => $query->where('branch_id', $branchId)->where('status', 'active'))],
            'payment_mode' => ['required', Rule::enum(PaymentMode::class)],
            'amount' => ['required', 'numeric', 'min:0.01', 'decimal:0,2'],
            'remarks' => ['required', 'string', 'max:2000'],
            'cheque_no' => ['required_if:payment_mode,cheque', 'nullable', 'string', 'max:100'],
            'cheque_date' => ['required_if:payment_mode,cheque', 'nullable', 'date_format:Y-m-d'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_reference' => ['required_if:payment_mode,bank_transfer', 'nullable', 'string', 'max:255'],
            'transfer_date' => ['required_if:payment_mode,bank_transfer', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }
}
