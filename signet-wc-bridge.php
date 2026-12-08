<?php
/**
 * Plugin Name: Signet WooCommerce Bridge
 * Plugin URI: https://signetzero.com/stores/
 * Description: Issues Signet licenses when orders complete, revokes on refund. The store never validates anything; that all happens on the Signet server.
 * Version: 1.4.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: Signet
 * Author URI: https://signetzero.com
 * Update URI: https://app.signetzero.com/kit/bridge/wc/update
 * Text Domain: signet-bridge
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

// ~20 __() calls with no text domain declared and nothing loading one meant not
// a single string could be translated — including the ones that reach customers
// on the order page and in order emails.
add_action( 'init', function () {
	load_plugin_textdomain( 'signet-bridge', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

require_once __DIR__ . '/includes/releases.php';
require_once __DIR__ . '/includes/releases-woocommerce.php';

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'signet_bridge_releases_look' );
} );
register_activation_hook( __FILE__, function () {
	signet_bridge_rel_schedule();
} );

/* ---- updates ----------------------------------------------------------------
 * New versions come from the Signet server this copy was downloaded from: the
 * server writes its own address into the Update URI header when it hands the
 * plugin out. Because of that header WordPress.org is never asked about this
 * plugin, so a same-named plugin there can never be offered in its place, and
 * WordPress calls the filter below instead. Nothing installs by itself: the
 * admin clicks Update on the Plugins screen, or turns on auto-updates there.
 */
add_action( 'init', function () {
	// Only where WordPress looks for updates: the admin, cron and WP-CLI.
	if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	$header = get_file_data( __FILE__, array( 'uri' => 'Update URI' ) );
	$host   = wp_parse_url( $header['uri'], PHP_URL_HOST );
	if ( $host ) {
		add_filter( 'update_plugins_' . $host, 'signet_bridge_check_update', 10, 3 );
		add_filter( 'plugins_api', 'signet_bridge_details', 10, 3 );
	}
} );

function signet_bridge_check_update( $update, $data, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file ) {
		return $update;
	}
	$info = signet_bridge_info( $data['UpdateURI'] );
	if ( ! $info ) {
		return $update;
	}
	$offer = array(
		'slug'         => 'signet-wc-bridge', // WordPress asks signet_bridge_details() for "View details" with it
		'version'      => (string) $info['version'],
		'package'      => (string) $info['package'],
		'url'          => (string) ( $info['url'] ?? '' ),
		'requires'     => (string) ( $info['requires'] ?? '' ),
		'requires_php' => (string) ( $info['requires_php'] ?? '' ),
		'tested'       => signet_bridge_tested( $info ),
	);
	foreach ( array( 'icons', 'banners' ) as $field ) {
		if ( ! empty( $info[ $field ] ) && is_array( $info[ $field ] ) ) {
			$offer[ $field ] = array_map( 'esc_url_raw', array_filter( $info[ $field ], 'is_string' ) );
		}
	}
	return $offer;
}

/** What the server says about this plugin, or null. */
function signet_bridge_info( $url ) {
	$res = wp_remote_get( $url, array( 'timeout' => 10 ) );
	if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return null;
	}
	$info = json_decode( wp_remote_retrieve_body( $res ), true );
	return is_array( $info ) && ! empty( $info['version'] ) && ! empty( $info['package'] ) ? $info : null;
}

/**
 * WordPress compares "Tested up to" with its full version (7.1.5) and calls 7.1 "not tested". WordPress.org lets a
 * version stand for all its point releases; so does this, with the version that runs here.
 */
function signet_bridge_tested( $info ) {
	$tested = (string) ( $info['tested'] ?? '' );
	$here   = get_bloginfo( 'version' );
	return $tested && 0 === strpos( $here, $tested . '.' ) ? $here : $tested;
}

/**
 * The "View details" window. WordPress.org knows nothing about this plugin, so the server describes it. A failure is
 * an error and not a pass: WordPress would ask WordPress.org about a plugin of the same name.
 */
function signet_bridge_details( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) || 'signet-wc-bridge' !== $args->slug ) {
		return $result;
	}
	$header = get_file_data( __FILE__, array( 'uri' => 'Update URI' ) );
	$info   = signet_bridge_info( $header['uri'] );
	if ( ! $info ) {
		return new WP_Error( 'signet-wc-bridge', __( 'The Signet server could not be reached for this plugin\'s details. Try again in a moment.', 'signet-bridge' ) );
	}
	$author = esc_html( (string) ( $info['author'] ?? '' ) );
	$list   = function ( $field, $clean ) use ( $info ) {
		return array_map( $clean, array_filter( (array) ( $info[ $field ] ?? array() ), 'is_string' ) );
	};
	return (object) array(
		'name'          => sanitize_text_field( (string) ( $info['name'] ?? '' ) ),
		'slug'          => 'signet-wc-bridge',
		'version'       => sanitize_text_field( (string) $info['version'] ),
		// WordPress prints the author as HTML and expects a link.
		'author'        => empty( $info['author_url'] ) ? $author : sprintf( '<a href="%s">%s</a>', esc_url( (string) $info['author_url'] ), $author ),
		'homepage'      => esc_url_raw( (string) ( $info['homepage'] ?? '' ) ),
		'requires'      => sanitize_text_field( (string) ( $info['requires'] ?? '' ) ),
		'requires_php'  => sanitize_text_field( (string) ( $info['requires_php'] ?? '' ) ),
		'tested'        => sanitize_text_field( signet_bridge_tested( $info ) ),
		'download_link' => esc_url_raw( (string) $info['package'] ),
		'banners'       => $list( 'banners', 'esc_url_raw' ),
		'sections'      => $list( 'sections', 'wp_kses_post' ),
	);
}

/* ---- settings --------------------------------------------------------------
 * Mapping format, one line per Woo product:  <woo_product_id> = <product-slug>/<plan-slug>
 * e.g.  123 = my-plugin/pro
 */

add_action( 'admin_menu', function () {
	// Top-level, not buried under Settings: mapping is edited on every product
	// launch and repricing, which is store work, not one-time configuration.
	add_menu_page(
		__( 'Signet Bridge', 'signet-bridge' ),
		__( 'Signet Bridge', 'signet-bridge' ),
		'manage_options',
		'signet-bridge',
		'signet_bridge_settings_page',
		'dashicons-admin-network',
		58
	);
} );

add_action( 'admin_init', function () {
	// Sanitise callbacks, not decoration. The server URL is concatenated into
	// wp_remote_post(): an empty or malformed value produces a WP_Error, which
	// signet_bridge_api() turns into null, which reads as "failed" — and issuing
	// then retries hourly for 24 hours against a URL that can never work. Better
	// to refuse it at the point someone types it, while they are looking at it.
	register_setting( 'signet_bridge', 'signet_bridge_server', array(
		'sanitize_callback' => 'signet_bridge_sanitize_server',
	) );
	register_setting( 'signet_bridge', 'signet_bridge_api_key', array(
		'sanitize_callback' => 'sanitize_text_field',
	) );
	register_setting( 'signet_bridge', 'signet_bridge_map', array(
		'sanitize_callback' => 'signet_bridge_sanitize_map',
	) );
	register_setting( 'signet_bridge', 'signet_bridge_map_rows', array(
		'sanitize_callback' => 'signet_bridge_sanitize_map_rows',
	) );
	register_setting( 'signet_bridge', 'signet_bridge_webhook_secret', array(
		'sanitize_callback' => 'sanitize_text_field',
	) );
} );

function signet_bridge_sanitize_server( $value ) {
	$url = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
	if ( '' === $url ) {
		add_settings_error( 'signet_bridge_server', 'signet_bridge_server',
			__( 'Server URL must be a valid http(s) URL. The previous value was kept.', 'signet-bridge' ) );
		return get_option( 'signet_bridge_server', '' );
	}
	return untrailingslashit( $url );
}

function signet_bridge_sanitize_map( $value ) {
	// Newline-separated `id = slug/plan` lines — keep the shape, drop the rest.
	$lines = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $value ) ) );
	return implode( "\n", array_map( 'sanitize_text_field', $lines ) );
}

