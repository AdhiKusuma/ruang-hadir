const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const source = readFileSync('public/attendance-location.js', 'utf8');
function setup() {
    let success, failure, deadline;
    const cleared = [];
    const options = [];
    const context = {
        window: {}, Date, Number, Error, Promise,
        navigator: { geolocation: {
            watchPosition(ok, fail, opts) { success = ok; failure = fail; options.push(opts); return options.length; },
            clearWatch(id) { cleared.push(id); },
        } },
        setTimeout(fn) { deadline = fn; return 1; }, clearTimeout() {},
    };
    vm.runInNewContext(source, context);
    return { get: () => context.window.getFreshAttendancePosition(),
        fix: (accuracy, timestamp = Date.now(), latitude = -7.3) => success({ timestamp, coords: { latitude, longitude: 110.4, accuracy } }),
        fail: code => failure({ code }), timeout: () => deadline(), cleared, options };
}
test('waits for refined GPS instead of settling on a coarse first fix', async () => {
    const gps = setup(); const result = gps.get();
    gps.fix(500, Date.now(), -7.4);
    assert.equal(gps.cleared.length, 0);
    gps.fix(25);
    assert.equal((await result).coords.accuracy, 25);
    assert.deepEqual(gps.cleared, [1]);
    assert.equal(gps.options[0].maximumAge, 0);
});
test('uses best measured accuracy at deadline and supports repeated updates', async () => {
    const gps = setup(); let result = gps.get();
    gps.fix(100); gps.fix(200); gps.timeout();
    assert.equal((await result).coords.accuracy, 100);
    result = gps.get(); gps.fix(10);
    assert.equal((await result).coords.accuracy, 10);
    assert.deepEqual(gps.cleared, [1, 2]);
});
test('ignores stale fixes and fails when no fresh fix arrives', async () => {
    const gps = setup(); const result = gps.get();
    gps.fix(5, Date.now() - 60000); gps.timeout();
    await assert.rejects(result, /Lokasi belum diterima/);
    assert.deepEqual(gps.cleared, [1]);
});
test('permission denial clears watcher and rejects', async () => {
    const gps = setup(); const result = gps.get(); gps.fail(1);
    await assert.rejects(result, /Izin lokasi ditolak/);
    assert.deepEqual(gps.cleared, [1]);
});
test('temporary GPS failure can recover within same update', async () => {
    const gps = setup(); const result = gps.get(); gps.fail(2); gps.fix(10);
    assert.equal((await result).coords.accuracy, 10);
});
test('late dashboard response cannot overwrite a newer attendance location check', async () => {
    const view = readFileSync('resources/views/employee/dashboard.blade.php', 'utf8');
    const block = view.slice(view.indexOf('    const renderGeofence ='), view.indexOf('    const actionLabel ='));
    let respond;
    const oldResponse = new Promise(resolve => { respond = resolve; });
    const chip = { dataset: { enabled: '1' }, classList: { remove() {}, add() {} }, textContent: '' };
    const context = { geofenceChip: chip, submitted: false, geofenceCheckInProgress: false,
        locationStatusAttempt: 0, navigator: { geolocation: {} }, Number,
        getAttendancePosition: async () => ({ coords: {} }),
        fetchLocationStatus: () => oldResponse, displayOfficeName: value => value };
    vm.createContext(context);
    vm.runInContext(block + '\nglobalThis.check = checkGeofence; globalThis.render = renderLocationStatus;', context);
    const pending = context.check();
    await Promise.resolve();
    context.locationStatusAttempt += 1;
    context.render({ status: 'within', label: 'Dalam radius' });
    respond({ status: 'outside', distance_m: 500, label: 'Di luar area' });
    await pending;
    assert.equal(chip.textContent, 'Dalam radius');
});
