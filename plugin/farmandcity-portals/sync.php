<?php
/**
 * Keeping the last good copy of each portal, from GitHub.
 *
 * Every few minutes the plugin asks GitHub for the newest commit. When it changed, the plugin works out which
 * portals changed, gets only the changed files, checks each one and then switches over in one step. Anything
 * that goes wrong leaves the copy already showing alone.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/* ---------- when to look ---------- */

add_filter( 'cron_schedules', function ( $c ) { // phpcs:ignore WordPress.WP.CronInterval
	$c['fcp_often'] = array( 'interval' => 300, 'display' => 'Every 5 minutes (portals)' );
	return $c;
} );
add_action( 'fcp_tick', 'fcp_sync' );

function fcp_due() { return time() - (int) fcp_state()['checked'] >= FCP_EVERY; }

/** Looks at GitHub after this visitor has their page, if it is time to. Works where WordPress's own scheduler doesn't. */
function fcp_check_soon() {
	static $set = false;
	if ( $set || ! fcp_due() ) { return; }
	$set = true;
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		add_action( 'shutdown', function () { fastcgi_finish_request(); fcp_sync(); }, 99 );
	} else {
		add_action( 'shutdown', function () {
			wp_remote_post( admin_url( 'admin-ajax.php' ), array( 'body' => array( 'action' => 'fcp_sync' ), 'timeout' => 0.5, 'blocking' => false, 'sslverify' => false ) );
		}, 99 );
	}
}
add_action( 'wp_ajax_fcp_sync', 'fcp_ajax' );
add_action( 'wp_ajax_nopriv_fcp_sync', 'fcp_ajax' );
/** Anyone may ask for a look. It does nothing unless one is due, and it says nothing back. */
function fcp_ajax() { ignore_user_abort( true ); fcp_sync(); wp_die( '', '', 204 ); }

/* ---------- one look at a time ---------- */

function fcp_lock() {
	global $wpdb;
	$sql = "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('fcp_lock', %s, 'off')";
	if ( $wpdb->query( $wpdb->prepare( $sql, time() ) ) ) { return true; }
	$since = (int) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'fcp_lock'" );
	if ( time() - $since < 900 ) { return false; }
	fcp_unlock(); // Left behind by a look that was cut off.
	return (bool) $wpdb->query( $wpdb->prepare( $sql, time() ) );
}
function fcp_unlock() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'fcp_lock'" );
}

/** @return string What went wrong, or ''. */
function fcp_sync( $force = false ) {
	if ( ! $force && ! fcp_due() ) { return ''; }
	if ( ! fcp_lock() ) { return 'Another look at GitHub is already under way.'; }
	if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 600 ); }
	ignore_user_abort( true );
	wp_raise_memory_limit( 'admin' );
	wp_cache_delete( 'fcp_state', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$s = fcp_state();
	$s['checked'] = time();
	fcp_save_state( $s ); // Saved first, so a look that is cut off isn't repeated on every visit.
	try {
		$s['error'] = '';
		fcp_look( $s, $force );
		$s['ok'] = time();
	} catch ( Throwable $e ) {
		$s['error'] = $e instanceof RuntimeException ? $e->getMessage() : 'Something unexpected went wrong while getting files: ' . $e->getMessage();
	}
	fcp_save_state( $s );
	fcp_rmdir( fcp_base()['dir'] . '/tmp' );
	fcp_unlock();
	return $s['error'];
}

function fcp_look( &$s, $force ) {
	fcp_writable();
	$sha   = fcp_newest_commit();
	$whole = true;
	foreach ( $s['portals'] as $slug => $p ) {
		if ( ! empty( $p['error'] ) && $force ) { $whole = false; }
		if ( empty( $p['offline'] ) && empty( $p['taken'] ) && empty( $p['error'] ) && ! is_readable( fcp_dir( $slug, $p['version'] ?? '' ) . '/index.html.txt' ) ) { $whole = false; }
	}
	if ( $sha === $s['commit'] && $whole ) { return; }

	$zip  = '';
	$tree = fcp_tree( $sha );
	if ( null === $tree ) { // GitHub limits this kind of question per server. The full download has no such limit.
		$zip  = fcp_get_zip( $sha );
		$tree = fcp_zip_tree( $zip );
	}
	$folders = array();
	foreach ( $tree as $path => $f ) {
		$i = strpos( $path, '/' );
		if ( $i ) { $folders[ substr( $path, 0, $i ) ][ substr( $path, $i + 1 ) ] = $f; }
	}
	$found = 0;
	foreach ( $folders as $slug => $files ) {
		if ( ! isset( $files['portal.json'] ) || ! preg_match( '~^[a-z0-9][a-z0-9-]*$~', $slug ) ) { continue; }
		$found++;
		$p = $s['portals'][ $slug ] ?? array();
		try {
			fcp_update_portal( $slug, $p, $files, $sha, $zip );
			$p['error'] = '';
		} catch ( RuntimeException $e ) {
			$p['error'] = $e->getMessage();
		}
		$s['portals'][ $slug ] = $p;
		fcp_save_state( $s );
	}
	foreach ( $s['portals'] as $slug => $p ) {
		if ( ! isset( $folders[ $slug ]['portal.json'] ) ) { $s['portals'][ $slug ]['error'] = 'Its folder is no longer on GitHub.'; }
	}
	if ( ! $found ) { throw new RuntimeException( 'GitHub answered, but there is no portal in the repository ' . FCP_REPO . ' yet.' ); }
	// A portal that failed because of the connection is tried again. One with a broken file waits for a new commit.
	foreach ( $s['portals'] as $p ) { if ( 0 === strpos( $p['error'] ?? '', 'GitHub' ) ) { return; } }
	$s['commit'] = $sha;
}

