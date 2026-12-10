<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_defer_images( $html ) {
	// Skip raw-text markup. A picture's sources and fallback img must change together.
	$inside = '(?:"[^"]*"|\'[^\']*\'|[^\'"<>]++)*';
	$pattern = '~<!--.*?--!?>|<(script|style|textarea|title|noscript|template|svg|math)\b' . $inside .
		'>.*?</\1\s*>|<picture\b' . $inside . '>.*?</picture\s*>|</?[a-z][\w:-]*\b' . $inside . '/?>~is';
	$result = preg_replace_callback( $pattern, function ( $match ) {
		$original = $match[0];
		if ( ! preg_match( '~^<(img|picture)\b~i', $original ) || stripos( $original, 'data-orchard-image' ) === false ||
			stripos( $original, '</noscript' ) !== false ) {
			return $original;
		}
		$tags = new WP_HTML_Tag_Processor( $original );
		$images = 0;
		while ( $tags->next_tag() ) {
			$name = $tags->get_tag();
			if ( ! in_array( $name, array( 'PICTURE', 'SOURCE', 'IMG' ), true ) ) {
				return $original;
			}
			if ( $name === 'IMG' ) {
				++$images;
				if ( $images > 1 || $tags->get_attribute( 'data-orchard-image' ) === null || ! is_string( $tags->get_attribute( 'src' ) ) ) {
					return $original;
				}
			}
			if ( $name === 'PICTURE' || $name === 'IMG' ) {
				$tags->set_attribute( 'data-orchard-delayed', '' );
			}
			if ( $name === 'IMG' || $name === 'SOURCE' ) {
				foreach ( array( 'srcset', 'src' ) as $attr ) {
					$value = $tags->get_attribute( $attr );
					if ( is_string( $value ) ) {
						$tags->set_attribute( 'data-orchard-' . $attr, $value );
						$tags->remove_attribute( $attr );
					}
				}
			}
			if ( $name === 'IMG' ) {
				$tags->set_attribute( 'src', 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=' );
			}
		}
		if ( 0 === $images ) {
			return $original;
		}
		return $tags->get_updated_html() . '<noscript>' . $original . '</noscript>';
	}, $html );
	return is_string( $result ) ? $result : $html;
}
