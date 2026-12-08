<?php
/**
 * Releases into the store: what WooCommerce does its own way. The rest is includes/releases.php, the same in every
 * Signet store plugin.
 *
 * @package Signet WooCommerce Bridge
 * @since   1.4.1
 */

defined( 'ABSPATH' ) || exit;

/** True, or why this store can't take releases now. */
function signet_bridge_rel_ready() {
	return function_exists( 'wc_get_product' ) && class_exists( 'WC_Download_Handler' ) ? true : new WP_Error( 'woo', __( 'WooCommerce is not active.', 'signet-bridge' ) );
}

/** Who may look, publish and put back: a shop manager, as WooCommerce has it. */
function signet_bridge_rel_cap() {
	return 'manage_woocommerce';
}

/** The folder in uploads where WooCommerce keeps downloads from being fetched directly. */
function signet_bridge_rel_base() {
	return 'woocommerce_uploads';
}

/** The Releases screen. */
function signet_bridge_rel_screen() {
	return admin_url( 'admin.php?page=signet-bridge-releases' );
}

/** What the screen says to do before anything comes. */
function signet_bridge_rel_allow() {
	return __( 'This store then fetches it, checks it, and puts it in place of the old download when you click. It starts with "Look now", and needs "Let this store fetch releases" on this store\'s API key in Signet.', 'signet-bridge' );
}

/** Does any product hold a file whose address contains this? Unsure counts as yes: then nothing is deleted. */
function signet_bridge_rel_held( $needle ) {
	global $wpdb;
	$used = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_downloadable_files' AND meta_value LIKE %s LIMIT 1", '%' . $wpdb->esc_like( $needle ) . '%' ) );
	return (bool) $used || '' !== $wpdb->last_error;
}

/** The look's first step: WooCommerce's map is its own, there is nothing to ask. */
function signet_bridge_rel_begin() {
	return null;
}

/** The package of a release, into the file the arguments name. */
function signet_bridge_rel_package( $release, $args ) {
	return signet_bridge_rel_ask( '/v1/releases/' . (int) $release['id'] . '/package', $args );
}

// Another server or key: what it may is asked again, by hand. A look that runs meanwhile notices and writes nothing.
add_action( 'update_option_signet_bridge_server', 'signet_bridge_rel_off' );
add_action( 'update_option_signet_bridge_api_key', 'signet_bridge_rel_off' );

function signet_bridge_rel_log( $message, $level = 'info' ) {
	if ( function_exists( 'wc_get_logger' ) ) {
		wc_get_logger()->log( $level, $message, array( 'source' => 'signet-bridge-releases' ) );
	}
}

/** Which Signet and which key: a run that started with others doesn't write its result. */
function signet_bridge_rel_who() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'signet_bridge_server', 'options' );
	wp_cache_delete( 'signet_bridge_api_key', 'options' );
	return md5( get_option( 'signet_bridge_server' ) . "\n" . get_option( 'signet_bridge_api_key' ) );
}

/** One request to Signet with this store's key. Never follows a redirect: the key is for Signet only. */
function signet_bridge_rel_ask( $path, $args = array() ) {
	$server = untrailingslashit( (string) get_option( 'signet_bridge_server' ) );
	$host   = (string) wp_parse_url( $server, PHP_URL_HOST );
	$local  = in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || preg_match( '/\.(test|localhost)$/', $host );
	if ( 'https' !== wp_parse_url( $server, PHP_URL_SCHEME ) && ! $local ) {
		return new WP_Error( 'signet_http', __( 'The server URL has to start with https.', 'signet-bridge' ) );
	}
	$key = (string) get_option( 'signet_bridge_api_key' );
	if ( '' === $key ) {
		return new WP_Error( 'signet_key', __( 'No API key yet. Enter it under Settings.', 'signet-bridge' ) );
	}
	$res = wp_remote_request( $server . $path, array_merge( array(
		'method'              => 'GET',
		'timeout'             => 30,
		'redirection'         => 0,
		'limit_response_size' => MB_IN_BYTES, // an answer without an end must not fill the memory
		'headers'             => array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ),
	), $args ) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'signet_down', __( 'Signet could not be reached. It is tried again in an hour.', 'signet-bridge' ) );
	}
	$code   = (int) wp_remote_retrieve_response_code( $res );
	$said   = 200 === $code ? null : json_decode( (string) wp_remote_retrieve_body( $res ), true );
	$detail = is_array( $said ) && isset( $said['detail'] ) && is_string( $said['detail'] ) ? $said['detail'] : '';
	// Only Signet's own words count: a firewall's page with the same number says nothing about the key.
	if ( '' !== $detail && ( 404 === $code || ( 403 === $code && false !== strpos( $detail, 'not allowed to act on' ) ) ) ) {
		return new WP_Error( 'signet_unknown', __( 'Signet has no such product for this store\'s API key.', 'signet-bridge' ), $code );
	}
	if ( '' !== $detail && ( 401 === $code || 403 === $code ) ) {
		return new WP_Error( 'signet_denied', __( 'This store\'s API key may not fetch releases. In Signet, open API keys and choose "Let this store fetch releases" on this key.', 'signet-bridge' ), $code );
	}
	if ( 200 !== $code ) {
		/* translators: %d: an HTTP status code. */
		return new WP_Error( 429 === $code ? 'signet_busy' : 'signet_code', sprintf( __( 'Signet answered %d. It is tried again in an hour.', 'signet-bridge' ), $code ), $code );
	}
	return $res;
}