/* ---------- one portal ---------- */

function fcp_update_portal( $slug, &$p, $files, $sha, &$zip ) {
	$list = array();
	foreach ( $files as $path => $f ) {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, FCP_TYPES, true ) || ( 'html' === $ext && 'index.html' !== $path ) ) { continue; }
		if ( ! preg_match( '~^[A-Za-z0-9_-][A-Za-z0-9._ -]*(/[A-Za-z0-9_-][A-Za-z0-9._ -]*)*$~', $path ) ) { continue; }
		$list[ $path ] = $f['sha'];
	}
	ksort( $list );
	if ( ! isset( $list['index.html'] ) ) { throw new RuntimeException( 'Its folder on GitHub has no index.html.' ); }

	// A new portal can't take an address that already belongs to one of the site's own pages.
	if ( empty( $p['version'] ) ) {
		$page = get_page_by_path( $slug, OBJECT, array( 'page', 'post' ) );
		if ( $page && ! fcp_is_words_page( $page ) ) {
			$p['taken'] = true;
			throw new RuntimeException( 'The address /' . $slug . '/ already belongs to the page “' . get_the_title( $page ) . '”.' );
		}
	}
	unset( $p['taken'] );

	$version = substr( sha1( wp_json_encode( $list ) ), 0, 12 );
	$dir     = fcp_dir( $slug, $version );
	if ( ( $p['version'] ?? '' ) !== $version || ! is_readable( $dir . '/index.html.txt' ) ) {
		if ( ! is_readable( $dir . '/index.html.txt' ) ) { fcp_make_version( $slug, $p, $list, $version, $sha, $zip ); }
		if ( ( $p['version'] ?? '' ) !== $version ) {
			if ( ! empty( $p['version'] ) && fcp_live_dir( $slug, $p ) ) {
				$p['previous'] = basename( fcp_live_dir( $slug, $p ) );
				@touch( fcp_dir( $slug, $p['previous'] ) );
			}
			$p['version'] = $version;
			$p['since']   = time();
		}
	}
	$info         = json_decode( (string) file_get_contents( $dir . '/portal.json' ), true );
	$p['title']   = sanitize_text_field( $info['title'] ?? $slug );
	$p['offline'] = ! empty( $info['offline'] );
	if ( empty( $p['page_made'] ) && ! $p['offline'] && is_readable( $dir . '/words.json' ) ) {
		$p['page_made'] = true;
		$p['page']      = fcp_make_words_page( $slug, $info, $dir );
	}
	fcp_prune( $slug, $p );
}