/**
 * The structured map: a list of { id, product, plan } rows built by the
 * repeater UI. Prices are deliberately NOT stored here — the price a row shows
 * is read live from the Woo product, and a price typed into a row is written
 * back to the Woo product on save. WooCommerce stays the one price truth;
 * this option only ever says "this purchase means that plan".
 */
function signet_bridge_sanitize_map_rows( $value ) {
	$rows = array();
	foreach ( (array) $value as $row ) {
		$id      = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$product = isset( $row['product'] ) ? sanitize_key( $row['product'] ) : '';
		$plan    = isset( $row['plan'] ) ? sanitize_key( $row['plan'] ) : '';
		if ( $id <= 0 || '' === $product || '' === $plan ) {
			continue; // a half-filled row maps nothing — dropping it beats guessing
		}
		// One mapping per Woo ID. The old textarea silently let a duplicate ID
		// overwrite its predecessors, which is exactly how three tiers of one
		// product collapsed into one; keeping the LAST occurrence preserves
		// those semantics while the UI now prevents duplicates outright.
		$rows[ $id ] = array(
			'id'      => $id,
			'product' => $product,
			'plan'    => $plan,
		);

		// Price write-back: the row's price field edits the Woo product, not
		// this option. Only the regular price, only when it actually changed —
		// sale prices and anchors are store decisions this screen stays out of.
		if ( isset( $row['price'] ) && '' !== trim( (string) $row['price'] ) && function_exists( 'wc_get_product' ) ) {
			$price = wc_format_decimal( wp_unslash( $row['price'] ) );
			$woo   = wc_get_product( $id );
			if ( $woo && '' !== $price && $woo->get_regular_price() !== $price ) {
				$woo->set_regular_price( $price );
				$woo->save();
			}
		}
	}
	return array_values( $rows );
}

/**
 * One-time migration: the first visit after this version parses the legacy
 * textarea into structured rows and leaves only bundle lines behind (bundles
 * keep living in the advanced textarea). Idempotent — once the rows option
 * exists, this never runs again.
 */
function signet_bridge_maybe_migrate_map() {
	if ( false !== get_option( 'signet_bridge_map_rows', false ) ) {
		return;
	}
	$rows   = array();
	$keep   = array();
	foreach ( explode( "\n", (string) get_option( 'signet_bridge_map' ) ) as $line ) {
		if ( preg_match( '/^\s*(\d+)\s*=\s*([\w-]+)\/([\w-]+)\s*$/', $line, $m ) ) {
			$rows[ (int) $m[1] ] = array(
				'id'      => (int) $m[1],
				'product' => $m[2],
				'plan'    => $m[3],
			);
		} elseif ( '' !== trim( $line ) ) {
			$keep[] = trim( $line ); // bundle lines and anything unrecognised
		}
	}
	update_option( 'signet_bridge_map_rows', array_values( $rows ) );
	update_option( 'signet_bridge_map', implode( "\n", $keep ) );
}

/* ---- product search (repeater UI) ------------------------------------------ */

add_action( 'wp_ajax_signet_bridge_search', 'signet_bridge_ajax_search' );

/**
 * Searches Woo products by title or ID across publish, draft, pending and
 * private (never trash). Variable products return their VARIATIONS as separate
 * selectable entries, because that is the row a tiered product needs: the
 * bridge resolves the variation ID first, so mapping the parent three times
 * can only ever mean one plan.
 */
function signet_bridge_ajax_search() {
	check_ajax_referer( 'signet_bridge_search' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'forbidden', 403 );
	}
	if ( ! function_exists( 'wc_get_product' ) ) {
		wp_send_json_error( 'woocommerce inactive', 400 );
	}
	$q = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
	wp_send_json_success( '' === $q ? array() : signet_bridge_search_entries( $q ) );
}

/**
 * The entries behind the search box, with everything prefillable prefilled:
 *
 * - `plan` for a variation comes from its License attribute term slug — the
 *   term-slug-equals-plan-slug convention exists precisely so nobody types
 *   "unlimited" twice.
 * - `slug` prefers the Signet product slug an already-mapped SIBLING variation
 *   uses (three tiers of one product always share it), and falls back to the
 *   Woo product's own permalink slug, which the store keeps equal to the
 *   Signet slug by convention. Both are suggestions; the row stays editable.
 */
function signet_bridge_search_entries( $q ) {
	$ids = array();
	if ( ctype_digit( $q ) ) {
		$ids[] = (int) $q;
	}
	$query = new WP_Query( array(
		'post_type'      => 'product',
		'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
		's'              => $q,
		'posts_per_page' => 20,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	) );
	$ids = array_unique( array_merge( $ids, $query->posts ) );

	// id => signet product slug for every saved row, so a sibling lookup is a
	// couple of array hits rather than a query.
	$mapped_slug = array();
	foreach ( (array) get_option( 'signet_bridge_map_rows', array() ) as $row ) {
		if ( ! empty( $row['id'] ) && ! empty( $row['product'] ) ) {
			$mapped_slug[ (int) $row['id'] ] = $row['product'];
		}
	}

	$out = array();
	foreach ( $ids as $pid ) {
		$product = wc_get_product( $pid );
		if ( ! $product || 'trash' === $product->get_status() ) {
			continue;
		}
		$status    = 'publish' === $product->get_status() ? '' : $product->get_status();
		$post_slug = sanitize_key( get_post_field( 'post_name', $pid ) );
		if ( $product->is_type( 'variable' ) ) {
			$children = $product->get_children();
			// A sibling's mapping is the best slug suggestion there is: tiers
			// of one product share the Signet product by definition.
			$family_slug = $mapped_slug[ $pid ] ?? '';
			foreach ( $children as $vid ) {
				if ( isset( $mapped_slug[ $vid ] ) ) {
					$family_slug = $mapped_slug[ $vid ];
					break;
				}
			}
			foreach ( $children as $vid ) {
				$variation = wc_get_product( $vid );
				if ( ! $variation ) {
					continue;
				}
				$label = wp_strip_all_tags( wc_get_formatted_variation( $variation, true ) );
				// Read the attribute meta directly rather than get_attributes():
				// that accessor silently drops values whose attribute is not
				// registered on the parent as variation-enabled, and either way
				// the meta IS the stored truth — term slug for a taxonomy
				// attribute, literal value for a custom one.
				$plan = sanitize_key(
					get_post_meta( $vid, 'attribute_pa_license', true )
						?: get_post_meta( $vid, 'attribute_license', true )
				);
				$out[] = array(
					'id'     => $vid,
					'name'   => $product->get_name(),
					'tier'   => $label,
					'kind'   => 'variation',
					'status' => $status,
					'price'  => $variation->get_regular_price(),
					'sale'   => $variation->get_sale_price(),
					'slug'   => $family_slug ?: $post_slug,
					'plan'   => $plan,
				);
			}
			// The parent stays selectable too: a variable product whose tiers
			// all issue the same plan can be mapped once at the parent level.
			$out[] = array(
				'id'     => $pid,
				'name'   => $product->get_name(),
				'tier'   => __( 'Parent, all variations', 'signet-bridge' ),
				'kind'   => 'parent',
				'status' => $status,
				'price'  => '',
				'sale'   => '',
				'slug'   => $family_slug ?: $post_slug,
				'plan'   => '',
			);
		} else {
			$out[] = array(
				'id'     => $pid,
				'name'   => $product->get_name(),
				'tier'   => '',
				'kind'   => $product->get_type(),
				'status' => $status,
				'price'  => $product->get_regular_price(),
				'sale'   => $product->get_sale_price(),
				'slug'   => $mapped_slug[ $pid ] ?? $post_slug,
				'plan'   => '',
			);
		}
	}
	return $out;
}

/* ---- keep the map honest when products go away ------------------------------ */

add_action( 'wp_trash_post', 'signet_bridge_purge_mapping' );
add_action( 'before_delete_post', 'signet_bridge_purge_mapping' );

/**
 * A mapping row whose product is in the Trash or gone is not dormant, it is a
 * paid order silently issuing nothing (or the wrong thing after ID reuse). So
 * trashing or permanently deleting a product removes its rows — and a parent
 * takes its variations' rows with it, because trashing a variable product
 * leaves the variation posts behind untouched.
 */
