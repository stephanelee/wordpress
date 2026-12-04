(function () {
	const output = document.getElementById('orchard-object-cache-size');
	const button = document.getElementById('orchard-object-cache-measure');
	if (!button || !output) return;

	const { __, _n, sprintf } = wp.i18n;
	let cursor = '0';
	let bytes = 0;
	const startLabel = button.textContent;

	button.addEventListener('click', async function () {
		if (button.disabled) return;
		button.disabled = true;
		output.textContent = __( 'Measuring…', 'orchard-object-cache' );
		output.title = '';
		try {
			// One bounded server batch per click, even on a large shared database.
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

			const size = formatBytes(bytes);
			if (cursor === '0') {
				output.textContent = size;
				/* translators: %s: Number of bytes. */
				output.title = sprintf( _n( '%s byte', '%s bytes', bytes, 'orchard-object-cache' ), bytes.toLocaleString(document.documentElement.lang || undefined) );
				bytes = 0;
				button.textContent = startLabel;
			} else {
				/* translators: %s: Estimated size of the Redis keys scanned so far. */
				output.textContent = sprintf( __( 'Partial estimate: %s', 'orchard-object-cache' ), size );
				button.textContent = __( 'Continue measuring', 'orchard-object-cache' );
			}
		} catch {
			output.textContent = __( 'Unavailable. Check the Redis connection and permissions for SCAN and MEMORY USAGE.', 'orchard-object-cache' );
		} finally {
			button.disabled = false;
		}
	});

	function formatBytes(bytes) {
		const units = [
			__( 'B', 'orchard-object-cache' ),
			__( 'KiB', 'orchard-object-cache' ),
			__( 'MiB', 'orchard-object-cache' ),
			__( 'GiB', 'orchard-object-cache' ),
			__( 'TiB', 'orchard-object-cache' ),
			__( 'PiB', 'orchard-object-cache' ),
		];
		let unit = 0;
		let value = bytes;
		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			++unit;
		}
		const locale = document.documentElement.lang || undefined;
		/* translators: 1: Localized size, 2: Binary size unit. */
		return sprintf( __( '%1$s %2$s', 'orchard-object-cache' ), value.toLocaleString(locale, { maximumFractionDigits: 2 }), units[unit] );
	}
})();
