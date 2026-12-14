<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    /*
    | RM-24 (O-03): the landing page after sign-in. 🛑 §9.5.2: every
    | user-visible string comes from a message file.
    */
    'home' => [
        'title' => 'Your organisations',
        'intro' => 'Choose an organisation to open its projects.',
        'empty' => 'You do not hold a role in any organisation yet. An administrator of one can invite you.',
        'open' => 'Open projects',
        'sign_out' => 'Sign out',
    ],

    /*
    | One project's page (RM-71, §9.5.2).
    */
    'project' => [
        'nav_label' => 'Project settings',
        'nav_access' => 'Access',
        'nav_search' => 'Search',
        'nav_policy_simulator' => 'Policy simulator',
        'nav_analytics' => 'Analytics',
        'nav_theme' => 'Theme',
        'nav_reader_chrome' => 'Reader chrome',
        'visibility' => 'Visibility',
        'inherits_roles' => 'Inherits organisation roles',
        'yes' => 'yes',
        'no' => 'no',
        'builds' => 'Builds',
        'no_builds' => 'No builds yet.',
        'col_version' => 'Version',
        'col_state' => 'State',
        'col_queue' => 'Queue',
        'col_started' => 'Started',
        'queue_position' => 'position :position, :running running; starts in :wait',
        'wait_unknown' => 'unknown until a build of this version has finished',
        'wait_under_minute' => 'under a minute',
        'wait_one_minute' => 'about a minute',
        'wait_minutes' => 'about :minutes minutes',
        'composition' => 'Composition',
        'mount_version' => 'Version',
        'mounted_at' => 'Mounted at',
        'primary' => '/ (primary)',
        'source' => 'Source',
        'repository_root' => 'repository root',
        'min_access' => 'Minimum access',
        'base_url_mode' => 'Base URL mode',
        'break_glass' => 'Break-glass read access',
        'break_glass_intro' => 'Reads this project\'s documentation for :minutes minutes, whatever its policy says. Every installation owner is alerted, and the reason is recorded. It needs a second factor and a sign-in confirmed in the last five minutes.',
        'break_glass_used' => ':used of :max openings used this hour.',
        'break_glass_open_by' => 'Open, by :who, until :until: :reason',
        'you' => 'you',
        'close' => 'Close',
        'reason' => 'Reason',
        'reason_help' => 'At least :min characters, in words: what is broken, and why reading this project is the way to fix it.',
        'open_window' => 'Open a break-glass window',
    ],

    /*
    | An organisation's project list (RM-71, §9.5.2).
    */
    'projects' => [
        'empty' => 'No projects yet.',
    ],

    /*
    | The theme screen's flash messages and errors (RM-19 D1-01).
    */
    'theme' => [
        'title' => 'Theme',
        'intro_before' => 'Branding for',
        'intro_after' => 'A draft changes nothing a reader sees until it is published, and the preview below is the exact branding a reader of the chosen version would receive.',
        'draft' => 'Draft a revision',
        'tokens' => 'Tokens',
        'tokens_help' => 'A JSON object of token names and values. Colour tokens take a value or a `{"light": …, "dark": …}` pair.',
        'preview_version' => 'Preview on version',
        'token_names' => 'Token names',
        'save_draft' => 'Save draft and preview',
        'preview_title' => 'Preview of this revision',
        'preview_on' => 'on :version',
        'stylesheet' => 'Stylesheet:',
        'primary' => 'Primary',
        'resolved_tokens' => 'Resolved tokens',
        'col_token' => 'Token',
        'col_light' => 'Light',
        'col_dark' => 'Dark',
        'override_contrast' => 'Publish below 3:1 contrast.',
        'override_help' => 'Publication is refused below 3:1. An override needs a reason and is audited for as long as the revision is live.',
        'reason' => 'Reason',
        'publish' => 'Publish this revision',
        'revisions' => 'Revisions',
        'no_revisions' => 'No revision yet. The project inherits its organisation\'s theme.',
        'revisions_caption' => 'Theme revisions, newest first',
        'col_revision' => 'Revision',
        'col_state' => 'State',
        'col_contrast' => 'Contrast',
        'col_actions' => 'Actions',
        'overridden' => '(overridden)',
        'preview' => 'Preview',
        'assets' => 'Assets',
        'assets_intro' => 'Uploads are sniffed and re-encoded, SVG is sanitised, and the file\'s own name is discarded. The stored hash is the value an asset token takes.',
        'kind' => 'Kind',
        'label' => 'Label',
        'file' => 'File',
        'upload' => 'Upload',
        'not_json' => 'The tokens must be a JSON object of token names and values.',
        'unreadable' => 'The upload could not be read.',
        'published' => 'Revision :number is live. Readers receive it on their next page load.',
        'uploaded' => 'Stored as :hash. Use that hash as the value of an asset token.',
    ],

    /*
    | The reader-chrome settings screen (RM-55 D1-03, RM-111 A-12).
    */
    'reader_chrome' => [
        'title' => 'Reader chrome',
        'intro_before' => 'What readers of',
        'intro_after' => 'see around the documentation: the chrome, its banners, search, and the order of the version list.',
        'chrome' => 'Chrome',
        'mode_injected' => 'DocUp\'s version switcher, search and banners on every page.',
        'mode_api_only' => 'Nothing drawn; your theme reads the same data from `/_/addons`.',
        'mode_off' => 'No chrome and no data. The generator\'s own search keeps working.',
        'banners' => 'Banners',
        'notify_old' => 'A reader on an older version than the default is told so',
        'notify_development' => 'A reader on a development version is told so',
        'notify_pull_request' => 'A reader on a pull-request preview is told so',
        'search' => 'Search',
        'search_takeover' => 'Replace the generator\'s own search box with DocUp\'s search',
        'search_selector' => 'Search box selector',
        'search_selector_help' => 'Type, `#id`, `.class` and `[attribute]` parts only. Empty uses the default, `input[type=\'search\'], [role=\'search\'] input`.',
        'version_order' => 'Version order',
        'version_order_intro' => 'The same order decides the version list and which version is `stable`.',
        'order_by' => 'Order by',
        'pin_channels' => 'Pin `latest` and `stable` to the top of the list',
        'move_up' => 'Move :slug up',
        'move_down' => 'Move :slug down',
        'save' => 'Save',
        'saved' => 'Saved. Readers see the change on their next page load.',
    ],

];