function signet_bridge_purge_mapping( $post_id ) {
	$type = get_post_type( $post_id );
	if ( ! in_array( $type, array( 'product', 'product_variation' ), true ) ) {
		return;
	}
	$gone = array( (int) $post_id );
	if ( 'product' === $type ) {
		$children = get_posts( array(
			'post_type'      => 'product_variation',
			'post_parent'    => $post_id,
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		) );
		$gone = array_merge( $gone, array_map( 'intval', $children ) );
	}

	$rows    = (array) get_option( 'signet_bridge_map_rows', array() );
	$kept    = array();
	$removed = array();
	foreach ( $rows as $row ) {
		if ( in_array( (int) ( $row['id'] ?? 0 ), $gone, true ) ) {
			$removed[] = $row;
		} else {
			$kept[] = $row;
		}
	}
	if ( $removed ) {
		update_option( 'signet_bridge_map_rows', $kept );
	}

	// The legacy textarea can hold the same IDs — purge it too.
	$legacy = (string) get_option( 'signet_bridge_map' );
	if ( '' !== $legacy ) {
		$lines = array();
		foreach ( explode( "\n", $legacy ) as $line ) {
			if ( preg_match( '/^\s*(\d+)\s*=/', $line, $m ) && in_array( (int) $m[1], $gone, true ) ) {
				continue;
			}
			$lines[] = $line;
		}
		$new = implode( "\n", $lines );
		if ( $new !== $legacy ) {
			update_option( 'signet_bridge_map', $new );
		}
	}
}

/**
 * The screen's styles: the design tokens and components, on this page only. Cache-busted by file time, so an edited
 * stylesheet reaches the browser without a version bump.
 */
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'toplevel_page_signet-bridge' !== $hook ) {
		return;
	}
	$deps = array( 'dashicons' );
	foreach ( array( 'swb-tokens', 'swb-admin' ) as $handle ) {
		$file = 'assets/css/' . $handle . '.css';
		wp_enqueue_style( $handle, plugins_url( $file, __FILE__ ), $deps, (string) filemtime( __DIR__ . '/' . $file ) );
		$deps = array( $handle );
	}
} );

