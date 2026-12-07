<?php

namespace App\Services\Knowledge;

use App\Models\Agent;
use App\Models\SkillVersion;
use App\Services\Governance\Audit;

/**
 * Skills library (external agents only). Versions are pinned by hash and never auto-update:
 * only approved versions that the owner attached to the agent are ever served.
 */
class SkillLibrary
{
    /** @return list<array{slug:string, name:string, version:string, hash:string, description:?string}> */
    public function attachedTo(Agent $agent): array
    {
        if (! $agent->isExternal()) {
            return [];
        }

        return $agent->skillVersions()->with('skill')->where('skill_versions.status', 'approved')->get()
            ->sortBy(fn (SkillVersion $v) => $v->skill->slug)
            ->map(fn (SkillVersion $v) => [
                'slug' => $v->skill->slug,
                'name' => $v->skill->name,
                'version' => $v->version,
                'hash' => $v->hash,
                'description' => $v->skill->description,
            ])->values()->all();
    }

    /** Full pinned package for an attached skill, or null if not attached. @return array{slug:string, version:string, hash:string, skill_md:string, files:array}|null */
    public function fetch(Agent $agent, string $slug): ?array
    {
        if (! $agent->isExternal()) {
            return null;
        }
        $version = $agent->skillVersions()->with('skill')->where('skill_versions.status', 'approved')
            ->whereHas('skill', fn ($q) => $q->where('slug', $slug))->first();
        if (! $version) {
            return null;
        }
        // Integrity: the stored package must still match the hash the owner approved.
        $files = $version->files ?? [];
        if (SkillVersion::computeHash($version->skill_md, $files) !== $version->hash) {
            return null;
        }

        Audit::record('skill.fetched', [
            'actor' => $agent->member, 'subject' => $version->skill,
            'inputs' => ['slug' => $slug, 'version' => $version->version, 'hash' => $version->hash],
        ]);

        return [
            'slug' => $version->skill->slug,
            'version' => $version->version,
            'hash' => $version->hash,
            'skill_md' => $version->skill_md,
            'files' => $files,
        ];
    }
}
