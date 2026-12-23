<?php
defined( 'ABSPATH' ) || exit;

/**
 * Delivery area of an order: Inside Dhaka city / Sub-urban Dhaka / Outside Dhaka.
 *
 * - One meta key per order, `_bdsa_zone` (the key BD Smart Address and the New order form
 *   already write), so checkout orders need nothing extra.
 * - Orders without it (REST / chat orders, old orders) get it worked out once: district and
 *   thana first, then the shipping method name, then the delivery charge.
 * - A filter on the Product Glide order list that works inside every status tab (the tab
 *   counts follow it), and a dropdown on the WooCommerce Orders screen (HPOS and legacy).
 *
 * Settings → General → "Show the area filter on the order list" turns it off.
 */
class PG_Area {

	const KEY     = '_bdsa_zone';
	const CHECKED = '_pg_area_checked'; // area could not be worked out; don't try every time

	public static function init() {
		if ( ! self::enabled() ) {
			return;
		}
		// WooCommerce → Orders (HPOS).
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'wc_dropdown' ), 20 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'wc_hpos_args' ) );
		// WooCommerce → Orders (legacy posts screen).
		add_action( 'restrict_manage_posts', array( __CLASS__, 'wc_dropdown_legacy' ), 20 );
		add_action( 'pre_get_posts', array( __CLASS__, 'wc_legacy_query' ) );
	}

	public static function enabled() {
		return (bool) PG_Settings::get( 'area_filter', 1 );
	}

	public static function zones() {
		return array(
			'inside'  => __( 'Inside Dhaka city', 'product-glide' ),
			'suburb'  => __( 'Sub-urban Dhaka', 'product-glide' ),
			'outside' => __( 'Outside Dhaka', 'product-glide' ),
		);
	}

	public static function valid( $zone ) {
		$zone = sanitize_key( (string) $zone );
		return isset( self::zones()[ $zone ] ) ? $zone : '';
	}

	/* ------------------------------------------------------------------ */
	/* Working out the area                                                */
	/* ------------------------------------------------------------------ */

	/** inside | suburb | outside, or '' when nothing on the order tells. */
	public static function detect( WC_Order $order ) {
		$z = self::valid( $order->get_meta( self::KEY ) );
		if ( $z ) {
			return $z;
		}

		// 1. District (WooCommerce state) and thana (city).
		if ( class_exists( 'PG_Address' ) ) {
			$g      = PG_Address::geo();
			$code   = $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state();
			$states = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( 'BD' ) : array();
			$di     = ( $code && isset( $states[ $code ] ) ) ? $g::district_from_wc_state( $states[ $code ] ) : null;
			if ( null !== $di ) {
				$city = $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city();
				$ti   = $city ? $g::resolve_thana( $di, $city ) : null;
				$z    = self::valid( PG_Address::zone( $di, $ti ) );
				if ( $z ) {
					return $z;
				}
			}
			// 1b. No district field: read the city line ("Wari, Dhaka", "Bagerhat"), then the address.
			if ( null === $di ) {
				$city = $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city();
				$addr = $order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1();
				foreach ( array( array( $city, false ), array( $addr, true ) ) as $try ) {
					if ( '' === trim( (string) $try[0] ) ) {
						continue;
					}
					$a = $g::analyze( (string) $try[0] );
					if ( null === $a['district'] || ( $try[1] && 'high' !== $a['confidence'] ) ) {
						continue;
					}
					$z = self::valid( PG_Address::zone( $a['district'], $a['thana'] ) );
					if ( $z ) {
						return $z;
					}
				}
			}
		}

		// 2. Shipping method name ("ঢাকার বাইরে ডেলিভারি", "Delivery outside Dhaka" …).
		$m = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $order->get_shipping_method() ) : strtolower( (string) $order->get_shipping_method() );
		if ( '' !== $m ) {
			$words = array(
				'suburb'  => array( 'sub-urban', 'suburb', 'sub urban', 'সাব-আরবান', 'সাব আরবান', 'সাবআরবান' ),
				'outside' => array( 'outside', 'বাইরে', 'বাহিরে' ),
				'inside'  => array( 'inside', 'ভেতরে', 'ভিতরে', 'dhaka city' ),
			);
			foreach ( $words as $zone => $list ) {
				foreach ( $list as $w ) {
					if ( false !== strpos( $m, $w ) ) {
						return $zone;
					}
				}
			}
		}

		// 3. Delivery charge, only when it matches one area's fee and no other.
		if ( class_exists( 'PG_Address' ) && count( $order->get_shipping_methods() ) ) {
			$paid = round( (float) $order->get_shipping_total(), 2 );
			$hit  = array();
			foreach ( array_keys( self::zones() ) as $zone ) {
				if ( round( (float) PG_Address::fee( $zone ), 2 ) === $paid ) {
					$hit[] = $zone;
				}
			}
			if ( 1 === count( $hit ) ) {
				return $hit[0];
			}
		}
		return '';
	}

	/** Save the area on orders that don't have it yet (a few at a time, newest first). */
	public static function fill_missing( $limit = 100 ) {
		if ( get_transient( 'pg_area_fill' ) ) {
			return 0;
		}
		set_transient( 'pg_area_fill', 1, 20 );
		$ids = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => $limit,
				'return'     => 'ids',
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array(
						'key'     => self::KEY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::CHECKED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			if ( ! $o ) {
				continue;
			}
			$z = self::detect( $o );
			if ( $z ) {
				$o->update_meta_data( self::KEY, $z );
				++$n;
			} else {
				$o->update_meta_data( self::CHECKED, 1 );
			}
			$o->save_meta_data();
		}
		return $n;
	}

	/* ------------------------------------------------------------------ */
	/* Counting and filtering                                              */
	/* ------------------------------------------------------------------ */

	/** status (without wc-) => zone => number of orders. */
	public static function matrix() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		global $wpdb;
		if ( PG_Helpers::hpos() ) {
			$sql = "SELECT o.status AS st, m.meta_value AS z, COUNT(DISTINCT o.id) AS n
				FROM {$wpdb->prefix}wc_orders o
				INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id AND m.meta_key = %s
				WHERE o.type = 'shop_order'
				GROUP BY o.status, m.meta_value";
		} else {
			$sql = "SELECT p.post_status AS st, m.meta_value AS z, COUNT(DISTINCT p.ID) AS n
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'shop_order'
				GROUP BY p.post_status, m.meta_value";
		}
		$cache = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, self::KEY ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$st = 0 === strpos( $r->st, 'wc-' ) ? substr( $r->st, 3 ) : $r->st;
			$z  = self::valid( $r->z );
			if ( ! $z ) {
				continue;
			}
			if ( ! isset( $cache[ $st ][ $z ] ) ) {
				$cache[ $st ][ $z ] = 0;
			}
			$cache[ $st ][ $z ] += (int) $r->n;
		}
		return $cache;
	}

	/** Order id => zone for these orders. */
	public static function zone_map( array $ids ) {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$t   = PG_Helpers::hpos() ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$c   = PG_Helpers::hpos() ? 'order_id' : 'post_id';
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', $chunk );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$c} AS id, meta_value AS z FROM {$t} WHERE meta_key = %s AND {$c} IN ({$in})", self::KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r->id ] = self::valid( $r->z );
			}
		}
		return $out;
	}

	/** Keep only the ids in this zone, in the same order. */
	public static function filter_ids( array $ids, $zone ) {
		if ( ! $zone ) {
			return array_values( $ids );
		}
		$map = self::zone_map( $ids );
		return array_values(
			array_filter(
				$ids,
				function ( $id ) use ( $map, $zone ) {
					return isset( $map[ (int) $id ] ) && $map[ (int) $id ] === $zone;
				}
			)
		);
	}

	/** Status tab counts inside one zone (same keys as PG_Orders::counts()). */
	public static function status_counts( $zone, array $statuses ) {
		$m      = self::matrix();
		$counts = array();
		$total  = 0;
		foreach ( $statuses as $st ) {
			$n               = isset( $m[ $st ][ $zone ] ) ? (int) $m[ $st ][ $zone ] : 0;
			$counts[ $st ]   = $n;
			$total          += $n;
		}
		$counts['all'] = $total;
		if ( class_exists( 'PG_Returns' ) ) {
			$counts['returns'] = count( self::filter_ids( PG_Returns::pending_ids(), $zone ) );
		}
		return $counts;
	}

	/**
	 * Area chip counts for the open status tab.
	 *
	 * @param string   $status   Open tab.
	 * @param string[] $statuses Statuses that make up "All".
	 * @param int[]    $ids      For list-based tabs (returns, call list…), the tab's order ids.
	 */
	public static function area_counts( $status, array $statuses, $ids = null ) {
		$out = array();
		if ( is_array( $ids ) ) {
			$map = self::zone_map( $ids );
			foreach ( array_keys( self::zones() ) as $z ) {
				$out[ $z ] = 0;
			}
			foreach ( $map as $z ) {
				if ( $z ) {
					++$out[ $z ];
				}
			}
			$out['all'] = count( $ids );
			return $out;
		}
		$m    = self::matrix();
		$sts  = 'all' === $status ? $statuses : array( $status );
		foreach ( array_keys( self::zones() ) as $z ) {
			$n = 0;
			foreach ( $sts as $st ) {
				$n += isset( $m[ $st ][ $z ] ) ? (int) $m[ $st ][ $z ] : 0;
			}
			$out[ $z ] = $n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce → Orders screen                                         */
	/* ------------------------------------------------------------------ */

	private static function current() {
		return isset( $_GET['pg_area'] ) ? self::valid( wp_unslash( $_GET['pg_area'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function dropdown_html() {
		$cur = self::current();
		echo '<select name="pg_area" id="pg-area-filter">';
		echo '<option value="">' . esc_html__( 'All areas', 'product-glide' ) . '</option>';
		foreach ( self::zones() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $cur, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	public static function wc_dropdown( $order_type = 'shop_order' ) {
		if ( 'shop_order' !== $order_type ) {
			return;
		}
		self::fill_missing();
		self::dropdown_html();
	}

	public static function wc_dropdown_legacy( $post_type ) {
		if ( 'shop_order' !== $post_type ) {
			return;
		}
		self::fill_missing();
		self::dropdown_html();
	}

	private static function meta_clause( $zone ) {
		return array(
			'key'   => self::KEY,
			'value' => $zone,
		);
	}

	public static function wc_hpos_args( $args ) {
		$zone = self::current();
		if ( ! $zone ) {
			return $args;
		}
		$mq                 = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
		$mq[]               = self::meta_clause( $zone );
		$args['meta_query'] = $mq; // phpcs:ignore WordPress.DB.SlowDBQuery
		return $args;
	}

	public static function wc_legacy_query( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || 'shop_order' !== $q->get( 'post_type' ) ) {
			return;
		}
		$zone = self::current();
		if ( ! $zone ) {
			return;
		}
		$mq   = (array) $q->get( 'meta_query' );
		$mq[] = self::meta_clause( $zone );
		$q->set( 'meta_query', $mq );
	}
}