function signet_bridge_settings_page() {
	signet_bridge_maybe_migrate_map();
	$rows         = (array) get_option( 'signet_bridge_map_rows', array() );
	$search_nonce = wp_create_nonce( 'signet_bridge_search' );
	// Plan slugs already in use, offered as autocomplete — a fixed vocabulary
	// across products is the convention, so yesterday's slugs are today's hints.
	$known_plans = array_unique( array_merge(
		array( 'pro', 'agency', 'unlimited' ),
		wp_list_pluck( $rows, 'plan' )
	) );
	$known_products = array_unique( wp_list_pluck( $rows, 'product' ) );
	$plugin         = get_file_data( __FILE__, array( 'version' => 'Version' ) );
	$has_key        = '' !== (string) get_option( 'signet_bridge_api_key' );
	$has_secret     = '' !== (string) get_option( 'signet_bridge_webhook_secret' );
	$legacy_map     = (string) get_option( 'signet_bridge_map' );
	$symbol         = function_exists( 'get_woocommerce_currency_symbol' )
		? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' )
		: '';
	?>
	<div class="wrap swb-settings-wrap">
		<div class="swb-settings-header">
			<div class="swb-settings-header-content">
				<div class="swb-settings-header-left">
					<span class="swb-settings-icon"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span></span>
					<div>
						<h1><?php esc_html_e( 'Signet Bridge', 'signet-bridge' ); ?></h1>
						<p class="swb-settings-subtitle"><?php esc_html_e( 'Issues a Signet license key when an order completes, and revokes it on refund.', 'signet-bridge' ); ?></p>
					</div>
				</div>
				<span class="swb-version-badge"><?php echo esc_html( 'v' . $plugin['version'] ); ?></span>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php
		// A top-level page gets no settings_errors() from core (only pages
		// under Settings do), so without this call neither "Settings saved"
		// nor the server URL error from the sanitiser ever showed.
		settings_errors();
		?>
		<form method="post" action="options.php" class="swb-settings-content">
			<?php settings_fields( 'signet_bridge' ); ?>
			<div class="swb-settings-grid">

				<section class="swb-settings-card">
					<div class="swb-card-header">
						<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
						<h2><?php esc_html_e( 'Connection', 'signet-bridge' ); ?></h2>
						<?php if ( $has_key ) : ?>
							<span class="swb-pill swb-pill--on"><?php esc_html_e( 'API key saved', 'signet-bridge' ); ?></span>
						<?php else : ?>
							<span class="swb-pill swb-pill--warning"><?php esc_html_e( 'No API key', 'signet-bridge' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="swb-card-body">
						<p class="swb-card-description"><?php esc_html_e( 'Where this store asks for license keys. Nothing is validated here: the Signet server does all of it.', 'signet-bridge' ); ?></p>
						<div class="swb-field">
							<label class="swb-field__label" for="swb-server"><?php esc_html_e( 'Server URL', 'signet-bridge' ); ?></label>
							<input type="url" id="swb-server" name="signet_bridge_server" class="swb-field__input"
								value="<?php echo esc_attr( get_option( 'signet_bridge_server', '' ) ); ?>">
						</div>
						<div class="swb-field">
							<label class="swb-field__label" for="swb-api-key"><?php esc_html_e( 'API key', 'signet-bridge' ); ?></label>
							<input type="text" id="swb-api-key" name="signet_bridge_api_key" class="swb-field__input swb-field__input--code swb-field__input--secret"
								autocomplete="off" autocapitalize="none" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore value="<?php echo esc_attr( get_option( 'signet_bridge_api_key' ) ); ?>">
							<p class="swb-field__help">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: 1: the "issue" scope name, 2: the "revoke" scope name. */
										__( 'A Signet API key with the %1$s and %2$s scopes.', 'signet-bridge' ),
										'<code>issue</code>',
										'<code>revoke</code>'
									),
									array( 'code' => array() )
								);
								?>
							</p>
						</div>
					</div>
				</section>

				<section class="swb-settings-card">
					<div class="swb-card-header">
						<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
						<h2><?php esc_html_e( 'Customer emails', 'signet-bridge' ); ?></h2>
						<?php if ( $has_secret ) : ?>
							<span class="swb-pill swb-pill--on"><?php esc_html_e( 'On', 'signet-bridge' ); ?></span>
						<?php else : ?>
							<span class="swb-pill"><?php esc_html_e( 'Off', 'signet-bridge' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="swb-card-body">
						<p class="swb-card-description"><?php esc_html_e( 'Signet sends renewal reminders and expiry notices here, and this store emails them to the customer. Keys bought in this store are emailed at checkout and are not sent twice.', 'signet-bridge' ); ?></p>
						<div class="swb-field">
							<label class="swb-field__label" for="swb-webhook-url"><?php esc_html_e( 'Webhook URL', 'signet-bridge' ); ?></label>
							<div class="swb-field__row">
								<input type="text" id="swb-webhook-url" class="swb-field__input swb-field__input--code" readonly
									value="<?php echo esc_attr( rest_url( 'signet/v1/event' ) ); ?>">
								<button type="button" class="button swb-button-secondary" id="swb-copy">
									<span class="dashicons dashicons-clipboard" aria-hidden="true"></span><span><?php esc_html_e( 'Copy', 'signet-bridge' ); ?></span>
								</button>
							</div>
							<p class="swb-field__help">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: the SIGNET_WEBHOOK_URL constant name. */
										__( 'Point %s on the Signet server at this address.', 'signet-bridge' ),
										'<code>SIGNET_WEBHOOK_URL</code>'
									),
									array( 'code' => array() )
								);
								?>
							</p>
						</div>
						<div class="swb-field">
							<label class="swb-field__label" for="swb-webhook-secret"><?php esc_html_e( 'Webhook secret', 'signet-bridge' ); ?></label>
							<input type="text" id="swb-webhook-secret" name="signet_bridge_webhook_secret" class="swb-field__input swb-field__input--code swb-field__input--secret"
								autocomplete="off" autocapitalize="none" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore value="<?php echo esc_attr( get_option( 'signet_bridge_webhook_secret' ) ); ?>">
							<p class="swb-field__help">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: the SIGNET_WEBHOOK_SECRET constant name. */
										__( 'Must match %s on the Signet server. Empty turns customer emails off.', 'signet-bridge' ),
										'<code>SIGNET_WEBHOOK_SECRET</code>'
									),
									array( 'code' => array() )
								);
								?>
							</p>
						</div>
					</div>
				</section>

				<section class="swb-settings-card swb-card--wide">
					<div class="swb-card-header">
						<span class="dashicons dashicons-cart" aria-hidden="true"></span>
						<h2><?php esc_html_e( 'Product map', 'signet-bridge' ); ?></h2>
					</div>
					<div class="swb-card-body">
						<p class="swb-card-description"><?php esc_html_e( 'Which Signet product and plan each WooCommerce purchase issues. For a product sold in license tiers, add each variation with its own plan. A variation without a row of its own uses its parent\'s row.', 'signet-bridge' ); ?></p>
						<div class="swb-field">
							<label class="swb-field__label" for="swb-search"><?php esc_html_e( 'Add a product', 'signet-bridge' ); ?></label>
							<div class="swb-search">
								<span class="dashicons dashicons-search swb-search__icon" aria-hidden="true"></span>
								<input type="search" id="swb-search" class="swb-field__input" autocomplete="off" aria-controls="swb-results"
									placeholder="<?php esc_attr_e( 'Search by name or ID, drafts included', 'signet-bridge' ); ?>">
								<div class="swb-results" id="swb-results" hidden></div>
							</div>
						</div>
						<div class="swb-map-scroll">
							<table class="swb-map" id="swb-map">
								<thead><tr>
									<th scope="col" class="swb-col-product"><?php esc_html_e( 'WooCommerce product', 'signet-bridge' ); ?></th>
									<th scope="col" class="swb-col-slug"><?php esc_html_e( 'Signet product slug', 'signet-bridge' ); ?></th>
									<th scope="col" class="swb-col-plan"><?php esc_html_e( 'Plan', 'signet-bridge' ); ?></th>
									<th scope="col" class="swb-col-price">
										<?php
										echo esc_html( '' !== $symbol
											/* translators: %s: the store currency symbol. */
											? sprintf( __( 'Price (%s)', 'signet-bridge' ), $symbol )
											: __( 'Price', 'signet-bridge' ) );
										?>
									</th>
									<th scope="col" class="swb-col-remove"><span class="screen-reader-text"><?php esc_html_e( 'Remove row', 'signet-bridge' ); ?></span></th>
								</tr></thead>
								<tbody>
									<tr class="swb-map__empty"><td colspan="5"><?php esc_html_e( 'No products mapped yet. Search above and pick one to add its row.', 'signet-bridge' ); ?></td></tr>
								<?php foreach ( $rows as $i => $row ) : ?>
									<?php echo signet_bridge_row_html( (int) $i, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts ?>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>
						<p class="swb-field__help"><?php esc_html_e( 'Saving a price changes the product\'s regular price in WooCommerce. WooCommerce stays the source of prices; this map only decides which plan a purchase issues.', 'signet-bridge' ); ?></p>
						<datalist id="swb-plans">
							<?php foreach ( $known_plans as $p ) : ?><option value="<?php echo esc_attr( $p ); ?>"></option><?php endforeach; ?>
						</datalist>
						<datalist id="swb-products">
							<?php foreach ( $known_products as $p ) : ?><option value="<?php echo esc_attr( $p ); ?>"></option><?php endforeach; ?>
						</datalist>
						<?php // Open when it holds lines, so a saved bundle is never out of sight. ?>
						<details class="swb-advanced"<?php echo '' !== trim( $legacy_map ) ? ' open' : ''; ?>>
							<summary><span class="dashicons dashicons-admin-tools" aria-hidden="true"></span><?php esc_html_e( 'Bundles and manual lines', 'signet-bridge' ); ?></summary>
							<div class="swb-advanced__body">
								<textarea name="signet_bridge_map" rows="4" class="swb-field__input swb-field__input--code"
									aria-label="<?php esc_attr_e( 'Bundles and manual lines', 'signet-bridge' ); ?>"
									placeholder="123 = bundle:store-kit-suite"><?php echo esc_textarea( $legacy_map ); ?></textarea>
								<p class="swb-field__help">
									<?php
									echo wp_kses(
										sprintf(
											/* translators: 1: the bundle line format, 2: the product line format. */
											__( 'One line per WooCommerce product: %1$s or %2$s. A row in the table above wins over a line here for the same ID.', 'signet-bridge' ),
											'<code>woo_product_id = bundle:bundle-slug</code>',
											'<code>woo_product_id = product-slug/plan-slug</code>'
										),
										array( 'code' => array() )
									);
									?>
								</p>
							</div>
						</details>
						<?php // Issuance fires on `completed` only. Virtual downloadable orders
							// normally auto-complete, so that is right for the usual setup — but a
							// gateway that leaves paid orders in `processing` issues nothing, and
							// the only symptom is licences that never arrive. Say so here rather
							// than leaving it to be discovered from a support ticket. ?>
						<div class="swb-notice-info">
							<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							<p><?php esc_html_e( 'Licenses are issued when an order reaches Completed. If your payment gateway leaves paid orders in Processing, nothing is issued, so set those products to complete automatically.', 'signet-bridge' ); ?></p>
						</div>
					</div>
				</section>

			</div>
			<div class="swb-settings-footer">
				<?php submit_button( __( 'Save changes', 'signet-bridge' ), 'swb-button-primary', 'submit', false ); ?>
			</div>
		</form>
	</div>
	<script>
	(function () {
		var search  = document.getElementById('swb-search');
		var results = document.getElementById('swb-results');
		var tbody   = document.querySelector('#swb-map tbody');
		var copy    = document.getElementById('swb-copy');
		var nextIdx = <?php echo (int) count( $rows ); ?>;
		var timer   = null;
		var t = {
			url: ajaxurl + '?action=signet_bridge_search&_wpnonce=<?php echo esc_js( $search_nonce ); ?>&q=',
			symbol: '<?php echo esc_js( $symbol ); ?>',
			sale: '<?php echo esc_js( __( 'sale', 'signet-bridge' ) ); ?>',
			mapped: '<?php echo esc_js( __( 'Already mapped', 'signet-bridge' ) ); ?>',
			none: '<?php echo esc_js( __( 'No products found.', 'signet-bridge' ) ); ?>',
			slug: '<?php echo esc_js( __( 'Signet product slug', 'signet-bridge' ) ); ?>',
			plan: '<?php echo esc_js( __( 'Plan', 'signet-bridge' ) ); ?>',
			price: '<?php echo esc_js( __( 'Price', 'signet-bridge' ) ); ?>',
			remove: '<?php echo esc_js( __( 'Remove row', 'signet-bridge' ) ); ?>',
			copy: '<?php echo esc_js( __( 'Copy', 'signet-bridge' ) ); ?>',
			copied: '<?php echo esc_js( __( 'Copied', 'signet-bridge' ) ); ?>'
		};

		function esc(s) {
			var d = document.createElement('span'); d.textContent = String(s == null ? '' : s);
			return d.innerHTML.replace(/"/g, '&quot;');
		}
		function mappedIds() {
			return Array.prototype.map.call(
				tbody.querySelectorAll('input.swb-id'), function (i) { return i.value; });
		}
		function hits() {
			return Array.prototype.slice.call(results.querySelectorAll('.swb-hit:not([disabled])'));
		}
		function close() { results.hidden = true; }
		function money(p) { return p ? esc(t.symbol + p) : ''; }

		search.addEventListener('input', function () {
			clearTimeout(timer);
			var q = search.value.trim();
			if (!q) { close(); return; }
			timer = setTimeout(function () {
				fetch(t.url + encodeURIComponent(q))
					.then(function (r) { return r.json(); })
					.then(function (r) {
						// A slower earlier answer must not replace a newer one.
						if (!r.success || search.value.trim() !== q) return;
						var mapped = mappedIds();
						results.innerHTML = r.data.length ? r.data.map(function (p) {
							var already = mapped.indexOf(String(p.id)) !== -1;
							var price = p.price ? '<span>' + money(p.price) +
								(p.sale ? ' (' + esc(t.sale) + ' ' + money(p.sale) + ')' : '') + '</span>' : '';
							return '<button type="button" class="swb-hit"' + (already ? ' disabled' : '') +
								' data-id="' + esc(p.id) + '" data-name="' + esc(p.name) + '" data-tier="' + esc(p.tier) + '"' +
								' data-status="' + esc(p.status) + '" data-price="' + esc(p.price) + '"' +
								' data-slug="' + esc(p.slug) + '" data-plan="' + esc(p.plan) + '">' +
								'<span class="swb-hit__name">' + esc(p.name) +
									(p.tier ? ' <span class="swb-hit__tier">' + esc(p.tier) + '</span>' : '') + '</span>' +
								'<span class="swb-hit__meta"><code>#' + esc(p.id) + '</code>' +
									(p.status ? '<span class="swb-pill swb-pill--warning">' + esc(p.status) + '</span>' : '') + price +
									(already ? '<span class="swb-pill">' + esc(t.mapped) + '</span>' : '') + '</span>' +
								'</button>';
						}).join('') : '<p class="swb-results__empty">' + esc(t.none) + '</p>';
						results.hidden = false;
					});
			}, 250);
		});

		// Same markup as signet_bridge_row_html(), so a new row looks saved.
		function addRow(hit) {
			var d = hit.dataset, n = 'signet_bridge_map_rows[' + nextIdx + ']';
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><span class="swb-map__name">' + esc(d.name) + '</span>' +
					'<span class="swb-map__meta">' + (d.tier ? '<span>' + esc(d.tier) + '</span>' : '') +
					'<code>#' + esc(d.id) + '</code>' +
					(d.status ? '<span class="swb-pill swb-pill--warning">' + esc(d.status) + '</span>' : '') + '</span>' +
					'<input type="hidden" class="swb-id" name="' + n + '[id]" value="' + esc(d.id) + '"></td>' +
				'<td><input type="text" class="swb-field__input" list="swb-products" required aria-label="' + esc(t.slug) + '"' +
					' name="' + n + '[product]" placeholder="my-plugin" value="' + esc(d.slug) + '"></td>' +
				'<td><input type="text" class="swb-field__input" list="swb-plans" required aria-label="' + esc(t.plan) + '"' +
					' name="' + n + '[plan]" placeholder="pro" value="' + esc(d.plan) + '"></td>' +
				'<td><input type="text" class="swb-field__input" inputmode="decimal" aria-label="' + esc(t.price) + '"' +
					' name="' + n + '[price]" value="' + esc(d.price) + '"></td>' +
				'<td><button type="button" class="swb-remove" aria-label="' + esc(t.remove) + '">' +
					'<span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td>';
			tbody.appendChild(tr);
			nextIdx++;
			close();
			search.value = '';
			tr.querySelector('input[list="swb-products"]').focus();
		}

		results.addEventListener('click', function (e) {
			var hit = e.target.closest('.swb-hit');
			// dataset.id guard: anything without one is not a product row, and
			// building a mapping from an undefined ID is how a row that maps
			// nothing gets saved.
			if (!hit || hit.disabled || !hit.dataset.id || mappedIds().indexOf(hit.dataset.id) !== -1) return;
			addRow(hit);
		});

		// Keyboard: arrows move between results, Enter in the search box picks
		// the first one (and never submits the settings form), Escape closes.
		search.addEventListener('keydown', function (e) {
			var first = results.hidden ? null : hits()[0];
			if (e.key === 'Enter') {
				e.preventDefault();
				if (first) addRow(first);
			} else if (e.key === 'ArrowDown' && first) {
				e.preventDefault();
				first.focus();
			}
		});
		results.addEventListener('keydown', function (e) {
			if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
			e.preventDefault();
			var list = hits(), i = list.indexOf(document.activeElement) + (e.key === 'ArrowDown' ? 1 : -1);
			if (i < 0) search.focus(); else if (list[i]) list[i].focus();
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !results.hidden) { close(); search.focus(); }
		});
		document.addEventListener('click', function (e) {
			if (!results.contains(e.target) && e.target !== search) close();
		});

		tbody.addEventListener('click', function (e) {
			var btn = e.target.closest('.swb-remove');
			if (btn) btn.closest('tr').remove();
		});

		// The clipboard API needs a secure context; plain-http stores fall
		// back to execCommand on the selected field.
		copy.addEventListener('click', function () {
			var field = document.getElementById('swb-webhook-url'), label = copy.querySelector('span:not(.dashicons)');
			function done() {
				label.textContent = t.copied;
				setTimeout(function () { label.textContent = t.copy; }, 2000);
			}
			field.select();
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(field.value).then(done);
			} else if (document.execCommand('copy')) {
				done();
			}
		});
	})();
	</script>
	<?php
}

