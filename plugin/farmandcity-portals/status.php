<?php
/** Tools > Portals: what is showing, whether GitHub can be reached, and anything on a words page the portal couldn't use. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function fcp_when( $t ) { return $t ? wp_date( 'M j, Y, g:i A', $t ) : 'not yet'; }

/** One plain sentence on how things stand. @return array good, warning or error, and the sentence */
function fcp_summary() {
	$s = fcp_state();
	if ( ! $s['checked'] ) { return array( 'warning', 'Getting the files from GitHub for the first time. This can take a few minutes. Press Check GitHub now if it doesn’t start.' ); }
	$live = 0;
	foreach ( $s['portals'] as $slug => $p ) { if ( empty( $p['offline'] ) && fcp_live_dir( $slug, $p ) ) { $live++; } }
	if ( $s['error'] ) { return array( 'error', $s['error'] . ( $live ? ' The last good copy is still showing.' : ' Nothing is showing from this plugin yet.' ) ); }
	if ( ! $s['ok'] ) { return array( 'warning', 'Getting the files from GitHub now. This can take a few minutes.' ); }
	foreach ( $s['portals'] as $slug => $p ) {
		if ( ! empty( $p['error'] ) ) { return array( 'warning', ( $p['title'] ?? $slug ) . ': ' . $p['error'] . ( fcp_live_dir( $slug, $p ) ? ' The last good copy is still showing.' : ' It isn’t showing yet.' ) ); }
	}
	return array( 'success', 'Working. This site last checked GitHub on ' . fcp_when( $s['ok'] ) . '.' );
}

add_action( 'admin_menu', function () { add_management_page( 'Portals', 'Portals', 'edit_others_pages', 'fcp-portals', 'fcp_screen' ); } );
add_filter( 'plugin_action_links_farmandcity-portals/farmandcity-portals.php', function ( $l ) {
	array_unshift( $l, '<a href="' . esc_url( admin_url( 'tools.php?page=fcp-portals' ) ) . '">Status</a>' );
	return $l;
} );
add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'edit_others_pages' ) ) { return; }
	fcp_check_soon();
	list( $kind, $text ) = fcp_summary();
	echo '<div class="notice notice-' . esc_attr( $kind ) . '"><p><strong>Portals:</strong> ' . esc_html( $text ) . ' <a href="' . esc_url( admin_url( 'tools.php?page=fcp-portals' ) ) . '">See status</a></p></div>';
} );

add_action( 'admin_post_fcp_do', function () {
	check_admin_referer( 'fcp_do' );
	if ( ! current_user_can( 'edit_others_pages' ) ) { wp_die( 'You can’t do that here.' ); }
	$slug = sanitize_key( $_POST['portal'] ?? '' );
	$do   = sanitize_key( $_POST['do'] ?? '' );
	if ( 'check' === $do ) { fcp_sync( true ); }
	if ( 'add' === $do ) { fcp_add_missing( $slug ); }
	wp_safe_redirect( admin_url( 'tools.php?page=fcp-portals' ) );
	exit;
} );
function fcp_button( $do, $label, $slug = '', $class = 'button' ) {
	return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">' . wp_nonce_field( 'fcp_do', '_wpnonce', true, false )
		. '<input type="hidden" name="action" value="fcp_do"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="portal" value="' . esc_attr( $slug ) . '"><button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
}

