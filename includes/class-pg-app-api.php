<?php
defined( 'ABSPATH' ) || exit;

/**
 * REST API for the Store Admin mobile app: /wp-json/product-glide/v1/app/...
 *
 * Sign-in: POST app/login with the user's own WordPress login. It returns a token for that
 * phone only (stored hashed in user meta _pg_app_tokens, removed by app/logout or from
 * Users → Profile). The app sends it in the X-PG-Token header (or Authorization: Bearer).
 *
 * Only Administrators and Order Managers can sign in. Products, suppliers and settings are for
 * users who can manage WooCommerce. Secret keys (courier, WhatsApp, AI) are never sent to the app.
 */
class PG_App_API {

	const NS        = 'product-glide/v1';
	const TOKENS    = '_pg_app_tokens';
	const MAX_TRIES = 5;

	/** Default WhatsApp text the app's WhatsApp button fills in (editable in the app's settings). */
	const WA_CONFIRM = 'আসসালামু আলাইকুম {name}, {brand} থেকে বলছি। আপনার অর্ডার #{number} পেয়েছি: {items}। মোট {total} টাকা (ক্যাশ অন ডেলিভারি)। ঠিকানা: {address}। অর্ডারটি কনফার্ম করতে "জি" লিখে উত্তর দিন।';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'no_cache' ), 10, 3 );
		add_filter( 'pg_app_settings_groups', array( __CLASS__, 'pg_settings_group' ), 5 );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_devices' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_devices' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'profile_devices_save' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'profile_devices_save' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Routes                                                              */
	/* ------------------------------------------------------------------ */

	public static function routes() {
		$r = function ( $path, $methods, $cb, $perm = 'orders', $args = array() ) {
			register_rest_route(
				self::NS,
				'/app/' . $path,
				array(
					'methods'             => $methods,
					'callback'            => array( __CLASS__, $cb ),
					'permission_callback' => function () use ( $perm ) {
						do_action( 'litespeed_control_set_nocache', 'product glide app api' );
						return 'public' === $perm ? true : PG_App_API::auth( $perm );
					},
					'args'                => $args,
				)
			);
		};
		$r( 'login', 'POST', 'login', 'public' );
		$r( 'logout', 'POST', 'logout' );
		$r( 'me', 'GET', 'me' );
		$r( 'dashboard', 'GET', 'dashboard' );

		$r( 'orders', 'GET', 'orders' );
		$r( 'orders/(?P<id>\d+)', 'GET', 'order' );
		$r( 'orders/(?P<id>\d+)/status', 'POST', 'order_status' );
		$r( 'orders/(?P<id>\d+)/confirm', 'POST', 'order_confirm' );
		$r( 'orders/(?P<id>\d+)/call', 'POST', 'order_call' );
		$r( 'orders/(?P<id>\d+)/notes', 'POST', 'order_note' );
		$r( 'orders/(?P<id>\d+)/courier', 'POST', 'order_courier' );
		$r( 'orders/(?P<id>\d+)/history', 'GET', 'order_history' );
		$r( 'orders', 'POST', 'order_create' );
		$r( 'orders/(?P<id>\d+)/edit', 'POST', 'order_edit' );
		$r( 'orders/(?P<id>\d+)/reschedule', 'POST', 'order_reschedule' );
		$r( 'orders/(?P<id>\d+)/followup', 'POST', 'order_followup' );
		$r( 'orders/(?P<id>\d+)/void', 'POST', 'order_void' );
		$r( 'orders/(?P<id>\d+)/refresh', 'POST', 'order_refresh' );
		$r( 'orders/(?P<id>\d+)/fraud', 'POST', 'order_fraud' );
		$r( 'order-products', 'GET', 'order_products' );
		$r( 'geo', 'GET', 'geo' );

		$r( 'wa/inbox', 'GET', 'wa_inbox' );
		$r( 'wa/thread', 'GET', 'wa_thread' );
		$r( 'wa/reply', 'POST', 'wa_reply' );
		$r( 'wa/send', 'POST', 'wa_send' );
		$r( 'wa/template', 'POST', 'wa_template' );
		$r( 'wa/mark', 'POST', 'wa_mark' );
		$r( 'wa/media/(?P<id>\d+)', 'GET', 'wa_media' );

		$r( 'products', 'GET', 'products', 'shop' );
		$r( 'products', 'POST', 'product_save', 'shop' );
		$r( 'products/(?P<id>\d+)', 'GET', 'product', 'shop' );
		$r( 'products/(?P<id>\d+)', 'POST', 'product_save', 'shop' );
		$r( 'categories', 'GET', 'categories', 'shop' );
		$r( 'media', 'POST', 'media', 'shop' );

		$r( 'suppliers', 'GET', 'suppliers', 'shop' );
		$r( 'suppliers', 'POST', 'supplier_save', 'shop' );
		$r( 'suppliers/(?P<id>[a-z0-9]+)', 'POST', 'supplier_save', 'shop' );
		$r( 'suppliers/(?P<id>[a-z0-9]+)', 'DELETE', 'supplier_delete', 'shop' );
		$r( 'suppliers/report', 'GET', 'supplier_report', 'shop' );
		$r( 'suppliers/(?P<id>[a-z0-9]+)/payments', 'POST', 'supplier_pay', 'shop' );
		$r( 'payments/(?P<id>[a-z0-9]+)', 'DELETE', 'payment_delete', 'shop' );
		$r( 'suppliers/(?P<id>[a-z0-9]+)/receipts', 'POST', 'supplier_receive', 'shop' );
		$r( 'receipts/(?P<id>[a-z0-9]+)', 'DELETE', 'receipt_delete', 'shop' );
		$r( 'suppliers/(?P<id>[a-z0-9]+)/ledger', 'GET', 'supplier_ledger', 'shop' );
		$r( 'ledgers', 'GET', 'ledgers', 'shop' );

		$r( 'settings', 'GET', 'settings', 'shop' );
		$r( 'settings/(?P<group>[a-z0-9_-]+)', 'POST', 'settings_save', 'shop' );
	}

	/** App answers are private: never let a page cache (LiteSpeed etc.) keep them. */
	public static function no_cache( $res, $server, $req ) {
		if ( 0 === strpos( $req->get_route(), '/' . self::NS . '/app/' ) && $res instanceof WP_REST_Response ) {
			$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
			$res->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
			do_action( 'litespeed_control_set_nocache', 'product glide app api' );
		}
		return $res;
	}

	/* ------------------------------------------------------------------ */
	/* Auth                                                                */
	/* ------------------------------------------------------------------ */

	private static function hash( $raw ) {
		return hash_hmac( 'sha256', $raw, wp_salt( 'auth' ) );
	}

	private static function header_token() {
		$t = isset( $_SERVER['HTTP_X_PG_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PG_TOKEN'] ) ) : '';
		if ( '' === $t ) {
			$h = '';
			if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
				$h = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
			} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
				$h = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
			}
			if ( 0 === stripos( $h, 'Bearer ' ) ) {
				$t = trim( substr( $h, 7 ) );
			}
		}
		return $t;
	}

	/** Who the token belongs to, or 0. Sets the current user. */
	public static function token_user() {
		static $uid = null;
		if ( null !== $uid ) {
			return $uid;
		}
		$uid = 0;
		$t   = self::header_token();
		if ( ! preg_match( '/^(\d+)\.([A-Za-z0-9]{40,})$/', $t, $m ) ) {
			return 0;
		}
		$tokens = get_user_meta( (int) $m[1], self::TOKENS, true );
		$h      = self::hash( $m[2] );
		if ( ! is_array( $tokens ) || ! isset( $tokens[ $h ] ) ) {
			return 0;
		}
		$uid = (int) $m[1];
		wp_set_current_user( $uid );
		if ( empty( $tokens[ $h ]['last'] ) || time() - (int) $tokens[ $h ]['last'] > 3600 ) {
			$tokens[ $h ]['last'] = time();
			update_user_meta( $uid, self::TOKENS, $tokens );
		}
		return $uid;
	}

	/** Permission check: 'orders' = Order Hub users, 'shop' = can manage WooCommerce. */
	public static function auth( $level = 'orders' ) {
		if ( ! self::token_user() ) {
			return new WP_Error( 'pg_app_auth', __( 'Please sign in again.', 'product-glide' ), array( 'status' => 401 ) );
		}
		if ( ! PG_App::can() ) {
			return new WP_Error( 'pg_app_cap', __( 'This account cannot use the app.', 'product-glide' ), array( 'status' => 403 ) );
		}
		if ( 'shop' === $level && ! self::can_shop() ) {
			return new WP_Error( 'pg_app_cap', __( 'Only shop managers can do this.', 'product-glide' ), array( 'status' => 403 ) );
		}
		return true;
	}

	private static function can_shop() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	private static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
	}

	public static function login( WP_REST_Request $req ) {
		$key   = 'pg_app_fail_' . md5( self::ip() );
		$fails = (int) get_transient( $key );
		if ( $fails >= self::MAX_TRIES ) {
			return new WP_Error( 'pg_app_wait', __( 'Too many wrong tries. Try again in 15 minutes.', 'product-glide' ), array( 'status' => 429 ) );
		}
		$login = trim( (string) $req->get_param( 'username' ) );
		$pass  = (string) $req->get_param( 'password' );
		$user  = wp_authenticate( $login, $pass );
		if ( is_wp_error( $user ) ) {
			set_transient( $key, $fails + 1, 15 * MINUTE_IN_SECONDS );
			return new WP_Error( 'pg_app_login', __( 'Wrong username or password.', 'product-glide' ), array( 'status' => 401 ) );
		}
		wp_set_current_user( $user->ID );
		if ( ! PG_App::can() ) {
			return new WP_Error( 'pg_app_cap', __( 'This account cannot use the app. Ask the admin to give it the Order Manager role.', 'product-glide' ), array( 'status' => 403 ) );
		}
		delete_transient( $key );
		$raw    = wp_generate_password( 48, false, false );
		$tokens = get_user_meta( $user->ID, self::TOKENS, true );
		$tokens = is_array( $tokens ) ? $tokens : array();
		if ( count( $tokens ) >= 10 ) {
			uasort(
				$tokens,
				function ( $a, $b ) {
					return (int) $a['last'] - (int) $b['last'];
				}
			);
			$tokens = array_slice( $tokens, -9, null, true );
		}
		$tokens[ self::hash( $raw ) ] = array(
			'device'  => sanitize_text_field( (string) $req->get_param( 'device' ) ) ?: 'Phone',
			'created' => time(),
			'last'    => time(),
		);
		update_user_meta( $user->ID, self::TOKENS, $tokens );
		return array(
			'token' => $user->ID . '.' . $raw,
			'me'    => self::me_data(),
		);
	}

	public static function logout() {
		$t = self::header_token();
		if ( preg_match( '/^(\d+)\.([A-Za-z0-9]+)$/', $t, $m ) ) {
			$tokens = get_user_meta( (int) $m[1], self::TOKENS, true );
			if ( is_array( $tokens ) ) {
				unset( $tokens[ self::hash( $m[2] ) ] );
				update_user_meta( (int) $m[1], self::TOKENS, $tokens );
			}
		}
		return array( 'ok' => true );
	}

	public static function me() {
		return self::me_data();
	}

	private static function me_data() {
		$u       = wp_get_current_user();
		$logo    = (string) PG_Settings::get( 'logo_url', '' );
		$icon_id = (int) get_option( 'site_icon' );
		if ( '' === $logo ) {
			$cl   = (int) get_theme_mod( 'custom_logo' );
			$logo = $cl ? (string) wp_get_attachment_image_url( $cl, 'medium' ) : '';
		}
		$tabs = PG_Orders::tabs();
		$st   = array();
		foreach ( wc_get_order_statuses() as $k => $label ) {
			$st[] = array( 'key' => substr( $k, 3 ), 'label' => $label );
		}
		$tab_list = array();
		foreach ( $tabs as $k => $label ) {
			$tab_list[] = array( 'key' => $k, 'label' => trim( preg_replace( '/^[^\p{L}\p{N}]+/u', '', $label ) ) );
		}
		return array(
			'user'      => array(
				'id'    => $u->ID,
				'name'  => $u->display_name,
				'email' => $u->user_email,
				'role'  => PG_App::is_manager_only( $u ) ? 'order_manager' : 'admin',
			),
			'site'      => array(
				'name'     => (string) PG_Settings::get( 'brand_name', get_bloginfo( 'name' ) ),
				'url'      => home_url( '/' ),
				'logo'     => $logo,
				'icon'     => $icon_id ? (string) wp_get_attachment_image_url( $icon_id, 'thumbnail' ) : '',
				'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'hotline'  => (string) PG_Settings::get( 'hotline', '' ),
			),
			'can'       => array(
				'orders'    => true,
				'products'  => self::can_shop(),
				'suppliers' => self::can_shop(),
				'settings'  => self::can_shop(),
				'profit'    => current_user_can( 'manage_options' ),
			),
			'statuses'  => $st,
			'tabs'      => $tab_list,
			'call_tabs' => array(
				array( 'key' => 'call', 'label' => __( 'To call', 'product-glide' ) ),
				array( 'key' => 'later', 'label' => __( 'Call later', 'product-glide' ) ),
				array( 'key' => 'unreachable', 'label' => __( 'Not reachable', 'product-glide' ) ),
			),
			'zones'     => class_exists( 'PG_Area' ) && PG_Area::enabled() ? array(
				array( 'key' => '', 'label' => __( 'All areas', 'product-glide' ) ),
				array( 'key' => 'inside', 'label' => __( 'Inside Dhaka', 'product-glide' ) ),
				array( 'key' => 'suburb', 'label' => __( 'Dhaka suburbs', 'product-glide' ) ),
				array( 'key' => 'outside', 'label' => __( 'Outside Dhaka', 'product-glide' ) ),
			) : array(),
			'couriers'  => array_values(
				array_filter(
					array(
						PG_Courier::ready( 'steadfast' ) ? array( 'key' => 'steadfast', 'label' => 'Steadfast' ) : null,
						PG_Courier::enabled( 'carrybee' ) ? array( 'key' => 'carrybee', 'label' => 'Carrybee' ) : null,
					)
				)
			),
			'default_courier' => (string) PG_Settings::get( 'default_courier', 'steadfast' ),
			'call_outcomes'   => array_map(
				function ( $k, $v ) {
					return array( 'key' => $k, 'label' => $v[1] );
				},
				array_keys( PG_Confirm::outcomes() ),
				PG_Confirm::outcomes()
			),
			'quick_notes'     => array_values( PG_Orders::quick_notes() ),
			'resched_reasons' => array_values( PG_Reschedule::reasons() ),
			'geo'             => class_exists( 'PG_Address' ),
			'whatsapp'        => class_exists( 'PG_WA_Inbox' ) && class_exists( 'PG_WhatsApp' ) && PG_WhatsApp::configured(),
			'wa_unread'       => class_exists( 'PG_WA_Inbox' ) && class_exists( 'PG_WhatsApp' ) && PG_WhatsApp::configured() ? PG_WA_Inbox::unread_total() : 0,
			'wa_confirm_text' => (string) PG_Settings::get( 'app_wa_confirm', self::WA_CONFIRM ),
			'version'         => PG_VERSION,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Dashboard                                                           */
	/* ------------------------------------------------------------------ */

	public static function dashboard( WP_REST_Request $req ) {
		$tz    = PG_Helpers::tz();
		$today = wp_date( 'Y-m-d', null, $tz );
		$bad   = array( 'cancelled', 'failed', 'refunded', 'checkout-draft', 'pending', 'cancelled_apppend' );
		$valid = array_diff(
			array_map(
				function ( $s ) {
					return substr( $s, 3 );
				},
				array_keys( wc_get_order_statuses() )
			),
			$bad
		);
		$periods = array(
			'today' => array( $today, $today ),
			'week'  => array( wp_date( 'Y-m-d', strtotime( '-6 days' ), $tz ), $today ),
			'month' => array( wp_date( 'Y-m-d', strtotime( '-29 days' ), $tz ), $today ),
		);
		$out = array();
		foreach ( $periods as $k => $p ) {
			list( $s, $e ) = PG_Helpers::bd_range_bounds_utc( $p[0], $p[1] );
			$ids           = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_values( $valid ),
					'limit'        => -1,
					'return'       => 'ids',
					'date_created' => strtotime( $s . ' UTC' ) . '...' . ( strtotime( $e . ' UTC' ) - 1 ),
				)
			);
			$sum = 0.0;
			foreach ( $ids as $id ) {
				$o    = wc_get_order( $id );
				$sum += $o ? (float) $o->get_total() : 0;
			}
			$out[ $k ] = array( 'orders' => count( $ids ), 'sales' => round( $sum, 2 ) );
		}

		// Last 7 days, one bar per day.
		$days = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$d             = wp_date( 'Y-m-d', strtotime( "-{$i} days" ), $tz );
			list( $s, $e ) = PG_Helpers::bd_day_bounds_utc( $d );
			$n             = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_values( $valid ),
					'limit'        => -1,
					'return'       => 'ids',
					'date_created' => strtotime( $s . ' UTC' ) . '...' . ( strtotime( $e . ' UTC' ) - 1 ),
				)
			);
			$days[]        = array( 'date' => $d, 'label' => wp_date( 'D', strtotime( $d . ' 12:00:00' ), $tz ), 'orders' => count( $n ) );
		}

		$counts = PG_Orders::counts();
		$calls  = PG_Confirm::counts();
		$recent = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => 5,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);
		return array(
			'periods' => $out,
			'days'    => $days,
			'counts'  => $counts,
			'calls'   => $calls,
			'recent'  => array_map( array( __CLASS__, 'mini' ), $recent ),
		);
	}

	/** A short order row (dashboard, history). */
	private static function mini( $o ) {
		$created = $o->get_date_created();
		return array(
			'id'           => $o->get_id(),
			'number'       => $o->get_order_number(),
			'name'         => PG_Helpers::order_name( $o ),
			'total'        => (float) $o->get_total(),
			'status'       => $o->get_status(),
			'status_label' => PG_Helpers::status_label( $o->get_status() ),
			'date'         => $created ? PG_Helpers::bd_time( $created ) : '',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Orders                                                              */
	/* ------------------------------------------------------------------ */

	private static function get_order( WP_REST_Request $req ) {
		$o = wc_get_order( (int) $req['id'] );
		if ( ! $o || 'shop_order' !== $o->get_type() ) {
			return new WP_Error( 'pg_app_order', __( 'Order not found.', 'product-glide' ), array( 'status' => 404 ) );
		}
		return $o;
	}

	private static function card( $id ) {
		$o              = wc_get_order( $id );
		$d              = PG_Orders::order_card_data( $o );
		$d['notes']     = PG_Orders::notes_data( $id );
		$p              = PG_Helpers::bd_phone( $o->get_billing_phone() );
		$f              = $p ? PG_Fraud::cached_many( array( $o->get_billing_phone() ) ) : array();
		$d['fraud']     = $p && isset( $f[ $p ] ) ? $f[ $p ] : null;
		unset( $d['edit_url'] );
		return $d;
	}

	public static function orders( WP_REST_Request $req ) {
		$data = PG_Orders::list_data(
			array(
				'status'   => (string) $req->get_param( 'status' ),
				'q'        => (string) $req->get_param( 'q' ),
				'page'     => (int) $req->get_param( 'page' ),
				'per_page' => (int) ( $req->get_param( 'per_page' ) ? $req->get_param( 'per_page' ) : 25 ),
				'zone'     => (string) $req->get_param( 'zone' ),
			)
		);
		foreach ( $data['orders'] as &$row ) {
			unset( $row['edit_url'] );
		}
		unset( $row );
		$data['call_counts'] = PG_Confirm::counts();
		unset( $data['kpis'] );
		return $data;
	}

	public static function order( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		return is_wp_error( $o ) ? $o : array( 'order' => self::card( $o->get_id() ) );
	}

	public static function order_status( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$status = sanitize_key( (string) $req->get_param( 'status' ) );
		if ( ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
			return new WP_Error( 'pg_app_status', __( 'Invalid status.', 'product-glide' ), array( 'status' => 400 ) );
		}
		$o->update_status( $status, __( 'Status changed from the mobile app.', 'product-glide' ), true );
		return array(
			'message' => sprintf( /* translators: status */ __( 'Moved to %s.', 'product-glide' ), wc_get_order_status_name( $status ) ),
			'order'   => self::card( $o->get_id() ),
		);
	}

	public static function order_confirm( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		if ( $req->get_param( 'undo' ) ) {
			PG_Confirm::unconfirm( $o );
			$msg = __( 'Confirmation removed.', 'product-glide' );
		} else {
			PG_Confirm::confirm( $o, 'call' );
			$msg = __( 'Order confirmed.', 'product-glide' );
		}
		return array( 'message' => $msg, 'order' => self::card( $o->get_id() ) );
	}

	public static function order_call( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$outcome = sanitize_key( (string) $req->get_param( 'outcome' ) );
		if ( 'reset' !== $outcome && ! isset( PG_Confirm::outcomes()[ $outcome ] ) ) {
			return new WP_Error( 'pg_app_outcome', __( 'Invalid call result.', 'product-glide' ), array( 'status' => 400 ) );
		}
		PG_Confirm::log_call( $o, $outcome );
		$o   = wc_get_order( $o->get_id() );
		$c   = PG_Confirm::calls_card( $o );
		$msg = 'reset' === $outcome ? __( 'Back on the call list.', 'product-glide' ) : ( $c && $c['tries'] >= $c['max'] ? __( 'Not reachable. Moved to the Not reachable list.', 'product-glide' ) : sprintf( /* translators: time */ __( 'Saved. Next try %s.', 'product-glide' ), $c ? $c['next'] : '' ) );
		return array( 'message' => $msg, 'order' => self::card( $o->get_id() ) );
	}

	public static function order_note( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$text = sanitize_textarea_field( (string) $req->get_param( 'text' ) );
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'pg_app_note', __( 'Write a note first.', 'product-glide' ), array( 'status' => 400 ) );
		}
		PG_Orders::add_staff_note( $o, $text, (bool) $req->get_param( 'customer' ) );
		return array( 'message' => __( 'Note saved.', 'product-glide' ), 'order' => self::card( $o->get_id() ) );
	}

	public static function order_courier( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$cod = $req->get_param( 'cod_amount' );
		$res = PG_Steadfast::send_order(
			$o,
			sanitize_key( (string) ( $req->get_param( 'courier' ) ? $req->get_param( 'courier' ) : PG_Settings::get( 'default_courier', 'steadfast' ) ) ),
			null === $cod || '' === $cod ? '' : (float) $cod,
			sanitize_textarea_field( (string) $req->get_param( 'note' ) )
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'pg_app_courier', $res->get_error_message(), array( 'status' => 400 ) );
		}
		return array( 'message' => $res['message'], 'order' => self::card( $o->get_id() ) );
	}

	public static function order_history( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$key  = PG_Helpers::phone_key( $o->get_billing_phone() );
		$rows = $key ? PG_Helpers::orders_by_phone_keys( array( $key ) ) : array();
		$ids  = isset( $rows[ $key ] ) ? wp_list_pluck( $rows[ $key ], 'id' ) : array();
		$out  = array();
		foreach ( array_slice( array_map( 'intval', $ids ), 0, 30 ) as $id ) {
			$x = wc_get_order( $id );
			if ( $x && $id !== $o->get_id() ) {
				$out[] = self::mini( $x );
			}
		}
		return array( 'orders' => $out );
	}

	/** Turn an array( message, order ) / WP_Error answer of a shared helper into an app answer. */
	private static function done( $res, $id ) {
		if ( is_wp_error( $res ) ) {
			$d = $res->get_error_data();
			return new WP_Error( 'pg_app_' . $res->get_error_code(), $res->get_error_message(), array( 'status' => 400, 'can_force' => is_array( $d ) && ! empty( $d['can_force'] ) ) );
		}
		$out = array( 'message' => isset( $res['message'] ) ? $res['message'] : __( 'Saved.', 'product-glide' ), 'order' => self::card( $id ) );
		if ( ! empty( $res['warning'] ) ) {
			$out['warning'] = $res['warning'];
		}
		return $out;
	}

	/** Customer fields from the app's order form. */
	private static function customer_in( $c ) {
		$c   = is_array( $c ) ? $c : array();
		$out = array();
		foreach ( array( 'name', 'phone', 'alt_phone', 'address', 'city', 'email', 'district', 'thana', 'payment' ) as $k ) {
			if ( array_key_exists( $k, $c ) ) {
				$out[ $k ] = sanitize_text_field( (string) $c[ $k ] );
			}
		}
		if ( array_key_exists( 'note', $c ) ) {
			$out['note'] = sanitize_textarea_field( (string) $c['note'] );
		}
		return $out;
	}

	private static function items_in( $items ) {
		$out = array();
		foreach ( is_array( $items ) ? $items : array() as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$out[] = array(
				'item_id'    => isset( $it['item_id'] ) ? absint( $it['item_id'] ) : 0,
				'product_id' => isset( $it['product_id'] ) ? absint( $it['product_id'] ) : 0,
				'qty'        => max( 1, isset( $it['qty'] ) ? absint( $it['qty'] ) : 1 ),
				'price'      => isset( $it['price'] ) && '' !== $it['price'] ? max( 0, (float) $it['price'] ) : '',
			);
		}
		return $out;
	}

	/** Edit customer, items, delivery charge, discount and note (same rules as the web editor). */
	public static function order_edit( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$items = self::items_in( $req->get_param( 'items' ) );
		foreach ( $items as &$it ) {
			if ( '' === $it['price'] ) {
				$p           = $it['product_id'] ? wc_get_product( $it['product_id'] ) : null;
				$it['price'] = $p ? (float) $p->get_price() : 0;
			}
		}
		unset( $it );
		$res = PG_Orders::save_order( $o, self::customer_in( $req->get_param( 'customer' ) ), $items, (float) $req->get_param( 'discount' ), (float) $req->get_param( 'delivery' ) );
		return self::done( $res, $o->get_id() );
	}

	/** New order from the app (phone orders, Messenger orders). */
	public static function order_create( WP_REST_Request $req ) {
		$c = self::customer_in( $req->get_param( 'customer' ) );
		if ( ! PG_Helpers::bd_phone( isset( $c['phone'] ) ? $c['phone'] : '' ) ) {
			return new WP_Error( 'pg_app_phone', __( 'Enter a valid BD mobile number.', 'product-glide' ), array( 'status' => 400 ) );
		}
		$items = self::items_in( $req->get_param( 'items' ) );
		if ( ! $items ) {
			return new WP_Error( 'pg_app_items', __( 'Add at least one product.', 'product-glide' ), array( 'status' => 400 ) );
		}
		$order = PG_Packages::create_order( $c, $items, (float) $req->get_param( 'discount' ), (float) $req->get_param( 'delivery' ), 'app', __( 'Mobile app', 'product-glide' ) );
		if ( is_wp_error( $order ) ) {
			return new WP_Error( 'pg_app_create', $order->get_error_message(), array( 'status' => 400 ) );
		}
		return array(
			'message' => sprintf( /* translators: order no */ __( 'Order #%s created.', 'product-glide' ), $order->get_order_number() ),
			'order'   => self::card( $order->get_id() ),
		);
	}

	public static function order_reschedule( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		return self::done( PG_Reschedule::set_from( $o, (string) $req->get_param( 'date' ), (string) ( $req->get_param( 'time' ) ? $req->get_param( 'time' ) : '10:00' ), (string) $req->get_param( 'note' ) ), $o->get_id() );
	}

	public static function order_followup( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		return self::done( PG_Reschedule::done( $o, (string) ( $req->get_param( 'status' ) ? $req->get_param( 'status' ) : 'processing' ) ), $o->get_id() );
	}

	public static function order_void( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		return self::done( PG_Steadfast::void_order( $o, sanitize_textarea_field( (string) $req->get_param( 'reason' ) ), (bool) $req->get_param( 'force' ) ), $o->get_id() );
	}

	public static function order_refresh( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		return self::done( PG_Steadfast::refresh_order( $o ), $o->get_id() );
	}

	/** Fresh courier success check for the customer's number (uses the fraud-check quota). */
	public static function order_fraud( WP_REST_Request $req ) {
		$o = self::get_order( $req );
		if ( is_wp_error( $o ) ) {
			return $o;
		}
		$res = PG_Fraud::check( $o->get_billing_phone(), true );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'pg_app_fraud', $res->get_error_message(), array( 'status' => 400 ) );
		}
		return array( 'message' => __( 'Courier history updated.', 'product-glide' ), 'order' => self::card( $o->get_id() ) );
	}

	/** Product picker for order forms. */
	public static function order_products( WP_REST_Request $req ) {
		return PG_Packages::search(
			array(
				'q'        => (string) $req->get_param( 'q' ),
				'page'     => (int) $req->get_param( 'page' ),
				'per_page' => 30,
				'sort'     => $req->get_param( 'q' ) ? '' : 'popular',
			)
		);
	}

	public static function geo() {
		if ( ! class_exists( 'PG_Address' ) ) {
			return array( 'districts' => array() );
		}
		$key = 'pg_app_geo_' . PG_VERSION;
		$d   = get_transient( $key );
		if ( false === $d ) {
			$d = PG_Address::geo_list();
			set_transient( $key, $d, DAY_IN_SECONDS );
		}
		return $d;
	}

	/* ------------------------------------------------------------------ */
	/* WhatsApp inbox (Cloud API number)                                   */
	/* ------------------------------------------------------------------ */

	private static function wa_ready() {
		if ( ! class_exists( 'PG_WA_Inbox' ) || ! PG_WhatsApp::configured() ) {
			return new WP_Error( 'pg_app_wa', __( 'WhatsApp Cloud API is not set up on the website.', 'product-glide' ), array( 'status' => 400 ) );
		}
		return true;
	}

	private static function wa_err( $res ) {
		return new WP_Error( 'pg_app_' . $res->get_error_code(), $res->get_error_message(), array( 'status' => 400, 'closed' => 'pg_wa_closed' === $res->get_error_code() ) );
	}

	public static function wa_inbox( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return PG_WA_Inbox::inbox_data( (string) $req->get_param( 'q' ), (string) ( $req->get_param( 'filter' ) ? $req->get_param( 'filter' ) : 'all' ), (int) $req->get_param( 'offset' ) );
	}

	public static function wa_thread( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$res = PG_WA_Inbox::thread_data( (string) $req->get_param( 'phone' ), (int) $req->get_param( 'after' ) );
		return is_wp_error( $res ) ? self::wa_err( $res ) : $res;
	}

	public static function wa_reply( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$res = PG_WA_Inbox::reply_text( (string) $req->get_param( 'phone' ), sanitize_textarea_field( (string) $req->get_param( 'text' ) ) );
		return is_wp_error( $res ) ? self::wa_err( $res ) : $res;
	}

	/** Photo / file from the phone (multipart field "file"). */
	public static function wa_send( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$key   = PG_WA_Inbox::key( (string) $req->get_param( 'phone' ) );
		$files = $req->get_file_params();
		if ( '' === $key || empty( $files['file']['tmp_name'] ) || ! is_uploaded_file( $files['file']['tmp_name'] ) ) {
			return new WP_Error( 'pg_app_wa_file', __( 'Choose a file first.', 'product-glide' ), array( 'status' => 400 ) );
		}
		if ( ! PG_WA_Inbox::window_left( $key ) ) {
			return new WP_Error( 'pg_app_pg_wa_closed', __( 'The 24-hour reply window is closed (the customer has not messaged in the last 24 hours). WhatsApp only allows an approved template now.', 'product-glide' ), array( 'status' => 400, 'closed' => true ) );
		}
		$f    = $files['file'];
		$name = sanitize_file_name( $f['name'] );
		$type = wp_check_filetype_and_ext( $f['tmp_name'], $name );
		$mime = $type['type'] ? $type['type'] : sanitize_mime_type( $f['type'] );
		$cap  = trim( sanitize_textarea_field( (string) $req->get_param( 'caption' ) ) );
		$res  = PG_WA_Inbox::send_media( $key, $f['tmp_name'], $mime, $name, $cap );
		if ( is_wp_error( $res ) ) {
			return self::wa_err( $res );
		}
		do_action( 'pg_wa_manual_reply', $key, '' !== $cap ? $cap : '[' . $name . ']' );
		return array( 'ok' => 1 );
	}

	public static function wa_template( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$res = PG_WA_Inbox::send_mapped_template( (string) $req->get_param( 'phone' ), (int) $req->get_param( 'map_id' ), (int) $req->get_param( 'order_id' ) );
		return is_wp_error( $res ) ? self::wa_err( $res ) : $res;
	}

	public static function wa_mark( WP_REST_Request $req ) {
		global $wpdb;
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$key = PG_WA_Inbox::key( (string) $req->get_param( 'phone' ) );
		$wpdb->update( PG_WA_Inbox::t_contact(), array( 'unread' => $req->get_param( 'unread' ) ? 1 : 0 ), array( 'phone' => $key ) ); // phpcs:ignore
		delete_transient( 'pg_wa_unread' );
		return array( 'unread' => PG_WA_Inbox::unread_total() );
	}

	/** The customer's photo / voice / file, streamed through the site. */
	public static function wa_media( WP_REST_Request $req ) {
		$ok = self::wa_ready();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		PG_WA_Inbox::stream_media( (int) $req['id'] );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Products                                                            */
	/* ------------------------------------------------------------------ */

	private static function product_row( WC_Product $p, $full = false ) {
		$img = $p->get_image_id();
		$row = array(
			'id'            => $p->get_id(),
			'name'          => $p->get_name(),
			'type'          => $p->get_type(),
			'status'        => $p->get_status(),
			'sku'           => $p->get_sku(),
			'price'         => (string) $p->get_price(),
			'regular_price' => (string) $p->get_regular_price(),
			'sale_price'    => (string) $p->get_sale_price(),
			'manage_stock'  => (bool) $p->get_manage_stock(),
			'stock'         => null === $p->get_stock_quantity() ? null : (int) $p->get_stock_quantity(),
			'stock_status'  => $p->get_stock_status(),
			'image'         => $img ? (string) wp_get_attachment_image_url( $img, 'medium' ) : '',
			'image_id'      => (int) $img,
			'cost'          => class_exists( 'PG_Profit' ) ? PG_Profit::get_cost( $p->get_id() ) : null,
			'supplier'      => PG_Suppliers::of_product( $p->get_id() ),
			'is_combo'      => class_exists( 'PG_Combo' ) && PG_Combo::is_combo( $p ),
			'total_sales'   => (int) $p->get_total_sales(),
			'link'          => get_permalink( $p->get_id() ),
		);
		if ( $full ) {
			$row['short_description'] = $p->get_short_description();
			$row['description']       = $p->get_description();
			$row['categories']        = array_map( 'intval', $p->get_category_ids() );
			$row['gallery']           = array_map(
				function ( $id ) {
					return array( 'id' => (int) $id, 'url' => (string) wp_get_attachment_image_url( $id, 'medium' ) );
				},
				$p->get_gallery_image_ids()
			);
			$row['weight']            = $p->get_weight();
		}
		return $row;
	}

	public static function products( WP_REST_Request $req ) {
		$args = array(
			'limit'    => 30,
			'page'     => max( 1, (int) $req->get_param( 'page' ) ),
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'status'   => array( 'publish', 'draft', 'private', 'pending' ),
			'type'     => array( 'simple', 'variable', 'grouped', 'external' ),
		);
		$q = trim( (string) $req->get_param( 'q' ) );
		if ( '' !== $q ) {
			$args['s'] = $q;
		}
		$st = sanitize_key( (string) $req->get_param( 'status' ) );
		if ( in_array( $st, array( 'publish', 'draft', 'private' ), true ) ) {
			$args['status'] = $st;
		}
		if ( 'outofstock' === $st ) {
			$args['stock_status'] = 'outofstock';
		}
		$res = wc_get_products( $args );
		return array(
			'products' => array_map(
				function ( $p ) {
					return PG_App_API::product_public_row( $p );
				},
				$res->products
			),
			'total'    => (int) $res->total,
			'pages'    => (int) $res->max_num_pages,
		);
	}

	/** @internal used by closures */
	public static function product_public_row( $p ) {
		return self::product_row( $p );
	}

	public static function product( WP_REST_Request $req ) {
		$p = wc_get_product( (int) $req['id'] );
		if ( ! $p ) {
			return new WP_Error( 'pg_app_product', __( 'Product not found.', 'product-glide' ), array( 'status' => 404 ) );
		}
		return array( 'product' => self::product_row( $p, true ) );
	}

	public static function product_save( WP_REST_Request $req ) {
		$id = (int) $req['id'];
		if ( $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				return new WP_Error( 'pg_app_product', __( 'Product not found.', 'product-glide' ), array( 'status' => 404 ) );
			}
		} else {
			$p = new WC_Product_Simple();
			$p->set_status( 'draft' );
		}
		$b = $req->get_json_params();
		$b = is_array( $b ) ? $b : $req->get_body_params();
		if ( isset( $b['name'] ) ) {
			$name = sanitize_text_field( $b['name'] );
			if ( '' === $name ) {
				return new WP_Error( 'pg_app_name', __( 'Write the product name.', 'product-glide' ), array( 'status' => 400 ) );
			}
			$p->set_name( $name );
		} elseif ( ! $id ) {
			return new WP_Error( 'pg_app_name', __( 'Write the product name.', 'product-glide' ), array( 'status' => 400 ) );
		}
		if ( isset( $b['status'] ) && in_array( $b['status'], array( 'publish', 'draft', 'private' ), true ) ) {
			$p->set_status( $b['status'] );
		}
		if ( ! $p->is_type( 'variable' ) && ! $p->is_type( 'grouped' ) ) {
			if ( array_key_exists( 'regular_price', $b ) ) {
				$p->set_regular_price( '' === $b['regular_price'] || null === $b['regular_price'] ? '' : wc_format_decimal( $b['regular_price'] ) );
			}
			if ( array_key_exists( 'sale_price', $b ) ) {
				$p->set_sale_price( '' === $b['sale_price'] || null === $b['sale_price'] ? '' : wc_format_decimal( $b['sale_price'] ) );
			}
		}
		if ( isset( $b['manage_stock'] ) ) {
			$p->set_manage_stock( (bool) $b['manage_stock'] );
		}
		if ( array_key_exists( 'stock', $b ) && $p->get_manage_stock() && null !== $b['stock'] && '' !== $b['stock'] ) {
			$p->set_stock_quantity( (int) $b['stock'] );
		}
		if ( isset( $b['stock_status'] ) && in_array( $b['stock_status'], array( 'instock', 'outofstock', 'onbackorder' ), true ) && ! $p->get_manage_stock() ) {
			$p->set_stock_status( $b['stock_status'] );
		}
		if ( isset( $b['sku'] ) ) {
			try {
				$p->set_sku( wc_clean( $b['sku'] ) );
			} catch ( WC_Data_Exception $e ) {
				return new WP_Error( 'pg_app_sku', $e->getMessage(), array( 'status' => 400 ) );
			}
		}
		if ( isset( $b['short_description'] ) ) {
			$p->set_short_description( wp_kses_post( $b['short_description'] ) );
		}
		if ( isset( $b['description'] ) ) {
			$p->set_description( wp_kses_post( $b['description'] ) );
		}
		if ( isset( $b['categories'] ) && is_array( $b['categories'] ) ) {
			$p->set_category_ids( array_map( 'absint', $b['categories'] ) );
		}
		if ( isset( $b['image_id'] ) ) {
			$p->set_image_id( absint( $b['image_id'] ) );
		}
		if ( isset( $b['gallery'] ) && is_array( $b['gallery'] ) ) {
			$p->set_gallery_image_ids( array_map( 'absint', $b['gallery'] ) );
		}
		if ( isset( $b['weight'] ) ) {
			$p->set_weight( wc_format_decimal( $b['weight'] ) );
		}
		$saved = $p->save();
		if ( ! $saved ) {
			return new WP_Error( 'pg_app_save', __( 'Could not save the product.', 'product-glide' ), array( 'status' => 500 ) );
		}
		$p = wc_get_product( $saved );
		if ( array_key_exists( 'cost', $b ) && class_exists( 'PG_Profit' ) ) {
			PG_Profit::set_cost( $p, '' === $b['cost'] || null === $b['cost'] ? '' : wc_format_decimal( $b['cost'] ) );
		}
		if ( array_key_exists( 'supplier', $b ) ) {
			PG_Suppliers::set_product( $saved, (string) $b['supplier'] );
		}
		wp_cache_delete( $saved, 'post_meta' );
		return array(
			'message' => $id ? __( 'Product saved.', 'product-glide' ) : __( 'Product added as a draft.', 'product-glide' ),
			'product' => self::product_row( wc_get_product( $saved ), true ),
		);
	}

	public static function categories() {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return array( 'categories' => array() );
		}
		return array(
			'categories' => array_map(
				function ( $t ) {
					return array( 'id' => $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), 'parent' => $t->parent, 'count' => $t->count );
				},
				$terms
			),
		);
	}

	public static function media( WP_REST_Request $req ) {
		$files = $req->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'pg_app_file', __( 'No photo was sent.', 'product-glide' ), array( 'status' => 400 ) );
		}
		$type = wp_check_filetype( $files['file']['name'] );
		if ( ! in_array( $type['ext'], array( 'jpg', 'jpeg', 'png', 'webp', 'gif' ), true ) ) {
			return new WP_Error( 'pg_app_file', __( 'Only photos (JPG, PNG, WebP) can be uploaded.', 'product-glide' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_handle_sideload( $files['file'], 0 );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'pg_app_file', $id->get_error_message(), array( 'status' => 400 ) );
		}
		return array( 'id' => (int) $id, 'url' => (string) wp_get_attachment_image_url( $id, 'medium' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Suppliers                                                           */
	/* ------------------------------------------------------------------ */

	public static function suppliers() {
		$out = array();
		foreach ( PG_Suppliers::all() as $s ) {
			$s['products'] = array_map(
				function ( $id ) {
					return array( 'id' => (int) $id, 'name' => get_the_title( $id ) );
				},
				PG_Suppliers::product_ids( $s['id'] )
			);
			$s['payments'] = array_slice( PG_Suppliers::payments( $s['id'] ), 0, 50 );
			$s['receipts'] = array_slice( PG_Suppliers::receipts( $s['id'] ), 0, 50 );
			$out[]         = $s;
		}
		return array( 'suppliers' => $out );
	}

	public static function supplier_save( WP_REST_Request $req ) {
		$b       = (array) $req->get_json_params();
		$b['id'] = isset( $req['id'] ) ? (string) $req['id'] : '';
		$s       = PG_Suppliers::save( $b );
		if ( is_wp_error( $s ) ) {
			return new WP_Error( $s->get_error_code(), $s->get_error_message(), array( 'status' => 400 ) );
		}
		if ( isset( $b['products'] ) && is_array( $b['products'] ) ) {
			$want = array_map( 'absint', $b['products'] );
			foreach ( PG_Suppliers::product_ids( $s['id'] ) as $pid ) {
				if ( ! in_array( (int) $pid, $want, true ) ) {
					delete_post_meta( $pid, PG_Suppliers::META );
				}
			}
			foreach ( $want as $pid ) {
				if ( $pid && 'product' === get_post_type( $pid ) ) {
					PG_Suppliers::set_product( $pid, $s['id'] );
				}
			}
		}
		return array( 'message' => __( 'Supplier saved.', 'product-glide' ), 'supplier' => $s );
	}

	public static function supplier_delete( WP_REST_Request $req ) {
		return array( 'ok' => PG_Suppliers::delete( (string) $req['id'] ) );
	}

	public static function supplier_report( WP_REST_Request $req ) {
		$tz   = PG_Helpers::tz();
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : wp_date( 'Y-m-01', null, $tz );
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : wp_date( 'Y-m-d', null, $tz );
		return PG_Suppliers::report( $from, $to, sanitize_key( (string) $req->get_param( 'supplier' ) ) );
	}

	public static function supplier_pay( WP_REST_Request $req ) {
		$row = PG_Suppliers::add_payment( (string) $req['id'], $req->get_param( 'amount' ), (string) $req->get_param( 'date' ), (string) $req->get_param( 'note' ) );
		if ( is_wp_error( $row ) ) {
			return new WP_Error( $row->get_error_code(), $row->get_error_message(), array( 'status' => 400 ) );
		}
		return array( 'message' => __( 'Payment saved.', 'product-glide' ), 'payment' => $row );
	}

	public static function supplier_receive( WP_REST_Request $req ) {
		$row = PG_Suppliers::add_receipt( (string) $req['id'], $req->get_param( 'product' ), $req->get_param( 'qty' ), $req->get_param( 'unit_cost' ), (string) $req->get_param( 'date' ), (string) $req->get_param( 'note' ), 'return' === $req->get_param( 'type' ) ? 'return' : 'in' );
		if ( is_wp_error( $row ) ) {
			return new WP_Error( $row->get_error_code(), $row->get_error_message(), array( 'status' => 400 ) );
		}
		return array( 'message' => 'return' === $row['type'] ? __( 'Return saved.', 'product-glide' ) : __( 'Books in saved.', 'product-glide' ), 'receipt' => $row );
	}

	public static function supplier_ledger( WP_REST_Request $req ) {
		$l = PG_Suppliers::ledger( (string) $req['id'] );
		return $l ? $l : new WP_Error( 'pg_supplier', __( 'Supplier not found.', 'product-glide' ), array( 'status' => 404 ) );
	}

	/** Every supplier's running account (the app's Suppliers screen). */
	public static function ledgers() {
		$out = array();
		foreach ( PG_Suppliers::all() as $id => $s ) {
			$l          = PG_Suppliers::ledger( $id );
			$l['lines'] = array_slice( $l['lines'], 0, 60 );
			$l['books'] = array_map(
				function ( $pid ) {
					return array( 'id' => (int) $pid, 'name' => get_the_title( $pid ) );
				},
				PG_Suppliers::product_ids( $id )
			);
			$out[]      = $l;
		}
		return array( 'suppliers' => $out, 'total' => round( array_sum( wp_list_pluck( $out, 'due' ) ), 2 ) );
	}

	public static function receipt_delete( WP_REST_Request $req ) {
		return array( 'ok' => PG_Suppliers::delete_receipt( (string) $req['id'] ) );
	}

	public static function payment_delete( WP_REST_Request $req ) {
		return array( 'ok' => PG_Suppliers::delete_payment( (string) $req['id'] ) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings (a registry other plugins and themes add to)               */
	/* ------------------------------------------------------------------ */

	/**
	 * Groups: id, title, icon, storage { type: pg | option_array, option, defaults }, fields[].
	 * Field: key, label, type (text|textarea|url|number|toggle|select|image|product), options, help.
	 * A theme adds its own groups with the pg_app_settings_groups filter.
	 */
	public static function groups() {
		$groups = apply_filters( 'pg_app_settings_groups', array() );
		$out    = array();
		foreach ( (array) $groups as $g ) {
			if ( ! empty( $g['id'] ) && ! empty( $g['fields'] ) ) {
				$out[ sanitize_key( $g['id'] ) ] = $g;
			}
		}
		return $out;
	}

	public static function pg_settings_group( $groups ) {
		$couriers = array();
		foreach ( PG_Courier::all() as $k => $c ) {
			$couriers[] = array( 'value' => $k, 'label' => is_string( $c ) ? $c : PG_Courier::label( $k ) );
		}
		$groups[] = array(
			'id'      => 'store',
			'title'   => __( 'Store details', 'product-glide' ),
			'icon'    => 'storefront',
			'storage' => array( 'type' => 'pg' ),
			'fields'  => array(
				array( 'key' => 'brand_name', 'label' => 'Brand name', 'type' => 'text' ),
				array( 'key' => 'logo_url', 'label' => 'Logo link', 'type' => 'url' ),
				array( 'key' => 'hotline', 'label' => 'Hotline number', 'type' => 'text' ),
				array( 'key' => 'shop_address', 'label' => 'Shop address', 'type' => 'textarea' ),
			),
		);
		$groups[] = array(
			'id'      => 'delivery',
			'title'   => __( 'Delivery & courier', 'product-glide' ),
			'icon'    => 'local-shipping',
			'storage' => array( 'type' => 'pg' ),
			'fields'  => array(
				array( 'key' => 'del_inside', 'label' => 'Delivery charge inside Dhaka', 'type' => 'number' ),
				array( 'key' => 'del_suburb', 'label' => 'Delivery charge Dhaka suburbs', 'type' => 'number' ),
				array( 'key' => 'del_outside', 'label' => 'Delivery charge outside Dhaka', 'type' => 'number' ),
				array( 'key' => 'default_courier', 'label' => 'Default courier', 'type' => 'select', 'options' => $couriers ),
				array( 'key' => 'sf_default_note', 'label' => 'Default note for the courier', 'type' => 'text' ),
			),
		);
		$groups[] = array(
			'id'      => 'confirm',
			'title'   => __( 'Order confirmation', 'product-glide' ),
			'icon'    => 'phone-in-talk',
			'storage' => array( 'type' => 'pg' ),
			'fields'  => array(
				array( 'key' => 'call_after_hours', 'label' => 'Call if no WhatsApp reply after (hours)', 'type' => 'number' ),
				array( 'key' => 'call_max_tries', 'label' => 'Call tries before Not reachable', 'type' => 'number' ),
				array( 'key' => 'call_retry_hours', 'label' => 'Hours between call tries', 'type' => 'number' ),
				array( 'key' => 'call_high_value', 'label' => 'Always call above this order total (0 = off)', 'type' => 'number' ),
				array( 'key' => 'call_low_score', 'label' => 'Call when delivery score is below (%)', 'type' => 'number' ),
			),
		);
		$groups[] = array(
			'id'      => 'whatsapp',
			'title'   => __( 'WhatsApp', 'product-glide' ),
			'icon'    => 'chat',
			'storage' => array( 'type' => 'pg' ),
			'fields'  => array(
				array( 'key' => 'wa_auto', 'label' => 'Send WhatsApp messages automatically', 'type' => 'toggle' ),
				array( 'key' => 'wa_pay_number', 'label' => 'bKash / Nagad number in messages', 'type' => 'text' ),
				array( 'key' => 'wa_channel_url', 'label' => 'WhatsApp channel link', 'type' => 'url' ),
				array( 'key' => 'wa_channel_text', 'label' => 'WhatsApp channel line', 'type' => 'text' ),
				array( 'key' => 'wa_quick_replies', 'label' => 'Quick replies (one per line)', 'type' => 'textarea' ),
				array( 'key' => 'app_wa_confirm', 'label' => 'App: WhatsApp confirm message', 'type' => 'textarea', 'default' => self::WA_CONFIRM, 'help' => 'Filled in when you tap WhatsApp on an order. Use {name}, {number}, {items}, {total}, {address}, {brand}.' ),
			),
		);
		$groups[] = array(
			'id'      => 'checkout',
			'title'   => __( 'Checkout guard', 'product-glide' ),
			'icon'    => 'shield',
			'storage' => array( 'type' => 'pg' ),
			'fields'  => array(
				array( 'key' => 'guard_bd_phone', 'label' => 'Only accept valid BD mobile numbers', 'type' => 'toggle' ),
				array( 'key' => 'block_repeat', 'label' => 'Block repeat orders from the same number', 'type' => 'toggle' ),
				array( 'key' => 'block_hours', 'label' => 'Repeat block window (hours)', 'type' => 'number' ),
				array( 'key' => 'block_max', 'label' => 'Orders allowed in that window', 'type' => 'number' ),
				array( 'key' => 'lead_enabled', 'label' => 'Save incomplete orders', 'type' => 'toggle' ),
			),
		);
		return $groups;
	}

	private static function read_group( array $g ) {
		$st = isset( $g['storage'] ) ? (array) $g['storage'] : array( 'type' => 'pg' );
		if ( 'option_array' === ( isset( $st['type'] ) ? $st['type'] : '' ) ) {
			$saved = get_option( $st['option'], array() );
			$vals  = array_merge( isset( $st['defaults'] ) ? (array) $st['defaults'] : array(), is_array( $saved ) ? $saved : array() );
		} else {
			$vals = PG_Settings::all();
		}
		$out = array();
		foreach ( $g['fields'] as $f ) {
			$v = isset( $vals[ $f['key'] ] ) ? $vals[ $f['key'] ] : '';
			if ( ( '' === $v || null === $v ) && isset( $f['default'] ) ) {
				$v = $f['default'];
			}
			if ( 'toggle' === $f['type'] ) {
				$v = ! empty( $v ) && '0' !== $v;
			} elseif ( 'image' === $f['type'] ) {
				$v = array( 'id' => (int) $v, 'url' => $v ? (string) wp_get_attachment_image_url( (int) $v, 'medium' ) : '' );
			} elseif ( 'product' === $f['type'] ) {
				$v = array( 'id' => (int) $v, 'name' => $v ? get_the_title( (int) $v ) : '' );
			} else {
				$v = is_scalar( $v ) ? (string) $v : '';
			}
			$out[ $f['key'] ] = $v;
		}
		return $out;
	}

	public static function settings() {
		$out = array();
		foreach ( self::groups() as $id => $g ) {
			$out[] = array(
				'id'     => $id,
				'title'  => $g['title'],
				'icon'   => isset( $g['icon'] ) ? $g['icon'] : 'settings',
				'help'   => isset( $g['help'] ) ? $g['help'] : '',
				'fields' => array_map(
					function ( $f ) {
						return array_intersect_key( $f, array_flip( array( 'key', 'label', 'type', 'options', 'help' ) ) );
					},
					$g['fields']
				),
				'values' => self::read_group( $g ),
			);
		}
		return array( 'groups' => $out );
	}

	private static function clean( $f, $v ) {
		switch ( $f['type'] ) {
			case 'toggle':
				return ( true === $v || 1 === $v || '1' === $v || 'true' === $v ) ? 1 : 0;
			case 'number':
				return max( 0, (float) $v );
			case 'url':
				return esc_url_raw( trim( (string) $v ) );
			case 'textarea':
				return sanitize_textarea_field( (string) $v );
			case 'image':
			case 'product':
				return absint( is_array( $v ) && isset( $v['id'] ) ? $v['id'] : $v );
			case 'select':
				$ok = wp_list_pluck( isset( $f['options'] ) ? (array) $f['options'] : array(), 'value' );
				return in_array( (string) $v, array_map( 'strval', $ok ), true ) ? (string) $v : ( $ok ? (string) $ok[0] : '' );
			default:
				return sanitize_text_field( (string) $v );
		}
	}

	public static function settings_save( WP_REST_Request $req ) {
		$groups = self::groups();
		$gid    = sanitize_key( (string) $req['group'] );
		if ( ! isset( $groups[ $gid ] ) ) {
			return new WP_Error( 'pg_app_group', __( 'Unknown settings section.', 'product-glide' ), array( 'status' => 404 ) );
		}
		$g      = $groups[ $gid ];
		$in     = (array) $req->get_param( 'values' );
		$st     = isset( $g['storage'] ) ? (array) $g['storage'] : array( 'type' => 'pg' );
		$is_arr = 'option_array' === ( isset( $st['type'] ) ? $st['type'] : '' );
		$cur    = $is_arr ? get_option( $st['option'], array() ) : get_option( 'pg_settings', array() );
		$cur    = is_array( $cur ) ? $cur : array();
		if ( $is_arr && ! $cur && ! empty( $st['defaults'] ) ) {
			$cur = (array) $st['defaults'];
		}
		foreach ( $g['fields'] as $f ) {
			if ( array_key_exists( $f['key'], $in ) ) {
				$cur[ $f['key'] ] = self::clean( $f, $in[ $f['key'] ] );
			}
		}
		if ( $is_arr ) {
			update_option( $st['option'], $cur, isset( $st['autoload'] ) ? (bool) $st['autoload'] : null );
		} else {
			update_option( 'pg_settings', wp_parse_args( $cur, PG_Settings::defaults() ), false );
			PG_Settings::flush();
		}
		do_action( 'pg_app_settings_saved', $gid, $cur );
		return array(
			'message' => __( 'Saved.', 'product-glide' ),
			'values'  => self::read_group( $g ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Signed-in phones on the user profile                                */
	/* ------------------------------------------------------------------ */

	public static function profile_devices( $user ) {
		$tokens = get_user_meta( $user->ID, self::TOKENS, true );
		if ( ! is_array( $tokens ) || ! $tokens ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Store Admin app', 'product-glide' ) . '</h2><table class="form-table"><tr><th>' . esc_html__( 'Signed-in phones', 'product-glide' ) . '</th><td>';
		foreach ( $tokens as $h => $t ) {
			printf(
				'<label style="display:block;margin-bottom:6px"><input type="checkbox" name="pg_app_revoke[]" value="%s"> %s — %s %s</label>',
				esc_attr( $h ),
				esc_html( $t['device'] ),
				esc_html__( 'last used', 'product-glide' ),
				esc_html( wp_date( 'd M Y, h:i A', (int) $t['last'], PG_Helpers::tz() ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Tick a phone and save the profile to sign it out.', 'product-glide' ) . '</p></td></tr></table>';
	}

	public static function profile_devices_save( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) || empty( $_POST['pg_app_revoke'] ) ) { // phpcs:ignore
			return;
		}
		$tokens = get_user_meta( $user_id, self::TOKENS, true );
		if ( ! is_array( $tokens ) ) {
			return;
		}
		foreach ( (array) wp_unslash( $_POST['pg_app_revoke'] ) as $h ) { // phpcs:ignore
			unset( $tokens[ sanitize_text_field( $h ) ] );
		}
		update_user_meta( $user_id, self::TOKENS, $tokens );
	}
}
