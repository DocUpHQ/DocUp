<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Auth\TwoFactor\ConfirmTwoFactor;
use App\Auth\TwoFactor\DisableTwoFactor;
use App\Auth\TwoFactor\EnableTwoFactor;
use App\Auth\TwoFactor\RegenerateRecoveryCodes;
use App\Branding\CredentialPageBranding;
use App\Credentials\EnvelopeCipher;
use App\Credentials\EnvelopeEncrypter;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Responses\SignedOut;
use App\Http\Responses\SignedOutResponse;
use App\Http\Responses\StepUpConfirmedResponse;
use App\Http\Responses\UniformFailedPasswordResetResponse;
use App\Http\Responses\UniformPasswordResetLinkResponse;
use App\Models\User;
use App\Support\LimiterAddress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;

/**
 * Wires Fortify to DocUp's Inertia front end (§8.13.3–§8.13.5).
 *
 * 🛑 **Fortify owns `/login` and `/user/confirm-password`, not routes/web.php.**
 *
 * A `/login` of the application's own beside Fortify's would put two
 * routes named `login` live at once, so `route('login')` would resolve to
 * whichever was registered last — and the §8.13.3 and §8.13.5 middleware
 * both redirect by name. `password.confirm`, which step-up redirects to,
 * has the same exposure. Duplicate route names do not error in Laravel;
 * they just make the destination a matter of registration order, which is
 * the worst kind of bug to have in an authentication path.
 *
 * So the routes are Fortify's and the *views* are ours, supplied through the
 * callbacks below. Fortify keeps the POST handlers — the password check, the
 * throttling, the two-factor challenge — which is the entire reason for using
 * it rather than hand-rolling §8.13.5.
 */
final class FortifyServiceProvider extends ServiceProvider
{
    /**
     * RM-171 (S1-08): failed sign-ins one account may take in an hour, from
     * every address together, before it is held.
     */
    public const ACCOUNT_FAILURES_PER_HOUR = 20;

    /**
     * How long a client that signed in to an account is exempt from that
     * account's limit (RM-171).
     */
    public const KNOWN_CLIENT_DAYS = 30;

    /** Bind Fortify's actions and responses to DocUp's, and register its views. */
    public function boot(): void
    {
        /*
         * No createUsersUsing(): registration is disabled in config/fortify.php
         * because §8.2.4 makes invitations the way people join a self-hosted
         * installation. Registering a handler for a feature that is off would
         * suggest the route exists.
         */
        // 🛑 §9.1.7, RM-291: sealed in an envelope, so a key rotation reaches
        // the two-step secrets too. Under the framework's own encrypter,
        // retiring the old APP_KEY locks out everyone who has them.
        Fortify::encryptUsing(new EnvelopeEncrypter(EnvelopeCipher::twoFactorAad()));

        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);

