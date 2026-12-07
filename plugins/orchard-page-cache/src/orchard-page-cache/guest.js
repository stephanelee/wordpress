(() => {
	'use strict';
	for (const slot of document.querySelectorAll('[data-orchard-guest]')) {
		const form = slot.closest('form');
		if (!form) continue;
		const link = slot.querySelector('a');
		let ready = false;
		form.addEventListener('submit', (event) => {
			if (!ready) {
				event.preventDefault();
				location.assign(link.href);
			}
		});
		async function refresh(invalidate = false) {
			if (invalidate) {
				ready = false;
				link.hidden = false;
			}
			try {
				const response = await fetch(slot.dataset.endpoint, {
					method: 'POST', mode: 'same-origin', credentials: 'omit', cache: 'no-store',
					body: new URLSearchParams({ action: 'orchard_page_cache_guest_token', guest_action: slot.dataset.orchardGuest })
				});
				if (!response.ok) return;
				const result = await response.json();
				if (!result.success || !/^[a-f0-9]{10}$/.test(result.data.token)) return;
				const field = slot.querySelector('input') || document.createElement('input');
				field.type = 'hidden';
				field.name = atob(slot.dataset.field);
				field.value = result.data.token;
				slot.appendChild(field);
				ready = true;
				link.hidden = true;
			} catch {
				// Keep the live link when refresh fails.
			}
		}
		refresh(true);
		window.addEventListener('pageshow', event => { if (event.persisted) refresh(true); });
		setInterval(() => refresh(false), 30 * 60 * 1000);
	}
})();
