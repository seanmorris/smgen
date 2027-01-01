const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const context = vm.createContext({
	URL,
	location: {href: 'https://example.test/docs/page.html'},
	document: {addEventListener() {}},
	window: {addEventListener() {}},
});
vm.runInContext(fs.readFileSync(path.join(__dirname, '../static/main.js'), 'utf8'), context);

test('highlight ranges include only existing lines, without expanding large ranges', () => {
	assert.deepEqual(Array.from(context.resolveLines(4, '1-3', '2', '4')), ['0', '1', '2', '3']);
	assert.deepEqual(Array.from(context.resolveLines(3, '1-4294967296')), ['0', '1', '2']);
	assert.deepEqual(Array.from(context.resolveLines(2, '1-9007199254740991')), ['0', '1']);
	assert.deepEqual(Array.from(context.resolveLines(0, '1-4294967296')), []);
});

test('invalid or out-of-bounds line selectors do not break code-block initialization', () => {
	assert.deepEqual(Array.from(context.resolveLines(3, '5-1', '0', '-1', '1.5', 'x', '100-200', '999999999999999999999')), []);
	assert.deepEqual(Array.from(context.resolveLines(3, '5-1', ' 2 ', '3')), ['1', '2']);
});

test('outline fragments tolerate literal percent signs and decode valid Unicode', () => {
	assert.equal(context.fragmentId('%'), '%');
	assert.equal(context.fragmentId('%E0%A4%A'), '%E0%A4%A');
	assert.equal(context.fragmentId('caf%C3%A9'), 'café');
});

test('malformed links do not throw during navigation or prefetch', () => {
	assert.equal(context.navigationUrl('http://['), null);
	assert.equal(context.navigationUrl('../index.html#section').href, 'https://example.test/index.html#section');
});