/**
 * One saved mapping row, with the Woo side resolved live: real product name,
 * tier label for variations, status badge for drafts, current price prefilled.
 * A wrong or vanished ID renders as an explicit warning instead of silently
 * dropping a paid order's licence.
 */
function signet_bridge_row_html( $i, $row ) {
	$pid     = (int) $row['id'];
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
	$price   = '';
	if ( $product && 'trash' !== $product->get_status() ) {
		$meta = '';
		if ( $product->is_type( 'variation' ) && function_exists( 'wc_get_formatted_variation' ) ) {
			$tier = wp_strip_all_tags( wc_get_formatted_variation( $product, true ) );
			if ( '' !== $tier ) {
				$meta .= '<span>' . esc_html( $tier ) . '</span>';
			}
		}
		$meta .= '<code>#' . $pid . '</code>';
		if ( 'publish' !== $product->get_status() ) {
			$meta .= '<span class="swb-pill swb-pill--warning">' . esc_html( $product->get_status() ) . '</span>';
		}
		$name  = '<span class="swb-map__name">' . esc_html( $product->get_name() ) . '</span>'
			. '<span class="swb-map__meta">' . $meta . '</span>';
		$price = $product->get_regular_price();
	} else {
		$name = '<span class="swb-map__missing"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' .
			sprintf(
				/* translators: %d: the WooCommerce product ID this mapping row points at. */
				esc_html__( 'Unknown product #%d', 'signet-bridge' ),
				$pid
			) . '</span>';
	}
	$n = 'signet_bridge_map_rows[' . $i . ']';
	return '<tr><td>' . $name .
		'<input type="hidden" class="swb-id" name="' . $n . '[id]" value="' . $pid . '"></td>' .
		'<td><input type="text" class="swb-field__input" list="swb-products" required aria-label="' . esc_attr__( 'Signet product slug', 'signet-bridge' ) . '"' .
			' name="' . $n . '[product]" value="' . esc_attr( $row['product'] ) . '"></td>' .
		'<td><input type="text" class="swb-field__input" list="swb-plans" required aria-label="' . esc_attr__( 'Plan', 'signet-bridge' ) . '"' .
			' name="' . $n . '[plan]" value="' . esc_attr( $row['plan'] ) . '"></td>' .
		'<td><input type="text" class="swb-field__input" inputmode="decimal" aria-label="' . esc_attr__( 'Price', 'signet-bridge' ) . '"' .
			' name="' . $n . '[price]" value="' . esc_attr( $price ) . '"></td>' .
		'<td><button type="button" class="swb-remove" aria-label="' . esc_attr__( 'Remove row', 'signet-bridge' ) . '">' .
			'<span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td></tr>';
}

/**
 * The resolver every order walks: Woo product/variation ID => what to issue.
 * Merges the legacy textarea (bundles, manual lines) with the structured rows
 * from the repeater UI; a structured row wins over a legacy line for the same
 * ID. Output shape is unchanged, so issuance, renewal and revocation code
 * never learned this rewrite happened.
 */
function signet_bridge_map() {
	$map = array();
	foreach ( explode( "\n", (string) get_option( 'signet_bridge_map' ) ) as $line ) {
		if ( preg_match( '/^\s*(\d+)\s*=\s*bundle:([\w-]+)\s*$/', $line, $m ) ) {
			$map[ (int) $m[1] ] = array( 'bundle', $m[2] );
		} elseif ( preg_match( '/^\s*(\d+)\s*=\s*([\w-]+)\/([\w-]+)\s*$/', $line, $m ) ) {
			$map[ (int) $m[1] ] = array( $m[2], $m[3] );
		}
	}
	foreach ( (array) get_option( 'signet_bridge_map_rows', array() ) as $row ) {
		if ( ! empty( $row['id'] ) && ! empty( $row['product'] ) && ! empty( $row['plan'] ) ) {
			$map[ (int) $row['id'] ] = array( $row['product'], $row['plan'] );
		}
	}
	return $map;
}

