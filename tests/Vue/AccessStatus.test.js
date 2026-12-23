// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, reactive } from 'vue'
import { alertDialog, kitEnvironment, mount, projectNav, settle } from './mount.js'

const remove = vi.fn()
const post = vi.fn()
let errors = {}
let formErrors = {}
const forms = []

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  Head: defineComponent({ render: () => null }),
  router: {
    patch: vi.fn(),
    post: (...args) => post(...args),
    delete: (...args) => remove(...args),
  },
  usePage: () => ({ props: { errors } }),
  useForm: (fields) => {
    const form = reactive({ ...fields, errors: formErrors, processing: false, reset: vi.fn() })
    // RM-703: transform() is kept, so a test can see what is posted.
    form.transform = (callback) => {
      form.transformed = callback
      return form
    }
    form.post = vi.fn(() => {
      form.posted = form.transformed ? form.transformed({ ...form }) : { ...form }
    })
    forms.push(form)
    return form
  },
}))

const { default: Access } = await import('../../resources/js/Pages/Projects/Access.vue')

/*
 * §9.5.2 (RM-71): the access controllers flash a status as a code, such as
 * `binding-created`. The reader is shown the code's message in their locale,
 * never the code. A code with no message, such as one typed into the query
 * string, is shown as itself, as text.
 */
