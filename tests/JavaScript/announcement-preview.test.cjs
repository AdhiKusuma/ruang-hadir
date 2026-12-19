const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');

test('notification opens and focuses the exact announcement with full body', () => {
    let expanded = 'false', focused = false, scrolled = false;
    const classes = new Set();
    const button = { hidden: false, textContent: '', getAttribute: () => expanded,
        setAttribute: (name, value) => { if (name === 'aria-expanded') expanded = value; }, addEventListener() {} };
    const body = { scrollHeight: 250, clientHeight: 40, getClientRects: () => [1] };
    const article = { querySelector: selector => selector === '.announcement-body' ? body : button,
        getClientRects: () => [1], classList: { add: (...names) => names.forEach(name => classes.add(name)) },
        focus: () => { focused = true; }, scrollIntoView: () => { scrolled = true; } };
    const document = { querySelectorAll: () => [article], getElementById: id => id === 'announcement-42' ? article : null };
    const window = { location: { search: '?announcement=42' }, addEventListener() {} };
    vm.runInNewContext(readFileSync('public/announcement-preview.js', 'utf8'), { document, window, URLSearchParams, requestAnimationFrame: fn => fn() });
    assert.equal(expanded, 'true');
    assert.equal(button.textContent, 'Tampilkan ringkas');
    assert.equal(classes.has('is-expanded'), true);
    assert.equal(classes.has('is-notification-target'), true);
    assert.equal(focused && scrolled, true);
});
