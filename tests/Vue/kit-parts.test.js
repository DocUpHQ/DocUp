// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { alertDialog, kitEnvironment, mount, settle } from './mount.js'
import BuildState from '../../resources/js/Components/BuildState.vue'
import CheckField from '../../resources/js/Components/CheckField.vue'
import ConfirmButton from '../../resources/js/Components/ConfirmButton.vue'
import ExternalLink from '../../resources/js/Components/ExternalLink.vue'
import FormField from '../../resources/js/Components/FormField.vue'
import LabelledField from '../../resources/js/Components/LabelledField.vue'
import PageNotice from '../../resources/js/Components/PageNotice.vue'
import PagePanel from '../../resources/js/Components/PagePanel.vue'
import StatusBadge from '../../resources/js/Components/StatusBadge.vue'
import { Table } from '../../resources/js/Components/ui/table'

/*
 * RM-323 (§17 P48): the parts every dashboard page is now built from. Each
 * rule here was decided once, in the part, so that no page can get it wrong:
 * that is the point of building on a kit, and these tests are what keeps a
 * later edit to a part from quietly undoing it on every page at once.
 */
describe('the dashboard kit parts', () => {
  let view

  beforeAll(kitEnvironment)
  afterEach(() => view?.unmount())

  const render = (component, props, slots) =>
    mount(defineComponent({ render: () => h(component, props, slots) }))

  describe('StatusBadge', () => {
    // WCAG 1.4.1: a state is never colour alone.
    it.each(['success', 'warning', 'danger', 'info', 'neutral'])(
      'says %s with an icon and a word as well as a colour',
      async (tone) => {
        view = await render(StatusBadge, { tone }, () => 'Published')

        const badge = view.el.querySelector(`[data-tone="${tone}"]`)
        expect(badge.textContent.trim()).toBe('Published')
        expect(badge.querySelector('svg').getAttribute('aria-hidden')).toBe('true')
      },
    )

    it('falls back to the neutral look for a tone it does not know', async () => {
      view = await render(StatusBadge, { tone: 'sparkly' }, () => 'Odd')

      expect(view.el.querySelector('[data-tone]').className).toContain('bg-muted')
    })

    it('draws no icon when told there is none', async () => {
      view = await render(StatusBadge, { tone: 'neutral', icon: false }, () => 'Draft')

      expect(view.el.querySelector('svg')).toBeNull()
    })
  })

  // RM-347: a link that leaves the dashboard opens a new tab, says so in
  // words and with an icon, and cannot reach back through window.opener.
  describe('ExternalLink', () => {
    it('opens a new tab and says so', async () => {
      view = await render(ExternalLink, { href: 'https://docs.example.com/' }, () => 'docs')

      const link = view.el.querySelector('a')
      expect(link.getAttribute('target')).toBe('_blank')
      expect(link.getAttribute('rel')).toBe('noopener noreferrer')
      expect(link.querySelector('svg').getAttribute('aria-hidden')).toBe('true')
      expect(link.textContent).toContain('docs')
      expect(link.querySelector('.sr-only').textContent).toContain('opens in a new tab')
    })
  })

  describe('BuildState', () => {
    it.each([
      ['published', 'success'],
      ['failed', 'danger'],
      ['running', 'info'],
      ['queued', 'neutral'],
      ['cancelled', 'neutral'],
      ['success_unpublished', 'warning'],
    ])('shows %s in the %s tone, by its name', async (state, tone) => {
      view = await render(BuildState, { state, labels: { [state]: 'In words' } })

      const badge = view.el.querySelector(`[data-build-state="${state}"]`)
      expect(badge.getAttribute('data-tone')).toBe(tone)
      expect(badge.textContent.trim()).toBe('In words')
    })

    // A state added on the server later still reads as something.
    it('shows a state it has no name for as the state itself', async () => {
      view = await render(BuildState, { state: 'paused', labels: {} })

      expect(view.el.querySelector('[data-build-state="paused"]').textContent.trim()).toBe('paused')
    })
  })

  describe('PageNotice', () => {
    // WCAG 4.1.3: "Saved" waits its turn; only a refusal interrupts.
    it('is a polite status unless the page says it is an alert', async () => {
      view = await render(PageNotice, { tone: 'success' }, () => 'Saved.')
      expect(view.el.querySelector('[role="status"]').textContent.trim()).toBe('Saved.')
      expect(view.el.querySelector('[role="alert"]')).toBeNull()
      view.unmount()

      view = await render(PageNotice, { tone: 'danger', role: 'alert' }, () => 'Refused.')
      expect(view.el.querySelector('[role="alert"]').textContent.trim()).toBe('Refused.')
    })

    it.each(['success', 'warning', 'danger', 'info'])(
      'repeats the %s tone with an icon',
      async (tone) => {
        view = await render(PageNotice, { tone }, () => 'Words')

        expect(view.el.querySelector(`[data-tone="${tone}"] svg`).getAttribute('aria-hidden')).toBe(
          'true',
        )
      },
    )
  })

  describe('PagePanel', () => {
    // WCAG 1.3.1: a panel is a region named by its own heading.
    it('is a region named by its heading', async () => {
      view = await render(PagePanel, { title: 'Builds' }, () => h('p', 'body'))

      const region = view.el.querySelector('[role="region"]')
      const heading = document.getElementById(region.getAttribute('aria-labelledby'))
      expect(heading.tagName).toBe('H2')
      expect(heading.textContent.trim()).toBe('Builds')
    })

    it('uses the heading level the page asks for', async () => {
      view = await render(PagePanel, { title: 'Inner', level: 3 }, () => h('p', 'body'))

      expect(view.el.querySelector('h3').textContent.trim()).toBe('Inner')
    })
  })

  describe('Table', () => {
    /*
     * WCAG 1.4.10, 2.1.1, 4.1.2: a wide table scrolls inside itself, so a
     * keyboard must be able to focus it to scroll it, and a thing that takes
     * focus needs a name.
     */
    it('scrolls inside a region that takes focus and has a name', async () => {
      view = await render(Table, { label: 'Recent builds' }, () =>
        h('tbody', h('tr', h('td', 'x'))),
      )

      const region = view.el.querySelector('[role="region"]')
      expect(region.getAttribute('aria-label')).toBe('Recent builds')
      expect(region.getAttribute('tabindex')).toBe('0')
      expect(region.className).toContain('overflow-x-auto')
      expect(region.querySelector('table td').textContent).toBe('x')
    })
  })

  describe('FormField', () => {
    const field = (props) =>
      render(FormField, { label: 'Email', name: 'email', modelValue: '', ...props })

    it('names the input with a real label', async () => {
      view = await field({})

      expect(view.el.querySelector('label').getAttribute('for')).toBe('email')
      expect(view.el.querySelector('input').id).toBe('email')
      expect(view.el.querySelector('input').hasAttribute('aria-invalid')).toBe(false)
      expect(view.el.querySelector('input').hasAttribute('aria-describedby')).toBe(false)
    })

    // WCAG 3.3.1, 3.3.2: the rule before typing and the refusal after, both tied on.
    it('ties its help and its error to the input', async () => {
      view = await field({ help: 'Your work address.', error: 'Not an address.' })

      const input = view.el.querySelector('input')
      expect(input.getAttribute('aria-describedby')).toBe('email-help email-error')
      expect(input.getAttribute('aria-invalid')).toBe('true')
      expect(view.el.querySelector('#email-help').textContent.trim()).toBe('Your work address.')
      expect(view.el.querySelector('#email-error').getAttribute('role')).toBe('alert')
    })

    // 44px: the kit's control height, and comfortably over WCAG 2.5.8's 24px.
    it('draws the input at the kit height', async () => {
      view = await field({})

      expect(view.el.querySelector('input').className).toContain('h-11')
    })

    it('passes what the caller adds to the input, and a class to the field', async () => {
      view = await field({ autocomplete: 'username', class: 'w-40' })

      expect(view.el.querySelector('input').getAttribute('autocomplete')).toBe('username')
      expect(view.el.querySelector('input').className).not.toContain('w-40')
      expect(view.el.querySelector('[data-slot="field"]').className).toContain('w-40')
    })
  })

  describe('LabelledField', () => {
    const labelled = (props) =>
      render(LabelledField, { label: 'Type', ...props }, ({ field }) => h('select', field))

    it('hands the control an id its label points at', async () => {
      view = await labelled({})

      const control = view.el.querySelector('select')
      expect(control.id).not.toBe('')
      expect(view.el.querySelector('label').getAttribute('for')).toBe(control.id)
    })

    it('keeps an error id a page or a test already knows', async () => {
      view = await labelled({ id: 'binding-name', errorId: 'binding-name-error', error: 'Taken.' })

      const control = view.el.querySelector('select')
      expect(control.getAttribute('aria-describedby')).toBe('binding-name-error')
      expect(control.getAttribute('aria-invalid')).toBe('true')
      expect(view.el.querySelector('#binding-name-error').getAttribute('role')).toBe('alert')
    })

    it('calls no control wrong before the server has', async () => {
      view = await labelled({ help: 'Pick one.' })

      const control = view.el.querySelector('select')
      expect(control.hasAttribute('aria-invalid')).toBe(false)
      expect(control.getAttribute('aria-describedby')).toBe(`${control.id}-help`)
    })
  })

  describe('CheckField', () => {
    it('is a checkbox named by its label, and reports what was chosen', async () => {
      const chosen = ref(false)
      view = await mount(
        defineComponent({
          render: () =>
            h(
              CheckField,
              {
                id: 'share',
                modelValue: chosen.value,
                'onUpdate:modelValue': (value) => (chosen.value = value),
              },
              () => 'Shareable',
            ),
        }),
      )

      const box = view.el.querySelector('#share')
      expect(box.getAttribute('role')).toBe('checkbox')
      expect(box.getAttribute('aria-checked')).toBe('false')
      expect(view.el.querySelector('label[for="share"]').textContent.trim()).toBe('Shareable')

      box.click()
      await settle()

      expect(chosen.value).toBe(true)
      expect(view.el.querySelector('#share').getAttribute('aria-checked')).toBe('true')
    })
  })

  describe('ConfirmButton', () => {
    const asked = (onConfirm) =>
      render(
        ConfirmButton,
        { label: 'Delete', question: 'Delete corp?', cancel: 'Cancel', onConfirm },
        () => 'Delete',
      )

    // §9.5.1 (WCAG 3.3.4): one press of a button that cannot be undone does nothing.
    it('does nothing on the first press but ask', async () => {
      let confirmed = 0
      view = await asked(() => confirmed++)

      view.el.querySelector('button').click()
      await settle()

      expect(confirmed).toBe(0)
      expect(alertDialog().textContent).toContain('Delete corp?')
    })

    it('acts once on the answer, and never on Cancel', async () => {
      let confirmed = 0
      view = await asked(() => confirmed++)

      view.el.querySelector('button').click()
      await settle()
      alertDialog().querySelector('button').click()
      await settle()
      expect(confirmed).toBe(0)
      expect(alertDialog()).toBeNull()

      view.el.querySelector('button').click()
      await settle()
      alertDialog().querySelector('[data-testid="confirm"]').click()
      await settle()
      expect(confirmed).toBe(1)
      expect(alertDialog()).toBeNull()
    })

    // The answer that destroys something looks like it does.
    it('draws the answer as the destructive one', async () => {
      view = await asked(() => {})

      view.el.querySelector('button').click()
      await settle()

      expect(alertDialog().querySelector('[data-testid="confirm"]').className).toContain(
        'bg-destructive',
      )
    })
  })
})
