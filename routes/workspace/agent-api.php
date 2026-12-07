<?php

// Agent API (JSON over HTTP, Sanctum bearer tokens) — contract in docs/AGENT_API.md.
// Loaded from routes/api.php, so every path here is /api/agent/...

use App\Http\Controllers\AgentApi\ApprovalController;
use App\Http\Controllers\AgentApi\ConversationController;
use App\Http\Controllers\AgentApi\KnowledgeController;
use App\Http\Controllers\AgentApi\RunController;
use App\Http\Controllers\AgentApi\SessionController;
use App\Http\Middleware\AgentApi\AuthenticateAgentToken;
use App\Http\Middleware\AgentApi\RequireAbility as Can;
use Illuminate\Support\Facades\Route;

Route::prefix('agent')->middleware(AuthenticateAgentToken::class)->group(function () {
    // No ability required
    Route::get('me', [SessionController::class, 'me']);
    Route::post('usage', [SessionController::class, 'usage']);
    Route::put('tools', [SessionController::class, 'tools']);

    // read
    Route::middleware(Can::class.':read')->group(function () {
        Route::get('channels', [ConversationController::class, 'channels']);
        Route::get('channels/{channel}/messages', [ConversationController::class, 'messages']);
        Route::get('threads/{thread}', [ConversationController::class, 'thread'])->whereNumber('thread');
        Route::get('mentions', [RunController::class, 'mentions']);
        Route::get('wait', [RunController::class, 'wait']);
        Route::get('stream', [RunController::class, 'stream']);
        Route::post('runs/{run}/start', [RunController::class, 'start'])->whereNumber('run');
        Route::get('skills', [KnowledgeController::class, 'skills']);
        Route::get('skills/{slug}', [KnowledgeController::class, 'skill']);
    });

    // post
    Route::middleware(Can::class.':post')->group(function () {
        Route::post('messages', [ConversationController::class, 'post']);
        Route::post('runs/{run}/progress', [RunController::class, 'progress'])->whereNumber('run');
        Route::post('runs/{run}/finish', [RunController::class, 'finish'])->whereNumber('run');
        Route::post('handoff', [RunController::class, 'handoff']);
        Route::post('escalate', [RunController::class, 'escalate']);
        Route::post('proposals', [ApprovalController::class, 'propose']);
        Route::get('proposals/{approval}', [ApprovalController::class, 'proposal'])->whereNumber('approval');
    });

    // approvals
    Route::middleware(Can::class.':approvals')->group(function () {
        Route::post('approvals', [ApprovalController::class, 'request']);
        Route::get('approvals/{approval}', [ApprovalController::class, 'show'])->whereNumber('approval');
    });

    // kb:read / kb:write
    Route::middleware(Can::class.':kb:read')->group(function () {
        Route::get('kb', [KnowledgeController::class, 'index']);
        Route::get('kb/search', [KnowledgeController::class, 'search']);
        Route::get('kb/{kb}/items/{item}', [KnowledgeController::class, 'show'])->whereNumber('item');
        Route::post('kb/{kb}/access-requests', [KnowledgeController::class, 'requestAccess']);
    });
    Route::middleware(Can::class.':kb:write')->group(function () {
        Route::post('kb/{kb}/items', [KnowledgeController::class, 'store']);
        Route::put('kb/{kb}/items/{item}', [KnowledgeController::class, 'update'])->whereNumber('item');
    });
});
