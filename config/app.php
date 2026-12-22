<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

use App\Support\Origins;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | The dashboard's address, for what has no request to read it from: an
    | email, a command, a passkey. Blank, it follows DOCUP_APP_HOST, so an
    | installation states its hostname once (RM-387). Set it only when readers
    | reach the dashboard at an address the hostname does not give, such as a
    | port of your own.
    |
    */

    'url' => Origins::dashboardUrl(env('APP_URL'), env('DOCUP_APP_HOST'), env('DOCUP_HTTP_PORT')),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    /*
     * 🛑 AEAD, not CBC-plus-HMAC (ASVS 5.0.0 V11.3.2).
     *
     * Laravel's default is AES-256-CBC, which it uses in encrypt-then-MAC with
     * HMAC-SHA256 — sound, and enough for V11.3.3. V11.3.2 asks for an
     * approved cipher and MODE, naming AES-GCM, and there is no reason to ship
     * the weaker arrangement when the stronger one is a string.
     *
     * What this governs is NARROW and worth stating, because the obvious
     * reading is wrong: nothing DocUp seals itself goes through Laravel's
     * encrypter. `App\Credentials\EnvelopeCipher` is XChaCha20-Poly1305 with
     * per-record data keys and record-bound AAD, for the reasons its own
     * docblock gives. This setting governs Laravel's framework-level
     * encryption only — encrypted cookies and the session payload.
     *
     * 🛑 Changing it invalidates existing cookies: a CBC payload carries a
     * `mac` and a GCM payload carries a `tag`, so the encrypter cannot read
     * the other's. Signed-in sessions are dropped once, at the upgrade that
     * takes this change, and readers re-authenticate. That is the entire cost,
     * it is paid once, and it is cheapest before 1.0, which is why it is paid
     * then rather than later, with installations in the field.
     *
     * The key length is unchanged: both ciphers want 32 bytes, so no
     * APP_KEY rotation is involved.
     */
    'cipher' => 'AES-256-GCM',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
