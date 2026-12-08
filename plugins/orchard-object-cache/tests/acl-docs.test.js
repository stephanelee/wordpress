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
const versionCommands = ['HEXISTS', 'HEXPIRE', 'HPEXPIREAT', 'HPEXPIRETIME', 'PEXPIREAT'];

const commandsIn = text => [...new Set(text.match(/\b[A-Z][A-Z0-9]{2,}\b/g) ?? [])].sort();

function aclParagraph() {
	const paragraph = source('docs/operations.md').split('\n').find(line => line.startsWith('Allow EVALSHA'));
	assert.ok(paragraph, 'ACL paragraph not found');
	return paragraph;
}

function clause(paragraph, pattern) {
	const match = paragraph.match(pattern);
	assert.ok(match, pattern + ' not found in the ACL paragraph');
	return match[1];
}

function documentedCommands() {
	const paragraph = aclParagraph();
	return {
		required: new Set([
			...commandsIn(clause(paragraph, /^Allow (.+?) on the Orchard Object Cache namespace\./)),
			...commandsIn(clause(paragraph, /Allow ([^.]+) as required by the connection\./)),
		]),
		optional: commandsIn(clause(paragraph, /\b(\w+) is optional:/)),
		version: commandsIn(clause(paragraph, /\b(\w+) lets Redis versions before 7\.4/) + ' ' + clause(paragraph, /Redis 7\.4\+ also uses ([^.]+)\./)),
	};
}

test('the documented Redis ACL requires every command the plugin always sends', () => {
	const documented = documentedCommands();
	const used = [...new Set([...scriptCommands(), ...clientCommands])];
	assert.ok(used.includes('RPUSH') && used.includes('HSET'), 'script commands were not extracted');
	const conditional = new Set([...optionalCommands, ...versionCommands]);
	const missing = used.filter(command => !conditional.has(command) && !documented.required.has(command));
	assert.deepEqual(missing, []);
});

test('the documented Redis ACL separates optional and version-specific commands', () => {
	const documented = documentedCommands();
	assert.deepEqual(documented.optional, optionalCommands);
	assert.deepEqual(documented.version, versionCommands);
	const used = new Set(scriptCommands());
	assert.deepEqual(versionCommands.filter(command => !used.has(command)), []);
});
