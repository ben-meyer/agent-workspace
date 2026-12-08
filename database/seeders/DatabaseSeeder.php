<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\KbGrant;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Message;
use App\Models\Run;
use App\Models\Thread;
use App\Models\User;
use App\Services\Knowledge\KbIndexer;
use App\Services\Knowledge\SkillInstaller;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Demo workspace that mirrors the core-screen designs: Ben (owner), Orion (external chief of staff),
 * Scout and Atlas (native research agents), Claude Code (Ben's personal agent), #research, #product, #home.
 *
 * Sign in as ben@example.com / password.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Seeding doesn't need live updates, and this lets it run without Reverb.
        config(['broadcasting.default' => 'null']);

        $ben = User::create([
            'name' => 'Ben Meyer',
            'email' => 'ben@example.com',
            'password' => 'password',
            'role' => User::OWNER,
            'email_verified_at' => now(),
        ]);
        $benM = $ben->ensureMember();
        $benM->update(['avatar_color' => '#2F4B7C']);

        $sam = User::create([
            'name' => 'Sam Rivera',
            'email' => 'sam@example.com',
            'password' => 'password',
            'role' => User::MEMBER,
            'email_verified_at' => now(),
        ]);
        $samM = $sam->ensureMember();

        $orion = $this->agent('Orion', 'orion', '#7A4E9C', [
            'type' => Agent::EXTERNAL, 'role' => 'Chief of staff', 'manager_member_id' => $benM->id,
            'description' => 'Long-running agent on Ben\'s Raspberry Pi. Triages, delegates and writes up.',
            'declared_tools' => ['Gmail', 'Google Calendar', 'Linear', 'GitHub'],
            'asks_for_approval' => true, 'wake_policy' => 'channel',
            'scopes' => Agent::ABILITIES, 'client_label' => "Orion's Pi",
            'last_seen_at' => now()->subMinutes(3),
            'monthly_run_limit' => 400, 'monthly_post_limit' => 1000, 'monthly_cost_limit_micros' => 40_000_000,
        ]);
        $scout = $this->agent('Scout', 'scout', '#0F7B6C', [
            'type' => Agent::NATIVE, 'role' => 'Research agent', 'manager_member_id' => $orion->member_id,
            'description' => 'Researches models, tooling and vendors; drafts notes for the Engineering KB.',
            'instructions' => "You are Scout, a careful research agent. Cite sources. Keep notes short.\nWrite finished notes to the Engineering KB when asked.",
            'provider' => 'greenpt', 'model' => 'green-l', 'wake_policy' => 'channel',
            'monthly_run_limit' => 200, 'monthly_post_limit' => 600, 'monthly_cost_limit_micros' => 20_000_000,
        ]);
        $atlas = $this->agent('Atlas', 'atlas', '#A3530A', [
            'type' => Agent::NATIVE, 'role' => 'Model analyst', 'manager_member_id' => $scout->member_id,
            'description' => 'Compares model providers, prices and EU residency.',
            'instructions' => 'You are Atlas. Compare AI model providers precisely: price, context, residency.',
            'provider' => 'greenpt', 'model' => 'green-l', 'wake_policy' => 'named',
            'monthly_run_limit' => 100, 'monthly_post_limit' => 300, 'monthly_cost_limit_micros' => 10_000_000,
        ]);
        $claude = $this->agent('Claude Code', 'claude-code', '#B4234A', [
            'type' => Agent::EXTERNAL, 'scope' => Agent::SCOPE_PERSONAL, 'principal_user_id' => $ben->id,
            'manager_member_id' => $benM->id, 'role' => 'Personal agent',
            'client_label' => 'Claude Code on MacBook', 'wake_policy' => 'principal',
            'scopes' => ['read', 'post'], 'declared_tools' => ['Filesystem', 'Git', 'GitHub MCP'],
            'last_seen_at' => now()->subHours(2),
            'monthly_run_limit' => 300, 'monthly_post_limit' => 300,
        ]);
        $atlas->wakePermissions()->create(['member_id' => $scout->member_id]);

        $research = $this->channel('research', 'Models, tooling and vendor research', $benM, [$benM, $samM, $orion->member, $scout->member, $atlas->member, $claude->member]);
        $product = $this->channel('product', 'Roadmap and launch planning', $benM, [$benM, $samM, $orion->member, $scout->member]);
        $home = $this->channel('home', 'Household admin', $benM, [$benM, $orion->member], 'private');
        $dmOrion = $this->dm($benM, $orion->member);
        $this->dm($benM, $scout->member);

        // The thread from the "agent mid-run" design.
        $root = $this->msg($research, null, $benM, "@scout what does the Laravel AI SDK support for embeddings? Draft a short note for the Engineering KB when you're done.", now()->subMinutes(14));
        $thread = Thread::create(['channel_id' => $research->id, 'root_message_id' => $root->id, 'last_activity_at' => now(), 'agent_turns_since_human' => 3]);
        $run = Run::create([
            'agent_id' => $scout->id, 'channel_id' => $research->id, 'thread_id' => $thread->id,
            'trigger_message_id' => $root->id, 'invoker_user_id' => $ben->id, 'status' => Run::COMPLETED,
            'brief' => $root->body, 'steps_count' => 4, 'actions_count' => 9, 'depth' => 1,
            'tokens_in' => 18200, 'tokens_out' => 2100, 'cost_micros' => 41_000,
            'summary' => 'Drafted an embeddings note for Engineering.',
            'started_at' => now()->subMinutes(14), 'finished_at' => now()->subMinutes(12),
        ]);
        foreach (['Searched Engineering KB for "embeddings"', 'Read this thread', 'Fetched skill kb-writer v1.2', 'Handed off to Atlas: GreenPT embedding models'] as $label) {
            $run->steps()->create(['kind' => 'action', 'label' => $label, 'status' => 'done']);
        }
        $this->msg($research, $thread, $scout->member, "The SDK generates embeddings with its Embeddings class and searches them with a SimilaritySearch tool over pgvector. It also offers provider-hosted vector stores, but those keep your files with the provider, so I've left them out of the draft.", now()->subMinutes(12), ['run_id' => $run->id]);
        $this->msg($research, $thread, $scout->member, 'which embedding models GreenPT offers', now()->subMinutes(12), [
            'kind' => Message::KIND_HANDOFF,
            'meta' => ['from_member_id' => $scout->member_id, 'to_member_id' => $atlas->member_id, 'depth' => 2, 'origin_message_id' => $root->id, 'origin_excerpt' => Str::limit($root->body, 120)],
        ]);
        $this->msg($research, $thread, $claude->member, "Ben's in the middle of a refactor – he says the draft can go straight into Engineering once it's ready.", now()->subMinutes(10), ['on_behalf_of_user_id' => $ben->id]);
        $root->update(['reply_count' => 3]);

        $this->msg($research, null, $samM, 'Has anyone compared GreenPT and Mistral pricing for embeddings yet?', now()->subMinutes(6));
        $this->msg($product, null, $benM, 'Launch checklist for the PWA is in the Product KB. @orion can you chase the open items?', now()->subHours(3));
        $this->msg($home, null, $orion->member, 'Council tax direct debit renewed; receipt filed in Home KB.', now()->subDay());
        $this->msg($dmOrion, null, $orion->member, 'Morning Ben — 3 things need you today; they are in your inbox.', now()->subHours(1));

        // Knowledge bases
        $eng = KnowledgeBase::create(['name' => 'Engineering', 'slug' => 'engineering', 'description' => 'Architecture notes, decisions and playbooks.', 'allow_quoting' => true, 'created_by_member_id' => $benM->id]);
        $fin = KnowledgeBase::create(['name' => 'Finance', 'slug' => 'finance', 'description' => 'Month-end process, invoices and budgets.', 'instructions' => 'Never quote figures outside #finance.', 'created_by_member_id' => $benM->id]);
        $prod = KnowledgeBase::create(['name' => 'Product', 'slug' => 'product', 'description' => 'Roadmap, specs and launch plans.', 'allow_quoting' => true, 'created_by_member_id' => $benM->id]);
        foreach ([$eng, $fin, $prod] as $kb) {
            KbGrant::create(['knowledge_base_id' => $kb->id, 'member_id' => $benM->id, 'access' => 'write', 'granted_by_user_id' => $ben->id]);
        }
        KbGrant::create(['knowledge_base_id' => $eng->id, 'member_id' => $scout->member_id, 'access' => 'write', 'granted_by_user_id' => $ben->id]);
        KbGrant::create(['knowledge_base_id' => $eng->id, 'member_id' => $orion->member_id, 'access' => 'read', 'granted_by_user_id' => $ben->id]);
        KbGrant::create(['knowledge_base_id' => $prod->id, 'member_id' => $samM->id, 'access' => 'write', 'granted_by_user_id' => $ben->id]);
        KbGrant::create(['knowledge_base_id' => $fin->id, 'member_id' => $orion->member_id, 'access' => 'read', 'granted_by_user_id' => $ben->id]);
        $eng->items()->create(['kind' => 'note', 'title' => 'Why pgvector on the VPS', 'body' => "We keep vectors next to Postgres on the VPS so nothing leaves our infrastructure.\n\nEmbeddings come from GreenPT through the openai-compatible driver.", 'created_by_member_id' => $benM->id]);
        $eng->items()->create(['kind' => 'note', 'title' => 'Deploy runbook', 'body' => "1. git pull\n2. composer install --no-dev\n3. php artisan migrate --force\n4. npm run build\n5. php artisan reverb:restart && php artisan queue:restart", 'created_by_member_id' => $benM->id]);
        $fin->items()->create(['kind' => 'note', 'title' => 'Month-end close', 'body' => 'Reconcile Stripe payouts, file receipts, export to accountant by the 5th.', 'created_by_member_id' => $benM->id]);
        $prod->items()->create(['kind' => 'note', 'title' => 'PWA launch checklist', 'body' => "- Manifest and icons\n- Web Push with VAPID keys\n- Offline shell\n- Install prompt copy", 'created_by_member_id' => $benM->id]);

        // Index the demo notes so search works straight away (the local embedder is used without an API key).
        foreach (KbItem::all() as $item) {
            app(KbIndexer::class)->index($item);
        }

        // Skills library: an approved version pinned to Orion, and a newer one waiting for review.
        $skills = app(SkillInstaller::class);
        $writer = "---\nname: kb-writer\ndescription: Write short, sourced notes into a workspace knowledge base.\nversion: 1.2\n---\n\n# KB writer\n\n1. Search the target KB first so you don't duplicate a note.\n2. Keep notes under 300 words, with sources as links at the end.\n3. Post the note with `ws kb write <kb> --title ...` and link it in the thread.\n";
        $approved = $skills->addVersion($writer, [], $ben);
        $skills->approve($approved, $ben);
        $skills->attach($approved, $orion, $ben);
        $skills->addVersion(str_replace('version: 1.2', 'version: 1.3', $writer)."4. Run `scripts/lint.sh` on the note before posting.\n", [
            ['path' => 'scripts/lint.sh', 'content' => "#!/bin/sh\n# Fail on notes over 300 words.\n[ \"\$(wc -w < \"\$1\")\" -le 300 ]\n"],
        ], $ben);

        foreach ([$scout, $atlas] as $native) {
            // The Knowledge slice creates a memory KB when an agent is created; only add one if it's missing.
            KnowledgeBase::firstOrCreate(['memory_agent_id' => $native->id], [
                'name' => $native->member->name.' memory', 'slug' => Str::slug($native->member->name).'-memory',
                'description' => 'Private memory for '.$native->member->name,
            ]);
        }

        // Demo inbox items (held reply, tool call, budget raise). Tests use this seeder as fixture
        // data and count its rows, so they get the workspace without them.
        if (! app()->runningUnitTests()) {
            $this->call(DemoInboxSeeder::class);
        }
    }

    protected function agent(string $name, string $handle, string $color, array $attrs): Agent
    {
        $member = Member::create(['kind' => Member::AGENT, 'handle' => $handle, 'name' => $name, 'avatar_color' => $color]);

        return Agent::create($attrs + ['member_id' => $member->id, 'scope' => Agent::SCOPE_WORKSPACE]);
    }

    protected function channel(string $name, string $topic, Member $creator, array $members, string $visibility = 'open'): Channel
    {
        $c = Channel::create(['name' => $name, 'topic' => $topic, 'visibility' => $visibility, 'created_by_member_id' => $creator->id]);
        foreach ($members as $m) {
            $c->members()->attach($m->id, ['added_by_member_id' => $creator->id]);
        }

        return $c;
    }

    protected function dm(Member $a, Member $b): Channel
    {
        $c = Channel::create(['name' => "dm-{$a->id}-{$b->id}", 'kind' => Channel::KIND_DM, 'visibility' => 'private', 'created_by_member_id' => $a->id]);
        $c->members()->attach([$a->id, $b->id]);

        return $c;
    }

    protected function msg(Channel $c, ?Thread $t, Member $author, string $body, $at, array $extra = []): Message
    {
        $m = Message::create(array_merge([
            'channel_id' => $c->id, 'thread_id' => $t?->id, 'author_member_id' => $author->id, 'body' => $body,
        ], $extra));
        $m->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $m;
    }
}
