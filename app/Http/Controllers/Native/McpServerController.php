<?php

namespace App\Http\Controllers\Native;

use App\Http\Controllers\Controller;
use App\Models\McpServer;
use App\Models\McpServerTool;
use App\Services\Governance\Audit;
use App\Services\NativeAgents\McpToolSync;
use App\Services\NativeAgents\ToolKind;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Registry of remote MCP servers (owner only). Secrets are write-only: never sent back to the browser. */
class McpServerController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeOwner($request);

        return Inertia::render('tools/index', [
            'servers' => McpServer::with('tools')->withCount('agents')->orderBy('name')->get()->map(fn (McpServer $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'url' => $s->url,
                'auth_type' => $s->auth_type,
                'auth_header' => $s->auth_header,
                'secret_set' => $s->credentials !== null && $s->credentials !== '',
                'last_synced_at' => $s->last_synced_at?->toIso8601String(),
                'last_error' => $s->last_error,
                'agents_count' => $s->agents_count,
                'tools' => $s->tools->sortBy('name')->map(fn (McpServerTool $t) => [
                    'id' => $t->id, 'name' => $t->name, 'description' => $t->description,
                    'previous_description' => $t->previous_description,
                    'review_status' => $t->review_status,
                    'kind' => ToolKind::label($t->name, $t->description),
                ])->values(),
            ])->values(),
        ]);
    }

    public function store(Request $request, McpToolSync $sync): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $this->validated($request, null);
        $server = McpServer::create([
            'name' => $data['name'], 'url' => $data['url'], 'auth_type' => $data['auth_type'],
            'auth_header' => $data['auth_type'] === 'header' ? $data['auth_header'] : null,
            'credentials' => $data['auth_type'] === 'none' ? null : ($data['secret'] ?? null),
            'created_by_user_id' => $request->user()->id,
        ]);
        Audit::record('mcp_server.added', ['actor' => $request->user(), 'subject' => $server, 'outputs' => ['name' => $server->name, 'url' => $server->url, 'auth_type' => $server->auth_type]]);

        return $this->syncAndRespond($server, $sync, 'Server added.');
    }

    public function update(Request $request, McpServer $server): RedirectResponse
    {
        $this->authorizeOwner($request);
        $data = $this->validated($request, $server);
        $fill = ['name' => $data['name'], 'url' => $data['url'], 'auth_type' => $data['auth_type'],
            'auth_header' => $data['auth_type'] === 'header' ? $data['auth_header'] : null];
        if ($data['auth_type'] === 'none') {
            $fill['credentials'] = null;
        } elseif (! empty($data['secret'])) {
            $fill['credentials'] = $data['secret']; // blank keeps the stored secret
        }
        $server->update($fill);
        Audit::record('mcp_server.updated', ['actor' => $request->user(), 'subject' => $server, 'outputs' => ['name' => $server->name, 'secret_changed' => ! empty($data['secret'])]]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Server saved.']);

        return back();
    }

    public function sync(Request $request, McpServer $server, McpToolSync $sync): RedirectResponse
    {
        $this->authorizeOwner($request);

        return $this->syncAndRespond($server, $sync, 'Tools synced.');
    }

    public function destroy(Request $request, McpServer $server): RedirectResponse
    {
        $this->authorizeOwner($request);
        Audit::record('mcp_server.removed', ['actor' => $request->user(), 'subject' => $server, 'outputs' => ['name' => $server->name]]);
        $server->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Server removed.']);

        return back();
    }

    /** Mark a tool (or every flagged tool of the server) as reviewed. */
    public function review(Request $request, McpServer $server, McpToolSync $sync, ?McpServerTool $tool = null): RedirectResponse
    {
        $this->authorizeOwner($request);
        $tools = $tool ? collect([$tool]) : $server->tools()->whereIn('review_status', ['new', 'changed'])->get();
        abort_if($tool && $tool->mcp_server_id !== $server->id, 404);
        foreach ($tools as $t) {
            $sync->markReviewed($t);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reviewed. Give each agent a policy for it in the builder.']);

        return back();
    }

    protected function syncAndRespond(McpServer $server, McpToolSync $sync, string $ok): RedirectResponse
    {
        try {
            $r = $sync->sync($server);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$ok} {$r['total']} tools ({$r['new']} new, {$r['changed']} changed, {$r['removed']} removed)."]);
        } catch (Throwable $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Could not reach the server: '.$e->getMessage()]);
        }

        return back();
    }

    protected function validated(Request $request, ?McpServer $server): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('mcp_servers', 'name')->ignore($server?->id)],
            'url' => ['required', 'url:http,https', 'max:500'],
            'auth_type' => ['required', Rule::in(['none', 'bearer', 'header'])],
            'auth_header' => ['required_if:auth_type,header', 'nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9-]+$/'],
            'secret' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    protected function authorizeOwner(Request $request): void
    {
        abort_unless($request->user()->isOwner(), 403, 'Only the owner manages tool servers.');
    }
}
