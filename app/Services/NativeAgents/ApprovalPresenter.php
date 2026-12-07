<?php

namespace App\Services\NativeAgents;

use App\Models\Approval;

/** Shapes an approval for the "Needs you" inbox (ApprovalCard in resources/js/types/workspace.ts). */
class ApprovalPresenter
{
    public static function card(Approval $a): array
    {
        $a->loadMissing(['requestedBy.agent.principal', 'agent.member', 'channel', 'thread']);
        $payload = collect($a->payload ?? [])->except(['state'])->all();
        $link = null;
        if ($a->channel_id) {
            $link = "/channels/{$a->channel_id}".($a->thread_id ? "/threads/{$a->thread_id}" : '');
        }

        return [
            'id' => $a->id,
            'kind' => $a->kind,
            'status' => $a->status,
            'title' => $a->title,
            'action_summary' => $a->action_summary,
            'reason' => $a->reason,
            'context' => $a->context,
            'payload' => $payload,
            'requested_by' => $a->requestedBy?->toCard(),
            'agent_id' => $a->agent_id,
            'agent_name' => $a->agent?->member?->name,
            'run_id' => $a->run_id,
            'thread_id' => $a->thread_id,
            'channel_id' => $a->channel_id,
            'channel_name' => $a->channel?->isDm() ? 'a direct message' : ($a->channel ? '#'.$a->channel->name : null),
            'link' => $link,
            'can_always_allow' => $a->isPending() && $a->always_allow_key !== null && $a->agent_id !== null,
            'decision' => $a->decision,
            'created_at' => $a->created_at?->toIso8601String(),
            'decided_at' => $a->decided_at?->toIso8601String(),
        ];
    }
}
