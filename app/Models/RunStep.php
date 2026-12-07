<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RunStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['detail' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }
}
