const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');

const source = file => fs.readFileSync(require.resolve('../src/orchard-object-cache/' + file), 'utf8');

function scriptCommands() {
	const commands = new Set();
	for (const call of source('cache.lua').matchAll(/redis\.p?call\(([^,)]*)/g)) {
		for (const name of call[1].matchAll(/'([A-Z]+)'/g)) {
			commands.add(name[1]);
		}
	}
	return commands;
}

const clientCommands = ['EVALSHA', 'EVAL', 'GET', 'MGET', 'HGET', 'HMGET', 'HDEL', 'SCAN', 'UNLINK', 'LRANGE', 'LREM', 'AUTH', 'SELECT'];
const optionalCommands = ['MEMORY'];

test('the documented Redis ACL names every command the plugin sends', () => {
	const acl = source('docs/operations.md').split('\n').find(line => line.startsWith('Allow EVALSHA'));
	assert.ok(acl, 'ACL paragraph not found');
	const documented = new Set(acl.match(/\b[A-Z]{3,}\b/g));
	const used = new Set([...scriptCommands(), ...clientCommands]);
	assert.ok(used.has('RPUSH') && used.has('HSET'), 'script commands were not extracted');
	const missing = [...used].filter(command => !documented.has(command));
	assert.deepEqual(missing, []);
	for (const command of optionalCommands) {
		assert.ok(documented.has(command), command + ' is not documented');
	}
});
