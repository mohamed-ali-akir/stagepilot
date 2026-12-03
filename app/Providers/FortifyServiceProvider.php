<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Closure;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // « Mot de passe oublié »: an unknown address (or one that already asked a minute ago) gets the same answer
        // as a known one. Otherwise the form tells anybody which email addresses have an account.
        $this->app->bind(
            FailedPasswordResetLinkRequestResponse::class,
            fn () => new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT),
        );
        // Same reason on the new password form: « aucun utilisateur » and « jeton invalide » were two different
        // answers. A refused reset is always answered « jeton invalide ».
        $this->app->bind(
            FailedPasswordResetResponseContract::class,
            fn () => new FailedPasswordResetResponse(Password::INVALID_TOKEN),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureEmailLinks();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn () => view('livewire.auth.login'));
        Fortify::verifyEmailView(fn () => view('livewire.auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('livewire.auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('livewire.auth.confirm-password'));
        Fortify::registerView(fn () => view('livewire.auth.register'));
        Fortify::resetPasswordView(fn () => view('livewire.auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('livewire.auth.forgot-password'));
    }

    /**
     * The links written in the emails (new password, address confirmation) always start with APP_URL.
     * By default Laravel builds them from the Host header of the request, which the visitor chooses: a request
     * sent with another Host would email the student a link to that other site, with the reset token in it.
     */
    private function configureEmailLinks(): void
    {
        ResetPassword::createUrlUsing(fn (User $user, string $token): string => self::withSiteAddress(
            fn (): string => route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]),
        ));

        // This link is signed, and the signature is checked against the address the application sees when the
        // click comes back. Behind a proxy that hides HTTPS, that address is http://…: the link is therefore
        // signed for the address of this request, then written with APP_URL. With a forged Host header the
        // signature matches nothing on the real site, and the link simply does not work.
        VerifyEmail::createUrlUsing(function (User $user): string {
            $signed = URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes((int) config('auth.verification.expire', 60)),
                // Fortify's VerifyEmailRequest compares this value with the same sha1: it only names the address the
                // link was sent to. What protects the link is its signature (HMAC-SHA256), not this hash.
                // nosemgrep
                ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
            );

            return rtrim((string) config('app.url'), '/').Str::after($signed, rtrim(URL::to('/'), '/'));
        });
    }

    /**
     * Builds a URL with APP_URL as its root, then lets the rest of the request use its own address again.
     *
     * @param  Closure(): string  $build
     */
    private static function withSiteAddress(Closure $build): string
    {
        $site = (string) config('app.url');
        URL::forceRootUrl($site);
        // the scheme too (https): it would otherwise follow the request
        URL::forceScheme(parse_url($site, PHP_URL_SCHEME) ?: null);
        try {
            return $build();
        } finally {
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // sign-up, « mot de passe oublié » and new password (ThrottleAccountForms): 6 a minute per form and per visitor
        RateLimiter::for('account-forms', function (Request $request) {
            return Limit::perMinute(6)->by($request->route()?->getName().'|'.$request->ip());
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
