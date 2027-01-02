// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { forms, messages, resetInertia, router } from './inertia-stub.js'
import { alertDialog, kitEnvironment, mount, openMenu, projectNav, settle } from './mount.js'

vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)

const { default: Versions } = await import('../../resources/js/Pages/Projects/Versions.vue')

const t = messages({
  states: { published: 'Published', empty: 'Nothing published', off: 'Switched off' },
  level_names: { public: 'Public', members: 'Members' },
  kind_names: { channel: 'Channel', release: 'Release' },
  upload_title: 'Upload a build to :version',
  upload_intro: 'The largest archive this installation takes is :megabytes MB.',
  actions_for: 'Actions for :version',
  read_named: 'Read :version',
  delete_title: 'Delete :version?',
  follows: 'Follows :ref',
  held_row: '“:version” has a change waiting for approval.',
  held_reject_question: 'Reject the change waiting on “:version”?',
  build_now: 'Build now',
  build_now_label: 'Build :version now',
})

const versions = [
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
    active: true,
    listed: false,
    published: false,
    visibility: 'members',
    is_default: false,
    follows: null,
    url: null,
  },
  {
    uuid: 'v-0',
    slug: 'v0',
    kind: 'release',
    language: 'en',
    active: false,
    listed: true,
    published: true,
    visibility: 'members',
    is_default: false,
    follows: null,
    url: 'https://guide.docs.example/en/v0/',
  },
]

const everything = { update: true, publish: true, visibility: true }
const BASE = '/o/acme/projects/guide/versions'

/*
 * RM-319 (§17 P48, D2). The versions of a project, and everything a person
 * may do to one. The page offers exactly what `may` allows and asks the
 * server for exactly the route the API has for it.
 */
