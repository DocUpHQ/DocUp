// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * A stand-in for Inertia, for page tests that need to see what a page asked
 * the server for (RM-319). Used as
 *
 *   vi.mock('@inertiajs/vue3', async () => (await import('./inertia-stub.js')).stub)
 *
 * and read through the same module: `router` records the visits a page made
 * without a form, and `forms` holds every form a page created, in the order
 * it created them. Nothing here reaches a network.
 */
import { vi } from 'vitest'
import { h, reactive } from 'vue'

export const router = {
  get: vi.fn(),
  post: vi.fn(),
  put: vi.fn(),
  patch: vi.fn(),
  delete: vi.fn(),
  visit: vi.fn(),
  reload: vi.fn(),
}

/** The one poll a page made with `usePoll` (RM-336), and whether it runs. */
export const poll = { interval: null, options: null, start: vi.fn(), stop: vi.fn() }

function usePoll(interval, options) {
  poll.interval = interval
  poll.options = options

  return { start: poll.start, stop: poll.stop }
}

/** Every form the page under test made with `useForm`, oldest first. */
export const forms = []

function useForm(fields) {
  const initial = { ...fields }
  const form = reactive({
    ...fields,
    errors: {},
    processing: false,
    progress: null,
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
    reset: vi.fn(() => Object.assign(form, initial)),
    clearErrors: vi.fn(() => (form.errors = {})),
    // Inertia's own: what is sent is the callback's answer. Kept so a test can read it.
    transformer: null,
    transform: vi.fn((callback) => {
      form.transformer = callback
      return form
    }),
  })

  forms.push(form)

  return form
}

/** The validation errors the page under test is given, as Inertia shares them. */
export const pageErrors = {}

/** The flash data the page under test is given: a secret shown once (RM-694). */
export const pageFlash = {}

export const stub = {
  Head: { render: () => null },
  Link: {
    props: { href: { type: String, default: '#' } },
    setup:
      (props, { slots }) =>
      () =>
        h('a', { href: props.href }, slots.default?.()),
  },
  router,
  useForm,
  usePoll,
  // RM-347: the shell's words a shared part reads.
  usePage: () => ({
    props: { shell: { t: { new_tab: 'opens in a new tab' } }, errors: pageErrors },
    flash: pageFlash,
  }),
}

/** Forget what the last test's page asked for. */
export function resetInertia() {
  forms.length = 0
  Object.keys(pageErrors).forEach((key) => delete pageErrors[key])
  Object.keys(pageFlash).forEach((key) => delete pageFlash[key])
  Object.values(router).forEach((visit) => visit.mockClear())
  poll.start.mockClear()
  poll.stop.mockClear()
}

/**
 * Translations: every key answers with its own name in brackets, so a page
 * renders visible text, and `extra` answers for the keys a test cares about
 * (a nested list of names, say). Vue's internal probes answer undefined, so
 * the object is not mistaken for a ref.
 */
export function messages(extra = {}) {
  return new Proxy(extra, {
    get: (target, key) => {
      if (Object.hasOwn(target, key)) return target[key]

      return typeof key === 'string' && !key.startsWith('__v') && key !== 'then' && key !== 'toJSON'
        ? `[${key}]`
        : undefined
    },
    has: () => true,
  })
}
