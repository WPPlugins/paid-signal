<?php
/**
 * Plugin Name:       Paid Signal
 * Description:       Tells your ad platforms about the orders that were actually paid. Connects your WooCommerce store to the Paid Signal service.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.4
 * Author:            Paid Signal
 * Author URI:        https://paidsignal.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paid-signal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PAIDSIGNAL_VERSION', '1.0.0' );
if ( ! defined( 'PAIDSIGNAL_API' ) ) {
	define( 'PAIDSIGNAL_API', 'https://app.paidsignal.app/woocommerce' );
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/* Nothing leaves the site until the merchant presses Connect. */
function paidsignal_connection() {
	$c = get_option( 'paidsignal_connection' );
	return is_array( $c ) && ! empty( $c['secret'] ) ? $c : null;
}

function paidsignal_t( $en, $ar ) {
	return 0 === strpos( get_user_locale(), 'ar' ) ? $ar : $en;
}

/* ---- talking to the service --------------------------------------------- */

/** A signed POST. Returns the decoded answer, or WP_Error. */
function paidsignal_call( $path, array $body = array() ) {
	$c = paidsignal_connection();
	if ( ! $c ) {
		return new WP_Error( 'paidsignal_off', 'not connected' );
	}
	$raw = wp_json_encode( (object) $body );
	$ts  = (string) time();
	$res = wp_remote_post(
		PAIDSIGNAL_API . $path,
		array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type'   => 'application/json',
				'X-PS-Store'     => $c['store_id'],
				'X-PS-Timestamp' => $ts,
				'X-PS-Signature' => hash_hmac( 'sha256', $ts . '.' . $raw, $c['secret'] ),
			),
			'body'    => $raw,
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = wp_remote_retrieve_response_code( $res );
	if ( 402 === (int) $code ) {
		return new WP_Error( 'paidsignal_unpaid', 'no subscription' );
	}
	if ( 200 !== (int) $code ) {
		return new WP_Error( 'paidsignal_http', 'the service answered ' . $code );
	}
	$out = json_decode( wp_remote_retrieve_body( $res ), true );
	return is_array( $out ) ? $out : array();
}

