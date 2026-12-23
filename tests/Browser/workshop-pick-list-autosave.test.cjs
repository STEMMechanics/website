const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { JSDOM } = require('jsdom');

function fixture() {
    const blade = fs.readFileSync('resources/views/admin/workshop/pick-list.blade.php', 'utf8');
    const overlay = blade.match(/<div x-show="pickListUpdating\(\)" x-cloak class="absolute inset-0[\s\S]+?<\/div>\s*<\/div>\s*<\/div>/)[0];
    const wrapper = blade.match(/<div x-bind:inert="pickListUpdating\(\)"[^>]*>/)[0];
    const dom = new JSDOM(`<!doctype html><form x-data="pickListFixture">
        <input name="pick_list_participants" type="number" x-model="participantsInput" x-on:input="participantInputChanged($event.target.value)" x-on:change="participantInputChanged($event.target.value)">
        <div class="relative">${wrapper}<div id="old-list" x-text="shelfPickRows[0].quantity"></div></div>${overlay}</div>
        </form>`, { runScripts: 'outside-only', pretendToBeVisual: true });
    const { window } = dom;
    const timers = new Map();
    const requests = [];
    let nextTimer = 0;
    window.livewireScriptConfig = {};
    window.eval(fs.readFileSync('vendor/livewire/livewire/dist/livewire.js', 'utf8'));
    window.SM = {
        whenAlpineReady() {},
        scheduleDebounce(timer, fn) { timers.delete(timer); timers.set(++nextTimer, fn); return nextTimer; },
        clearTimer(timer) { timers.delete(timer); return null; },
        clearInterval() {},
        startRelativeTimeTicker() {},
        relativeTimeFromIso() { return 'now'; },
        toBoundedInt: (value, options) => value === '' ? null : Math.min(Number(value), options.max),
        autosaveJson(url, token, payload) {
            return new Promise((resolve, reject) => {
                requests.push({ payload, respond: count => resolve({ shelf_pick_rows: [{ key: 'item:1', quantity: count * 2 }], checked_item_ids: ['item:1'], pick_list_participants: count }), fail: () => reject(new Error('network')) });
            });
        },
    };
    const source = fs.readFileSync('resources/js/workshop-pick-list.js', 'utf8').replace(/^import .*;\n/m, '');
    window.eval(source);
    window.Alpine.data('pickListFixture', () => window.SM.workshopPickListPage({
        participantsInput: '10', maxParticipants: 5000, shelfPickRows: [{ key: 'item:1', quantity: 20 }],
    }));
    window.Alpine.start();
    const form = window.document.querySelector('form');
    return {
        window, dom, timers, requests, state: window.Alpine.$data(form),
        input: form.elements.namedItem('pick_list_participants'),
        list: form.querySelector('#old-list'), overlay: form.querySelector('[x-show="pickListUpdating()"]'),
        async type(value) {
            this.input.value = value;
            this.input.dispatchEvent(new window.Event('input', { bubbles: true }));
            await this.flush();
        },
        async flush() { await Promise.resolve(); await window.Alpine.nextTick(); await new Promise(resolve => setTimeout(resolve, 25)); },
        async startSave() {
            const promise = this.state.autosave();
            await this.flush();
            return { promise };
        },
    };
}

test('participant count loads immediately and newer edits survive an in-flight save', async () => {
    const f = fixture();
    try {
        await f.flush();
        assert.equal(f.overlay.style.display, 'none');
        await f.type('12');
        assert.equal(f.state.pickListUpdating(), true);
        assert.notEqual(f.overlay.style.display, 'none');
        assert.ok(f.list.parentElement.hasAttribute('inert'));
        assert.equal(f.list.textContent, '20');
        const first = await f.startSave();
        assert.equal(f.requests[0].payload.pick_list_participants, 12);

        await f.type('15');
        // Simulate the second debounce firing while the first request is still pending.
        const timer = f.timers.get(f.state.autosaveTimer);
        f.timers.clear();
        timer();
        assert.equal(f.requests.length, 1);
        f.requests[0].respond(12);
        await first.promise;
        await f.flush();
        assert.equal(f.list.textContent, '20');
        assert.equal(f.state.pickListUpdating(), true);
        assert.equal(f.timers.size, 1);

        const second = await f.startSave();
        assert.equal(f.requests[1].payload.pick_list_participants, 15);
        f.requests[1].respond(15);
        await second.promise;
        await f.flush();
        assert.equal(f.list.textContent, '30');
        assert.equal(f.overlay.style.display, 'none');
        assert.equal(f.list.parentElement.hasAttribute('inert'), false);
    } finally { f.dom.window.close(); }
});

test('a failed latest request keeps the old list in place until retry succeeds', async () => {
    const f = fixture();
    try {
        await f.flush();
        await f.type('12');
        const request = await f.startSave();
        f.requests[0].fail();
        await request.promise;
        await f.flush();
        assert.equal(f.list.textContent, '20');
        assert.equal(f.state.pickListUpdating(), true);
        assert.match(f.state.saveError, /Autosave failed/);
        const retry = await f.startSave();
        f.requests[1].respond(12);
        await retry.promise;
        await f.flush();
        assert.equal(f.state.saveError, '');
        assert.equal(f.list.textContent, '24');
        assert.equal(f.overlay.style.display, 'none');
    } finally { f.dom.window.close(); }
});
