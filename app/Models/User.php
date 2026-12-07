<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $member_id
 * @property string $role
 * @property bool $can_build_agents
 * @property Carbon|null $removed_at
 * @property-read Member|null $member
 */
#[Fillable(['name', 'email', 'password', 'member_id', 'role', 'can_build_agents', 'removed_at', 'last_login_at'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'can_build_agents' => 'boolean',
            'removed_at' => 'datetime',
            'last_login_at' => 'datetime',
            /* @chisel-2fa */
            'two_factor_confirmed_at' => 'datetime',
            /* @end-chisel-2fa */
        ];
    }

    public const OWNER = 'owner';

    public const MEMBER = 'member';

    public const GUEST = 'guest';

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** Personal agents this human connected (they are the principal). */
    public function personalAgents(): HasMany
    {
        return $this->hasMany(Agent::class, 'principal_user_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(Approval::class, 'approver_user_id');
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function isOwner(): bool
    {
        return $this->role === self::OWNER;
    }

    public function isGuest(): bool
    {
        return $this->role === self::GUEST;
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    public function canBuildAgents(): bool
    {
        return $this->isOwner() || ($this->role === self::MEMBER && $this->can_build_agents);
    }

    /** The workspace owner ("Ben"). */
    public static function owner(): ?self
    {
        return static::query()->where('role', self::OWNER)->first();
    }

    /**
     * Ensure this user has a Member identity (humans and agents share one identity model).
     */
    public function ensureMember(): Member
    {
        if ($this->member_id && $this->member) {
            return $this->member;
        }
        $base = Str::slug(Str::before($this->name, ' ')) ?: 'user';
        $handle = $base;
        $i = 1;
        while (Member::where('handle', $handle)->exists()) {
            $handle = $base.(++$i);
        }
        $member = Member::create([
            'kind' => Member::HUMAN,
            'handle' => $handle,
            'name' => $this->name,
            'avatar_color' => Member::palette($this->id),
        ]);
        $this->forceFill(['member_id' => $member->id])->save();
        $this->setRelation('member', $member);

        return $member;
    }
}
