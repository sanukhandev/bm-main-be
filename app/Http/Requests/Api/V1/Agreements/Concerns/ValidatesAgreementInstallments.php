<?php

namespace App\Http\Requests\Api\V1\Agreements\Concerns;

use App\Support\Money;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

trait ValidatesAgreementInstallments
{
    protected function requireInstallmentsWhenScheduleChanges(Validator $validator): void
    {
        if (array_intersect(['total_amount', 'payment_count', 'start_date', 'end_date'], array_keys($this->all())) && ! $this->exists('installments')) {
            $validator->errors()->add('installments', 'Installments are required when agreement totals or dates change.');
        }
    }

    protected function validateInstallmentSchedule(Validator $validator, int $count, mixed $total, ?string $startDate, ?string $endDate, bool $rentCountOnly = false): void
    {
        $installments = $this->input('installments', []);
        $lines = collect($installments);
        $rentLines = $rentCountOnly ? $lines->where('category', 'rent') : $lines;
        $numbers = $lines->pluck('installment_no')->sort()->values()->all();

        if ($rentLines->count() !== $count || $numbers !== range(1, $lines->count())) {
            $validator->errors()->add('installments', $rentCountOnly
                ? 'Rent installment numbers must match the rent payment count, and all line numbers must be sequential.'
                : 'Installment numbers must run from 1 to the payment count.');
        }

        $hasAmounts = collect($installments)->every(static fn ($line): bool => is_array($line) && array_key_exists('amount', $line));
        $hasDates = collect($installments)->every(static fn ($line): bool => is_array($line) && array_key_exists('due_date', $line));
        $hasScheduleOverrides = collect($installments)->contains(static fn ($line): bool => is_array($line) && (array_key_exists('amount', $line) || array_key_exists('due_date', $line)));

        if (! $hasScheduleOverrides) {
            return;
        }

        if (! $hasAmounts || ! $hasDates) {
            $validator->errors()->add('installments', 'Every installment must include both a due date and an amount.');

            return;
        }

        $installments = $lines->sortBy('installment_no')->values();
        try {
            $totalCents = Money::toCents((string) $total);
            $scheduleCents = ($rentCountOnly ? $installments->where('category', 'rent') : $installments)
                ->sum(fn (array $line): int => Money::toCents((string) $line['amount']));
        } catch (InvalidArgumentException) {
            $validator->errors()->add('installments', 'Agreement and installment amounts must be valid decimal money values.');

            return;
        }
        if ($scheduleCents !== $totalCents) {
            $validator->errors()->add('installments', 'Installment amounts must add up exactly to the agreement total.');
        }

        $dateCheckedLines = $rentCountOnly ? $installments->where('category', 'rent') : $installments;
        $previousDate = null;
        foreach ($dateCheckedLines as $line) {
            $date = (string) $line['due_date'];
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            if (($startDate && $date < $startDate) || ($endDate && $date > $endDate)) {
                $validator->errors()->add('installments', 'Installment due dates must fall within the agreement period.');
                break;
            }
            if ($previousDate !== null && $date < $previousDate) {
                $validator->errors()->add('installments', 'Installment due dates must be in chronological order.');
                break;
            }
            $previousDate = $date;
        }
    }
}
