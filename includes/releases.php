<?php
/**
 * Releases into the store.
 *
 * A release published in Signet becomes the download of the products that sell it, with one click of a person here. The
 * bridge asks Signet (never the other way round), downloads the package over this store's own connection, checks it
 * against Signet's hash and against the ZIP that is sold now, and shows a card. Nothing becomes a download without the
 * click, and there is no tool, API or setting for it.
 *
 * Asked hourly only after "Look now" found that this store's API key may: a store whose key lacks the "packages"
 * permission sends no request at all.
 *
 * What is never touched: prices, texts, other files of a product. A ZIP is read, never unpacked. The download keeps its
 * id, so every buyer's link keeps working and gives the new file.
 *
 * Never half and half: before the first product changes, what will change is written down (the journal). A run that
 * fails puts everything back, and one that is cut off is put back by the next.
 *
 * The same in every Signet store plugin, each copy with its own names; what a store platform does its own way is in
 * the file beside it.
 *
 * @package Signet WooCommerce Bridge
 * @since   1.4.0
 */

defined( 'ABSPATH' ) || exit;

/** Everything this part remembers: cards by Signet product, what was published here, and how the last look went. */
const SIGNET_BRIDGE_REL = 'signet_bridge_releases';
/** One run at a time. A lock nobody renewed for this long (seconds) belongs to a run that was killed. */
const SIGNET_BRIDGE_REL_LOCK = 900;

/* ---- what is remembered, and one run at a time ------------------------------ */

function signet_bridge_rel_state() {
	global $wpdb;
	$empty = array( 'on' => false, 'looked' => 0, 'error' => '', 'cards' => array(), 'done' => array(), 'skip' => array(), 'versions' => array(), 'files' => array() );
	// Not from the cache: a click and the hourly look may run in two processes.
	$row = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", SIGNET_BRIDGE_REL ) ), true );
	return array_merge( $empty, is_array( $row ) ? $row : array() );
}

/** Changes what is remembered: read now, changed, written. A long run must never write back what it read at its start. */
function signet_bridge_rel_change( $how ) {
	global $wpdb;
	$state = $how( signet_bridge_rel_state() );
	// The last three releases of each product can be looked up, with every click that published them; only the last can be put back.
	$n             = array();
	$state['done'] = array_values( array_filter( $state['done'], function ( $d ) use ( &$n ) {
		$n[ $d['slug'] ][] = $d['sha256'];
		return count( array_unique( $n[ $d['slug'] ] ) ) <= 3 && count( $n[ $d['slug'] ] ) <= 30; // ponytail: 30 clicks per product, more when one release needs more
	} ) );
	// As JSON, so plain ASCII: a database whose options table knows no emoji refuses the whole write.
	$json = wp_json_encode( $state );
	if ( $json ) {
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )", SIGNET_BRIDGE_REL, $json ) );
	}
	wp_cache_delete( SIGNET_BRIDGE_REL, 'options' );
	return $state;
}

/** Is something half done that a later run has to put back or finish? For one Signet product, only a "Put back". */
function signet_bridge_rel_unfinished( $state, $slug = null ) {
	foreach ( $state['done'] as $d ) {
		if ( ! empty( $d['undoing'] ) && ( null === $slug || $d['slug'] === (string) $slug ) ) {
			return true;
		}
	}
	return null === $slug && array_filter( array_column( $state['cards'], 'journal' ) );
}

/** Takes the lock: a token to renew and give it back with, or '' while another run has it. */
function signet_bridge_rel_lock() {
	global $wpdb;
	$name  = SIGNET_BRIDGE_REL . '.lock';
	$token = wp_generate_password( 24, false );
	for ( $try = 0; $try < 2; $try++ ) {
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, time() . '|' . $token ) ) ) {
			return $token;
		}
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( (int) $held > time() - SIGNET_BRIDGE_REL_LOCK ) {
			return '';
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
	}
	return '';
}

/** Is the lock still this run's? Then it is renewed. A run that lost it stops at once and writes nothing more. */
function signet_bridge_rel_still( $lock ) {
	global $wpdb;
	$name = SIGNET_BRIDGE_REL . '.lock';
	$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	if ( '' === $lock || substr( $held, - strlen( '|' . $lock ) ) !== '|' . $lock ) {
		return false;
	}
	$now = time() . '|' . $lock;
	return $now === $held || 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $name, $held ) );
}

function signet_bridge_rel_unlock( $lock ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", SIGNET_BRIDGE_REL . '.lock', '%' . $wpdb->esc_like( '|' . $lock ) ) );
}

/** A look or a publish of a big package takes as long as it takes. */
function signet_bridge_rel_no_limit() {
	if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}

function signet_bridge_rel_busy() {
	return new WP_Error( 'lock', __( 'Another look or publish is running. Try again in a moment.', 'signet-bridge' ) );
}

/* ---- Signet --------------------------------------------------------------- */

/* ---- what this store sells ------------------------------------------------ */

function signet_bridge_rel_targets( $ids ) {
	$out = array();
	foreach ( $ids as $id ) {
		$out[ $id ] = signet_bridge_rel_target( $id );
	}
	return $out;
}

/** The targets whose one ZIP could be read. */
function signet_bridge_rel_good( $targets ) {
	return array_filter( $targets, function ( $t ) {
		return '' === $t['error'];
	} );
}

/** The oldest version among them: a store that sells two sells the older one somewhere. */
function signet_bridge_rel_oldest( $targets ) {
	$versions = array_filter( wp_list_pluck( $targets, 'version' ) );
	usort( $versions, 'version_compare' );
	return $versions ? $versions[0] : '';
}

/**
 * What a ZIP says it is. Read from the archive, nothing is unpacked: every entry lies in one folder, and that folder
 * holds a plugin's or a theme's header.
 */
function signet_bridge_rel_zip( $path ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'zip', __( 'this server lacks PHP\'s zip extension', 'signet-bridge' ) );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path ) ) {
		return new WP_Error( 'zip', __( 'it is no ZIP file', 'signet-bridge' ) );
	}
	$folder = '';
	$files  = array();
	$bad    = $zip->numFiles > 50000; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	for ( $i = 0; ! $bad && $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$name = (string) $zip->getNameIndex( $i );
		if ( 0 === strpos( $name, '__MACOSX/' ) ) {
			continue; // WordPress leaves it out too
		}
		$parts = explode( '/', $name );
		$bad   = '' === $name || count( $parts ) < 2 || '' === $parts[0] || false !== strpos( $name, '\\' ) || false !== strpos( $name, "\0" )
			|| in_array( '..', $parts, true ) || false !== strpos( $parts[0], ':' ) || ( '' !== $folder && $parts[0] !== $folder );
		$folder = $parts[0];
		if ( 2 === count( $parts ) && preg_match( '/\.php$/i', $parts[1] ) ) {
			$files[ $parts[1] ] = $i;
		} elseif ( 2 === count( $parts ) && 'style.css' === $parts[1] ) {
			$files['style.css'] = $i;
		}
	}
	if ( $bad || '' === $folder ) {
		$zip->close();
		return new WP_Error( 'zip', __( 'it does not hold exactly one folder', 'signet-bridge' ) );
	}
	// The file named like the folder first, as a plugin's main file is.
	if ( isset( $files[ $folder . '.php' ] ) ) {
		$files = array( $folder . '.php' => $files[ $folder . '.php' ] ) + $files;
	}
	$found = null;
	foreach ( $files as $file => $index ) {
		$head  = str_replace( "\r", "\n", (string) $zip->getFromIndex( $index, 8192 ) );
		$kind  = 'style.css' === $file ? 'wp-theme' : 'wp-plugin';
		$field = function ( $label ) use ( $head ) {
			return preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $head, $m )
				? trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) ) : '';
		};
		$name = $field( 'wp-theme' === $kind ? 'Theme Name' : 'Plugin Name' );
		if ( '' !== $name ) {
			$found = array( 'folder' => $folder, 'version' => $field( 'Version' ), 'name' => $name, 'kind' => $kind, 'file' => $file );
			break;
		}
	}
	$zip->close();
	if ( ! $found || '' === $found['version'] ) {
		return new WP_Error( 'zip', __( 'no plugin or theme header with a version was found in it', 'signet-bridge' ) );
	}
	return $found;
}

