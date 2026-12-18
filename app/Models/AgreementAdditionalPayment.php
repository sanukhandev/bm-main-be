<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class AgreementAdditionalPayment extends Model
{
    use BelongsToBranch;

    protected $fillable = ['branch_id', 'owner_agreement_id', 'tenant_agreement_id', 'direction', 'category', 'particulars', 'amount', 'due_date', 'payment_mode', 'cheque_no', 'cheque_date', 'bank_name', 'bank_reference', 'transfer_date', 'status', 'terms', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'due_date' => 'date:Y-m-d', 'cheque_date' => 'date:Y-m-d', 'transfer_date' => 'date:Y-m-d'];
    }

    public function accountTransaction()
    {
        return $this->hasOne(AccountTransaction::class, 'source_id')
            ->whereIn('status', ['posted', 'void'])
            ->whereIn('source_type', ['owner_agreement_additional_payment', 'tenant_agreement_additional_payment'])
            ->latest('id');
    }
}
