<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Knowledge\Concerns\ResolvesKbAccess;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\KbGrant;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Thread;
use App\Models\User;
use App\Services\Governance\Audit;
use App\Services\Knowledge\KbAccess;
use App\Services\Knowledge\KbPresenter;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class KnowledgeBaseController extends Controller
{
    use ResolvesKbAccess;

    public function __construct(protected KnowledgeService $knowledge) {}

    public function index(Request $request): Response
    {
        $me = $this->me($request);
        $isOwner = $request->user()->isOwner();
        $query = trim((string) $request->query('q', ''));

        $pending = $isOwner ? $this->pendingRequests() : collect();
        $all = KnowledgeBase::query()->withCount('items')->orderBy('name')->get()
            ->map(fn (KnowledgeBase $kb) => [$kb, KbAccess::effective($me, $kb)])
            ->filter(fn ($pair) => $pair[1] !== null);

        $card = fn ($pair) => KbPresenter::kb($pair[0], $pair[1]) + [
            'pending_requests' => $pending->filter(fn (Approval $a) => ($a->payload['knowledge_base_id'] ?? null) === $pair[0]->id)->count(),
        ];

        return Inertia::render('knowledge/index', [
            'knowledge_bases' => $all->reject(fn ($p) => $p[0]->isMemory())->map($card)->values(),
            'memory_bases' => $all->filter(fn ($p) => $p[0]->isMemory())->map($card)->values(),
            'can_create' => ! $request->user()->isGuest(),
            'is_owner' => $isOwner,
            'query' => $query,
            'results' => $query !== '' ? $this->knowledge->search($me, null, $query, 12) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $me = $this->me($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'allow_quoting' => ['sometimes', 'boolean'],
        ]);
        $isOwner = $request->user()->isOwner();
        $base = Str::slug($data['name']) ?: 'knowledge-base';
        $slug = $base;
        for ($i = 2; KnowledgeBase::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }
        $kb = KnowledgeBase::create([
            'name' => $data['name'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'instructions' => $data['instructions'] ?? null,
            // Only the owner decides whether agents may quote a KB in channels.
            'allow_quoting' => $isOwner && ($data['allow_quoting'] ?? false),
            'created_by_member_id' => $me->id,
        ]);
        // The creator has read + write by default.
        KbGrant::create(['knowledge_base_id' => $kb->id, 'member_id' => $me->id, 'access' => 'write', 'granted_by_user_id' => $request->user()->id]);
        Audit::record('kb.created', ['actor' => $request->user(), 'subject' => $kb, 'inputs' => ['name' => $kb->name]]);

        return redirect("/knowledge/{$kb->slug}");
    }

    public function show(Request $request, KnowledgeBase $kb, ?KbItem $kbItem = null): Response
    {
        $access = $this->kbAccessOrFail($request, $kb);
        $me = $this->me($request);
        $user = $request->user();
        $isOwner = $user->isOwner();
        abort_if($kbItem && $kbItem->knowledge_base_id !== $kb->id, 404);

        if ($kbItem) {
            $this->knowledge->readItem($me, $kbItem); // opening an item is a KB read: checked and audited
        }
        $kb->loadCount('items');
        $query = trim((string) $request->query('q', ''));
        $props = [
            'kb' => KbPresenter::kb($kb, $access),
            'items' => $kb->items()->with('creator', 'updater')->orderByDesc('updated_at')->orderByDesc('id')->get()
                ->map(fn (KbItem $i) => KbPresenter::item($i))->values(),
            'item' => $kbItem ? KbPresenter::item($kbItem, true) : null,
            'query' => $query,
            'results' => $query !== '' ? $this->knowledge->search($me, $kb, $query, 12) : [],
            'is_owner' => $isOwner,
            'can_write' => $access === 'write' && ! $kb->isMemory(),
            'threads' => $access === 'write' && ! $kb->isMemory() ? $this->recentThreads($me) : [],
            'grants' => [],
            'candidates' => [],
            'requests' => [],
        ];

        if ($isOwner && ! $kb->isMemory()) {
            $grants = $kb->grants()->with('member.user', 'member.agent')->get();
            $props['grants'] = $grants->map(fn (KbGrant $g) => [
                'id' => $g->id,
                'member' => $g->member->toCard(),
                'role' => $g->member->isAgent() ? 'agent' : ($g->member->user?->role ?? 'member'),
                'access' => $g->access,
                'is_creator' => $g->member_id === $kb->created_by_member_id,
            ])->sortBy(fn ($g) => ($g['member']['kind'] === 'agent' ? '1' : '0').$g['member']['name'])->values()->all();
            $granted = $grants->pluck('member_id')->all();
            $humans = User::query()->whereNotNull('member_id')->whereNull('removed_at')->where('role', '!=', User::GUEST)->with('member')->get()
                ->pluck('member')->filter();
            $agents = Agent::query()->with('member')->get()->pluck('member')->filter();
            $props['candidates'] = $humans->concat($agents)->reject(fn (Member $m) => in_array($m->id, $granted, true))
                ->map(fn (Member $m) => $m->toCard())->values()->all();
            $props['requests'] = $this->pendingRequests()
                ->filter(fn (Approval $a) => ($a->payload['knowledge_base_id'] ?? null) === $kb->id)
                ->map(fn (Approval $a) => [
                    'id' => $a->id,
                    'member' => Member::find($a->payload['member_id'] ?? 0)?->toCard(),
                    'access' => $a->payload['access'] ?? 'read',
                    'reason' => $a->reason,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->filter(fn ($r) => $r['member'])->values()->all();
        }

        return Inertia::render('knowledge/show', $props);
    }

    public function showItem(Request $request, KnowledgeBase $kb, KbItem $kbItem): Response
    {
        return $this->show($request, $kb, $kbItem);
    }

    public function update(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->kbAccessOrFail($request, $kb, 'write');
        abort_if($kb->isMemory(), 403, 'Agent memory is read-only for people.');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'allow_quoting' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('allow_quoting', $data)) {
            abort_unless($request->user()->isOwner(), 403, 'Only the owner decides whether agents may quote a KB in channels.');
        }
        $kb->update($data);
        Audit::record('kb.updated', ['actor' => $request->user(), 'subject' => $kb, 'inputs' => array_keys($data)]);

        return back();
    }

    public function destroy(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->ownerOrFail($request);
        abort_if($kb->isMemory(), 403, 'Agent memory goes away with its agent.');
        Audit::record('kb.deleted', ['actor' => $request->user(), 'subject' => $kb, 'inputs' => ['name' => $kb->name]]);
        $kb->delete();

        return redirect('/knowledge');
    }

    /** @return \Illuminate\Support\Collection<int, Approval> */
    protected function pendingRequests()
    {
        return Approval::query()->where('kind', Approval::KB_ACCESS)->where('status', Approval::PENDING)->orderBy('id')->get();
    }

    /** Threads the person can save: recent ones in their channels. */
    protected function recentThreads(Member $me): array
    {
        return Thread::query()->with('channel', 'rootMessage')
            ->whereHas('channel.members', fn ($q) => $q->where('members.id', $me->id))
            ->orderByDesc('last_activity_at')->limit(25)->get()
            ->map(fn (Thread $t) => [
                'id' => $t->id,
                'label' => ($t->channel->isDm() ? 'Direct message' : '#'.$t->channel->name).': '
                    .Str::limit(trim(preg_replace('/\s+/', ' ', (string) ($t->rootMessage?->body ?? 'Thread '.$t->id))), 70),
            ])->values()->all();
    }
}
