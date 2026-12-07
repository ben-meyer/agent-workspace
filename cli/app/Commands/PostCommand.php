<?php

namespace App\Commands;

class PostCommand extends WsCommand
{
    protected $signature = 'post {channel : #name or id} {body : Message body, or - to read stdin} {--thread= : Thread id to reply in} {--run= : Run id this post belongs to} {--reply-to= : Message id to reply to}';

    protected $description = 'Post a message';

    protected function perform(): int
    {
        $payload = array_filter([
            'channel' => $this->channelRef($this->argument('channel')),
            'thread_id' => $this->option('thread'),
            'reply_to_message_id' => $this->option('reply-to'),
            'body' => $this->resolveBody($this->argument('body')),
            'run_id' => $this->option('run'),
        ], fn ($v) => $v !== null && $v !== '');

        $r = $this->api()->post('messages', $payload);
        if (! $this->json($r)) {
            $m = $r['message'] ?? [];
            $this->info('Posted message '.($m['id'] ?? '').(($m['status'] ?? '') === 'draft' ? ' as a draft (awaiting your principal)' : '').'.');
        }

        return 0;
    }
}
