<?php

namespace App\Services\Knowledge;

use App\Models\Agent;
use App\Models\KnowledgeBase;
use Illuminate\Support\Str;

/** Each agent gets a private memory KB (read + write for that agent, read-only to the owner). */
class MemoryKb
{
    public static function ensureFor(Agent $agent): KnowledgeBase
    {
        if ($existing = KnowledgeBase::query()->where('memory_agent_id', $agent->id)->first()) {
            return $existing;
        }
        $name = $agent->member?->name ?? $agent->member()->first()?->name ?? "Agent {$agent->id}";
        $base = Str::slug($name).'-memory';
        $slug = $base;
        $i = 1;
        while (KnowledgeBase::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return KnowledgeBase::create([
            'name' => "{$name} memory",
            'slug' => $slug,
            'description' => "Private memory for {$name}",
            'memory_agent_id' => $agent->id,
            'allow_quoting' => false,
        ]);
    }
}
