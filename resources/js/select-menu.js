import { place, move, typeahead } from './select-menu-logic'

/*
 * One menu for every <select> in the app, in place of the browser's own option list (a plain grey box on Windows, which
 * no stylesheet can reach). Students, lecturers and admins all get it; nothing in a Blade view has to change.
 *
 * The <select> stays the real control. It is still in the form, still shows the chosen option, still does `required`,
 * `disabled`, x-model, wire:model and wire:change. Only the list that opens from it is drawn here: picking an option
 * sets select.value and fires `input` and `change`, exactly the events the browser would fire, so every binding sees an
 * ordinary choice. The options are read from the select each time it opens, so lists that Alpine or Livewire change
 * are always current.
 *
 * Left to the browser:
 *   - touch screens, where the phone's own picker is the better control;
 *   - <select multiple> and <select size="n">, which are lists already, not menus;
 *   - any select marked data-native-select.
 * Keyboard: Space, Alt+Down or F4 opens it; arrows, Home, End and typed letters move; Enter or Space picks; Escape or
 * Tab closes. Arrow keys on a closed select still change it in place, as before.
 */

const TYPE_RESET_MS = 700

let menu = null       // the open menu element, or null
let field = null      // the select it belongs to
let items = []        // [{ index, text, value, disabled, placeholder, el }]
let active = -1       // index into items of the highlighted option
let typed = ''
let typedAt = 0

const usable = () => window.matchMedia('(hover: hover) and (pointer: fine)').matches

const eligible = (el) => el instanceof HTMLSelectElement
    && !el.multiple
    && !(el.size > 1)
    && !el.disabled
    && !el.hasAttribute('data-native-select')

/** The select's options as plain rows, with optgroup labels kept as headings. */
const readOptions = (select) => {
    const rows = []

    Array.from(select.options).forEach((option, index) => {
        if (option.hidden) return

        const group = option.parentElement instanceof HTMLOptGroupElement ? option.parentElement : null

        rows.push({
            index,
            text: option.label || option.text,
            value: option.value,
            disabled: option.disabled || Boolean(group?.disabled),
            placeholder: option.value === '',
            group: group?.label ?? null,
        })
    })

    return rows
}

const build = (select) => {
    const box = document.createElement('div')

    box.className = 'cs-select-menu'
    box.id = 'cs-select-menu'
    box.setAttribute('role', 'listbox')
    if (select.getAttribute('aria-label')) box.setAttribute('aria-label', select.getAttribute('aria-label'))
    else if (select.labels?.[0]) box.setAttribute('aria-label', select.labels[0].textContent.trim())

    items = readOptions(select)
    let lastGroup = null

    items.forEach((item, i) => {
        if (item.group !== null && item.group !== lastGroup) {
            const head = document.createElement('div')

            head.className = 'cs-select-group'
            head.setAttribute('role', 'presentation')
            head.textContent = item.group
            box.appendChild(head)
        }
        lastGroup = item.group

        const row = document.createElement('div')
        const chosen = item.index === select.selectedIndex

        row.className = 'cs-select-option'
        row.id = `cs-select-option-${i}`
        row.setAttribute('role', 'option')
        row.setAttribute('aria-selected', chosen ? 'true' : 'false')
        row.dataset.i = String(i)
        if (item.disabled) row.setAttribute('aria-disabled', 'true')
        if (item.placeholder) row.classList.add('is-placeholder')

        const text = document.createElement('span')

        text.className = 'cs-select-text'
        text.textContent = item.text
        row.appendChild(text)

        if (chosen) {
            row.insertAdjacentHTML('beforeend', '<svg class="cs-select-check" viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>')
        }

        item.el = row
        box.appendChild(row)
    })

    return box
}

const position = () => {
    if (!menu || !field) return

    if (!field.isConnected) {
        close(false)

        return
    }

    const rect = field.getBoundingClientRect()

    // Measured at its natural height first, then limited.
    menu.style.maxHeight = 'none'
    menu.style.minWidth = `${rect.width}px`

    const spot = place(rect, menu.scrollHeight, { width: window.innerWidth, height: window.innerHeight })

    menu.style.minWidth = `${spot.minWidth}px`
    menu.style.maxWidth = `${spot.maxWidth}px`
    menu.style.maxHeight = `${spot.maxHeight}px`
    menu.style.left = `${spot.left}px`
    menu.style.top = `${spot.top}px`
    menu.dataset.side = spot.side
}