/* ---- files ---------------------------------------------------------------- */

/** A folder of ours inside the store's protected uploads folder, where downloads aren't fetched directly. */
function signet_bridge_rel_dir( $sub ) {
	$uploads = wp_upload_dir( null, false );
	$dir     = $uploads['basedir'] . '/' . signet_bridge_rel_base() . '/' . $sub;
	if ( ! wp_mkdir_p( $dir ) ) {
		return '';
	}
	foreach ( array( dirname( $dir ), $dir ) as $d ) {
		if ( ! file_exists( $d . '/index.html' ) ) {
			@file_put_contents( $d . '/index.html', '' ); // phpcs:ignore
		}
	}
	return $dir;
}

/** The waiting package of a card. The name comes from our own option, and still only its last part is used. */
function signet_bridge_rel_pending( $card ) {
	$dir = signet_bridge_rel_dir( 'signet-pending' );
	return '' === $dir || empty( $card['pending'] ) ? '' : $dir . '/' . basename( $card['pending'] );
}

function signet_bridge_rel_drop( $card ) {
	$path = signet_bridge_rel_pending( $card );
	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * What nobody needs any more: waiting files no card knows (a download that was killed left them), and ZIPs of ours that no
 * product sells and nothing here could put back. Only with the lock, when nothing downloads. The seller's own files are
 * never removed, only ones this part put into its own folders.
 */
function signet_bridge_rel_sweep( $state ) {
	$base  = wp_upload_dir( null, false )['basedir'] . '/' . signet_bridge_rel_base() . '/';
	$known = array_map( 'basename', array_filter( wp_list_pluck( $state['cards'], 'pending' ) ) );
	foreach ( glob( $base . 'signet-pending/*.zip' ) ?: array() as $path ) {
		if ( ! in_array( basename( $path ), $known, true ) ) {
			wp_delete_file( $path );
		}
	}
	$keep = array();
	foreach ( array_merge( $state['done'], array_values( $state['cards'] ) ) as $d ) {
		foreach ( $d['journal'] ?? array() as $j ) {
			$keep[] = basename( dirname( $j['new'] ) );
			$keep[] = basename( dirname( $j['old'] ) );
		}
	}
	foreach ( glob( $base . 'signet/*/*.zip' ) ?: array() as $path ) {
		if ( ! in_array( basename( dirname( $path ) ), $keep, true ) && filemtime( $path ) < time() - DAY_IN_SECONDS ) {
			signet_bridge_rel_forget( $path );
		}
	}
}

/** Downloads a release's package. The name of the waiting file, or WP_Error: then nothing is left behind. */
function signet_bridge_rel_fetch( $release ) {
	$dir = signet_bridge_rel_dir( 'signet-pending' );
	if ( '' === $dir ) {
		return new WP_Error( 'disk', __( 'The uploads folder can not be written to.', 'signet-bridge' ) );
	}
	$size = (int) $release['size'];
	$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $size <= 0 || $size > 1024 * MB_IN_BYTES || ( false !== $free && $free < 2 * $size + 50 * MB_IN_BYTES ) ) {
		return new WP_Error( 'disk', __( 'The package is too big for the space on this server.', 'signet-bridge' ) );
	}
	$name = strtolower( wp_generate_password( 32, false ) ) . '.zip';
	$path = $dir . '/' . $name;
	$res  = signet_bridge_rel_package( $release, array(
		'timeout'             => SIGNET_BRIDGE_REL_LOCK - 300,
		'stream'              => true,
		'filename'            => $path,
		'limit_response_size' => $size + 1,
	) );
	if ( is_wp_error( $res ) || ! signet_bridge_rel_is( $path, $release ) ) {
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
		return is_wp_error( $res ) ? $res : new WP_Error( 'hash', __( 'The download was not the file Signet has.', 'signet-bridge' ) );
	}
	return $name;
}

/**
 * Is this file, byte for byte, the package Signet stores? Quick, for the screen only: the same size and untouched since
 * it was checked. The click always reads it in full.
 */
function signet_bridge_rel_is( $path, $release, $quick = false ) {
	clearstatcache( true, $path );
	if ( '' === $path || ! is_file( $path ) || filesize( $path ) !== (int) $release['size'] ) {
		return false;
	}
	if ( $quick && ! empty( $release['mtime'] ) && filemtime( $path ) === (int) $release['mtime'] ) {
		return true;
	}
	return preg_match( '/^[0-9a-f]{64}$/', (string) $release['sha256'] )
		&& hash_equals( (string) $release['sha256'], (string) hash_file( 'sha256', $path ) );
}

/** Removes a file of ours and its folder. Only inside our own folder, and never while a product holds it. */
function signet_bridge_rel_forget( $path ) {
	$ours = signet_bridge_rel_dir( 'signet' );
	$used = signet_bridge_rel_held( '/signet/' . basename( dirname( $path ) ) . '/' );
	if ( '' !== $ours && ! $used && is_file( $path ) && realpath( dirname( $path, 2 ) ) === realpath( $ours ) ) {
		wp_delete_file( $path );
		@unlink( dirname( $path ) . '/index.html' ); // phpcs:ignore
		@rmdir( dirname( $path ) ); // phpcs:ignore
	}
}

/* ---- the checks ----------------------------------------------------------- */

/** Something from a file or from Signet, shown as code. */
function signet_bridge_rel_code( $text ) {
	return '<code>' . esc_html( $text ) . '</code>';
}

/**
 * The SHA-256 of what was published here by a click and is still the download of every product, or ''. Two files under
 * one number (deleted in Signet and uploaded again) are told apart with it.
 */
function signet_bridge_rel_published( $state, $slug, $targets ) {
	$last = signet_bridge_rel_last( $state, $slug );
	if ( ! $last || ! $targets ) {
		return '';
	}
	$ours = array();
	foreach ( $last as $d ) {
		$ours = array_merge( $ours, array_values( wp_list_pluck( $d['journal'], 'new' ) ) );
	}
	return array_diff( wp_list_pluck( $targets, 'file' ), $ours ) ? '' : (string) reset( $last )['sha256'];
}

/** Does this card replace another file of the same number, published here before? */
function signet_bridge_rel_again( $state, $card, $targets ) {
	$sha = signet_bridge_rel_published( $state, $card['slug'], $targets );
	return '' !== $sha && $sha !== $card['sha256'] && signet_bridge_rel_oldest( $targets ) === $card['version'];
}

/**
 * Everything that has to be true before the button works, asked again on the click. Each entry: is it true, what was
 * asked, and the answer in words (escaped, with code tags).
 */
