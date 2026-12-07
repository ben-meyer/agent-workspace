<?php

namespace App\Services\Knowledge;

use App\Jobs\Knowledge\IndexKbItem;
use App\Models\Approval;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Run;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Governance\ApprovalService;
use App\Services\Governance\Audit;
use App\Services\Orchestration\RunManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Contract used by the agent API, the MCP server, native agents and the KB browser.
 * Every method checks grants server-side (KbAccess::effective, i.e. Access::kbAccess plus the owner's
 * management access) and writes an audit entry. Content served to agents is labelled untrusted.
 *
 * Whenever a run is passed, search/readItem record a run step with detail {kb_id, item_id} so the
 * channel-sharing check knows which KBs the run drew on (see ChannelShareGuard).
 */
class KnowledgeService
{
    public function __construct(protected Embedder $embedder) {}

    /**
     * KBs visible in the list for this member (name, description, size, access). Agents see all non-memory
     * KBs plus their own memory KB so they can request access; humans see the KBs they can access.
     *
     * @return list<array{id:int, slug:string, name:string, description:?string, items:int, access:?string}>
     */
    public function listFor(Member $member): array
    {
        $isAgent = $member->isAgent();
        $ownMemoryAgentId = $member->agent?->id;

        return KnowledgeBase::query()->withCount('items')->orderBy('name')->get()
            ->map(function (KnowledgeBase $kb) use ($member, $isAgent, $ownMemoryAgentId) {
                $access = KbAccess::effective($member, $kb);
                if ($kb->isMemory()) {
                    $visible = $isAgent ? $kb->memory_agent_id === $ownMemoryAgentId : $access !== null;
                } else {
                    $visible = $isAgent || $access !== null;
                }
                if (! $visible) {
                    return null;
                }

                return [
                    'id' => $kb->id,
                    'slug' => $kb->slug,
                    'name' => $kb->name,
                    'description' => $kb->description,
                    'items' => $kb->items_count,
                    'access' => $access,
                    'memory' => $kb->isMemory(),
                    // Instructions for agents are only revealed with access.
                    'instructions' => $access !== null ? $kb->instructions : null,
                    'allow_quoting' => (bool) $kb->allow_quoting,
                ];
            })->filter()->values()->all();
    }

    /**
     * Similarity search limited to the caller's grants (or one KB after checking access).
     * Falls back to keyword (ILIKE) search when no chunk has a comparable embedding.
     *
     * @return list<array{item_id:int, kb_id:int, kb:string, title:string, excerpt:string, score:float}>
     */
    public function search(Member $member, ?KnowledgeBase $kb, string $query, int $limit = 8, ?Run $run = null): array
    {
        if ($kb) {
            if (KbAccess::effective($member, $kb) === null) {
                $this->audit('kb.search_denied', $member, $run, $kb, ['query' => Str::limit($query, 200)]);
                throw new AuthorizationException("You don't have access to {$kb->name}.");
            }
            $ids = [$kb->id];
        } else {
            $ids = KbAccess::readableIds($member);
        }
        $limit = max(1, min($limit, (int) config('knowledge.search.max_limit', 25)));
        $query = trim($query);

        $hits = [];
        if ($query !== '' && $ids !== []) {
            $hits = $this->semantic($ids, $query, $limit);
            if ($hits === null) {
                $hits = $this->keyword($ids, $query, $limit);
            }
        }

        $results = $this->decorate($hits, $member->isAgent());

        $this->audit('kb.search', $member, $run, $kb, [
            'query' => Str::limit($query, 200), 'kb_id' => $kb?->id, 'results' => count($results),
            'item_ids' => array_column($results, 'item_id'),
        ]);
        if ($run) {
            $perKb = [];
            foreach ($results as $r) {
                $perKb[$r['kb_id']] ??= ['name' => $r['kb'], 'item_id' => $r['item_id']];
            }
            foreach ($perKb as $kbId => $info) {
                app(RunManager::class)->step($run, 'tool_call', 'Searched KB "'.$info['name'].'" for "'.Str::limit($query, 60).'"', [
                    'kb_id' => $kbId, 'item_id' => $info['item_id'], 'source' => 'kb.search',
                ]);
            }
        }

        return $results;
    }

    /** @return array{id:int, kb_id:int, title:string, kind:string, body:string, untrusted:bool} */
    public function readItem(Member $member, KbItem $item, ?Run $run = null): array
    {
        $kb = $item->knowledgeBase;
        if (KbAccess::effective($member, $kb) === null) {
            $this->audit('kb.read_denied', $member, $run, $kb, ['item_id' => $item->id]);
            throw new AuthorizationException("You don't have access to {$kb->name}.");
        }
        $this->audit('kb.read', $member, $run, $kb, ['item_id' => $item->id, 'title' => $item->title]);
        if ($run) {
            app(RunManager::class)->step($run, 'tool_call', 'Read "'.Str::limit($item->title, 60).'" from KB "'.$kb->name.'"', [
                'kb_id' => $kb->id, 'item_id' => $item->id, 'source' => 'kb.read',
            ]);
        }

        return [
            'id' => $item->id,
            'kb_id' => $kb->id,
            'title' => $item->title,
            'kind' => $item->kind,
            'body' => (string) $item->body,
            'untrusted' => $member->isAgent(),
        ];
    }

