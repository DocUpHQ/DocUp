// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * 🛑 §9.5.1's axe run, over the dashboard (RM-74).
 *
 * > §9.5.1: "WCAG 2.2 AA for the **dashboard**, the default documentation
 * > theme and all injected chrome, with axe reporting zero violations in CI."
 *
 * The two axe runs that existed audited the reference theme and the injected
 * chrome. No dashboard page was audited, so the dashboard could regress and
 * nothing would notice. This mounts every Inertia page under
 * `resources/js/Pages`, inside the default layout `resources/js/app.js` gives
 * it and with an unsafe-mode banner showing, with representative props whose
 * lists are populated so tables and forms render, and audits the result.
 * A page added to that directory without an entry below fails the first test,
 * so coverage cannot quietly shrink.
 *
 * RM-751: each page is audited over the whole of `<body>`, where the kit's
 * dialogs, sheets and menus are moved; with each of them opened in turn; and a
 * second time with every form field in error. Its props grant every
 * permission, and project pages carry their breadcrumb and header.
 *
 * ## 🛑 What is NOT checked, said rather than implied
 *
 * Colour contrast, and anything needing layout, for the reasons
 * `tests/Js/chrome-axe.test.mjs` gives: jsdom resolves neither custom
 * properties nor layout, so axe would report `incomplete`, and counting that
 * as a pass would be a green run that checked nothing. Keyboard order and
 * focus are browser properties; `tests/Browser` drives the sign-in pages in a
 * real browser.
 *
 * Translations: `t` answers every key with a visible placeholder. Pages that
 * take their strings from `t` are audited with text present. What a real
 * locale says is the message files' concern, not this audit's.
 */

import { readdirSync } from 'node:fs'
import axe from 'axe-core'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { Teleport, defineComponent, h, reactive } from 'vue'
import { mount, projectNav, settle } from './mount.js'

/*
 * The page object every component reads. `component` is set per test, so the
 * shell frames exactly the pages it frames in the browser.
 */
/** RM-751: whether forms answer with an error on every field. */
const formErrors = vi.hoisted(() => ({ on: false }))

/** An error message for every field a form declares. */
const erroredFields = vi.hoisted(
  () => (fields) =>
    Object.fromEntries(Object.keys(fields ?? {}).map((key) => [key, `[${key} is not valid]`])),
)

const shellPage = vi.hoisted(() => ({
  component: '',
  url: '/o/acme',
  props: {
    errors: {},
    installationName: 'DocUp',
    unsafeBanners: ['DOCUP_ACKNOWLEDGE_UNSANDBOXED is on: builds run unsandboxed.'],
    session: { idle_seconds: 900, t: { title: '[title]', text: '[text]', stay: '[stay]' } },
    shell: {
      user: { name: 'Ada Lovelace', email: 'ada@example.test' },
      organisations: [{ slug: 'acme', name: 'Acme' }],
      current: { slug: 'acme', name: 'Acme' },
      can: { repositories: true, audit_export: true },
      t: new Proxy(
        {},
        {
          get: (_, key) =>
            typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
              ? `[${key}]`
              : undefined,
          has: () => true,
        },
      ),
    },
  },
}))

vi.mock('@inertiajs/vue3', () => ({
  Head: defineComponent({ render: () => null }),
  Link: defineComponent({
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  }),
  router: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
    visit: vi.fn(),
    on: () => () => {},
    reload: vi.fn(),
  },
  usePoll: () => ({ start: () => {}, stop: () => {} }),
  // One banner showing, so the default layout's alert is audited too, and
  // the application shell (RM-318) round every page but sign-in's own.
  usePage: () => shellPage,
  useForm: (fields) =>
    reactive({
      ...(typeof fields === 'function' ? fields() : fields),
      // RM-751: a field's error, on every field, in the pass that asks for one.
      errors: formErrors.on ? erroredFields(typeof fields === 'function' ? fields() : fields) : {},
      processing: false,
      recentlySuccessful: false,
      hasErrors: false,
      post: vi.fn(),
      put: vi.fn(),
      patch: vi.fn(),
      delete: vi.fn(),
      submit: vi.fn(),
      reset: vi.fn(),
      clearErrors: vi.fn(),
      transform() {
        return this
      },
    }),
}))

/*
 * Every key answers with its own name in brackets, so a page that takes its
 * strings from `t` renders visible text. Vue's internal probes (`__v_*`) and
 * symbols answer undefined, so the object is not mistaken for a ref.
 */
const t = new Proxy(
  {},
  {
    get: (_, key) =>
      typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined,
    has: () => true,
  },
)

/*
 * The same, with real nested messages where a page part reads one (a help
 * dialog's button name, say), so the part renders and is audited rather than
 * skipped for want of its words.
 */
const tWith = (nested) =>
  new Proxy(nested, {
    get: (messages, key) => (Object.hasOwn(messages, key) ? messages[key] : Reflect.get(t, key)),
    has: () => true,
  })

const help = (keys) => Object.fromEntries(keys.map((key) => [key, `[${key}]`]))
const roleWords = help(['org_admin', 'project_writer', 'org_member'])
const stateWords = help(['pending', 'verified', 'active', 'failing', 'suspended'])
const tMembers = tWith({
  roles: roleWords,
  role_help: {
    ...help(['open', 'title', 'intro', 'organisation', 'project', 'close']),
    describe: roleWords,
  },
})
const tDomains = tWith({
  state_names: stateWords,
  state_help: {
    ...help(['open', 'open_named', 'close', 'todo_heading']),
    about: stateWords,
    todo: stateWords,
  },
})
const tShow = tWith({
  about_field: 'About :field',
  composition_help: help(['version', 'mounted_at', 'source', 'min_access', 'base_url_mode']),
})

