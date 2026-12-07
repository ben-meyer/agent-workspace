<?php

namespace App\Providers;

use App\Services\Governance\ApprovalService;
use App\Services\Governance\Notifier;
use App\Services\Governance\NullPushSender;
use App\Services\Governance\PushSender;
use App\Services\Messaging\MessagePoster;
use App\Services\Orchestration\RunManager;
use App\Services\Orchestration\WakeDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Core governance & orchestration services are singletons so handler registries persist.
        $this->app->singleton(ApprovalService::class);
        $this->app->singleton(Notifier::class);
        $this->app->singletonIf(PushSender::class, NullPushSender::class);
        $this->app->singleton(MessagePoster::class);
        $this->app->singleton(WakeDispatcher::class);
        $this->app->singleton(RunManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
