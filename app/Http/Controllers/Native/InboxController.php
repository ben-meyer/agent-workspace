<?php

namespace App\Http\Controllers\Native;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Services\Governance\ApprovalService;
use App\Services\NativeAgents\ApprovalPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The "Needs you" inbox: only the signed-in person's own approvals. */
class InboxController extends Controller
{
    public const DECISIONS = ['approve', 'deny', 'always_allow', 'post_anyway', 'cancel', 'grant'];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $base = Approval::query()->where('approver_user_id', $user->id);
        $pending = (clone $base)->where('status', Approval::PENDING)->orderByDesc('id')->get();
        $decided = (clone $base)->where('status', '!=', Approval::PENDING)->orderByDesc('decided_at')->limit(30)->get();

        return Inertia::render('inbox/index', [
            'pending' => $pending->map(fn (Approval $a) => ApprovalPresenter::card($a))->values(),
            'decided' => $decided->map(fn (Approval $a) => ApprovalPresenter::card($a))->values(),
            'counts' => $pending->countBy('kind'),
            'filter' => $request->query('kind'),
        ]);
    }

    public function decide(Request $request, Approval $approval, ApprovalService $approvals): RedirectResponse
    {
        abort_unless($approval->approver_user_id === $request->user()->id, 403, 'This decision is not yours.');
        $data = $request->validate([
            'decision' => ['required', 'string', 'in:'.implode(',', self::DECISIONS)],
            'access' => ['nullable', 'in:read,write'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($data['decision'] === 'always_allow' && ! $approval->always_allow_key) {
            return back()->withErrors(['decision' => 'This request cannot be always allowed.']);
        }
        if (! $approval->isPending()) {
            return back();
        }
        $approvals->decide($approval, $data['decision'], $request->user(), array_filter([
            'access' => $data['access'] ?? null,
            'note' => $data['note'] ?? null,
        ]));

        return back();
    }
}
