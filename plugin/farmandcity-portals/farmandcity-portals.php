<?php
/**
 * Plugin Name: Farm&City Portals
 * Description: Shows Farm&City's data portals, like the Metro Data Board, at their own addresses. Code and data come from GitHub on their own. Words come from a regular WordPress page. Status: Tools > Portals.
 * Version: 1.0.0
 * Author: Jay Blazek Crossley
 * Requires PHP: 7.4
 * Requires at least: 6.0
 *
 * How it works, how to change a portal and how to add one: README.md in the GitHub repository named below.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

defined( 'FCP_REPO' ) || define( 'FCP_REPO', 'JayCrossley/farmandcity-portals' );
defined( 'FCP_BRANCH' ) || define( 'FCP_BRANCH', 'main' );
defined( 'FCP_GIT' ) || define( 'FCP_GIT', 'https://github.com' );
defined( 'FCP_API' ) || define( 'FCP_API', 'https://api.github.com' );
defined( 'FCP_RAW' ) || define( 'FCP_RAW', 'https://raw.githubusercontent.com' );
defined( 'FCP_ZIP' ) || define( 'FCP_ZIP', 'https://codeload.github.com' );
defined( 'FCP_EVERY' ) || define( 'FCP_EVERY', 240 ); // Seconds between looks at GitHub.

const FCP_TYPES = array( 'html', 'json', 'geojson', 'csv', 'txt', 'js', 'css', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'woff', 'woff2' );

require_once __DIR__ . '/words.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/status.php';

/* ---------- what the plugin remembers ---------- */

/** Portals by folder name, plus when GitHub was last checked and what went wrong, if anything. */
function fcp_state() {
	$s = get_option( 'fcp_state', array() );
	return array_merge( array( 'portals' => array(), 'commit' => '', 'checked' => 0, 'ok' => 0, 'error' => '' ), is_array( $s ) ? $s : array() );
}
function fcp_save_state( $s ) { update_option( 'fcp_state', $s, true ); }

/** The folder where the last good copies are kept, and its web address. */
function fcp_base() {
	static $b = null;
	if ( null === $b ) {
		$u    = wp_upload_dir( null, false );
		$url  = $u['baseurl'] . '/farmandcity-portals';
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( wp_parse_url( $url, PHP_URL_HOST ) === $host ) { $url = (string) wp_parse_url( $url, PHP_URL_PATH ); }
		$b = array( 'dir' => $u['basedir'] . '/farmandcity-portals', 'url' => $url );
	}
	return $b;
}
function fcp_dir( $slug, $version ) { return fcp_base()['dir'] . '/' . $slug . '/' . $version; }

/** The folder of the version to show, or '' when there is no readable one. */
function fcp_live_dir( $slug, $p, $previous = false ) {
	$try = $previous ? array( $p['previous'] ?? '' ) : array( $p['version'] ?? '', $p['previous'] ?? '' );
	foreach ( $try as $v ) {
		if ( $v && is_readable( fcp_dir( $slug, $v ) . '/index.html.txt' ) ) { return fcp_dir( $slug, $v ); }
	}
	return '';
}
function fcp_url( $slug ) { return home_url( '/' . $slug . '/' ); }

/* ---------- showing a portal ---------- */

// Priority 0, so a portal that is ready comes before the older Metro Data Board plugin (priority 1).
// Until it is ready, that older plugin keeps answering.
add_action( 'init', 'fcp_serve', 0 );
function fcp_requested() {
	$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( ! preg_match( '~^' . preg_quote( $home, '~' ) . '/([a-z0-9][a-z0-9-]*)(/?)$~', $path, $m ) ) { return null; }
	return array( $m[1], '/' === $m[2] );
}
function fcp_serve() {
	$r = fcp_requested();
	if ( ! $r ) { return; }
	list( $slug, $slash ) = $r;
	$s = fcp_state();
	if ( empty( $s['portals'][ $slug ] ) || ! empty( $s['portals'][ $slug ]['offline'] ) ) { return; }
	$p        = $s['portals'][ $slug ];
	$previous = isset( $_GET['previous'] );
	$dir      = fcp_live_dir( $slug, $p, $previous );
	if ( ! $dir && $previous ) { $dir = fcp_live_dir( $slug, $p ); }
	if ( ! $dir ) { fcp_check_soon(); return; }
	if ( ! $slash ) {
		$q = (string) wp_parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY );
		wp_safe_redirect( fcp_url( $slug ) . ( '' !== $q ? '?' . $q : '' ), 301 );
		exit;
	}
	$html = fcp_build_page( $slug, $p, $dir, $previous );
	if ( '' === $html ) { fcp_check_soon(); return; }
	status_header( 200 );
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'Cache-Control: ' . ( is_user_logged_in() ? 'private, no-cache' : 'public, max-age=60' ) );
	fcp_check_soon();
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit;
}

