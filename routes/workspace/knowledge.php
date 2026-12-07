<?php

use App\Http\Controllers\Knowledge\HeldMessageController;
use App\Http\Controllers\Knowledge\KbGrantController;
use App\Http\Controllers\Knowledge\KbItemController;
use App\Http\Controllers\Knowledge\KnowledgeBaseController;
use App\Http\Controllers\Knowledge\SkillController;
use Illuminate\Support\Facades\Route;

// Routes for the knowledge slice (KB browser, item editor, access, channel-sharing decisions, skills library).
// Included inside the 'auth' + 'active' group from routes/web.php. {kb} resolves by id or slug.

Route::prefix('knowledge')->group(function () {
    Route::get('/', [KnowledgeBaseController::class, 'index'])->name('knowledge.index');
    Route::post('/', [KnowledgeBaseController::class, 'store'])->name('knowledge.store');

    // Decide a message held by the channel-sharing check.
    Route::post('held/{message}/decide', [HeldMessageController::class, 'decide'])->name('knowledge.held.decide');

    Route::get('{kb}', [KnowledgeBaseController::class, 'show'])->name('knowledge.show');
    Route::patch('{kb}', [KnowledgeBaseController::class, 'update'])->name('knowledge.update');
    Route::delete('{kb}', [KnowledgeBaseController::class, 'destroy'])->name('knowledge.destroy');

    Route::post('{kb}/items', [KbItemController::class, 'store'])->name('knowledge.items.store');
    Route::post('{kb}/items/upload', [KbItemController::class, 'upload'])->name('knowledge.items.upload');
    Route::post('{kb}/items/from-thread', [KbItemController::class, 'fromThread'])->name('knowledge.items.from-thread');
    Route::get('{kb}/items/{kbItem}', [KnowledgeBaseController::class, 'showItem'])->name('knowledge.items.show');
    Route::patch('{kb}/items/{kbItem}', [KbItemController::class, 'update'])->name('knowledge.items.update');
    Route::delete('{kb}/items/{kbItem}', [KbItemController::class, 'destroy'])->name('knowledge.items.destroy');
    Route::post('{kb}/items/{kbItem}/reindex', [KbItemController::class, 'reindex'])->name('knowledge.items.reindex');
    Route::get('{kb}/items/{kbItem}/download', [KbItemController::class, 'download'])->name('knowledge.items.download');

    Route::post('{kb}/grants', [KbGrantController::class, 'store'])->name('knowledge.grants.store');
    Route::patch('{kb}/grants/{member}', [KbGrantController::class, 'update'])->name('knowledge.grants.update');
    Route::delete('{kb}/grants/{member}', [KbGrantController::class, 'destroy'])->name('knowledge.grants.destroy');
    Route::post('{kb}/requests/{approval}/decide', [KbGrantController::class, 'decideRequest'])->name('knowledge.requests.decide');
});

Route::prefix('skills')->group(function () {
    Route::get('/', [SkillController::class, 'index'])->name('skills.index');
    Route::post('/', [SkillController::class, 'store'])->name('skills.store');
    Route::get('{skill}/versions/{skillVersion}', [SkillController::class, 'show'])->name('skills.versions.show');
    Route::post('{skill}/versions/{skillVersion}/approve', [SkillController::class, 'approve'])->name('skills.versions.approve');
    Route::post('{skill}/versions/{skillVersion}/reject', [SkillController::class, 'reject'])->name('skills.versions.reject');
    Route::post('versions/{skillVersion}/attach', [SkillController::class, 'attach'])->name('skills.versions.attach');
    Route::delete('versions/{skillVersion}/agents/{agent}', [SkillController::class, 'detach'])->name('skills.versions.detach');
});