const highlight = (i, scroll = true) => {
    if (active >= 0 && items[active]) items[active].el.classList.remove('is-active')

    active = i

    if (active < 0 || !items[active]) {
        field?.removeAttribute('aria-activedescendant')

        return
    }

    const el = items[active].el

    el.classList.add('is-active')
    field?.setAttribute('aria-activedescendant', el.id)
    if (scroll) el.scrollIntoView({ block: 'nearest' })
}

const open = (select) => {
    close(false)

    field = select
    menu = build(select)
    document.body.appendChild(menu)

    select.setAttribute('aria-expanded', 'true')
    select.setAttribute('aria-controls', menu.id)

    position()

    const current = items.findIndex((item) => item.index === select.selectedIndex)

    highlight(current >= 0 ? current : move(items, -1, 'first'))

    requestAnimationFrame(() => menu?.classList.add('is-open'))
}

function close(refocus = true) {
    if (!menu) return

    const select = field

    menu.remove()
    menu = null
    field = null
    items = []
    active = -1
    typed = ''

    if (select) {
        select.removeAttribute('aria-expanded')
        select.removeAttribute('aria-controls')
        select.removeAttribute('aria-activedescendant')
        if (refocus && select.isConnected) select.focus({ preventScroll: true })
    }
}

const choose = (i) => {
    const item = items[i]
    const select = field

    if (!item || item.disabled || !select) return

    const changed = select.selectedIndex !== item.index

    close()

    if (!changed) return

    select.selectedIndex = item.index
    select.dispatchEvent(new Event('input', { bubbles: true }))
    select.dispatchEvent(new Event('change', { bubbles: true }))
}

/* Opening: a press on the select, instead of the browser's list. */
document.addEventListener('mousedown', (event) => {
    const target = event.target

    if (menu && menu.contains(target)) {
        // Keep focus on the select while an option is pressed.
        event.preventDefault()

        return
    }

    if (event.button !== 0 || !eligible(target) || !usable()) {
        if (menu) close(false)

        return
    }

    event.preventDefault()

    if (field === target) {
        close()

        return
    }

    target.focus({ preventScroll: true })
    open(target)
}, true)

document.addEventListener('click', (event) => {
    const row = menu && event.target.closest?.('.cs-select-option')

    if (row && menu.contains(row)) choose(Number(row.dataset.i))
})

document.addEventListener('mousemove', (event) => {
    const row = menu && event.target.closest?.('.cs-select-option')

    if (row && menu.contains(row) && row.getAttribute('aria-disabled') !== 'true') {
        const i = Number(row.dataset.i)

        if (i !== active) highlight(i, false)
    }
})

document.addEventListener('keydown', (event) => {
    const target = event.target

    if (!menu) {
        const opens = event.key === ' ' || event.key === 'F4' || (event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp'))

        if (opens && eligible(target) && usable()) {
            event.preventDefault()
            open(target)
        }

        return
    }

    if (target !== field) return

    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault()
            if (event.altKey) choose(active)
            else highlight(move(items, active, 1))
            return
        case 'ArrowUp':
            event.preventDefault()
            if (event.altKey) choose(active)
            else highlight(move(items, active, -1))
            return
        case 'Home':
        case 'PageUp':
            event.preventDefault()
            highlight(move(items, active, 'first'))
            return
        case 'End':
        case 'PageDown':
            event.preventDefault()
            highlight(move(items, active, 'last'))
            return
        case 'Enter':
            event.preventDefault()
            choose(active)
            return
        case ' ':
            event.preventDefault()
            if (typed !== '' && Date.now() - typedAt < TYPE_RESET_MS) {
                typed += ' '
                typedAt = Date.now()
                highlight(typeahead(items, active, typed))
            } else {
                choose(active)
            }
            return
        case 'Escape':
            event.preventDefault()
            event.stopPropagation()
            close()
            return
        case 'Tab':
            close(false)
            return
    }

    if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
        event.preventDefault()

        const now = Date.now()

        typed = now - typedAt > TYPE_RESET_MS ? event.key : typed + event.key
        typedAt = now
        highlight(typeahead(items, active, typed))
    }
}, true)

/* Anything that moves the field closes the menu, apart from scrolling inside the menu itself. */
document.addEventListener('scroll', (event) => {
    if (menu && !menu.contains(event.target)) close(false)
}, true)

window.addEventListener('resize', () => close(false))
window.addEventListener('blur', () => close(false))
document.addEventListener('focusout', (event) => {
    if (menu && event.target === field) close(false)
})
document.addEventListener('livewire:navigate', () => close(false))