function signet_bridge_rel_checks( $card, $targets, $quick = false ) {
	$path   = signet_bridge_rel_pending( $card );
	$ours   = signet_bridge_rel_is( $path, $card, $quick );
	$checks = array( array(
		$ours,
		__( 'The file is Signet\'s', 'signet-bridge' ),
		$ours
			/* translators: 1: the start and end of a hash, 2: a file size. */
			? sprintf( esc_html__( 'SHA-256 %1$s, %2$s, downloaded over your own connection', 'signet-bridge' ), signet_bridge_rel_code( substr( $card['sha256'], 0, 8 ) . '…' . substr( $card['sha256'], -4 ) ), esc_html( size_format( $card['size'], 2 ) ) )
			: esc_html__( 'The waiting file is not the one Signet stores. Look again to download it once more.', 'signet-bridge' ),
	) );
	$zip     = $ours ? signet_bridge_rel_zip( $path ) : new WP_Error( 'zip', __( 'it was not read', 'signet-bridge' ) );
	$good    = signet_bridge_rel_good( $targets );
	$folders = array_unique( wp_list_pluck( $good, 'folder' ) );
	$kinds   = array_unique( wp_list_pluck( $good, 'kind' ) );
	$same    = ! is_wp_error( $zip ) && array( $zip['folder'] ) === array_values( $folders ) && array( $zip['kind'] ) === array_values( $kinds );
	if ( is_wp_error( $zip ) ) {
		/* translators: %s: what is wrong with the ZIP. */
		$said = sprintf( esc_html__( 'The package can not be read: %s', 'signet-bridge' ), esc_html( $zip->get_error_message() ) );
	} elseif ( $same ) {
		/* translators: %s: a folder name. */
		$said = sprintf( esc_html__( 'Folder %s, the same as the file in your store now', 'signet-bridge' ), signet_bridge_rel_code( $zip['folder'] ) );
	} else {
		/* translators: 1: a folder name, 2: a folder name or several. */
		$said = sprintf( esc_html__( 'The ZIP holds %1$s, your store sells %2$s', 'signet-bridge' ), signet_bridge_rel_code( $zip['folder'] ), $folders ? implode( ', ', array_map( 'signet_bridge_rel_code', $folders ) ) : esc_html__( 'nothing yet', 'signet-bridge' ) );
	}
	$checks[] = array( $same, ! is_wp_error( $zip ) && 'wp-theme' === $zip['kind'] ? __( 'It is this theme', 'signet-bridge' ) : __( 'It is this plugin', 'signet-bridge' ), $said );
	if ( ! is_wp_error( $zip ) ) {
		$checks[] = array(
			$zip['version'] === $card['version'],
			__( 'Version inside', 'signet-bridge' ),
			/* translators: 1: a file name, 2: a version. */
			sprintf( esc_html__( '%1$s says Version: %2$s', 'signet-bridge' ), signet_bridge_rel_code( $zip['file'] ), esc_html( $zip['version'] ) ),
		);
	}
	$versions = array_unique( wp_list_pluck( $good, 'version' ) );
	$behind   = array_filter( $versions, function ( $v ) use ( $card ) {
		return version_compare( $card['version'], $v, '>' );
	} );
	$ahead    = array_filter( $versions, function ( $v ) use ( $card ) {
		return version_compare( $card['version'], $v, '<' );
	} );
	$again    = signet_bridge_rel_again( signet_bridge_rel_state(), $card, $targets );
	if ( $again ) {
		/* translators: %s: a version. */
		$said = sprintf( esc_html__( 'Signet has another file under %s than the one published here', 'signet-bridge' ), esc_html( $card['version'] ) );
	} elseif ( $versions ) {
		/* translators: %s: a version or several. */
		$said = sprintf( esc_html__( 'Your store has %s', 'signet-bridge' ), esc_html( implode( ', ', $versions ) ) );
	} else {
		$said = esc_html__( 'Your store has no version to compare with', 'signet-bridge' );
	}
	$checks[] = array( ( $behind || $again ) && ! $ahead, __( 'Newer than your store', 'signet-bridge' ), $said );
	$all      = count( $targets ) === count( $good ) && $good;
	$checks[] = array(
		$all,
		__( 'Every plan gets it', 'signet-bridge' ),
		$all
			/* translators: 1: a number, 2: the same number. */
			? esc_html( sprintf( _n( '%1$d of %2$d product holds one ZIP, and that one is replaced', '%1$d of %2$d products hold one ZIP, and that one is replaced', count( $targets ), 'signet-bridge' ), count( $good ), count( $targets ) ) )
			: implode( '. ', array_map( function ( $t ) {
				/* translators: 1: a product or variation, 2: what is wrong with it. */
				return esc_html( sprintf( __( '%1$s %2$s', 'signet-bridge' ), $t['name'], $t['error'] ) );
			}, array_diff_key( $targets, $good ) ) ),
	);
	return $checks;
}

function signet_bridge_rel_passed( $checks ) {
	foreach ( $checks as $c ) {
		if ( ! $c[0] ) {
			return false;
		}
	}
	return true;
}

/* ---- looking -------------------------------------------------------------- */

add_action( 'signet_bridge_releases_look', function () {
	if ( signet_bridge_rel_state()['on'] ) {
		signet_bridge_rel_look();
		return;
	}
	// Off, and still something to finish: no request is sent.
	$lock = true === signet_bridge_rel_ready() ? signet_bridge_rel_lock() : '';
	if ( '' !== $lock ) {
		signet_bridge_rel_recover();
		signet_bridge_rel_unlock( $lock );
		signet_bridge_rel_schedule();
	}
} );

/**
 * Asks Signet about every product this store sells, and makes, keeps or closes the cards. True, or WP_Error. By hand
 * ("Look now") also what was put aside or put back is shown again, and a download that failed is tried at once.
 */
