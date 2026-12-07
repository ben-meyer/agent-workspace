<?php

namespace App\Http\Controllers\Agents;

use Inertia\Inertia;

trait FlashesToast
{
    protected function toast(string $message, string $type = 'success'): void
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);
    }
}
