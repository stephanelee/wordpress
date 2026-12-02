(() => {
	'use strict';
	if (!('IntersectionObserver' in window)) return;
	const root = document.documentElement;
	const observer = new IntersectionObserver(entries => {
		for (const entry of entries) {
			if (entry.isIntersecting) {
				entry.target.setAttribute('data-orchard-ready', '');
				observer.unobserve(entry.target);
			}
		}
	}, {rootMargin: '300px 0px'});
	document.addEventListener('DOMContentLoaded', () => {
		document.querySelectorAll('.orchard-deferred-bg').forEach(node => observer.observe(node));
	}, {once: true});
	root.classList.add('orchard-observe-bg');
})();