function signet_bridge_rel_look( $by_hand = false ) {
	$ready = signet_bridge_rel_ready();
	if ( true !== $ready ) {
		return $ready;
	}
	$lock = signet_bridge_rel_lock();
	if ( '' === $lock ) {
		return signet_bridge_rel_busy();
	}
	signet_bridge_rel_no_limit();
	$who = signet_bridge_rel_who();
	signet_bridge_rel_sweep( signet_bridge_rel_recover() );
	$began = signet_bridge_rel_begin(); // a platform that learns the map from Signet asks here, once: null, or why it failed
	$sold = signet_bridge_rel_products();
	signet_bridge_rel_change( function ( $s ) use ( $sold, $by_hand ) {
		foreach ( array_diff_key( $s['cards'], $sold ) as $slug => $card ) {
			if ( empty( $card['journal'] ) ) {
				signet_bridge_rel_drop( $card );
				unset( $s['cards'][ $slug ] );
			}
		}
		$s['versions'] = array_intersect_key( $s['versions'], $sold );
		$s['files']    = array_intersect_key( $s['files'], $sold );
		$s['skip']     = $by_hand ? array() : $s['skip'];
		return $s;
	} );
	$error = $began;
	$asked = 0;
	foreach ( $sold as $slug => $ids ) {
		$slug = (string) $slug; // PHP makes a number of a key that is all digits
		if ( $asked >= 15 ) {
			sleep( 1 ); // a store with many products stays below the server's limit
		}
		if ( ! signet_bridge_rel_still( $lock ) || signet_bridge_rel_who() !== $who ) {
			signet_bridge_rel_unlock( $lock );
			return signet_bridge_rel_busy();
		}
		$said = signet_bridge_rel_said( $slug );
		if ( is_wp_error( $said ) && 'signet_unknown' !== $said->get_error_code() ) {
			$error = $said;
			if ( in_array( $said->get_error_code(), array( 'signet_code', 'signet_said' ), true ) ) {
				++$asked;
				continue; // this product's answer is wrong, the next one's may be right
			}
			break; // denied, unreachable, too many requests, no key: the next answer would be the same
		}
		++$asked;
		$targets = signet_bridge_rel_targets( $ids );
		$card    = is_wp_error( $said ) ? null : signet_bridge_rel_consider( signet_bridge_rel_state(), $slug, $said, $targets, $by_hand );
		if ( ! signet_bridge_rel_still( $lock ) || signet_bridge_rel_who() !== $who ) {
			signet_bridge_rel_unlock( $lock );
			return signet_bridge_rel_busy(); // what it downloaded is swept by the next look
		}
		// Written after each product: a download may take long, and PHP may be stopped.
		signet_bridge_rel_change( function ( $s ) use ( $slug, $card, $targets ) {
			$old = $s['cards'][ $slug ] ?? null;
			if ( $old && ! empty( $old['journal'] ) ) {
				return $s; // not put back yet: that comes first
			}
			if ( $old && ( ! $card || $old['pending'] !== $card['pending'] ) ) {
				signet_bridge_rel_drop( $old );
			}
			unset( $s['cards'][ $slug ] );
			if ( $card ) {
				$s['cards'][ $slug ] = $card;
			}
			$oldest                 = signet_bridge_rel_oldest( $targets );
			$s['versions'][ $slug ] = $oldest;
			$s['files'][ $slug ]    = signet_bridge_rel_published( $s, $slug, $targets );
			$s['versions']          = array_filter( $s['versions'], 'strlen' );
			$s['files']             = array_filter( $s['files'], 'strlen' );
			return $s;
		} );
	}
	if ( ! signet_bridge_rel_still( $lock ) || signet_bridge_rel_who() !== $who ) {
		signet_bridge_rel_unlock( $lock );
		return signet_bridge_rel_busy();
	}
	$denied = $error && 'signet_denied' === $error->get_error_code();
	$later  = $error && in_array( $error->get_error_code(), array( 'signet_down', 'signet_busy' ), true ); // it was said that it is tried again
	$state  = signet_bridge_rel_change( function ( $s ) use ( $error, $denied, $later, $asked ) {
		$s['looked'] = time();
		$s['error']  = $error ? $error->get_error_message() : '';
		if ( wp_list_filter( $s['done'], array( 'undoing' => true ) ) ) {
			$s['error'] = __( 'A "Put back" could not be finished. It is tried again with every look. The log has the details.', 'signet-bridge' );
		}
		$s['on']     = $denied ? false : ( $asked > 0 || $later || $s['on'] );
		foreach ( $denied ? $s['cards'] : array() as $slug => $card ) {
			if ( empty( $card['journal'] ) ) {
				signet_bridge_rel_drop( $card );
				unset( $s['cards'][ $slug ] );
			}
		}
		return $s;
	} );
	signet_bridge_rel_schedule();
	if ( $asked && ! $denied ) {
		signet_bridge_rel_report( $state );
	}
	signet_bridge_rel_unlock( $lock );
	return $error ? $error : true;
}

/** One product: the card it gets or keeps, or null. Downloads the package when it has to. */
function signet_bridge_rel_consider( $state, $slug, $said, $targets, $by_hand ) {
	$old     = $state['cards'][ $slug ] ?? null;
	$release = is_array( $said['release'] ) ? $said['release'] : null;
	if ( ! $release || ! in_array( $said['type'] ?? '', array( 'wp-plugin', 'wp-theme' ), true ) || ! array_filter( wp_list_pluck( $targets, 'download' ), 'strlen' ) ) { // a file's key may be 0
		return null; // no release, not a plugin or theme, or no file here to replace
	}
	if ( $old && ! empty( $old['journal'] ) ) {
		return $old; // a publish that could not be put back yet: nothing else until it is
	}
	if ( signet_bridge_rel_unfinished( $state, $slug ) ) {
		return null; // finishing a "Put back" later would take back what is published now
	}
	$card   = array(
		'slug'    => $slug,
		'name'    => sanitize_text_field( (string) ( $said['name'] ?? $slug ) ),
		'version' => sanitize_text_field( (string) $release['version'] ),
		'id'      => (int) $release['id'],
		'size'    => (int) $release['size'],
		'sha256'  => strtolower( (string) $release['sha256'] ),
		'notes'   => array_slice( array_map( 'sanitize_text_field', array_filter( (array) ( $release['notes'] ?? array() ), 'is_string' ) ), 0, 20 ),
		'from'    => signet_bridge_rel_oldest( $targets ),
		'at'      => time(),
		'pending' => '',
		'mtime'   => 0,
		'error'   => '',
		'note'    => '', // what happened to it before, such as a publish that was cut off
	);
	$good   = signet_bridge_rel_good( $targets );
	$sold   = $good && count( $good ) === count( $targets ) && version_compare( $card['from'], $card['version'], '>=' );
	if ( ( $sold && ! signet_bridge_rel_again( $state, $card, $targets ) ) || ( $state['skip'][ $slug ] ?? null ) === $card['sha256'] ) {
		return null; // sold here already, or put aside
	}
	$same = $old && (int) $old['id'] === $card['id'] && $old['sha256'] === $card['sha256'];
	if ( $same ) {
		$card['note'] = $old['note'];
	}
	if ( $same && signet_bridge_rel_is( signet_bridge_rel_pending( $old ), $card ) ) {
		$card = array_merge( $card, array( 'pending' => $old['pending'], 'at' => $old['at'] ) );
		return array_merge( $card, array( 'mtime' => (int) filemtime( signet_bridge_rel_pending( $card ) ) ) );
	}
	if ( $same && '' !== $old['error'] && ! $by_hand && $old['at'] > time() - DAY_IN_SECONDS ) {
		return array_merge( $card, array( 'error' => $old['error'], 'at' => $old['at'] ) ); // not 60 MB again every hour
	}
	/* translators: %s: what went wrong. */
	$again = __( '%s It is tried again tomorrow, or now with "Look now".', 'signet-bridge' );
	// Written down before: a server that stops PHP in the middle of a big download would be asked for it every hour.
	signet_bridge_rel_change( function ( $s ) use ( $slug, $card, $old, $again ) {
		if ( $old ) {
			signet_bridge_rel_drop( $old );
		}
		$s['cards'][ $slug ] = array_merge( $card, array( 'error' => sprintf( $again, __( 'The download was cut off.', 'signet-bridge' ) ) ) );
		return $s;
	} );
	$file = signet_bridge_rel_fetch( $card );
	if ( is_wp_error( $file ) ) {
		$card['error'] = sprintf( $again, $file->get_error_message() );
	} else {
		$card['pending'] = $file;
		$card['mtime']   = (int) filemtime( signet_bridge_rel_pending( $card ) );
		signet_bridge_rel_log( sprintf( '%s %s downloaded and waiting (SHA-256 %s).', $slug, $card['version'], $card['sha256'] ) );
	}
	return $card;
}

/** Hourly while it is on or something has to be finished, and otherwise not at all. */
function signet_bridge_rel_schedule() {
	$state = signet_bridge_rel_state();
	if ( ! $state['on'] && ! signet_bridge_rel_unfinished( $state ) ) {
		wp_clear_scheduled_hook( 'signet_bridge_releases_look' );
	} elseif ( ! wp_next_scheduled( 'signet_bridge_releases_look' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'signet_bridge_releases_look' );
	}
}

function signet_bridge_rel_off() {
	signet_bridge_rel_change( function ( $s ) {
		foreach ( $s['cards'] as $slug => $card ) {
			if ( empty( $card['journal'] ) ) {
				signet_bridge_rel_drop( $card );
				unset( $s['cards'][ $slug ] );
			}
		}
		$s['on'] = false;
		return $s;
	} );
	signet_bridge_rel_schedule();
}