    /** Create or update (when $item given) a note; requires write access. Re-embeds on a queue. */
    public function writeItem(Member $member, KnowledgeBase $kb, string $title, string $body, ?KbItem $item = null, ?Run $run = null): KbItem
    {
        if (KbAccess::effective($member, $kb) !== 'write') {
            $this->audit('kb.write_denied', $member, $run, $kb, ['item_id' => $item?->id]);
            throw new AuthorizationException("You don't have write access to {$kb->name}.");
        }
        if ($item && $item->knowledge_base_id !== $kb->id) {
            throw new InvalidArgumentException('That item is not in this knowledge base.');
        }
        $title = Str::limit(trim($title) ?: 'Untitled', 250, '');

        if ($item) {
            if ($item->kind === 'file') {
                // Files keep their extracted text; only a rename is allowed.
                $item->update(['title' => $title, 'updated_by_member_id' => $member->id]);
            } else {
                $item->update(['title' => $title, 'body' => $body, 'updated_by_member_id' => $member->id, 'size' => strlen($body), 'index_status' => 'pending']);
            }
        } else {
            $item = $kb->items()->create([
                'kind' => 'note', 'title' => $title, 'body' => $body, 'size' => strlen($body),
                'created_by_member_id' => $member->id, 'updated_by_member_id' => $member->id, 'index_status' => 'pending',
            ]);
        }
        $kb->touch();
        $this->audit('kb.write', $member, $run, $kb, ['item_id' => $item->id, 'title' => $item->title, 'created' => $item->wasRecentlyCreated]);
        IndexKbItem::dispatch($item);

        return $item->refresh();
    }

    /** Agent (or person) asks the owner for access; returns the kb_access approval. */
    public function requestAccess(Member $member, KnowledgeBase $kb, string $access, string $reason, ?Run $run = null): Approval
    {
        if (! in_array($access, ['read', 'write'], true)) {
            throw new InvalidArgumentException('Access must be "read" or "write".');
        }
        if ($kb->isMemory()) {
            throw new AuthorizationException('Agent memory knowledge bases are private and cannot be requested.');
        }
        $current = Access::kbAccess($member, $kb);
        if ($current === 'write' || $current === $access) {
            throw new InvalidArgumentException("You already have {$current} access to {$kb->name}.");
        }
        $owner = User::owner() ?? throw new InvalidArgumentException('Workspace has no owner.');

        $existing = Approval::query()->where('kind', Approval::KB_ACCESS)->where('status', Approval::PENDING)
            ->where('requested_by_member_id', $member->id)
            ->get()->first(fn (Approval $a) => ($a->payload['knowledge_base_id'] ?? null) === $kb->id && ($a->payload['access'] ?? null) === $access);
        if ($existing) {
            return $existing;
        }

        $name = $member->name;
        $approval = app(ApprovalService::class)->request([
            'kind' => Approval::KB_ACCESS,
            'title' => "{$name} asks for {$access} access to {$kb->name}",
            'action_summary' => "Grant {$name} {$access} access to the \"{$kb->name}\" knowledge base.",
            'reason' => $reason,
            'approver' => $owner,
            'run' => $run,
            'agent_id' => $member->agent?->id,
            'requested_by_member_id' => $member->id,
            'payload' => ['knowledge_base_id' => $kb->id, 'member_id' => $member->id, 'access' => $access],
        ]);
        $this->audit('kb.access_requested', $member, $run, $kb, ['access' => $access, 'reason' => Str::limit($reason, 300), 'approval_id' => $approval->id]);

        return $approval;
    }

    // ---------------------------------------------------------------------------------------------

