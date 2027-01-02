<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| The dashboard's application shell (RM-318, RM-323, §17 P48): the sidebar,
| the top bar, the appearance menu and the account menu, on every signed-in
| page.
*/
return [
    'skip' => 'Skip to content',
    'menu' => 'Menu',
    'close_menu' => 'Close menu',
    'collapse' => 'Collapse the sidebar',
    'expand' => 'Expand the sidebar',
    'main_navigation' => 'Main',
    // What a screen reader hears when the narrow screen's menu opens.
    'navigation' => 'Menu',
    'navigation_description' => 'The pages of the dashboard you can open.',
    'content' => 'Content',
    'organisation' => 'Organisation',
    'switch' => 'Switch organisation',
    'no_organisation' => 'No organisation chosen',
    'all_organisations' => 'All organisations',
    'overview' => 'Overview',
    'projects' => 'Projects',
    'repositories' => 'Repositories',
    'members' => 'Members',
    'webhooks' => 'Webhooks',
    'domains' => 'Domains',
    'teams' => 'Teams',
    'tokens' => 'API tokens',
    'agents' => 'AI agents',
    'audit' => 'Audit log',
    'installation' => 'Installation',
    'organisations' => 'Organisations',
    'health' => 'Health',
    'mcp' => 'AI agent access',
    'audit_export' => 'Audit export',
    'organisation_theme' => 'Theme',
    'installation_theme' => 'Theme',
    'sign_in_methods' => 'Sign-in methods',
    'installation_sign_in_methods' => 'Sign-in methods',
    'account_menu' => 'Account menu',
    'account' => 'Your account',
    'sign_out' => 'Sign out',
    // The appearance menu. `system` is the absence of a choice.
    'theme' => 'Appearance',
    // RM-325: the top bar's search.
    'search' => 'Search',
    'search_label' => 'Search projects, versions and builds',
    'theme_system' => 'Match the system',
    'theme_light' => 'Light',
    'theme_dark' => 'Dark',
    // RM-347: said after every link that leaves the dashboard.
    'new_tab' => 'opens in a new tab',
];
