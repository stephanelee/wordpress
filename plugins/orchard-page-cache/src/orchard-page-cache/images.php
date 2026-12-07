<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_head_end( $html ) {
	$inside = '(?:"[^"]*"|\'[^\']*\'|[^\'"<>]++)*';
	$pattern = '~<!--.*?--!?>|<(script|style|textarea|title|noscript|template|svg|math)\b' . $inside .
		'>.*?</\1\s*>|(</head\s*>)~is';
	if ( preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $matches[2] as $match ) {
			if ( '' !== $match[0] && -1 !== $match[1] ) {
				return $match[1];
			}
		}
	}
	return false;
}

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
		$test = new WP_HTML_Tag_Processor( $original );
		$count = 0;
		while ( $test->next_tag() ) {
			if ( ! in_array( $test->get_tag(), array( 'PICTURE', 'SOURCE', 'IMG' ), true ) ) {
				return $original;
			}
			if ( $test->get_tag() === 'IMG' ) {
				++$count;
				if ( $test->get_attribute( 'data-orchard-image' ) === null || ! is_string( $test->get_attribute( 'src' ) ) ) {
					return $original;
				}
			}
		}
		if ( $count !== 1 ) {
			return $original;
		}
		$tags = new WP_HTML_Tag_Processor( $original );
		while ( $tags->next_tag() ) {
			$name = $tags->get_tag();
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
		return $tags->get_updated_html() . '<noscript>' . $original . '</noscript>';
	}, $html );
	if ( ! is_string( $result ) || $result === $html ) {
		return $html;
	}
	$end = orchard_page_cache_head_end( $result );
	return false === $end ? $html : substr_replace( $result, '<noscript><style>[data-orchard-delayed]{display:none!important}</style></noscript>', $end, 0 );
}
