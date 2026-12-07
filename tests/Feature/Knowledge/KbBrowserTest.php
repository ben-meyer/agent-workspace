<?php

namespace Tests\Feature\Knowledge;

use App\Models\Approval;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Services\Governance\Access;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class KbBrowserTest extends KnowledgeTestCase
{
    public function test_members_only_see_accessible_kbs_and_owner_sees_all_including_agent_memory(): void
    {
        $eng = $this->kb('Engineering');
        $this->kb('Finance');
        $scout = $this->agent('Scout');
        $sam = $this->human('Sam Rivera');
        $this->grant($eng, $sam, 'read');

        $this->actingAs($sam)->get('/knowledge')->assertOk()->assertInertia(fn ($p) => $p->component('knowledge/index')
            ->has('knowledge_bases', 1)->where('knowledge_bases.0.name', 'Engineering')->has('memory_bases', 0));
        $this->actingAs($sam)->get('/knowledge/finance')->assertNotFound();

        $this->actingAs($this->owner)->get('/knowledge')->assertInertia(fn ($p) => $p->has('knowledge_bases', 2)->has('memory_bases', 1)
            ->where('memory_bases.0.name', 'Scout memory')->where('memory_bases.0.is_memory', true));
        $this->actingAs($this->owner)->get("/knowledge/{$scout->memoryKb->slug}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('kb.access', 'read')->where('can_write', false));

        $guest = $this->human('Gus Guest', User::GUEST);
        $this->actingAs($guest)->get('/knowledge')->assertForbidden();
    }

    public function test_creating_a_kb_gives_the_creator_write_and_only_the_owner_sets_quoting(): void
    {
        $sam = $this->human('Sam Rivera');
        $this->actingAs($sam)->post('/knowledge', ['name' => 'Product notes', 'description' => 'd', 'allow_quoting' => true])
            ->assertRedirect('/knowledge/product-notes');
        $kb = KnowledgeBase::where('slug', 'product-notes')->firstOrFail();
        $this->assertSame('write', Access::kbAccess($sam->member, $kb));
        $this->assertFalse($kb->allow_quoting, 'members cannot enable quoting');

        $this->actingAs($sam)->patch("/knowledge/{$kb->slug}", ['allow_quoting' => true])->assertForbidden();
        $this->actingAs($this->owner)->patch("/knowledge/{$kb->slug}", ['allow_quoting' => true])->assertRedirect();
        $this->assertTrue($kb->fresh()->allow_quoting);

        $guest = $this->human('Gus Guest', User::GUEST);
        $this->actingAs($guest)->post('/knowledge', ['name' => 'Nope'])->assertForbidden();
    }

    public function test_notes_can_be_added_edited_renamed_and_deleted_with_write_access(): void
    {
        $kb = $this->kb('Engineering');
        $sam = $this->human('Sam Rivera');
        $reader = $this->human('Rita Reader');
        $this->grant($kb, $sam, 'write');
        $this->grant($kb, $reader, 'read');

        $this->actingAs($reader)->post("/knowledge/{$kb->slug}/items", ['title' => 'X', 'body' => 'y'])->assertForbidden();
        $this->actingAs($sam)->post("/knowledge/{$kb->slug}/items", ['title' => 'Architecture', 'body' => 'Postgres plus pgvector'])->assertRedirect();
        $item = KbItem::firstOrFail();
        $this->assertSame('indexed', $item->index_status);

        $this->actingAs($sam)->patch("/knowledge/{$kb->slug}/items/{$item->id}", ['title' => 'Architecture v2', 'body' => 'Now with Reverb'])->assertRedirect();
        $this->assertSame('Architecture v2', $item->fresh()->title);
        $this->assertSame('Now with Reverb', $item->fresh()->body);
        $this->assertStringContainsString('Reverb', $item->chunks()->first()->content);

        $this->actingAs($reader)->get("/knowledge/{$kb->slug}/items/{$item->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('item.title', 'Architecture v2')->where('can_write', false));
        $this->assertTrue(AuditLog::where('action', 'kb.read')->exists());

        $this->actingAs($reader)->delete("/knowledge/{$kb->slug}/items/{$item->id}")->assertForbidden();
        $this->actingAs($sam)->delete("/knowledge/{$kb->slug}/items/{$item->id}")->assertRedirect("/knowledge/{$kb->slug}");
        $this->assertSame(0, KbItem::count());
        $this->assertSame(0, \App\Models\KbChunk::count());
    }

    public function test_search_box_uses_the_service_as_the_current_human(): void
    {
        $eng = $this->kb('Engineering');
        $fin = $this->kb('Finance');
        $sam = $this->human('Sam Rivera');
        $this->grant($eng, $sam, 'write');
        $this->grant($fin, $this->owner, 'write');
        app(KnowledgeService::class)->writeItem($sam->member, $eng, 'Vectors', 'cosine similarity in pgvector');
        app(KnowledgeService::class)->writeItem($this->owner->member, $fin, 'Budget', 'pgvector hosting costs');

        $this->actingAs($sam)->get('/knowledge/engineering?q=pgvector')->assertInertia(fn ($p) => $p->has('results', 1)->where('results.0.title', 'Vectors'));
        $this->actingAs($sam)->get('/knowledge?q=pgvector')->assertInertia(fn ($p) => $p->has('results', 1));
        $this->actingAs($this->owner)->get('/knowledge?q=pgvector')->assertInertia(fn ($p) => $p->has('results', 2));
    }

    public function test_file_upload_extracts_text_stores_on_disk_and_sets_index_status(): void
    {
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');

        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/items/upload", ['files' => [
            UploadedFile::fake()->createWithContent('notes.md', "# Title\n\nThe zebra crossing is on Main Street."),
            UploadedFile::fake()->createWithContent('page.html', '<html><head><style>p{}</style></head><body><h1>Hello</h1><p>Quokka &amp; friends</p><script>x()</script></body></html>'),
            UploadedFile::fake()->createWithContent('data.csv', "name,score\nalice,10\n"),
            UploadedFile::fake()->createWithContent('data.json', '{"city":"Lisbon"}'),
            UploadedFile::fake()->create('scan.pdf', 5, 'application/pdf'),
        ]])->assertRedirect("/knowledge/{$kb->slug}");

        $this->assertSame(5, KbItem::count());
        $md = KbItem::where('title', 'notes.md')->firstOrFail();
        $this->assertSame('file', $md->kind);
        $this->assertSame('indexed', $md->index_status);
        $this->assertNotNull($md->indexed_at);
        $this->assertStringContainsString('zebra', $md->body);
        Storage::disk('local')->assertExists($md->file_path);
        $this->assertStringStartsWith("kb/{$kb->id}/", $md->file_path);

        $html = KbItem::where('title', 'page.html')->firstOrFail();
        $this->assertStringContainsString('Quokka & friends', $html->body);
        $this->assertStringNotContainsString('<p>', $html->body);
        $this->assertStringNotContainsString('x()', $html->body);
        $this->assertStringContainsString('Lisbon', KbItem::where('title', 'data.json')->value('body'));

        // A PDF with no extractable text (or no extractor) is stored but not searchable.
        $pdf = KbItem::where('title', 'scan.pdf')->firstOrFail();
        $this->assertSame('not_searchable', $pdf->index_status);
        Storage::disk('local')->assertExists($pdf->file_path);
        $this->assertSame(0, $pdf->chunks()->count());

        $this->actingAs($this->owner)->get("/knowledge/{$kb->slug}/items/{$md->id}/download")->assertOk();
    }

    public function test_upload_validates_type_and_size(): void
    {
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');
        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/items/upload", ['files' => [UploadedFile::fake()->create('virus.exe', 10)]])
            ->assertSessionHasErrors('files.0');
        config(['knowledge.uploads.max_kb' => 1]);
        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/items/upload", ['files' => [UploadedFile::fake()->create('big.txt', 50)]])
            ->assertSessionHasErrors('files.0');
        $this->assertSame(0, KbItem::count());
    }

    public function test_save_thread_to_kb_creates_a_thread_item_with_the_transcript(): void
    {
        $kb = $this->kb('Engineering');
        $this->grant($kb, $this->owner, 'write');
        $scout = $this->agent('Scout');
        $channel = $this->channel('research', [$this->owner, $scout]);
        $root = Message::create(['channel_id' => $channel->id, 'author_member_id' => $this->owner->member_id, 'body' => 'What embeddings does GreenPT offer?']);
        $thread = Thread::create(['channel_id' => $channel->id, 'root_message_id' => $root->id, 'last_activity_at' => now()]);
        Message::create(['channel_id' => $channel->id, 'thread_id' => $thread->id, 'author_member_id' => $scout->member_id, 'body' => 'It offers green-embedding at 1024 dimensions.']);
        Message::create(['channel_id' => $channel->id, 'thread_id' => $thread->id, 'author_member_id' => $scout->member_id, 'body' => 'held draft', 'status' => Message::STATUS_HELD]);

        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/items/from-thread", ['thread_id' => $thread->id])->assertRedirect();
        $item = KbItem::firstOrFail();
        $this->assertSame('thread', $item->kind);
        $this->assertSame($thread->id, $item->source_thread_id);
        $this->assertStringContainsString('#research: What embeddings', $item->title);
        $this->assertStringContainsString('Ben Meyer', $item->body);
        $this->assertStringContainsString('green-embedding', $item->body);
        $this->assertStringNotContainsString('held draft', $item->body);
        $this->assertSame('indexed', $item->index_status);

        // Cannot save a thread from a private channel the person is not in.
        $private = Channel::create(['name' => 'secret', 'visibility' => 'private']);
        $private->members()->attach($scout->member_id);
        $pm = Message::create(['channel_id' => $private->id, 'author_member_id' => $scout->member_id, 'body' => 'hush']);
        $pt = Thread::create(['channel_id' => $private->id, 'root_message_id' => $pm->id]);
        $sam = $this->human('Sam Rivera');
        $this->grant($kb, $sam, 'write');
        $this->actingAs($sam)->post("/knowledge/{$kb->slug}/items/from-thread", ['thread_id' => $pt->id])->assertForbidden();
    }

    public function test_owner_manages_grants_and_decides_access_requests_from_the_access_tab(): void
    {
        $kb = $this->kb('Finance');
        $sam = $this->human('Sam Rivera');
        $ledger = $this->agent('Ledger');
        $this->grant($kb, $this->owner, 'write');

        $this->actingAs($sam)->post("/knowledge/{$kb->slug}/grants", ['member_id' => $sam->member_id, 'access' => 'write'])->assertForbidden();

        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/grants", ['member_id' => $sam->member_id, 'access' => 'read'])->assertRedirect();
        $this->assertSame('read', Access::kbAccess($sam->member, $kb));
        $this->actingAs($this->owner)->patch("/knowledge/{$kb->slug}/grants/{$sam->member_id}", ['access' => 'write'])->assertRedirect();
        $this->assertSame('write', Access::kbAccess($sam->member, $kb));

        $approval = app(KnowledgeService::class)->requestAccess($ledger->member, $kb, 'read', 'to cost the VPS');
        $this->actingAs($this->owner)->get("/knowledge/{$kb->slug}")->assertInertia(fn ($p) => $p
            ->has('grants', 2)->has('requests', 1)->where('requests.0.member.name', 'Ledger')
            ->where('candidates', fn ($c) => collect($c)->pluck('name')->contains('Ledger')));
        $this->actingAs($sam)->get("/knowledge/{$kb->slug}")->assertInertia(fn ($p) => $p->has('grants', 0)->has('requests', 0));

        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/requests/{$approval->id}/decide", ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('read', Access::kbAccess($ledger->member, $kb));
        $this->assertSame(Approval::APPROVED, $approval->fresh()->status);

        $this->actingAs($this->owner)->delete("/knowledge/{$kb->slug}/grants/{$ledger->member_id}")->assertRedirect();
        $this->assertNull(Access::kbAccess($ledger->member, $kb));
        $this->assertSame(1, AuditLog::where('action', 'kb.revoke')->count());

        // Memory KBs and guests can't be granted.
        $mem = $ledger->memoryKb;
        $this->actingAs($this->owner)->post("/knowledge/{$mem->slug}/grants", ['member_id' => $sam->member_id, 'access' => 'read'])->assertForbidden();
        $guest = $this->human('Gus Guest', User::GUEST);
        $this->actingAs($this->owner)->post("/knowledge/{$kb->slug}/grants", ['member_id' => $guest->member_id, 'access' => 'read'])->assertSessionHasErrors('member_id');
    }

    public function test_reader_cannot_see_kb_without_grant_via_item_urls(): void
    {
        $kb = $this->kb('Finance');
        $this->grant($kb, $this->owner, 'write');
        $item = app(KnowledgeService::class)->writeItem($this->owner->member, $kb, 'Secret', 'x');
        $sam = $this->human('Sam Rivera');
        $this->actingAs($sam)->get("/knowledge/{$kb->slug}/items/{$item->id}")->assertNotFound();
        $this->actingAs($sam)->get("/knowledge/{$kb->slug}/items/{$item->id}/download")->assertNotFound();
        $this->assertSame(0, KbGrant::where('member_id', $sam->member_id)->count());
    }
}
