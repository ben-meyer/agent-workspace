<?php

use App\Models\Channel;
use App\Models\User;
use App\Services\Governance\Access;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function (User $user, $id) {
    return (string) $user->id === (string) $id;
});

// Message, run and delta events for one channel.
Broadcast::channel('channel.{channelId}', function (User $user, int $channelId) {
    $channel = Channel::find($channelId);

    return $channel && $user->member && ! $user->isRemoved() && Access::canSeeChannel($user->member, $channel);
});

// Workspace-wide agent status updates.
Broadcast::channel('workspace', fn (User $user) => ! $user->isRemoved());
