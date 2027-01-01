import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'

const source = readFileSync(
    new URL('../../src/Support/PageFormWhileWaiting.php', import.meta.url),
    'utf8',
)

/** The button as the page form draws it while a request waits, with the form the server sent. */
function sentButton(data) {
    const state = source.match(/<<<'(\w+)'\n([\s\S]*?)\n\s+\1;/)?.[2]
    assert.ok(state, 'The button has no state of its own')

    const watchers = []
    const badge = { isNewer: false }
    const $wire = {
        data,
        autosavedAt: null,
        __instance: { canonical: { data: structuredClone(data) } },
        $watch: (path, callback) => {
            assert.equal(path, 'data')
            watchers.push(callback)

            return () => watchers.splice(watchers.indexOf(callback), 1)
        },
    }
    const button = runInNewContext(`(${state})`, {
        $wire,
        Alpine: { $data: (element) => element },
        document: { querySelector: () => badge },
    })
    button.init()

    return {
        button,
        badge,
        $wire,
        watchers,
        change(values) {
            Object.assign($wire.data, values)
            watchers.forEach((callback) => callback())
        },
        serverHas(values) {
            Object.assign($wire.__instance.canonical.data, values)
        },
    }
}

test('it is dim after sending, and not once something was typed', () => {
    const { button, badge, $wire } = sentButton({ name: 'Opening hours' })
    assert.equal(button.isSent, true)

    badge.isNewer = true
    assert.equal(button.isSent, false)

    badge.isNewer = false
    $wire.autosavedAt = '2026-12-27T03:00:00+00:00'
    assert.equal(button.isSent, false)
})

test('a choice that sends no event can be sent as well', () => {
    const { button, change } = sentButton({ author_id: 1, tags: ['news'] })

    change({ author_id: 2 })
    assert.equal(button.isSent, false)

    change({ author_id: 1 })
    assert.equal(button.isSent, true)

    change({ tags: [] })
    assert.equal(button.isSent, false)
})

test('a picture that a button of the form removed can be sent as well', () => {
    const { button, change, serverHas } = sentButton({ image: 'harbour.jpg' })

    // The server took it out of the form, so both sides are the same and nothing was typed.
    serverHas({ image: null })
    change({ image: null })
    assert.equal(button.isSent, false)
})

test('it is dim again once that was saved, but not for what was changed during the save', () => {
    assert.match(source, /'x-on:page-editor-saved\.window' => 'keep\(\)'/)
    const { button, change, serverHas } = sentButton({ author_id: 1 })

    change({ author_id: 2 })
    serverHas({ author_id: 2 })
    button.keep()
    assert.equal(button.isSent, true)

    change({ author_id: 3 })
    button.keep()
    assert.equal(button.isSent, false)
})

test('it stops looking when the button goes', () => {
    const { button, watchers } = sentButton({ name: 'Opening hours' })

    button.destroy()
    assert.equal(watchers.length, 0)
})
