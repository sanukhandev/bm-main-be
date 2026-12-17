<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ZaakiyActionProposal;
use App\Models\ZaakiyMessage;
use App\Models\ZaakiyToolRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZaakiyMetricsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! $request->user()?->isSuperAdmin()) {
            throw new ApiException('FORBIDDEN', 'Only super administrators can access Zaakiy telemetry metrics.', 403);
        }

        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
        ]);

        $days = (int) ($validated['days'] ?? 30);
        $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $since = now()->subDays($days);

        $messagesQuery = ZaakiyMessage::query()
            ->where('role', 'model')
            ->where('created_at', '>=', $since)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));

        $messageTotals = (clone $messagesQuery)->selectRaw(
            'COUNT(*) as total_model_turns, COALESCE(SUM(prompt_tokens), 0) as prompt_tokens, COALESCE(SUM(candidates_tokens), 0) as candidates_tokens, AVG(latency_ms) as avg_latency_ms, COALESCE(SUM(CASE WHEN feedback = ? THEN 1 ELSE 0 END), 0) as helpful, COALESCE(SUM(CASE WHEN feedback = ? THEN 1 ELSE 0 END), 0) as unhelpful',
            ['helpful', 'unhelpful'],
        )->first();
        $latencyQuery = (clone $messagesQuery)->whereNotNull('latency_ms');
        $latencyCount = (clone $latencyQuery)->count();
        $p95Latency = $latencyCount > 0
            ? (int) (clone $latencyQuery)->orderBy('latency_ms')->offset((int) ceil(0.95 * $latencyCount) - 1)->value('latency_ms')
            : 0;

        $toolRuns = ZaakiyToolRun::query()
            ->where('created_at', '>=', $since)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));
        $toolTotals = (clone $toolRuns)->selectRaw(
            'COUNT(*) as total, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as errors',
            ['error'],
        )->first();
        $byTool = (clone $toolRuns)
            ->selectRaw('tool_name, COUNT(*) as calls, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as errors, COALESCE(AVG(latency_ms), 0) as avg_latency_ms', ['error'])
            ->groupBy('tool_name')
            ->orderByDesc('calls')
            ->get()
            ->map(fn ($tool): array => [
                'tool_name' => $tool->tool_name,
                'calls' => (int) $tool->calls,
                'errors' => (int) $tool->errors,
                'avg_latency_ms' => (int) round((float) $tool->avg_latency_ms),
            ])
            ->values()
            ->all();
        $toolRunsByBranch = (clone $toolRuns)
            ->selectRaw('branch_id, COUNT(*) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $proposals = ZaakiyActionProposal::query()
            ->where('created_at', '>=', $since)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));
        $proposalTotals = (clone $proposals)->selectRaw(
            'COUNT(*) as total, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as pending, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as executed, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as rejected, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as expired, COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed',
            ['pending', 'executed', 'rejected', 'expired', 'failed'],
        )->first();
        $executed = (int) $proposalTotals->executed;
        $rejected = (int) $proposalTotals->rejected;
        $decided = $executed + $rejected;
        $proposalsByBranch = (clone $proposals)
            ->selectRaw('branch_id, status, COUNT(*) as total')
            ->groupBy('branch_id', 'status')
            ->get()
            ->groupBy('branch_id');
        $messagesByBranch = (clone $messagesQuery)
            ->selectRaw('branch_id, COUNT(*) as total')
            ->groupBy('branch_id')
            ->pluck('total', 'branch_id');

        $branches = Branch::query()
            ->when($branchId !== null, fn ($q) => $q->where('id', $branchId))
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $byBranch = $branches->map(function (Branch $branch) use ($messagesByBranch, $toolRunsByBranch, $proposalsByBranch): array {
            $bProposals = $proposalsByBranch->get($branch->id, collect())->keyBy('status');

            return [
                'branch_id' => $branch->id,
                'branch_code' => $branch->code,
                'branch_name' => $branch->name,
                'turns' => (int) ($messagesByBranch[$branch->id] ?? 0),
                'tool_calls' => (int) ($toolRunsByBranch[$branch->id] ?? 0),
                'proposals_total' => (int) $bProposals->sum('total'),
                'proposals_executed' => (int) ($bProposals->get('executed')->total ?? 0),
                'proposals_rejected' => (int) ($bProposals->get('rejected')->total ?? 0),
            ];
        })->values()->all();

        return response()->json([
            'data' => [
                'window_days' => $days,
                'since' => $since->toIso8601String(),
                'branch_id' => $branchId,
                'turns' => [
                    'total_model_turns' => (int) $messageTotals->total_model_turns,
                    'prompt_tokens' => (int) $messageTotals->prompt_tokens,
                    'candidates_tokens' => (int) $messageTotals->candidates_tokens,
                    'avg_latency_ms' => (int) round((float) ($messageTotals->avg_latency_ms ?? 0)),
                    'p95_latency_ms' => $p95Latency,
                ],
                'feedback' => [
                    'helpful' => (int) $messageTotals->helpful,
                    'unhelpful' => (int) $messageTotals->unhelpful,
                ],
                'tool_runs' => [
                    'total' => (int) $toolTotals->total,
                    'errors' => (int) $toolTotals->errors,
                    'error_rate_pct' => (int) $toolTotals->total > 0 ? round(((int) $toolTotals->errors / (int) $toolTotals->total) * 100, 2) : 0.0,
                    'by_tool' => $byTool,
                ],
                'proposals' => [
                    'total' => (int) $proposalTotals->total,
                    'pending' => (int) $proposalTotals->pending,
                    'executed' => $executed,
                    'rejected' => $rejected,
                    'expired' => (int) $proposalTotals->expired,
                    'failed' => (int) $proposalTotals->failed,
                    'confirmation_rate_pct' => $decided > 0 ? round(($executed / $decided) * 100, 2) : 0.0,
                ],
                'by_branch' => $byBranch,
            ],
        ]);
    }
}
