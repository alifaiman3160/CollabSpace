/*
 * The pure parts of the select menu (select-menu.js): where the menu goes, which option the keyboard moves to, and
 * which option a typed letter finds. No DOM here, so tests/js/select-menu-logic.test.mjs can run it under node.
 */

export const GAP = 6          // between the field and the menu
export const MARGIN = 8       // kept clear of the window edge
export const MAX_HEIGHT = 320
export const MAX_WIDTH = 420

/**
 * Where the menu goes: under the field when it fits (or when there is more room below than above), otherwise over it.
 * At least as wide as the field, never wider than the window, and scrolled inside itself when it is taller than the room.
 *
 * @param {{left: number, top: number, width: number, height: number}} field  the select's box, in window coordinates
 * @param {number} contentHeight  the menu's full height, before any limit
 * @param {{width: number, height: number}} viewport
 */
export function place(field, contentHeight, viewport) {
    const below = viewport.height - (field.top + field.height) - GAP - MARGIN
    const above = field.top - GAP - MARGIN
    const wanted = Math.min(contentHeight, MAX_HEIGHT)
    const side = wanted <= below || below >= above ? 'bottom' : 'top'
    const maxHeight = Math.max(120, Math.min(MAX_HEIGHT, side === 'bottom' ? below : above))
    const height = Math.min(contentHeight, maxHeight)

    const room = Math.max(0, viewport.width - 2 * MARGIN)
    const minWidth = Math.min(field.width, room)
    const maxWidth = Math.min(Math.max(field.width, MAX_WIDTH), room)
    const left = Math.min(Math.max(MARGIN, field.left), Math.max(MARGIN, viewport.width - MARGIN - minWidth))
    const top = side === 'bottom' ? field.top + field.height + GAP : field.top - GAP - height

    return { side, top: Math.round(top), left: Math.round(left), minWidth, maxWidth, maxHeight }
}

/**
 * The next option the arrow keys land on, skipping disabled ones. step is +1 or -1; 'first' and 'last' are Home and End.
 * Stays put at either end rather than wrapping round, as a native select does.
 *
 * @param {Array<{disabled?: boolean}>} items
 * @param {number} from  the current index, -1 when none
 * @param {1|-1|'first'|'last'} step
 */
export function move(items, from, step) {
    const usable = (i) => i >= 0 && i < items.length && !items[i].disabled

    if (step === 'first' || step === 'last') {
        const order = items.map((_, i) => i)

        if (step === 'last') order.reverse()

        return order.find(usable) ?? from
    }

    for (let i = from + step; i >= 0 && i < items.length; i += step) {
        if (usable(i)) return i
    }

    return from
}

/**
 * The option a typed prefix finds: the first usable one, after the current, whose text starts with it (case ignored),
 * wrapping round. A run of the same letter steps through the options starting with that letter, as a native select does.
 *
 * @param {Array<{text: string, disabled?: boolean}>} items
 * @param {number} from
 * @param {string} typed
 * @returns {number} the index, or from when nothing matches
 */
export function typeahead(items, from, typed) {
    const needle = typed.toLowerCase()

    if (needle === '' || items.length === 0) return from

    const repeated = needle.length > 1 && [...needle].every((ch) => ch === needle[0])
    const prefix = repeated ? needle[0] : needle
    // A longer prefix keeps refining the current option, so it may match it; a single letter moves past it.
    const start = prefix.length > 1 ? Math.max(from, 0) : from + 1

    for (let n = 0; n < items.length; n++) {
        const i = (((start + n) % items.length) + items.length) % items.length
        const item = items[i]

        if (!item.disabled && item.text.trim().toLowerCase().startsWith(prefix)) return i
    }

    return from
}
