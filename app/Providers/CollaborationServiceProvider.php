<?php

namespace App\Providers;

use App\Http\Controllers\Collaboration\InviteController;
use App\Models\User;
use App\Notifications\NewSignInNotification;
use App\Services\Collaboration\WebPushSender;
use App\Services\Governance\PushSender;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Bindings, listeners and public routes owned by the Collaboration slice.
 */
class CollaborationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PushSender::class, WebPushSender::class);
    }

    public function boot(): void
    {
        Event::listen(Login::class, [$this, 'recordLogin']);

        // Invitation acceptance is public (no session yet).
        Route::middleware('web')->group(function () {
            Route::get('invite/{token}', [InviteController::class, 'show'])->name('invite.show');
            Route::post('invite/{token}', [InviteController::class, 'accept'])
                ->middleware('throttle:10,1')->name('invite.accept');
        });
    }

    /** Update last-login data and email a short notice when the IP differs from the previous sign-in. */
    public function recordLogin(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }
        $ip = request()->ip();
        $previous = $user->last_login_ip;
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $ip])->saveQuietly();

        if ($previous && $ip && $previous !== $ip) {
            try {
                $user->notify(new NewSignInNotification($ip, (string) request()->userAgent()));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
