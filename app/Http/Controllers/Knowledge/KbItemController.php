<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Knowledge\Concerns\ResolvesKbAccess;
use App\Jobs\Knowledge\IndexKbItem;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Models\Thread;
use App\Services\Knowledge\KbIngest;
use App\Services\Knowledge\KnowledgeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KbItemController extends Controller
{
    use ResolvesKbAccess;

    public function __construct(protected KnowledgeService $knowledge, protected KbIngest $ingest) {}

    public function store(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->kbAccessOrFail($request, $kb, 'write');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:250'],
            'body' => ['nullable', 'string', 'max:500000'],
        ]);
        $item = $this->knowledge->writeItem($this->me($request), $kb, $data['title'], $data['body'] ?? '');

        return redirect("/knowledge/{$kb->slug}/items/{$item->id}");
    }

    public function upload(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->kbAccessOrFail($request, $kb, 'write');
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.config('knowledge.uploads.max_files', 20)],
            'files.*' => ['file', 'max:'.config('knowledge.uploads.max_kb', 10240), 'extensions:'.implode(',', config('knowledge.uploads.extensions', []))],
        ], [
            'files.*.max' => 'Each file can be at most '.round(config('knowledge.uploads.max_kb', 10240) / 1024).' MB.',
            'files.*.extensions' => 'Supported files: '.implode(', ', config('knowledge.uploads.extensions', [])).'.',
        ]);
        $me = $this->me($request);
        $last = null;
        foreach ($request->file('files') as $file) {
            $last = $this->ingest->upload($me, $kb, $file);
        }

        return redirect("/knowledge/{$kb->slug}".(count($request->file('files')) === 1 && $last ? "/items/{$last->id}" : ''));
    }

    public function fromThread(Request $request, KnowledgeBase $kb): RedirectResponse
    {
        $this->kbAccessOrFail($request, $kb, 'write');
        $data = $request->validate(['thread_id' => ['required', 'integer', 'exists:threads,id']]);
        $item = $this->ingest->saveThread($this->me($request), $kb, Thread::findOrFail($data['thread_id']));

        return redirect("/knowledge/{$kb->slug}/items/{$item->id}");
    }

    public function update(Request $request, KnowledgeBase $kb, KbItem $kbItem): RedirectResponse
    {
        abort_if($kbItem->knowledge_base_id !== $kb->id, 404);
        $this->kbAccessOrFail($request, $kb, 'write');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:250'],
            'body' => ['nullable', 'string', 'max:500000'],
        ]);
        $this->knowledge->writeItem($this->me($request), $kb, $data['title'], $data['body'] ?? (string) $kbItem->body, $kbItem);

        return back();
    }

    public function destroy(Request $request, KnowledgeBase $kb, KbItem $kbItem): RedirectResponse
    {
        abort_if($kbItem->knowledge_base_id !== $kb->id, 404);
        $this->kbAccessOrFail($request, $kb, 'write');
        $this->ingest->delete($this->me($request), $kbItem);

        return redirect("/knowledge/{$kb->slug}");
    }

    public function reindex(Request $request, KnowledgeBase $kb, KbItem $kbItem): RedirectResponse
    {
        abort_if($kbItem->knowledge_base_id !== $kb->id, 404);
        $this->kbAccessOrFail($request, $kb, 'write');
        $kbItem->update(['index_status' => 'pending']);
        IndexKbItem::dispatch($kbItem);

        return back();
    }

    public function download(Request $request, KnowledgeBase $kb, KbItem $kbItem): StreamedResponse
    {
        abort_if($kbItem->knowledge_base_id !== $kb->id || ! $kbItem->file_path, 404);
        $me = $this->me($request);
        // Reading the file is a KB read: checked and audited.
        $this->knowledge->readItem($me, $kbItem);

        return Storage::disk(config('knowledge.uploads.disk', 'local'))->download($kbItem->file_path, $kbItem->title);
    }
}