function signet_bridge_api( $path, $body = null ) {
	$r = wp_remote_post( get_option( 'signet_bridge_server' ) . $path, array(
		'timeout' => 10,
		'headers' => array(
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . get_option( 'signet_bridge_api_key' ),
		),
		'body'    => null === $body ? '' : wp_json_encode( $body ),
	) );
	if ( is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ) {
		return null;
	}
	return json_decode( wp_remote_retrieve_body( $r ), true );
}

/* ---- license delivery email (one per product, like Elite) ------------------ */

function signet_bridge_titlecase( $slug ) {
	return ucwords( str_replace( array( '-', '_' ), ' ', (string) $slug ) );
}

/**
 * Sends a branded, per-product license email using WooCommerce's own email
 * header/footer (so it inherits the store logo, colors and footer set under
 * WooCommerce → Settings → Emails). $data: key, product_name, plan, seats,
 * expires_at (the last three are optional and simply omitted if absent).
 * Subject/heading/body are filterable; the whole send can be switched off with
 * the `signet_bridge_send_email` filter.
 */
function signet_bridge_send_license_email( $order, $data ) {
	if ( ! apply_filters( 'signet_bridge_send_email', true, $data, $order ) ) {
		return;
	}
	if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
		return;
	}
	$to = $order->get_billing_email();
	if ( ! $to || empty( $data['key'] ) ) {
		return;
	}

	$product = $data['product_name'] ?: __( 'your plugin', 'signet-bridge' );
	$name    = $order->get_billing_first_name();
	$name    = '' !== trim( (string) $name ) ? $name : __( 'there', 'signet-bridge' );

	$subject = apply_filters(
		'signet_bridge_email_subject',
		/* translators: %s: the product name. */
		sprintf( __( "Here's your license key for %s", 'signet-bridge' ), $product ),
		$data, $order
	);
	$heading = apply_filters(
		'signet_bridge_email_heading',
		/* translators: %s: the product name. */
		sprintf( __( 'Your %s license', 'signet-bridge' ), $product ),
		$data, $order
	);

	// Detail rows, mirroring what customers expect from a license email.
	$rows = array();
	$rows[ __( 'Product', 'signet-bridge' ) ]     = esc_html( $product );
	$rows[ __( 'License key', 'signet-bridge' ) ] =
		'<code style="font-size:15px;background:#f6f7f7;padding:4px 8px;border-radius:4px">'
		. esc_html( $data['key'] ) . '</code>';
	if ( ! empty( $data['plan'] ) ) {
		$rows[ __( 'License type', 'signet-bridge' ) ] = esc_html( signet_bridge_titlecase( $data['plan'] ) );
	}
	if ( ! empty( $data['seats'] ) ) {
		$rows[ __( 'Site limit', 'signet-bridge' ) ] = (int) $data['seats'];
	}
	if ( array_key_exists( 'expires_at', $data ) ) {
		$rows[ __( 'Valid until', 'signet-bridge' ) ] = empty( $data['expires_at'] )
			? __( 'Lifetime (no expiry)', 'signet-bridge' )
			: date_i18n( get_option( 'date_format' ), (int) $data['expires_at'] );
	}

	$table = '<table cellspacing="0" cellpadding="8" border="0" style="width:100%;border-collapse:collapse;margin:8px 0 16px">';
	foreach ( $rows as $label => $value ) {
		$table .= '<tr><td style="border-bottom:1px solid #eee;color:#555;width:140px">'
			. esc_html( $label ) . '</td><td style="border-bottom:1px solid #eee">' . $value . '</td></tr>';
	}
	$table .= '</table>';

	/* translators: %s: the customer's first name. */
	$body  = '<p>' . sprintf( esc_html__( 'Hi %s,', 'signet-bridge' ), esc_html( $name ) ) . '</p>';
	$body .= '<p>' . sprintf(
		/* translators: %s: the product name. */
		wp_kses( __( 'Thank you for purchasing <strong>%s</strong>! Here are your license details. Please keep this email safe.', 'signet-bridge' ), array( 'strong' => array() ) ),
		esc_html( $product )
	) . '</p>';
	$body .= $table;
	$body .= '<p>' . esc_html__( 'Activate the license inside the plugin using the key above. If you have any questions, just reply to this email.', 'signet-bridge' ) . '</p>';

	$body = apply_filters( 'signet_bridge_email_body', $body, $data, $order );

	$mailer = WC()->mailer();
	$html   = $mailer->wrap_message( $heading, $body ); // adds the store's branded header + footer
	$mailer->send( $to, $subject, $html, "Content-Type: text/html\r\n" );
}

/* ---- issue on completed order --------------------------------------------- */

add_action( 'woocommerce_order_status_completed', 'signet_bridge_issue' );
add_action( 'signet_bridge_retry', 'signet_bridge_issue', 10, 2 );

function signet_bridge_issue( $order_id, $attempt = 0 ) {
	$order = wc_get_order( $order_id );
	$map   = signet_bridge_map();
	if ( ! $order || ! $map ) {
		return;
	}

	// WooCommerce Subscriptions renewal orders EXTEND the original keys —
	// never mint new ones (renewal = same customer keeps the same license).
	if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
		signet_bridge_renew( $order );
		return;
	}

	$keys   = $order->get_meta( '_signet_keys' ) ?: array();
	$failed = false;
	$customer = array(
		'email' => $order->get_billing_email(),
		'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
	);

	foreach ( $order->get_items() as $item ) {
		/*
		 * get_product_id() returns the PARENT for a variation, so a variable
		 * product selling several licence tiers would issue whichever plan the
		 * parent line names — every tier getting the same seats and duration.
		 * Prefer a variation's own mapping line where one exists; falling back
		 * to the parent leaves every existing product-level line working.
		 */
		$pid = $item->get_variation_id();
		if ( ! $pid || ! isset( $map[ $pid ] ) ) {
			$pid = $item->get_product_id();
		}
		if ( ! isset( $map[ $pid ] ) ) {
			continue;
		}
		$qty = max( 1, (int) $item->get_quantity() );
		// One license per unit purchased; suffix keeps each idempotent.
		for ( $i = 1; $i <= $qty; $i++ ) {
			$slot = 1 === $i ? (string) $pid : $pid . '-' . $i;
			if ( isset( $keys[ $slot ] ) ) {
				continue;
			}
			$source_id = 1 === $i ? $order_id . '-' . $pid : $order_id . '-' . $pid . '-' . $i;
			$body = array(
				'customer'        => $customer,
				'source'          => 'woocommerce',
				'source_order_id' => $source_id,
			);
			if ( 'bundle' === $map[ $pid ][0] ) {
				$body['bundle'] = $map[ $pid ][1];
			} else {
				$body['product'] = $map[ $pid ][0];
				$body['plan']    = $map[ $pid ][1];
			}
			// Server issuance is idempotent on (source, source_order_id) — retries are safe.
			$res = signet_bridge_api( '/v1/licenses', $body );
			if ( isset( $res['keys'] ) ) { // bundle: one key per member product
				$keys[ $slot ] = $res['keys'];
				$order->add_order_note( sprintf( 'Signet bundle licenses issued (%s): %s',
					$map[ $pid ][1], implode( ', ', $res['keys'] ) ) );
				foreach ( $res['keys'] as $pslug => $bkey ) {
					signet_bridge_send_license_email( $order, array(
						'key'          => $bkey,
						'product_name' => signet_bridge_titlecase( $pslug ),
					) );
				}
			} elseif ( isset( $res['key'] ) ) {
				$keys[ $slot ] = $res['key'];
				$order->add_order_note( sprintf( 'Signet license issued for %s: %s', $map[ $pid ][0], $res['key'] ) );
				// Rich fields come from the enriched issue response; fall back to the
				// Woo line item + map so this still works against older servers.
				signet_bridge_send_license_email( $order, array(
					'key'          => $res['key'],
					'product_name' => $res['product_name'] ?? $item->get_name(),
					'plan'         => $res['plan'] ?? $map[ $pid ][1],
					'seats'        => $res['seats'] ?? null,
					'expires_at'   => $res['expires_at'] ?? null,
				) );
			} else {
				$failed = true;
			}
		}
	}
	$order->update_meta_data( '_signet_keys', $keys );
	$order->save();

	if ( $failed && $attempt < 24 ) { // customer paid — never silently drop their key
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'signet_bridge_retry', array( $order_id, $attempt + 1 ) );
	}
}

