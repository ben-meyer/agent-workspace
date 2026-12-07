<?php

namespace App\Providers;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\KbItem;
use App\Models\KnowledgeBase;
use App\Services\Governance\ApprovalService;
use App\Services\Knowledge\ChannelShareGuard;
use App\Services\Knowledge\Console\ReindexKnowledgeCommand;
use App\Services\Knowledge\Embedder;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Knowledge\MemoryKb;
use App\Services\Knowledge\SkillLibrary;
use App\Services\Messaging\MessagePoster;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings, approval handlers and hooks owned by the Knowledge slice.
 */
class KnowledgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Embedder::class);
        $this->app->singleton(KnowledgeService::class);
        $this->app->singleton(SkillLibrary::class);
    }

    public function boot(): void
    {
        // Also readable as config('workspace.knowledge.*').
        config(['workspace.knowledge' => config('knowledge')]);

        $this->commands([ReindexKnowledgeCommand::class]);

        // {kb} resolves by id or slug; {kbItem} by id.
        Route::bind('kb', fn (string $value) => ctype_digit($value)
            ? KnowledgeBase::findOrFail((int) $value)
            : KnowledgeBase::where('slug', $value)->firstOrFail());
        Route::bind('kbItem', fn (string $value) => KbItem::findOrFail((int) $value));

        // Every agent gets a private memory KB.
        Agent::created(fn (Agent $agent) => MemoryKb::ensureFor($agent));

        // Approval handlers.
        $approvals = $this->app->make(ApprovalService::class);
        $approvals->handle(Approval::KB_ACCESS, ChannelShareGuard::handleAccess(...));
        $approvals->handle(Approval::KB_SHARE, ChannelShareGuard::handleShare(...));

        // Channel-sharing warning: hold agent posts that quote KB content people in the channel can't see.
        MessagePoster::holdUsing(fn ($message, $run) => ChannelShareGuard::check($message, $run));
    }
}