/* ---- publishing and putting back ------------------------------------------- */

/** Puts every product of a journal back to what it had, as far as it still has what we gave it. How many could not be. */
function signet_bridge_rel_back( $journal ) {
	$failed = 0;
	foreach ( array_reverse( $journal, true ) as $id => $j ) {
		if ( signet_bridge_rel_now( $id, $j['download'] ) !== $j['new'] ) {
			continue; // not changed yet, changed by someone else since (theirs), or gone
		}
		$done = '' === signet_bridge_rel_path( $j['old'] )
			? new WP_Error( 'path', __( 'the file from before is no longer on this server. Give the product a file yourself', 'signet-bridge' ) )
			: signet_bridge_rel_set( $id, $j['download'], $j['old_label'], $j['old'], $j['new'] );
		// A hook may throw after the file was stored: then it is back all the same.
		if ( is_wp_error( $done ) && signet_bridge_rel_now( $id, $j['download'] ) === $j['new'] ) {
			++$failed;
			signet_bridge_rel_log( sprintf( 'Product %d could not be put back: %s', $id, $done->get_error_message() ), 'error' );
		}
	}
	return $failed;
}

function signet_bridge_rel_stuck( $failed ) {
	/* translators: %d: how many products. */
	return sprintf( _n( 'It was cut off or failed, and %d product could not be put back. It is tried again with every look. The log has the details.', 'It was cut off or failed, and %d products could not be put back. It is tried again with every look. The log has the details.', $failed, 'signet-bridge' ), $failed );
}

/**
 * What a run left that was cut off (PHP stopped, server restarted): a publish is put back, a "Put back" is finished.
 * With the lock only. What can't be done yet stays written down for the next time.
 */
function signet_bridge_rel_recover() {
	$state = signet_bridge_rel_state();
	foreach ( $state['cards'] as $slug => $card ) {
		if ( empty( $card['journal'] ) ) {
			continue;
		}
		$failed = signet_bridge_rel_back( $card['journal'] );
		signet_bridge_rel_log( sprintf( 'The publish of %s %s was cut off. %s', $slug, $card['version'], $failed ? $failed . ' could not be put back.' : 'Everything was put back.' ), $failed ? 'error' : 'warning' );
		$state = signet_bridge_rel_change( function ( $s ) use ( $slug, $failed ) {
			if ( ! $failed ) {
				unset( $s['cards'][ $slug ]['journal'] );
			}
			$s['cards'][ $slug ]['note'] = $failed ? signet_bridge_rel_stuck( $failed ) : __( 'The last publish was cut off, and everything was put back.', 'signet-bridge' );
			return $s;
		} );
	}
	foreach ( array_unique( wp_list_pluck( wp_list_filter( $state['done'], array( 'undoing' => true ) ), 'slug' ) ) as $slug ) {
		signet_bridge_rel_undoing( $slug );
		$state = signet_bridge_rel_state();
	}
	return $state;
}

/**
 * The click: Signet is asked once more whether it still offers this release, every check is made again, then the new
 * file takes the old one's place on every product, or on none.
 */
function signet_bridge_rel_publish( $slug, $sha256 ) {
	$lock = signet_bridge_rel_lock();
	if ( '' === $lock ) {
		return signet_bridge_rel_busy();
	}
	signet_bridge_rel_no_limit();
	signet_bridge_rel_recover();
	$done = signet_bridge_rel_publish_locked( $lock, $slug, $sha256 );
	signet_bridge_rel_unlock( $lock );
	if ( ! is_wp_error( $done ) ) {
		signet_bridge_rel_report( signet_bridge_rel_state() );
	}
	return $done;
}

/** What a buyer sees as the file's name: the number in it becomes the new one, and a name that is the file's follows it. */
function signet_bridge_rel_label( $label, $old, $new, $from, $to ) {
	if ( in_array( $label, array( basename( $old ), basename( (string) wp_parse_url( $old, PHP_URL_PATH ) ) ), true ) ) {
		return basename( $new );
	}
	return '' === $from ? $label : (string) preg_replace( '/(?<![\w.])(v?)' . preg_quote( $from, '/' ) . '(?!\w)(?!\.\d)/i', '${1}' . $to, $label );
}

