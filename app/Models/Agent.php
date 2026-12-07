<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Sanctum\HasApiTokens;

/**
 * A member with a role, manager, wake permissions, budget and KB grants.
 * Native agents run on the VPS (Laravel AI SDK); external agents connect over MCP / CLI with a token.
 *
 * @property int $id
 * @property int $member_id
 * @property string $type
 * @property string $scope
 * @property int|null $principal_user_id
 * @property int|null $manager_member_id
 * @property string $status
 * @property string $wake_policy
 * @property array|null $scopes
 * @property-read Member $member
 * @property-read User|null $principal
 * @property-read Member|null $manager
 */
class Agent extends Model
{
    use HasApiTokens, SoftDeletes;

    public const NATIVE = 'native';

    public const EXTERNAL = 'external';

    public const SCOPE_WORKSPACE = 'workspace';

    public const SCOPE_PERSONAL = 'personal';

    /** Token abilities an agent can hold. */
    public const ABILITIES = ['read', 'post', 'kb:read', 'kb:write', 'approvals'];

    protected $guarded = [];

    protected $attributes = ['status' => 'idle', 'scope' => 'workspace', 'wake_policy' => 'named', 'post_mode' => 'direct', 'consecutive_failures' => 0, 'asks_for_approval' => false, 'posts_per_hour' => 30, 'monthly_run_limit' => 0, 'monthly_post_limit' => 0, 'monthly_cost_limit_micros' => 0, 'per_run_action_limit' => 50];

    protected function casts(): array
    {
        return [
            'asks_for_approval' => 'boolean',
            'declared_tools' => 'array',
            'allowed_channel_ids' => 'array',
            'scopes' => 'array',
            'last_seen_at' => 'datetime',
            'connected_until' => 'datetime',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function principal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'principal_user_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'manager_member_id');
    }

    /** Agents whose manager is this agent. */
    public function reports(): HasMany
    {
        return $this->hasMany(Agent::class, 'manager_member_id', 'member_id');
    }

    public function wakePermissions(): HasMany
    {
        return $this->hasMany(AgentWakePermission::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }

    public function usage(): HasMany
    {
        return $this->hasMany(AgentUsage::class);
    }

    public function allowances(): HasMany
    {
        return $this->hasMany(AgentAllowance::class);
    }

    public function mcpServers(): BelongsToMany
    {
        return $this->belongsToMany(McpServer::class)->withTimestamps();
    }

    public function toolPolicies(): HasMany
    {
        return $this->hasMany(AgentToolPolicy::class);
    }

    public function skillVersions(): BelongsToMany
    {
        return $this->belongsToMany(SkillVersion::class, 'agent_skill')->withTimestamps();
    }

    public function memoryKb(): HasOne
    {
        return $this->hasOne(KnowledgeBase::class, 'memory_agent_id');
    }

    public function isNative(): bool
    {
        return $this->type === self::NATIVE;
    }

    public function isExternal(): bool
    {
        return $this->type === self::EXTERNAL;
    }

    public function isPersonal(): bool
    {
        return $this->scope === self::SCOPE_PERSONAL;
    }

    /** reachable | last_seen | offline — native agents are always reachable. */
    public function reachability(): string
    {
        if ($this->isNative()) {
            return 'reachable';
        }
        if ($this->connected_until && $this->connected_until->isFuture()) {
            return 'reachable';
        }

        return $this->last_seen_at ? 'last_seen' : 'offline';
    }

    public function isReachable(): bool
    {
        return $this->reachability() === 'reachable';
    }

    public function hasScope(string $ability): bool
    {
        return in_array($ability, $this->scopes ?? [], true);
    }

    public function currentUsage(): AgentUsage
    {
        return AgentUsage::firstOrCreate(['agent_id' => $this->id, 'period' => now()->format('Y-m')]);
    }
}
