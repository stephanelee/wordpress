const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');

test('the Redis size estimator performs one batch per click and retries from the last cursor', async () => {
	const script = fs.readFileSync(require.resolve('../src/orchard-object-cache/cache-size.js'), 'utf8');
	let click;
	const button = { textContent: 'Measure size', addEventListener: (_, callback) => { click = callback; } };
	const output = { dataset: { nonce: 'fixture' } };
	const cursors = [];
	const replies = [{ cursor: '123', bytes: 1024 }, null, { cursor: '0', bytes: 1024 }, { cursor: '0', bytes: 0 }];
	vm.runInNewContext(script, {
		document: {
			documentElement: { lang: 'en' },
			getElementById: id => ({ 'orchard-object-cache-measure': button, 'orchard-object-cache-size': output })[id],
		},
		window: { ajaxurl: '/admin-ajax.php' },
		wp: { i18n: {
			__: text => text, _n: (one, many, n) => n === 1 ? one : many,
			sprintf: (text, ...args) => text.replace(/%(?:[12]\$)?s/g, () => args.shift()),
		} },
		URLSearchParams,
		fetch: async (url, { body }) => {
			assert.equal(url, '/admin-ajax.php');
			assert.equal(body.get('_ajax_nonce'), 'fixture');
			cursors.push(body.get('cursor'));
			const data = replies.shift();
			return { ok: Boolean(data), json: async () => ({ success: true, data }) };
		},
	});
	assert.deepEqual(cursors, []);
	await Promise.all([click(), click()]);
	assert.deepEqual(cursors, ['0']);
	assert.equal(button.textContent, 'Continue measuring');
	assert.equal(output.textContent, 'Partial estimate: 1 KiB');
	await click();
	assert.match(output.textContent, /Unavailable/);
	await click();
	assert.equal(output.textContent, '2 KiB');
	assert.equal(button.textContent, 'Measure size');
	await click();
	assert.equal(output.textContent, '0 B');
	assert.deepEqual(cursors, ['0', '123', '123', '0']);
});