    /** @param list<int> $ids @return list<array{item_id:int,kb_id:int,content:string,score:float}>|null */
    protected function semantic(array $ids, string $query, int $limit): ?array
    {
        if (DB::getDriverName() !== 'pgsql') {
            return null;
        }
        $vector = $this->embedder->embedQuery($query);
        if ($vector === null) {
            return null;
        }
        $literal = Embedder::literal($vector);
        $in = implode(',', array_fill(0, count($ids), '?'));
        try {
            $rows = DB::select(
                "SELECT * FROM (
                    SELECT DISTINCT ON (c.kb_item_id) c.kb_item_id AS item_id, c.knowledge_base_id AS kb_id, c.content,
                        1 - (c.embedding <=> ?::vector) AS score
                    FROM kb_chunks c
                    WHERE c.knowledge_base_id IN ({$in}) AND c.embedding IS NOT NULL AND vector_dims(c.embedding) = ?
                    ORDER BY c.kb_item_id, c.embedding <=> ?::vector
                ) t ORDER BY score DESC LIMIT ?",
                [$literal, ...$ids, count($vector), $literal, $limit],
            );
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        if ($rows === []) {
            return null; // nothing comparable indexed yet: keyword fallback
        }

        return array_map(fn ($r) => [
            'item_id' => (int) $r->item_id, 'kb_id' => (int) $r->kb_id, 'content' => (string) $r->content, 'score' => (float) $r->score,
        ], $rows);
    }

    /** @param list<int> $ids @return list<array{item_id:int,kb_id:int,content:string,score:float}> */
    protected function keyword(array $ids, string $query, int $limit): array
    {
        $terms = array_slice(array_values(array_unique(Embedder::tokens($query))), 0, 8);
        if ($terms === []) {
            $terms = [trim($query)];
        }
        $like = fn (string $t) => '%'.addcslashes($t, '%_\\').'%';
        $expr = implode(' + ', array_fill(0, count($terms), '(CASE WHEN (c.content ILIKE ? OR i.title ILIKE ?) THEN 1 ELSE 0 END)'));
        $bindings = [];
        foreach ($terms as $t) {
            array_push($bindings, $like($t), $like($t));
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        // ILIKE is Postgres; other drivers (tests on sqlite) use LIKE which is case-insensitive there.
        $op = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $expr = str_replace('ILIKE', $op, $expr);

        $rows = DB::select(
            "SELECT c.kb_item_id AS item_id, c.knowledge_base_id AS kb_id, c.content, ({$expr}) AS hits
             FROM kb_chunks c JOIN kb_items i ON i.id = c.kb_item_id
             WHERE c.knowledge_base_id IN ({$in})
             ORDER BY hits DESC, c.kb_item_id, c.position LIMIT 300",
            [...$bindings, ...$ids],
        );
        $best = [];
        foreach ($rows as $r) {
            if ((int) $r->hits <= 0 || isset($best[$r->item_id])) {
                continue;
            }
            $best[$r->item_id] = [
                'item_id' => (int) $r->item_id, 'kb_id' => (int) $r->kb_id, 'content' => (string) $r->content,
                'score' => round((int) $r->hits / count($terms), 4), 'terms' => $terms,
            ];
        }
        $hits = array_values($best);
        usort($hits, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($hits, 0, $limit);
    }

    /** @param list<array<string,mixed>> $hits */
    protected function decorate(array $hits, bool $untrusted): array
    {
        if ($hits === []) {
            return [];
        }
        $items = KbItem::query()->whereIn('id', array_column($hits, 'item_id'))->get(['id', 'title', 'kind'])->keyBy('id');
        $kbs = KnowledgeBase::query()->whereIn('id', array_column($hits, 'kb_id'))->get(['id', 'name', 'slug'])->keyBy('id');
        $max = (int) config('knowledge.search.excerpt_chars', 320);

        return array_values(array_filter(array_map(function ($h) use ($items, $kbs, $max, $untrusted) {
            $item = $items[$h['item_id']] ?? null;
            $kb = $kbs[$h['kb_id']] ?? null;
            if (! $item || ! $kb) {
                return null;
            }

            return [
                'item_id' => $item->id,
                'kb_id' => $kb->id,
                'kb' => $kb->name,
                'kb_slug' => $kb->slug,
                'title' => $item->title,
                'kind' => $item->kind,
                'excerpt' => $this->excerpt($h['content'], $h['terms'] ?? [], $max),
                'score' => round((float) $h['score'], 4),
                'untrusted' => $untrusted,
            ];
        }, $hits)));
    }

    /** @param list<string> $terms */
    protected function excerpt(string $content, array $terms, int $max): string
    {
        $content = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        if (mb_strlen($content) <= $max) {
            return $content;
        }
        $start = 0;
        foreach ($terms as $t) {
            if (($pos = mb_stripos($content, $t)) !== false) {
                $start = max(0, $pos - 60);
                break;
            }
        }
        $out = mb_substr($content, $start, $max);

        return ($start > 0 ? '…' : '').rtrim($out).(($start + $max) < mb_strlen($content) ? '…' : '');
    }

    protected function audit(string $action, Member $member, ?Run $run, ?KnowledgeBase $kb, array $inputs): void
    {
        Audit::record($action, [
            'actor' => $member, 'run' => $run, 'subject' => $kb,
            'invoker' => $member->isHuman() ? $member->user : $run?->invoker_user_id,
            'inputs' => $inputs,
        ]);
    }
}
