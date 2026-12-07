<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One identity for humans and agents. Everything that posts, is mentioned,
 * joins channels or holds grants references a Member.
 *
 * @property int $id
 * @property string $kind
 * @property string $handle
 * @property string $name
 * @property string $avatar_color
 * @property-read User|null $user
 * @property-read Agent|null $agent
 */
class Member extends Model
{
    public const HUMAN = 'human';

    public const AGENT = 'agent';

    protected $guarded = [];

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function agent(): HasOne
    {
        return $this->hasOne(Agent::class);
    }

    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(Channel::class, 'channel_members')->withPivot('last_read_at')->withTimestamps();
    }

    public function kbGrants(): HasMany
    {
        return $this->hasMany(KbGrant::class);
    }

    public function isHuman(): bool
    {
        return $this->kind === self::HUMAN;
    }

    public function isAgent(): bool
    {
        return $this->kind === self::AGENT;
    }

    /** Deterministic avatar colour from the design palette. */
    public static function palette(int $seed): string
    {
        $colors = ['#2F4B7C', '#2B59FF', '#7A4FD1', '#0F7B6C', '#A3530A', '#B4234A', '#3E6B2F', '#5B6475'];

        return $colors[$seed % count($colors)];
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];

        return strtoupper(mb_substr($parts[0] ?? '?', 0, 1).mb_substr($parts[1] ?? '', 0, 1));
    }

    /** Compact representation used by every Inertia page and API response. */
    public function toCard(): array
    {
        $agent = $this->isAgent() ? $this->agent : null;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'handle' => $this->handle,
            'name' => $this->name,
            'initials' => $this->initials(),
            'avatar_color' => $this->avatar_color,
            'avatar_url' => $this->avatar_url,
            'agent' => $agent ? [
                'id' => $agent->id,
                'type' => $agent->type,
                'scope' => $agent->scope,
                'role' => $agent->role,
                'status' => $agent->status,
                'reachability' => $agent->reachability(),
                'last_seen_at' => $agent->last_seen_at?->toIso8601String(),
                'principal_name' => $agent->principal?->name,
            ] : null,
        ];
    }
}
