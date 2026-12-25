<?php
defined( 'ABSPATH' ) || exit;

/**
 * Suppliers: who supplies which product, and a separate account for each supplier.
 *
 *  - Suppliers live in the option pg_suppliers (id => name, phone, note).
 *  - Each product (or variation's parent) has a supplier in meta _pg_supplier.
 *  - A combo line is split into its components, so each book counts for its own supplier.
 *  - Payments to suppliers live in the option pg_supplier_payments.
 *  - The report counts order lines in the chosen statuses (default: the Profit statuses),
 *    with quantity, sales and cost (cost price × quantity) per supplier, and what is still due.
 */
class PG_Suppliers {

	const OPT     = 'pg_suppliers';
	const PAY     = 'pg_supplier_payments';
	const META    = '_pg_supplier';
	const RCV     = 'pg_supplier_receipts';

	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_field' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_pg_suppliers', array( __CLASS__, 'handle_post' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Supplier list                                                       */
	/* ------------------------------------------------------------------ */

	public static function all() {
		$list = get_option( self::OPT, array() );
		return is_array( $list ) ? $list : array();
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** Create (no id) or update a supplier. Returns the supplier or WP_Error. */
	public static function save( array $in ) {
		$name = isset( $in['name'] ) ? sanitize_text_field( $in['name'] ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'pg_supplier_name', __( 'Write the supplier name.', 'product-glide' ) );
		}
		$all = self::all();
		$id  = isset( $in['id'] ) ? sanitize_key( $in['id'] ) : '';
		if ( '' === $id || ! isset( $all[ $id ] ) ) {
			$id = 's' . strtolower( wp_generate_password( 8, false, false ) );
		}
		$all[ $id ] = array(
			'id'      => $id,
			'name'    => $name,
			'phone'   => isset( $in['phone'] ) ? sanitize_text_field( $in['phone'] ) : '',
			'note'    => isset( $in['note'] ) ? sanitize_textarea_field( $in['note'] ) : '',
			'start'   => isset( $in['start'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $in['start'] ) ? (string) $in['start'] : ( isset( $all[ $id ]['start'] ) ? $all[ $id ]['start'] : wp_date( 'Y-m-d', null, PG_Helpers::tz() ) ),
			'opening' => isset( $in['opening'] ) && '' !== $in['opening'] ? round( (float) $in['opening'], 2 ) : ( isset( $all[ $id ]['opening'] ) ? (float) $all[ $id ]['opening'] : 0.0 ),
			'basis'   => isset( $in['basis'] ) && in_array( $in['basis'], array( 'sold', 'received' ), true ) ? $in['basis'] : ( isset( $all[ $id ]['basis'] ) ? $all[ $id ]['basis'] : 'received' ),
			'created' => isset( $all[ $id ]['created'] ) ? $all[ $id ]['created'] : time(),
		);
		update_option( self::OPT, $all, false );
		return $all[ $id ];
	}

	/** Delete a supplier. Its products become "no supplier"; its payments stay in the history. */
	public static function delete( $id ) {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		update_option( self::OPT, $all, false );
		foreach ( self::product_ids( $id ) as $pid ) {
			delete_post_meta( $pid, self::META );
		}
		return true;
	}

	public static function product_ids( $supplier_id ) {
		return get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $supplier_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/** Supplier id of a product (a variation uses its parent's). */
	public static function of_product( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id ) {
			return '';
		}
		$s = (string) get_post_meta( $product_id, self::META, true );
		if ( '' === $s && 'product_variation' === get_post_type( $product_id ) ) {
			$s = (string) get_post_meta( wp_get_post_parent_id( $product_id ), self::META, true );
		}
		return $s;
	}

	public static function set_product( $product_id, $supplier_id ) {
		$supplier_id = sanitize_key( (string) $supplier_id );
		if ( '' === $supplier_id || ! self::get( $supplier_id ) ) {
			delete_post_meta( $product_id, self::META );
			return '';
		}
		update_post_meta( $product_id, self::META, $supplier_id );
		return $supplier_id;
	}

	/* ------------------------------------------------------------------ */
	/* Product editor field                                                */
	/* ------------------------------------------------------------------ */

	public static function field() {
		global $post;
		$opts = array( '' => __( '— No supplier —', 'product-glide' ) );
		foreach ( self::all() as $s ) {
			$opts[ $s['id'] ] = $s['name'];
		}
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => 'pg_supplier',
				'label'       => __( 'Supplier', 'product-glide' ),
				'options'     => $opts,
				'value'       => $post ? (string) get_post_meta( $post->ID, self::META, true ) : '',
				'desc_tip'    => true,
				'description' => __( 'Who supplies this product. Used for the supplier account in Product Glide and the mobile app. A combo is counted by its components.', 'product-glide' ),
			)
		);
		echo '</div>';
	}

