// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, reactive } from 'vue'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'

const post = vi.fn()
const formPost = vi.fn()
const destroy = vi.fn()
let forms
// The shared validation errors the page reads, which a test may fill.
const pageErrors = reactive({})
// RM-694: the webhook steps, with their secret, arrive as flash data.
const pageFlash = reactive({})

vi.mock('@inertiajs/vue3', () => ({
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  Head: { render: () => null },
  router: { post: (...args) => post(...args), delete: (...args) => destroy(...args) },
  usePage: () => ({ props: { errors: pageErrors }, flash: pageFlash }),
  useForm: (fields) => {
    const form = reactive({
      ...fields,
      errors: {},
      processing: false,
      transform(change) {
        this.change = change
        return this
      },
      post(url, options) {
        const { provider, host, name, token, username, url: address, account } = this
        // RM-822: the signing token's form sends that field alone, untransformed.
        const sent =
          'signing_token' in this
            ? { signing_token: this.signing_token }
            : address === undefined
              ? { provider, host, name, token, username }
              : { url: address, account }
        formPost(url, this.change ? this.change(sent) : sent, options)
      },
      reset(...names) {
        names.forEach((field) => (this[field] = ''))
      },
    })
    forms.push(form)
    return form
  },
}))

const { default: Repositories } =
  await import('../../resources/js/Pages/Organisations/Repositories.vue')

/*
 * The repositories page (§8.3.3, §8.3.6, §8.3.7; RM-39): what it sends, and
 * what it shows of a provider's words and of a secret. Who may reach it is
 * the server's decision and RepositoriesPageTest's subject.
 */
/*
 * Typed into the control a person uses, so a field bound to the wrong form
 * key, or to none, fails: setting the form object passed either way
 * (RM-773, B70-6).
 */
const type = (control, value, event = 'input') => {
  control.value = value
  control.dispatchEvent(new Event(event))
}

