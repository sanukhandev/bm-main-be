<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Zaakiy\ZaakiyFeedbackRequest;
use App\Models\ZaakiyActionProposal;
use App\Models\ZaakiyMessage;
use App\Models\ZaakiyThread;
use App\Services\Zaakiy\VoiceText;
use App\Services\Zaakiy\ZaakiyThreadAccess;
use App\Support\Branch\BranchContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ZaakiyThreadController extends Controller
{
    public function index(Request $request, BranchContext $context, ZaakiyThreadAccess $access): JsonResponse
    {
        $permissions = $access->permissions($request->user(), $context->id());
        $threads = ZaakiyThread::query()
            ->forBranch($context->id())
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->cursor()
            ->filter(fn (ZaakiyThread $thread): bool => $access->canRead($thread, $permissions))
            ->take(30)
            ->values();

        return response()->json([
            'data' => $threads->map(fn (ZaakiyThread $thread): array => [
                'uuid' => $thread->uuid,
                'title' => $thread->title,
                'last_message_at' => $thread->last_message_at?->toIso8601String(),
                'created_at' => $thread->created_at?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, ZaakiyThread $thread, BranchContext $context, ZaakiyThreadAccess $access): JsonResponse
    {
        abort_unless((int) $thread->branch_id === $context->id() && (int) $thread->user_id === (int) $request->user()->id, 404);
        abort_unless($access->canRead($thread, $access->permissions($request->user(), $context->id())), 403, 'Permissions changed. Start a new conversation.');

        $before = $request->validate(['before' => ['sometimes', 'integer', 'min:1']])['before'] ?? null;
        $page = $thread->messages()
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->reorder()
            ->orderByDesc('id')
            ->limit(101)
            ->get();
        $hasOlderMessages = $page->count() > 100;
        $messagesPage = $page->take(100)->reverse()->values();
        $proposals = ZaakiyActionProposal::query()
            ->forBranch($context->id())
            ->where('user_id', $request->user()->id)
            ->whereIn('message_id', $messagesPage->pluck('id'))
            ->get()
            ->keyBy('uuid');

        $messages = $messagesPage->map(fn (ZaakiyMessage $message): array => [
            'id' => $message->id,
            'role' => $message->role,
            'text' => $message->content,
            'voice_text' => $message->role === 'model'
                ? ($message->voice_text ?? VoiceText::fallback($message->content))
                : null,
            'blocks' => array_map(static function (array $block) use ($proposals): array {
                if (($block['event'] ?? null) !== 'action_proposal' || ! is_array($block['data'] ?? null)) {
                    return $block;
                }

                $proposal = $proposals->get($block['data']['proposal_id'] ?? '');
                if ($proposal === null) {
                    // A missing proposal must never be presented as executable.
                    $block['data']['status'] = 'expired';
                } else {
                    $block['data']['status'] = $proposal->status === 'pending' && $proposal->expires_at->isPast()
                        ? 'expired'
                        : $proposal->status;
                }

                return $block;
            }, $message->blocks_json ?? []),
            'actions' => $message->navigation_json ?? [],
            'feedback' => $message->feedback,
            'created_at' => $message->created_at?->toIso8601String(),
        ])->values()->all();

        return response()->json([
            'data' => [
                'uuid' => $thread->uuid,
                'title' => $thread->title,
                'last_message_at' => $thread->last_message_at?->toIso8601String(),
                'messages' => $messages,
                'has_older' => $hasOlderMessages,
            ],
        ]);
    }

    public function destroy(Request $request, ZaakiyThread $thread, BranchContext $context): Response
    {
        abort_unless((int) $thread->branch_id === $context->id() && (int) $thread->user_id === (int) $request->user()->id, 404);

        $thread->delete();

        return response()->noContent();
    }

    public function feedback(ZaakiyFeedbackRequest $request, int $message, BranchContext $context, ZaakiyThreadAccess $access): JsonResponse
    {
        $record = ZaakiyMessage::query()
            ->forBranch($context->id())
            ->where('role', 'model')
            ->whereHas('thread', fn ($query) => $query
                ->where('branch_id', $context->id())
                ->where('user_id', $request->user()->id))
            ->findOrFail($message);

        abort_unless($access->canRead($record->thread, $access->permissions($request->user(), $context->id())), 403);

        $record->fill([
            'feedback' => $request->validated('feedback'),
            'feedback_note' => $request->validated('note'),
        ])->save();

        return response()->json([
            'data' => [
                'id' => $record->id,
                'feedback' => $record->feedback,
                'feedback_note' => $record->feedback_note,
            ],
        ]);
    }
}
