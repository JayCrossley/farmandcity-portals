<?php
/**
 * A portal's words, from its WordPress page.
 *
 * words.json in the portal's folder lists every line that can be changed: its key, the label people see, and the
 * original words. On the WordPress page, each label is a heading and the words under it are that line. Only text,
 * bold, italics, line breaks, lists and web links are read from the page. Everything else is dropped, and text is
 * always escaped, so nothing typed there can run as code.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The lines in a words.json, by key, or an empty array if the file is no good. */
function fcp_entries( $json ) {
	$d   = json_decode( $json, true );
	$out = array();
	foreach ( (array) ( $d['entries'] ?? array() ) as $e ) {
		if ( ! isset( $e['key'], $e['page'], $e['label'], $e['kind'], $e['text'] ) || ! preg_match( '~^[a-z0-9-]+$~', $e['key'] ) ) { return array(); }
		$out[ $e['key'] ] = $e;
	}
	return $out;
}
function fcp_label( $e ) { return $e['page'] . ': ' . $e['label']; }
function fcp_plain_key( $t ) { return preg_replace( '~[^\p{L}\p{N}]+~u', '', function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t ) ); }

/** The WordPress page that holds a portal's words, or null. */
function fcp_words_post( $slug ) {
	$p    = fcp_state()['portals'][ $slug ] ?? array();
	$post = empty( $p['page'] ) ? null : get_post( (int) $p['page'] );
	if ( ! $post || 'page' !== $post->post_type || 'trash' === $post->post_status ) { $post = get_page_by_path( $slug ); }
	return $post instanceof WP_Post ? $post : null;
}
/** Whether a page is a words page, going by the id's that the plugin puts on the labels. */
function fcp_is_words_page( $post ) { return (bool) preg_match( '~<h[1-6][^>]*\sid="words-[a-z0-9-]+"~', $post->post_content ); }

/**
 * The words to show: the page's version of each line where it has a good one, and the original where it doesn't.
 * @return array words (key => safe HTML), notes (plain sentences for the status page), missing (keys not on the page), used
 */
function fcp_words( $slug, $dir ) {
	$entries = fcp_entries( (string) @file_get_contents( $dir . '/words.json' ) );
	$out     = array( 'words' => wp_list_pluck( $entries, 'text' ), 'notes' => array(), 'missing' => array_keys( $entries ), 'changed' => 0, 'post' => null );
	$post    = fcp_words_post( $slug );
	if ( ! $post ) { return $out; }
	$out['post'] = $post;
	$content     = 'publish' === $post->post_status ? $post->post_content : '';
	if ( isset( $_GET['preview'] ) && current_user_can( 'edit_post', $post->ID ) ) { // The editor's Preview button.
		$draft   = wp_get_post_autosave( $post->ID, get_current_user_id() );
		$content = $draft && $draft->post_modified_gmt > $post->post_modified_gmt ? $draft->post_content : $post->post_content;
	}
	if ( '' === trim( $content ) ) { return $out; }
	if ( ! class_exists( 'DOMDocument' ) ) { $out['notes'][] = 'This web host is missing a part of PHP (DOM) that the plugin needs to read the words page, so the original words are showing.'; return $out; }

	try {
		list( $found, $notes ) = fcp_read_page( $content, $entries );
	} catch ( Throwable $e ) {
		$out['notes'][] = 'The words page could not be read, so the original words are showing.';
		return $out;
	}
	$out['notes']   = $notes;
	$out['missing'] = array_values( array_diff( array_keys( $entries ), array_keys( $found ) ) );
	foreach ( $found as $key => $nodes ) {
		$e = $entries[ $key ];
		list( $text, $note ) = fcp_line( $e, $nodes );
		if ( null === $text ) { $out['notes'][] = '“' . fcp_label( $e ) . '” ' . $note . ', so the original words are showing.'; continue; }
		if ( $text !== $e['text'] ) { $out['changed']++; }
		$out['words'][ $key ] = $text;
	}
	return $out;
}