/* ---- connect ------------------------------------------------------------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'paidsignal/v1',
			'/verify',
			array(
				'methods'             => 'GET',
				// Public on purpose: it answers only to the hash of a challenge that exists for one minute, and never reveals it.
				'permission_callback' => '__return_true',
				'callback'            => function ( WP_REST_Request $r ) {
					$c = (string) get_transient( 'paidsignal_challenge' );
					if ( '' === $c || ! hash_equals( hash( 'sha256', $c ), (string) $r->get_param( 'h' ) ) ) {
						return new WP_REST_Response( array(), 404 );
					}
					return new WP_REST_Response( array( 'proof' => hash( 'sha256', 'paidsignal:' . $c ) ), 200 );
				},
			)
		);
	}
);

function paidsignal_guard( $action ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html( paidsignal_t( 'You are not allowed to do this.', 'مش مسموح لك تعمل ده.' ) ) );
	}
	check_admin_referer( $action );
}

function paidsignal_back( $notice ) {
	wp_safe_redirect( admin_url( 'admin.php?page=paid-signal&paidsignal_notice=' . rawurlencode( $notice ) ) );
	exit;
}

add_action(
	'admin_post_paidsignal_connect',
	function () {
		paidsignal_guard( 'paidsignal_connect' );
		$challenge = wp_generate_password( 48, false );
		set_transient( 'paidsignal_challenge', $challenge, MINUTE_IN_SECONDS );
		$res = wp_remote_post(
			PAIDSIGNAL_API . '/connect',
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'site_url'  => home_url(),
						'challenge' => $challenge,
						'name'      => get_bloginfo( 'name' ),
						'country'   => WC()->countries->get_base_country(),
						'currency'  => get_woocommerce_currency(),
						'version'   => PAIDSIGNAL_VERSION,
					)
				),
			)
		);
		delete_transient( 'paidsignal_challenge' );
		$out = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $out['ok'] ) || empty( $out['secret'] ) ) {
			paidsignal_back( 'failed' );
		}
		update_option(
			'paidsignal_connection',
			array(
				'store_id' => sanitize_text_field( $out['store_id'] ),
				'secret'   => sanitize_text_field( $out['secret'] ),
			),
			true
		);
		paidsignal_back( 'connected' );
	}
);

add_action(
	'admin_post_paidsignal_open',
	function () {
		paidsignal_guard( 'paidsignal_open' );
		$out = paidsignal_call( '/session' );
		if ( is_wp_error( $out ) || empty( $out['url'] ) ) {
			paidsignal_back( 'open_failed' );
		}
		// The address comes from our own service, over a signed call.
		wp_redirect( esc_url_raw( $out['url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
);

add_action(
	'admin_post_paidsignal_disconnect',
	function () {
		paidsignal_guard( 'paidsignal_disconnect' );
		paidsignal_call( '/disconnect' );
		delete_option( 'paidsignal_connection' );
		delete_option( 'paidsignal_unpaid' );
		paidsignal_back( 'disconnected' );
	}
);

add_action(
	'admin_menu',
	function () {
		add_submenu_page( 'woocommerce', 'Paid Signal', 'Paid Signal', 'manage_woocommerce', 'paid-signal', 'paidsignal_page' );
	}
);

function paidsignal_button( $action, $label, $class = 'button button-primary', $blank = false ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $blank ? ' target="_blank"' : '' ) . ' style="display:inline-block;margin-inline-end:8px">';
	echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
	wp_nonce_field( $action );
	echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
}

function paidsignal_unpaid_text() {
	return paidsignal_t( 'Paid Signal is paused: the free trial or subscription has ended. Open Paid Signal and subscribe to continue.', 'Paid Signal متوقف: التجربة المجانية أو الاشتراك انتهى. افتح Paid Signal واشترك عشان الخدمة تكمل.' );
}

add_action(
	'admin_notices',
	function () {
		$screen = get_current_screen();
		if ( ! get_option( 'paidsignal_unpaid' ) || ! current_user_can( 'manage_woocommerce' ) || ( $screen && 'woocommerce_page_paid-signal' === $screen->id ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html( paidsignal_unpaid_text() ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=paid-signal' ) ) . '">Paid Signal</a></p></div>';
	}
);

function paidsignal_page() {
	$notices = array(
		'connected'    => paidsignal_t( 'Your store is connected.', 'متجرك اتوصل.' ),
		'disconnected' => paidsignal_t( 'Disconnected. Nothing more is sent.', 'اتفصل. مفيش حاجة تانية هتتبعت.' ),
		'failed'       => paidsignal_t( 'Could not connect. Your site must be public, on https, with the WordPress REST API reachable.', 'التوصيل ما تمّش. لازم موقعك يكون متاح للعامة وعلى https، والـ REST API بتاع WordPress شغال.' ),
		'open_failed'  => paidsignal_t( 'Could not open Paid Signal. Try again.', 'Paid Signal ما فتحش. جرّب تاني.' ),
	);
	$n = isset( $_GET['paidsignal_notice'] ) ? sanitize_key( wp_unslash( $_GET['paidsignal_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	echo '<div class="wrap"><h1>Paid Signal</h1>';
	if ( isset( $notices[ $n ] ) ) {
		echo '<div class="notice is-dismissible"><p>' . esc_html( $notices[ $n ] ) . '</p></div>';
	}
	if ( paidsignal_connection() ) {
		// Asked here so the notice goes away as soon as the merchant has subscribed.
		$status = paidsignal_call( '/status' );
		if ( ! is_wp_error( $status ) && isset( $status['open'] ) ) {
			if ( $status['open'] ) {
				delete_option( 'paidsignal_unpaid' );
			} else {
				update_option( 'paidsignal_unpaid', 1, false );
				echo '<div class="notice notice-warning inline"><p>' . esc_html( paidsignal_unpaid_text() ) . '</p></div>';
			}
		}
		echo '<p>' . esc_html( paidsignal_t( 'Connected. Set up your ad channels and see your paid orders inside Paid Signal.', 'المتجر متوصل. ظبّط قنوات الإعلانات وشوف الأوردرات المدفوعة جوه Paid Signal.' ) ) . '</p>';
		paidsignal_button( 'paidsignal_open', paidsignal_t( 'Open Paid Signal', 'افتح Paid Signal' ), 'button button-primary', true );
		paidsignal_button( 'paidsignal_disconnect', paidsignal_t( 'Disconnect', 'افصل المتجر' ), 'button' );
	} else {
		echo '<p>' . esc_html( paidsignal_t( 'Paid Signal is a paid service with a 7-day free trial. When you connect, this store sends its orders to paidsignal.app: the order, the items, the customer name, email, phone and area, the IP address and browser, and the ad click that brought them.', 'Paid Signal خدمة مدفوعة فيها تجربة 7 أيام مجانًا. لما توصّل، المتجر هيبعت أوردراته لـ paidsignal.app: الأوردر والمنتجات، واسم العميل وإيميله وموبايله ومنطقته، وعنوان الـ IP والمتصفح، وضغطة الإعلان اللي جابته.' ) ) . '</p>';
		echo '<p><a href="https://app.paidsignal.app/terms" target="_blank" rel="noopener">' . esc_html( paidsignal_t( 'Terms', 'الشروط' ) ) . '</a> · <a href="https://app.paidsignal.app/privacy" target="_blank" rel="noopener">' . esc_html( paidsignal_t( 'Privacy', 'الخصوصية' ) ) . '</a></p>';
		paidsignal_button( 'paidsignal_connect', paidsignal_t( 'Connect', 'وصّل المتجر' ) );
	}
	echo '</div>';
}

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=paid-signal' ) ) . '">' . esc_html( paidsignal_t( 'Settings', 'الإعدادات' ) ) . '</a>' );
		return $links;
	}
);

/* ---- the ad click ---------------------------------------------------------
 * Written by the browser, so a cached page still records it. Kept in this
 * site's own cookie for 90 days, and read once, when an order is placed. */