/** Gathers one version's files in a side folder, checks them, and moves it into place only when all are good. */
function fcp_make_version( $slug, $p, $list, $version, $sha, &$zip ) {
	$old     = fcp_live_dir( $slug, $p );
	$oldlist = $old ? json_decode( (string) @file_get_contents( $old . '/files-list.json' ), true ) : null;
	$oldlist = is_array( $oldlist ) ? $oldlist : array();
	$part    = fcp_base()['dir'] . '/' . $slug . '/' . $version . '-part';
	fcp_rmdir( $part );
	$get = array();
	foreach ( $list as $path => $blob ) {
		$to   = $part . '/' . ( 'index.html' === $path ? 'index.html.txt' : $path );
		$from = $old . '/' . ( 'index.html' === $path ? 'index.html.txt' : $path );
		if ( ! wp_mkdir_p( dirname( $to ) ) ) { throw new RuntimeException( fcp_no_files() ); }
		if ( $old && ( $oldlist[ $path ] ?? '' ) === $blob && is_readable( $from ) && ( ( function_exists( 'link' ) && @link( $from, $to ) ) || @copy( $from, $to ) ) ) { continue; }
		$get[ $path ] = $to;
	}
	try {
		if ( count( $get ) > 25 && ! $zip && class_exists( 'ZipArchive' ) ) { $zip = fcp_get_zip( $sha ); }
		$open = $zip ? fcp_open_zip( $zip ) : null;
		foreach ( $get as $path => $to ) {
			$full = $slug . '/' . $path;
			if ( $open ) {
				$body = $open[0]->getFromName( $open[1] . $full );
			} else {
				$body = fcp_http( FCP_RAW . '/' . FCP_REPO . '/' . $sha . '/' . str_replace( '%2F', '/', rawurlencode( $full ) ) );
			}
			if ( ! is_string( $body ) || sha1( 'blob ' . strlen( $body ) . "\0" . $body ) !== $list[ $path ] ) {
				throw new RuntimeException( 'GitHub sent an incomplete copy of ' . $path . '. It will be tried again.' );
			}
			fcp_check_file( $path, $body );
			if ( strlen( $body ) !== @file_put_contents( $to, $body ) ) { throw new RuntimeException( fcp_no_files() ); }
		}
		if ( $open ) { $open[0]->close(); }
		$n = @file_put_contents( $part . '/files-list.json', wp_json_encode( $list ) );
		fcp_rmdir( fcp_dir( $slug, $version ) );
		if ( ! $n || ! @rename( $part, fcp_dir( $slug, $version ) ) ) { throw new RuntimeException( fcp_no_files() ); }
	} catch ( RuntimeException $e ) {
		fcp_rmdir( $part );
		throw $e;
	}
}

/** Catches a broken file before anyone sees it. */
function fcp_check_file( $path, $body ) {
	if ( 'index.html' === $path && ( strlen( $body ) < 200 || false === stripos( $body, '</head>' ) || false === stripos( $body, '</html>' ) ) ) {
		throw new RuntimeException( 'The newest index.html is cut off or empty.' );
	}
	if ( preg_match( '~\.(geo)?json$~i', $path ) ) {
		if ( function_exists( 'json_validate' ) ) {
			$ok = json_validate( $body );
		} elseif ( strlen( $body ) > 1500000 ) { // Reading one this big in full can run an older PHP out of memory.
			$t  = trim( $body );
			$ok = '' !== $t && ( ( '{' === $t[0] && '}' === substr( $t, -1 ) ) || ( '[' === $t[0] && ']' === substr( $t, -1 ) ) );
		} else {
			json_decode( $body );
			$ok = JSON_ERROR_NONE === json_last_error();
		}
		if ( ! $ok ) { throw new RuntimeException( 'The newest ' . $path . ' has a mistake in it (it isn’t valid JSON).' ); }
	}
	if ( 'words.json' === $path && ! fcp_entries( $body ) ) { throw new RuntimeException( 'The newest words.json has no words in it.' ); }
	if ( 'portal.json' === $path && ! is_array( json_decode( $body, true ) ) ) { throw new RuntimeException( 'The newest portal.json can’t be read.' ); }
}

/** Keeps the version showing, the one before it, and anything replaced in the last two days (pages may still be open). */
function fcp_prune( $slug, $p ) {
	foreach ( (array) glob( fcp_base()['dir'] . '/' . $slug . '/*', GLOB_ONLYDIR ) as $d ) {
		if ( in_array( basename( $d ), array( $p['version'] ?? '', $p['previous'] ?? '' ), true ) || filemtime( $d ) > time() - 2 * DAY_IN_SECONDS ) { continue; }
		fcp_rmdir( $d );
	}
}

/* ---------- talking to GitHub ---------- */

function fcp_http( $url, $args = array() ) {
	$r = wp_remote_get( $url, $args + array( 'timeout' => 30, 'redirection' => 3 ) );
	if ( is_wp_error( $r ) ) { throw new RuntimeException( 'GitHub could not be reached from this web host (' . $r->get_error_message() . ').' ); }
	$code = (int) wp_remote_retrieve_response_code( $r );
	if ( 200 !== $code ) {
		throw new RuntimeException( in_array( $code, array( 401, 404 ), true )
			? 'GitHub has no public repository called ' . FCP_REPO . ', or a file in it is missing.'
			: 'GitHub is having trouble or asked this site to slow down (code ' . $code . ').', $code );
	}
	return empty( $args['stream'] ) ? wp_remote_retrieve_body( $r ) : '';
}

