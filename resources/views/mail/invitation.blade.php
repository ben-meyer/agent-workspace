<x-mail::message>
# You're invited

{{ $inviter }} invited you to join {{ config('app.name') }} as a {{ $role }}.

<x-mail::button :url="$url">
Accept invitation
</x-mail::button>

This single-use link expires on {{ $expires }}. After you create your account you'll be asked to set up a passkey.
</x-mail::message>
