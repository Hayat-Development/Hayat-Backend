<?php

namespace App\Providers;

use App\Support\Digits;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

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
        if ($this->app->environment('production', 'demo')) {
            URL::forceScheme('https');
        }

        Mail::extend('brevo', function (array $config) {
            $client = HttpClient::create([
                'timeout' => (float) ($config['timeout'] ?? 10),
            ]);

            return (new BrevoTransportFactory(null, $client))->create(new Dsn(
                'brevo+api',
                'default',
                (string) ($config['key'] ?? ''),
            ));
        });

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)
            ->by((string) $request->ip()));

        RateLimiter::for('login', function (Request $request) {
            $login = str_contains((string) $request->input('login'), '@')
                ? mb_strtolower(trim((string) $request->input('login')))
                : Digits::normalize((string) $request->input('login'));

            return Limit::perMinute(5)->by(hash('sha256', $login.'|'.$request->ip()));
        });

        RateLimiter::for('verify-email', fn (Request $request) => Limit::perMinute(5)
            ->by(hash('sha256', (string) $request->input('challenge_id').'|'.$request->ip())));

        RateLimiter::for('resend-verification', fn (Request $request) => [
            Limit::perMinute(1)->by(hash('sha256', (string) $request->input('challenge_id').'|'.$request->ip())),
            Limit::perHour(5)->by(hash('sha256', (string) $request->input('challenge_id').'|'.$request->ip())),
        ]);

        RateLimiter::for('forgot-password', fn (Request $request) => Limit::perHour(3)
            ->by(hash('sha256', mb_strtolower(trim((string) $request->input('email'))).'|'.$request->ip())));

        RateLimiter::for('reset-password', fn (Request $request) => Limit::perHour(5)
            ->by((string) $request->ip()));

        RateLimiter::for('donor-email-send', fn (Request $request) => [
            Limit::perMinute(1)->by('minute:'.$request->user()->id),
            Limit::perHour(5)->by('hour:'.$request->user()->id),
        ]);
    }
}