/** The newest commit, asked the way git itself asks, which has no hourly limit. */
function fcp_newest_commit() {
	$b = fcp_http( FCP_GIT . '/' . FCP_REPO . '.git/info/refs?service=git-upload-pack', array( 'timeout' => 15 ) );
	if ( ! preg_match( '~([0-9a-f]{40}) refs/heads/' . preg_quote( FCP_BRANCH, '~' ) . '\n~', $b, $m ) ) {
		throw new RuntimeException( 'GitHub answered, but the repository ' . FCP_REPO . ' has nothing on its “' . FCP_BRANCH . '” branch yet.' );
	}
	return $m[1];
}

/** Every file with its fingerprint, or null when GitHub won't say. */
function fcp_tree( $sha ) {
	try {
		$t = json_decode( fcp_http( FCP_API . '/repos/' . FCP_REPO . '/git/trees/' . $sha . '?recursive=1', array( 'headers' => array( 'Accept' => 'application/vnd.github+json' ) ) ), true );
	} catch ( RuntimeException $e ) { return null; }
	if ( empty( $t['tree'] ) || ! empty( $t['truncated'] ) ) { return null; }
	$out = array();
	foreach ( $t['tree'] as $f ) {
		if ( 'blob' === ( $f['type'] ?? '' ) && '120000' !== ( $f['mode'] ?? '' ) ) { $out[ $f['path'] ] = array( 'sha' => $f['sha'] ); }
	}
	return $out;
}

function fcp_get_zip( $sha ) {
	if ( ! class_exists( 'ZipArchive' ) ) { throw new RuntimeException( 'GitHub asked this site to slow down. It will be tried again.' ); }
	$to = fcp_base()['dir'] . '/tmp/' . $sha . '.zip';
	if ( ! wp_mkdir_p( dirname( $to ) ) ) { throw new RuntimeException( fcp_no_files() ); }
	fcp_http( FCP_ZIP . '/' . FCP_REPO . '/zip/' . $sha, array( 'timeout' => 300, 'stream' => true, 'filename' => $to ) );
	return $to;
}
/** @return array The open zip, and the name of the folder everything in it sits under. */
function fcp_open_zip( $file ) {
	$z = new ZipArchive();
	if ( true !== $z->open( $file ) || ! $z->numFiles ) { throw new RuntimeException( 'GitHub sent an incomplete download. It will be tried again.' ); }
	return array( $z, strtok( $z->getNameIndex( 0 ), '/' ) . '/' );
}
function fcp_zip_tree( $file ) {
	list( $z, $top ) = fcp_open_zip( $file );
	$out = array();
	for ( $i = 0; $i < $z->numFiles; $i++ ) {
		$n = $z->getNameIndex( $i );
		if ( '/' === substr( $n, -1 ) || 0 !== strpos( $n, $top ) ) { continue; }
		$b = $z->getFromIndex( $i );
		if ( is_string( $b ) ) { $out[ substr( $n, strlen( $top ) ) ] = array( 'sha' => sha1( 'blob ' . strlen( $b ) . "\0" . $b ) ); }
	}
	$z->close();
	return $out;
}

/* ---------- files ---------- */

function fcp_no_files() { return 'This web host is not letting the plugin save files in wp-content/uploads.'; }

function fcp_writable() {
	$dir = fcp_base()['dir'];
	if ( ! wp_mkdir_p( $dir ) ) { throw new RuntimeException( fcp_no_files() ); }
	$ht = $dir . '/.htaccess';
	if ( ! is_file( $ht ) ) { // Compresses the map files and lets browsers keep them. Each version has its own address, so nothing goes stale.
		$rules = "<IfModule mod_deflate.c>\nAddType application/json .json .geojson\nAddOutputFilterByType DEFLATE application/json image/svg+xml text/css text/csv application/javascript text/javascript\n</IfModule>\n<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=604800\"\n</IfModule>\n";
		if ( ! @file_put_contents( $ht, $rules ) ) { throw new RuntimeException( fcp_no_files() ); }
	}
	$t = $dir . '/write-test.txt';
	if ( 2 !== @file_put_contents( $t, 'ok' ) ) { throw new RuntimeException( fcp_no_files() ); }
	@unlink( $t );
}

/** Removes a folder of the plugin's own, never anything outside it. */
function fcp_rmdir( $d ) {
	$base = fcp_base()['dir'];
	if ( ( $d !== $base && 0 !== strpos( $d, $base . '/' ) ) || false !== strpos( $d, '..' ) || ! is_dir( $d ) ) { return; }
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) { $f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); }
	@rmdir( $d );
}