describe('Projects/Versions', () => {
  let view

  beforeAll(() => kitEnvironment())
  beforeEach(() => resetInertia())
  afterEach(() => {
    view?.unmount()
    document.body.innerHTML = ''
  })

  const render = (overrides = {}) =>
    mount(Versions, {
      nav: projectNav,
      organisation: { slug: 'acme' },
      project: { uuid: 'p-1', slug: 'guide', name: 'Guide' },
      versions,
      may: everything,
      levels: ['public', 'authenticated', 'members', 'restricted'],
      upload_limit_megabytes: 1024,
      t,
      ...overrides,
    })

  const row = (slug) => view.el.querySelector(`[data-version-row="${slug}"]`)
  const panel = () => document.body.querySelector('[data-version-panel]')

  async function choose(uuid, action) {
    await openMenu(view.el.querySelector(`[data-version-actions="${uuid}"]`))
    const item = document.body.querySelector(`[data-version-menu] [data-action="${action}"]`)
    expect(item, `the menu does not offer ${action}`).not.toBeNull()
    item.click()
    await settle()
  }

  async function offered(uuid) {
    await openMenu(view.el.querySelector(`[data-version-actions="${uuid}"]`))
    const actions = [...document.body.querySelectorAll('[data-version-menu] [data-action]')].map(
      (item) => item.dataset.action,
    )
    document.body.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, key: 'Escape' }))
    await settle()

    return actions
  }

  it('says what each version is: its state in a word, its readers, and which is the default', async () => {
    view = await render()

    expect(row('latest').querySelector('[data-version-state]').dataset.versionState).toBe(
      'published',
    )
    expect(row('latest').querySelector('[data-version-state]').textContent.trim()).toBe('Published')
    expect(row('latest').querySelector('[data-version-default]')).not.toBeNull()
    expect(row('latest').textContent).toContain('Follows main')

    // Switched on with nothing in it is not the same as switched off.
    expect(row('v1').querySelector('[data-version-state]').dataset.versionState).toBe('empty')
    expect(row('v1').querySelector('[data-version-default]')).toBeNull()
    expect(row('v1').textContent).toContain('[hidden]')
    expect(row('v1').textContent).toContain('Members')

    // Switched off wins over published: nobody is reading it.
    expect(row('v0').querySelector('[data-version-state]').dataset.versionState).toBe('off')
    expect(row('latest').textContent).not.toContain('[hidden]')
  })

  it('makes a published version’s name the link to where it is read, and no other', async () => {
    view = await render()

    const link = row('latest').querySelector('[data-version-read]')
    expect(link.getAttribute('href')).toBe('https://guide.docs.example/en/latest/')
    // RM-347: it leaves the dashboard, so it opens a new tab and says so.
    expect(link.getAttribute('aria-label')).toBe('Read latest (opens in a new tab)')
    expect(link.getAttribute('target')).toBe('_blank')
    expect(link.getAttribute('rel')).toBe('noopener noreferrer')

    expect(row('v1').querySelector('[data-version-read]')).toBeNull()
    expect(row('v1').querySelector('a')).toBeNull()
  })

  it('offers somebody who may only read nothing to press, and says why', async () => {
    view = await render({ may: { update: false, publish: false, visibility: false } })

    expect(view.el.querySelector('[data-add-version]')).toBeNull()
    expect(view.el.querySelector('[data-version-actions]')).toBeNull()
    expect(view.el.querySelector('[data-version-upload]')).toBeNull()
    expect(view.el.textContent).toContain('[no_changes]')
    // The reading link is still there: it changes nothing.
    expect(row('latest').querySelector('[data-version-read]')).not.toBeNull()
  })

  it('offers somebody who may only publish the upload, and no menu that would open empty', async () => {
    view = await render({ may: { update: false, publish: true, visibility: false } })

    expect(view.el.querySelectorAll('[data-version-upload]')).toHaveLength(3)
    expect(view.el.querySelector('[data-version-actions]')).toBeNull()
    expect(view.el.querySelector('[data-add-version]')).toBeNull()
    expect(view.el.textContent).not.toContain('[no_changes]')
  })

  it('offers in the menu what fits the version and what this person may do', async () => {
    view = await render()

    // The default is not offered "make it the default".
    expect(await offered('v-latest')).toEqual(['rename', 'switch-off', 'hide', 'reading', 'delete'])
    // Hidden already, so the offer is to show it.
    expect(await offered('v-1')).toEqual([
      'default',
      'rename',
      'switch-off',
      'show',
      'reading',
      'delete',
    ])
    // Switched off cannot be the default, so that is not offered either.
    expect(await offered('v-0')).toEqual(['rename', 'switch-on', 'hide', 'reading', 'delete'])
  })

  it('leaves who can read out of the menu for somebody without that capability', async () => {
    view = await render({ may: { update: true, publish: true, visibility: false } })

    expect(await offered('v-1')).toEqual(['default', 'rename', 'switch-off', 'show', 'delete'])
  })

  it('asks the server for one thing a press: default, switch off, show', async () => {
    view = await render()

    await choose('v-1', 'default')
    expect(router.put).toHaveBeenCalledWith(`${BASE}/v-1/default`, {}, expect.any(Object))

    await choose('v-1', 'switch-off')
    expect(router.patch).toHaveBeenLastCalledWith(
      `${BASE}/v-1`,
      { active: false },
      expect.any(Object),
    )

    await choose('v-1', 'show')
    expect(router.patch).toHaveBeenLastCalledWith(
      `${BASE}/v-1`,
      { listed: true },
      expect.any(Object),
    )

    await choose('v-0', 'switch-on')
    expect(router.patch).toHaveBeenLastCalledWith(
      `${BASE}/v-0`,
      { active: true },
      expect.any(Object),
    )
  })

  it('shows what the server refused, as an alert', async () => {
    view = await render()

    await choose('v-1', 'default')
    router.put.mock.calls[0][2].onError({ default: 'That version is switched off.' })
    await settle()

    const refusal = view.el.querySelector('[data-testid="versions-refusal"]')
    expect(refusal.getAttribute('role')).toBe('alert')
    expect(refusal.textContent).toContain('That version is switched off.')
  })

  it('renames in a panel that starts from the current name', async () => {
    view = await render()
    const [, , renameForm] = forms

    await choose('v-1', 'rename')

    expect(panel().textContent).toContain('[rename_title]')
    expect(panel().querySelector('#rename-slug').value).toBe('v1')

    renameForm.slug = 'v1.0'
    panel()
      .querySelector('form')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(renameForm.patch).toHaveBeenCalledWith(`${BASE}/v-1`, expect.any(Object))
  })

  it('changes who can read in a panel that starts from the current level', async () => {
    view = await render()
    const [, , , readingForm] = forms

    await choose('v-1', 'reading')

    expect(readingForm.visibility).toBe('members')
    expect(panel().querySelectorAll('[role="radio"]')).toHaveLength(4)
    expect(panel().querySelector('[role="radio"][aria-checked="true"]').id).toBe('reading-members')

    panel()
      .querySelector('form')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(readingForm.put).toHaveBeenCalledWith(`${BASE}/v-1/visibility`, expect.any(Object))
  })

  it('adds a version from the header’s button', async () => {
    view = await render()
    const [addForm] = forms

    view.el.querySelector('[data-add-version]').click()
    await settle()

    expect(panel().querySelector('[data-testid="add-version"]')).not.toBeNull()
    // Only the kinds a person may create by hand.
    expect([...panel().querySelectorAll('#version-kind option')].map((o) => o.value)).toEqual([
      'channel',
      'release',
    ])

    panel()
      .querySelector('form')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(addForm.post).toHaveBeenCalledWith(BASE, expect.any(Object))
  })

  it('uploads the chosen archive as a file, and not before one is chosen', async () => {
    view = await render()
    const [, uploadForm] = forms

    view.el.querySelector('[data-version-upload="v-1"]').click()
    await settle()

    const submit = panel().querySelector('button[type="submit"]')
    expect(submit.disabled).toBe(true)
    expect(panel().textContent).toContain('is 1024 MB')

    const archive = new File(['x'], 'site.tar.gz', { type: 'application/gzip' })
    const input = panel().querySelector('input[type="file"]')
    Object.defineProperty(input, 'files', { value: [archive] })
    input.dispatchEvent(new Event('change', { bubbles: true }))
    await settle()

    expect(uploadForm.archive).toBe(archive)
    expect(submit.disabled).toBe(false)

    panel()
      .querySelector('form')
      .dispatchEvent(new Event('submit', { cancelable: true }))

    expect(uploadForm.post).toHaveBeenCalledWith(
      `${BASE}/v-1/uploads`,
      expect.objectContaining({ forceFormData: true }),
    )
  })

  it('shows how far an upload has got', async () => {
    view = await render()
    const [, uploadForm] = forms

    view.el.querySelector('[data-version-upload="v-1"]').click()
    await settle()
    expect(panel().querySelector('progress')).toBeNull()

    uploadForm.progress = { percentage: 40 }
    await settle()

    expect(panel().querySelector('progress').value).toBe(40)
  })

  it('says what the server refused beside the field it is about', async () => {
    view = await render()
    const [, uploadForm] = forms

    view.el.querySelector('[data-version-upload="v-1"]').click()
    await settle()
    uploadForm.errors = { archive: 'contract.index_missing: there is no html/index.html' }
    await settle()

    const input = panel().querySelector('input[type="file"]')
    const error = panel().querySelector('[role="alert"]')

    expect(error.textContent).toContain('contract.index_missing')
    expect(input.getAttribute('aria-invalid')).toBe('true')
    expect(input.getAttribute('aria-describedby')).toContain(error.id)
  })

  it('asks before deleting, by name, and deletes only on the second press', async () => {
    view = await render()

    await choose('v-1', 'delete')

    const dialog = alertDialog()
    expect(dialog.textContent).toContain('Delete v1?')
    expect(dialog.textContent).toContain('[delete_body]')
    expect(router.delete).not.toHaveBeenCalled()

    expect(router.delete).not.toHaveBeenCalled()
    dialog.querySelector('[data-testid="confirm"]').click()
    await settle()

    expect(router.delete).toHaveBeenCalledWith(`${BASE}/v-1`, expect.any(Object))
  })

  it('deletes nothing when the question is cancelled', async () => {
    view = await render()

    await choose('v-1', 'delete')
    const cancel = [...alertDialog().querySelectorAll('button')].find(
      (button) => button.textContent.trim() === '[cancel]',
    )
    cancel.click()
    await settle()

    expect(router.delete).not.toHaveBeenCalled()
    expect(document.body.querySelector('[data-version-delete]')).toBeNull()
  })

  it('says so when there are no versions, and still offers to add one', async () => {
    view = await render({ versions: [] })

    expect(view.el.textContent).toContain('[empty]')
    expect(view.el.querySelector('table')).toBeNull()
    expect(view.el.querySelector('[data-add-version]')).not.toBeNull()
  })

  it('shows what the last request did', async () => {
    view = await render({ status: 'Version “v2” was added.' })

    const status = view.el.querySelector('[data-testid="versions-status"]')
    expect(status.getAttribute('role')).toBe('status')
    expect(status.textContent).toContain('Version “v2” was added.')
  })

  // RM-366: §8.8.7's held change, decided here by somebody who may publish.
  it('offers to approve or reject a held change, and asks before rejecting', async () => {
    const held = versions.map((version) =>
      version.slug === 'v1' ? { ...version, held: { mounts_changed: 1, since: null } } : version,
    )
    view = await render({ versions: held })

    const item = view.el.querySelector('[data-held="v1"]')
    expect(item.textContent).toContain('“v1” has a change waiting for approval.')
    expect(view.el.querySelector('[data-held="latest"]')).toBeNull()

    item.querySelector('[data-held-approve="v1"]').click()
    await settle()
    expect(router.post).toHaveBeenCalledWith(
      `${BASE}/v-1/held-change/approve`,
      {},
      expect.any(Object),
    )

    item.querySelector('[data-held-reject="v1"]').click()
    await settle()
    expect(alertDialog().textContent).toContain('Reject the change waiting on “v1”?')
    expect(router.post).toHaveBeenCalledTimes(1)

    alertDialog().querySelector('[data-testid="confirm"]').click()
    await settle()
    expect(router.post).toHaveBeenLastCalledWith(
      `${BASE}/v-1/held-change/reject`,
      {},
      expect.any(Object),
    )
  })

  // RM-408: "Build now", offered only where a build can start.
  it('offers Build now only on a version that can be built, and asks for the build', async () => {
    const buildable = versions.map((version) =>
      version.slug === 'v1' ? { ...version, buildable: true } : { ...version, buildable: false },
    )
    view = await render({ versions: buildable })

    expect(view.el.querySelector('[data-version-build="v-latest"]')).toBeNull()

    const button = view.el.querySelector('[data-version-build="v-1"]')
    expect(button.getAttribute('aria-label')).toBe('Build v1 now')
    expect(button.textContent).toContain('Build now')

    button.click()
    await settle()
    expect(router.post).toHaveBeenCalledWith(`${BASE}/v-1/build`, {}, expect.any(Object))

    // RM-786 (B40-17): a second press before the answer sends nothing more.
    router.post.mock.calls[0][2].onStart()
    await settle()
    expect(button.disabled).toBe(true)
    button.click()
    expect(router.post).toHaveBeenCalledTimes(1)

    router.post.mock.calls[0][2].onFinish()
    await settle()
    expect(button.disabled).toBe(false)
  })

  it('leaves the focus on Build now after the build is asked for (RM-706)', async () => {
    const buildable = versions.map((version) => ({ ...version, buildable: version.slug === 'v1' }))
    view = await render({ versions: buildable })

    const button = view.el.querySelector('[data-version-build="v-1"]')
    button.focus()
    button.click()
    await settle()

    router.post.mock.calls[0][2].onSuccess()
    await settle()

    expect(document.activeElement).toBe(button)
    expect(document.activeElement).not.toBe(view.el.querySelector('[data-add-version]'))
  })

  it('shows no held changes when none is waiting', async () => {
    view = await render()

    expect(view.el.querySelector('[data-testid="held-changes"]')).toBeNull()
  })
  // RM-812: §8.8.5's rollback and pin, on the page.
  describe('Roll back and unpin', () => {
    const mayRollBack = { ...everything, rollback: true }
    const pinned = versions.map((version) =>
      version.uuid === 'v-latest'
        ? { ...version, pinned: true, pinned_reason: 'Search broke in 2.1' }
        : { ...version, pinned: false, pinned_reason: null },
    )

    it('shows a pinned version and why, to everybody who can see the page', async () => {
      view = await render({
        versions: pinned,
        may: { update: false, publish: false, visibility: false, rollback: false },
      })

      expect(row('latest').querySelector('[data-version-pinned]').textContent).toContain('[pinned]')
      expect(
        row('latest').querySelector('[data-version-pin-reason="v-latest"]').textContent,
      ).toContain('[pinned_because]')
      expect(row('v1').querySelector('[data-version-pinned]')).toBeNull()
    })

    it('offers roll back on a published version and unpin on a pinned one, only with the capability', async () => {
      view = await render({ versions: pinned, may: mayRollBack })
      expect(await offered('v-latest')).toEqual(expect.arrayContaining(['rollback', 'unpin']))
      expect(await offered('v-1')).not.toContain('rollback')
      view.unmount()

      view = await render({ versions: pinned })
      expect(await offered('v-latest')).not.toContain('rollback')
      expect(await offered('v-latest')).not.toContain('unpin')
    })

    it('rolls back from a panel, with the reason typed', async () => {
      view = await render({ versions: pinned, may: mayRollBack })
      const rollbackForm = forms.find((form) => 'reason' in form)

      await choose('v-latest', 'rollback')
      expect(panel().textContent).toContain('[rollback_title]')
      expect(panel().textContent).toContain('[rollback_help]')

      const reason = panel().querySelector('input[name="reason"]')
      reason.value = 'The new theme hides the menu'
      reason.dispatchEvent(new Event('input'))
      await settle()
      panel()
        .querySelector('form')
        .dispatchEvent(new Event('submit', { cancelable: true }))

      expect(rollbackForm.reason).toBe('The new theme hides the menu')
      expect(rollbackForm.post).toHaveBeenCalledWith(
        `${BASE}/v-latest/rollback`,
        expect.any(Object),
      )
    })

    it('unpins with the API’s route', async () => {
      view = await render({ versions: pinned, may: mayRollBack })

      await choose('v-latest', 'unpin')

      expect(router.delete).toHaveBeenCalledWith(`${BASE}/v-latest/pin`, expect.any(Object))
    })
  })

  // RM-418: §8.5.3's build schedules, on the page.
  describe('Scheduled builds', () => {
    const schedules = [
      {
        uuid: 's-1',
        version: null,
        cron_expression: '0 2 * * *',
        timezone: 'Europe/London',
        enabled: true,
        next_run: '2027-01-03 02:00 GMT',
      },
    ]
    const scheduleForm = () => forms.find((form) => 'cron_expression' in form)

    it('lists each schedule with its next build, and offers changes only to somebody who may', async () => {
      view = await render({ schedules })
      const item = view.el.querySelector('[data-schedule="s-1"]')
      expect(item.textContent).toContain('[schedule_default_version]')
      expect(item.textContent).toContain('0 2 * * *')
      expect(item.textContent).toContain('2027-01-03 02:00 GMT')
      expect(view.el.querySelector('[data-testid="schedule-form"]')).not.toBeNull()
      view.unmount()

      view = await render({ schedules, may: { update: false, publish: true, visibility: false } })
      expect(view.el.querySelector('[data-schedule="s-1"]')).not.toBeNull()
      expect(view.el.querySelector('[data-schedule-remove="s-1"]')).toBeNull()
      expect(view.el.querySelector('[data-testid="schedule-form"]')).toBeNull()
      view.unmount()

      view = await render()
      expect(view.el.querySelector('[data-testid="schedules"]').textContent).toContain(
        '[schedules_empty]',
      )
    })

    it('adds a schedule for the version chosen, from what was typed', async () => {
      view = await render()
      const form = view.el.querySelector('[data-testid="schedule-form"]')

      const version = form.querySelector('select[name="version"]')
      version.value = 'v-1'
      version.dispatchEvent(new Event('change'))
      const cron = form.querySelector('input[name="cron_expression"]')
      cron.value = '30 3 * * 1'
      cron.dispatchEvent(new Event('input'))
      const zone = form.querySelector('input[name="timezone"]')
      expect(zone.value).toBe('UTC')
      zone.value = 'Europe/Paris'
      zone.dispatchEvent(new Event('input'))
      await settle()

      form.dispatchEvent(new Event('submit'))
      await settle()

      const sent = scheduleForm()
      expect(sent.post).toHaveBeenCalledWith('/o/acme/projects/guide/schedules', expect.any(Object))
      expect([sent.version, sent.cron_expression, sent.timezone]).toEqual([
        'v-1',
        '30 3 * * 1',
        'Europe/Paris',
      ])
    })

    it('removes a schedule only once the person confirms', async () => {
      view = await render({ schedules })

      view.el.querySelector('[data-schedule-remove="s-1"]').click()
      await settle()
      expect(alertDialog().textContent).toContain('[schedule_remove_question]')
      expect(router.delete).not.toHaveBeenCalled()

      alertDialog().querySelector('[data-testid="confirm"]').click()
      await settle()
      expect(router.delete).toHaveBeenCalledWith(
        '/o/acme/projects/guide/schedules/s-1',
        expect.any(Object),
      )
    })
  })
})