describe('Repositories page', () => {
  let page

  beforeEach(() => {
    kitEnvironment()
    forms = []
    post.mockClear()
    formPost.mockClear()
    delete pageFlash.webhook
    destroy.mockClear()
  })
  afterEach(() => page?.unmount())

  const t = new Proxy(
    {
      webhook_states: { provisioned: 'Set up.', manual_required: 'By hand.' },
      token_help: { github: 'For GitHub: `contents`.', bitbucket_cloud: 'For Bitbucket.' },
      statuses: { repository_connected: 'The repository is connected.' },
      connect_named: 'Connect :name',
      set_up_named: 'Set up the webhook of :name',
      new_secret_named: 'New secret for :name',
      new_secret_question: 'Replace the secret of :name?',
      remove_named: 'Remove :name',
      remove_question: 'Remove “:name”?',
      left_out: ':count left out.',
    },
    {
      get: (messages, key) =>
        typeof key !== 'string' || key.startsWith('__v') || key === 'then' || key === 'toJSON'
          ? undefined
          : (messages[key] ?? `[${key}]`),
      has: () => true,
    },
  )

  const listing = (overrides = {}) => ({
    account: 'a-1',
    owner: null,
    owners: ['acme'],
    needs_owner: false,
    next: null,
    left_out: 0,
    refusal: null,
    repositories: [
      {
        id: '99',
        name: 'acme/handbook',
        url: 'https://github.com/acme/handbook',
        private: true,
        archived: false,
        description: '<img src=x onerror=alert(1)>',
        connected: false,
      },
    ],
    ...overrides,
  })

  const render = (overrides = {}) =>
    mount(Repositories, {
      t,
      organisation: { slug: 'acme', name: 'Acme' },
      accounts: [
        { id: 'a-1', name: 'Docs', provider: 'github', host: 'github.com', can_browse: true },
        { id: 'a-2', name: 'Lab', provider: 'gitlab', host: 'gitlab.com', can_browse: false },
      ],
      repositories: [
        { id: 'r-1', name: 'github.com/acme/docs', webhook_state: 'provisioned' },
        { id: 'r-2', name: 'github.com/acme/site', webhook_state: 'manual_required' },
      ],
      providers: [
        { id: 'github', name: 'GitHub', usual_host: 'github.com', fixed_host: false },
        {
          id: 'bitbucket_cloud',
          name: 'Bitbucket Cloud',
          usual_host: 'bitbucket.org',
          fixed_host: true,
        },
        { id: 'gitea', name: 'Gitea', usual_host: null, fixed_host: false },
      ],
      browse: null,
      status: null,
      builds_enabled: true,
      ...overrides,
    })

  const labelled = (label) => page.el.querySelector(`[aria-label="${label}"]`)

  it('says when a connected repository will publish nothing', async () => {
    page = await render()
    expect(page.el.querySelector('[data-testid="builds-off"]')).toBeNull()
    page.unmount()

    page = await render({ builds_enabled: false })
    expect(page.el.querySelector('[data-testid="builds-off"]').textContent).toContain(
      '[builds_off]',
    )
  })

  it('sends an account and forgets its token whatever the answer', async () => {
    page = await render()
    type(page.el.querySelector('[data-testid="account-form"] [name="name"]'), 'Docs')
    type(page.el.querySelector('[data-testid="account-form"] [name="token"]'), 'not-a-real-token')
    await settle()

    page.el.querySelector('[data-testid="account-form"]').dispatchEvent(new Event('submit'))
    await settle()

    const [url, sent, options] = formPost.mock.calls[0]
    expect(url).toBe('/o/acme/source-accounts')
    expect(sent).toEqual({
      provider: 'github',
      host: null,
      name: 'Docs',
      token: 'not-a-real-token',
      username: null,
    })

    options.onFinish()
    expect(forms[0].token).toBe('')
    expect(forms[0].name).toBe('Docs')
  })

  it('asks for a server only where there can be another one', async () => {
    page = await render()
    const host = () => page.el.querySelector('#host')

    expect(host().required).toBe(false)
    forms[0].provider = 'gitea'
    await settle()
    expect(host().required).toBe(true)
    forms[0].provider = 'bitbucket_cloud'
    await settle()
    expect(host()).toBeNull()
    expect(page.el.querySelector('#token-help').textContent).toContain('For Bitbucket.')
  })

  it('connects a listed repository with the account it was listed by', async () => {
    page = await render({ browse: listing() })

    labelled('Connect acme/handbook').click()

    expect(post).toHaveBeenCalledWith(
      '/o/acme/repositories',
      { url: 'https://github.com/acme/handbook', provider_repo_id: '99', account: 'a-1' },
      expect.anything(),
    )
  })

  // RM-785 (B39-11): the refusal is in the row that was connected, not under the address form.
  it('shows a refused connection in its own row', async () => {
    page = await render({ browse: listing() })

    labelled('Connect acme/handbook').click()
    pageErrors.url = 'That address is not a repository.'
    await settle()

    try {
      const row = page.el.querySelector('[data-testid="row-refusal"]')
      expect(row.closest('tr').textContent).toContain('acme/handbook')
      expect(row.getAttribute('role')).toBe('alert')
      expect(page.el.textContent.match(/That address is not a repository\./g)).toHaveLength(1)
    } finally {
      delete pageErrors.url
    }
  })

  it("shows a provider's words as text", async () => {
    page = await render({ browse: listing() })

    const browse = page.el.querySelector('[data-testid="browse"]')
    expect(browse.textContent).toContain('<img src=x')
    expect(browse.querySelector('img')).toBeNull()
  })

  it('carries the owner and the cursor to the next page, encoded', async () => {
    page = await render({
      browse: listing({ owner: 'a&b', next: 'p 2', left_out: 3, left_out_label: '3 left out.' }),
    })

    const href = page.el.querySelector('[data-testid="next-page"]').getAttribute('href')
    const query = new URL(href, 'https://docup.example').searchParams
    expect(Object.fromEntries(query)).toEqual({ account: 'a-1', cursor: 'p 2', owner: 'a&b' })
    expect(page.el.querySelector('[data-testid="left-out"]').textContent.trim()).toBe('3 left out.')
  })

  it('lets an owner be typed when the provider will not list them', async () => {
    page = await render({
      browse: listing({
        owners: null,
        needs_owner: true,
        repositories: null,
        refusal: 'Choose a workspace.',
      }),
    })

    const owner = page.el.querySelector('#owner')
    expect(owner.tagName).toBe('INPUT')
    expect(owner.required).toBe(true)
    expect(page.el.querySelector('[data-testid="browse-refusal"]').textContent).toContain(
      'Choose a workspace.',
    )
  })

  it('sets up a webhook, and makes a new secret only when asked to', async () => {
    page = await render()

    expect(labelled('Set up the webhook of github.com/acme/docs')).toBeNull()
    labelled('Set up the webhook of github.com/acme/site').click()

    // RM-785 (B39-12): one press replaces nothing, since the old secret stops at once.
    labelled('New secret for github.com/acme/docs').click()
    await settle()
    const dialog = alertDialog()
    expect(dialog.textContent).toContain('Replace the secret of github.com/acme/docs?')
    expect(post.mock.calls).toHaveLength(1)
    dialog.querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(post.mock.calls.map(([url, sent]) => [url, sent])).toEqual([
      ['/o/acme/repositories/r-2/webhook', { new_secret: false }],
      ['/o/acme/repositories/r-1/webhook', { new_secret: true }],
    ])
  })

  // RM-822 (§13.1): GitLab's signing token, where its steps are.
  it('asks for a GitLab signing token only in GitLab steps, sends it, and forgets it', async () => {
    const steps = {
      id: 'r-1',
      provider: 'github',
      repository: 'github.com/acme/site',
      state: 'manual_required',
      reason: 'No token.',
      url: 'https://docup.example/_/webhook/x',
      events: ['push'],
      content_type: 'application/json',
      secret: null,
    }
    pageFlash.webhook = steps
    page = await render()
    expect(page.el.querySelector('[data-testid="signing-token-form"]')).toBeNull()
    page.unmount()

    pageFlash.webhook = { ...steps, provider: 'gitlab', repository: 'gitlab.com/acme/site' }
    page = await render()
    const field = page.el.querySelector('[data-testid="signing-token-form"] [name="signing_token"]')
    expect(field.getAttribute('type')).toBe('password')
    type(field, 'whsec_not-a-real-one')
    await settle()

    page.el.querySelector('[data-testid="signing-token-form"]').dispatchEvent(new Event('submit'))
    await settle()

    const [url, sent, options] = formPost.mock.calls.at(-1)
    expect(url).toBe('/o/acme/repositories/r-1/webhook')
    expect(sent).toEqual({ signing_token: 'whsec_not-a-real-one' })

    options.onFinish()
    expect(forms.find((form) => 'signing_token' in form).signing_token).toBe('')
  })

  it('shows the secret when there is one, and says where it went when there is not', async () => {
    const webhook = {
      repository: 'github.com/acme/site',
      state: 'manual_required',
      reason: 'No token.',
      url: 'https://docup.example/_/webhook/x',
      events: ['push'],
      content_type: 'application/json',
      secret: 'shown-once',
    }
    pageFlash.webhook = webhook
    page = await render()
    expect(page.el.querySelector('[data-testid="webhook-secret"]').textContent).toBe('shown-once')
    page.unmount()

    pageFlash.webhook = { ...webhook, secret: null }
    page = await render()
    expect(page.el.querySelector('[data-testid="webhook-secret"]')).toBeNull()
    expect(page.el.querySelector('[data-testid="webhook-steps"]').textContent).toContain(
      '[manual_secret_kept]',
    )
  })

  it('removes an account once it is confirmed, and browses only the ones that can list', async () => {
    page = await render()

    // 🛑 One press deletes nothing: the token cannot be brought back (RM-281).
    labelled('Remove Lab').click()
    await settle()
    const dialog = alertDialog()
    expect(dialog.textContent).toContain('Remove “Lab”?')
    expect(destroy).not.toHaveBeenCalled()

    expect(destroy).not.toHaveBeenCalled()
    dialog.querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(destroy).toHaveBeenCalledWith('/o/acme/source-accounts/a-2', expect.anything())
    expect(page.el.querySelectorAll('a[href*="?account="]')).toHaveLength(1)
  })
})