add_action(
	'wp_footer',
	function () {
		if ( ! paidsignal_connection() ) {
			return;
		}
		wp_print_inline_script_tag(
			"(function(){try{if(typeof window.wp_has_consent==='function'&&!window.wp_has_consent('marketing'))return;"
			. "var q=new URLSearchParams(location.search),o={},ids=['fbclid','ttclid','gclid','gbraid','wbraid','ScCid'],u=['utm_source','utm_medium','utm_campaign','utm_content','utm_term'],hit=false;"
			. "ids.concat(u).forEach(function(k){var v=q.get(k);if(v){o[k==='ScCid'?'sccid':k]=v.slice(0,300);hit=true;}});"
			. "var had=/(?:^|; )ps_click=/.test(document.cookie),r=document.referrer&&document.referrer.indexOf(location.origin)!==0?document.referrer:'';"
			. "if(!hit&&(had||!r))return;o.clicked_at=new Date().toISOString();o.referrer=r.slice(0,300);o.landing=(location.origin+location.pathname).slice(0,300);"
			. "document.cookie='ps_click='+encodeURIComponent(JSON.stringify(o))+';path=/;max-age=7776000;SameSite=Lax'+(location.protocol==='https:'?';Secure':'');}catch(e){}})();"
		);
	}
);

function paidsignal_capture( $order ) {
	if ( ! paidsignal_connection() || ! $order instanceof WC_Order ) {
		return;
	}
	$t = array();
	if ( ! empty( $_COOKIE['ps_click'] ) ) {
		$raw = json_decode( sanitize_text_field( wp_unslash( $_COOKIE['ps_click'] ) ), true );
		foreach ( array( 'fbclid', 'ttclid', 'gclid', 'gbraid', 'wbraid', 'sccid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'referrer', 'landing', 'clicked_at' ) as $k ) {
			if ( ! empty( $raw[ $k ] ) && is_string( $raw[ $k ] ) ) {
				$t[ $k ] = sanitize_text_field( substr( $raw[ $k ], 0, 300 ) );
			}
		}
	}
	// Meta's own cookies, when its pixel is on the site.
	foreach ( array( '_fbc' => 'fbc', '_fbp' => 'fbp' ) as $cookie => $k ) {
		if ( ! empty( $_COOKIE[ $cookie ] ) ) {
			$t[ $k ] = sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) );
		}
	}
	if ( $t ) {
		$order->update_meta_data( '_paidsignal_tracking', $t );
		$order->save_meta_data();
	}
	paidsignal_queue( $order->get_id() );
}
add_action( 'woocommerce_checkout_order_created', 'paidsignal_capture' );
add_action( 'woocommerce_store_api_checkout_order_processed', 'paidsignal_capture' );

/* ---- sending orders --------------------------------------------------------
 * Through Action Scheduler, so checkout never waits for us. An order stays
 * marked until the service has it; an hourly pass picks up any still marked. */

function paidsignal_queue( $order_id, $attempt = 0, $delay = 0 ) {
	if ( ! paidsignal_connection() || ! function_exists( 'as_enqueue_async_action' ) ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
		return;
	}
	$order->update_meta_data( '_paidsignal_pending', '1' );
	$order->save_meta_data();
	$args = array( (int) $order_id, (int) $attempt );
	if ( as_has_scheduled_action( 'paidsignal_send', $args, 'paid-signal' ) && ! $delay ) {
		return;
	}
	as_schedule_single_action( time() + $delay, 'paidsignal_send', $args, 'paid-signal' );
}

