<?php

namespace App\Services\Knowledge;

use App\Models\Agent;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Models\User;
use App\Services\Governance\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Skill packages: parse SKILL.md front matter, hash, flag scripts, owner approval, pin to external agents.
 * New versions are always new rows that need approval; nothing updates automatically.
 */
class SkillInstaller
{
    /**
     * @param  list<array{path:string, content:string}>  $files  extra files (not SKILL.md)
     */
    public function addVersion(string $skillMd, array $files, User $by): SkillVersion
    {
        $skillMd = $this->normalise($skillMd);
        if (trim($skillMd) === '') {
            throw ValidationException::withMessages(['skill_md' => 'SKILL.md is empty.']);
        }
        $meta = self::parseFrontMatter($skillMd);
        $name = trim((string) ($meta['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['skill_md' => 'SKILL.md needs a front matter block with a name (--- name: … ---).']);
        }
        $slug = Str::slug($name);
        if ($slug === '') {
            throw ValidationException::withMessages(['skill_md' => 'The skill name needs letters or numbers.']);
        }

        $files = $this->normaliseFiles($files);
        $hash = SkillVersion::computeHash($skillMd, $files);
        $hasScripts = collect($files)->contains(fn ($f) => $f['is_script']) || self::looksLikeScript($skillMd);

        return DB::transaction(function () use ($meta, $name, $slug, $skillMd, $files, $hash, $hasScripts, $by) {
            $skill = Skill::query()->where('slug', $slug)->first()
                ?? Skill::create([
                    'name' => $name, 'slug' => $slug, 'description' => $meta['description'] ?? null,
                    'created_by_user_id' => $by->id,
                ]);

            if ($same = $skill->versions()->where('hash', $hash)->first()) {
                return $same; // identical package already in the library
            }

            $version = trim((string) ($meta['version'] ?? ''));
            if ($version === '') {
                $version = ($skill->versions()->count() + 1).'.0';
            }
            if ($skill->versions()->where('version', $version)->exists()) {
                throw ValidationException::withMessages([
                    'skill_md' => "Version {$version} of {$skill->name} already exists with different content. Change the version in the SKILL.md front matter.",
                ]);
            }

            $created = $skill->versions()->create([
                'version' => Str::limit($version, 32, ''),
                'hash' => $hash,
                'skill_md' => $skillMd,
                'files' => $files,
                'has_scripts' => $hasScripts,
                'status' => 'pending',
            ]);
            Audit::record('skill.added', [
                'actor' => $by, 'subject' => $skill,
                'inputs' => ['version' => $created->version, 'hash' => $hash, 'files' => count($files), 'has_scripts' => $hasScripts],
            ]);

            return $created;
        });
    }

    public function approve(SkillVersion $version, User $by): SkillVersion
    {
        $version->update(['status' => 'approved', 'approved_by_user_id' => $by->id, 'approved_at' => now()]);
        $skill = $version->skill;
        $meta = self::parseFrontMatter($version->skill_md);
        $skill->update(array_filter(['description' => $meta['description'] ?? null]));
        Audit::record('skill.approved', [
            'actor' => $by, 'subject' => $skill,
            'inputs' => ['version' => $version->version, 'hash' => $version->hash, 'has_scripts' => $version->has_scripts],
        ]);

        return $version;
    }

    public function reject(SkillVersion $version, User $by): SkillVersion
    {
        $version->update(['status' => 'rejected', 'approved_by_user_id' => null, 'approved_at' => null]);
        $version->agents()->detach();
        Audit::record('skill.rejected', ['actor' => $by, 'subject' => $version->skill, 'inputs' => ['version' => $version->version]]);

        return $version;
    }

    /** One version per skill per agent: attaching a new version replaces the old pin. */
    public function attach(SkillVersion $version, Agent $agent, User $by): void
    {
        if (! $agent->isExternal()) {
            throw ValidationException::withMessages(['agent_id' => "Native agents don't use skills."]);
        }
        if ($version->status !== 'approved') {
            throw ValidationException::withMessages(['agent_id' => 'Only approved versions can be attached.']);
        }
        DB::transaction(function () use ($version, $agent) {
            $siblings = SkillVersion::query()->where('skill_id', $version->skill_id)->pluck('id');
            $agent->skillVersions()->detach($siblings->all());
            $agent->skillVersions()->attach($version->id);
        });
        Audit::record('skill.attached', [
            'actor' => $by, 'subject' => $version->skill,
            'inputs' => ['agent_id' => $agent->id, 'version' => $version->version, 'hash' => $version->hash],
        ]);
    }

    public function detach(SkillVersion $version, Agent $agent, User $by): void
    {
        $agent->skillVersions()->detach($version->id);
        Audit::record('skill.detached', [
            'actor' => $by, 'subject' => $version->skill,
            'inputs' => ['agent_id' => $agent->id, 'version' => $version->version],
        ]);
    }

    /** @return array<string, string> */
    public static function parseFrontMatter(string $md): array
    {
        $md = ltrim(str_replace("\r\n", "\n", $md), "\xEF\xBB\xBF");
        if (! preg_match('/\A---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\z)/s', $md, $m)) {
            return [];
        }
        $out = [];
        $lines = explode("\n", $m[1]);
        for ($i = 0; $i < count($lines); $i++) {
            if (! preg_match('/^([A-Za-z0-9_\-]+)\s*:\s*(.*)$/', $lines[$i], $kv)) {
                continue;
            }
            $key = strtolower($kv[1]);
            $value = trim($kv[2]);
            if (in_array($value, ['>', '|', '>-', '|-'], true)) {
                $block = [];
                while (isset($lines[$i + 1]) && ($lines[$i + 1] === '' || preg_match('/^\s+/', $lines[$i + 1]))) {
                    $block[] = trim($lines[++$i]);
                }
                $value = trim(implode(str_starts_with($value, '>') ? ' ' : "\n", $block));
            } elseif (preg_match('/^(["\'])(.*)\1$/', $value, $q)) {
                $value = $q[2];
            }
            $out[$key] = $value;
        }

        return $out;
    }

    public static function looksLikeScript(string $content): bool
    {
        return (bool) preg_match('/\A#!\s*\S+/', $content);
    }

    public static function isScriptPath(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), config('knowledge.skills.script_extensions', []), true);
    }

    protected function normalise(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        return $text;
    }

    /**
     * @param  list<array{path:string, content:string}>  $files
     * @return list<array{path:string, content:string, is_script:bool}>
     */
    protected function normaliseFiles(array $files): array
    {
        $max = (int) config('knowledge.skills.max_files', 50);
        if (count($files) > $max) {
            throw ValidationException::withMessages(['files' => "A skill can have at most {$max} files besides SKILL.md."]);
        }
        $seen = [];
        $out = [];
        foreach ($files as $file) {
            $path = trim(str_replace('\\', '/', (string) ($file['path'] ?? '')), '/');
            if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || strcasecmp(basename($path), 'SKILL.md') === 0 && ! str_contains($path, '/')) {
                throw ValidationException::withMessages(['files' => "Invalid file path: {$path}"]);
            }
            if (isset($seen[$path])) {
                throw ValidationException::withMessages(['files' => "Duplicate file: {$path}"]);
            }
            $seen[$path] = true;
            $content = $this->normalise((string) $file['content']);
            $out[] = [
                'path' => $path,
                'content' => $content,
                'is_script' => self::isScriptPath($path) || self::looksLikeScript($content),
            ];
        }
        usort($out, fn ($a, $b) => strcmp($a['path'], $b['path']));

        return $out;
    }
}
