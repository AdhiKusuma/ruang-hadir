const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
class Element {
    constructor(dataset = {}) { this.dataset = dataset; this.listeners = {}; this.attrs = {}; this.children = []; this.hidden = false; this.classList = { toggle() {} }; }
    addEventListener(name, fn) { this.listeners[name] = fn; }
    setAttribute(name, value) { this.attrs[name] = value; }
    append(el) { this.children.push(el); }
    replaceChildren() { this.children = []; }
    focus() {}
    click() { if (!this.disabled) this.listeners.click?.({ target: this }); }
}
function setup() {
    const root = new Element({ maxDate: '2026-12-18' });
    const values = ['attendance_date', 'end_date'].map(name => Object.assign(new Element({ correctionValue: name }), { value: '2026-12-18' }));
    const triggers = values.map(input => new Element({ correctionOpen: input.dataset.correctionValue }));
    const labels = values.map(input => new Element({ correctionLabel: input.dataset.correctionValue }));
    const elements = Object.fromEntries(['panel', 'days', 'month', 'hint', 'next', 'prev', 'today', 'close'].map(name => [`[data-correction-${name}]`, new Element()]));
    elements['[data-correction-panel]'].hidden = true;
    root.querySelectorAll = selector => ({ '[data-correction-value]': values, '[data-correction-open]': triggers, '[data-correction-label]': labels })[selector];
    root.querySelector = selector => elements[selector] || triggers.find(el => selector.includes(`"${el.dataset.correctionOpen}"`));
    root.closest = () => new Element();
    root.contains = () => true;
    const document = { querySelectorAll: () => [root], createElement: () => new Element(), addEventListener() {} };
    vm.runInNewContext(readFileSync('public/correction-calendar.js', 'utf8'), { document, Date, Intl, Object, String, Boolean });
    return { values, labels, triggers, elements,
        day: number => elements['[data-correction-days]'].children.find(el => el.textContent === number) };
}
test('custom calendar submits November 21–25 as exact ISO dates without native input conversion', () => {
    const ui = setup();
    ui.triggers[0].click();
    ui.elements['[data-correction-prev]'].click();
    assert.equal(ui.elements['[data-correction-month]'].textContent, 'November 2026');
    ui.day(21).click();
    assert.equal(ui.elements['[data-correction-hint]'].textContent, 'Pilih tanggal akhir koreksi');
    ui.day(25).click();
    assert.equal(ui.values[0].value, '2026-11-21');
    assert.equal(ui.values[1].value, '2026-11-25');
    assert.equal(ui.labels[0].textContent, '21/11/2026');
    assert.equal(ui.labels[1].textContent, '25/11/2026');
    assert.equal(ui.elements['[data-correction-panel]'].hidden, true);
});
test('calendar disables future dates and next-month navigation', () => {
    const ui = setup(); ui.triggers[0].click();
    assert.equal(ui.elements['[data-correction-next]'].disabled, true);
    assert.equal(ui.day(19).disabled, true);
    ui.day(19).click();
    assert.equal(ui.values[0].value, '2026-12-18');
});
