// Tests for hapusPencarianConversation() in public/assets/js/inbox-page.js:
// pressing the clear (X) button clears the search input and reloads the page.
//
// Run: node --test tests/js/inbox-search-clear.test.js
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../../public/assets/js/inbox-page.js'), 'utf8');

function extractFunction(name) {
    const start = SOURCE.indexOf(`function ${name}(`);
    assert.ok(start !== -1, `function ${name} not found in inbox-page.js`);
    const end = SOURCE.indexOf('\n}', start);
    assert.ok(end !== -1, `closing brace for ${name} not found`);
    return SOURCE.slice(start, end + 2);
}

function createContext(inputEl) {
    let reloadCount = 0;
    let ajaxSearchCount = 0;
    const ctx = {
        document: {
            getElementById(id) {
                return id === 'inputCariConversation' ? inputEl : null;
            },
        },
        window: {
            location: {
                reload() { reloadCount++; },
            },
        },
        jalankanPencarianConversation() { ajaxSearchCount++; },
    };
    vm.createContext(ctx);
    vm.runInContext(extractFunction('hapusPencarianConversation'), ctx);
    return {
        run: () => vm.runInContext('hapusPencarianConversation()', ctx),
        reloadCount: () => reloadCount,
        ajaxSearchCount: () => ajaxSearchCount,
    };
}

test('hapusPencarianConversation clears input and reloads the page instead of AJAX search', () => {
    const input = { value: 'budi' };
    const env = createContext(input);
    env.run();

    assert.equal(input.value, '');
    assert.equal(env.reloadCount(), 1);
    assert.equal(env.ajaxSearchCount(), 0);
});

test('hapusPencarianConversation still reloads when input element is missing', () => {
    const env = createContext(null);
    env.run();

    assert.equal(env.reloadCount(), 1);
    assert.equal(env.ajaxSearchCount(), 0);
});
