<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Logging\SentryEvents;
use App\Operations\ReleaseLine;

/*
|------------------------------------------------------------------------------
| Error reporting to Sentry (SPEC 15.1, RM-375)
|------------------------------------------------------------------------------
| 🛑 Off unless the operator sets DOCUP_SENTRY_DSN. SPEC 8.22.12's rule for
| anything that leaves an installation is that the operator turns it on, and
| with no DSN the SDK has no destination: nothing is sent.
|
| 🛑 This file names EVERY top-level key the package's own config file has.
| Laravel merges a package's defaults one level deep, so a key left out here
| comes back from `vendor/sentry/sentry-laravel/config/sentry.php` together
| with its `SENTRY_*` environment variable — and an operator who exported
| `SENTRY_TRACES_SAMPLE_RATE` for another application on the same host would
| quietly turn tracing on here. Every value below is a constant or a
| `DOCUP_SENTRY_*` variable, so `.env.example` lists all of them
| (`ConfigurationReferenceTest`).
|
| Errors only. Tracing, profiling, Sentry's log and metrics products and the
| breadcrumbs that copy log lines, SQL, cache keys and command arguments are
| off: each would carry data out of the installation that the redaction in
| {@see SentryEvents} was not written to see.
*/

return [

    'dsn' => env('DOCUP_SENTRY_DSN') ?: null,

    /*
     * The installation's own release stamp, so an event names the code that
     * threw it. Read from the tree as `docup.release` is (RM-261), and not
     * through `config()`, which may not hold that file yet while this one loads.
     */
    'release' => ReleaseLine::stampIn(base_path('RELEASE')),

    // Empty means the application's environment, as the SDK does.
    'environment' => env('DOCUP_SENTRY_ENVIRONMENT') ?: null,

    'org_id' => null,

    // Every error, not a sample: an operator reads these one at a time.
    'sample_rate' => 1.0,

    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,
    'strict_trace_continuation' => false,
    'enable_logs' => false,
    'enable_metrics' => false,
    'log_flush_threshold' => null,
    'logs_channel_level' => 'error',

    // 🛑 No IP address, cookie, user or request body is collected.
    'send_default_pii' => false,
    'max_request_body_size' => 'never',

    /*
     * The SDK's newer switches for the same thing, every one off. Left null,
     * the SDK reads `send_default_pii` above; set, it ignores it, so naming
     * them here means a future default cannot turn one back on. The browser
     * SDK's equivalent defaulted user data ON (RM-376), which is why.
     */
    'data_collection' => [
        'user_info' => false,
        'cookies' => ['mode' => 'off'],
        'http_headers' => ['request' => ['mode' => 'off'], 'response' => ['mode' => 'off']],
        'http_bodies' => [],
        'url_query_params' => ['mode' => 'off'],
        'gen_ai' => ['inputs' => false, 'outputs' => false],
        'database_query_data' => false,
        'queues' => false,
        'stack_frame_variables' => ['mode' => 'off'],
        'frame_context_lines' => 5,
    ],

    /*
     * 🛑 The one place an event is cleaned before it leaves: tokens,
     * credentials, email addresses, query strings and real URL paths.
     * A callable array, so the configuration still caches.
     */
    'before_send' => [SentryEvents::class, 'scrub'],
    'before_breadcrumb' => [SentryEvents::class, 'scrubBreadcrumb'],

    'ignore_transactions' => [],

    /*
     * The package prints a hint at the end of console commands when it sees
     * a coding agent's environment variable. Setup is done; say so.
     */
    'agent_setup_complete' => true,

    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        // The job's class name only; its payload is not recorded.
        'queue_info' => true,
        // A command line can carry a value typed after `--token=`.
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    'crons' => [
        'monitor_scheduled_tasks' => false,
        'exclude_scheduled_tasks' => [],
    ],

    'tracing' => [
        'queue_job_transactions' => false,
        'queue_jobs' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'sql_origin' => false,
        'sql_origin_threshold_ms' => 100,
        'views' => false,
        'livewire' => false,
        'http_client_requests' => false,
        'http_client_requests_origin' => false,
        'http_client_requests_origin_threshold_ms' => 250,
        'cache' => false,
        'redis_commands' => false,
        'redis_origin' => false,
        'notifications' => false,
        'missing_routes' => false,
        'continue_after_response' => false,
        'gen_ai' => false,
        'gen_ai_invoke_agent' => false,
        'gen_ai_chat' => false,
        'gen_ai_execute_tool' => false,
        'gen_ai_embeddings' => false,
        'gen_ai_evaluate' => false,
        'default_integrations' => false,
    ],

];
