<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Mail\InvitationMail;
use App\Models\Channel;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class InvitationController extends Controller
{
    public const TTL_DAYS = 7;

    /** Owner invites members or guests; members invite guests to their own channels. */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_if($user->isGuest(), 403);
        $roles = $user->isOwner() ? [User::MEMBER, User::GUEST] : [User::GUEST];
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in($roles)],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', 'exists:channels,id'],
        ], ['email.unique' => 'That person already has an account.', 'role.in' => 'You can only invite guests.']);

        $channelIds = collect($data['channel_ids'] ?? [])->unique()->values();
        if ($channelIds->isNotEmpty()) {
            $allowed = Channel::query()->whereIn('id', $channelIds)->where('kind', Channel::KIND_CHANNEL)
                ->when(! $user->isOwner(), fn ($q) => $q->forMember($me))->pluck('id');
            abort_if($allowed->count() !== $channelIds->count(), 403, 'You can only invite people to channels you belong to.');
        }
        if ($data['role'] === User::GUEST && $channelIds->isEmpty()) {
            return back()->withErrors(['channel_ids' => 'Choose at least one channel for a guest.']);
        }

        // One live invitation per email.
        Invitation::query()->where('email', $data['email'])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $token = Str::random(48);
        $invitation = Invitation::create([
            'email' => $data['email'],
            'role' => $data['role'],
            'token_hash' => hash('sha256', $token),
            'invited_by_user_id' => $user->id,
            'channel_ids' => $channelIds->isEmpty() ? null : $channelIds->all(),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ]);
        Mail::to($data['email'])->send(new InvitationMail($invitation, url('/invite/'.$token)));
        Audit::record('invitation.created', ['actor' => $user, 'subject' => $invitation, 'inputs' => [
            'email' => $data['email'], 'role' => $data['role'], 'channel_ids' => $invitation->channel_ids,
        ]]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Invitation sent to {$data['email']}."]);

        return back();
    }

    public function destroy(Request $request, Invitation $invitation): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isOwner() || $invitation->invited_by_user_id === $user->id, 403);
        if (! $invitation->accepted_at && ! $invitation->revoked_at) {
            $invitation->update(['revoked_at' => now()]);
            Audit::record('invitation.revoked', ['actor' => $user, 'subject' => $invitation, 'inputs' => ['email' => $invitation->email]]);
        }

        return back();
    }
}
