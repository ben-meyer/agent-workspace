<?php

namespace App\Http\Controllers\Collaboration;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use Illuminate\Http\Request;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $me = $user->ensureMember();
        $first = Channel::query()->where('kind', Channel::KIND_CHANNEL)->whereNull('archived_at')->forMember($me)->orderBy('name')->first();
        if ($first) {
            return to_route('channels.show', $first);
        }

        return Inertia::render('home', ['can_create' => ! $user->isGuest()]);
    }
}
