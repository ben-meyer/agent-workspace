<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Run;
use App\Models\Thread;
use App\Services\Collaboration\ThreadPresenter;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Orchestration\RunManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RunController extends Controller
{
    /** Folded trace of a run, authorised by channel access. */
    public function steps(Request $request, Run $run): JsonResponse
    {
        $this->authorizeSee($request, $run);

        return response()->json([
            'run' => ThreadPresenter::run($run),
            'steps' => $run->steps()->orderBy('id')->get()->map(fn ($s) => [
                'id' => $s->id, 'kind' => $s->kind, 'label' => $s->label, 'status' => $s->status,
                'created_at' => $s->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /** Any human in the channel can stop a run. */
    public function stop(Request $request, Run $run, RunManager $runs): JsonResponse|RedirectResponse
    {
        $me = $request->user()->ensureMember();
        abort_unless($run->channel && $run->channel->hasMember($me), 403, 'Only people in this channel can stop a run.');
        if ($run->isActive()) {
            $runs->stop($run, $me);
        }

        return $request->expectsJson() ? response()->json(['run' => ThreadPresenter::run($run->fresh())]) : back();
    }

    public function resume(Request $request, Thread $thread, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless($thread->channel->hasMember($me), 403, 'Only people in this channel can resume a thread.');
        if ($thread->isPaused()) {
            $thread->update(['paused_at' => null, 'paused_reason' => null, 'agent_turns_since_human' => 0]);
            Approval::query()->where('kind', Approval::PAUSED_THREAD)->where('status', Approval::PENDING)
                ->where('thread_id', $thread->id)->get()
                ->each(fn (Approval $a) => $approvals->decide($a, 'approve', $user));
            Audit::record('thread.resumed', ['actor' => $user, 'subject' => $thread]);
        }

        return $request->expectsJson() ? response()->json(['thread' => ThreadPresenter::thread($thread->fresh())]) : back();
    }

    protected function authorizeSee(Request $request, Run $run): void
    {
        $user = $request->user();
        $channel = $run->channel;
        abort_unless($channel ? ThreadPresenter::canSee($user, $channel) : $user->isOwner(), 404);
    }
}
