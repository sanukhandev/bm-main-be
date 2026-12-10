<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\OwnerAgreement;
use App\Models\TenantAgreement;
use App\Services\AgreementLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessAgreementLifecycle extends Command
{
    protected $signature = 'agreements:process-lifecycle';

    protected $description = 'Commence and expire eligible owner and tenant agreements';

    public function handle(AgreementLifecycleService $lifecycle): int
    {
        $processed = 0;
        $failed = 0;

        foreach (Branch::query()->where('status', 'active')->cursor() as $branch) {
            $today = now($branch->timezone ?: config('app.timezone'))->toDateString();
            foreach ([['owner', OwnerAgreement::class], ['tenant', TenantAgreement::class]] as [$type, $model]) {
                $model::query()->forBranch($branch->id)->where(function ($query) use ($today) {
                    $query->where(fn ($query) => $query->where('status', 'approved')->whereDate('start_date', '<=', $today))
                        ->orWhere(fn ($query) => $query->whereIn('status', ['commenced', 'on_hold'])->whereDate('end_date', '<', $today));
                })->chunkById(100, function ($agreements) use ($type, $branch, $lifecycle, &$processed, &$failed): void {
                    foreach ($agreements as $agreement) {
                        try {
                            $lifecycle->transition($type, $agreement->id, $branch->id, $agreement->status === 'approved' ? 'commenced' : 'expired', null, null);
                            $processed++;
                        } catch (Throwable $exception) {
                            $failed++;
                            $exceptionClass = $exception::class;
                            Log::error('Agreement lifecycle transition failed.', [
                                'agreement_type' => $type,
                                'agreement_id' => $agreement->id,
                                'branch_id' => $branch->id,
                                'exception' => $exceptionClass,
                            ]);
                            $this->error("{$type} agreement {$agreement->id} in branch {$branch->id} failed ({$exceptionClass}).");
                        }
                    }
                });
            }
        }

        $this->info("Processed {$processed} agreement lifecycle changes.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