function fcp_screen() {
	fcp_check_soon();
	$s = fcp_state();
	list( $kind, $text ) = fcp_summary();
	echo '<div class="wrap"><h1>Portals</h1><div class="notice inline notice-' . esc_attr( $kind ) . '"><p>' . esc_html( $text ) . '</p></div>';
	echo '<p>' . fcp_button( 'check', 'Check GitHub now', '', 'button button-primary' ) . '</p>'; // phpcs:ignore
	foreach ( $s['portals'] as $slug => $p ) {
		$dir = fcp_live_dir( $slug, $p );
		echo '<h2>' . esc_html( $p['title'] ?? $slug ) . '</h2><ul style="list-style:disc;padding-left:1.4em">';
		if ( ! empty( $p['offline'] ) ) { echo '<li>Turned off on GitHub.</li>'; }
		elseif ( $dir ) { echo '<li>Showing at <a href="' . esc_url( fcp_url( $slug ) ) . '">' . esc_html( fcp_url( $slug ) ) . '</a>, with the code and data that arrived ' . esc_html( fcp_when( $p['since'] ?? 0 ) ) . '.</li>'; }
		else { echo '<li>Not showing yet.</li>'; }
		if ( ! empty( $p['error'] ) ) { echo '<li><strong>' . esc_html( $p['error'] ) . '</strong></li>'; }
		if ( $dir && is_readable( $dir . '/words.json' ) ) {
			$w = fcp_words( $slug, $dir );
			if ( ! $w['post'] ) { echo '<li>It has no words page, so the original words are showing.</li>'; }
			else {
				echo '<li><a href="' . esc_url( get_edit_post_link( $w['post']->ID ) ) . '">Edit its words</a>' . ( 'publish' === $w['post']->post_status ? '. ' . ( 1 === $w['changed'] ? '1 line differs' : (int) $w['changed'] . ' lines differ' ) . ' from the original words.' : '. The words page isn’t published, so the original words are showing.' ) . '</li>';
				foreach ( $w['notes'] as $n ) { echo '<li>' . esc_html( $n ) . '</li>'; }
				if ( $w['missing'] && 'publish' === $w['post']->post_status ) { echo '<li>' . ( 1 === count( $w['missing'] ) ? '1 line isn’t' : count( $w['missing'] ) . ' lines aren’t' ) . ' on the words page, so the original words are showing there. ' . fcp_button( 'add', 'Add them to the page', $slug, 'button button-small' ) . '</li>'; } // phpcs:ignore
			}
		}
		echo '</ul>';
	}
	if ( function_exists( 'fcmdb_maybe_serve' ) ) {
		$p = $s['portals']['metro-data-board'] ?? array();
		echo '<p>' . ( $p && fcp_live_dir( 'metro-data-board', $p )
			? 'The older plugin, Farm&amp;City Metro Data Board, isn’t needed any more. You can deactivate and delete it whenever you like.'
			: 'The older plugin, Farm&amp;City Metro Data Board, is still showing the board. Leave it on until this page says the board is showing from here.' ) . '</p>';
	}
	echo '</div>';
}

/** The same status for Claude, which can't open wp-admin: /wp-json/farmandcity-portals/v1/status. Opening it also asks for a look at GitHub if one is due. */
add_action( 'rest_api_init', function () {
	register_rest_route( 'farmandcity-portals/v1', '/status', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () {
		$s   = fcp_state();
		$sum = fcp_summary();
		$out = array( 'status' => $sum[1], 'commit' => $s['commit'], 'last_checked' => $s['checked'] ? gmdate( 'c', $s['checked'] ) : null, 'portals' => array() );
		foreach ( $s['portals'] as $slug => $p ) {
			$dir = fcp_live_dir( $slug, $p );
			$w   = $dir && is_readable( $dir . '/words.json' ) ? fcp_words( $slug, $dir ) : null;
			$out['portals'][ $slug ] = array(
				'address'           => fcp_url( $slug ),
				'showing'           => $dir && empty( $p['offline'] ),
				'files_arrived'     => empty( $p['since'] ) ? null : gmdate( 'c', $p['since'] ),
				'problem'           => $p['error'] ?? '',
				'words_page'        => $w && $w['post'] && 'publish' === $w['post']->post_status ? $w['post']->ID : null,
				'lines_changed'     => $w ? $w['changed'] : null,
				'words_notes'       => $w && $w['post'] && 'publish' === $w['post']->post_status ? $w['notes'] : array(),
				'lines_not_on_page' => $w ? $w['missing'] : array(),
			);
		}
		fcp_check_soon();
		$r = new WP_REST_Response( $out );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	} ) );
} );
