<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $table = 'settings';

    protected $guarded = [];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    /** Workspace defaults; every limit is configurable through the settings table. */
    public const DEFAULTS = [
        'limits.delegation_depth' => 4,
        'limits.agent_turns_without_human' => 20,
        'limits.pair_exchanges' => 6,
        'limits.concurrent_runs' => 3,
        'limits.actions_per_run' => 50,
        'limits.circuit_breaker_failures' => 3,
        'limits.side_thread_after' => 2,
        'budget.warn_ratio' => 0.8,
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::query()->find($key);

        return $row ? ($row->value['v'] ?? null) : ($default ?? self::DEFAULTS[$key] ?? null);
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => ['v' => $value]]);
    }
}
