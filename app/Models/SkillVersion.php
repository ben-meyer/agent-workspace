<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SkillVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['files' => 'array', 'has_scripts' => 'boolean', 'approved_at' => 'datetime'];
    }

    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_skill')->withTimestamps();
    }

    public static function computeHash(string $skillMd, array $files): string
    {
        $files = collect($files)->sortBy('path')->map(fn ($f) => $f['path']."\0".$f['content'])->implode("\0");

        return hash('sha256', $skillMd."\0".$files);
    }
}
