<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Knowledge\Concerns\ResolvesKbAccess;
use App\Models\Approval;
use App\Models\KbGrant;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Owner-only access management for a KB: grant, change, revoke, and decide access requests. */
class KbGrantController extends Controller
{
    use ResolvesKbAccess;

    public function store(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->ownerOrFail($request);
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'access' => ['required', 'in:read,write'],
        ]);

        return $this->save($request, $kb, Member::findOrFail($data['member_id']), $data['access']);
    }

    public function update(Request $request, KnowledgeBase $kb, Member $member): RedirectResponse
    {
        $this->ownerOrFail($request);
        $data = $request->validate(['access' => ['required', 'in:read,write']]);

        return $this->save($request, $kb, $member, $data['access']);
    }

    public function destroy(Request $request, KnowledgeBase $kb, Member $member): RedirectResponse
    {
        $this->ownerOrFail($request);
        abort_if($kb->isMemory(), 403);
        if (KbGrant::where('knowledge_base_id', $kb->id)->where('member_id', $member->id)->delete()) {
            Audit::record('kb.revoke', ['actor' => $request->user(), 'subject' => $kb, 'inputs' => ['member_id' => $member->id, 'member' => $member->name]]);
        }

        return back();
    }

    /** Owner decides an agent's (or person's) access request from the KB's Access tab. */
    public function decideRequest(Request $request, KnowledgeBase $kb, Approval $approval): RedirectResponse
    {
        $this->ownerOrFail($request);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,deny'],
            'access' => ['sometimes', 'in:read,write'],
        ]);
        abort_unless($approval->kind === Approval::KB_ACCESS && ($approval->payload['knowledge_base_id'] ?? null) === $kb->id, 404);
        app(ApprovalService::class)->decide($approval, $data['decision'], $request->user(), isset($data['access']) ? ['access' => $data['access']] : []);

        return back();
    }

    protected function save(Request $request, KnowledgeBase $kb, Member $member, string $access): RedirectResponse
    {
        abort_if($kb->isMemory(), 403, 'Agent memory is private to its agent.');
        if ($member->isHuman() && ($member->user?->isGuest() || $member->user?->isRemoved() || ! $member->user)) {
            throw ValidationException::withMessages(['member_id' => "Guests can't be given knowledge base access."]);
        }
        $grant = KbGrant::updateOrCreate(
            ['knowledge_base_id' => $kb->id, 'member_id' => $member->id],
            ['access' => $access, 'granted_by_user_id' => $request->user()->id],
        );
        Audit::record('kb.grant', [
            'actor' => $request->user(), 'subject' => $kb,
            'inputs' => ['member_id' => $member->id, 'member' => $member->name, 'access' => $grant->access, 'via' => 'owner'],
        ]);

        return back();
    }
}
