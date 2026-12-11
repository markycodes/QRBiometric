<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('registration', function (Request $request): Limit {
            $email = mb_strtolower(trim((string) $request->input('email', '')));
            $key = hash('sha256', $email.'|'.$request->ip());

            return Limit::perMinutes(15, 10)->by($key);
        });

        ResetPassword::createUrlUsing(function (object $user, string $token): string {
            return url('/?'.http_build_query([
                'reset_token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]));
        });
    }
}
