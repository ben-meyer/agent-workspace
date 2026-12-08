<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Channel;
use App\Models\Member;
use App\Models\Thread;
use App\Models\User;
use App\Services\Governance\ApprovalService;
use App\Services\Messaging\MessagePoster;
use Illuminate\Database\Seeder;

/**
 * Fills the demo "Needs you" inbox: a held reply in the design thread, a tool call and a budget
 * raise. Runs after DatabaseSeeder (which calls it outside tests).
 */
class DemoInboxSeeder extends Seeder
{
    public function run(): void
    {
        config(['broadcasting.default' => 'null']);

        $ben = User::owner();
        $scout = Member::where('handle', 'scout')->firstOrFail();
        $orion = Agent::whereHas('member', fn ($q) => $q->where('handle', 'orion'))->firstOrFail();
        $research = Channel::where('name', 'research')->firstOrFail();
        $product = Channel::where('name', 'product')->firstOrFail();
        $thread = Thread::where('channel_id', $research->id)->orderBy('id')->firstOrFail();

        app(MessagePoster::class)->post($scout, $research, $thread,
            'Draft note is ready: the SDK embeds with Embeddings::for() and searches with pgvector. The full note is in Engineering.',
            ['meta' => ['kb_sources' => ['engineering']], 'wake' => false, 'count_action' => false]);

        $approvals = app(ApprovalService::class);
        $approvals->request([
            'kind' => Approval::TOOL_CALL, 'agent_id' => $orion->id, 'approver' => $ben,
            'requested_by_member_id' => $orion->member_id, 'channel_id' => $product->id,
            'title' => 'Orion wants to send an email',
            'action_summary' => 'Email the design agency: "Launch moved to 14 January. Can you confirm the icon set by Friday?"',
            'reason' => 'Orion asks before it sends email on your behalf.',
        ]);
        $approvals->request([
            'kind' => Approval::BUDGET_RAISE, 'agent_id' => $orion->id, 'approver' => $ben,
            'requested_by_member_id' => $orion->member_id,
            'title' => 'Orion is at 82% of its monthly runs',
            'action_summary' => "Raise Orion's run limit from 400 to 600 for December.",
            'reason' => 'Launch prep doubled the number of triage runs this week.',
            'payload' => ['runs' => 600],
        ]);
    }
}
