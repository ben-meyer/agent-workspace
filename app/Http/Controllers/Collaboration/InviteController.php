<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Governance\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Public invitation acceptance: single-use token, 7 days. */
class InviteController extends Controller
{
    public function show(string $token): Response
    {
        $invitation = $this->find($token);
        $state = match (true) {
            ! $invitation => 'invalid',
            $invitation->accepted_at !== null => 'used',
            $invitation->revoked_at !== null => 'revoked',
            $invitation->expires_at->isPast() => 'expired',
            default => 'ok',
        };

        return Inertia::render('public/invite', [
            'state' => $state,
            'workspace' => config('app.name'),
            'invitation' => $state === 'ok' ? [
                'email' => $invitation->email,
                'role' => $invitation->role,
                'inviter' => $invitation->inviter?->name,
                'channels' => $invitation->channel_ids
                    ? Channel::whereIn('id', $invitation->channel_ids)->orderBy('name')->pluck('name')->all()
                    : [],
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ] : null,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($token, $data) {
            $invitation = Invitation::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $invitation || ! $invitation->isUsable()) {
                return null;
            }
            if (User::where('email', $invitation->email)->exists()) {
                return null;
            }
            $user = User::create([
                'name' => $data['name'],
                'email' => $invitation->email,
                'password' => $data['password'],
                'role' => $invitation->role,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $member = $user->ensureMember();

            $channels = $invitation->channel_ids
                ? Channel::whereIn('id', $invitation->channel_ids)->get()
                : ($invitation->role === User::MEMBER
                    ? Channel::where('kind', Channel::KIND_CHANNEL)->where('visibility', 'open')->whereNull('archived_at')->get()
                    : collect());
            foreach ($channels as $channel) {
                $channel->members()->syncWithoutDetaching([$member->id => ['added_by_member_id' => $member->id]]);
            }
            $invitation->update(['accepted_at' => now()]);
            Audit::record('invitation.accepted', [
                'actor' => $user, 'subject' => $invitation,
                'inputs' => ['role' => $invitation->role, 'channel_ids' => $channels->pluck('id')->all()],
            ]);

            return $user;
        });

        if (! $user) {
            return to_route('invite.show', $token);
        }

        Auth::login($user);
        $request->session()->regenerate();
        // The security page asks for a recent password confirmation; they just chose one.
        $request->session()->put('auth.password_confirmed_at', time());
        Inertia::flash('toast', ['type' => 'info', 'message' => 'Welcome! Set up a passkey so you can sign in without a password.']);

        return redirect('/settings/security');
    }

    protected function find(string $token): ?Invitation
    {
        return Invitation::query()->where('token_hash', hash('sha256', $token))->with('inviter')->first();
    }
}
