import test from 'node:test'
import assert from 'node:assert/strict'

import { place, move, typeahead, GAP, MARGIN, MAX_HEIGHT } from '../../resources/js/select-menu-logic.js'

const viewport = { width: 1000, height: 700 }
const field = { left: 100, top: 200, width: 300, height: 52 }

test('the menu opens under the field, at least as wide as it, when it fits', () => {
    const spot = place(field, 160, viewport)

    assert.equal(spot.side, 'bottom')
    assert.equal(spot.top, 200 + 52 + GAP)
    assert.equal(spot.left, 100)
    assert.equal(spot.minWidth, 300)
    assert.ok(spot.maxWidth >= 300)
})

test('near the bottom of the window it opens above the field instead', () => {
    const spot = place({ ...field, top: 600 }, 200, viewport)

    assert.equal(spot.side, 'top')
    assert.equal(spot.top, 600 - GAP - 200)
})

test('a long list is limited in height and scrolls inside the menu', () => {
    const spot = place(field, 2000, viewport)

    assert.equal(spot.side, 'bottom')
    assert.ok(spot.maxHeight <= MAX_HEIGHT)
    assert.ok(spot.top + spot.maxHeight <= viewport.height - MARGIN)
})

test('it stays inside the window at the right edge and on a narrow screen', () => {
    const right = place({ left: 900, top: 100, width: 200, height: 40 }, 100, viewport)

    assert.ok(right.left + right.minWidth <= viewport.width - MARGIN)

    const narrow = place({ left: 0, top: 100, width: 500, height: 40 }, 100, { width: 320, height: 600 })

    assert.equal(narrow.left, MARGIN)
    assert.equal(narrow.minWidth, 320 - 2 * MARGIN)
    assert.equal(narrow.maxWidth, 320 - 2 * MARGIN)
})

const options = [
    { text: 'Nobody yet' },
    { text: 'Aiman (you) · Leader' },
    { text: 'Alief', disabled: true },
    { text: 'Faiq' },
    { text: 'Farah' },
]

test('arrow keys skip disabled options and stop at either end', () => {
    assert.equal(move(options, 1, 1), 3)
    assert.equal(move(options, 3, -1), 1)
    assert.equal(move(options, 4, 1), 4)
    assert.equal(move(options, 0, -1), 0)
    assert.equal(move(options, 2, 'first'), 0)
    assert.equal(move(options, 0, 'last'), 4)
})

test('typing finds an option by its first letters, skipping disabled ones', () => {
    assert.equal(typeahead(options, 0, 'a'), 1)
    assert.equal(typeahead(options, 0, 'fa'), 3)
    assert.equal(typeahead(options, 0, 'far'), 4)
    assert.equal(typeahead(options, 0, 'x'), 0)
})

test('the same letter again steps through the options that start with it, wrapping round', () => {
    assert.equal(typeahead(options, 3, 'f'), 4)
    assert.equal(typeahead(options, 4, 'ff'), 3)
})