/** What Signet says about one product: its answer, or WP_Error. Always asked now: one request per product is all there is. */
function signet_bridge_rel_said( $slug, $fresh = true ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
	$res = signet_bridge_rel_ask( '/v1/releases?product=' . rawurlencode( $slug ) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$said = json_decode( wp_remote_retrieve_body( $res ), true );
	return is_array( $said ) && array_key_exists( 'release', $said )
		? $said
		: new WP_Error( 'signet_said', __( 'Signet\'s answer could not be read. It is tried again in an hour.', 'signet-bridge' ) );
}

/** Tells Signet which version each product sells here and what waits for a click, for its release page. */
function signet_bridge_rel_report( $state ) {
	$waiting = array();
	foreach ( $state['cards'] as $slug => $card ) {
		$waiting[ $slug ] = $card['version'];
	}
	signet_bridge_rel_ask( '/v1/stores/report', array(
		'method' => 'POST',
		'body'   => wp_json_encode( array(
			'site'     => home_url(),
			'platform' => 'woocommerce',
			'products' => (object) array_slice( $state['versions'], 0, 200, true ),
			'waiting'  => (object) array_slice( $waiting, 0, 200, true ),
			'files'    => (object) array_slice( $state['files'], 0, 200, true ),
		) ),
	) );
}

/** Signet product => the WooCommerce products and variations that hold its file. Bundles have no file of their own. */
function signet_bridge_rel_products() {
	$map = signet_bridge_map();
	$out = array();
	foreach ( $map as $id => $to ) {
		if ( 'bundle' === $to[0] ) {
			continue;
		}
		$product = wc_get_product( $id );
		if ( ! $product || 'trash' === $product->get_status() ) {
			continue;
		}
		// A variable product's own row stands for its variations without a row of their own.
		$ids = $product->is_type( 'variable' ) ? array_diff( array_map( 'intval', $product->get_children() ), array_keys( $map ) ) : array( (int) $id );
		foreach ( $ids as $one ) {
			$out[ $to[0] ][ $one ] = $one;
		}
	}
	return array_map( 'array_values', array_filter( $out ) );
}

/** The ZIP downloads of a product. */
function signet_bridge_rel_zips( $product ) {
	$zips = array();
	foreach ( $product->get_downloads() as $download ) {
		if ( preg_match( '/\.zip$/i', (string) wp_parse_url( $download->get_file(), PHP_URL_PATH ) ) ) {
			$zips[] = $download;
		}
	}
	return $zips;
}

/**
 * A product's downloads as they are stored, read now: another process may have changed them, and what a filter makes of
 * the address on every read is not what is sold.
 */
function signet_bridge_rel_stored( $id ) {
	wp_cache_delete( $id, 'post_meta' );
	$list = get_post_meta( $id, '_downloadable_files', true );
	return is_array( $list ) ? $list : array();
}

/** What a product or variation is called on the screen. */
function signet_bridge_rel_name( $product ) {
	$tier = $product->is_type( 'variation' ) ? wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) ) : '';
	return '' !== $tier ? $tier : $product->get_name();
}