        // RM-67 (S1-05): one answer to a reset-link request, known address or
        // not. Bound to both contracts so the two outcomes cannot drift apart.
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);
        $this->app->singleton(SuccessfulPasswordResetLinkRequestResponse::class, UniformPasswordResetLinkResponse::class);

        // RM-690: and one answer to a failed reset, so the token form is not that oracle either.
        $this->app->bind(FailedPasswordResetResponse::class, UniformFailedPasswordResetResponse::class);

        // RM-68 (S1-07): a confirmed password restarts §8.13.5's step-up clock.
        $this->app->singleton(PasswordConfirmedResponse::class, StepUpConfirmedResponse::class);

        // RM-330: signing out lands on the sign-in page, which says so.
        $this->app->singleton(LogoutResponse::class, SignedOutResponse::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        /*
         * §8.22.4: each two-factor change commits in one transaction with its
         * audit event. Fortify's controllers take these actions by injection,
         * so binding DocUp's subclasses is enough to wrap them.
         */
        $this->app->bind(EnableTwoFactorAuthentication::class, EnableTwoFactor::class);
        $this->app->bind(ConfirmTwoFactorAuthentication::class, ConfirmTwoFactor::class);
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTwoFactor::class);
        $this->app->bind(GenerateNewRecoveryCodes::class, RegenerateRecoveryCodes::class);

        $this->registerViews();
        $this->registerRateLimiters();
    }

    /**
     * Inertia responses for Fortify's GET routes.
     *
     * Fortify defaults to `view('auth.login')`, which this application does not
     * have — it is Inertia, not Blade. Without these callbacks every
     * authentication page would 500 on a missing view, and the first time
     * anyone noticed would be a locked-out operator.
     *
     * 🛑 **Every one of these is a page that accepts credentials, so every one
     * carries §8.14.12's installation branding and nothing else.**
     *
     * > "Pages that accept credentials MUST carry **no project or organisation
     * > branding**. All authentication MUST redirect to the dashboard host with
     * > installation branding only, so a tenant-controlled domain can never
     * > present a DocUp-styled login form."
     *
     * {@see CredentialPageBranding::resolve()} takes no arguments, which is how
     * that holds without anybody having to remember it: there is no tenant
     * these callbacks could pass even if one were in scope.
     */
    private function registerViews(): void
    {
        /*
         * Resolved inside the callback rather than here, because exactly one
         * of the five runs per request and `registerViews()` runs at boot —
         * resolving a theme during service registration would put a database
         * read in front of every artisan command.
         */
        $branding = static fn (): array => CredentialPageBranding::resolve()->toProps();

        Fortify::loginView(fn () => Inertia::render('Auth/Login', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => $branding(),
            'locale' => app()->getLocale(),
            // §9.5.2: every user-visible string comes from a message file.
            't' => __('auth.login', [
                'minutes' => EnforceSessionLifetime::IDLE_MINUTES,
                'hours' => EnforceSessionLifetime::ABSOLUTE_HOURS,
            ]),
            // Fortify's own notices, such as "your password has been reset".
            'status' => session('status'),
            // RM-330, RM-344: why the last session ended, if it just did.
            'signedOut' => SignedOut::reason(request()),
        ]));

        // §8.13.5 step-up lands here.
        Fortify::confirmPasswordView(fn () => Inertia::render('Auth/ConfirmPassword', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => $branding(),
            't' => __('auth.confirm'),
        ]));

        // §8.13.4: the TOTP challenge after a correct password.
        Fortify::twoFactorChallengeView(fn () => Inertia::render('Auth/TwoFactorChallenge', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => $branding(),
            't' => __('auth.two_factor'),
        ]));

        Fortify::requestPasswordResetLinkView(fn () => Inertia::render('Auth/ForgotPassword', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => $branding(),
            't' => __('auth.forgot'),
            'status' => session('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('Auth/ResetPassword', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => $branding(),
            't' => __('auth.reset'),
            'token' => $request->route('token'),
            'email' => $request->string('email')->toString(),
        ]));
    }

    private function registerRateLimiters(): void
    {
        /*
         * 🛑 Keyed on the submitted username AND the IP, not on one or the
         * other. Keyed on IP alone, one office behind a single address locks
         * itself out; keyed on username alone, an attacker locks a known
         * account out at will, which turns a brute-force defence into a
         * denial-of-service tool pointed at whoever they choose.
         */
        RateLimiter::for('login', function (Request $request): array {
            /*
             * 🛑 §8.12.23: an address given as a list is keyed as none, so it
             * reaches the form's own validation error. This runs before Fortify
             * validates the request, and a `(string)` cast of `email[]=x` is
             * "Array to string conversion", which Laravel answers with a 500.
             */
            $submitted = $request->input(Fortify::username());
            $username = Str::transliterate(Str::lower(is_string($submitted) ? $submitted : ''));
            $limits = [Limit::perMinute(5)->by($username.'|'.LimiterAddress::of($request->ip()))];

            /*
             * 🛑 RM-171 (S1-08): and per ACCOUNT, across every address. The
             * limit above gives a password spray spread over many addresses
             * five guesses a minute per address per account.
             *
             * The trade-off the comment above warns about is real, and RM-172
             * (S1-14) is that trap sprung on the reader side: an account-wide
             * limit is one a stranger can trip. So it counts only FAILED
             * attempts (a correct password, signed in or waiting at the TOTP
             * challenge, is not a guess); a client that has signed in to the
             * account before is never held by it; and tripping it is logged,
             * so an operator learns the account is under attack rather than
             * hearing it from its owner.
             */
            // The exact address, not its /64: being known widens what a client may do.
            $known = 'login-known|'.hash('sha256', $username.'|'.$request->ip());

            if (Cache::has($known)) {
                return $limits;
            }

            $limits[] = Limit::perHour(self::ACCOUNT_FAILURES_PER_HOUR)
                ->by('account|'.$username)
                ->after(static function () use ($known, $username): bool {
                    /*
                     * 🛑 The request's session, never the `session()` helper:
                     * Larastan types the helper by building the default
                     * driver, which is the ENCRYPTED store, and CI analyses
                     * with no application key — the same failure
                     * UpdateUserProfileInformation records.
                     */
                    $request = request();

                    /*
                     * 🛑 A good attempt is one that signed in, or reached the
                     * code page, as THIS account (RM-628, §8.13.3). Any signed-in
                     * or half-signed-in session counted: an attacker stopped at
                     * their own code page could guess at a victim's password
                     * uncounted, and have every guess mark them as a known
                     * client of the victim's account for thirty days.
                     */
                    $pending = $request->hasSession() ? $request->session()->get('login.id') : null;
                    $account = Auth::user() ?? (is_scalar($pending) ? User::query()->whereKey($pending)->first() : null);

                    if ($account instanceof User && Str::transliterate(Str::lower($account->email)) === $username) {
                        Cache::put($known, true, now()->addDays(self::KNOWN_CLIENT_DAYS));

                        return false;
                    }

                    return true;
                })
                ->response(static function (Request $request, array $headers) use ($username): never {
                    Log::warning('Dashboard sign-in held for one account after repeated failures (RM-171).', [
                        'account' => hash('sha256', $username),
                    ]);

                    throw ValidationException::withMessages([
                        Fortify::username() => [(string) __('auth.throttle', [
                            'seconds' => (int) ($headers['Retry-After'] ?? 3600),
                        ])],
                    ])->status(429);
                });

            return $limits;
        });

        /*
         * The two-factor challenge is keyed on the pending login id, which
         * exists only in the session between a correct password and a correct
         * code. Six-digit codes are brute-forceable in a way passwords are not
         * — 5 attempts a minute against a million possibilities is the whole
         * defence.
         */
        RateLimiter::for('two-factor', function (Request $request): Limit {
            return Limit::perMinute(5)->by((string) $request->session()->get('login.id'));
        });

        /*
         * Passkeys are disabled pending §18 (see config/fortify.php), but the
         * limiter is registered anyway: Fortify resolves it when the feature is
         * enabled, and a missing limiter then fails at the first attempt rather
         * than at configuration time. Cheap insurance against enabling the
         * feature and discovering the gap in production.
         */
        RateLimiter::for('passkeys', function (Request $request): Limit {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                (is_string($credentialId) && $credentialId !== '' ? $credentialId : $request->session()->getId())
                .'|'.LimiterAddress::of($request->ip())
            );
        });
    }
}
