(() => {
	'use strict';

	function reveal(element) {
		if (element.tagName === 'IMG') {
			const picture = element.closest('picture');
			const targets = picture ? [...picture.querySelectorAll('source'), element] : [element];
			for (const target of targets) {
				for (const name of ['srcset', 'src']) {
					const stored = 'data-orchard-' + name;
					if (target.hasAttribute(stored)) {
						target.setAttribute(name, target.getAttribute(stored));
						target.removeAttribute(stored);
					}
				}
			}
			element.loading = 'eager';
			element.removeAttribute('data-orchard-delayed');
			if (picture) picture.removeAttribute('data-orchard-delayed');
		} else if (element.paused && element.preload === 'none') {
			element.preload = 'metadata';
			element.removeAttribute('data-orchard-preload');
		}
	}

	const elements = document.querySelectorAll('video[data-orchard-preload="metadata"], img[data-orchard-delayed]');
	if (!('IntersectionObserver' in window)) {
		for (const element of elements) if (element.tagName === 'IMG') reveal(element);
		return;
	}
	const observer = new IntersectionObserver((entries) => {
		for (const entry of entries) {
			if (!entry.isIntersecting) continue;
			observer.unobserve(entry.target);
			reveal(entry.target);
		}
	}, {rootMargin: '300px 0px'});
	for (const element of elements) observer.observe(element);
})();
