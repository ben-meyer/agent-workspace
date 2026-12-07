<?php

namespace Tests\Feature\Knowledge;

use App\Jobs\Knowledge\IndexKbItem;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\KbChunk;
use App\Models\KbGrant;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Governance\ApprovalService;
use App\Services\Knowledge\Embedder;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class KnowledgeServiceTest extends KnowledgeTestCase
{
    protected function service(): KnowledgeService
    {
        return app(KnowledgeService::class);
    }

    public function test_grants_are_not_inherited_and_personal_agents_are_capped_at_their_principal(): void
    {
        $kb = $this->kb('Finance');
        $manager = $this->agent('Manager');
        $report = $this->agent('Report', Agent::EXTERNAL, ['manager_member_id' => $manager->member_id]);
        $this->grant($kb, $manager, 'write');
        $this->assertSame('write', Access::kbAccess($manager->member, $kb));
        $this->assertNull(Access::kbAccess($report->member, $kb), 'no inheritance through the hierarchy');

        $sam = $this->human('Sam Rivera');
        $this->grant($kb, $sam, 'read');
        $personal = $this->agent('Pocket', Agent::EXTERNAL, ['scope' => Agent::SCOPE_PERSONAL, 'principal_user_id' => $sam->id]);
        $this->grant($kb, $personal, 'write');
        $this->assertSame('read', Access::kbAccess($personal->member, $kb), 'capped at the principal');

        $other = $this->kb('Other');
        $this->grant($other, $personal, 'read');
        $this->assertNull(Access::kbAccess($personal->member, $other), 'principal has no access');
    }

    public function test_search_is_limited_to_granted_kbs_and_ordered_by_similarity(): void
    {
        $eng = $this->kb('Engineering');
        $fin = $this->kb('Finance');
        $scout = $this->agent('Scout');
        $this->grant($eng, $scout, 'write');
        $this->grant($fin, $this->owner, 'write');

        $svc = $this->service();
        $svc->writeItem($scout->member, $eng, 'Vector search', 'pgvector stores embeddings and cosine distance ranks similar chunks');
        $svc->writeItem($scout->member, $eng, 'Deploy runbook', 'run composer install then migrate and restart the queue workers');
        $svc->writeItem($this->owner->member, $fin, 'Secret budget', 'the pgvector hosting budget is confidential');

        $results = $svc->search($scout->member, null, 'pgvector embeddings cosine distance');
        $this->assertNotEmpty($results);
        $this->assertSame('Vector search', $results[0]['title']);
        $this->assertTrue(collect($results)->every(fn ($r) => $r['kb_id'] === $eng->id), 'only granted KBs');
        $this->assertTrue($results[0]['untrusted']);
        $scores = array_column($results, 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores, 'ordered by similarity');

        $this->expectException(AuthorizationException::class);
        $svc->search($scout->member, $fin, 'pgvector');
    }

    public function test_keyword_fallback_when_no_chunk_has_a_comparable_embedding(): void
    {
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');
        $svc = $this->service();
        $item = $svc->writeItem($this->owner->member, $kb, 'Runbook', 'Rotate the credentials every quarter');
        // Re-store the chunk with an embedding of a different dimension (as after switching the embedding model).
        DB::statement("UPDATE kb_chunks SET embedding = '[1,0,0]'::vector WHERE kb_item_id = ?", [$item->id]);

        $results = $svc->search($this->owner->member, $kb, 'credentials');
        $this->assertCount(1, $results);
        $this->assertSame('Runbook', $results[0]['title']);
        $this->assertStringContainsString('credentials', $results[0]['excerpt']);
    }

    public function test_write_requires_a_write_grant_and_is_audited(): void
    {
        $kb = $this->kb('Engineering');
        $reader = $this->agent('Reader');
        $writer = $this->agent('Writer');
        $this->grant($kb, $reader, 'read');
        $this->grant($kb, $writer, 'write');

        try {
            $this->service()->writeItem($reader->member, $kb, 'Nope', 'body');
            $this->fail('read grant must not write');
        } catch (AuthorizationException) {
        }
        $item = $this->service()->writeItem($writer->member, $kb, 'Note', 'first version');
        $this->assertSame('note', $item->kind);
        $this->assertSame('indexed', $item->index_status);
        $this->assertSame(1, KbChunk::where('kb_item_id', $item->id)->count());

        $updated = $this->service()->writeItem($writer->member, $kb, 'Note', 'second version about zebras', $item);
        $this->assertSame($item->id, $updated->id);
        $this->assertSame(1, KbChunk::where('kb_item_id', $item->id)->count(), 'old chunks replaced on edit');
        $this->assertStringContainsString('zebras', KbChunk::where('kb_item_id', $item->id)->value('content'));

        $this->assertTrue(AuditLog::where('action', 'kb.write')->exists());
        $this->assertTrue(AuditLog::where('action', 'kb.write_denied')->exists());
    }

    public function test_write_dispatches_an_index_job(): void
    {
        Queue::fake();
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');
        $item = $this->service()->writeItem($this->owner->member, $kb, 'Queued', 'body');
        Queue::assertPushed(IndexKbItem::class, fn ($job) => $job->item->id === $item->id);
        $this->assertSame('pending', $item->index_status);
    }

    public function test_read_item_checks_access_audits_and_labels_agent_content_untrusted(): void
    {
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');
        $item = $this->service()->writeItem($this->owner->member, $kb, 'Doc', 'hello');
        $agent = $this->agent('Reader');

        try {
            $this->service()->readItem($agent->member, $item);
            $this->fail('no grant');
        } catch (AuthorizationException) {
        }
        $this->grant($kb, $agent, 'read');
        $read = $this->service()->readItem($agent->member, $item);
        $this->assertTrue($read['untrusted']);
        $this->assertSame('hello', $read['body']);
        $this->assertFalse($this->service()->readItem($this->owner->member, $item)['untrusted']);
        $this->assertTrue(AuditLog::where('action', 'kb.read')->exists());
    }

    public function test_list_for_shows_agents_all_non_memory_kbs_and_their_own_memory_only(): void
    {
        $eng = $this->kb('Engineering');
        $this->kb('Finance');
        $a = $this->agent('Alpha');
        $b = $this->agent('Bravo');
        $this->grant($eng, $a, 'read');

        $list = collect($this->service()->listFor($a->member));
        $names = $list->pluck('name');
        $this->assertTrue($names->contains('Engineering') && $names->contains('Finance'));
        $this->assertTrue($names->contains('Alpha memory'));
        $this->assertFalse($names->contains('Bravo memory'));
        $this->assertSame('read', $list->firstWhere('name', 'Engineering')['access']);
        $this->assertNull($list->firstWhere('name', 'Finance')['access']);

        $sam = $this->human('Sam Rivera');
        $this->assertSame([], $this->service()->listFor($sam->member), 'members only see KBs they can access');
        // The owner sees everything including agent memory KBs.
        $this->assertTrue(collect($this->service()->listFor($this->owner->member))->pluck('name')->contains('Bravo memory'));
    }

    public function test_access_request_becomes_an_approval_and_a_grant(): void
    {
        $kb = $this->kb('Finance');
        $ledger = $this->agent('Ledger');

        $approval = $this->service()->requestAccess($ledger->member, $kb, 'read', 'to cost the VPS');
        $this->assertSame(Approval::KB_ACCESS, $approval->kind);
        $this->assertSame($this->owner->id, $approval->approver_user_id);
        $this->assertSame(['knowledge_base_id' => $kb->id, 'member_id' => $ledger->member_id, 'access' => 'read'], $approval->payload);
        $this->assertSame($approval->id, $this->service()->requestAccess($ledger->member, $kb, 'read', 'again')->id, 'no duplicate pending requests');
        $this->assertTrue(AuditLog::where('action', 'kb.access_requested')->exists());

        app(ApprovalService::class)->decide($approval, 'approve', $this->owner);
        $this->assertSame('read', Access::kbAccess($ledger->member, $kb));
        $this->assertTrue(AuditLog::where('action', 'kb.grant')->exists());

    }

    public function test_access_request_can_be_upgraded_and_only_the_owner_can_approve(): void
    {
        $kb = $this->kb('Finance');
        $ledger = $this->agent('Ledger');
        $approval = $this->service()->requestAccess($ledger->member, $kb, 'write', 'to file invoices');

        $member = $this->human('Sam Rivera');
        try {
            app(ApprovalService::class)->decide($approval, 'approve', $member);
            $this->fail('non-owner approved');
        } catch (AuthorizationException) {
        }
        $this->assertTrue($approval->fresh()->isPending());
        $this->assertNull(Access::kbAccess($ledger->member, $kb));

        app(ApprovalService::class)->decide($approval->fresh(), 'approve', $this->owner, ['access' => 'read']);
        $this->assertSame('read', Access::kbAccess($ledger->member, $kb), 'decision can lower the level');

        $again = $this->service()->requestAccess($ledger->member, $kb, 'write', 'now write please');
        app(ApprovalService::class)->decide($again, 'approve', $this->owner);
        $this->assertSame('write', Access::kbAccess($ledger->member, $kb));
        $this->assertSame(1, KbGrant::where('knowledge_base_id', $kb->id)->count());
    }

    public function test_memory_kb_is_created_with_each_agent_and_is_private(): void
    {
        $agent = $this->agent('Scout', Agent::NATIVE);
        $memory = $agent->memoryKb;
        $this->assertNotNull($memory);
        $this->assertSame('Scout memory', $memory->name);
        $this->assertSame($agent->id, $memory->memory_agent_id);
        $this->assertSame('write', Access::kbAccess($agent->member, $memory));
        $this->assertSame('read', Access::kbAccess($this->owner->member, $memory));
        $this->assertNull(Access::kbAccess($this->human('Sam Rivera')->member, $memory));

        $this->assertSame(1, \App\Models\KnowledgeBase::where('memory_agent_id', $agent->id)->count());
        \App\Services\Knowledge\MemoryKb::ensureFor($agent);
        $this->assertSame(1, \App\Models\KnowledgeBase::where('memory_agent_id', $agent->id)->count(), 'not duplicated');

        $this->expectException(AuthorizationException::class);
        $this->service()->requestAccess($this->agent('Other')->member, $memory, 'read', 'peek');
    }

    public function test_search_with_a_run_records_the_kb_source_step(): void
    {
        $kb = $this->kb('Finance');
        $agent = $this->agent('Ledger');
        $this->grant($kb, $agent, 'write');
        $this->service()->writeItem($agent->member, $kb, 'Invoices', 'inference invoices for november');
        $channel = $this->channel('product', [$agent->member]);
        $run = $this->makeRun($agent, $channel);

        $this->service()->search($agent->member, null, 'november invoices', 8, $run);
        $step = $run->steps()->get()->first(fn ($s) => isset($s->detail['kb_id']));
        $this->assertNotNull($step);
        $this->assertSame($kb->id, $step->detail['kb_id']);
    }

    public function test_embedder_fallback_is_deterministic(): void
    {
        $e = app(Embedder::class);
        $this->assertFalse($e->usingProvider());
        $this->assertSame($e->embedOne('hello world'), $e->embedOne('hello world'));
        $this->assertCount(256, $e->embedOne('hello world'));
        $this->assertEqualsWithDelta(1.0, array_sum(array_map(fn ($v) => $v * $v, $e->embedOne('hello world'))), 1e-6);
    }
}
