const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(require.resolve('../src/orchard-page-cache/viewport.js'), 'utf8');

function image(attributes = {}) {
	return {
		loading: 'lazy',
		get fetchPriority() { return attributes.fetchpriority || 'auto'; },
		getAttribute: name => attributes[name] ?? null,
		hasAttribute: name => Object.hasOwn(attributes, name),
		setAttribute: (name, value) => { attributes[name] = value; },
	};
}

function detect(entries, existingHighPriority = false) {
	let onIntersection;
	const observed = [];
	class IntersectionObserver {
		constructor(callback) { onIntersection = callback; }
		observe(target) { observed.push(target); }
		disconnect() {}
	}
	const targets = entries.map(([target]) => target);
	vm.runInNewContext(script, {
		window: { IntersectionObserver },
		IntersectionObserver,
		document: {
			querySelectorAll: () => targets,
			querySelector: () => existingHighPriority ? {} : null,
		},
		getComputedStyle: node => ({ visibility: 'visible', opacity: '1', ...node.style }),
	});
	assert.deepEqual(observed, targets);
	onIntersection(entries.map(([target, width]) => ({
		target, intersectionRect: { width, height: 100 }, isIntersecting: width > 0,
	})));
}

test('only visible images with automatic priority compete for the high-priority hint', () => {
	const transparent = image();
	transparent.checkVisibility = options => !(options.opacityProperty || options.checkOpacity);
	const low = image({ fetchpriority: 'low' });
	const lead = image();
	const thumbnail = image();
	const offscreen = image();
	detect([[transparent, 360], [low, 320], [lead, 300], [thumbnail, 70], [offscreen, 0]]);
	assert.equal(transparent.loading, 'lazy');
	assert.equal(transparent.fetchPriority, 'auto');
	assert.equal(low.fetchPriority, 'low');
	assert.equal(low.loading, 'eager');
	assert.equal(lead.fetchPriority, 'high');
	assert.equal(lead.loading, 'eager');
	assert.equal(thumbnail.fetchPriority, 'auto');
	assert.equal(offscreen.loading, 'lazy');

	const second = image();
	detect([[second, 300]], true);
	assert.equal(second.fetchPriority, 'auto');
	assert.equal(second.loading, 'eager');
});

test('automatic sizes on the image or picture source retain native lazy sizing', () => {
	const responsive = image({ sizes: 'auto, (max-width: 920px) 100vw, 920px' });
	const fallback = image();
	fallback.parentElement = {
		tagName: 'PICTURE',
		querySelectorAll: () => [image({ sizes: '160px' }), image({ sizes: ' AUTO ' })],
	};
	const fixed = image({ sizes: '160px' });
	detect([[responsive, 320], [fallback, 240], [fixed, 160]]);
	assert.equal(responsive.loading, 'lazy');
	assert.equal(responsive.fetchPriority, 'high');
	assert.equal(fallback.loading, 'lazy');
	assert.equal(fixed.loading, 'eager');
});

test('visibility fallback skips zero opacity on images and their ancestors', () => {
	const slide = image();
	slide.parentElement = { parentElement: { style: { opacity: '0' } } };
	const transparent = image();
	transparent.style = { opacity: '0' };
	const visible = image();
	visible.parentElement = { style: { opacity: '0.5' } };

	detect([[slide, 360], [transparent, 320], [visible, 240]]);

	for (const hidden of [slide, transparent]) {
		assert.equal(hidden.loading, 'lazy');
		assert.equal(hidden.fetchPriority, 'auto');
	}
	assert.equal(visible.loading, 'eager');
	assert.equal(visible.fetchPriority, 'high');
});