describe('Access page', () => {
  let page

  afterEach(() => {
    page?.unmount()
    remove.mockClear()
    post.mockClear()
    errors = {}
    formErrors = {}
  })

  const t = new Proxy(
    {
      title: 'Access — :project',
      statuses: {
        'binding-created': 'Binding created. It starts as a draft.',
        'binding-probe-failed': 'The probe failed. The binding stays where it is.',
      },
      delete: 'Delete',
      remove: 'Remove',
      revoke: 'Revoke',
      cancel: 'Cancel',
      delete_binding_question: 'Delete :name?',
      remove_allow_question: 'Remove :name? Readers may lose access.',
      remove_deny_question: 'Remove :name? Readers may get in.',
      revoke_question: 'Revoke :name?',
    },
    {
      get: (messages, key) =>
        typeof key !== 'string' || key.startsWith('__v') || key === 'then' || key === 'toJSON'
          ? undefined
          : (messages[key] ?? `[${key}]`),
      has: () => true,
    },
  )

  const props = (status) => ({
    t,
    status,
    organisation: { slug: 'acme' },
    project: { slug: 'guide', name: 'Guide', visibility: 'private' },
    nav: projectNav,
    bindings: [],
    policy: null,
    requirementChoices: [],
    shareLinks: [],
  })

  const banner = () => page.el.querySelector('[data-testid="access-status"]')

  it('shows the message for a status code, not the code', async () => {
    page = await mount(Access, props('binding-created'))

    expect(banner().textContent.trim()).toBe('Binding created. It starts as a draft.')
  })

  it('shows nothing for a code it has no message for (RM-705)', async () => {
    page = await mount(Access, props('<b>not-a-code</b>'))

    expect(banner()).toBeNull()
  })

  it('shows a failed probe as a refusal, not as success (RM-705)', async () => {
    page = await mount(Access, props('binding-probe-failed'))

    expect(banner().dataset.tone).toBe('danger')
    expect(banner().getAttribute('role')).toBe('alert')
    expect(page.el.textContent).toContain('The probe failed.')
  })

  it('reads ?status= once and takes it out of the address (RM-705)', async () => {
    window.history.replaceState(
      null,
      '',
      '/o/acme/projects/guide/access?status=binding-created&tab=1',
    )
    page = await mount(Access, props(null))

    expect(banner().textContent.trim()).toBe('Binding created. It starts as a draft.')
    expect(window.location.search).toBe('?tab=1')
    window.history.replaceState(null, '', '/')
  })

  it('ignores any other text in ?status= (RM-705)', async () => {
    window.history.replaceState(null, '', '/o/acme/projects/guide/access?status=You%20are%20safe')
    page = await mount(Access, props(null))

    expect(banner()).toBeNull()
    window.history.replaceState(null, '', '/')
  })

  it('shows no banner without a status', async () => {
    page = await mount(Access, props(null))

    expect(banner()).toBeNull()
  })

  // §9.5.1 (WCAG 3.3.4, RM-281): none of these can be undone, so each asks.
  it.each([
    ['delete-binding-corp', 'Delete corp?', '/access/bindings/b-1'],
    ['remove-rule-staff', 'Remove staff? Readers may lose access.', '/access/policy/rules/r-1'],
    ['remove-rule-blocked', 'Remove blocked? Readers may get in.', '/access/policy/rules/r-2'],
    ['revoke-press', 'Revoke press?', '/access/share-links/s-1'],
  ])('asks before %s, and acts only on the second press', async (button, question, path) => {
    kitEnvironment()
    page = await mount(Access, {
      ...props(null),
      bindings: [{ id: 'b-1', name: 'corp', type: 'oidc', state: 'active', probe: null }],
      policy: {
        id: 'p-1',
        rules: [
          { id: 'r-1', label: 'staff', effect: 'allow', requirement: {} },
          { id: 'r-2', label: 'blocked', effect: 'deny', requirement: {} },
        ],
      },
      shareLinks: [{ id: 's-1', label: 'press', kind: 'shared_link', uses: 0, revoked_at: null }],
    })

    const opener = page.el.querySelector(`[data-testid="${button}"]`)
    expect(alertDialog(), 'nothing is asked before the button is pressed').toBeNull()

    opener.click()
    await settle()
    const dialog = alertDialog()
    const [cancel] = dialog.querySelectorAll('button')

    // The dialog is named by what will be done and described by the question.
    expect(
      document.getElementById(dialog.getAttribute('aria-describedby')).textContent.trim(),
    ).toBe(question)
    expect(
      document.getElementById(dialog.getAttribute('aria-labelledby')).textContent.trim(),
    ).not.toBe('')
    expect(cancel.textContent.trim(), 'the safe answer comes first').toBe('Cancel')

    cancel.click()
    await settle()
    expect(alertDialog()).toBeNull()
    expect(remove).not.toHaveBeenCalled()

    opener.click()
    await settle()
    expect(remove).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(alertDialog()).toBeNull()
    expect(remove).toHaveBeenCalledTimes(1)
    expect(remove.mock.calls[0][0]).toBe(`/o/acme/projects/guide${path}`)
  })

  // SPEC 8.12.7 (RM-774, B73-9): a policy that may admit by network alone is marked weak.
  it.each([
    [true, true],
    [false, false],
  ])('marks a network-only policy as weak only when it is one (%s)', async (allowed, shown) => {
    page = await mount(Access, {
      ...props(null),
      policy: { id: 'p-1', rules: [], allow_network_only_access: allowed },
    })

    expect(page.el.querySelector('[data-testid="network-only-warning"]') !== null).toBe(shown)
  })

  // §9.5.1 (WCAG 3.1.2, RM-281).
  it("marks a refusal's English as English, and nothing else", async () => {
    errors = { binding: 'binding.not_verified: verify it first', rule: 'Le champ est obligatoire.' }
    page = await mount(Access, { ...props(null), policy: { id: 'p-1', rules: [] } })

    expect(page.el.querySelector('[data-testid="binding-error"]').getAttribute('lang')).toBe('en')
    expect(page.el.querySelector('[data-testid="rule-error"]').hasAttribute('lang')).toBe(false)
  })

  // §9.5.1 (WCAG 3.3.1 and 3.3.3, RM-281): every field the controllers check.
  it('says beside each field what was wrong with it', async () => {
    formErrors = new Proxy({}, { get: (_, name) => `bad ${String(name)}`, has: () => true })
    page = await mount(Access, {
      ...props(null),
      bindings: [{ id: 'b-1', name: 'links', type: 'shared_link', state: 'verifying' }],
      policy: { id: 'p-1', rules: [] },
    })
    page.el.querySelector('[data-testid="test-login-links"]').click()
    await nextTick()

    const fields = [...page.el.querySelectorAll('[name]:not([type="checkbox"])')]
    expect(fields.map((field) => field.name).sort()).toEqual(
      [
        ...['credential', 'password'],
        ...['type', 'name', 'issuer', 'client_id', 'client_secret', 'provisioning', 'config'],
        ...['label', 'effect', 'requirement', 'versions', 'paths'],
        ...['binding_id', 'kind', 'label', 'expires_at', 'max_uses', 'password'],
      ].sort(),
    )

    for (const field of fields) {
      const message = document.getElementById(field.getAttribute('aria-describedby'))

      expect(field.getAttribute('aria-invalid'), field.name).toBe('true')
      expect(message.textContent, field.name).toBe(`bad ${field.name}`)
      expect(message.getAttribute('role')).toBe('alert')
      expect(message.closest('label'), 'not part of the field’s name').toBeNull()
    }
  })

  it('calls no field wrong before the server has', async () => {
    page = await mount(Access, { ...props(null), policy: { id: 'p-1', rules: [] } })

    expect(page.el.querySelector('[aria-invalid], [aria-describedby]')).toBeNull()
  })

  // §9.5.1 (WCAG 2.4.5 and 2.4.1, RM-281).
  it('links back to the project, before the main landmark', async () => {
    page = await mount(Access, props(null))

    const nav = page.el.querySelector('nav')
    const links = [...nav.querySelectorAll('a')]

    expect(nav.getAttribute('aria-label')).toBe('Project settings')
    expect(links.map((a) => a.getAttribute('href'))).toEqual([
      '/o/acme/projects/guide',
      '/o/acme/projects/guide/access',
    ])
    expect(links.map((a) => a.getAttribute('aria-current'))).toEqual([null, 'page'])
    expect(nav.compareDocumentPosition(page.el.querySelector('main'))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    )
  })

  // RM-371: exactly the OIDC driver's modes, so what is sent is what the driver accepts.
  it("offers the OIDC driver's three provisioning modes, by value", async () => {
    page = await mount(Access, props(null))

    const options = [...page.el.querySelectorAll('select[name="provisioning"] option')]

    expect(options.map((option) => option.value)).toEqual([
      'disabled',
      'create_reader',
      'create_reader_and_map_groups',
    ])
  })

  // RM-370: a password binding is made with its password, typed twice, and the rules said beside it.
  it('asks for the shared password, twice, for a password binding', async () => {
    page = await mount(Access, props(null))

    expect(page.el.querySelector('input[name="password_confirmation"]')).toBeNull()

    const type = page.el.querySelector('select[name="type"]')
    type.value = 'password'
    type.dispatchEvent(new Event('change'))
    await settle()

    const password = page.el.querySelector('[data-testid="binding-form"] input[name="password"]')
    const again = page.el.querySelector(
      '[data-testid="binding-form"] input[name="password_confirmation"]',
    )

    expect(password.getAttribute('type')).toBe('password')
    expect(password.getAttribute('autocomplete')).toBe('new-password')
    expect(again.getAttribute('type')).toBe('password')
    const help = document.getElementById(password.getAttribute('aria-describedby'))
    expect(help.textContent).toContain('[password_rules]')
    expect(page.el.querySelector('select[name="provisioning"]')).toBeNull()
  })

  // RM-370: and only a password binding offers a new password.
  it("offers to change a password binding's password, and only that binding's", async () => {
    page = await mount(Access, {
      ...props(null),
      bindings: [
        { id: 'b-1', name: 'handbook', type: 'password', state: 'active', probe: null },
        { id: 'b-2', name: 'corp', type: 'oidc', state: 'active', probe: null },
      ],
    })

    expect(page.el.querySelector('[data-testid="change-password-corp"]')).toBeNull()
    expect(page.el.querySelector('[data-testid="change-password-form"]')).toBeNull()

    page.el.querySelector('[data-testid="change-password-handbook"]').click()
    await settle()

    const form = page.el.querySelector('[data-testid="change-password-form"]')
    expect(form.querySelector('input[name="password"]').getAttribute('type')).toBe('password')
    expect(form.querySelector('input[name="password_confirmation"]')).not.toBeNull()
  })

  // 🛑 RM-703: a share link's expiry is posted as an absolute time, not as the field's local time.
  it("posts a share link's expiry as an absolute time", async () => {
    forms.length = 0
    page = await mount(Access, {
      ...props(null),
      bindings: [
        { id: 'b-1', name: 'handbook', type: 'shared_link', state: 'active', probe: null },
      ],
    })

    const share = forms.find((form) => 'expires_at' in form)
    share.expires_at = '2027-01-15T18:00'
    page.el.querySelector('[data-testid="share-form"]').dispatchEvent(new Event('submit'))
    await settle()

    expect(share.post).toHaveBeenCalled()
    expect(share.posted.expires_at).toBe(new Date('2027-01-15T18:00').toISOString())
  })

  // RM-373: every reader session on the project, ended now, after the question.
  it('signs every reader out only after asking', async () => {
    page = await mount(Access, props(null))

    page.el.querySelector('[data-testid="sign-readers-out"]').click()
    await settle()
    expect(alertDialog().textContent).toContain('[sign_readers_out_question]')
    expect(post).not.toHaveBeenCalled()

    expect(post).not.toHaveBeenCalled()
    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0][0]).toBe('/o/acme/projects/guide/access/reader-sessions/revoke')
  })
})
