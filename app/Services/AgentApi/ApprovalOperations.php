<?php

namespace App\Services\AgentApi;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\User;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Knowledge\SkillLibrary;
use App\Services\Messaging\MessagePoster;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Voluntary approvals, agent proposals and the approval handlers of the agent API
 * (draft posts, external requests, proposed agents).
 */
class ApprovalOperations
{
    public function __construct(protected AgentOperations $ops, protected ApprovalService $approvals) {}

    // ---------------------------------------------------------------- handlers

    public function registerHandlers(ApprovalService $approvals): void
    {
        // A personal agent's draft: release on approve, remove on deny.
        $approvals->handle(Approval::DRAFT_POST, function (Approval $approval, string $decision, User $by) {
            $message = Message::find($approval->payload['message_id'] ?? 0);
            if (! $message || $message->status !== Message::STATUS_DRAFT) {
                return;
            }
            if (in_array($decision, ['deny', 'cancel'], true)) {
                $message->delete();
                Audit::record('agent_api.draft.discarded', ['actor' => $by, 'subject' => $message]);

                return;
            }
            app(MessagePoster::class)->release($message);
        });

        // A voluntary request: the run carries on once there is a decision.
        $approvals->handle(Approval::EXTERNAL_REQUEST, function (Approval $approval, string $decision, User $by) {
            $run = $approval->run;
            if ($run && $run->status === Run::WAITING_APPROVAL) {
                $run->update(['status' => Run::RUNNING]);
            }
            $agent = $approval->agent;
            if ($agent && $agent->status === 'waiting') {
                $agent->update(['status' => $agent->runs()->whereIn('status', Run::ACTIVE)->exists() ? 'working' : 'idle']);
            }
        });

        $approvals->handle(Approval::AGENT_PROPOSAL, fn (Approval $a, string $decision, User $by) => $this->onProposalDecided($a, $decision, $by));
    }

    // ---------------------------------------------------------------- voluntary approvals