/** Splits the page at its headings: which blocks sit under which label. */
function fcp_read_page( $content, $entries ) {
	$labels = array();
	foreach ( $entries as $k => $e ) { $labels[ fcp_plain_key( fcp_label( $e ) ) ] = $k; }
	$doc = new DOMDocument();
	$was = libxml_use_internal_errors( true );
	$doc->loadHTML( '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . preg_replace( '~<!--.*?-->~s', '', $content ) . '</body></html>', LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $was );
	$found = array();
	$notes = array();
	$now   = null;
	$walk  = function ( $node ) use ( &$walk, &$found, &$notes, &$now, $entries, $labels ) {
		foreach ( $node->childNodes as $n ) {
			$t = strtolower( $n->nodeName );
			if ( preg_match( '~^h([1-6])$~', $t ) ) {
				$id   = $n->getAttribute( 'id' );
				$key  = 0 === strpos( $id, 'words-' ) ? substr( $id, 6 ) : '';
				$text = trim( $n->textContent );
				if ( ! isset( $entries[ $key ] ) ) { $key = $labels[ fcp_plain_key( $text ) ] ?? ''; }
				$now = '' !== $key && ! isset( $found[ $key ] ) ? $key : null;
				if ( $now ) { $found[ $now ] = array(); }
				elseif ( 'h2' !== $t && '' !== $text ) { $notes[] = 'The heading “' . wp_html_excerpt( $text, 80, '…' ) . '” isn’t one of the board’s labels, or is there twice, so the words under it aren’t used.'; }
			} elseif ( in_array( $t, array( 'div', 'section', 'main', 'article' ), true ) ) {
				$walk( $n );
			} elseif ( $now && ( XML_ELEMENT_NODE === $n->nodeType || '' !== trim( $n->nodeValue ) ) ) {
				$found[ $now ][] = $n;
			}
		}
	};
	$walk( $doc->getElementsByTagName( 'body' )->item( 0 ) );
	return array( $found, $notes );
}

/** Text inside one block, as safe HTML made only of escaped text, <b>, <i>, <br> and web links. */
function fcp_inline( $node ) {
	$out = '';
	foreach ( $node->childNodes as $n ) {
		if ( XML_TEXT_NODE === $n->nodeType ) { $out .= fcp_esc( preg_replace( '~[\s\x{00A0}]+~u', ' ', $n->nodeValue ) ); continue; }
		if ( XML_ELEMENT_NODE !== $n->nodeType ) { continue; }
		$t = strtolower( $n->nodeName );
		if ( in_array( $t, array( 'script', 'style', 'iframe', 'object', 'svg', 'template', 'noscript', 'textarea', 'select', 'button' ), true ) ) { continue; }
		if ( 'br' === $t ) { $out .= '<br>'; continue; }
		$in = fcp_inline( $n );
		if ( '' === trim( $in ) ) { $out .= $in; continue; }
		if ( 'b' === $t || 'strong' === $t ) { $out .= '<b>' . $in . '</b>'; }
		elseif ( 'i' === $t || 'em' === $t ) { $out .= '<i>' . $in . '</i>'; }
		elseif ( 'a' === $t && preg_match( '~^(https?://|mailto:)[^\s"\'<>]+$~i', trim( $n->getAttribute( 'href' ) ) ) ) { $out .= '<a href="' . fcp_esc( trim( $n->getAttribute( 'href' ) ) ) . '">' . $in . '</a>'; }
		else { $out .= $in; }
	}
	return $out;
}
function fcp_esc( $t ) { return str_replace( array( '&', '<', '>', '"' ), array( '&amp;', '&lt;', '&gt;', '&quot;' ), $t ); }
function fcp_tidy( $h ) { return trim( preg_replace( array( '~\s*<br>\s*~', '~^(<br>)+|(<br>)+$~', '~ {2,}~' ), array( '<br>', '', ' ' ), $h ) ); }

/** One line in the shape its kind calls for. @return array the words and '', or null and what is wrong with them */
function fcp_line( $e, $nodes ) {
	$kind = $e['kind'];
	$parts = array(); // [tag, safe HTML or list of safe HTML]
	foreach ( $nodes as $n ) {
		$t = strtolower( $n->nodeName );
		if ( 'ul' === $t || 'ol' === $t ) {
			$li = array();
			foreach ( $n->getElementsByTagName( 'li' ) as $l ) { $x = fcp_tidy( fcp_inline( $l ) ); if ( '' !== $x ) { $li[] = $x; } }
			if ( $li ) { $parts[] = array( $t, $li ); }
		} else {
			$wrap = $n->ownerDocument->createElement( 'span' );
			$wrap->appendChild( $n->cloneNode( true ) );
			$x = fcp_tidy( fcp_inline( $wrap ) );
			if ( '' !== $x ) { $parts[] = array( 'p', $x ); }
		}
	}
	if ( ! $parts ) { return array( null, 'is empty' ); }
	$must = ! empty( $e['must'] );
	if ( 1 === count( $parts ) && 'p' === $parts[0][0] && preg_match( '~^\(\s*none\s*\)\.?$~i', wp_strip_all_tags( $parts[0][1] ) ) ) {
		return $must ? array( null, 'can’t be left out' ) : array( '', '' );
	}
	$text = '';
	if ( 'pairs' === $kind ) {
		$items = array();
		foreach ( $parts as $p ) { $items = array_merge( $items, (array) $p[1] ); }
		$want = substr_count( $e['text'], '<li>' );
		if ( count( $items ) !== $want ) { return array( null, 'needs ' . $want . ' items and has ' . count( $items ) ); }
		foreach ( $items as $x ) {
			$x = wp_strip_all_tags( $x );
			if ( ! preg_match( '~^[^:]+: \S~u', $x ) ) { return array( null, 'has an item without a name, a colon and its words (“' . wp_html_excerpt( html_entity_decode( $x, ENT_QUOTES, 'UTF-8' ), 40, '…' ) . '”)' ); }
			$text .= '<li>' . $x . '</li>';
		}
		$text = '<ul>' . $text . '</ul>';
	} elseif ( 'blocks' === $kind ) {
		foreach ( $parts as $p ) { $text .= is_array( $p[1] ) ? '<' . $p[0] . '><li>' . implode( '</li><li>', $p[1] ) . '</li></' . $p[0] . '>' : '<p>' . $p[1] . '</p>'; }
	} else {
		$lines = array();
		foreach ( $parts as $p ) { $lines[] = is_array( $p[1] ) ? implode( '<br>', $p[1] ) : $p[1]; }
		$text = implode( 'line' === $kind ? '<br>' : '<br><br>', $lines );
		if ( 'line' === $kind ) { $text = strip_tags( $text, '<br>' ); }
	}
	// {Blanks} are filled in by the board. One it doesn't know, or a stray bracket, would show on the page.
	preg_match_all( '~\{([^{}]+)\}~', $e['text'], $ok );
	$ok  = array_merge( $ok[1], array( 'region', 'city' ) );
	$bad = '';
	$left = preg_replace_callback( '~\{([^{}]*)\}~', function ( $m ) use ( $ok, &$bad ) {
		$name = html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' );
		if ( $name !== wp_specialchars_decode( $m[1], ENT_QUOTES ) || ! in_array( $name, $ok, true ) ) { $bad = $name; }
		return '';
	}, $text );
	if ( '' !== $bad ) { return array( null, 'has {' . $bad . '}, which the board can’t fill in there' ); }
	if ( false !== strpbrk( (string) $left, '{}' ) ) { return array( null, 'has a curly bracket without its partner' ); }
	return array( $text, '' );
}

/* ---------- making the page ---------- */

function fcp_block( $name, $html, $attrs = array() ) {
	return '<!-- wp:' . $name . ( $attrs ? ' ' . wp_json_encode( $attrs ) : '' ) . ' -->' . "\n" . $html . "\n" . '<!-- /wp:' . $name . ' -->' . "\n\n";
}
/** One label and its words, as blocks. The labels are locked against being removed by accident. */
function fcp_entry_blocks( $e ) {
	$h   = fcp_block( 'heading', '<h3 class="wp-block-heading" id="words-' . $e['key'] . '">' . fcp_esc( fcp_label( $e ) ) . '</h3>', array( 'level' => 3, 'lock' => array( 'move' => false, 'remove' => true ) ) );
	$fix = function ( $t ) { return str_replace( array( '<b>', '</b>', '<i>', '</i>' ), array( '<strong>', '</strong>', '<em>', '</em>' ), $t ); };
	preg_match_all( '~<p>(.*?)</p>|<(ul|ol)>(.*?)</\2>~s', $e['text'], $m, PREG_SET_ORDER );
	if ( ! $m ) { return $h . fcp_block( 'paragraph', '<p>' . $fix( $e['text'] ) . '</p>' ); }
	foreach ( $m as $b ) {
		if ( empty( $b[2] ) ) { $h .= fcp_block( 'paragraph', '<p>' . $fix( $b[1] ) . '</p>' ); continue; }
		$li = '';
		foreach ( explode( '</li>', $b[3] ) as $x ) { if ( '' !== trim( $x ) ) { $li .= fcp_block( 'list-item', $fix( trim( $x ) ) . '</li>' ); } }
		$h .= fcp_block( 'list', '<' . $b[2] . ' class="wp-block-list">' . trim( $li ) . '</' . $b[2] . '>', 'ol' === $b[2] ? array( 'ordered' => true ) : array() );
	}
	return $h;
}
function fcp_page_content( $entries, $intro = true ) {
	$c = '';
	if ( $intro ) {
		foreach ( array(
			'These are the words on this portal. Change the words under a label, save the page, and the portal shows them within a few minutes.',
			'<strong>Labels:</strong> leave the small headings as they are. They say where the words go.',
			'<strong>Curly brackets:</strong> the portal fills in words like {region} by itself. You can move them, but keep the spelling.',
			'<strong>To take a line off:</strong> type (none) in its place. A line left empty shows its original words.',
		) as $t ) { $c .= fcp_block( 'paragraph', '<p>' . $t . '</p>' ); }
	}
	$page = '';
	foreach ( $entries as $e ) {
		if ( $e['page'] !== $page && $intro ) { $c .= fcp_block( 'heading', '<h2 class="wp-block-heading">' . fcp_esc( $e['page'] ) . '</h2>' ); }
		$page = $e['page'];
		$c   .= fcp_entry_blocks( $e );
	}
	return trim( $c );
}

/** Makes the words page at the portal's own address, unless there is one. @return int its id, or 0 */
function fcp_make_words_page( $slug, $info, $dir ) {
	$have = get_page_by_path( $slug );
	if ( $have ) { return $have->ID; }
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
	$id     = wp_insert_post( wp_slash( array(
		'post_type'      => 'page',
		'post_status'    => 'publish',
		'post_name'      => $slug,
		'post_title'     => sanitize_text_field( $info['title'] ?? $slug ),
		'post_excerpt'   => sanitize_text_field( $info['description'] ?? '' ),
		'post_content'   => fcp_page_content( fcp_entries( (string) file_get_contents( $dir . '/words.json' ) ) ),
		'post_author'    => (int) ( $admins[0] ?? 0 ),
		'comment_status' => 'closed',
		'ping_status'    => 'closed',
	) ) );
	return is_wp_error( $id ) ? 0 : (int) $id;
}

/** Adds lines the portal has gained since its words page was made. */
function fcp_add_missing( $slug ) {
	$p   = fcp_state()['portals'][ $slug ] ?? array();
	$dir = fcp_live_dir( $slug, $p );
	if ( ! $dir ) { return; }
	$w = fcp_words( $slug, $dir );
	if ( ! $w['post'] || ! $w['missing'] || ! current_user_can( 'edit_post', $w['post']->ID ) ) { return; }
	$e = array_intersect_key( fcp_entries( (string) file_get_contents( $dir . '/words.json' ) ), array_flip( $w['missing'] ) );
	wp_update_post( wp_slash( array( 'ID' => $w['post']->ID, 'post_content' => $w['post']->post_content . "\n\n" . fcp_page_content( $e, false ) ) ) );
}