function signet_bridge_rel_publish_locked( $lock, $slug, $sha256 ) {
	$state = signet_bridge_rel_state();
	$card  = $state['cards'][ $slug ] ?? null;
	if ( ! $card || '' === $sha256 || $card['sha256'] !== $sha256 ) {
		return new WP_Error( 'card', __( 'That release no longer waits here. Nothing was changed.', 'signet-bridge' ) );
	}
	if ( ! empty( $card['journal'] ) ) {
		return new WP_Error( 'card', $card['note'] );
	}
	if ( signet_bridge_rel_unfinished( $state, $slug ) ) {
		return new WP_Error( 'card', __( 'A "Put back" of this product is not finished yet. Nothing was changed.', 'signet-bridge' ) );
	}
	// Paused, deleted or blocked since the look? Or the permission taken away?
	$said = signet_bridge_rel_said( $slug, true ); // asked now: what the last look heard may be old
	if ( is_wp_error( $said ) ) {
		/* translators: %s: what went wrong. */
		return new WP_Error( 'asked', sprintf( __( 'Signet has to say that it still offers this release. %s Nothing was changed.', 'signet-bridge' ), $said->get_error_message() ) );
	}
	if ( ! is_array( $said['release'] ) || (int) $said['release']['id'] !== $card['id'] || strtolower( (string) $said['release']['sha256'] ) !== $sha256 ) {
		return new WP_Error( 'asked', __( 'Signet no longer offers this release, so nothing was changed. Look again.', 'signet-bridge' ) );
	}
	// The map may have changed since the look: what is sold now decides.
	$sold    = signet_bridge_rel_products();
	$targets = signet_bridge_rel_targets( $sold[ $slug ] ?? array() );
	if ( ! signet_bridge_rel_passed( signet_bridge_rel_checks( $card, $targets ) ) ) {
		return new WP_Error( 'checks', __( 'A check no longer passes, so nothing was changed. The card says which.', 'signet-bridge' ) );
	}
	$again   = signet_bridge_rel_again( $state, $card, $targets );
	$uploads = wp_upload_dir( null, false );
	$sub     = 'signet/' . strtolower( wp_generate_password( 32, false ) ); // not to be guessed where a server ignores .htaccess
	$name    = sanitize_file_name( preg_replace( '/[^A-Za-z0-9._-]/', '', reset( $targets )['folder'] . '-' . $card['version'] ) . '.zip' );
	$url     = esc_url_raw( $uploads['baseurl'] . '/' . signet_bridge_rel_base() . '/' . $sub . '/' . $name ); // as the store keeps it
	$served  = signet_bridge_rel_approved( $url );
	if ( true !== $served ) {
		return $served;
	}
	$dir = signet_bridge_rel_dir( $sub );
	$to  = $dir . '/' . $name;
	if ( '' === $dir || ! @copy( signet_bridge_rel_pending( $card ), $to ) || ! signet_bridge_rel_is( $to, $card ) || signet_bridge_rel_path( $url ) !== realpath( $to ) ) {
		signet_bridge_rel_forget( $to );
		return new WP_Error( 'copy', __( 'The file could not be put into the uploads folder. Nothing was changed.', 'signet-bridge' ) );
	}
	$journal = array();
	foreach ( $targets as $id => $t ) {
		if ( $again || version_compare( $card['version'], $t['version'], '>' ) ) {
			$journal[ $id ] = array(
				'download'  => $t['download'],
				'old'       => $t['file'],
				'new'       => $url,
				'old_label' => $t['label'],
				'label'     => signet_bridge_rel_label( $t['label'], $t['file'], $url, $t['version'], $card['version'] ),
				'version'   => $t['version'],
			);
		}
	}
	// The journal first: a run that is cut off between two products can be put back. Only when it was really written.
	signet_bridge_rel_change( function ( $s ) use ( $slug, $journal ) {
		if ( isset( $s['cards'][ $slug ] ) ) { // gone when the key was changed this very moment
			$s['cards'][ $slug ]['journal'] = $journal;
			$s['cards'][ $slug ]['note']    = '';
		}
		return $s;
	} );
	$state = signet_bridge_rel_state();
	if ( ( $state['cards'][ $slug ]['journal'] ?? null ) !== $journal ) {
		signet_bridge_rel_forget( $to );
		return new WP_Error( 'journal', __( 'The database did not keep what was about to be changed. Nothing was changed.', 'signet-bridge' ) );
	}
	signet_bridge_rel_schedule(); // whoever finds it cut off puts it back
	$user = wp_get_current_user();
	$fail = function ( $why ) use ( $slug, $card, $journal, $to ) {
		$failed = signet_bridge_rel_back( $journal );
		$note   = $failed ? signet_bridge_rel_stuck( $failed ) : $why . ' ' . __( 'Every product has its old file again.', 'signet-bridge' );
		signet_bridge_rel_change( function ( $s ) use ( $slug, $note, $failed ) {
			if ( ! $failed ) {
				unset( $s['cards'][ $slug ]['journal'] );
			}
			$s['cards'][ $slug ]['note'] = $note;
			return $s;
		} );
		signet_bridge_rel_log( sprintf( '%s %s was not published. %s', $slug, $card['version'], $why ), 'error' );
		if ( ! $failed ) {
			signet_bridge_rel_forget( $to );
		}
		return new WP_Error( 'failed', $note );
	};
	foreach ( $journal as $id => $j ) {
		if ( ! signet_bridge_rel_still( $lock ) ) {
			return signet_bridge_rel_busy(); // another run has it now, and puts this one back: nothing more from here
		}
		$one = signet_bridge_rel_set( $id, $j['download'], $j['label'], $j['new'], $j['old'] );
		if ( is_wp_error( $one ) ) {
			/* translators: 1: a product or variation, 2: what went wrong. */
			return $fail( sprintf( __( '%1$s: %2$s.', 'signet-bridge' ), $targets[ $id ]['name'], $one->get_error_message() ) );
		}
		signet_bridge_rel_log( sprintf( '%s %s is the download of product %d (was %s), by user %d.', $slug, $card['version'], $id, $j['version'], $user->ID ) );
	}
	signet_bridge_rel_change( function ( $s ) use ( $slug, $card, $journal, $user ) {
		unset( $s['cards'][ $slug ] );
		array_unshift( $s['done'], array(
			'slug'    => $card['slug'],
			'name'    => $card['name'],
			'version' => $card['version'],
			'id'      => $card['id'],
			'sha256'  => $card['sha256'],
			'from'    => $card['from'],
			'at'      => time(),
			'by'      => $user->display_name,
			'journal' => $journal,
			'undone'  => 0,
			'undoing' => false,
		) );
		return $s;
	} );
	if ( isset( signet_bridge_rel_state()['cards'][ $slug ] ) ) { // the next look would put back what was said to be published
		return $fail( __( 'The database did not keep that it was published.', 'signet-bridge' ) );
	}
	signet_bridge_rel_drop( $card );
	signet_bridge_rel_remember( $slug );
	return true;
}

/** Writes down what the products of one Signet product sell now, for Signet's release page. */
function signet_bridge_rel_remember( $slug ) {
	$sold    = signet_bridge_rel_products();
	$targets = signet_bridge_rel_targets( $sold[ $slug ] ?? array() );
	signet_bridge_rel_change( function ( $s ) use ( $slug, $targets ) {
		$s['versions'][ $slug ] = signet_bridge_rel_oldest( $targets );
		$s['files'][ $slug ]    = signet_bridge_rel_published( $s, $slug, $targets );
		$s['versions']          = array_filter( $s['versions'], 'strlen' );
		$s['files']             = array_filter( $s['files'], 'strlen' );
		return $s;
	} );
	return $targets;
}

/**
 * What "Put back" would put back: the last release published here for that product, with every click that published it
 * (a second one for a product added later). Null when there is none, or it was put back already.
 */
function signet_bridge_rel_last( $state, $slug ) {
	$first = null;
	$all   = array();
	foreach ( $state['done'] as $i => $d ) {
		if ( $d['slug'] !== (string) $slug ) {
			continue;
		}
		$first = null === $first ? $d : $first;
		if ( $d['sha256'] !== $first['sha256'] || ! empty( $d['undone'] ) ) {
			break;
		}
		$all[ $i ] = $d;
	}
	return $all ? $all : null;
}

/** Puts the version before back, on every product that still has the one published here. A sentence, or WP_Error. */
function signet_bridge_rel_undo( $slug, $sha256 ) {
	$lock = signet_bridge_rel_lock();
	if ( '' === $lock ) {
		return signet_bridge_rel_busy();
	}
	signet_bridge_rel_no_limit();
	signet_bridge_rel_recover();
	$done = signet_bridge_rel_undo_locked( $slug, $sha256 );
	signet_bridge_rel_unlock( $lock );
	signet_bridge_rel_report( signet_bridge_rel_state() );
	return $done;
}

function signet_bridge_rel_undo_locked( $slug, $sha256 ) {
	$last = signet_bridge_rel_last( signet_bridge_rel_state(), $slug );
	if ( ! $last || '' === $sha256 || reset( $last )['sha256'] !== $sha256 ) {
		return new WP_Error( 'undo', __( 'That can no longer be put back. Nothing was changed.', 'signet-bridge' ) );
	}
	$some = false;
	$seen = array();
	foreach ( $last as $d ) {
		foreach ( array_diff_key( $d['journal'], $seen ) as $id => $j ) { // the last click on a product decides
			$seen[ $id ] = true;
			$now         = signet_bridge_rel_now( $id, $j['download'] );
			if ( null === $now || $now === $j['old'] ) {
				continue; // gone, or it has the old file already
			}
			if ( $now !== $j['new'] ) {
				return new WP_Error( 'undo', __( 'A product has another file since, so nothing was changed. Put the old file back on the product itself.', 'signet-bridge' ) );
			}
			if ( '' === signet_bridge_rel_path( $j['old'] ) ) {
				return new WP_Error( 'undo', __( 'The file from before is no longer on this server, so nothing was changed.', 'signet-bridge' ) );
			}
			$some = true;
		}
	}
	if ( ! $some ) {
		return new WP_Error( 'undo', __( 'Every product has its old file already, or is gone.', 'signet-bridge' ) );
	}
	// Written down first, so that a run that is cut off is finished by the next.
	signet_bridge_rel_change( function ( $s ) use ( $last ) {
		foreach ( array_keys( $last ) as $i ) {
			$s['done'][ $i ]['undoing'] = true;
		}
		return $s;
	} );
	signet_bridge_rel_schedule();
	$done = signet_bridge_rel_undoing( $slug );
	signet_bridge_rel_schedule();
	return $done;
}

