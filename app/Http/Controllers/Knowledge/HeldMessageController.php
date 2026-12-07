<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Message;
use App\Services\Governance\ApprovalService;
use App\Services\Knowledge\ChannelShareGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Decide a message held by the channel-sharing check (Post anyway / Cancel / Grant access). */
class HeldMessageController extends Controller
{
    public function decide(Request $request, Message $message): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:post_anyway,cancel,grant'],
            'member_ids' => ['sometimes', 'array'],
            'member_ids.*' => ['integer'],
        ]);
        abort_unless($message->status === Message::STATUS_HELD, 409, 'This message is no longer held.');

        $approval = Approval::find($message->meta['held']['approval_id'] ?? 0);
        abort_unless($approval && $approval->kind === Approval::KB_SHARE && $approval->isPending()
            && ($approval->payload['message_id'] ?? null) === $message->id, 404);
        abort_unless(ChannelShareGuard::canDecide($approval, $request->user()), 403, "You can't decide this held message.");

        $extra = isset($data['member_ids']) ? ['selected_member_ids' => array_map('intval', $data['member_ids'])] : [];
        app(ApprovalService::class)->decide($approval, $data['decision'], $request->user(), $extra);

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['ok' => true, 'status' => $message->fresh()?->status ?? 'deleted'])
            : back();
    }
}