const organisation = { id: 'org-1', slug: 'acme', name: 'Acme' }
const project = { id: 'p-1', slug: 'guide', name: 'Guide', visibility: 'public' }
const branding = { name: 'DocUp', logo: null, colour: null }

/** One representative render per page, by its path under resources/js/Pages. */
// RM-751: the breadcrumb and the project header, which every project page draws.
const fullProjectNav = {
  ...projectNav,
  trail: { label: 'Breadcrumb', projects: 'Projects', projects_href: '/o/acme/projects' },
  project: {
    name: 'Guide',
    visibility: { level: 'members', label: 'Members' },
    default_version: { label: 'Default version', slug: 'latest' },
  },
}

const PAGES = {
  'Auth/AcceptInvitation': {
    branding,
    t,
    code: 'abc',
    organisation: 'Acme',
    role: 'project_reader',
    email: 'reader@example.test',
    hasAccount: false,
  },
  'Auth/ConfirmPassword': { installationName: 'DocUp', t },
  'Auth/ForgotPassword': { installationName: 'DocUp', t },
  'Auth/Login': { branding, t },
  'Auth/ReaderSignIn': {
    installationName: 'DocUp',
    branding,
    label: 'Directory',
    csrfToken: 'token',
    failed: true,
    t,
  },
  'Auth/ResetPassword': { installationName: 'DocUp', t },
  'Auth/TwoFactorChallenge': { installationName: 'DocUp', t },
  'Auth/TwoFactorEnrol': { required: true, t },
  'Auth/Unsubscribe': {
    installationName: 'DocUp',
    action: 'https://app.example.com/_/notifications/unsubscribe/x?signature=y',
    intro: 'Stop all notification email from this installation to this address.',
    t,
  },
  'Dashboard/Home': { organisations: [organisation], can_export_audit: true, t },
  // RM-411: the installation's own sign-in methods, one with a group mapping for an organisation.
  'SignInMethods/Index': {
    scope: 'installation',
    organisation: null,
    base: '/installation/sign-in-methods',
    bindings: [
      {
        id: 'bd-ldap',
        name: 'Staff directory',
        type: 'ldap',
        state: 'verifying',
        verified_at: null,
        probe: { passed: true },
        mappings: [
          {
            id: 'm-1',
            binding_id: 'bd-ldap',
            provider_group: 'cn=docs-readers,ou=groups,dc=example,dc=com',
            reader_group: 'docs-readers',
            role: null,
            scope: null,
            organisation_id: 'o-1',
          },
        ],
      },
      {
        id: 'bd-pw',
        name: 'Partners',
        type: 'password',
        state: 'draft',
        verified_at: null,
        probe: null,
        mappings: [],
      },
    ],
    types: ['ldap', 'mtls', 'header_trust', 'oidc', 'password'],
    organisations: [{ id: 'o-1', name: 'Acme' }],
    status: 'mapping-added',
    t: tWith({ statuses: { 'mapping-added': 'Mapping added.' } }),
  },
  'Installation/Mcp': {
    settings: { enabled: true, anonymous: false, origins: ['https://app.example.com'] },
    blocks: [{ id: 'b1', kind: 'host', value: 'agent.example.com', created_at: null }],
    status: 'saved',
    t: tWith({ statuses: { saved: 'Saved.' }, kinds: { host: 'A host', client: 'One' } }),
  },
  'Installation/Health': {
    t,
    checks: [
      {
        status: 'fail',
        check: 'Installation owner',
        detail: 'Nobody owns this installation.',
        ref: 'SPEC 12.1',
      },
      {
        status: 'warn',
        check: 'Mail delivery',
        detail: 'Mail goes to the log.',
        ref: 'SPEC 8.18.5',
      },
      { status: 'pending', check: 'A later check', detail: 'Arrives later.', ref: 'SPEC 8.1.9' },
      { status: 'pass', check: 'Application key', detail: 'APP_KEY is set.', ref: 'SPEC 15.2' },
    ],
    counts: { fail: 1, warn: 1, pass: 1 },
    checked_at: '2026-12-18 21:00:00 UTC',
  },
  'Installation/Organisations': {
    t,
    organisations: [
      {
        id: 'o-1',
        slug: 'acme',
        name: 'Acme',
        projects: 2,
        timezone: 'UTC',
        created_at: '2026-12-18',
      },
    ],
    timezones: ['Europe/London', 'UTC'],
    pages: {
      current: 2,
      last: 3,
      total: 120,
      previous: '/installation/organisations?page=1',
      next: '/installation/organisations?page=3',
    },
    search: 'ac',
    status: 'Created Acme. You are its administrator.',
  },
  'Installation/AuditExport': {
    t,
    exports: [
      {
        id: 'e-3',
        state: 'pending',
        at: '2026-12-16 10:00 UTC',
        expires: '2026-12-18 10:00 UTC',
        bytes: 0,
      },
      {
        id: 'e-2',
        state: 'ready',
        at: '2026-12-16 09:00 UTC',
        expires: '2026-12-18 09:00 UTC',
        bytes: 1200,
      },
      {
        id: 'e-1',
        state: 'failed',
        at: '2026-12-16 08:00 UTC',
        expires: '2026-12-18 08:00 UTC',
        bytes: 0,
      },
    ],
  },
  'OAuth/AgentAwaitingApproval': {
    client: 'Example Agent',
    host: 'agent.example.com',
    organisation: 'Acme',
    refused: false,
    again: '/oauth/authorize/consent',
    t,
  },
  'OAuth/AgentConsent': {
    client: 'Example Agent',
    host: 'agent.example.com',
    redirectHost: 'agent.example.com',
    organisation: 'Acme',
    lasts: { unit: 'days', count: 30 },
    csrfToken: 'token',
    t,
  },
  'OAuth/AgentSignIn': {
    client: 'Example Agent',
    organisation: 'Acme',
    choices: [
      { kind: 'docup', name: '', href: '/oauth/authorize/docup' },
      { kind: 'oidc', name: 'Acme SSO', href: '/_/auth/oidc/start?agent=1' },
      { kind: 'password', name: 'Partner portal', href: '/_/auth/password?agent=2' },
    ],
    t,
  },
  'Organisations/Repositories': {
    t,
    organisation,
    // With the notice that nothing is built here (§8.1.7).
    builds_enabled: false,
    accounts: [
      { id: 'a-1', name: 'Docs', provider: 'github', host: 'github.com', can_browse: true },
    ],
    repositories: [
      { id: 'r-1', name: 'github.com/acme/docs', webhook_state: 'provisioned' },
      { id: 'r-2', name: 'github.com/acme/site', webhook_state: 'manual_required' },
    ],
    providers: [{ id: 'github', name: 'GitHub', usual_host: 'github.com', fixed_host: false }],
    browse: {
      account: 'a-1',
      owner: 'acme',
      owners: ['acme'],
      needs_owner: false,
      next: 'page-2',
      left_out: 1,
      left_out_label: '1 left out.',
      refusal: null,
      repositories: [
        {
          id: '99',
          name: 'acme/handbook',
          url: 'https://github.com/acme/handbook',
          private: true,
          archived: true,
          description: 'The handbook',
          connected: false,
        },
      ],
    },
    flash: {
      webhook: {
        repository: 'github.com/acme/site',
        state: 'manual_required',
        reason: '[reason]',
        url: 'https://docup.example/_/webhook/r-2',
        events: ['push'],
        content_type: 'application/json',
        secret: 'shown-once',
      },
    },
    status: 'repository_connected',
  },
  'Account/Show': {
    account: { name: 'Ada Lovelace', email: 'ada@example.test' },
    two_factor: false,
    agents: [
      {
        id: 'a1',
        client: 'Example Agent',
        host: 'agent.example.com',
        organisation: 'Acme',
        granted_at: '2026-12-21 09:00:00.000',
        last_used_at: null,
        expires_at: '2027-01-20 09:00:00.000',
      },
    ],
    t,
  },
  'Organisations/Overview': {
    organisation,
    stats: { projects: 3, public_projects: 2, versions: 5, builds: 9, published: 7, failed: 1 },
    public_projects_note: '2 public',
    window_days: 7,
    recent_builds: [
      {
        id: 'b-1',
        project: 'Guide',
        project_slug: 'guide',
        version: 'latest',
        state: 'published',
        at: '2026-12-18T09:00:00Z',
      },
      {
        id: 'b-2',
        project: 'Guide',
        project_slug: 'guide',
        version: 'v2',
        state: 'failed',
        at: null,
      },
    ],
    t,
  },
  'Projects/Index': { organisation, projects: [project], can_manage_repositories: true, t },
  'Projects/Show': {
    t: tShow,
    organisation,
    project,
    nav: fullProjectNav,
    locked: [
      {
        component: 'c-1',
        key: 'handbook',
        name: 'Handbook',
        min_access: 'members',
        opens_to: 'public',
        other_projects: 1,
        versions: [{ slug: 'latest' }],
      },
    ],
    mayOpenComponents: true,
    // RM-751: every permission, so the visibility and composition forms render too.
    mayChangeVisibility: true,
    mayChangeComposition: true,
    opened: { name: 'API reference', versions: ['v2'] },
    builds: [
      {
        id: 'b-1',
        version: 'latest',
        state: 'queued',
        running: false,
        queue_position: 2,
        estimated_wait_seconds: 90,
        started_at: null,
      },
      {
        id: 'b-2',
        version: 'stable',
        state: 'running',
        running: true,
        queue_position: null,
        estimated_wait_seconds: null,
        started_at: '2026-12-14T10:00:00Z',
      },
    ],
    composition: [
      {
        mount_path: 'api',
        component: 'api-ref',
        component_name: 'API reference',
        version: 'v2',
        language: 'en',
        source_path: 'docs',
        base_url_mode: 'relative',
        min_access: 'public',
        reuse_warning: null,
      },
    ],
    breakGlass: {
      window_minutes: 15,
      min_reason: 40,
      max_reason: 500,
      max_per_hour: 3,
      opened_this_hour: 1,
      open: [
        {
          uuid: 'w-1',
          opened_by: 'Owner',
          reason: 'Incident 42',
          expires_at: '2026-12-14T10:15:00Z',
          mine: true,
        },
      ],
    },
  },
  // RM-320: two endpoints, one paused after failures, and the form.
  'Organisations/Webhooks': {
    t,
    organisation,
    endpoints: [
      {
        id: 'e-1',
        label: 'Release bot',
        url: 'https://receiver.example.com/docup',
        shape: 'docup',
        events: ['A build failed'],
        project: null,
        state: 'active',
        failures: 0,
        last_delivery_at: '2026-12-18 19:00',
        last_success_at: '2026-12-18 19:00',
      },
      {
        id: 'e-2',
        label: null,
        url: 'hooks.slack.example.com',
        shape: 'slack',
        events: ['A build failed'],
        project: '',
        state: 'auto_disabled',
        failures: 8,
        last_delivery_at: null,
        last_success_at: null,
      },
    ],
    events: [
      { value: 'build.failed', label: 'A build failed' },
      { value: 'build.recovered', label: 'A build passed again' },
    ],
    shapes: ['docup', 'slack', 'teams'],
    projects: [{ id: 'p-1', name: 'Guide' }],
    may: { manage: true },
  },
  // RM-320: one endpoint with its secret just made, and a delivery that gave up.
  'Organisations/Webhook': {
    t,
    organisation,
    endpoint: {
      id: 'e-1',
      label: 'Release bot',
      url: 'https://receiver.example.com/docup',
      shape: 'docup',
      events: ['A build failed'],
      project: null,
      state: 'active',
      failures: 0,
      last_delivery_at: null,
      last_success_at: null,
    },
    deliveries: [
      {
        id: 'd-1',
        event: 'A build failed',
        state: 'dead',
        attempts: 5,
        attempts_label: '5 attempts',
        response_status: 500,
        failure: 'The receiver answered 500.',
        created_at: '2026-12-18 19:00',
        replay: false,
        replayable: true,
        body: '{"event":"build.failed"}',
      },
    ],
    flash: { secret: ['whsec', 'made', 'up'].join('_') },
    may: { manage: true },
  },
  // RM-320: people with roles, an invitation waiting, a link just issued, both forms.
  'Organisations/Members': {
    t: tMembers,
    organisation,
    people: [
      {
        id: 'u-1',
        name: 'Ada',
        email: 'ada@example.com',
        roles: [
          { id: 'r-1', role: 'org_admin', project: null },
          { id: 'r-2', role: 'project_writer', project: 'Guide' },
        ],
      },
    ],
    invitations: [
      {
        id: 'i-1',
        email: 'new@example.com',
        role: 'org_member',
        project: null,
        expires_on: '2027-01-01',
      },
    ],
    roles: [
      { value: 'org_admin', project: false },
      { value: 'project_writer', project: true },
    ],
    projects: [{ id: 'p-1', name: 'Guide' }],
    me: 'u-1',
    may: { assign: true, invite: true },
    flash: {
      issued: { email: 'new@example.com', url: 'https://docs.example.com/invitations/abc' },
    },
  },
  // RM-320: the organisation's domains, one waiting with its record, one given by DocUp.
  'Organisations/Domains': {
    t: tDomains,
    organisation,
    domains: [
      {
        id: 'd-1',
        host: 'docs.example.com',
        kind: 'custom',
        state: 'pending',
        projects: [{ slug: 'guide', name: 'Guide' }],
        waiting: true,
        dns: {
          apex: false,
          required: [{ type: 'CNAME', name: 'docs.example.com', value: 'acme.docs.example.net' }],
          alternatives: [{ type: 'TXT', name: '_docup.docs.example.com', value: 'docup-proof' }],
        },
      },
      {
        id: 'd-2',
        host: 'guide.acme.docs.example.net',
        kind: 'default_subdomain',
        state: 'active',
        projects: [],
        dns: null,
      },
    ],
    may: { manage: true },
    status: 'docs.example.com was added.',
  },
  // RM-320: a team list and one team, for a manager, with a refusal shown.
  'Organisations/Teams': {
    t,
    organisation,
    teams: [{ name: 'Writers', slug: 'writers', members: 2, members_label: '2 people' }],
    may: { manage: true },
    errors: { team: 'Another team here already uses that short name. (team.slug_taken)' },
  },
  'Organisations/Team': {
    t,
    organisation,
    team: { name: 'Writers', slug: 'writers' },
    members: [{ id: 'm-1', name: 'Ada', email: 'ada@example.com' }],
    candidates: [{ id: 'u-3', name: 'Grace', email: 'grace@example.com' }],
    may: { manage: true },
    status: 'added',
  },
  // RM-320: an event by a person with its detail, one by DocUp, and paging.
  'Organisations/AuditLog': {
    t,
    organisation,
    events: [
      {
        sequence: 7,
        occurred_at: '2026-12-18 10:00:00.000',
        actor_type: 'user',
        actor: 'Ada',
        action: 'token.minted',
        subject_type: 'api_token',
        reason_code: null,
        payload: '{"capabilities": ["project.view"]}',
      },
      {
        sequence: 6,
        occurred_at: '2026-12-18 09:00:00.000',
        actor_type: 'system',
        actor: null,
        action: 'project.created',
        subject_type: 'project',
        reason_code: 'manual',
        payload: null,
      },
    ],
    filters: { from: '', to: '', action: 'token' },
    older: 5,
    paged: true,
  },
  // RM-320: a working token and a revoked one, a secret just issued, and the form.
  'Organisations/ApiTokens': {
    t,
    organisation,
    tokens: [
      {
        id: 't-1',
        name: 'release',
        project: 'Guide',
        capabilities: ['project.version.publish'],
        state: 'active',
        expires_at: '2027-03-01T00:00:00Z',
        last_used_at: null,
        created_at: '2026-12-01T00:00:00Z',
      },
      {
        id: 't-2',
        name: 'old',
        project: null,
        capabilities: ['project.view'],
        state: 'revoked',
        expires_at: '2027-03-01T00:00:00Z',
        last_used_at: '2026-12-02T00:00:00Z',
        created_at: '2026-11-01T00:00:00Z',
      },
    ],
    capabilities: [{ id: 'project.view', description: 'View a project.' }],
    projects: [{ id: 'p-1', name: 'Guide' }],
    latest: '2027-12-18',
    may: { revoke: true },
    // Joined at run time so no commit carries a credential-shaped string (.gitleaks.toml).
    flash: { issued: { name: 'release', secret: ['docup', 'pat', 'abcdef0123456789'].join('_') } },
  },
  // RM-325: one result of each kind, and the note that there were more.
  'Organisations/Search': {
    t,
    organisation,
    query: 'guide',
    more: true,
    limit: 10,
    projects: [{ name: 'Guide', slug: 'guide', href: '/o/acme/projects/guide' }],
    versions: [
      { slug: 'latest', language: 'en', project: 'Guide', href: '/o/acme/projects/guide/versions' },
    ],
    builds: [
      {
        id: '01a28a2e44d47353a420898654d6616d',
        project: 'Guide',
        version: 'latest',
        state: 'failed',
        finished_at: null,
        href: '/o/acme/projects/guide/builds/01a28a2e44d47353a420898654d6616d',
      },
    ],
  },
  // RM-319: a failed build with a log cut short, so the failure notice, the
  // focusable log and both of its links are all audited.
  'Projects/Build': {
    t,
    project,
    nav: fullProjectNav,
    builds_href: '/o/acme/projects/guide/builds',
    build: {
      id: '01a28a2e44d47353a420898654d6616d',
      href: '/o/acme/projects/guide/builds/01a28a2e44d47353a420898654d6616d',
      version: 'latest',
      state: 'failed',
      kind: 'full',
      commit: 'abc123',
      exit_code: 2,
      files: 3,
      bytes: 2048,
      queued_at: '2026-12-18T08:59:00Z',
      started_at: '2026-12-18T09:00:00Z',
      finished_at: '2026-12-18T09:01:00Z',
      cancel_requested_at: null,
      failure: { identifier: 'build.timeout', message: 'The build ran out of time.' },
    },
    log: {
      from: 2001,
      lines: [
        { seq: 2001, at: 1, stream: 'out', text: 'Collecting pages' },
        { seq: 2002, at: 2, stream: 'err', text: 'A warning' },
      ],
      next: 4001,
      omitted: 12,
      capped: true,
      complete: false,
    },
  },
  'Projects/Builds': {
    t,
    project,
    nav: fullProjectNav,
    builds: [
      {
        id: '01a28a2e44d47353a420898654d6616d',
        href: '/o/acme/projects/guide/builds/01a28a2e44d47353a420898654d6616d',
        version: 'latest',
        state: 'published',
        queued_at: null,
        started_at: '2026-12-18T09:00:00Z',
        finished_at: '2026-12-18T09:01:00Z',
        queue_position: null,
      },
      {
        id: '01a28a2e44d4735399aa10b2c3d4e5f6',
        href: '/o/acme/projects/guide/builds/01a28a2e44d4735399aa10b2c3d4e5f6',
        version: 'v2',
        state: 'queued',
        queued_at: '2026-12-18T09:02:00Z',
        started_at: null,
        finished_at: null,
        queue_position: 2,
      },
    ],
    pages: {
      current: 2,
      previous: '/o/acme/projects/guide/builds?page=1',
      next: '/o/acme/projects/guide/builds?page=3',
    },
  },
  'Projects/Create': {
    t,
    organisation,
    apex: 'docs.example',
    levels: ['public', 'authenticated', 'members', 'restricted'],
    schemes: ['lang_and_version', 'multi_version', 'single_version'],
    defaults: { visibility: 'members', versioning_scheme: 'lang_and_version' },
    forced_public: true,
  },
  // One address DocUp gave, one waiting for its DNS record: the record tables
  // and the form are audited as a domain manager sees them.
  'Projects/Domains': {
    t: tDomains,
    organisation,
    project,
    nav: fullProjectNav,
    may: { manage: true },
    status: 'The domain was added.',
    addresses: [
      {
        mount: 'm-1',
        domain: 'd-1',
        host: 'guide.docs.example',
        path_prefix: '',
        mode: 'canonical',
        kind: 'default_subdomain',
        state: 'active',
        serving: true,
        url: 'https://guide.docs.example/',
        dns: null,
      },
      {
        mount: 'm-2',
        domain: 'd-2',
        host: 'docs.acme.example',
        path_prefix: '',
        mode: 'serve',
        kind: 'custom',
        state: 'pending',
        serving: false,
        url: 'https://docs.acme.example/',
        waiting: true,
        dns: {
          apex: false,
          required: [{ type: 'CNAME', name: 'docs.acme.example', value: 'abc.docs.example' }],
          alternatives: [
            { type: 'TXT', name: '_docup-challenge.docs.acme.example', value: 'token-1' },
          ],
        },
      },
    ],
  },
  'Projects/Versions': {
    t,
    organisation,
    project,
    nav: fullProjectNav,
    may: { update: true, publish: true, visibility: true, rollback: true },
    levels: ['public', 'authenticated', 'members', 'restricted'],
    upload_limit_megabytes: 1024,
    status: 'The version was added.',
    // RM-418: a schedule, so the panel that lists and adds them is checked too.
    schedules: [
      {
        uuid: 's-1',
        version: 'latest',
        cron_expression: '0 2 * * *',
        timezone: 'Europe/London',
        enabled: true,
        next_run: '2027-01-03 02:00 GMT',
      },
    ],
    versions: [
      {
        uuid: 'v-latest',
        slug: 'latest',
        kind: 'channel',
        language: 'en',
        active: true,
        listed: true,
        published: true,
        visibility: 'public',
        is_default: true,
        follows: 'main',
        url: 'https://guide.docs.example/en/latest/',
      },
      {
        uuid: 'v-1',
        slug: 'v1',
        kind: 'release',
        language: 'en',
        active: false,
        listed: false,
        published: false,
        visibility: 'members',
        is_default: false,
        follows: null,
        url: null,
        // RM-366: a held change, so the panel that decides it is checked too.
        held: { mounts_changed: 1, since: '2026-12-22T10:00:00+00:00' },
        // RM-812: a pinned version, so the badge and its reason are checked too.
        pinned: true,
        pinned_reason: 'Search broke in 2.1',
      },
    ],
  },
  'Projects/Access': {
    t,
    organisation,
    project,
    nav: fullProjectNav,
    bindings: [
      {
        id: 'bd-1',
        name: 'Staff SSO',
        type: 'oidc',
        state: 'active',
        verified_at: '2026-12-01T00:00:00Z',
        probe: null,
        transition_not_permitted: null,
      },
      {
        id: 'bd-2',
        name: 'Partner links',
        type: 'shared_link',
        state: 'draft',
        verified_at: null,
        probe: null,
        transition_not_permitted: null,
      },
    ],
    policy: {
      rules: [
        { id: 'r-1', label: 'staff read v1', effect: 'allow', requirement: { leaf: 'public' } },
      ],
    },
    requirementChoices: [{ label: 'Anyone' }, { label: 'Staff SSO' }],
    shareLinks: [
      {
        id: 'l-1',
        label: 'Review link',
        kind: 'shared_link',
        uses: 2,
        max_uses: 10,
        expires_at: '2026-12-21T00:00:00Z',
        revoked_at: null,
      },
    ],
    flash: {
      issuedSecret: { secret: 'shown-once', url: 'https://docs.example.test/?share=shown-once' },
    },
    status: 'Saved.',
  },
  'Projects/Analytics': {
    t,
    project,
    nav: fullProjectNav,
    settings: {
      installation_enabled: true,
      analytics_enabled: true,
      broken_link_reports_enabled: true,
      consent_mode: 'opt_in',
    },
    window: {
      days: 30,
      from: '2026-11-14',
      to: '2026-12-14',
      retention_days: 90,
      options: [7, 30, 90],
    },
    k_anonymity: 5,
    suppressed_queries: 2,
    traffic: [
      {
        day: '2026-12-13',
        views: 120,
        visitors: 40,
        visitor_days: 40,
        searches: 8,
        zero_result_searches: 1,
      },
    ],
    pages: [{ path: '/en/latest/', views: 80, visitors: 30 }],
    domains: [{ host: 'docs.example.test', views: 120, peak_daily_visitors: 40 }],
    queries: [{ query: 'install', searches: 6, zero_result_searches: 0 }],
    agent_queries: [
      { query: 'rotate keys', searches: 7, peak_daily_visitors: 5, zero_result_searches: 7 },
    ],
    suppressed_agent_queries: 1,
    feedback: [{ path: '/en/latest/', helpful: 5, unhelpful: 1 }],
    broken_links: [{ path: '/en/latest/old', referer: '/en/latest/', hits: 3 }],
  },
  'Projects/PolicySimulator': {
    t,
    organisation,
    project,
    nav: fullProjectNav,
    hosts: [{ host: 'docs.example.test', state: 'active' }],
    identities: [{ uuid: 'i-1', label: 'reader@example.test' }],
    members: [{ uuid: 'm-1', label: 'Owner' }],
    asked: {
      host: 'docs.example.test',
      path: '/en/latest/',
      identity: 'reader',
      subject: 'i-1',
      address: '',
      surface: 'document',
    },
    answer: {
      resolved: true,
      rejection: null,
      summary: 'Allowed by the rule "staff read v1".',
      project_slug: 'guide',
      version_slug: 'latest',
      language: 'en',
      mount_relative_path: '',
      redirect_to: null,
      route_rule: null,
      identity_label: 'reader@example.test',
      identity_groups: ['staff'],
      identity_groups_lapsed: false,
      unsimulatable: [],
      decision: {
        allowed: true,
        status: 200,
        reason: 'rule',
        challenge: null,
        established: true,
        publicly_cacheable: false,
        required: 'Staff SSO',
        satisfied_by: 'oidc',
        satisfied_by_binding: 'Staff SSO',
        rule: { position: 1, label: 'staff read v1', allow: true },
        shadow_rule: null,
      },
    },
  },
  'Organisations/Agents': {
    t: tWith({
      choices: { off: 'None', opt_in: 'Only exposed', opt_out: 'All but hidden' },
      policies: { approved: 'Only approved', any: 'Any' },
      states: { pending: 'Waiting', approved: 'Approved', refused: 'Refused' },
      statuses: { registered: 'Registered.' },
    }),
    policy: { client_policy: 'approved', grant_days: 30, grant_days_max: 90 },
    identity_provider: {
      binding_id: 'b1',
      active: false,
      choices: [{ id: 'b2', name: 'Acme SSO', issuer: 'https://login.acme.example' }],
      audience: 'https://docup.example.test',
      resource: 'https://docup.example.test/mcp/acme',
      scope: 'docs:read',
    },
    approvals: ['pending', 'approved', 'refused'].map((state) => ({
      id: state,
      client_id: `https://${state}.example.com/client.json`,
      host: `${state}.example.com`,
      name: `Agent ${state}`,
      state,
      requested_at: '2026-12-21 09:00:00.000',
      decided_at: null,
    })),
    connections: [
      {
        id: 'c1',
        client: 'Example Agent',
        host: 'agent.example.com',
        reader: 'Ada Lovelace',
        binding: 'Acme SSO',
        granted_at: '2026-12-21 09:00:00.000',
        last_used_at: null,
        expires_at: '2027-01-20 09:00:00.000',
      },
    ],
    clients: [
      {
        id: 'r1',
        client_id: 'docup_app_1',
        name: 'Build bot',
        redirect_uris: [],
        confidential: true,
      },
    ],
    flash: { registered: { name: 'Build bot', client_id: 'docup_app_1', secret: 'shown-once' } },
    status: 'registered',
    organisation: { slug: 'acme', name: 'Acme' },
    access: {
      agent_access: 'opt_in',
      installation: { enabled: false, anonymous: false },
      endpoint: 'https://docup.example.test/mcp/acme',
    },
    saved: true,
  },
  'Organisations/AgentUsage': {
    t: tWith({
      without_client: { reader_token: 'An access token', anonymous: 'Agents without a sign-in' },
      unnamed: { user: 'Someone who is no longer here', reader_token: 'A deleted token' },
      tools: { search: 'Search', fetch: 'Read a page' },
    }),
    organisation: { slug: 'acme', name: 'Acme' },
    usage: {
      window: {
        days: 7,
        from: '2026-12-15',
        to: '2026-12-21',
        options: [7, 28, 90],
        retention_days: 90,
      },
      totals: { calls: 12, results: 30, bytes: 48000, refusals: 1 },
      days: [{ day: '2026-12-21', calls: 12, results: 30, bytes: 48000, refusals: 1 }],
      clients: [
        {
          client: 'Example Agent',
          host: 'agent.example.com',
          via: 'application',
          calls: 10,
          results: 28,
          bytes: 47000,
          refusals: 1,
        },
        {
          client: null,
          host: null,
          via: 'reader_token',
          calls: 2,
          results: 2,
          bytes: 1000,
          refusals: 0,
        },
      ],
      readers: [
        { reader: 'Ada Lovelace', kind: 'user', calls: 10, results: 28, bytes: 47000, refusals: 1 },
        { reader: 'CI', kind: 'reader_token', calls: 2, results: 2, bytes: 1000, refusals: 0 },
      ],
      projects: [
        { slug: 'manual', name: 'Manual', calls: 9, results: 9, bytes: 40000, refusals: 0 },
        { slug: null, name: null, calls: 3, results: 21, bytes: 8000, refusals: 1 },
      ],
      tools: [
        { tool: 'search', calls: 3, results: 21, bytes: 8000, refusals: 1 },
        { tool: 'fetch', calls: 9, results: 9, bytes: 40000, refusals: 0 },
      ],
      limits: { per_principal: 120, per_client: 1200, anonymous: 60 },
    },
  },
  'Projects/Agents': {
    // The page reads two nested groups of copy, which the shared proxy has not.
    t: tWith({
      kinds: {
        training: 'Training crawlers',
        search: 'AI search crawlers',
        user: 'Agents for a person',
      },
      choices: { allow: 'Allow', refuse: 'Ask them to stay away' },
      exposure_choices: { inherit: 'As the organisation', exposed: 'Exposed', hidden: 'Hidden' },
    }),
    project,
    nav: fullProjectNav,
    crawlers: {
      reviewed: '2026-12-20',
      kinds: [
        {
          kind: 'training',
          choice: 'refuse',
          effective: 'refuse',
          installation: 'allow',
          agents: ['GPTBot'],
        },
        {
          kind: 'search',
          choice: 'inherit',
          effective: 'allow',
          installation: 'allow',
          agents: ['OAI-SearchBot'],
        },
        {
          kind: 'user',
          choice: 'allow',
          effective: 'allow',
          installation: 'allow',
          agents: ['ChatGPT-User'],
        },
      ],
    },
    exposure: { agent_exposure: 'inherit', organisation_access: 'opt_out', exposed: true },
    saved: true,
    hidden: {
      pages: [{ version: 'latest', path: 'guide/setup.html', flagged: 6, removed: 6 }],
      total: 501,
      limit: 500,
    },
  },
  'Projects/ApiReferences': {
    t,
    project,
    nav: fullProjectNav,
    renderers: ['redoc', 'swagger_ui'],
    default_renderer: 'redoc',
    references: [
      {
        component: 'c-1',
        component_key: 'guide',
        name: 'petstore',
        title: 'Petstore',
        versions: ['latest'],
        renderer: null,
        effective_renderer: 'redoc',
        try_it_out_origins: ['https://api.example.com'],
        servers: ['https://api.example.com'],
      },
    ],
  },
  'Projects/ReaderChrome': {
    t,
    project,
    nav: fullProjectNav,
    settings: { version_order: ['latest', 'stable'] },
    chrome_modes: ['flyout', 'none'],
    comparators: ['semver', 'manual'],
    version_slugs: ['latest', 'stable'],
  },
  'Projects/SearchSettings': {
    t,
    project,
    nav: fullProjectNav,
    limits: {
      driver_label: 'MySQL full-text',
      min_token_size: 3,
      stopword_count: 36,
      stopword_table: null,
      stemming: false,
      typo_tolerance: false,
      illustrations: [],
    },
    engine: {
      label: 'MySQL',
      needs_a_service: false,
      reachable: true,
      above_threshold: false,
      sections: 1200,
      threshold: 100000,
    },
    generations: {
      indexed: true,
      disabled_because_stale: false,
      indexed_at: '2026-12-14T10:00:00Z',
      section_count: 1200,
      search_generation: 3,
      policy_generation: 2,
      built_under_policy_generation: 2,
    },
    ranking: { declared: true, ranking: [{ pattern: 'guide/*', weight: 2 }], ignore: ['drafts/*'] },
  },
  'Projects/Theme': {
    t,
    project,
    nav: fullProjectNav,
    revisions: [
      {
        id: 'tr-1',
        revision_number: 2,
        state: 'published',
        contrast_verdict: 'pass',
        contrast_override: false,
      },
    ],
    live_tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } },
    token_names: ['colour-accent', 'colour-text'],
    versions: [{ slug: 'latest', language: 'en' }],
    asset_kinds: ['logo', 'favicon'],
    assets: [
      { id: 'as-1', kind: 'logo', label: 'Logo', media_type: 'image/png', content_hash: 'abc123' },
    ],
    preview: {
      revision: 2,
      version: 'latest',
      state: 'ready',
      branding: { theme: { tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } } } },
    },
    status: 'Published.',
  },
  // RM-660: the same editor at the installation's and an organisation's rung.
  'Installation/Theme': {
    t,
    revisions: [
      {
        id: 'tr-1',
        revision_number: 2,
        state: 'published',
        contrast_verdict: 'pass',
        contrast_override: false,
      },
    ],
    live_tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } },
    token_names: ['colour-accent', 'colour-text'],
    versions: [],
    asset_kinds: ['logo', 'favicon'],
    assets: [
      { id: 'as-1', kind: 'logo', label: 'Logo', media_type: 'image/png', content_hash: 'abc123' },
    ],
    preview: {
      revision: 2,
      version: null,
      state: 'ready',
      branding: { theme: { tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } } } },
    },
    status: 'Published.',
  },
  'Organisations/Theme': {
    t,
    organisation,
    revisions: [
      {
        id: 'tr-1',
        revision_number: 2,
        state: 'published',
        contrast_verdict: 'pass',
        contrast_override: false,
      },
    ],
    live_tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } },
    token_names: ['colour-accent', 'colour-text'],
    versions: [],
    asset_kinds: ['logo', 'favicon'],
    assets: [
      { id: 'as-1', kind: 'logo', label: 'Logo', media_type: 'image/png', content_hash: 'abc123' },
    ],
    preview: {
      revision: 2,
      version: null,
      state: 'ready',
      branding: { theme: { tokens: { 'colour-accent': { light: '#0b5cad', dark: '#7ab8ff' } } } },
    },
    status: 'Published.',
  },
}

