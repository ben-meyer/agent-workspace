<?php

use App\Models\Agent;
use Illuminate\Support\Facades\Schedule;

// Nightly encrypted Postgres + file backup, shipped off the VPS.
Schedule::command('workspace:backup')->dailyAt(config('workspace.backup.time', '02:30'))
    ->withoutOverlapping()->onOneServer();

// Expire unused invitations and stale reachability windows.
Schedule::call(function () {
    Agent::query()->whereNotNull('connected_until')->where('connected_until', '<', now()->subDay())
        ->update(['connected_until' => null]);
})->hourly()->name('workspace:reachability-sweep');

Schedule::command('queue:prune-failed --hours=168')->daily();