/** Does, or finishes, what is marked as being put back. */
function signet_bridge_rel_undoing( $slug ) {
	$state  = signet_bridge_rel_state();
	$marked = array_filter( $state['done'], function ( $d ) use ( $slug ) {
		return $d['slug'] === $slug && ! empty( $d['undoing'] );
	} );
	if ( ! $marked ) {
		return new WP_Error( 'undo', __( 'The database did not keep what was about to be changed. Nothing was changed.', 'signet-bridge' ) );
	}
	$failed = 0;
	foreach ( $marked as $d ) { // the newest first, as they were put on
		$failed += signet_bridge_rel_back( $d['journal'] );
	}
	if ( $failed ) {
		signet_bridge_rel_remember( $slug );
		signet_bridge_rel_change( function ( $s ) use ( $failed ) {
			$s['error'] = signet_bridge_rel_stuck( $failed );
			return $s;
		} );
		return new WP_Error( 'undo', signet_bridge_rel_stuck( $failed ) );
	}
	$first = reset( $marked );
	signet_bridge_rel_change( function ( $s ) use ( $slug, $first ) {
		foreach ( $s['done'] as $i => $d ) {
			if ( $d['slug'] === $slug && ! empty( $d['undoing'] ) ) {
				$s['done'][ $i ]['undoing'] = false;
				$s['done'][ $i ]['undone']  = time();
			}
		}
		// What was put back is not offered again by itself: the next release is.
		$s['skip'][ $slug ] = $first['sha256'];
		return $s;
	} );
	$olds  = array();
	foreach ( $marked as $d ) {
		$olds = array_merge( $olds, array_values( wp_list_pluck( $d['journal'], 'old' ) ) );
	}
	$still = array();
	foreach ( signet_bridge_rel_remember( $slug ) as $t ) {
		if ( $t['version'] === $first['version'] && ! in_array( $t['file'], $olds, true ) ) {
			$still[] = $t['name'];
		}
	}
	signet_bridge_rel_log( sprintf( '%s %s was put back to %s by user %d.', $slug, $first['version'], $first['from'], get_current_user_id() ) );
	return $still
		/* translators: 1: a version, 2: products or variations. */
		? sprintf( __( 'The version before is back. Not changed, because %1$s came there another way: %2$s.', 'signet-bridge' ), $first['version'], implode( ', ', $still ) )
		: __( 'The version before is back.', 'signet-bridge' );
}

/** "Not now": this file isn't offered again, the next release is. */
function signet_bridge_rel_skip( $slug, $sha256 ) {
	$lock = signet_bridge_rel_lock();
	if ( '' === $lock ) {
		return signet_bridge_rel_busy();
	}
	signet_bridge_rel_recover();
	signet_bridge_rel_change( function ( $s ) use ( $slug, $sha256 ) {
		$card = $s['cards'][ $slug ] ?? null;
		if ( $card && $card['sha256'] === $sha256 && empty( $card['journal'] ) ) {
			signet_bridge_rel_drop( $card );
			unset( $s['cards'][ $slug ] );
			$s['skip'][ $slug ] = $sha256;
		}
		return $s;
	} );
	signet_bridge_rel_unlock( $lock );
	return true;
}

/* ---- the screen ------------------------------------------------------------ */

add_action( 'admin_post_signet_bridge_releases', function () {
	if ( ! current_user_can( signet_bridge_rel_cap() ) ) {
		wp_die( esc_html__( 'You are not allowed to publish releases in this store.', 'signet-bridge' ), '', array( 'response' => 403 ) );
	}
	if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		wp_die( '', '', array( 'response' => 405 ) );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked right below
	$do     = sanitize_key( $_POST['do'] ?? '' );
	$slug   = sanitize_key( $_POST['slug'] ?? '' );
	$sha256 = sanitize_key( $_POST['release'] ?? '' );
	// phpcs:enable
	check_admin_referer( "signet_rel_{$do}_{$slug}_{$sha256}" ); // for this action on this very file and no other
	if ( 'look' === $do ) {
		$done = signet_bridge_rel_look( true );
		$good = __( 'Looked. What waits for you is below.', 'signet-bridge' );
	} elseif ( 'publish' === $do ) {
		$done = signet_bridge_rel_publish( $slug, $sha256 );
		$good = __( 'Published in this store. Buyers get the new file from now on.', 'signet-bridge' );
	} elseif ( 'undo' === $do ) {
		$done = signet_bridge_rel_undo( $slug, $sha256 );
		$good = is_string( $done ) ? $done : '';
	} elseif ( 'skip' === $do ) {
		$done = signet_bridge_rel_skip( $slug, $sha256 );
		$good = __( 'Put aside. The next release comes as a new card, and "Look now" brings this one back.', 'signet-bridge' );
	} else {
		wp_die( '', '', array( 'response' => 400 ) );
	}
	set_transient( 'signet_rel_said_' . get_current_user_id(), array( ! is_wp_error( $done ), is_wp_error( $done ) ? $done->get_error_message() : $good ), 120 );
	wp_safe_redirect( signet_bridge_rel_screen() );
	exit;
} );

/** A button that posts one action on one release. */
function signet_bridge_rel_button( $do, $slug, $sha256, $label, $class = '', $disabled = false ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="swb-rel-form">
		<input type="hidden" name="action" value="signet_bridge_releases">
		<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
		<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
		<input type="hidden" name="release" value="<?php echo esc_attr( $sha256 ); ?>">
		<?php wp_nonce_field( 'signet_rel_' . $do . '_' . sanitize_key( $slug ) . '_' . sanitize_key( $sha256 ), '_wpnonce', false ); ?>
		<button type="submit" class="button <?php echo esc_attr( $class ? $class : 'swb-button-secondary' ); ?>"<?php disabled( $disabled ); ?>><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
}

