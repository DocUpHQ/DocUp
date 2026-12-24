// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * §8.2.5's collection in the reader chrome (RM-495).
 *
 * The server decides which members are listed (CollectionIndex, through
 * EffectiveAccess for an anonymous reader), so these tests are about the
 * control: it appears only when there is somewhere else to go, it names the
 * member being read, and it keeps the version switcher's keyboard rules.
 */

import { strict as assert } from 'node:assert'
import test from 'node:test'
import { payload, run } from './harness.mjs'

function press(target, key) {
    const event = new target.ownerDocument.defaultView.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true })

    target.dispatchEvent(event)

    return event
}

function withCollection(members) {
    const data = payload()

    data.flyout.collection = { slug: 'platform', name: 'Platform docs', members }

    return data
}

const MEMBERS = [
    { alias: '', name: 'Platform', href: 'https://docs.test/', parent: true, current: false },
    { alias: 'api', name: 'API', href: 'https://docs.test/projects/api/', parent: false, current: true },
    { alias: 'sdk', name: 'SDK', href: 'https://docs.test/projects/sdk/', parent: false, current: false },
]

test('a collection shows a switcher naming the member being read', async () => {
    const context = await run({ data: withCollection(MEMBERS) })
    const button = context.shadow.querySelector('[data-docup-collection]')

    assert.ok(button, 'the collection switcher is rendered')
    assert.equal(button.textContent, 'API', 'the button names the member being read')
    assert.equal(button.getAttribute('aria-label'), 'Platform docs: API', 'and says what it changes')

    const list = context.shadow.querySelector('#' + button.getAttribute('aria-controls'))
    const options = Array.from(list.querySelectorAll('[role="option"]'))

    assert.equal(list.getAttribute('aria-label'), 'Platform docs')
    assert.deepEqual(
        options.map((option) => option.textContent),
        ['Platform', 'API', 'SDK'],
        'the parent first, then the members, in the order the server sent',
    )
    assert.deepEqual(
        options.map((option) => option.getAttribute('data-href')),
        MEMBERS.map((member) => member.href),
    )
    assert.equal(options[1].getAttribute('aria-selected'), 'true')

    // The version switcher is still there, and still the one the corpus finds.
    assert.ok(context.shadow.querySelector('[data-docup-switcher]'))

    context.close()
})

test('the collection switcher keeps the keyboard rules: Escape returns focus, Tab is not trapped', async () => {
    const context = await run({ data: withCollection(MEMBERS) })
    const button = context.shadow.querySelector('[data-docup-collection]')

    press(button, 'ArrowDown')

    assert.equal(button.getAttribute('aria-expanded'), 'true')
    assert.equal(context.shadow.activeElement.id, 'docup-collection-0')

    press(context.shadow.activeElement, 'Escape')

    assert.equal(button.getAttribute('aria-expanded'), 'false')
    assert.equal(context.shadow.activeElement, button, 'focus returns to the button')

    press(button, 'ArrowUp')

    const tab = press(context.shadow.activeElement, 'Tab')

    assert.equal(tab.defaultPrevented, false, 'Tab must reach the browser from the collection list')
    assert.equal(button.getAttribute('aria-expanded'), 'false')

    context.close()
})

test('no collection, or a collection of one, draws no switcher', async () => {
    for (const data of [payload(), withCollection([]), withCollection([MEMBERS[1]])]) {
        const context = await run({ data })

        assert.equal(context.shadow.querySelector('[data-docup-collection]'), null)

        context.close()
    }
})

test('a version list holding two languages names each version with its language', async () => {
    const data = payload()

    data.flyout.versions = [
        { slug: 'v1', language: 'en', kind: 'release', href: '/en/v1/', current: true, page_exists: true, channel: null },
        { slug: 'v1', language: 'ja', kind: 'release', href: '/ja/v1/', current: false, page_exists: true, channel: null },
    ]

    const context = await run({ data })
    const options = Array.from(context.shadow.querySelectorAll('#docup-versions [role="option"]'))

    assert.deepEqual(
        options.map((option) => option.textContent),
        ['v1 (en)', 'v1 (ja)'],
    )

    context.close()
})