/** Extend every key from the subscription's parent order (renewal semantics). */
function signet_bridge_renew( $order ) {
	$subscriptions = wcs_get_subscriptions_for_renewal_order( $order );

	// Collect first, extend after. Two subscriptions can share one parent order,
	// and each one walks that parent's whole key list — so extending inside the
	// loop granted the same key two renewals' worth of days. Keyed by the licence
	// key so a duplicate collapses instead of doubling.
	$keys = array();
	foreach ( $subscriptions as $subscription ) {
		$parent = $subscription->get_parent();
		if ( ! $parent ) {
			continue;
		}
		foreach ( (array) $parent->get_meta( '_signet_keys' ) as $entry ) {
			foreach ( (array) $entry as $key ) { // flat key or bundle key-map
				$keys[ $key ] = true;
			}
		}
	}

	foreach ( array_keys( $keys ) as $key ) {
		// `array()` encodes as `[]` — a JSON *array*, which the endpoint rejects
		// with a 422. Every renewal failed this way, silently: the customer paid
		// and their licence still expired, recorded only in an order note. An
		// explicit null says what is meant, and encodes as an object: the server
		// reads a missing `days` as "the plan's own term", which is what a
		// renewal is.
		$res = signet_bridge_api(
			'/v1/licenses/' . rawurlencode( $key ) . '/extend',
			array( 'days' => null )
		);
		$order->add_order_note( $res
			? 'Signet license extended: ' . $key
			: 'Signet extend FAILED (extend manually in the dashboard): ' . $key );
	}
	$order->save();
}

/* ---- revoke on refund / cancellation --------------------------------------- */

add_action( 'woocommerce_order_status_refunded', 'signet_bridge_revoke' );
add_action( 'woocommerce_order_status_cancelled', 'signet_bridge_revoke' );

add_action( 'signet_bridge_revoke_retry', 'signet_bridge_revoke', 10, 2 );

function signet_bridge_revoke( $order_id, $attempt = 1 ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$failed = false;
	foreach ( signet_bridge_flat_keys( $order ) as $key ) {
		if ( signet_bridge_api( '/v1/licenses/' . rawurlencode( $key ) . '/revoke' ) ) {
			$order->add_order_note( 'Signet license revoked: ' . $key );
		} else {
			$failed = true;
			$order->add_order_note( 'Signet revoke FAILED (revoke manually in the dashboard): ' . $key );
		}
	}
	$order->save();

	// Issuing retries for 24 hours because "customer paid — never silently drop
	// their key". Revoking had no retry at all, which is the asymmetry the wrong
	// way round: a failed issue costs goodwill, a failed revoke leaves a refunded
	// customer with a working licence indefinitely. Revoke is idempotent server
	// side — it just sets the same status — so retrying is free.
	if ( $failed && $attempt < 24 ) {
		wp_schedule_single_event(
			time() + HOUR_IN_SECONDS,
			'signet_bridge_revoke_retry',
			array( $order_id, $attempt + 1 )
		);
	}
}

/* ---- show keys to the customer (order page + emails) ------------------------ */

add_action( 'woocommerce_order_details_after_order_table', 'signet_bridge_show_keys' );
// Three args, because the email hook passes $sent_to_admin and $plain_text and
// the plain-text branch matters: WooCommerce sends a text/plain alternative to
// customers whose email preference is plain, and this rendered its HTML table
// into it verbatim — a wall of markup wrapped around the one thing the customer
// opened the mail to read.
add_action( 'woocommerce_email_after_order_table', 'signet_bridge_show_keys', 10, 3 );

/**
 * The keys meta flattened to "what to call it" => "the key", for the plain-text
 * email. Same resolution the HTML table does — Woo product name where the slot
 * still resolves, the raw slot where it does not — kept in one place so the two
 * renderings cannot drift into naming the same licence differently.
 */
function signet_bridge_key_lines( $keys ) {
	$lines = array();
	foreach ( (array) $keys as $slot => $entry ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $slot ) : null;
		$label   = $product ? $product->get_name() : (string) $slot;
		if ( is_array( $entry ) ) {
			foreach ( $entry as $product_slug => $key ) {
				$lines[ $label . ' (' . $product_slug . ')' ] = $key;
			}
		} else {
			$lines[ $label ] = $entry;
		}
	}
	return $lines;
}

/** Keys meta values are either a string or (for bundles) a product=>key map. */
function signet_bridge_flat_keys( $order ) {
	$flat = array();
	foreach ( (array) $order->get_meta( '_signet_keys' ) as $entry ) {
		foreach ( (array) $entry as $key ) {
			$flat[] = $key;
		}
	}
	return $flat;
}

function signet_bridge_show_keys( $order, $sent_to_admin = false, $plain_text = false ) {
	$keys = is_object( $order ) ? $order->get_meta( '_signet_keys' ) : array();
	if ( ! $keys ) {
		return;
	}

	if ( $plain_text ) {
		echo "\n" . esc_html( wp_strip_all_tags( __( 'License keys', 'signet-bridge' ) ) ) . "\n";
		foreach ( signet_bridge_key_lines( $keys ) as $label => $key ) {
			echo esc_html( $label . ': ' . $key ) . "\n";
		}
		echo "\n";
		return;
	}

	echo '<h2>' . esc_html__( 'License keys', 'signet-bridge' ) . '</h2><table class="td" cellpadding="6" style="width:100%">';
	foreach ( $keys as $slot => $entry ) {
		$pid     = (int) $slot; // "123" or "123-2" both map to product 123
		$product = wc_get_product( $pid );
		$label   = $product ? $product->get_name() : $slot;
		if ( is_array( $entry ) ) {
			foreach ( $entry as $product_slug => $key ) {
				echo '<tr><td>' . esc_html( $label . ' (' . $product_slug . ')' ) . '</td><td><code>'
					. esc_html( $key ) . '</code></td></tr>';
			}
		} else {
			echo '<tr><td>' . esc_html( $label ) . '</td><td><code>' . esc_html( $entry ) . '</code></td></tr>';
		}
	}
	echo '</table>';
}

/* ---- inbound events from Signet --------------------------------------------
 * Signet does not send mail; this does. The store already has the
 * deliverability, the templates and a From: address customers recognise from
 * their order, so a licence email that arrives from here lands in an inbox
 * rather than a spam folder — which a brand-new sender on a VPS would not.
 */

add_action( 'rest_api_init', function () {
	register_rest_route( 'signet/v1', '/event', array(
		'methods'             => 'POST',
		'callback'            => 'signet_bridge_receive',
		// The HMAC *is* the authentication. Anything less than open here would
		// reject Signet itself, which posts without a WordPress session.
		'permission_callback' => '__return_true',
	) );
} );

function signet_bridge_receive( WP_REST_Request $request ) {
	$secret = (string) get_option( 'signet_bridge_webhook_secret' );
	if ( '' === $secret ) {
		return new WP_REST_Response( array( 'error' => 'not configured' ), 503 );
	}

	// Signature covers timestamp + raw body, so a captured request cannot be
	// replayed later and the payload cannot be edited in flight.
	$body = $request->get_body();
	$ts   = (string) $request->get_header( 'x-signet-timestamp' );
	$sig  = preg_replace( '/^sha256=/', '', (string) $request->get_header( 'x-signet-signature' ) );

	if ( ! ctype_digit( $ts ) || abs( time() - (int) $ts ) > 300 ) {
		return new WP_REST_Response( array( 'error' => 'stale timestamp' ), 401 );
	}
	$want = hash_hmac( 'sha256', $ts . '.' . $body, $secret );
	if ( ! hash_equals( $want, $sig ) ) {
		return new WP_REST_Response( array( 'error' => 'bad signature' ), 401 );
	}

	$evt = json_decode( $body, true );
	if ( ! is_array( $evt ) || empty( $evt['event'] ) || empty( $evt['data']['customer']['email'] ) ) {
		return new WP_REST_Response( array( 'error' => 'malformed' ), 400 );
	}

	$sent = signet_bridge_mail_event( $evt['event'], $evt['data'] );
	// A 2xx tells Signet to stop retrying, so only return one if the mail was
	// actually handed off. A false from wp_mail is exactly the case worth
	// retrying — an SMTP hiccup should not cost the customer their key.
	return new WP_REST_Response( array( 'ok' => $sent ), $sent ? 200 : 500 );
}

