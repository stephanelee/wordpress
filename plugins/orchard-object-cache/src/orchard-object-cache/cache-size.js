(async function () {
	const output = document.getElementById('orchard-object-cache-size');
	if (!output) return;

	const { __, _n, sprintf } = wp.i18n;
	output.textContent = __( 'Measuring…', 'orchard-object-cache' );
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
		output.textContent = sprintf( __( '%1$s %2$s', 'orchard-object-cache' ), value.toLocaleString(locale, { maximumFractionDigits: 2 }), units[unit] );
		/* translators: %s: Number of bytes. */
		output.title = sprintf( _n( '%s byte', '%s bytes', bytes, 'orchard-object-cache' ), bytes.toLocaleString(locale) );
	} catch {
		output.textContent = __( 'Unavailable. Check the Redis connection and permissions for SCAN and MEMORY USAGE.', 'orchard-object-cache' );
	}
})();