add_action( 'woocommerce_order_status_changed', 'paidsignal_queue', 20, 1 );
add_action( 'woocommerce_order_refunded', 'paidsignal_queue', 20, 1 );
add_action( 'woocommerce_trash_order', 'paidsignal_queue', 20, 1 );
add_action( 'woocommerce_untrash_order', 'paidsignal_queue', 20, 1 );

function paidsignal_time( $date ) {
	return $date ? gmdate( 'c', $date->getTimestamp() ) : null;
}

function paidsignal_payload( WC_Order $o ) {
	$country = $o->get_shipping_country() ? $o->get_shipping_country() : $o->get_billing_country();
	$state   = $o->get_shipping_state() ? $o->get_shipping_state() : $o->get_billing_state();
	$states  = $country ? WC()->countries->get_states( $country ) : array();
	$items   = array();
	foreach ( $o->get_items() as $id => $item ) {
		$product = $item->get_product();
		$items[] = array(
			'id'           => $id,
			'product_id'   => $item->get_product_id(),
			'variation_id' => $item->get_variation_id(),
			'sku'          => $product ? $product->get_sku() : '',
			'name'         => $item->get_name(),
			'quantity'     => $item->get_quantity(),
			'price'        => (float) $o->get_item_total( $item, true ),
		);
	}
	return array(
		'id'                   => $o->get_id(),
		'number'               => $o->get_order_number(),
		'status'               => $o->get_status(),
		'created_at'           => paidsignal_time( $o->get_date_created() ),
		'modified_at'          => paidsignal_time( $o->get_date_modified() ),
		'paid_at'              => paidsignal_time( $o->get_date_paid() ),
		'completed_at'         => paidsignal_time( $o->get_date_completed() ),
		'currency'             => $o->get_currency(),
		'total'                => (float) $o->get_total(),
		'refunded_total'       => (float) $o->get_total_refunded(),
		'discount'             => (float) $o->get_discount_total(),
		'payment_method'       => $o->get_payment_method(),
		'payment_method_title' => $o->get_payment_method_title(),
		'created_via'          => $o->get_created_via(),
		'ip'                   => $o->get_customer_ip_address(),
		'user_agent'           => $o->get_customer_user_agent(),
		'customer'             => array(
			'first_name' => $o->get_shipping_first_name() ? $o->get_shipping_first_name() : $o->get_billing_first_name(),
			'last_name'  => $o->get_shipping_last_name() ? $o->get_shipping_last_name() : $o->get_billing_last_name(),
			'email'      => $o->get_billing_email(),
			'phone'      => $o->get_billing_phone(),
			'country'    => $country,
			'province'   => isset( $states[ $state ] ) ? html_entity_decode( $states[ $state ], ENT_QUOTES, 'UTF-8' ) : $state,
			'city'       => $o->get_shipping_city() ? $o->get_shipping_city() : $o->get_billing_city(),
		),
		'items'                => $items,
		'tracking'             => (object) ( $o->get_meta( '_paidsignal_tracking' ) ? $o->get_meta( '_paidsignal_tracking' ) : array() ),
	);
}

add_action(
	'paidsignal_send',
	function ( $order_id, $attempt = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! paidsignal_connection() ) {
			return;
		}
		$out = paidsignal_call( '/orders', array( 'orders' => array( paidsignal_payload( $order ) ) ) );
		if ( is_wp_error( $out ) && 'paidsignal_unpaid' === $out->get_error_code() ) {
			// The order stays marked; the hourly pass sends it once there is a subscription.
			update_option( 'paidsignal_unpaid', 1, false );
			return;
		}
		if ( is_wp_error( $out ) ) {
			// 1, 4, 16 and 64 minutes; after that the hourly pass takes over.
			if ( $attempt < 4 ) {
				paidsignal_queue( $order_id, $attempt + 1, MINUTE_IN_SECONDS * ( 4 ** $attempt ) );
			}
			return;
		}
		delete_option( 'paidsignal_unpaid' );
		$order->delete_meta_data( '_paidsignal_pending' );
		$order->save_meta_data();
	},
	10,
	2
);

add_action(
	'init',
	function () {
		if ( paidsignal_connection() && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'paidsignal_retry', array(), 'paid-signal' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'paidsignal_retry', array(), 'paid-signal' );
		}
	}
);

add_action(
	'paidsignal_retry',
	function () {
		$ids = wc_get_orders(
			array(
				'limit'         => 50,
				'return'        => 'ids',
				'date_modified' => '>' . ( time() - 7 * DAY_IN_SECONDS ),
				'meta_key'      => '_paidsignal_pending', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'    => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		foreach ( $ids as $id ) {
			paidsignal_queue( $id );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'paid-signal' );
		}
	}
);