function signet_bridge_mail_event( $event, $data ) {
	// Every field below `customer.email` is optional as far as this function is
	// concerned. The payload is validated at the door for the two things without
	// which nothing can happen — an event name and somewhere to send it — and a
	// newer Signet is free to send an event carrying fewer fields than this
	// version expects. Reading them defensively means that arrives as a slightly
	// sparser email rather than a PHP warning and a 500 that makes Signet retry
	// a payload it will never send differently.
	$to   = $data['customer']['email'];
	$name = ! empty( $data['customer']['name'] ) ? $data['customer']['name'] : __( 'there', 'signet-bridge' );
	$prod = $data['product_name'] ?? ( $data['product'] ?? '' );
	$prod = '' !== trim( (string) $prod ) ? $prod : __( 'your plugin', 'signet-bridge' );
	$key  = $data['key'] ?? '';
	$when = ! empty( $data['expires_at'] )
		? date_i18n( get_option( 'date_format' ), (int) $data['expires_at'] )
		: '';

	switch ( $event ) {
		case 'license.issued':
			/* translators: %s: the product name. */
			$subject = sprintf( __( 'Your %s license key', 'signet-bridge' ), $prod );
			/* translators: %s: the product name. */
			$heading = sprintf( __( 'Your %s license', 'signet-bridge' ), $prod );
			$intro   = sprintf(
				/* translators: %s: the product name. */
				esc_html__( 'Here is your license key for %s.', 'signet-bridge' ), esc_html( $prod ) );
			$outro   = esc_html__( 'Activate the license inside the plugin using the key above. If you have any questions, just reply to this email.', 'signet-bridge' );
			break;

		case 'license.expiring':
			$left    = isset( $data['days_left'] ) ? (int) $data['days_left'] : 0;
			$subject = sprintf(
				/* translators: 1: product name, 2: number of days */
				_n( 'Your %1$s license expires in %2$d day',
					'Your %1$s license expires in %2$d days', $left, 'signet-bridge' ),
				$prod, $left );
			/* translators: %s: the product name. */
			$heading = sprintf( __( 'Your %s license is expiring', 'signet-bridge' ), $prod );
			$intro   = sprintf(
				/* translators: 1: the product name, 2: the date the licence expires. */
				esc_html__( 'Your %1$s license expires on %2$s.', 'signet-bridge' ),
				esc_html( $prod ), esc_html( $when ) );
			$outro   = isset( $data['after_expiry'] ) && 'updates' === $data['after_expiry']
				? esc_html__( 'It keeps working after that, without new versions. Renew before then and the updates continue.', 'signet-bridge' )
				: esc_html__( 'Renew before then and it keeps working without interruption.', 'signet-bridge' );
			break;

		case 'license.expired':
			/* translators: %s: the product name. */
			$subject = sprintf( __( 'Your %s license has expired', 'signet-bridge' ), $prod );
			/* translators: %s: the product name. */
			$heading = sprintf( __( 'Your %s license has expired', 'signet-bridge' ), $prod );
			$intro   = sprintf(
				/* translators: 1: the product name, 2: the date the licence expires. */
				esc_html__( 'Your %1$s license expired on %2$s.', 'signet-bridge' ),
				esc_html( $prod ), esc_html( $when ) );
			$outro   = isset( $data['after_expiry'] ) && 'stop' === $data['after_expiry']
				? esc_html__( 'Updates and support have stopped, and licensed features stop after the grace period. Renewing turns everything back on.', 'signet-bridge' )
				: esc_html__( 'The plugin keeps running, but updates and support have stopped. Renewing turns them back on.', 'signet-bridge' );
			break;

		case 'license.revoked':
			/* translators: %s: the product name. */
			$subject = sprintf( __( 'Your %s license has been cancelled', 'signet-bridge' ), $prod );
			/* translators: %s: the product name. */
			$heading = sprintf( __( 'Your %s license has been cancelled', 'signet-bridge' ), $prod );
			$intro   = sprintf(
				/* translators: %s: the product name. */
				esc_html__( 'Your %s license has been cancelled and is no longer active.', 'signet-bridge' ),
				esc_html( $prod ) );
			$outro   = esc_html__( 'If you think this is a mistake, reply to this email and we will look into it.', 'signet-bridge' );
			break;

		default:
			// An event this version does not know about is not an error — a
			// newer Signet must not make an older bridge retry forever.
			return true;
	}

	// Same detail table the purchase email uses, so a renewal notice and a
	// delivery email look like they came from the same company.
	$rows = array( __( 'Product', 'signet-bridge' ) => esc_html( $prod ) );
	if ( '' !== $key ) {
		// Omitted rather than rendered empty when absent: an empty code block
		// under "License key" reads as "your key is blank", which is a support
		// ticket the notice itself caused.
		$rows[ __( 'License key', 'signet-bridge' ) ] =
			'<code style="font-size:15px;background:#f6f7f7;padding:4px 8px;border-radius:4px">'
			. esc_html( $key ) . '</code>';
	}
	if ( array_key_exists( 'expires_at', $data ) ) {
		$rows[ __( 'Valid until', 'signet-bridge' ) ] = empty( $data['expires_at'] )
			? __( 'Lifetime (no expiry)', 'signet-bridge' )
			: esc_html( $when );
	}
	$table = '<table cellspacing="0" cellpadding="8" border="0" style="width:100%;border-collapse:collapse;margin:8px 0 16px">';
	foreach ( $rows as $label => $value ) {
		$table .= '<tr><td style="border-bottom:1px solid #eee;color:#555;width:140px">'
			. esc_html( $label ) . '</td><td style="border-bottom:1px solid #eee">' . $value . '</td></tr>';
	}
	$table .= '</table>';

	/* translators: %s: the customer's first name. */
	$body  = '<p>' . sprintf( esc_html__( 'Hi %s,', 'signet-bridge' ), esc_html( $name ) ) . '</p>';
	$body .= '<p>' . $intro . '</p>';
	$body .= $table;
	$body .= '<p>' . $outro . '</p>';
	// Where the seller's buyers renew (the plan's renew link in Signet). Only for notices about the date.
	if ( ! empty( $data['renew_url'] ) && in_array( $event, array( 'license.expiring', 'license.expired' ), true ) ) {
		$body .= '<p><a href="' . esc_url( $data['renew_url'], array( 'https' ) ) . '">' . esc_html__( 'Renew your license', 'signet-bridge' ) . '</a></p>';
	}

	$subject = apply_filters( 'signet_bridge_event_subject', $subject, $event, $data );
	$heading = apply_filters( 'signet_bridge_event_heading', $heading, $event, $data );
	$body    = apply_filters( 'signet_bridge_event_body', $body, $event, $data );

	// Through WooCommerce's mailer, not wp_mail: wrap_message() applies the
	// store's branded header and footer, which is what an email designer plugin
	// styles. Sent plain, these arrived as bare text next to purchase emails
	// that were fully branded — same sender, two different companies to look at.
	if ( function_exists( 'WC' ) && WC()->mailer() ) {
		$mailer = WC()->mailer();
		return (bool) $mailer->send(
			$to, $subject, $mailer->wrap_message( $heading, $body ),
			"Content-Type: text/html\r\n" );
	}

	// WooCommerce inactive: still deliver, just unstyled. A notice that arrives
	// plain beats one that does not arrive.
	return (bool) wp_mail( $to, $subject, $body,
		array( 'Content-Type: text/html; charset=UTF-8' ) );
}
