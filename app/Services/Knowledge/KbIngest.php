<?php

namespace App\Services\Knowledge;

use App\Jobs\Knowledge\IndexKbItem;
use App\Models\Channel;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Member;
use App\Models\Message;
use App\Models\Thread;
use App\Services\Governance\Access;
use App\Services\Governance\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Human-side ingest: file uploads, saved threads, delete. Always requires write access. */
class KbIngest
{
    public function __construct(protected TextExtractor $extractor) {}

    public function upload(Member $member, KnowledgeBase $kb, UploadedFile $file): KbItem
    {
        $this->requireWrite($member, $kb);
        $disk = config('knowledge.uploads.disk', 'local');
        $original = $file->getClientOriginalName() ?: 'upload';
        $ext = strtolower($file->getClientOriginalExtension() ?: pathinfo($original, PATHINFO_EXTENSION));
        $safe = Str::slug(pathinfo($original, PATHINFO_FILENAME)) ?: 'file';
        $stored = Str::lower(Str::random(12)).'-'.$safe.($ext ? ".{$ext}" : '');
        $path = $file->storeAs("kb/{$kb->id}", $stored, $disk);

        $text = $this->extractor->extract(Storage::disk($disk)->path($path), $ext);
        $item = $kb->items()->create([
            'kind' => 'file',
            'title' => Str::limit($original, 250, ''),
            'body' => $text,
            'file_path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => (int) $file->getSize(),
            'created_by_member_id' => $member->id,
            'updated_by_member_id' => $member->id,
            'index_status' => 'pending',
        ]);
        $kb->touch();
        Audit::record('kb.write', ['actor' => $member, 'subject' => $kb, 'inputs' => ['item_id' => $item->id, 'title' => $item->title, 'kind' => 'file', 'searchable' => $text !== null]]);
        IndexKbItem::dispatch($item);

        return $item->refresh();
    }

    public function saveThread(Member $member, KnowledgeBase $kb, Thread $thread): KbItem
    {
        $this->requireWrite($member, $kb);
        $channel = $thread->channel;
        if (! Access::canSeeChannel($member, $channel)) {
            throw new AuthorizationException("You can't see that conversation.");
        }
        $messages = Message::query()->with('author')
            ->where(fn ($q) => $q->where('thread_id', $thread->id)->orWhere('id', $thread->root_message_id))
            ->where('status', Message::STATUS_SENT)
            ->whereIn('kind', [Message::KIND_TEXT, Message::KIND_HANDOFF, Message::KIND_SUMMARY])
            ->orderBy('created_at')->orderBy('id')->get();

        $label = $channel->isDm() ? 'Direct message' : '#'.$channel->name;
        $first = $messages->first();
        $title = $label.': '.Str::limit(trim(preg_replace('/\s+/', ' ', (string) ($first?->body ?? 'Thread #'.$thread->id))), 70);
        $body = $messages->map(fn (Message $m) => '**'.$m->author->name.'** · '.$m->created_at?->format('j M Y H:i')."\n".$m->body)->implode("\n\n");

        $item = $kb->items()->create([
            'kind' => 'thread',
            'title' => Str::limit($title, 250, ''),
            'body' => mb_substr($body, 0, (int) config('knowledge.uploads.max_text_chars', 2_000_000)),
            'size' => strlen($body),
            'source_thread_id' => $thread->id,
            'created_by_member_id' => $member->id,
            'updated_by_member_id' => $member->id,
            'index_status' => 'pending',
        ]);
        $kb->touch();
        Audit::record('kb.write', ['actor' => $member, 'subject' => $kb, 'inputs' => ['item_id' => $item->id, 'title' => $item->title, 'kind' => 'thread', 'thread_id' => $thread->id]]);
        IndexKbItem::dispatch($item);

        return $item->refresh();
    }

    public function delete(Member $member, KbItem $item): void
    {
        $kb = $item->knowledgeBase;
        $this->requireWrite($member, $kb);
        if ($item->file_path) {
            Storage::disk(config('knowledge.uploads.disk', 'local'))->delete($item->file_path);
        }
        Audit::record('kb.delete', ['actor' => $member, 'subject' => $kb, 'inputs' => ['item_id' => $item->id, 'title' => $item->title]]);
        $item->delete();
        $kb->touch();
    }

    protected function requireWrite(Member $member, KnowledgeBase $kb): void
    {
        if (KbAccess::effective($member, $kb) !== 'write') {
            throw new AuthorizationException("You don't have write access to {$kb->name}.");
        }
        if ($kb->isMemory() && ! $member->isAgent()) {
            throw new AuthorizationException('Agent memory is read-only for people.');
        }
    }
}
