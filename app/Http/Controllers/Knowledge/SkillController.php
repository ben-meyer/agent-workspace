<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Services\Knowledge\SkillInstaller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Skills library: owner only. Skills are for external agents; native agents don't use them. */
class SkillController extends Controller
{
    public function __construct(protected SkillInstaller $skills) {}

    public function index(Request $request): Response
    {
        $this->owner($request);
        $externals = Agent::query()->where('type', Agent::EXTERNAL)->with('member', 'skillVersions')->get();

        return Inertia::render('skills/index', [
            'skills' => Skill::query()->with(['versions' => fn ($q) => $q->orderByDesc('id')])->orderBy('name')->get()
                ->map(fn (Skill $s) => [
                    'id' => $s->id,
                    'slug' => $s->slug,
                    'name' => $s->name,
                    'description' => $s->description,
                    'versions' => $s->versions->map(fn (SkillVersion $v) => $this->version($v, $externals))->values(),
                ])->values(),
            'agents' => $externals->map(fn (Agent $a) => ['id' => $a->id, 'member' => $a->member->toCard()])->values(),
            'limits' => [
                'max_files' => config('knowledge.skills.max_files'),
                'max_file_kb' => config('knowledge.skills.max_file_kb'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->owner($request);
        $maxKb = (int) config('knowledge.skills.max_file_kb', 512);
        $data = $request->validate([
            'skill_md' => ['nullable', 'string', 'max:300000'],
            'files' => ['sometimes', 'array', 'max:'.(config('knowledge.skills.max_files', 50) + 1)],
            'files.*' => ['file', 'max:'.$maxKb],
            'paths' => ['sometimes', 'array'],
            'paths.*' => ['nullable', 'string', 'max:300'],
            'pasted_files' => ['sometimes', 'array'],
            'pasted_files.*.path' => ['required_with:pasted_files', 'string', 'max:300'],
            'pasted_files.*.content' => ['present', 'nullable', 'string', 'max:500000'],
        ]);

        $skillMd = $data['skill_md'] ?? null;
        $files = [];
        /** @var list<UploadedFile> $uploads */
        $uploads = $request->file('files', []);
        foreach ($uploads as $i => $upload) {
            $path = trim(str_replace('\\', '/', (string) ($data['paths'][$i] ?? $upload->getClientOriginalName())), '/');
            $content = (string) file_get_contents($upload->getRealPath());
            if (! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
                throw ValidationException::withMessages(['files' => "{$path} isn't a text file. Skills can only contain text files."]);
            }
            // SKILL.md at the package root (or one folder deep, as zipped folders have) is the manifest.
            if (strcasecmp(basename($path), 'SKILL.md') === 0 && substr_count($path, '/') <= 1) {
                $skillMd = $skillMd ?: $content;

                continue;
            }
            $files[] = ['path' => $this->stripTopFolder($path, $data['paths'] ?? []), 'content' => $content];
        }
        foreach ($data['pasted_files'] ?? [] as $pasted) {
            $files[] = ['path' => $pasted['path'], 'content' => (string) ($pasted['content'] ?? '')];
        }
        if (! $skillMd) {
            throw ValidationException::withMessages(['skill_md' => 'Add a SKILL.md (paste it or upload it).']);
        }

        $version = $this->skills->addVersion($skillMd, $files, $request->user());

        return redirect("/skills/{$version->skill_id}/versions/{$version->id}");
    }

    public function show(Request $request, Skill $skill, SkillVersion $skillVersion): Response
    {
        $this->owner($request);
        abort_if($skillVersion->skill_id !== $skill->id, 404);
        $externals = Agent::query()->where('type', Agent::EXTERNAL)->with('member', 'skillVersions')->get();
        $skillVersion->load('skill', 'agents.member');

        return Inertia::render('skills/review', [
            'skill' => ['id' => $skill->id, 'slug' => $skill->slug, 'name' => $skill->name, 'description' => $skill->description],
            'version' => $this->version($skillVersion, $externals) + [
                'skill_md' => $skillVersion->skill_md,
                'files' => collect($skillVersion->files ?? [])->map(fn ($f) => [
                    'path' => $f['path'], 'content' => $f['content'], 'is_script' => (bool) ($f['is_script'] ?? SkillInstaller::isScriptPath($f['path'])),
                ])->values(),
                'approved_by' => $skillVersion->approved_by_user_id ? \App\Models\User::find($skillVersion->approved_by_user_id)?->name : null,
                'hash_ok' => SkillVersion::computeHash($skillVersion->skill_md, $skillVersion->files ?? []) === $skillVersion->hash,
            ],
            'siblings' => $skill->versions()->orderByDesc('id')->get(['id', 'version', 'status'])->values(),
            'agents' => $externals->map(fn (Agent $a) => [
                'id' => $a->id,
                'member' => $a->member->toCard(),
                'pinned_version_id' => $a->skillVersions->firstWhere('skill_id', $skill->id)?->id,
            ])->values(),
        ]);
    }

    public function approve(Request $request, Skill $skill, SkillVersion $skillVersion): RedirectResponse
    {
        $this->owner($request);
        abort_if($skillVersion->skill_id !== $skill->id, 404);
        $this->skills->approve($skillVersion, $request->user());

        return back();
    }

    public function reject(Request $request, Skill $skill, SkillVersion $skillVersion): RedirectResponse
    {
        $this->owner($request);
        abort_if($skillVersion->skill_id !== $skill->id, 404);
        $this->skills->reject($skillVersion, $request->user());

        return redirect('/skills');
    }

    public function attach(Request $request, SkillVersion $skillVersion): RedirectResponse
    {
        $this->owner($request);
        $data = $request->validate(['agent_id' => ['required', 'integer', 'exists:agents,id']]);
        $this->skills->attach($skillVersion, Agent::findOrFail($data['agent_id']), $request->user());

        return back();
    }

    public function detach(Request $request, SkillVersion $skillVersion, Agent $agent): RedirectResponse
    {
        $this->owner($request);
        $this->skills->detach($skillVersion, $agent, $request->user());

        return back();
    }

    protected function owner(Request $request): void
    {
        abort_unless($request->user()?->isOwner(), 403, 'Only the owner manages skills.');
    }

    /** When a whole folder was picked ("my-skill/scripts/run.sh"), drop the shared top folder. */
    protected function stripTopFolder(string $path, array $allPaths): string
    {
        $tops = collect($allPaths)->filter()->map(fn ($p) => explode('/', trim(str_replace('\\', '/', (string) $p), '/'))[0] ?? '')->unique();
        if ($tops->count() === 1 && str_contains($path, '/') && $tops->first() === explode('/', $path)[0]) {
            return substr($path, strlen($tops->first()) + 1);
        }

        return $path;
    }

    protected function version(SkillVersion $v, $externals): array
    {
        return [
            'id' => $v->id,
            'skill_id' => $v->skill_id,
            'version' => $v->version,
            'hash' => $v->hash,
            'status' => $v->status,
            'has_scripts' => (bool) $v->has_scripts,
            'files_count' => count($v->files ?? []),
            'approved_at' => $v->approved_at?->toIso8601String(),
            'created_at' => $v->created_at?->toIso8601String(),
            'attached' => $externals->filter(fn (Agent $a) => $a->skillVersions->contains('id', $v->id))
                ->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->member->name])->values(),
        ];
    }
}