	public static function save_field( $product ) {
		if ( isset( $_POST['pg_supplier'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::set_product( $product->get_id(), sanitize_key( wp_unslash( $_POST['pg_supplier'] ) ) ); // phpcs:ignore
		}
	}

	/* ------------------------------------------------------------------ */
	/* Payments                                                            */
	/* ------------------------------------------------------------------ */

	public static function payments( $supplier_id = '' ) {
		$all = get_option( self::PAY, array() );
		$all = is_array( $all ) ? $all : array();
		if ( '' !== $supplier_id ) {
			$all = array_filter(
				$all,
				function ( $p ) use ( $supplier_id ) {
					return isset( $p['supplier'] ) && $p['supplier'] === $supplier_id;
				}
			);
		}
		usort(
			$all,
			function ( $a, $b ) {
				return strcmp( $b['date'], $a['date'] );
			}
		);
		return array_values( $all );
	}

	public static function add_payment( $supplier_id, $amount, $date = '', $note = '' ) {
		if ( ! self::get( $supplier_id ) ) {
			return new WP_Error( 'pg_supplier', __( 'Supplier not found.', 'product-glide' ) );
		}
		$amount = round( (float) $amount, 2 );
		if ( 0.0 === $amount ) {
			return new WP_Error( 'pg_amount', __( 'Enter an amount.', 'product-glide' ) );
		}
		$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? $date : wp_date( 'Y-m-d', null, PG_Helpers::tz() );
		$all  = get_option( self::PAY, array() );
		$all  = is_array( $all ) ? $all : array();
		$id   = 'p' . strtolower( wp_generate_password( 10, false, false ) );
		$row  = array(
			'id'       => $id,
			'supplier' => $supplier_id,
			'amount'   => $amount,
			'date'     => $date,
			'note'     => sanitize_text_field( $note ),
			'by'       => get_current_user_id(),
			'at'       => time(),
		);
		$all[ $id ] = $row;
		update_option( self::PAY, $all, false );
		return $row;
	}

	public static function delete_payment( $id ) {
		$all = get_option( self::PAY, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		update_option( self::PAY, $all, false );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Deliveries (books received from a supplier)                         */
	/* ------------------------------------------------------------------ */

	public static function receipts( $supplier_id = '' ) {
		$all = get_option( self::RCV, array() );
		$all = is_array( $all ) ? $all : array();
		if ( '' !== $supplier_id ) {
			$all = array_filter(
				$all,
				function ( $r ) use ( $supplier_id ) {
					return isset( $r['supplier'] ) && $r['supplier'] === $supplier_id;
				}
			);
		}
		usort(
			$all,
			function ( $a, $b ) {
				return strcmp( $b['date'], $a['date'] );
			}
		);
		return array_values( $all );
	}

	/** Record books received. Stock on the website is not changed. */
	public static function add_receipt( $supplier_id, $product_id, $qty, $unit_cost = '', $date = '', $note = '' ) {
		if ( ! self::get( $supplier_id ) ) {
			return new WP_Error( 'pg_supplier', __( 'Supplier not found.', 'product-glide' ) );
		}
		$product_id = absint( $product_id );
		$qty        = (int) $qty;
		if ( ! $product_id || 'product' !== get_post_type( $product_id ) || 0 === $qty ) {
			return new WP_Error( 'pg_receipt', __( 'Choose a book and enter how many copies came.', 'product-glide' ) );
		}
		if ( '' === $unit_cost || null === $unit_cost ) {
			$unit_cost = class_exists( 'PG_Profit' ) ? (float) PG_Profit::get_cost( $product_id ) : 0;
		}
		$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? $date : wp_date( 'Y-m-d', null, PG_Helpers::tz() );
		$all  = get_option( self::RCV, array() );
		$all  = is_array( $all ) ? $all : array();
		$id   = 'r' . strtolower( wp_generate_password( 10, false, false ) );
		$row  = array(
			'id'        => $id,
			'supplier'  => $supplier_id,
			'product'   => $product_id,
			'name'      => get_the_title( $product_id ),
			'qty'       => $qty,
			'unit_cost' => round( (float) $unit_cost, 2 ),
			'total'     => round( $qty * (float) $unit_cost, 2 ),
			'date'      => $date,
			'note'      => sanitize_text_field( $note ),
			'by'        => get_current_user_id(),
			'at'        => time(),
		);
		$all[ $id ] = $row;
		update_option( self::RCV, $all, false );
		return $row;
	}

	public static function delete_receipt( $id ) {
		$all = get_option( self::RCV, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		update_option( self::RCV, $all, false );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Report                                                              */
	/* ------------------------------------------------------------------ */

	/** Statuses that count as sold for suppliers (the Profit statuses by default). */
	public static function statuses() {
		$st = (array) PG_Settings::get( 'profit_statuses', array( 'completed', 'partial_delivered' ) );
		return apply_filters( 'pg_supplier_statuses', $st ? $st : array( 'completed' ) );
	}

	/**
	 * Split sold units of a product into supplier rows: array of array( product_id, qty, sales ).
	 * A combo (with no supplier of its own) becomes its components; sales are shared by component cost.
	 */
	private static function split( $pid, $qty, $sales ) {
		$spec = '' === self::of_product( $pid ) && class_exists( 'PG_Combo' ) ? PG_Combo::components( $pid ) : array();
		if ( ! $spec ) {
			return array( array( $pid, $qty, $sales ) );
		}
		$weights = array();
		foreach ( $spec as $cid => $per ) {
			$c               = class_exists( 'PG_Profit' ) ? (float) PG_Profit::get_cost( (int) $cid ) : 0;
			$weights[ $cid ] = max( 0, $c ) * max( 1, (int) $per );
		}
		$wsum = array_sum( $weights );
		$n    = count( $spec );
		$out  = array();
		foreach ( $spec as $cid => $per ) {
			$share = $wsum > 0 ? $weights[ $cid ] / $wsum : 1 / $n;
			$out[] = array( (int) $cid, $qty * max( 1, (int) $per ), $sales * $share );
		}
		return $out;
	}

	/**
	 * Units sold per product (variation if any) in orders with these statuses, optionally between
	 * two UTC datetimes. One query; works with HPOS and legacy order storage.
	 * Returns product_id => array( qty, sales, orders ).
	 */
	private static function sold( array $statuses, $start = '', $end = '' ) {
		global $wpdb;
		$st  = array_map(
			function ( $x ) {
				return 'wc-' . sanitize_key( $x );
			},
			$statuses
		);
		$in  = implode( ',', array_fill( 0, count( $st ), '%s' ) );
		$oi  = $wpdb->prefix . 'woocommerce_order_items';
		$oim = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( PG_Helpers::hpos() ) {
			$ot   = $wpdb->prefix . 'wc_orders';
			$join = "JOIN {$ot} o ON o.id = i.order_id AND o.type = 'shop_order' AND o.status IN ({$in})";
			$date = $start ? ' AND o.date_created_gmt >= %s AND o.date_created_gmt < %s' : '';
		} else {
			$join = "JOIN {$wpdb->posts} o ON o.ID = i.order_id AND o.post_type = 'shop_order' AND o.post_status IN ({$in})";
			$date = $start ? ' AND o.post_date_gmt >= %s AND o.post_date_gmt < %s' : '';
		}
		$args = $st;
		if ( $start ) {
			$args[] = $start;
			$args[] = $end;
		}
		$sql  = "SELECT IF( CAST(v.meta_value AS UNSIGNED) > 0, CAST(v.meta_value AS UNSIGNED), CAST(p.meta_value AS UNSIGNED) ) AS pid,
				SUM( CAST(q.meta_value AS DECIMAL(12,2)) ) AS qty, SUM( CAST(t.meta_value AS DECIMAL(14,2)) ) AS sales, COUNT( DISTINCT i.order_id ) AS orders
			FROM {$oi} i {$join}
			JOIN {$oim} p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id'
			LEFT JOIN {$oim} v ON v.order_item_id = i.order_item_id AND v.meta_key = '_variation_id'
			LEFT JOIN {$oim} q ON q.order_item_id = i.order_item_id AND q.meta_key = '_qty'
			LEFT JOIN {$oim} t ON t.order_item_id = i.order_item_id AND t.meta_key = '_line_total'
			WHERE i.order_item_type = 'line_item'{$date}
			GROUP BY pid";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$pid = (int) $r['pid'];
			if ( $pid ) {
				$out[ $pid ] = array( 'qty' => (int) round( (float) $r['qty'] ), 'sales' => (float) $r['sales'], 'orders' => (int) $r['orders'] );
			}
		}
		return $out;
	}

	/**
	 * Supplier account for a date range (Y-m-d, Bangladesh time).
	 * Returns array( from, to, statuses, suppliers => [ id, name, qty, sales, cost, paid, paid_all, owed_all, due, products[] ], unassigned => {...} ).
	 */
	public static function report( $from, $to, $supplier_filter = '' ) {
		list( $start, $end ) = PG_Helpers::bd_range_bounds_utc( $from, $to );
		$statuses = self::statuses();
		$rows     = array();
		$blank    = function ( $id, $name ) {
			return array(
				'id'       => $id,
				'name'     => $name,
				'qty'      => 0,
				'sales'    => 0.0,
				'cost'     => 0.0,
				'orders'   => 0,
				'paid'     => 0.0,
				'paid_all' => 0.0,
				'owed_all' => 0.0,
				'due'      => 0.0,
				'opening'  => 0.0,
				'start'    => '',
				'basis'    => 'sold',
				'recv_qty' => 0,
				'recv'     => 0.0,
				'recv_all' => 0.0,
				'recv_qty_all' => 0,
				'products' => array(),
			);
		};
		foreach ( self::all() as $s ) {
			$rows[ $s['id'] ] = $blank( $s['id'], $s['name'] );
		}
		$rows['_none'] = $blank( '', __( 'No supplier', 'product-glide' ) );

		$cost_cache = array();
		$cost_of    = function ( $pid ) use ( &$cost_cache ) {
			if ( ! isset( $cost_cache[ $pid ] ) ) {
				$cost_cache[ $pid ] = class_exists( 'PG_Profit' ) ? (float) PG_Profit::get_cost( $pid ) : 0.0;
			}
			return $cost_cache[ $pid ];
		};

		// Range (for the period) and all time (for the balance): one SQL sum per product each.
		$windows = array( 'range' => array( self::sold( $statuses, $start, $end ), null ) );
		foreach ( array_unique( wp_list_pluck( self::all(), 'start' ) ) as $sd ) {
			if ( $sd ) {
				list( $ss ) = PG_Helpers::bd_day_bounds_utc( $sd );
				$windows[ 'all_' . $sd ] = array( self::sold( $statuses, $ss, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ), $sd );
			}
		}
		foreach ( $windows as $window => $pack ) {
			list( $sold, $since ) = $pack;
			$window = null === $since ? 'range' : 'all';
			foreach ( $sold as $pid => $agg ) {
				foreach ( self::split( $pid, $agg['qty'], $agg['sales'] ) as $part ) {
					list( $cid, $qty, $sales ) = $part;
					$sid = self::of_product( $cid );
					$key = '' !== $sid && isset( $rows[ $sid ] ) ? $sid : '_none';
					if ( '' !== $supplier_filter && $key !== $supplier_filter ) {
						continue;
					}
					$cost = $cost_of( $cid ) * $qty;
					if ( 'all' === $window ) {
						$sup = '_none' === $key ? null : self::get( $key );
						if ( $sup && isset( $sup['start'] ) && $sup['start'] === $since ) {
							$rows[ $key ]['owed_all'] += $cost;
						}
						continue;
					}
					$rows[ $key ]['qty']   += $qty;
					$rows[ $key ]['sales'] += $sales;
					$rows[ $key ]['cost']  += $cost;
					$rows[ $key ]['orders'] += $agg['orders'];
					if ( ! isset( $rows[ $key ]['products'][ $cid ] ) ) {
						$rows[ $key ]['products'][ $cid ] = array(
							'id'        => $cid,
							'name'      => get_the_title( $cid ),
							'qty'       => 0,
							'sales'     => 0.0,
							'cost'      => 0.0,
							'unit_cost' => $cost_of( $cid ),
						);
					}
					$rows[ $key ]['products'][ $cid ]['qty']   += $qty;
					$rows[ $key ]['products'][ $cid ]['sales'] += $sales;
					$rows[ $key ]['products'][ $cid ]['cost']  += $cost;
				}
			}
		}

		foreach ( self::receipts() as $rc ) {
			$k = isset( $rows[ $rc['supplier'] ] ) ? $rc['supplier'] : null;
			if ( ! $k ) {
				continue;
			}
			$sup = self::get( $k );
			if ( ! $sup || empty( $sup['start'] ) || $rc['date'] >= $sup['start'] ) {
				$rows[ $k ]['recv_all']     += (float) $rc['total'];
				$rows[ $k ]['recv_qty_all'] += (int) $rc['qty'];
			}
			if ( $rc['date'] >= $from && $rc['date'] <= $to ) {
				$rows[ $k ]['recv']     += (float) $rc['total'];
				$rows[ $k ]['recv_qty'] += (int) $rc['qty'];
			}
		}

		foreach ( self::payments() as $p ) {
			$k = isset( $rows[ $p['supplier'] ] ) ? $p['supplier'] : null;
			if ( ! $k ) {
				continue;
			}
			$sup = self::get( $k );
			if ( $sup && ! empty( $sup['start'] ) && $p['date'] < $sup['start'] ) {
				continue;
			}
			$rows[ $k ]['paid_all'] += (float) $p['amount'];
			if ( $p['date'] >= $from && $p['date'] <= $to ) {
				$rows[ $k ]['paid'] += (float) $p['amount'];
			}
		}

		$out = array();
		foreach ( $rows as $k => $r ) {
			$sup           = '_none' === $k ? null : self::get( $k );
			$r['opening']  = $sup && isset( $sup['opening'] ) ? (float) $sup['opening'] : 0.0;
			$r['start']    = $sup && isset( $sup['start'] ) ? $sup['start'] : '';
			$r['basis']    = $sup && isset( $sup['basis'] ) ? $sup['basis'] : 'sold';
			$r['due']      = round( $r['opening'] + ( 'received' === $r['basis'] ? $r['recv_all'] : $r['owed_all'] ) - $r['paid_all'], 2 );
			$r['recv_all'] = round( $r['recv_all'], 2 );
			$r['sales']    = round( $r['sales'], 2 );
			$r['cost']     = round( $r['cost'], 2 );
			$r['owed_all'] = round( $r['owed_all'], 2 );
			$r['products'] = array_values(
				array_map(
					function ( $p ) {
						$p['sales'] = round( $p['sales'], 2 );
						$p['cost']  = round( $p['cost'], 2 );
						return $p;
					},
					$r['products']
				)
			);
			usort(
				$r['products'],
				function ( $a, $b ) {
					return $b['qty'] - $a['qty'];
				}
			);
			if ( '_none' === $k ) {
				$unassigned = $r;
				continue;
			}
			if ( '' !== $supplier_filter && $k !== $supplier_filter ) {
				continue;
			}
			$out[] = $r;
		}
		return array(
			'from'       => $from,
			'to'         => $to,
			'statuses'   => array_values( $statuses ),
			'suppliers'  => $out,
			'unassigned' => '' === $supplier_filter ? $unassigned : null,
		);
	}

	/* ------------------------------------------------------------------ */
	/* wp-admin page: Product Glide → Suppliers                             */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_submenu_page( 'product-glide', __( 'Suppliers', 'product-glide' ), __( 'Suppliers', 'product-glide' ), 'manage_woocommerce', 'pg-suppliers', array( __CLASS__, 'page' ) );
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'pg-suppliers' ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_post() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed', 'product-glide' ) );
		}
		check_admin_referer( 'pg_suppliers' );
		$in = wp_unslash( $_POST ); // phpcs:ignore
		$do = isset( $in['do'] ) ? sanitize_key( $in['do'] ) : '';
		$keep = array();
		foreach ( array( 'from', 'to' ) as $k ) {
			if ( ! empty( $in[ $k ] ) ) {
				$keep[ $k ] = sanitize_text_field( $in[ $k ] );
			}
		}
		if ( 'save' === $do ) {
			$s = self::save( array( 'id' => isset( $in['id'] ) ? $in['id'] : '', 'name' => isset( $in['name'] ) ? $in['name'] : '', 'phone' => isset( $in['phone'] ) ? $in['phone'] : '', 'note' => isset( $in['note'] ) ? $in['note'] : '', 'start' => isset( $in['start'] ) ? $in['start'] : '', 'opening' => isset( $in['opening'] ) ? $in['opening'] : '', 'basis' => isset( $in['basis'] ) ? $in['basis'] : '' ) );
			if ( is_wp_error( $s ) ) {
				self::back( array_merge( $keep, array( 'msg' => 'name' ) ) );
			}
			$want = isset( $in['products'] ) ? array_map( 'absint', (array) $in['products'] ) : array();
			foreach ( self::product_ids( $s['id'] ) as $pid ) {
				if ( ! in_array( (int) $pid, $want, true ) ) {
					delete_post_meta( $pid, self::META );
				}
			}
			foreach ( $want as $pid ) {
				self::set_product( $pid, $s['id'] );
			}
			self::back( array_merge( $keep, array( 'msg' => 'saved' ) ) );
		}
		if ( 'delete' === $do && ! empty( $in['id'] ) ) {
			self::delete( sanitize_key( $in['id'] ) );
			self::back( array_merge( $keep, array( 'msg' => 'deleted' ) ) );
		}
		if ( 'pay' === $do && ! empty( $in['id'] ) ) {
			$r = self::add_payment( sanitize_key( $in['id'] ), isset( $in['amount'] ) ? $in['amount'] : 0, isset( $in['date'] ) ? $in['date'] : '', isset( $in['note'] ) ? $in['note'] : '' );
			self::back( array_merge( $keep, array( 'msg' => is_wp_error( $r ) ? 'amount' : 'paid' ) ) );
		}
		if ( 'receive' === $do && ! empty( $in['id'] ) ) {
			$r = self::add_receipt( sanitize_key( $in['id'] ), isset( $in['product'] ) ? $in['product'] : 0, isset( $in['qty'] ) ? $in['qty'] : 0, isset( $in['unit_cost'] ) ? $in['unit_cost'] : '', isset( $in['date'] ) ? $in['date'] : '', isset( $in['note'] ) ? $in['note'] : '' );
			self::back( array_merge( $keep, array( 'msg' => is_wp_error( $r ) ? 'rcvbad' : 'rcv' ) ) );
		}
		if ( 'delrcv' === $do && ! empty( $in['rcv'] ) ) {
			self::delete_receipt( sanitize_key( $in['rcv'] ) );
			self::back( array_merge( $keep, array( 'msg' => 'rcvdel' ) ) );
		}
		if ( 'delpay' === $do && ! empty( $in['pay'] ) ) {
			self::delete_payment( sanitize_key( $in['pay'] ) );
			self::back( array_merge( $keep, array( 'msg' => 'paydel' ) ) );
		}
		self::back( $keep );
	}

	private static function money( $n ) {
		return esc_html( number_format_i18n( (float) $n, 0 ) . ' ' . html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) );
	}

	public static function page() {
		$tz    = PG_Helpers::tz();
		$g     = function ( $k ) {
			return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : ''; // phpcs:ignore
		};
		$from  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g( 'from' ) ) ? $g( 'from' ) : wp_date( 'Y-m-01', null, $tz );
		$to    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g( 'to' ) ) ? $g( 'to' ) : wp_date( 'Y-m-d', null, $tz );
		$edit  = sanitize_key( $g( 'edit' ) );
		$open  = sanitize_key( $g( 'open' ) );
		$msg   = sanitize_key( $g( 'msg' ) );
		$rep   = self::report( $from, $to );
		$all   = self::all();
		$today = wp_date( 'Y-m-d', null, $tz );
		$msgs  = array(
			'saved'   => array( 'ok', __( 'Supplier saved.', 'product-glide' ) ),
			'deleted' => array( 'ok', __( 'Supplier deleted.', 'product-glide' ) ),
			'paid'    => array( 'ok', __( 'Payment saved.', 'product-glide' ) ),
			'paydel'  => array( 'ok', __( 'Payment deleted.', 'product-glide' ) ),
			'rcv'     => array( 'ok', __( 'Delivery saved. Website stock was not changed.', 'product-glide' ) ),
			'rcvdel'  => array( 'ok', __( 'Delivery deleted.', 'product-glide' ) ),
			'name'    => array( 'err', __( 'Write the supplier name.', 'product-glide' ) ),
			'amount'  => array( 'err', __( 'Enter an amount.', 'product-glide' ) ),
			'rcvbad'  => array( 'err', __( 'Choose a book and enter how many copies came.', 'product-glide' ) ),
		);
		$products = wc_get_products( array( 'limit' => -1, 'status' => array( 'publish', 'private', 'draft' ), 'orderby' => 'title', 'order' => 'ASC' ) );
		$post     = esc_url( admin_url( 'admin-post.php' ) );
		$nonce    = wp_nonce_field( 'pg_suppliers', '_wpnonce', true, false );
		$hidden   = '<input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="from" value="' . esc_attr( $from ) . '"><input type="hidden" name="to" value="' . esc_attr( $to ) . '">' . $nonce;
		$url      = function ( $args = array() ) use ( $from, $to ) {
			return esc_url( add_query_arg( array_merge( array( 'page' => 'pg-suppliers', 'from' => $from, 'to' => $to ), $args ), admin_url( 'admin.php' ) ) );
		};
		$total    = array_sum( wp_list_pluck( $rep['suppliers'], 'due' ) );
		$showform = $edit || ! $all || 'new' === $open;
		$cur      = $edit && isset( $all[ $edit ] ) ? $all[ $edit ] : array( 'id' => '', 'name' => '', 'phone' => '', 'note' => '', 'start' => $today, 'opening' => 0, 'basis' => 'received' );
		$mine     = $cur['id'] ? array_map( 'intval', self::product_ids( $cur['id'] ) ) : array();
		$initial  = function ( $name ) {
			$name = trim( preg_replace( '/^(ড\.|ডঃ|dr\.?|md\.?|মোঃ)\s*/iu', '', $name ) );
			return mb_substr( $name, 0, 1 );
		};
		?>
		<div class="wrap pgs">
		<style>
			.pgs{--ink:#1c1c1a;--muted:#6b6860;--line:#ece6da;--soft:#f8f5ef;--card:#fff;--red:#b3261e;--green:#2f6b4f;--gold:#c8962c;max-width:1180px;color:var(--ink)}
			.pgs *{box-sizing:border-box}
			.pgs .pgs-head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:18px 0 18px}
			.pgs h1{font-size:26px;font-weight:700;margin:0;padding:0;letter-spacing:-.2px}
			.pgs .sub{color:var(--muted);margin-top:4px;font-size:13px}
			.pgs .btn{display:inline-flex;align-items:center;gap:6px;height:38px;padding:0 16px;border-radius:10px;border:1px solid var(--line);background:#fff;color:var(--ink);font-weight:600;font-size:13px;text-decoration:none;cursor:pointer;transition:.15s}
			.pgs .btn:hover{border-color:#d8cfbf;background:var(--soft);color:var(--ink)}
			.pgs .btn.primary{background:var(--ink);border-color:var(--ink);color:#fff}
			.pgs .btn.primary:hover{background:#000;color:#fff}
			.pgs .btn.red{background:var(--red);border-color:var(--red);color:#fff}
			.pgs .btn.link{border:0;background:none;color:var(--red);padding:0;height:auto}
			.pgs .note{padding:12px 16px;border-radius:12px;margin:0 0 16px;font-weight:500}
			.pgs .note.ok{background:#eaf4ee;color:var(--green)}
			.pgs .note.err{background:#fbeceb;color:var(--red)}
			.pgs .hero{display:grid;grid-template-columns:1.2fr 2fr;gap:16px;margin-bottom:18px}
			.pgs .panel{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:22px;box-shadow:0 1px 2px rgba(28,28,26,.04)}
			.pgs .total-label{color:var(--muted);font-size:13px;font-weight:600;text-transform:uppercase;letter-spacing:.6px}
			.pgs .total{font-size:40px;font-weight:800;margin:6px 0 2px;letter-spacing:-1px}
			.pgs .total.zero{color:var(--green)}
			.pgs .owe-row{display:flex;align-items:center;gap:12px;padding:12px 0;border-top:1px solid var(--line)}
			.pgs .owe-row:first-child{border-top:0}
			.pgs .av{width:38px;height:38px;border-radius:12px;background:#f3ece0;color:var(--red);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:16px;flex:none}
			.pgs .owe-row .n{flex:1;font-weight:600}
			.pgs .owe-row .n small{display:block;color:var(--muted);font-weight:400;font-size:12px}
			.pgs .owe-row .v{font-weight:700;font-size:16px}
			.pgs .filter{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
			.pgs input[type=date],.pgs input[type=text],.pgs input[type=number],.pgs select,.pgs textarea{height:38px;border:1px solid var(--line);border-radius:10px;padding:0 12px;background:#fff;font-size:13px;box-shadow:none;max-width:100%}
			.pgs textarea{height:auto;padding:10px 12px}
			.pgs input:focus,.pgs select:focus,.pgs textarea:focus{border-color:var(--ink);box-shadow:0 0 0 2px rgba(28,28,26,.08);outline:0}
			.pgs .sup{background:var(--card);border:1px solid var(--line);border-radius:18px;margin-bottom:16px;overflow:hidden}
			.pgs .sup-top{display:flex;align-items:center;gap:14px;padding:20px 22px;flex-wrap:wrap}
			.pgs .sup-top .av{width:48px;height:48px;font-size:20px;border-radius:14px}
			.pgs .sup-top h2{margin:0;font-size:18px;font-weight:700}
			.pgs .chip{display:inline-block;font-size:11px;font-weight:600;padding:3px 9px;border-radius:999px;background:var(--soft);color:var(--muted);margin-top:4px}
			.pgs .sup-due{margin-left:auto;text-align:right}
			.pgs .sup-due b{display:block;font-size:26px;font-weight:800;color:var(--red);letter-spacing:-.5px}
			.pgs .sup-due b.zero{color:var(--green)}
			.pgs .sup-due span{color:var(--muted);font-size:12px}
			.pgs .kpis{display:grid;grid-template-columns:repeat(4,1fr);border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:var(--soft)}
			.pgs .kpi{padding:14px 22px;border-left:1px solid var(--line)}
			.pgs .kpi:first-child{border-left:0}
			.pgs .kpi span{display:block;color:var(--muted);font-size:12px;margin-bottom:4px}
			.pgs .kpi b{font-size:17px;font-weight:700}
			.pgs .kpi small{color:var(--muted);font-weight:500}
			.pgs .tabs{display:flex;gap:4px;padding:10px 16px 0;border-bottom:1px solid var(--line);overflow-x:auto}
			.pgs .tab{padding:10px 14px;font-weight:600;font-size:13px;color:var(--muted);border:0;background:none;cursor:pointer;border-bottom:2px solid transparent;white-space:nowrap}
			.pgs .tab.on{color:var(--ink);border-bottom-color:var(--red)}
			.pgs .pane{display:none;padding:18px 22px 22px}
			.pgs .pane.on{display:block}
			.pgs table.t{width:100%;border-collapse:collapse;font-size:13px}
			.pgs table.t th{text-align:left;color:var(--muted);font-weight:600;font-size:12px;padding:8px 10px;border-bottom:1px solid var(--line)}
			.pgs table.t td{padding:11px 10px;border-bottom:1px solid #f4efe6;vertical-align:middle}
			.pgs table.t tr:last-child td{border-bottom:0}
			.pgs table.t .r{text-align:right}
			.pgs .empty{color:var(--muted);padding:18px 0;text-align:center}
			.pgs .form-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:12px}
			.pgs .form-row label{display:flex;flex-direction:column;gap:5px;font-size:12px;font-weight:600;color:var(--muted)}
			.pgs .inline-form{background:var(--soft);border-radius:14px;padding:16px;margin-bottom:16px}
			.pgs .x{border:0;background:none;color:#b8b1a4;cursor:pointer;font-size:16px;padding:4px}
			.pgs .x:hover{color:var(--red)}
			.pgs .books{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:6px;max-height:280px;overflow:auto;border:1px solid var(--line);border-radius:12px;padding:10px}
			.pgs .books label{display:flex;gap:8px;align-items:flex-start;padding:6px 8px;border-radius:8px;font-size:13px}
			.pgs .books label:hover{background:var(--soft)}
			.pgs .books small{color:var(--muted);display:block}
			.pgs .help{color:var(--muted);font-size:12px;margin:4px 0 12px}
			.pgs .unassigned{background:#fffaf0;border:1px dashed #e6cf9c;border-radius:14px;padding:14px 18px;margin-bottom:16px;font-size:13px}
			@media (max-width:900px){.pgs .hero{grid-template-columns:1fr}.pgs .kpis{grid-template-columns:repeat(2,1fr)}.pgs .kpi:nth-child(3){border-left:0}.pgs .kpi:nth-child(n+3){border-top:1px solid var(--line)}}
			@media (max-width:560px){.pgs .sup-due{margin-left:0;text-align:left;width:100%}.pgs .total{font-size:32px}}
		</style>

		<div class="pgs-head">
			<div>
				<h1><?php esc_html_e( 'Suppliers', 'product-glide' ); ?></h1>
				<div class="sub"><?php esc_html_e( 'Who supplies which book, what came in, what you paid and what you still owe.', 'product-glide' ); ?></div>
			</div>
			<a class="btn primary" href="<?php echo $url( array( 'open' => 'new' ) ); // phpcs:ignore ?>#pgs-form">+ <?php esc_html_e( 'Add supplier', 'product-glide' ); ?></a>
		</div>

		<?php if ( isset( $msgs[ $msg ] ) ) : ?>
			<div class="note <?php echo esc_attr( $msgs[ $msg ][0] ); ?>"><?php echo esc_html( $msgs[ $msg ][1] ); ?></div>
		<?php endif; ?>

		<?php if ( $rep['suppliers'] ) : ?>
		<div class="hero">
			<div class="panel">
				<div class="total-label"><?php esc_html_e( 'You owe suppliers', 'product-glide' ); ?></div>
				<div class="total <?php echo $total > 0 ? '' : 'zero'; ?>"><?php echo self::money( $total ); // phpcs:ignore ?></div>
				<div class="sub"><?php echo esc_html( sprintf( /* translators: date */ __( 'As of today, %s', 'product-glide' ), wp_date( 'd M Y', null, $tz ) ) ); ?></div>
			</div>
			<div class="panel">
				<?php foreach ( $rep['suppliers'] as $x ) : ?>
					<div class="owe-row">
						<div class="av"><?php echo esc_html( $initial( $x['name'] ) ); ?></div>
						<div class="n"><?php echo esc_html( $x['name'] ); ?><small><?php echo 'received' === $x['basis'] ? esc_html__( 'Charged by books received', 'product-glide' ) : esc_html__( 'Charged by books sold', 'product-glide' ); ?></small></div>
						<div class="v" style="color:<?php echo $x['due'] > 0 ? 'var(--red)' : 'var(--green)'; ?>"><?php echo self::money( $x['due'] ); // phpcs:ignore ?></div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="pgs-head" style="margin-top:0">
			<form class="filter" method="get">
				<input type="hidden" name="page" value="pg-suppliers">
				<span class="sub" style="margin:0;font-weight:600"><?php esc_html_e( 'Period', 'product-glide' ); ?></span>
				<input type="date" name="from" value="<?php echo esc_attr( $from ); ?>">
				<span class="sub" style="margin:0">–</span>
				<input type="date" name="to" value="<?php echo esc_attr( $to ); ?>">
				<button class="btn"><?php esc_html_e( 'Show', 'product-glide' ); ?></button>
			</form>
			<div class="sub" style="margin:0"><?php echo esc_html( sprintf( /* translators: statuses */ __( 'Books sold = orders marked %s', 'product-glide' ), implode( ', ', array_map( 'wc_get_order_status_name', $rep['statuses'] ) ) ) ); ?></div>
		</div>
		<?php endif; ?>

		<?php foreach ( $rep['suppliers'] as $r ) : $sid = $r['id']; $s = $all[ $sid ]; $books = self::product_ids( $sid ); $rcvs = self::receipts( $sid ); $pays = self::payments( $sid ); ?>
		<div class="sup" data-sup="<?php echo esc_attr( $sid ); ?>">
			<div class="sup-top">
				<div class="av"><?php echo esc_html( $initial( $r['name'] ) ); ?></div>
				<div>
					<h2><?php echo esc_html( $r['name'] ); ?></h2>
					<span class="chip"><?php echo esc_html( sprintf( /* translators: date */ __( 'Account since %s', 'product-glide' ), $r['start'] ? wp_date( 'd M Y', strtotime( $r['start'] . ' 12:00' ), $tz ) : '—' ) ); ?></span>
					<?php if ( $s['phone'] ) : ?><span class="chip"><?php echo esc_html( $s['phone'] ); ?></span><?php endif; ?>
				</div>
				<div class="sup-due">
					<b class="<?php echo $r['due'] > 0 ? '' : 'zero'; ?>"><?php echo self::money( $r['due'] ); // phpcs:ignore ?></b>
					<span><?php esc_html_e( 'you owe now', 'product-glide' ); ?></span>
				</div>
			</div>
			<div class="kpis">
				<div class="kpi"><span><?php esc_html_e( 'Opening balance', 'product-glide' ); ?></span><b><?php echo self::money( $r['opening'] ); // phpcs:ignore ?></b></div>
				<?php if ( 'received' === $r['basis'] ) : ?>
				<div class="kpi"><span><?php esc_html_e( 'Books received', 'product-glide' ); ?></span><b><?php echo self::money( $r['recv_all'] ); // phpcs:ignore ?></b> <small><?php echo esc_html( sprintf( /* translators: copies */ __( '%s copies', 'product-glide' ), number_format_i18n( $r['recv_qty_all'] ) ) ); ?></small></div>
				<?php else : ?>
				<div class="kpi"><span><?php esc_html_e( 'Books sold × cost', 'product-glide' ); ?></span><b><?php echo self::money( $r['owed_all'] ); // phpcs:ignore ?></b></div>
				<?php endif; ?>
				<div class="kpi"><span><?php esc_html_e( 'Paid', 'product-glide' ); ?></span><b style="color:var(--green)"><?php echo self::money( $r['paid_all'] ); // phpcs:ignore ?></b></div>
				<div class="kpi"><span><?php esc_html_e( 'Sold in this period', 'product-glide' ); ?></span><b><?php echo esc_html( number_format_i18n( $r['qty'] ) ); ?></b> <small><?php esc_html_e( 'copies', 'product-glide' ); ?> · <?php echo self::money( $r['sales'] ); // phpcs:ignore ?></small></div>
			</div>
			<div class="tabs">
				<button type="button" class="tab on" data-pane="rcv"><?php esc_html_e( 'Deliveries', 'product-glide' ); ?></button>
				<button type="button" class="tab" data-pane="pay"><?php esc_html_e( 'Payments', 'product-glide' ); ?></button>
				<button type="button" class="tab" data-pane="sold"><?php esc_html_e( 'Sales this period', 'product-glide' ); ?></button>
				<button type="button" class="tab" data-pane="books"><?php echo esc_html( sprintf( /* translators: n */ __( 'Books (%d)', 'product-glide' ), count( $books ) ) ); ?></button>
			</div>

			<div class="pane on" data-pane="rcv">
				<form class="inline-form" method="post" action="<?php echo $post; // phpcs:ignore ?>">
					<?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="receive"><input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>">
					<div class="form-row">
						<label style="flex:2;min-width:200px"><?php esc_html_e( 'Book', 'product-glide' ); ?>
							<select name="product" required><?php foreach ( $books as $bid ) : ?><option value="<?php echo esc_attr( $bid ); ?>"><?php echo esc_html( get_the_title( $bid ) ); ?></option><?php endforeach; ?></select></label>
						<label><?php esc_html_e( 'Copies', 'product-glide' ); ?><input type="number" name="qty" required style="width:90px"></label>
						<label><?php esc_html_e( 'Price per copy', 'product-glide' ); ?><input type="number" step="0.01" name="unit_cost" placeholder="<?php esc_attr_e( 'cost price', 'product-glide' ); ?>" style="width:120px"></label>
						<label><?php esc_html_e( 'Date', 'product-glide' ); ?><input type="date" name="date" value="<?php echo esc_attr( $today ); ?>"></label>
						<label style="flex:1;min-width:150px"><?php esc_html_e( 'Note', 'product-glide' ); ?><input type="text" name="note" placeholder="<?php esc_attr_e( 'Challan no…', 'product-glide' ); ?>"></label>
						<button class="btn primary"><?php esc_html_e( 'Add delivery', 'product-glide' ); ?></button>
					</div>
					<div class="help" style="margin:0"><?php esc_html_e( 'Empty price uses the book\'s cost price. Website stock is not changed.', 'product-glide' ); ?></div>
				</form>
				<?php if ( $rcvs ) : ?>
				<table class="t"><thead><tr><th><?php esc_html_e( 'Date', 'product-glide' ); ?></th><th><?php esc_html_e( 'Book', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Copies', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Price', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Total', 'product-glide' ); ?></th><th></th></tr></thead><tbody>
				<?php foreach ( $rcvs as $x ) : ?>
					<tr><td><?php echo esc_html( wp_date( 'd M Y', strtotime( $x['date'] . ' 12:00' ), $tz ) ); ?><?php echo $x['note'] ? '<br><small class="sub">' . esc_html( $x['note'] ) . '</small>' : ''; ?></td><td><?php echo esc_html( $x['name'] ); ?></td><td class="r"><?php echo esc_html( number_format_i18n( $x['qty'] ) ); ?></td><td class="r"><?php echo self::money( $x['unit_cost'] ); // phpcs:ignore ?></td><td class="r"><b><?php echo self::money( $x['total'] ); // phpcs:ignore ?></b></td>
					<td class="r"><form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this delivery?')"><?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="delrcv"><input type="hidden" name="rcv" value="<?php echo esc_attr( $x['id'] ); ?>"><button class="x" title="<?php esc_attr_e( 'Delete', 'product-glide' ); ?>">✕</button></form></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php else : ?><div class="empty"><?php esc_html_e( 'No deliveries yet.', 'product-glide' ); ?></div><?php endif; ?>
			</div>

			<div class="pane" data-pane="pay">
				<form class="inline-form" method="post" action="<?php echo $post; // phpcs:ignore ?>">
					<?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="pay"><input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>">
					<div class="form-row">
						<label><?php esc_html_e( 'Amount', 'product-glide' ); ?><input type="number" step="0.01" name="amount" required style="width:140px"></label>
						<label><?php esc_html_e( 'Date', 'product-glide' ); ?><input type="date" name="date" value="<?php echo esc_attr( $today ); ?>"></label>
						<label style="flex:1;min-width:180px"><?php esc_html_e( 'Note', 'product-glide' ); ?><input type="text" name="note" placeholder="<?php esc_attr_e( 'bKash, cash, bank…', 'product-glide' ); ?>"></label>
						<button class="btn primary"><?php esc_html_e( 'Add payment', 'product-glide' ); ?></button>
					</div>
				</form>
				<?php if ( $pays ) : ?>
				<table class="t"><thead><tr><th><?php esc_html_e( 'Date', 'product-glide' ); ?></th><th><?php esc_html_e( 'Note', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Amount', 'product-glide' ); ?></th><th></th></tr></thead><tbody>
				<?php foreach ( $pays as $x ) : ?>
					<tr><td><?php echo esc_html( wp_date( 'd M Y', strtotime( $x['date'] . ' 12:00' ), $tz ) ); ?></td><td><?php echo esc_html( $x['note'] ); ?></td><td class="r"><b style="color:var(--green)"><?php echo self::money( $x['amount'] ); // phpcs:ignore ?></b></td>
					<td class="r"><form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this payment?')"><?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="delpay"><input type="hidden" name="pay" value="<?php echo esc_attr( $x['id'] ); ?>"><button class="x" title="<?php esc_attr_e( 'Delete', 'product-glide' ); ?>">✕</button></form></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php else : ?><div class="empty"><?php esc_html_e( 'No payments yet.', 'product-glide' ); ?></div><?php endif; ?>
			</div>

			<div class="pane" data-pane="sold">
				<?php if ( $r['products'] ) : ?>
				<table class="t"><thead><tr><th><?php esc_html_e( 'Book', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Copies sold', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Sales', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'At cost', 'product-glide' ); ?></th></tr></thead><tbody>
				<?php foreach ( $r['products'] as $p ) : ?>
					<tr><td><?php echo esc_html( $p['name'] ); ?></td><td class="r"><?php echo esc_html( number_format_i18n( $p['qty'] ) ); ?></td><td class="r"><?php echo self::money( $p['sales'] ); // phpcs:ignore ?></td><td class="r"><?php echo self::money( $p['cost'] ); // phpcs:ignore ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php else : ?><div class="empty"><?php esc_html_e( 'No sales in this period.', 'product-glide' ); ?></div><?php endif; ?>
			</div>

			<div class="pane" data-pane="books">
				<?php if ( $books ) : ?>
				<table class="t"><thead><tr><th><?php esc_html_e( 'Book', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Cost price', 'product-glide' ); ?></th></tr></thead><tbody>
				<?php foreach ( $books as $bid ) : $c = class_exists( 'PG_Profit' ) ? PG_Profit::get_cost( $bid ) : null; ?>
					<tr><td><?php echo esc_html( get_the_title( $bid ) ); ?></td><td class="r"><?php echo null === $c ? '<span class="sub">' . esc_html__( 'not set', 'product-glide' ) . '</span>' : self::money( $c ); // phpcs:ignore ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<?php else : ?><div class="empty"><?php esc_html_e( 'No books assigned.', 'product-glide' ); ?></div><?php endif; ?>
				<p style="margin:14px 0 0"><a class="btn" href="<?php echo $url( array( 'edit' => $sid ) ); // phpcs:ignore ?>#pgs-form"><?php esc_html_e( 'Edit supplier & books', 'product-glide' ); ?></a></p>
			</div>
		</div>
		<?php endforeach; ?>

		<?php if ( ! empty( $rep['unassigned'] ) && $rep['unassigned']['qty'] ) : $u = $rep['unassigned']; ?>
			<div class="unassigned"><b><?php esc_html_e( 'Sold this period with no supplier:', 'product-glide' ); ?></b> <?php echo esc_html( implode( ', ', array_map( function ( $p ) { return $p['name'] . ' (' . $p['qty'] . ')'; }, $u['products'] ) ) ); ?></div>
		<?php endif; ?>

		<?php if ( $showform ) : ?>
		<div class="panel" id="pgs-form" style="max-width:760px;margin-top:8px">
			<h2 style="margin:0 0 16px;font-size:18px"><?php echo $cur['id'] ? esc_html__( 'Edit supplier', 'product-glide' ) : esc_html__( 'Add a supplier', 'product-glide' ); ?></h2>
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>">
				<?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>">
				<div class="form-row">
					<label style="flex:2;min-width:220px"><?php esc_html_e( 'Name', 'product-glide' ); ?><input type="text" name="name" value="<?php echo esc_attr( $cur['name'] ); ?>" required></label>
					<label style="flex:1;min-width:160px"><?php esc_html_e( 'Phone', 'product-glide' ); ?><input type="text" name="phone" value="<?php echo esc_attr( $cur['phone'] ); ?>"></label>
				</div>
				<div class="form-row">
					<label style="flex:1;min-width:240px"><?php esc_html_e( 'What you owe is counted by', 'product-glide' ); ?>
						<select name="basis"><option value="received" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'received' ); ?>><?php esc_html_e( 'Books received (deliveries / challans)', 'product-glide' ); ?></option><option value="sold" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'sold' ); ?>><?php esc_html_e( 'Books sold (delivered orders × cost price)', 'product-glide' ); ?></option></select></label>
					<label><?php esc_html_e( 'Account starts on', 'product-glide' ); ?><input type="date" name="start" value="<?php echo esc_attr( isset( $cur['start'] ) ? $cur['start'] : $today ); ?>"></label>
					<label><?php esc_html_e( 'Owed on that day', 'product-glide' ); ?><input type="number" step="0.01" name="opening" value="<?php echo esc_attr( isset( $cur['opening'] ) ? $cur['opening'] : 0 ); ?>" style="width:150px"></label>
				</div>
				<div class="help"><?php esc_html_e( 'Only deliveries, sales and payments from the start date on are counted. Put what you owed on that day as the opening balance.', 'product-glide' ); ?></div>
				<div class="form-row"><label style="flex:1"><?php esc_html_e( 'Note', 'product-glide' ); ?><textarea name="note" rows="2"><?php echo esc_textarea( $cur['note'] ); ?></textarea></label></div>
				<div class="total-label" style="margin:8px 0 8px"><?php esc_html_e( 'Books from this supplier', 'product-glide' ); ?></div>
				<div class="books">
				<?php foreach ( $products as $p ) : $other = self::of_product( $p->get_id() ); $is_combo = class_exists( 'PG_Combo' ) && PG_Combo::is_combo( $p ); ?>
					<label><input type="checkbox" name="products[]" value="<?php echo esc_attr( $p->get_id() ); ?>" <?php checked( in_array( $p->get_id(), $mine, true ) ); ?> <?php disabled( $is_combo ); ?>>
					<span><?php echo esc_html( $p->get_name() ); ?>
					<?php if ( $is_combo ) : ?><small><?php esc_html_e( 'Combo, counted by its books', 'product-glide' ); ?></small><?php elseif ( $other && $other !== $cur['id'] && isset( $all[ $other ] ) ) : ?><small><?php echo esc_html( sprintf( /* translators: supplier */ __( 'Now: %s', 'product-glide' ), $all[ $other ]['name'] ) ); ?></small><?php endif; ?></span></label>
				<?php endforeach; ?>
				</div>
				<div style="display:flex;gap:10px;align-items:center;margin-top:16px">
					<button class="btn primary"><?php esc_html_e( 'Save supplier', 'product-glide' ); ?></button>
					<?php if ( $all ) : ?><a class="btn" href="<?php echo $url(); // phpcs:ignore ?>"><?php esc_html_e( 'Cancel', 'product-glide' ); ?></a><?php endif; ?>
				</div>
			</form>
			<?php if ( $cur['id'] ) : ?>
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>" style="margin-top:14px" onsubmit="return confirm('Delete this supplier? Its books will have no supplier. Deliveries and payments stay in the history.')"><?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>"><button class="btn link"><?php esc_html_e( 'Delete supplier', 'product-glide' ); ?></button></form>
			<?php endif; ?>
		</div>
		<?php endif; ?>
		<script>
		document.querySelectorAll('.pgs .sup').forEach(function(card){
			card.querySelectorAll('.tab').forEach(function(t){
				t.addEventListener('click',function(){
					card.querySelectorAll('.tab').forEach(function(x){x.classList.toggle('on',x===t);});
					card.querySelectorAll('.pane').forEach(function(p){p.classList.toggle('on',p.dataset.pane===t.dataset.pane);});
				});
			});
		});
		</script>
		</div>
		<?php
	}
}
