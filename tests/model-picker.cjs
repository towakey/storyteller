const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const element = (value = '') => ({
    value,
    handlers: {},
    addEventListener(event, handler) { this.handlers[event] = handler; }
});
const option = (value, textContent, input, output) => ({
    value, textContent, dataset: { provider: value.split('/')[0], input, output }
});
const choices = [
    option('acme/first', 'First model', '2', '1'),
    option('acme/last', 'Other model', '', ''),
    option('zed/free', 'Free model', '0', '4')
];
const select = (value, options) => ({
    ...element(value),
    options,
    replaceChildren(...options) { this.options = options; }
});
const primary = select('acme/first', choices);
const fallback = select('', [option('', '使用しない'), ...choices]);
const search = element();
const sort = element('provider');
const count = {};
const filters = {
    hidden: true,
    querySelector: selector => ({
        '[data-model-search]': search,
        '[data-model-sort]': sort,
        '[data-model-count]': count
    })[selector]
};
const picker = { querySelector: () => filters, querySelectorAll: () => [primary, fallback] };
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/app.js'), 'utf8'), {
    document: {
        querySelector: selector => selector === '[data-model-picker]' ? picker : null,
        querySelectorAll: () => []
    },
    HTMLDialogElement: class {},
    URLSearchParams
});

const ids = select => select.options.map(option => option.value);
assert.equal(filters.hidden, false);
assert.deepEqual(ids(primary), ['acme/first', 'acme/last', 'zed/free']);
sort.value = 'input';
sort.handlers.change();
assert.deepEqual(ids(primary), ['zed/free', 'acme/first', 'acme/last']);
sort.value = 'output';
sort.handlers.change();
assert.deepEqual(ids(primary), ['acme/first', 'zed/free', 'acme/last']);
search.value = 'ＺＥＤ free';
search.handlers.input();
assert.deepEqual(ids(primary), ['acme/first', 'zed/free']);
assert.deepEqual(ids(fallback), ['', 'zed/free']);
assert.equal(primary.value, 'acme/first');
assert.match(count.textContent, /1件/);
primary.value = 'zed/free';
primary.handlers.change();
assert.deepEqual(ids(primary), ['zed/free']);
search.value = 'no match';
search.handlers.input();
assert.deepEqual(ids(primary), ['zed/free']);
assert.deepEqual(ids(fallback), ['']);
assert.match(count.textContent, /一致するモデルがありません/);
console.log('PASS: provider and price sorting, free-word filters, selection preserved and no results');

require('./timeline-partial.cjs');