    public function request(Agent $agent, array $in): array
    {
        $d = $this->ops->validate($in, [
            'run_id' => ['nullable', 'integer'], 'title' => ['required', 'string', 'max:200'],
            'action' => ['required', 'string', 'max:2000'], 'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $run = ! empty($d['run_id']) ? $this->ops->ownRun($agent, (int) $d['run_id'], true) : null;
        $approver = $agent->isPersonal() && $agent->principal && ! $agent->principal->isRemoved()
            ? $agent->principal
            : ApprovalService::approverFor($run);

        $approval = $this->approvals->request([
            'kind' => Approval::EXTERNAL_REQUEST,
            'title' => $d['title'],
            'action_summary' => $d['action'],
            'reason' => $d['reason'] ?? null,
            'run' => $run,
            'agent_id' => $agent->id,
            'requested_by_member_id' => $agent->member_id,
            'approver' => $approver,
            'always_allow_key' => 'external:'.sha1($d['title']),
        ]);

        return ['approval' => $this->approvalPayload($approval)];
    }

    public function check(Agent $agent, int $id): array
    {
        $approval = Approval::where('agent_id', $agent->id)->where('requested_by_member_id', $agent->member_id)->find($id);
        if (! $approval) {
            throw new AgentApiException(404, 'not_found', 'Approval not found.');
        }

        return ['approval' => $this->approvalPayload($approval)];
    }

    protected function approvalPayload(Approval $a): array
    {
        return [
            'id' => $a->id, 'status' => $a->status, 'decision' => $a->decision, 'kind' => $a->kind,
            'decided_at' => $a->decided_at?->toIso8601String(),
        ];
    }

    // ---------------------------------------------------------------- proposals

    public function propose(Agent $agent, array $in): array
    {
        if ($agent->isPersonal()) {
            throw new AgentApiException(403, 'forbidden', 'Personal agents cannot propose other agents.');
        }
        $d = $this->ops->validate($in, [
            'name' => ['required', 'string', 'max:80'],
            'handle' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{1,31}$/'],
            'role' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'wake_policy' => ['nullable', 'in:named,channel'],
            'skills' => ['nullable', 'array', 'max:50'], 'skills.*' => ['string', 'max:120'],
            'scopes' => ['nullable', 'array'], 'scopes.*' => ['in:'.implode(',', Agent::ABILITIES)],
            'monthly_run_limit' => ['required', 'integer', 'min:0'],
            'monthly_post_limit' => ['required', 'integer', 'min:0'],
            'monthly_cost_limit_micros' => ['required', 'integer', 'min:0'],
        ]);
        $reserved = ['here', 'channel', 'everyone', 'all', 'ben', 'workspace'];
        if (in_array($d['handle'], $reserved, true) || Member::where('handle', $d['handle'])->exists()) {
            throw new AgentApiException(422, 'validation_failed', "The handle @{$d['handle']} is taken.", ['errors' => ['handle' => ['taken']]]);
        }
        foreach (Approval::where('kind', Approval::AGENT_PROPOSAL)->where('status', Approval::PENDING)->get() as $pending) {
            if (($pending->payload['proposal']['handle'] ?? null) === $d['handle']) {
                throw new AgentApiException(422, 'validation_failed', "A proposal for @{$d['handle']} is already waiting.");
            }
        }

        // A manager can't grant more than it holds.
        if ($d['monthly_run_limit'] > $agent->monthly_run_limit) {
            throw new AgentApiException(422, 'exceeds_own_limit', "monthly_run_limit may not exceed your own ({$agent->monthly_run_limit}).");
        }
        if ($d['monthly_post_limit'] > $agent->monthly_post_limit) {
            throw new AgentApiException(422, 'exceeds_own_limit', "monthly_post_limit may not exceed your own ({$agent->monthly_post_limit}).");
        }
        $ownCost = (int) $agent->monthly_cost_limit_micros; // 0 = no cost limit
        if ($ownCost > 0 && ($d['monthly_cost_limit_micros'] === 0 || $d['monthly_cost_limit_micros'] > $ownCost)) {
            throw new AgentApiException(422, 'exceeds_own_limit', "monthly_cost_limit_micros must be between 1 and your own ({$ownCost}).");
        }
        $skills = array_values(array_unique($d['skills'] ?? []));
        if ($skills) {
            $own = array_column(app(SkillLibrary::class)->attachedTo($agent), 'slug');
            if ($missing = array_diff($skills, $own)) {
                throw new AgentApiException(422, 'exceeds_own_limit', 'You can only pass on skills you hold: '.implode(', ', $missing).'.');
            }
        }
        $requested = $d['scopes'] ?? ['read', 'post'];
        $scopes = array_values(array_intersect(Agent::ABILITIES, $requested, $agent->scopes ?? []));

        $proposal = [
            'name' => $d['name'], 'handle' => $d['handle'], 'role' => $d['role'], 'description' => $d['description'] ?? null,
            'wake_policy' => $d['wake_policy'] ?? 'named', 'skills' => $skills, 'scopes' => $scopes,
            'monthly_run_limit' => $d['monthly_run_limit'], 'monthly_post_limit' => $d['monthly_post_limit'],
            'monthly_cost_limit_micros' => $d['monthly_cost_limit_micros'],
        ];
        $owner = User::owner() ?? throw new AgentApiException(409, 'no_owner', 'The workspace has no owner to approve this.');
        $approval = $this->approvals->request([
            'kind' => Approval::AGENT_PROPOSAL,
            'title' => "{$agent->member->name} proposes a new agent: {$d['name']}",
            'action_summary' => "Create external agent @{$d['handle']} ({$d['role']}), managed by {$agent->member->name}, "
                ."budget {$proposal['monthly_run_limit']} runs / {$proposal['monthly_post_limit']} posts a month, scopes: "
                .($scopes ? implode(', ', $scopes) : 'none').'. It joins no channels until you add it.',
            'approver' => $owner,
            'agent_id' => $agent->id,
            'requested_by_member_id' => $agent->member_id,
            'payload' => ['proposal' => $proposal],
        ]);
        Audit::record('agent_api.proposal.created', ['actor' => $agent, 'subject' => $approval, 'inputs' => $proposal]);

        return ['approval' => ['id' => $approval->id, 'status' => $approval->status]];
    }

    protected function onProposalDecided(Approval $approval, string $decision, User $by): void
    {
        $proposal = $approval->payload['proposal'] ?? null;
        $proposer = Agent::find($approval->agent_id);
        if (in_array($decision, ['deny', 'cancel'], true) || ! $proposal || ! $proposer) {
            Audit::record('agent_api.proposal.rejected', ['actor' => $by, 'subject' => $approval]);

            return;
        }

        DB::transaction(function () use ($approval, $proposal, $proposer, $by) {
            $handle = $proposal['handle'];
            for ($i = 2; Member::where('handle', $handle)->exists(); $i++) {
                $handle = Str::limit($proposal['handle'], 28, '').'-'.$i;
            }
            $member = Member::create([
                'kind' => Member::AGENT, 'handle' => $handle, 'name' => $proposal['name'],
                'avatar_color' => Member::palette(crc32($handle)),
            ]);
            $new = Agent::create([
                'member_id' => $member->id,
                'type' => Agent::EXTERNAL,
                'scope' => Agent::SCOPE_WORKSPACE,
                'manager_member_id' => $proposer->member_id,
                'role' => $proposal['role'],
                'description' => $proposal['description'],
                'wake_policy' => $proposal['wake_policy'],
                'scopes' => array_values(array_intersect($proposal['scopes'], $proposer->scopes ?? [])),
                'monthly_run_limit' => $proposal['monthly_run_limit'],
                'monthly_post_limit' => $proposal['monthly_post_limit'],
                'monthly_cost_limit_micros' => $proposal['monthly_cost_limit_micros'],
                'created_by_user_id' => $by->id,
            ]);
            if ($proposal['skills']) {
                $new->skillVersions()->attach(
                    $proposer->skillVersions()->whereHas('skill', fn ($q) => $q->whereIn('slug', $proposal['skills']))->pluck('skill_versions.id')->all()
                );
            }
            $issued = app(TokenIssuer::class)->issue($new, $member->name.' (issued on approval)', $new->scopes ?? []);

            $approval->update(['payload' => array_merge($approval->payload ?? [], [
                'new_agent_id' => $new->id,
                'token_enc' => Crypt::encryptString($issued['token']),
            ])]);
            Audit::record('agent_api.proposal.approved', [
                'actor' => $by, 'subject' => $approval,
                'inputs' => ['proposer_agent_id' => $proposer->id], 'outputs' => ['agent_id' => $new->id, 'handle' => $handle],
            ]);
        });
    }

    /** The proposer polls here; the new agent's token is returned once. */
    public function proposalStatus(Agent $agent, int $id): array
    {
        $exists = Approval::where('kind', Approval::AGENT_PROPOSAL)->where('agent_id', $agent->id)->whereKey($id)->exists();
        if (! $exists) {
            throw new AgentApiException(404, 'not_found', 'Proposal not found.');
        }

        return DB::transaction(function () use ($agent, $id) {
            $approval = Approval::lockForUpdate()->find($id);
            $out = ['status' => $approval->status];
            $newId = $approval->payload['new_agent_id'] ?? null;
            if ($approval->status === Approval::APPROVED && $newId && ($new = Agent::with('member')->find($newId))) {
                $out['agent'] = [
                    'id' => $new->id, 'handle' => $new->member->handle, 'name' => $new->member->name,
                    'scopes' => $new->scopes, 'member' => $new->member->toCard(),
                ];
                $payload = $approval->payload;
                if (! empty($payload['token_enc'])) {
                    $out['token'] = Crypt::decryptString($payload['token_enc']);
                    unset($payload['token_enc']);
                    $payload['token_collected_at'] = now()->toIso8601String();
                    $approval->update(['payload' => $payload]);
                    Audit::record('agent_api.proposal.token_collected', ['actor' => $agent, 'subject' => $approval]);
                } else {
                    $out['token_collected'] = true;
                }
            }

            return $out;
        });
    }
}
