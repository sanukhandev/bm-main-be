<?php

namespace App\Services;

use App\Enums\PaymentFrequency;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AgreementScheduleService
{
    public function create(string $type, int $agreementId, int $branchId, string $startDate, string $endDate, int $count, string|int|float $total, string $frequency, string $paymentMode, ?array $installments = null): void
    {
        $table = $type === 'owner' ? 'owner_agreement_installments' : 'tenant_agreement_installments';
        $foreignKey = $type === 'owner' ? 'owner_agreement_id' : 'tenant_agreement_id';
        $totalCents = Money::toCents($total);
        $base = intdiv($totalCents, $count);
        $remainder = $totalCents - ($base * $count);
        $frequency = PaymentFrequency::tryFrom($frequency)?->value ?? throw new \InvalidArgumentException('Unsupported payment frequency.');
        $date = CarbonImmutable::parse($startDate);
        $periodEnd = CarbonImmutable::parse($endDate);

        $lines = $installments ?: array_fill(0, $count, []);
        $rentNumber = 0;
        foreach ($lines as $index => $line) {
            $number = (int) ($line['installment_no'] ?? $index + 1);
            $line['category'] ??= 'rent';
            $line['particulars'] ??= ucfirst($line['category']).' payment '.$number;
            if ($line['category'] === 'rent') {
                $rentNumber++;
            }
            $step = match ($frequency) {
                'every_two_months' => 2,
                'three_per_year' => 4,
                'four_per_year' => 3,
                'quarterly' => 3,
                'semi-annually' => 6,
                'annually' => 12,
                default => 1,
            };
            $amount = array_key_exists('amount', $line) ? Money::toCents($line['amount']) : ($line['category'] === 'rent' ? $base + ($rentNumber === 1 ? $remainder : 0) : 0);
            DB::table($table)->insert([
                'branch_id' => $branchId,
                $foreignKey => $agreementId,
                'installment_no' => $number,
                'due_date' => $line['due_date'] ?? ($date->gt($periodEnd) ? $periodEnd->toDateString() : $date->toDateString()),
                'amount' => Money::formatCents($amount),
                'paid_amount' => 0,
                'payment_mode' => $line['payment_mode'] ?? $paymentMode,
                'category' => $line['category'],
                'particulars' => $line['particulars'],
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $date = $date->addMonths($step);
        }
    }
}
