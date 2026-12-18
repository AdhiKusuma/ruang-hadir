const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const vm = require('node:vm');
const source = readFileSync('public/attendance-location.js', 'utf8');
function setup() {
    let success, failure, deadline;
    const cleared = [];
    const options = [];
    const singleOptions = [];
    const context = {
        window: {}, Date, Number, Error, Promise,
        navigator: { geolocation: {
            watchPosition(ok, fail, opts) { success = ok; failure = fail; options.push(opts); return options.length; },
            getCurrentPosition(ok, fail, opts) { success = ok; failure = fail; singleOptions.push(opts); },
            clearWatch(id) { cleared.push(id); },
        } },
        setTimeout(fn) { deadline = fn; return 1; }, clearTimeout() {},
    };
    vm.runInNewContext(source, context);
    return { get: settings => context.window.getFreshAttendancePosition(settings),
        fix: (accuracy, timestamp = Date.now(), latitude = -7.3) => success({ timestamp, coords: { latitude, longitude: 110.4, accuracy } }),
        fail: code => failure({ code }), timeout: () => deadline(), cleared, options, singleOptions };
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
    await new Promise(setImmediate);
    gps.timeout();
    await assert.rejects(result, /Lokasi belum diterima/);
    assert.deepEqual(gps.cleared, [1]);
});
test('automatically retries a cold GPS timeout with a fresh single fix', async () => {
    const gps = setup(); const result = gps.get();
    gps.timeout();
    await new Promise(setImmediate);
    assert.equal(gps.singleOptions.length, 1);
    assert.equal(gps.singleOptions[0].maximumAge, 0);
    gps.fix(20);
    assert.equal((await result).coords.accuracy, 20);
    assert.deepEqual(gps.cleared, [1]);
});
test('accepts an accurate first fix without waiting for a second sample', async () => {
    const gps = setup(); const result = gps.get();
    gps.fix(30);
    assert.equal((await result).coords.accuracy, 30);
    assert.equal(gps.singleOptions.length, 0);
});
test('dashboard uses a shorter initial wait and preserves a full fresh retry', async () => {
    const gps = setup(); const result = gps.get({ timeoutMs: 5000 });
    assert.equal(gps.options[0].timeout, 5000);
    assert.equal(gps.options[0].maximumAge, 0);
    gps.timeout();
    await new Promise(setImmediate);
    assert.equal(gps.singleOptions[0].timeout, 15000);
    gps.fix(20);
    await result;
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
    const context = { geofenceChip: chip, dashboardLocationRefresh: null, dashboardLocationError: null, submitted: false, geofenceCheckInProgress: false,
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
test('dashboard shows location error and retry updates the badge without reloading', async () => {
    const view = readFileSync('resources/views/employee/dashboard.blade.php', 'utf8');
    const block = view.slice(view.indexOf('    const renderGeofence ='), view.indexOf('    const actionLabel ='));
    let calls = 0;
    const chip = { dataset: { enabled: '1' }, classList: { remove() {}, add() {} }, textContent: '' };
    const button = { disabled: false, textContent: 'Perbarui lokasi' };
    const error = { hidden: true, textContent: '' };
    const context = { geofenceChip: chip, dashboardLocationRefresh: button, dashboardLocationError: error,
        submitted: false, geofenceCheckInProgress: false, locationStatusAttempt: 0,
        navigator: { geolocation: {} }, Number, displayOfficeName: value => value,
        getAttendancePosition: async () => { if (++calls === 1) throw new Error('Izin lokasi ditolak'); return { coords: {} }; },
        fetchLocationStatus: async () => ({ status: 'within', label: 'Dalam radius' }) };
    vm.createContext(context);
    vm.runInContext(block + '\nglobalThis.check = checkGeofence;', context);
    await context.check();
    assert.equal(error.hidden, false);
    assert.equal(error.textContent, 'Izin lokasi ditolak');
    assert.equal(button.disabled, false);
    await context.check();
    assert.equal(error.hidden, true);
    assert.equal(chip.textContent, 'Dalam radius');
    assert.equal(button.textContent, 'Perbarui lokasi');
});
test('long distances render in compact Indonesian kilometers', () => {
    const view = readFileSync('resources/views/employee/dashboard.blade.php', 'utf8');
    const block = view.slice(view.indexOf('    const formatLocationDistance ='), view.indexOf('    const renderLocationStatus ='));
    const context = {};
    vm.createContext(context);
    vm.runInContext(block + '\nglobalThis.format = formatLocationDistance;', context);
    assert.equal(context.format(142170), '142,2 km');
    assert.equal(context.format(798), '798 m');
    assert.equal(context.format(1000), '1 km');
    assert.equal(context.format(null), '—');
});
test('GPS status preserves the assigned office name when another allowed point is nearest', () => {
    const view = readFileSync('resources/views/employee/dashboard.blade.php', 'utf8');
    const block = view.slice(view.indexOf('    const renderGeofence ='), view.indexOf('    const actionLabel ='));
    const office = { textContent: 'KC. Utama' };
    const chip = { previousElementSibling: office, classList: { remove() {}, add() {} }, textContent: '' };
    const context = { geofenceChip: chip, dashboardLocationError: null, displayOfficeName: value => value };
    vm.createContext(context);
    vm.runInContext(block + '\nglobalThis.render = renderLocationStatus;', context);
    context.render({ status: 'within', label: 'Dalam area', office_name: 'Kantor Pusat' });
    assert.equal(office.textContent, 'KC. Utama');
    assert.equal(chip.textContent, 'Dalam area');
    context.render({ status: 'outside', distance_m: 1500, office_name: 'Kantor Imam Bonjol' });
    assert.equal(office.textContent, 'KC. Utama');
    assert.equal(chip.textContent, 'Di luar area · 1,5 km');
});
