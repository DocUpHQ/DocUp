<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

use App\Readers\ReaderCookies;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Session Driver
    |--------------------------------------------------------------------------
    |
    | This option determines the default session driver that is utilized for
    | incoming requests. Laravel supports a variety of storage options to
    | persist session data. Database storage is a great default choice.
    |
    | Supported: "file", "cookie", "database", "memcached",
    |            "redis", "dynamodb", "array"
    |
    */

    'driver' => env('SESSION_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Session Lifetime
    |--------------------------------------------------------------------------
    |
    | Here you may specify the number of minutes that you wish the session
    | to be allowed to remain idle before it expires. If you want them
    | to expire immediately when the browser is closed then you may
    | indicate that via the expire_on_close configuration option.
    |
    */

    // 🛑 SPEC 8.13.3: a 12-hour ABSOLUTE lifetime. The 15-minute idle timeout
    // is a separate control and lives in EnforceSessionLifetime, because
    // Laravel's single `lifetime` is an idle timeout that each request renews —
    // on its own it would let a session live for ever as long as somebody kept
    // clicking.
    'lifetime' => (int) env('SESSION_LIFETIME', 720),

    'expire_on_close' => env('SESSION_EXPIRE_ON_CLOSE', false),

    /*
    |--------------------------------------------------------------------------
    | Session Encryption
    |--------------------------------------------------------------------------
    |
    | This option allows you to easily specify that all of your session data
    | should be encrypted before it's stored. All encryption is performed
    | automatically by Laravel and you may use the session like normal.
    |
    */

    // Encrypted at rest in the store: the payload carries whatever the session
    // held, and SPEC 8.22.7 classifies it as personal data.
    'encrypt' => env('SESSION_ENCRYPT', true),

    /*
    |--------------------------------------------------------------------------
    | Session File Location
    |--------------------------------------------------------------------------
    |
    | When utilizing the "file" session driver, the session files are placed
    | on disk. The default storage location is defined here; however, you
    | are free to provide another location where they should be stored.
    |
    */

    'files' => storage_path('framework/sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Connection
    |--------------------------------------------------------------------------
    |
    | When using the "database" or "redis" session drivers, you may specify a
    | connection that should be used to manage these sessions. This should
    | correspond to a connection in your database configuration options.
    |
    */

    'connection' => env('SESSION_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Table
    |--------------------------------------------------------------------------
    |
    | When using the "database" session driver, you may specify the table to
    | be used to store sessions. Of course, a sensible default is defined
    | for you; however, you're welcome to change this to another table.
    |
    */

    'table' => env('SESSION_TABLE', 'sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Cache Store
    |--------------------------------------------------------------------------
    |
    | When using one of the framework's cache driven session backends, you may
    | define the cache store which should be used to store the session data
    | between requests. This must match one of your defined cache stores.
    |
    | Affects: "dynamodb", "memcached", "redis"
    |
    */

    'store' => env('SESSION_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Session Sweeping Lottery
    |--------------------------------------------------------------------------
    |
    | Some session drivers must manually sweep their storage location to get
    | rid of old sessions from storage. Here are the chances that it will
    | happen on a given request. By default, the odds are 2 out of 100.
    |
    */

    'lottery' => [2, 100],

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Name
    |--------------------------------------------------------------------------
    |
    | Here you may change the name of the session cookie that is created by
    | the framework. Typically, you should not need to change this value
    | since doing so does not grant a meaningful security improvement.
    |
    */

    /*
    | 🛑 SPEC 8.13.3: the `__Host-` prefix.
    |
    | A browser accepts a `__Host-` cookie only when it is Secure, has no
    | Domain attribute and has Path=/. That makes it unforgeable by a sibling
    | subdomain: without the prefix, anything able to set a cookie on a sibling
    | host can set one scoped to the parent domain and have it sent here. §8.1.4
    | already separates the dashboard and documentation origins; this stops the
    | attack within the dashboard's own domain tree.
    |
    | The three settings are one decision — `secure` above and `domain` below
    | are not independent choices. A `__Host-` cookie with a Domain attribute is
    | silently dropped by the browser, which presents as "login does nothing".
    |
    | 🛑 §12.4 names it `__Host-docup_session`, so the name comes from the one
    | table and from nowhere else: not from SESSION_COOKIE, where a value
    | without the prefix would drop `__Host-` with nothing to notice, and not
    | from APP_NAME, which made it `__Host-docup-session` here and something
    | else again on any installation that renamed itself.
    */
    'cookie' => ReaderCookies::DASHBOARD,

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Path
    |--------------------------------------------------------------------------
    |
    | The session cookie path determines the path for which the cookie will
    | be regarded as available. Typically, this will be the root path of
    | your application, but you're free to change this when necessary.
    |
    */

    // 🛑 RM-160 (O-17): pinned, not read from the environment, like the name
    // above. `__Host-` requires Secure, Path=/ and no Domain, and §8.13.3 fixes
    // the rest. An environment variable here was a second way to weaken the
    // dashboard's cookie, outside the unsafe-modes registry (§8.22.11).
    'path' => '/',

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Domain
    |--------------------------------------------------------------------------
    |
    | This value determines the domain and subdomains the session cookie is
    | available to. By default, the cookie will be available to the root
    | domain without subdomains. Typically, this shouldn't be changed.
    |
    */

    // 🛑 Pinned for RM-160; see the cookie path above.
    'domain' => null,

    /*
    |--------------------------------------------------------------------------
    | HTTPS Only Cookies
    |--------------------------------------------------------------------------
    |
    | By setting this option to true, session cookies will only be sent back
    | to the server if the browser has a HTTPS connection. This will keep
    | the cookie from being sent to you when it can't be done securely.
    |
    */

    // 🛑 SPEC 8.13.3: Secure, always. Defaulting to null lets Laravel decide
    // from the request, so a single plain-HTTP request would hand out a
    // non-Secure cookie. A `__Host-` prefixed cookie is REJECTED by browsers
    // without this, so the two settings are one decision.
    // 🛑 Pinned for RM-160; see the cookie path above.
    'secure' => true,

    /*
    |--------------------------------------------------------------------------
    | HTTP Access Only
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will prevent JavaScript from accessing the
    | value of the cookie and the cookie will only be accessible through
    | the HTTP protocol. It's unlikely you should disable this option.
    |
    */

    // 🛑 Pinned for RM-160; see the cookie path above.
    'http_only' => true,

    /*
    |--------------------------------------------------------------------------
    | Same-Site Cookies
    |--------------------------------------------------------------------------
    |
    | This option determines how your cookies behave when cross-site requests
    | take place, and can be used to mitigate CSRF attacks. By default, we
    | will set this value to "lax" to permit secure cross-site requests.
    |
    | See: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie#samesitesamesite-value
    |
    | Supported: "lax", "strict", "none", null
    |
    */

    // SPEC 8.13.3: Lax, not Strict. Strict would break the §18.10 return
    // journey from the dashboard to the documentation origin, which is a
    // top-level 302 the cookie must survive.
    // 🛑 Pinned for RM-160; see the cookie path above.
    'same_site' => 'lax',

    /*
    |--------------------------------------------------------------------------
    | Partitioned Cookies
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will tie the cookie to the top-level site for
    | a cross-site context. Partitioned cookies are accepted by the browser
    | when flagged "secure" and the Same-Site attribute is set to "none".
    |
    */

    // 🛑 Pinned for RM-160; see the cookie path above.
    'partitioned' => false,

    /*
    |--------------------------------------------------------------------------
    | Session Serialization
    |--------------------------------------------------------------------------
    |
    | This value controls the serialization strategy for session data, which
    | is JSON by default. Setting this to "php" allows the storage of PHP
    | objects in the session but can make an application vulnerable to
    | "gadget chain" serialization attacks if the APP_KEY is leaked.
    |
    | Supported: "json", "php"
    |
    */

    'serialization' => 'json',

];
