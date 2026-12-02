(async function () {
	const output = document.getElementById('orchard-object-cache-size');
	if (!output) return;

	output.textContent = 'Measuring…';
	let cursor = '0';
	let bytes = 0;
	try {
		do {
			const body = new URLSearchParams({
				action: 'orchard_object_cache_size',
				_ajax_nonce: output.dataset.nonce,
				cursor,
			});
			const response = await fetch(window.ajaxurl, { method: 'POST', body });
			if (!response.ok) throw new Error();
			const result = await response.json();
			if (!result.success) throw new Error();
			bytes += result.data.bytes;
			cursor = result.data.cursor;
		} while (cursor !== '0');

		const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
		let unit = 0;
		let value = bytes;
		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			++unit;
		}
		output.textContent = value.toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' ' + units[unit];
		output.title = bytes.toLocaleString() + ' bytes';
	} catch {
		output.textContent = 'Unavailable. Check the Redis connection and permissions for SCAN and MEMORY USAGE.';
	}
})();
