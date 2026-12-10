(() => {
	'use strict';

	if (!('IntersectionObserver' in window)) return;

	// Native auto sizes depend on lazy loading, including sizes on picture sources.
	function usesAutoSizes(element) {
		return /^\s*auto\s*(?:,|$)/i.test(element.getAttribute('sizes') || '');
	}

	function isVisible(image) {
		if (image.checkVisibility) {
			return image.checkVisibility({checkOpacity: true, checkVisibilityCSS: true});
		}
		for (let node = image; node; node = node.parentElement) {
			const style = getComputedStyle(node);
			if (style.opacity === '0' || (node === image && style.visibility !== 'visible')) return false;
		}
		return true;
	}

	// The initial observations include clipping by scroll containers and responsive layout.
	const observer = new IntersectionObserver((entries) => {
		observer.disconnect();
		const visible = [];
		let largest = null;
		let largestArea = 0;
		for (const entry of entries) {
			const image = entry.target;
			const {width, height} = entry.intersectionRect;
			if (!entry.isIntersecting || width <= 0 || height <= 0) continue;
			if (!isVisible(image)) continue;

			visible.push(image);
			const area = width * height;
			if (area > largestArea && (!image.hasAttribute('fetchpriority') || image.fetchPriority === 'auto')) {
				largest = image;
				largestArea = area;
			}
		}
		if (largest && !document.querySelector('img[fetchpriority="high" i]')) {
			largest.setAttribute('fetchpriority', 'high');
		}
		for (const image of visible) {
			const picture = image.parentElement;
			if (usesAutoSizes(image) || (picture?.tagName === 'PICTURE' && [...picture.querySelectorAll('source[sizes]')].some(usesAutoSizes))) continue;
			image.loading = 'eager';
		}
	});
	for (const image of document.querySelectorAll('img[data-orchard-viewport]')) observer.observe(image);
})();
