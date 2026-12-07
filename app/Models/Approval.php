<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending decision in a human's "Needs you" inbox.
 *
 * @property int $id
 * @property string $kind
 * @property string $status
 * @property int $approver_user_id
 * @property array|null $payload
 * @property array|null $context
 */
class Approval extends Model
{
    public const TOOL_CALL = 'tool_call';

    public const EXTERNAL_REQUEST = 'external_request';

    public const ESCALATION = 'escalation';

    public const PAUSED_THREAD = 'paused_thread';

    public const KB_SHARE = 'kb_share';

    public const KB_ACCESS = 'kb_access';

    public const AGENT_PROPOSAL = 'agent_proposal';

    public const BUDGET_RAISE = 'budget_raise';

    public const DRAFT_POST = 'draft_post';

    public const SKILL_INSTALL = 'skill_install';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['context' => 'array', 'payload' => 'array', 'decided_at' => 'datetime'];
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'requested_by_member_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
