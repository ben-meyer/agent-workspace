<?php

namespace App\Services\Knowledge;

use App\Models\Agent;
use RuntimeException;

/**
 * Skills library contract (implemented by the knowledge slice). Skills are for external agents only;
 * versions are pinned by hash and never auto-update.
 */
class SkillLibrary
{
    /** @return list<array{slug:string, name:string, version:string, hash:string, description:?string}> */
    public function attachedTo(Agent $agent): array
    {
        throw new RuntimeException('Not implemented');
    }

    /** Full pinned package for an attached skill, or null if not attached. @return array{slug:string, version:string, hash:string, skill_md:string, files:array}|null */
    public function fetch(Agent $agent, string $slug): ?array
    {
        throw new RuntimeException('Not implemented');
    }
}