const modules = import.meta.glob('../../resources/js/Pages/**/*.vue')

/*
 * 🛑 RM-751: what a page draws only when something happens. The kit moves
 * dialogs, sheets and menus to the end of `<body>`, outside the page's own
 * element, so the audit runs over `document.body`; each control that opens
 * one is opened in turn; and every page is audited again with every form
 * field in error.
 */
const AUDITED = () => ({ runOnly: { type: 'tag', values: TAGS }, rules: RULES })

async function violationsIn(root) {
  const results = await axe.run(root, AUDITED())

  return results.violations.map(
    (v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`,
  )
}

/** Every control on the page that opens a dialog, a sheet or a menu. */
function openers(root) {
  return [...root.querySelectorAll('button[aria-haspopup], button[aria-expanded="false"]')]
}

async function closeWhatIsOpen() {
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
  document.activeElement?.dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
  )
  await settle()
}
const { default: UnsafeBanners } = await import('../../resources/js/Layouts/UnsafeBanners.vue')

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']
// Off here because jsdom computes no styles, so axe can only answer
// `incomplete`. Colour contrast is checked in a real browser, in both colour
// schemes, by tests/Browser/dashboard-contrast.test.mjs (RM-74).
const RULES = { 'color-contrast': { enabled: false } }

describe('§9.5.1: every dashboard page has no WCAG 2.2 AA violations', () => {
  let page

  afterEach(() => page?.unmount())

  it('audits every page there is', () => {
    const onDisk = readdirSync('resources/js/Pages', { recursive: true })
      .filter((file) => file.endsWith('.vue'))
      .map((file) => file.replaceAll('\\', '/').replace(/\.vue$/, ''))
      .sort()

    expect(Object.keys(PAGES).sort()).toEqual(onDisk)
  })

  it('finds a violation when there is one', async () => {
    // A control, so a green run means axe looked: an unlabelled text field.
    page = await mount(
      defineComponent({ render: () => h('form', [h('p', 'Name'), h('input', { type: 'text' })]) }),
    )

    const results = await axe.run(page.el, { runOnly: { type: 'tag', values: TAGS }, rules: RULES })

    expect(results.violations.map((v) => v.id)).toContain('label')
  })

  for (const [name, props] of Object.entries(PAGES)) {
    it(name, async () => {
      const load = modules[`../../resources/js/Pages/${name}.vue`]
      expect(load, `${name}.vue is not under resources/js/Pages`).toBeTypeOf('function')

      const { default: component } = await load()
      shellPage.component = name
      // RM-694: a secret shown once is flash data, not a prop.
      const { flash = {}, ...pageProps } = props
      shellPage.flash = flash

      // Inside the default layout, as resources/js/app.js renders every page.
      page = await mount(
        defineComponent({
          render: () => h(UnsafeBanners, null, { default: () => h(component, pageProps) }),
        }),
      )
      await settle()

      /*
       * The page's own heading, outside the banners: UnsafeBanners and the
       * shell always write text, so a page component that rendered nothing
       * left the old guard, the whole text, non-empty and passed (RM-773,
       * B70-1).
       */
      const heading = [...page.el.querySelectorAll('h1')].find(
        (h1) => h1.closest('[data-unsafe-banners]') === null && h1.textContent.trim() !== '',
      )
      expect(
        heading,
        `${name} rendered no heading of its own, so axe would audit only the shell`,
      ).toBeDefined()

      const found = await violationsIn(document.body)

      // RM-751: then each dialog, sheet and menu, open.
      for (const opener of openers(page.el)) {
        if (!opener.isConnected) {
          continue
        }

        opener.click()
        await settle()
        found.push(
          ...(await violationsIn(document.body)).map(
            (line) =>
              `with "${opener.textContent.trim() || opener.getAttribute('aria-label')}" open: ${line}`,
          ),
        )
        await closeWhatIsOpen()
      }

      expect(found).toEqual([])
    })

    // RM-751: and with every form field in error, which no page was audited with.
    it(`${name}, with every field in error`, async () => {
      const { default: component } = await modules[`../../resources/js/Pages/${name}.vue`]()
      shellPage.component = name
      const { flash = {}, ...pageProps } = props
      shellPage.flash = flash
      formErrors.on = true

      try {
        page = await mount(
          defineComponent({
            render: () => h(UnsafeBanners, null, { default: () => h(component, pageProps) }),
          }),
        )
        await settle()

        expect(await violationsIn(document.body)).toEqual([])
      } finally {
        formErrors.on = false
      }
    })
  }

  // RM-751: the body-wide audit sees what the kit teleports out of the page.
  it('finds a violation in a teleported dialog', async () => {
    page = await mount(
      defineComponent({
        render: () =>
          h(Teleport, { to: 'body' }, [
            h('div', { role: 'dialog', 'aria-label': 'Version' }, [h('input', { type: 'text' })]),
          ]),
      }),
    )
    await settle()

    expect((await violationsIn(document.body)).join('\n')).toContain('label')
  })
})