function signet_bridge_rel_page() {
	$state = signet_bridge_rel_state();
	signet_bridge_rel_schedule(); // deactivated and activated again: hourly once more
	$said = get_transient( 'signet_rel_said_' . get_current_user_id() );
	delete_transient( 'signet_rel_said_' . get_current_user_id() );
	$looked = $state['looked']
		/* translators: %s: how long ago, such as "12 minutes". */
		? sprintf( __( 'Last looked %s ago', 'signet-bridge' ), human_time_diff( $state['looked'] ) )
		: __( 'Not looked yet', 'signet-bridge' );
	?>
	<div class="wrap swb-settings-wrap swb-rel">
		<div class="swb-settings-header">
			<div class="swb-settings-header-content">
				<div class="swb-settings-header-left">
					<span class="swb-settings-icon"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span></span>
					<div>
						<h1><?php esc_html_e( 'Releases', 'signet-bridge' ); ?></h1>
						<p class="swb-settings-subtitle"><?php esc_html_e( 'Published in Signet, checked here, and in your store when you say so.', 'signet-bridge' ); ?></p>
					</div>
				</div>
				<span class="swb-version-badge"><?php echo esc_html( $looked ); ?></span>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php if ( is_array( $said ) ) : ?>
			<div class="notice <?php echo $said[0] ? 'notice-success' : 'notice-error'; ?> is-dismissible"><p><?php echo esc_html( $said[1] ); ?></p></div>
		<?php endif; ?>
		<?php if ( '' !== $state['error'] && ( ! is_array( $said ) || $said[1] !== $state['error'] ) ) : ?>
			<div class="notice notice-warning"><p><?php echo esc_html( $state['error'] ); ?></p></div>
		<?php endif; ?>
		<?php
		$sold  = signet_bridge_rel_products();
		$cards = array();
		foreach ( $state['cards'] as $slug => $card ) {
			$targets = signet_bridge_rel_targets( $sold[ $slug ] ?? array() );
			$cards[] = array( $slug, $card, $targets, signet_bridge_rel_checks( $card, $targets, true ) );
		}
		// What can be published first, then by name.
		usort( $cards, function ( $a, $b ) {
			$order = (int) signet_bridge_rel_passed( $b[3] ) - (int) signet_bridge_rel_passed( $a[3] );
			return $order ? $order : strcasecmp( $a[1]['name'], $b[1]['name'] );
		} );
		foreach ( $cards as $c ) {
			signet_bridge_rel_card( ...$c );
		}
		if ( ! $cards ) :
			?>
			<section class="swb-settings-card"><div class="swb-card-body swb-rel-empty">
				<p><strong><?php echo esc_html( $state['on'] ? __( 'Nothing waits for you.', 'signet-bridge' ) : __( 'Publish a release once, in Signet.', 'signet-bridge' ) ); ?></strong></p>
				<p><?php echo esc_html( $state['on'] ? __( 'This store looks for new releases every hour. A card appears here when there is one.', 'signet-bridge' ) : signet_bridge_rel_allow() ); ?></p>
			</div></section>
		<?php endif; ?>
		<div class="swb-rel-look"><?php signet_bridge_rel_button( 'look', '', '', __( 'Look now', 'signet-bridge' ), 'swb-button-primary' ); ?></div>
		<?php if ( $state['done'] ) : ?>
			<section class="swb-settings-card">
				<div class="swb-card-header"><h2><?php esc_html_e( 'Published Here', 'signet-bridge' ); ?></h2></div>
				<div class="swb-card-body"><ul class="swb-rel-done">
					<?php
					foreach ( $state['done'] as $i => $d ) :
						$n    = count( $d['journal'] );
						$last = signet_bridge_rel_last( $state, $d['slug'] );
						?>
						<li>
							<strong><?php echo esc_html( $d['name'] . ' ' . $d['version'] ); ?></strong>
							<span><?php echo esc_html( wp_date( get_option( 'date_format' ), $d['at'] ) ); ?></span>
							<span>
								<?php
								/* translators: %s: a person's name. */
								echo esc_html( sprintf( __( 'by %s', 'signet-bridge' ), $d['by'] ) );
								?>
							</span>
							<span>
								<?php
								/* translators: %d: how many products. */
								echo esc_html( sprintf( _n( '%d product', '%d products', $n, 'signet-bridge' ), $n ) );
								?>
							</span>
							<?php
							if ( ! empty( $d['undoing'] ) ) {
								echo '<span>' . esc_html__( 'being put back', 'signet-bridge' ) . '</span>';
							} elseif ( ! empty( $d['undone'] ) ) {
								/* translators: %s: a version. */
								echo '<span>' . esc_html( sprintf( __( '%s is back', 'signet-bridge' ), $d['from'] ) ) . '</span>';
							} elseif ( $last && array_key_first( $last ) === $i ) {
								/* translators: %s: a version. */
								signet_bridge_rel_button( 'undo', $d['slug'], $d['sha256'], sprintf( __( 'Put %s back', 'signet-bridge' ), end( $last )['from'] ) );
							} else {
								echo '<span></span>';
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul></div>
			</section>
		<?php endif; ?>
	</div>
	<?php
}

function signet_bridge_rel_card( $slug, $card, $targets, $checks ) {
	$failed = count( array_filter( $checks, function ( $c ) {
		return ! $c[0];
	} ) );
	$busy   = ! empty( $card['journal'] );
	$also   = signet_bridge_rel_also( $targets );
	?>
	<section class="swb-settings-card">
		<div class="swb-card-header">
			<h2><?php echo esc_html( $card['name'] ); ?></h2>
			<?php if ( $busy ) : ?>
				<span class="swb-pill swb-pill--warning"><?php esc_html_e( 'Publishing', 'signet-bridge' ); ?></span>
			<?php elseif ( $failed ) : ?>
				<span class="swb-pill swb-pill--warning">
					<?php
					/* translators: %d: how many checks. */
					echo esc_html( sprintf( _n( '%d check failed', '%d checks failed', $failed, 'signet-bridge' ), $failed ) );
					?>
				</span>
			<?php else : ?>
				<span class="swb-pill swb-pill--on"><?php esc_html_e( 'Ready', 'signet-bridge' ); ?></span>
			<?php endif; ?>
		</div>
		<div class="swb-card-body swb-rel-grid">
			<div>
				<?php foreach ( array_filter( array( $card['note'], $card['error'] ) ) as $line ) : ?>
					<p class="swb-rel-error"><?php echo esc_html( $line ); ?></p>
				<?php endforeach; ?>
				<h3><?php esc_html_e( 'Checked', 'signet-bridge' ); ?></h3>
				<ul class="swb-rel-checks">
					<?php foreach ( $checks as $c ) : ?>
						<li class="<?php echo $c[0] ? 'is-good' : 'is-bad'; ?>">
							<span class="dashicons <?php echo $c[0] ? 'dashicons-yes' : 'dashicons-no-alt'; ?>" aria-hidden="true"></span>
							<strong><?php echo esc_html( $c[1] ); ?><span class="screen-reader-text"><?php echo esc_html( $c[0] ? __( ': yes', 'signet-bridge' ) : __( ': no', 'signet-bridge' ) ); ?></span></strong>
							<span><?php echo wp_kses( $c[2], array( 'code' => array() ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $card['notes'] ) : ?>
					<h3>
						<?php
						/* translators: %s: a version. */
						echo esc_html( sprintf( __( 'What\'s New in %s', 'signet-bridge' ), $card['version'] ) );
						?>
					</h3>
					<ul class="swb-rel-notes"><?php foreach ( $card['notes'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
				<?php endif; ?>
			</div>
			<div class="swb-rel-side">
				<p class="swb-rel-versions"><span><?php echo esc_html( $card['from'] ); ?></span> <span aria-hidden="true">&rarr;</span> <strong><?php echo esc_html( $card['version'] ); ?></strong></p>
				<?php if ( $targets ) : ?>
					<h3><?php esc_html_e( 'Becomes the Download On', 'signet-bridge' ); ?></h3>
					<ul class="swb-rel-targets"><?php foreach ( $targets as $t ) : ?><li><?php echo esc_html( $t['name'] ); ?> <span><?php echo esc_html( $t['price'] ); ?></span></li><?php endforeach; ?></ul>
				<?php endif; ?>
				<?php if ( $also ) : ?>
					<p class="swb-rel-quiet swb-rel-also">
						<?php
						/* translators: %s: products. */
						echo esc_html( sprintf( __( 'Also holds this plugin, and is not changed: %s.', 'signet-bridge' ), implode( ', ', $also ) ) );
						?>
					</p>
				<?php endif; ?>
				<div class="swb-rel-actions">
					<?php
					signet_bridge_rel_button( 'publish', $slug, $card['sha256'], __( 'Publish in this store', 'signet-bridge' ), 'swb-button-primary', $failed || $busy );
					signet_bridge_rel_button( 'skip', $slug, $card['sha256'], __( 'Not now', 'signet-bridge' ), '', $busy );
					?>
				</div>
				<p class="swb-rel-quiet"><?php echo esc_html( $busy ? __( 'Being published. If it was cut off, the next look puts everything back.', 'signet-bridge' ) : ( $failed ? __( 'Put right what failed, then look again: a new package is published in Signet, a product is set up here.', 'signet-bridge' ) : __( 'Buyers keep their download links: the new file takes the old one\'s place. Nothing else changes: no price, no text, no email.', 'signet-bridge' ) ) ); ?></p>
			</div>
		</div>
	</section>
	<?php
}
