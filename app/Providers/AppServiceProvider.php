<?php

namespace App\Providers;

use App\Contracts\OtpSender;
use App\Services\Documents\Ocr\OcrEngine;
use App\Services\Documents\Ocr\OcrEngineFactory;
use App\Services\Otp\OtpSenderFactory;
use App\Services\Platform\Integrations\Integrations;
use App\Services\System\Probes\LiveSystemProbe;
use App\Services\System\Probes\SystemProbe;
use App\Support\PhoneNumber;
use App\Support\RateLimits;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Integrations::class);
        // Phase 19 (D7): the machine behind the health checks, backups and storage figures (tests bind a fake).
        $this->app->singleton(SystemProbe::class, LiveSystemProbe::class);
        // OTP delivery driver from config (development test adapter: "log").
        $this->app->bind(OtpSender::class, fn () => OtpSenderFactory::make(
            (string) config('legalworkspace.auth.otp.driver', 'log'),
        ));

        // Document OCR engine from config (Phase 06): tesseract-js | tesseract | none.
        $this->app->bind(OcrEngine::class, fn () => OcrEngineFactory::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Surface lazy-loading and mass-assignment mistakes during development.
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8));

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(RateLimits::perMinute('api'))
                ->by($request->user()?->id ?: $request->ip());
        });

        $this->configureAuthRateLimits();

        // Password reset emails link to the web app, not the API.
        ResetPassword::createUrlUsing(fn ($user, string $token) => config('legalworkspace.frontend.app_url')
            .'/reset-password?token='.urlencode($token).'&email='.urlencode((string) $user->getEmailForPasswordReset()));

        // `php artisan dev` runs server, queue and Reverb; add the scheduler.
        DevCommands::artisan('schedule:work', 'scheduler');

        // Phase 18 (D10): integration settings saved in the console take the place of the .env values.
        $this->app->booted(fn () => $this->app->make(Integrations::class)->apply());
    }

    private function configureAuthRateLimits(): void
    {
        $key = fn (Request $request, string $field) => mb_strtolower(trim((string) $request->input($field))).'|'.$request->ip();
        // Normalized, so "98765 43210" and "+919876543210" share one bucket.
        $phoneKey = fn (Request $request) => (PhoneNumber::normalize((string) $request->input('phone')) ?? (string) $request->input('phone')).'|'.$request->ip();

        // Limits are read per request so they follow the current configuration. Phase 19 (D5): every number comes from
        // App\Support\RateLimits (app settings group `rate_limits`; defaults = the numbers below Phase 19 used, config / .env included).
        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(RateLimits::perMinute('auth-login'))->by('login:'.$key($request, 'email')),
            Limit::perMinute(RateLimits::perMinute('auth-login', 'ip'))->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('auth-admin', fn (Request $request) => [
            Limit::perMinute(RateLimits::perMinute('auth-admin'))->by('admin:'.$key($request, 'email')),
            Limit::perHour(RateLimits::perHour('auth-admin', 'ip'))->by('admin-ip:'.$request->ip()),
        ]);

        // Phase 16: the Super Admin console API (per admin) and the re-authentication endpoint (per admin and IP).
        RateLimiter::for('admin-api', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('admin-api'))
            ->by('admin-api:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('admin-reauth', fn (Request $request) => [
            Limit::perMinute(RateLimits::perMinute('admin-reauth'))->by('admin-reauth:'.($request->user()?->id ?? $request->ip())),
            Limit::perHour(RateLimits::perHour('admin-reauth'))->by('admin-reauth-ip:'.$request->ip()),
        ]);
        // Phase 19 (docs/PHASE_19_PLAN.md): console two-factor codes, account sessions, crash reports from the website and the app.
        RateLimiter::for('admin-2fa', fn (Request $request) => [
            Limit::perMinute(RateLimits::perMinute('admin-2fa'))->by('admin-2fa:'.($request->user()?->id ?? $request->ip())),
            Limit::perHour(RateLimits::perHour('admin-2fa'))->by('admin-2fa-ip:'.$request->ip()),
        ]);
        RateLimiter::for('account-sessions', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('account-sessions'))->by('account-sessions:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('client-errors', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('client-errors'))->by('client-errors:'.$request->ip()));

        RateLimiter::for('auth-otp', fn (Request $request) => [
            Limit::perMinute(RateLimits::perMinute('auth-otp'))->by('otp:'.$phoneKey($request)),
            Limit::perMinute(RateLimits::perMinute('auth-otp', 'ip'))->by('otp-ip:'.$request->ip()),
        ]);

        RateLimiter::for('auth-register', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('auth-register'))->by('register:'.$request->ip()));

        RateLimiter::for('auth-password', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('auth-password'))->by('password:'.($request->user()?->id ?: $request->ip())));

        // Billing (Phase 11): checkout and sandbox payments per user, data export per user, webhooks per IP.
        RateLimiter::for('billing-checkout', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('billing-checkout'))->by('billing-checkout:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('billing-export', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('billing-export'))->by('billing-export:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('billing-webhooks', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('billing-webhooks'))->by('billing-webhooks:'.$request->ip()));

        // Document uploads, scans and new versions (Phase 06), per user.
        RateLimiter::for('documents-upload', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('documents-upload'))->by('documents:'.($request->user()?->id ?: $request->ip())));

        // Client portal invitation links (public lookup and accept).
        RateLimiter::for('invitations', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('invitations'))->by('invitation:'.$request->ip()));

        // Device push-token registration (Phase 07), per user.
        RateLimiter::for('push-tokens', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('push-tokens'))->by('push:'.($request->user()?->id ?: $request->ip())));

        // Sending invitation links (per advocate).
        RateLimiter::for('invitations-send', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('invitations-send'))->by('invitation-send:'.($request->user()?->id ?: $request->ip())));

        // Chamber invitations (Phase 08), per user.
        RateLimiter::for('chamber-invitations', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('chamber-invitations'))->by('chamber-invite:'.($request->user()?->id ?: $request->ip())));

        // AI chat turns (Phase 09), per user; usage limits are separate (AiUsage).
        RateLimiter::for('ai-chat', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('ai-chat'))->by('ai-chat:'.($request->user()?->id ?: $request->ip())));

        // Court tracker (Phase 12): board reports, new courts and rooms, provider refreshes and connection tests, per user.
        RateLimiter::for('court-report', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('court-report'))->by('court-report:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('court-directory', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('court-directory'))->by('court-directory:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('court-refresh', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('court-refresh'))->by('court-refresh:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('court-test', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('court-test'))->by('court-test:'.($request->user()?->id ?: $request->ip())));

        // Advocate network and client fees (Phase 13), per user. The daily limits on connection
        // requests and referrals are separate (config legalworkspace.network).
        RateLimiter::for('network-search', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('network-search'))->by('network-search:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('network-write', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('network-write'))->by('network-write:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('finance-export', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('finance-export'))->by('finance-export:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('finance-remind', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('finance-remind'))->by('finance-remind:'.($request->user()?->id ?: $request->ip())));

        // Phase 14: messaging, groups, community and reports (per account).
        RateLimiter::for('chat-send', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('chat-send'))->by('chat-send:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('chat-typing', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('chat-typing'))->by('chat-typing:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('chat-write', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('chat-write'))->by('chat-write:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('community-write', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('community-write'))->by('community-write:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('reports', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('reports'))->by('reports:'.($request->user()?->id ?: $request->ip())));

        // AI connection tests (Phase 09).
        RateLimiter::for('ai-test', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('ai-test'))->by('ai-test:'.($request->user()?->id ?: $request->ip())));

        // Email verification codes (Phase 09).
        RateLimiter::for('email-verification', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('email-verification'))->by('email-code:'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('email-verify', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('email-verify'))->by('email-verify:'.($request->user()?->id ?: $request->ip())));

        // Universal search (Phase 15): the clients debounce typing; this caps scripted use.
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(RateLimits::perMinute('search'))
            ->by('search:'.($request->user()?->id ?: $request->ip())));
    }
}
