<?php

use App\Http\Controllers\Collaboration\AuditController;
use App\Http\Controllers\Collaboration\ChannelController;
use App\Http\Controllers\Collaboration\DmController;
use App\Http\Controllers\Collaboration\HomeController;
use App\Http\Controllers\Collaboration\InvitationController;
use App\Http\Controllers\Collaboration\MessageController;
use App\Http\Controllers\Collaboration\PeopleController;
use App\Http\Controllers\Collaboration\PushSubscriptionController;
use App\Http\Controllers\Collaboration\RunController;
use Illuminate\Support\Facades\Route;

// Routes for the collaboration slice (channels, threads, DMs, people & invites, audit log, PWA/push).
// Included inside the `auth` + `active` group from routes/web.php. The public invite routes are
// registered by CollaborationServiceProvider.

Route::get('home', HomeController::class)->name('home');

// Channels
Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
Route::get('channels/create', [ChannelController::class, 'create'])->name('channels.create');
Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');
Route::get('channels/{channel}', [ChannelController::class, 'show'])->whereNumber('channel')->name('channels.show');
Route::get('channels/{channel}/threads/{thread}', [ChannelController::class, 'thread'])->whereNumber(['channel', 'thread'])->name('channels.thread');
Route::patch('channels/{channel}', [ChannelController::class, 'update'])->whereNumber('channel')->name('channels.update');
Route::post('channels/{channel}/join', [ChannelController::class, 'join'])->name('channels.join');
Route::post('channels/{channel}/leave', [ChannelController::class, 'leave'])->name('channels.leave');
Route::post('channels/{channel}/archive', [ChannelController::class, 'archive'])->name('channels.archive');
Route::post('channels/{channel}/read', [ChannelController::class, 'read'])->name('channels.read');
Route::post('channels/{channel}/members', [ChannelController::class, 'addMember'])->name('channels.members.store');
Route::delete('channels/{channel}/members/{member}', [ChannelController::class, 'removeMember'])->name('channels.members.destroy');
Route::post('dms', [DmController::class, 'store'])->name('dms.store');

// Messages, runs, threads
Route::post('channels/{channel}/messages', [MessageController::class, 'store'])->name('messages.store');
Route::post('messages/{message}/thread', [MessageController::class, 'openThread'])->name('messages.thread');
Route::patch('messages/{message}', [MessageController::class, 'update'])->name('messages.update');
Route::delete('messages/{message}', [MessageController::class, 'destroy'])->name('messages.destroy');
Route::get('runs/{run}/steps', [RunController::class, 'steps'])->name('runs.steps');
Route::post('runs/{run}/stop', [RunController::class, 'stop'])->name('runs.stop');
Route::post('threads/{thread}/resume', [RunController::class, 'resume'])->name('threads.resume');

// People & invitations
Route::get('people', [PeopleController::class, 'index'])->name('people.index');
Route::get('people/me/on-behalf', [PeopleController::class, 'onBehalf'])->name('people.on-behalf');
Route::post('people/invitations', [InvitationController::class, 'store'])->name('invitations.store');
Route::delete('people/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
Route::get('people/{user}', [PeopleController::class, 'show'])->whereNumber('user')->name('people.show');
Route::patch('people/{person}', [PeopleController::class, 'update'])->whereNumber('person')->name('people.update');
Route::delete('people/{person}', [PeopleController::class, 'destroy'])->whereNumber('person')->name('people.destroy');

// Audit log (owner only)
Route::get('audit', [AuditController::class, 'index'])->name('audit.index');

// Web Push
Route::get('push-subscriptions/key', [PushSubscriptionController::class, 'key'])->name('push.key');
Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push.store');
Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.destroy');