/** The portal's page: its code, pointed at the kept copy of its files, with its words put in. */
function fcp_build_page( $slug, $p, $dir, $previous = false ) {
	$html = (string) @file_get_contents( $dir . '/index.html.txt' );
	if ( '' === $html ) { return ''; }
	$base    = fcp_base()['url'] . '/' . $slug . '/' . basename( $dir ) . '/';
	$folders = array();
	foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR ) as $f ) { $folders[] = preg_quote( basename( $f ), '~' ); }
	if ( $folders ) {
		$html = preg_replace( '~(["\'`(])(?:\./)?(' . implode( '|', $folders ) . ')/~', '${1}' . $base . '${2}/', $html ) ?? '';
	}
	if ( '' === $html ) { return ''; }

	$add = '<link rel="canonical" href="' . esc_url( fcp_url( $slug ) ) . '">' . "\n";
	if ( is_readable( $dir . '/words.json' ) ) {
		$w    = fcp_words( $slug, $dir );
		$json = wp_json_encode( (object) $w['words'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE );
		if ( ! $json ) { return ''; }
		$add .= '<script type="application/json" id="portal-words">' . $json . "</script>\n";
	}
	// If a browser can't read the newest code at all, it gets the version before it.
	if ( ! $previous && ! empty( $p['previous'] ) && basename( $dir ) === $p['version'] && fcp_live_dir( $slug, $p, true ) ) {
		$add .= "<script>addEventListener('error',function(e){if(e.error instanceof SyntaxError||/^(Uncaught )?SyntaxError/.test(e.message||''))location.replace('?previous=1'+location.hash)})</script>\n";
	}
	$at = stripos( $html, '</head>' );
	return false === $at ? '' : substr( $html, 0, $at ) . $add . substr( $html, $at );
}

// A portal GitHub has but this site has no good copy of yet, with no older plugin answering for it.
add_action( 'init', 'fcp_not_ready', 2 );
function fcp_not_ready() {
	$r = fcp_requested();
	if ( ! $r ) { return; }
	$p = fcp_state()['portals'][ $r[0] ] ?? null;
	if ( ! $p || ! empty( $p['offline'] ) || ! empty( $p['taken'] ) || fcp_live_dir( $r[0], $p ) ) { return; }
	status_header( 503 );
	header( 'Retry-After: 60' );
	header( 'Cache-Control: no-store' );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Farm&amp;City</title><p style="font:18px/1.5 sans-serif;margin:3em auto;max-width:30em;padding:0 1em">This page is still loading its files. Please try again in a few minutes.</p>';
	exit;
}

// The words page lives at the portal's address. Any other way of opening it leads there too.
add_action( 'template_redirect', 'fcp_words_page_redirect' );
function fcp_words_page_redirect() {
	if ( ! is_page() || is_preview() ) { return; }
	foreach ( fcp_state()['portals'] as $slug => $p ) {
		if ( ! empty( $p['page'] ) && (int) $p['page'] === get_queried_object_id() && empty( $p['offline'] ) && fcp_live_dir( $slug, $p ) ) {
			wp_safe_redirect( fcp_url( $slug ), 302 );
			exit;
		}
	}
}

/* ---------- switching the plugin on, off and out ---------- */

register_activation_hook( __FILE__, 'fcp_on' );
function fcp_on() {
	$s = fcp_state();
	$s['checked'] = 0;
	fcp_save_state( $s );
	if ( ! wp_next_scheduled( 'fcp_tick' ) ) { wp_schedule_event( time(), 'fcp_often', 'fcp_tick' ); }
}
register_deactivation_hook( __FILE__, 'fcp_off' );
function fcp_off() {
	wp_clear_scheduled_hook( 'fcp_tick' );
	fcp_unlock();
}
register_uninstall_hook( __FILE__, 'fcp_gone' );
/** Deleting the plugin removes its kept copies and settings. The words pages stay. */
function fcp_gone() {
	delete_option( 'fcp_state' );
	fcp_unlock();
	fcp_rmdir( fcp_base()['dir'] );
}