/** The one ZIP a product or variation sells: where it is and what is in it, or why this part leaves it alone. */
function signet_bridge_rel_target( $id ) {
	$product = wc_get_product( $id );
	$out     = array( 'id' => (int) $id, 'name' => '', 'price' => '', 'download' => '', 'label' => '', 'file' => '', 'version' => '', 'folder' => '', 'kind' => '', 'error' => '' );
	if ( ! $product || 'trash' === $product->get_status() ) {
		return array_merge( $out, array( 'name' => '#' . $id, 'error' => __( 'the product is gone', 'signet-bridge' ) ) );
	}
	$out['name']  = signet_bridge_rel_name( $product );
	$out['price'] = wp_strip_all_tags( html_entity_decode( wc_price( (float) $product->get_price() ), ENT_QUOTES, 'UTF-8' ) );
	$zips         = $product->is_downloadable() ? signet_bridge_rel_zips( $product ) : array();
	if ( 1 !== count( $zips ) ) {
		$out['error'] = $zips
			/* translators: %d: how many ZIP files the product has. */
			? sprintf( __( 'holds %d ZIP files, so this one is not touched', 'signet-bridge' ), count( $zips ) )
			: __( 'has no ZIP to replace yet', 'signet-bridge' );
		return $out;
	}
	$out['download'] = $zips[0]->get_id();
	$out['label']    = $zips[0]->get_name();
	$out['file']     = (string) ( signet_bridge_rel_stored( $id )[ $out['download'] ]['file'] ?? '' );
	$path            = signet_bridge_rel_path( $out['file'] );
	if ( '' === $path ) {
		$out['error'] = __( 'its ZIP is not on this site, so it can not be compared', 'signet-bridge' );
		return $out;
	}
	$zip = signet_bridge_rel_zip( $path );
	if ( is_wp_error( $zip ) ) {
		/* translators: %s: what is wrong with the ZIP. */
		$out['error'] = sprintf( __( 'the ZIP it sells can not be read: %s', 'signet-bridge' ), $zip->get_error_message() );
		return $out;
	}
	return array_merge( $out, array( 'version' => $zip['version'], 'folder' => $zip['folder'], 'kind' => $zip['kind'] ) );
}

/**
 * Products that hold the same plugin and that the click does not change, for the card to name: any product with the very
 * file, and bundles (they issue keys for several products and have no plugin of their own in the map).
 */
function signet_bridge_rel_also( $targets ) {
	global $wpdb;
	$out     = array();
	$good    = signet_bridge_rel_good( $targets );
	$folders = wp_list_pluck( $good, 'folder' );
	foreach ( array_unique( wp_list_pluck( $good, 'file' ) ) as $file ) {
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_downloadable_files' AND meta_value LIKE %s LIMIT 20", '%' . $wpdb->esc_like( basename( $file ) ) . '%' ) );
		foreach ( $ids as $id ) {
			$product = isset( $targets[ (int) $id ] ) ? null : wc_get_product( (int) $id );
			if ( $product && 'trash' !== $product->get_status() && in_array( $file, array_column( signet_bridge_rel_stored( $id ), 'file' ), true ) ) {
				$out[ (int) $id ] = $product->get_name();
			}
		}
	}
	foreach ( signet_bridge_map() as $id => $to ) {
		$product = 'bundle' === $to[0] ? wc_get_product( $id ) : null;
		foreach ( $product && 'trash' !== $product->get_status() ? signet_bridge_rel_zips( $product ) : array() as $download ) {
			$path = signet_bridge_rel_path( $download->get_file() );
			$zip  = '' === $path ? null : signet_bridge_rel_zip( $path );
			if ( is_array( $zip ) && in_array( $zip['folder'], $folders, true ) ) {
				$out[ (int) $id ] = $product->get_name();
			}
		}
	}
	return array_values( array_slice( $out, 0, 20, true ) );
}

/** The path of a download's file on this server, or '' when it is somewhere else or missing. */
function signet_bridge_rel_path( $file ) {
	$at   = WC_Download_Handler::parse_file_path( $file );
	$path = empty( $at['remote_file'] ) ? realpath( (string) $at['file_path'] ) : false;
	return $path && is_file( $path ) && is_readable( $path ) ? $path : '';
}

/**
 * Gives one product's or variation's download another file, when it still has the one it should have (a person may have
 * changed the product meanwhile). The download's id stays, so every buyer's link does. What is then stored is read back
 * from the database, and whether WooCommerce gives it out: it silently disables a file it doesn't like.
 */
