<?php
defined( 'ABSPATH' ) || exit;

const ORCHARD_PAGE_CACHE_GUIDES = array( 'settings', 'operations' );

function orchard_page_cache_guide_url( $file ) {
	$guide = basename( $file, '.md' );
	return in_array( $guide, ORCHARD_PAGE_CACHE_GUIDES, true ) ? admin_url( 'options-general.php?page=orchard-page-cache-guide&guide=' . $guide ) : '';
}

function orchard_page_cache_guide_file_url( $guide ) {
	return plugins_url( 'docs/' . $guide . '.md', __FILE__ );
}

function orchard_page_cache_guide_menu() {
	add_submenu_page( '', __( 'Orchard Page Cache guide', 'orchard-page-cache' ), '', 'manage_options', 'orchard-page-cache-guide', 'orchard_page_cache_guide_screen' );
}

function orchard_page_cache_guide_screen() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator access required.', 'orchard-page-cache' ), '', array( 'response' => 403 ) );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page selection from a fixed list.
	$guide = isset( $_GET['guide'] ) && is_string( $_GET['guide'] ) ? sanitize_key( wp_unslash( $_GET['guide'] ) ) : 'settings';
	$guide = in_array( $guide, ORCHARD_PAGE_CACHE_GUIDES, true ) ? $guide : 'settings';
	$markdown = (string) file_get_contents( __DIR__ . '/docs/' . $guide . '.md' );
	?>
	<div class="wrap orchard-page-cache-guide">
	<p><a href="<?php echo esc_url( admin_url( 'options-general.php?page=orchard-page-cache' ) ); ?>"><?php esc_html_e( 'Back to Orchard Page Cache settings', 'orchard-page-cache' ); ?></a>
		· <a href="<?php echo esc_url( orchard_page_cache_guide_file_url( $guide ) ); ?>"><?php esc_html_e( 'Markdown file', 'orchard-page-cache' ); ?></a></p>
	<?php echo wp_kses_post( orchard_page_cache_markdown_html( $markdown ) ); ?>
	</div>
	<?php
}

function orchard_page_cache_heading_anchor( $heading ) {
	return str_replace( ' ', '-', preg_replace( '/[^a-z0-9 -]/', '', strtolower( $heading ) ) );
}

function orchard_page_cache_markdown_link( $target ) {
	if ( preg_match( '~^(settings|operations)\.md(#[a-z0-9-]+)?$~D', $target, $guide ) ) {
		return orchard_page_cache_guide_url( $guide[1] ) . ( $guide[2] ?? '' );
	}
	if ( preg_match( '~^(#[a-z0-9-]+|https?://.+)$~D', $target ) ) {
		return $target;
	}
	if ( '../readme.txt' === $target ) {
		return plugins_url( 'readme.txt', __FILE__ );
	}
	return '';
}

function orchard_page_cache_markdown_inline( $text ) {
	$html = '';
	foreach ( explode( '`', $text ) as $index => $part ) {
		if ( 1 === $index % 2 ) {
			$html .= '<code>' . esc_html( $part ) . '</code>';
			continue;
		}
		$part = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', esc_html( $part ) );
		$html .= preg_replace_callback( '/\[([^\]]+)\]\(([^)\s]+)\)/', static function ( $link ) {
			$url = orchard_page_cache_markdown_link( html_entity_decode( $link[2], ENT_QUOTES ) );
			return '' === $url ? $link[1] : '<a href="' . esc_url( $url ) . '">' . $link[1] . '</a>';
		}, $part );
	}
	return $html;
}

function orchard_page_cache_markdown_cells( $row ) {
	return array_map( 'trim', explode( '|', trim( trim( $row ), '|' ) ) );
}

function orchard_page_cache_markdown_html( $markdown ) {
	$html = '';
	$paragraph = array();
	$list = '';
	$lines = explode( "\n", str_replace( "\r", '', $markdown ) );
	$close = static function () use ( &$html, &$paragraph, &$list ) {
		if ( $paragraph ) {
			$html .= '<p>' . orchard_page_cache_markdown_inline( implode( ' ', $paragraph ) ) . "</p>\n";
			$paragraph = array();
		}
		if ( $list ) {
			$html .= '</' . $list . ">\n";
			$list = '';
		}
	};
	for ( $index = 0, $count = count( $lines ); $index < $count; ++$index ) {
		$line = $lines[ $index ];
		if ( 0 === strpos( $line, '```' ) ) {
			$close();
			$code = array();
			while ( ++$index < $count && 0 !== strpos( $lines[ $index ], '```' ) ) {
				$code[] = $lines[ $index ];
			}
			$html .= '<pre><code>' . esc_html( implode( "\n", $code ) ) . "</code></pre>\n";
		} elseif ( preg_match( '/^(#{1,4}) (.+)$/', $line, $heading ) ) {
			$close();
			$level = strlen( $heading[1] );
			$html .= sprintf( "<h%d id=\"%s\">%s</h%d>\n", $level, esc_attr( orchard_page_cache_heading_anchor( $heading[2] ) ), orchard_page_cache_markdown_inline( $heading[2] ), $level );
		} elseif ( 0 === strpos( $line, '|' ) ) {
			$close();
			$header = orchard_page_cache_markdown_cells( $line );
			$html .= '<table class="widefat striped"><thead><tr><th>' . implode( '</th><th>', array_map( 'orchard_page_cache_markdown_inline', $header ) ) . '</th></tr></thead><tbody>';
			++$index;
			while ( $index + 1 < $count && 0 === strpos( $lines[ $index + 1 ], '|' ) ) {
				$cells = orchard_page_cache_markdown_cells( $lines[ ++$index ] );
				$html .= '<tr><td>' . implode( '</td><td>', array_map( 'orchard_page_cache_markdown_inline', $cells ) ) . '</td></tr>';
			}
			$html .= "</tbody></table>\n";
		} elseif ( preg_match( '/^(?:(- )|[0-9]+\. )(.+)$/', $line, $item ) ) {
			$type = '' !== $item[1] ? 'ul' : 'ol';
			if ( $list !== $type || $paragraph ) {
				$close();
				$html .= '<' . $type . ">\n";
				$list = $type;
			}
			$html .= '<li>' . orchard_page_cache_markdown_inline( $item[2] ) . "</li>\n";
		} elseif ( '' === trim( $line ) ) {
			$close();
		} else {
			if ( $list ) {
				$close();
			}
			$paragraph[] = trim( $line );
		}
	}
	$close();
	return $html;
}
