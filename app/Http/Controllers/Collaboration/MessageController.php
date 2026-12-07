<?php

namespace App\Http\Controllers\Collaboration;

use App\Events\MessageUpdated;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Thread;
use App\Models\User;
use App\Services\Collaboration\ThreadPresenter;
use App\Services\Governance\Audit;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\WakeDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MessageController extends Controller
{
    public function store(Request $request, Channel $channel, MessagePoster $poster): JsonResponse
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless($channel->hasMember($me), 403, 'Join this channel to post.');
        abort_if($channel->archived_at, 422, 'This channel is archived.');
        $data = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
            'thread_id' => ['nullable', 'integer', 'exists:threads,id'],
        ]);
        $thread = isset($data['thread_id']) ? Thread::findOrFail($data['thread_id']) : null;
        abort_if($thread && $thread->channel_id !== $channel->id, 422, 'That thread belongs to another channel.');

        $body = trim($data['body']);
        $meta = [];
        // In a DM with an agent every message is addressed to it: wake it without an explicit @mention.
        if ($channel->isDm()) {
            $other = $channel->members()->where('members.id', '!=', $me->id)->with('agent')->first();
            if ($other?->isAgent() && ! preg_match('/(?<![\w@])@'.preg_quote($other->handle, '/').'(?![\w\-])/i', $body)) {
                $body = '@'.$other->handle.' '.$body;
                $meta['auto_mention'] = $other->handle;
            }
        }

        try {
            $message = $poster->post($me, $channel, $thread, $body, ['meta' => $meta ?: null]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => ThreadPresenter::message($message->fresh(), $user)], 201);
    }

    /** "Reply in thread": open (or create) the thread that hangs under a top-level message. */
    public function openThread(Request $request, Message $message, WakeDispatcher $wake): RedirectResponse
    {
        $me = $request->user()->ensureMember();
        $channel = $message->channel;
        abort_unless($channel->hasMember($me), 403, 'Join this channel to reply.');
        abort_if($message->thread_id !== null, 422, 'Replies cannot have threads of their own.');
        $thread = $wake->threadFor($message);

        return to_route('channels.thread', [$channel, $thread]);
    }

    public function update(Request $request, Message $message): JsonResponse|RedirectResponse
    {
        $user = $this->authorizeOwn($request, $message);
        abort_unless($message->kind === Message::KIND_TEXT, 422, 'Only text messages can be edited.');
        $data = $request->validate(['body' => ['required', 'string', 'max:20000']]);
        $before = $message->body;
        $message->update(['body' => trim($data['body']), 'edited_at' => now()]);
        Audit::record('message.edited', ['actor' => $user, 'subject' => $message, 'inputs' => ['before' => mb_substr($before, 0, 500)], 'outputs' => ['channel_id' => $message->channel_id]]);
        if ($message->status === Message::STATUS_SENT) {
            MessageUpdated::dispatch($message);
        }

        return $request->expectsJson()
            ? response()->json(['message' => ThreadPresenter::message($message->fresh(), $user)])
            : back();
    }

    public function destroy(Request $request, Message $message): JsonResponse|RedirectResponse
    {
        $user = $this->authorizeOwn($request, $message);
        $message->update(['meta' => array_merge($message->meta ?? [], ['deleted' => true])]);
        if ($message->thread_id && $message->status === Message::STATUS_SENT) {
            $root = Thread::whereKey($message->thread_id)->value('root_message_id');
            if ($root) {
                Message::whereKey($root)->where('reply_count', '>', 0)->decrement('reply_count');
            }
        }
        $message->delete();
        Audit::record('message.deleted', ['actor' => $user, 'subject' => $message, 'outputs' => ['channel_id' => $message->channel_id]]);
        MessageUpdated::dispatch($message);

        return $request->expectsJson() ? response()->json(['deleted' => true]) : back();
    }

    /** Authors edit their own messages; humans also manage what their personal agents posted on their behalf. */
    protected function authorizeOwn(Request $request, Message $message): User
    {
        $user = $request->user();
        $me = $user->ensureMember();
        abort_unless($message->author_member_id === $me->id || $message->on_behalf_of_user_id === $user->id, 403);

        return $user;
    }
}