function signet_bridge_rel_set( $id, $download_id, $label, $file, $from ) {
	clean_post_cache( $id ); // what another process saved a moment ago must not be written over
	$product = wc_get_product( $id );
	if ( ! $product ) {
		return new WP_Error( 'gone', __( 'the product is gone', 'signet-bridge' ) );
	}
	$now = signet_bridge_rel_now( $id, $download_id );
	if ( null === $now ) {
		return new WP_Error( 'gone', __( 'its download was removed meanwhile', 'signet-bridge' ) );
	}
	if ( $now !== $from && $now !== $file ) {
		return new WP_Error( 'other', __( 'it got another file meanwhile', 'signet-bridge' ) );
	}
	$list = array();
	foreach ( $product->get_downloads() as $download ) {
		$list[] = clone $download; // a copy: WooCommerce compares what is set with what was there
	}
	foreach ( $list as $download ) {
		if ( $download->get_id() === $download_id ) {
			$download->set_file( $file );
			$download->set_name( $label );
			if ( method_exists( $download, 'set_enabled' ) ) {
				$download->set_enabled( true );
			}
		}
	}
	try {
		$product->set_downloads( $list );
		$product->save();
	} catch ( Throwable $e ) { // an Error too: another plugin's hook must not leave the store half changed
		return new WP_Error( 'save', wp_strip_all_tags( $e->getMessage() ) );
	}
	clean_post_cache( $id );
	$saved = wc_get_product( $id );
	$there = $saved ? $saved->get_downloads() : array();
	$ok    = signet_bridge_rel_now( $id, $download_id ) === $file
		&& ( ! isset( $there[ $download_id ] ) || ! method_exists( $there[ $download_id ], 'get_enabled' ) || $there[ $download_id ]->get_enabled() );
	return $ok ? true : new WP_Error( 'saved', __( 'WooCommerce did not keep the new file', 'signet-bridge' ) );
}

/** The file a product's download has now, as it is stored, or null when the product or the download is gone. */
function signet_bridge_rel_now( $id, $download_id ) {
	$file = signet_bridge_rel_stored( $id )[ $download_id ]['file'] ?? null;
	return null === $file || ! wc_get_product( $id ) ? null : (string) $file;
}

/** Does WooCommerce give files from this address to buyers? Asked before, for someone who may not approve a folder. */
function signet_bridge_rel_approved( $url ) {
	$class = 'Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register';
	if ( ! class_exists( $class ) || current_user_can( is_multisite() ? 'manage_sites' : 'manage_options' ) ) {
		return true;
	}
	$dirs = wc_get_container()->get( $class );
	return 'enabled' !== $dirs->get_mode() || $dirs->is_valid_path( $url )
		? true
		: new WP_Error( 'approved', __( 'WooCommerce gives buyers no files from this store\'s upload folder for releases. An administrator can approve it under WooCommerce, Settings, Products, Approved download directories. Nothing was changed.', 'signet-bridge' ) );
}

/* ---- the screen ------------------------------------------------------------ */

add_action( 'admin_menu', function () {
	if ( true !== signet_bridge_rel_ready() ) {
		return;
	}
	$waiting = count( signet_bridge_rel_state()['cards'] );
	$bubble  = $waiting ? ' <span class="awaiting-mod count-' . $waiting . '"><span class="pending-count">' . number_format_i18n( $waiting ) . '</span></span>' : '';
	add_submenu_page( 'signet-bridge', __( 'Signet Bridge', 'signet-bridge' ), __( 'Settings', 'signet-bridge' ), 'manage_options', 'signet-bridge' );
	$hook = add_submenu_page( 'signet-bridge', __( 'Releases', 'signet-bridge' ), __( 'Releases', 'signet-bridge' ) . $bubble, 'manage_woocommerce', 'signet-bridge-releases', 'signet_bridge_rel_page' );
	if ( $hook ) {
		add_action( 'load-' . $hook, function () {
			add_action( 'admin_enqueue_scripts', function () {
				$deps = array( 'dashicons' );
				foreach ( array( 'swb-tokens', 'swb-admin', 'swb-releases' ) as $handle ) {
					$file = 'assets/css/' . $handle . '.css';
					wp_enqueue_style( $handle, plugins_url( $file, dirname( __DIR__ ) . '/signet-wc-bridge.php' ), $deps, (string) filemtime( dirname( __DIR__ ) . '/' . $file ) );
					$deps = array( $handle );
				}
			} );
		} );
	}
}, 11 );
