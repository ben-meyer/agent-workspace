<?php

namespace App\Services\Knowledge;

use App\Models\Approval;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Run;
use RuntimeException;

/**
 * Contract used by the agent API, the MCP server and native agents.
 * Implemented by the knowledge slice. Every method checks grants server-side (Access::kbAccess)
 * and writes an audit entry. Content served to agents is labelled untrusted.
 */
class KnowledgeService
{
    /**
     * KBs visible in the list for this member (name, description, size, access). Agents see all KBs
     * (not memory KBs of other agents) so they can request access.
     *
     * @return list<array{id:int, slug:string, name:string, description:?string, items:int, access:?string}>
     */
    public function listFor(Member $member): array
    {
        throw new RuntimeException('Not implemented');
    }

    /**
     * Similarity search limited to the caller's grants.
     *
     * @return list<array{item_id:int, kb_id:int, kb:string, title:string, excerpt:string, score:float}>
     */
    public function search(Member $member, ?KnowledgeBase $kb, string $query, int $limit = 8, ?Run $run = null): array
    {
        throw new RuntimeException('Not implemented');
    }

    /** @return array{id:int, kb_id:int, title:string, kind:string, body:string, untrusted:bool} */
    public function readItem(Member $member, KbItem $item, ?Run $run = null): array
    {
        throw new RuntimeException('Not implemented');
    }

    /** Create or update (when $item given) a note; requires write access. Re-embeds on a queue. */
    public function writeItem(Member $member, KnowledgeBase $kb, string $title, string $body, ?KbItem $item = null, ?Run $run = null): KbItem
    {
        throw new RuntimeException('Not implemented');
    }

    /** Agent asks the owner for access; returns the kb_access approval. */
    public function requestAccess(Member $member, KnowledgeBase $kb, string $access, string $reason, ?Run $run = null): Approval
    {
        throw new RuntimeException('Not implemented');
    }
}
