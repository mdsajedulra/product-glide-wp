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
		$tz   = PG_Helpers::tz();
		$from = isset( $_GET['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['from'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : wp_date( 'Y-m-01', null, $tz ); // phpcs:ignore
		$to   = isset( $_GET['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', sanitize_text_field( wp_unslash( $_GET['to'] ) ) ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : wp_date( 'Y-m-d', null, $tz ); // phpcs:ignore
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore
		$rep  = self::report( $from, $to );
		$all  = self::all();
		$msgs = array(
			'saved'   => __( 'Supplier saved.', 'product-glide' ),
			'deleted' => __( 'Supplier deleted.', 'product-glide' ),
			'paid'    => __( 'Payment saved.', 'product-glide' ),
			'paydel'  => __( 'Payment deleted.', 'product-glide' ),
			'name'    => __( 'Write the supplier name.', 'product-glide' ),
			'amount'  => __( 'Enter an amount.', 'product-glide' ),
			'rcv'     => __( 'Delivery saved. Website stock was not changed.', 'product-glide' ),
			'rcvdel'  => __( 'Delivery deleted.', 'product-glide' ),
			'rcvbad'  => __( 'Choose a book and enter how many copies came.', 'product-glide' ),
		);
		$products = wc_get_products( array( 'limit' => -1, 'status' => array( 'publish', 'private', 'draft' ), 'orderby' => 'title', 'order' => 'ASC' ) );
		$post     = esc_url( admin_url( 'admin-post.php' ) );
		$nonce    = wp_nonce_field( 'pg_suppliers', '_wpnonce', true, false );
		?>
		<div class="wrap pg-sup">
			<style>
				.pg-sup .cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px;margin:16px 0}
				.pg-sup .card2{background:#fff;border:1px solid #e3e3e3;border-radius:12px;padding:18px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
				.pg-sup .card2 h3{margin:0 0 4px;font-size:16px}
				.pg-sup .stat{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid #f2f2f2}
				.pg-sup .stat:last-child{border:0}
				.pg-sup .due{font-size:22px;font-weight:600;margin:8px 0}
				.pg-sup .due.pos{color:#b3261e}.pg-sup .due.zero{color:#2f6b4f}
				.pg-sup .muted{color:#777}
				.pg-sup details{margin-top:10px}
				.pg-sup .plist{max-height:220px;overflow:auto;border:1px solid #eee;border-radius:8px;padding:8px}
				.pg-sup .plist label{display:block;padding:3px 0}
				.pg-sup table.small td,.pg-sup table.small th{padding:6px 8px}
			</style>
			<h1><?php esc_html_e( 'Suppliers', 'product-glide' ); ?></h1>
			<?php if ( isset( $msgs[ $msg ] ) ) : ?>
				<div class="notice notice-<?php echo in_array( $msg, array( 'name', 'amount', 'rcvbad' ), true ) ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $msgs[ $msg ] ); ?></p></div>
			<?php endif; ?>
			<form method="get" style="margin:12px 0">
				<input type="hidden" name="page" value="pg-suppliers">
				<label><?php esc_html_e( 'From', 'product-glide' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $from ); ?>"></label>
				<label><?php esc_html_e( 'To', 'product-glide' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $to ); ?>"></label>
				<button class="button"><?php esc_html_e( 'Show', 'product-glide' ); ?></button>
				<span class="muted" style="margin-left:8px"><?php echo esc_html( sprintf( /* translators: statuses */ __( 'Books sold = orders in: %s (Settings → Profit). Combos are split into their books.', 'product-glide' ), implode( ', ', array_map( 'wc_get_order_status_name', $rep['statuses'] ) ) ) ); ?></span>
			</form>

			<?php $tot = array_sum( wp_list_pluck( $rep['suppliers'], 'due' ) ); if ( $rep['suppliers'] ) : ?>
			<div class="card2" style="max-width:560px;margin-top:12px"><span class="muted"><?php esc_html_e( 'You owe all suppliers now', 'product-glide' ); ?></span><div class="due <?php echo $tot > 0 ? 'pos' : 'zero'; ?>"><?php echo self::money( $tot ); // phpcs:ignore ?></div>
			<?php foreach ( $rep['suppliers'] as $x ) : ?><div class="stat"><span><?php echo esc_html( $x['name'] ); ?></span><b><?php echo self::money( $x['due'] ); // phpcs:ignore ?></b></div><?php endforeach; ?></div>
			<?php endif; ?>
			<div class="cards">
			<?php foreach ( $rep['suppliers'] as $r ) : $s = $all[ $r['id'] ]; ?>
				<div class="card2">
					<h3><?php echo esc_html( $r['name'] ); ?></h3>
					<div class="muted"><?php echo esc_html( $s['phone'] ); ?></div>
					<div class="due <?php echo $r['due'] > 0 ? 'pos' : 'zero'; ?>"><?php echo self::money( $r['due'] ); // phpcs:ignore ?> <span class="muted" style="font-size:13px;font-weight:400"><?php echo esc_html( sprintf( /* translators: date */ __( 'due now (since %s)', 'product-glide' ), $r['start'] ) ); ?></span></div>
					<div class="stat"><span><?php esc_html_e( 'Books sold in this period', 'product-glide' ); ?></span><b><?php echo esc_html( number_format_i18n( $r['qty'] ) ); ?></b></div>
										<div class="stat"><span><?php esc_html_e( 'Sales', 'product-glide' ); ?></span><b><?php echo self::money( $r['sales'] ); // phpcs:ignore ?></b></div>
					<?php if ( 'received' === $r['basis'] ) : ?>
					<div class="stat"><span><?php esc_html_e( 'Books received in this period', 'product-glide' ); ?></span><b><?php echo esc_html( number_format_i18n( $r['recv_qty'] ) ); ?> · <?php echo self::money( $r['recv'] ); // phpcs:ignore ?></b></div>
					<?php else : ?>
					<div class="stat"><span><?php esc_html_e( 'Cost (owed for this period)', 'product-glide' ); ?></span><b><?php echo self::money( $r['cost'] ); // phpcs:ignore ?></b></div>
					<?php endif; ?>
					<div class="stat"><span><?php esc_html_e( 'Paid in this period', 'product-glide' ); ?></span><b><?php echo self::money( $r['paid'] ); // phpcs:ignore ?></b></div>
					<div class="stat"><span class="muted"><?php esc_html_e( 'Since start: owed / paid', 'product-glide' ); ?></span><span class="muted"><?php echo $r['opening'] ? esc_html__( 'opening', 'product-glide' ) . ' ' . self::money( $r['opening'] ) . ' + ' : ''; // phpcs:ignore ?><?php echo self::money( 'received' === $r['basis'] ? $r['recv_all'] : $r['owed_all'] ); // phpcs:ignore ?> / <?php echo self::money( $r['paid_all'] ); // phpcs:ignore ?></span></div>
					<div class="muted" style="margin-top:6px"><?php echo 'received' === $r['basis'] ? esc_html__( 'Charged by books received', 'product-glide' ) : esc_html__( 'Charged by books sold (delivered orders)', 'product-glide' ); ?></div>
					<?php if ( $r['products'] ) : ?>
					<details><summary><?php esc_html_e( 'Books in this period', 'product-glide' ); ?></summary>
						<table class="widefat striped small"><thead><tr><th><?php esc_html_e( 'Book', 'product-glide' ); ?></th><th><?php esc_html_e( 'Qty', 'product-glide' ); ?></th><th><?php esc_html_e( 'Cost', 'product-glide' ); ?></th></tr></thead><tbody>
						<?php foreach ( $r['products'] as $p ) : ?>
							<tr><td><?php echo esc_html( $p['name'] ); ?></td><td><?php echo esc_html( $p['qty'] ); ?></td><td><?php echo self::money( $p['cost'] ); // phpcs:ignore ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</details>
					<?php endif; ?>
					<details><summary><?php esc_html_e( 'Record books received', 'product-glide' ); ?></summary>
						<form method="post" action="<?php echo $post; // phpcs:ignore ?>" style="margin-top:8px">
							<?php echo $nonce; // phpcs:ignore ?>
							<input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="receive"><input type="hidden" name="id" value="<?php echo esc_attr( $r['id'] ); ?>">
							<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>"><input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
							<p><select name="product" required style="width:100%">
								<?php foreach ( self::product_ids( $r['id'] ) as $bid ) : ?><option value="<?php echo esc_attr( $bid ); ?>"><?php echo esc_html( get_the_title( $bid ) ); ?></option><?php endforeach; ?>
							</select></p>
							<p><input type="number" name="qty" placeholder="<?php esc_attr_e( 'Copies', 'product-glide' ); ?>" required style="width:90px"> <input type="number" step="0.01" name="unit_cost" placeholder="<?php esc_attr_e( 'Price per copy', 'product-glide' ); ?>" style="width:130px"> <input type="date" name="date" value="<?php echo esc_attr( wp_date( 'Y-m-d', null, $tz ) ); ?>"></p>
							<p><input type="text" name="note" placeholder="<?php esc_attr_e( 'Note (challan no…)', 'product-glide' ); ?>" style="width:100%"></p>
							<p class="muted"><?php esc_html_e( 'Empty price = the book\'s cost price. Website stock is not changed.', 'product-glide' ); ?></p>
							<button class="button button-primary"><?php esc_html_e( 'Save delivery', 'product-glide' ); ?></button>
						</form>
					</details>
					<?php $rcvs = array_slice( self::receipts( $r['id'] ), 0, 15 ); if ( $rcvs ) : ?>
					<details><summary><?php esc_html_e( 'Deliveries', 'product-glide' ); ?></summary>
						<table class="widefat striped small"><tbody>
						<?php foreach ( $rcvs as $x ) : ?>
							<tr><td><?php echo esc_html( $x['date'] ); ?></td><td><?php echo esc_html( $x['name'] ); ?> × <?php echo esc_html( $x['qty'] ); ?></td><td><?php echo self::money( $x['total'] ); // phpcs:ignore ?><?php echo $x['note'] ? '<br><span class="muted">' . esc_html( $x['note'] ) . '</span>' : ''; ?></td><td>
								<form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this delivery?')"><?php echo $nonce; // phpcs:ignore ?><input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="delrcv"><input type="hidden" name="rcv" value="<?php echo esc_attr( $x['id'] ); ?>"><button style="border:0;background:none;cursor:pointer;color:#b32d2e">✕</button></form>
							</td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</details>
					<?php endif; ?>
					<details><summary><?php esc_html_e( 'Record a payment', 'product-glide' ); ?></summary>
						<form method="post" action="<?php echo $post; // phpcs:ignore ?>" style="margin-top:8px">
							<?php echo $nonce; // phpcs:ignore ?>
							<input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="pay"><input type="hidden" name="id" value="<?php echo esc_attr( $r['id'] ); ?>">
							<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>"><input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
							<p><input type="number" step="0.01" name="amount" placeholder="<?php esc_attr_e( 'Amount', 'product-glide' ); ?>" required style="width:120px"> <input type="date" name="date" value="<?php echo esc_attr( wp_date( 'Y-m-d', null, $tz ) ); ?>"></p>
							<p><input type="text" name="note" placeholder="<?php esc_attr_e( 'Note (bKash, cash…)', 'product-glide' ); ?>" style="width:100%"></p>
							<button class="button button-primary"><?php esc_html_e( 'Save payment', 'product-glide' ); ?></button>
						</form>
					</details>
					<?php $pays = array_slice( self::payments( $r['id'] ), 0, 10 ); if ( $pays ) : ?>
					<details><summary><?php esc_html_e( 'Payments', 'product-glide' ); ?></summary>
						<table class="widefat striped small"><tbody>
						<?php foreach ( $pays as $p ) : ?>
							<tr><td><?php echo esc_html( $p['date'] ); ?></td><td><?php echo self::money( $p['amount'] ); // phpcs:ignore ?></td><td><?php echo esc_html( $p['note'] ); ?></td><td>
								<form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this payment?')"><?php echo $nonce; // phpcs:ignore ?><input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="delpay"><input type="hidden" name="pay" value="<?php echo esc_attr( $p['id'] ); ?>"><button class="button-link-delete" style="border:0;background:none;cursor:pointer">✕</button></form>
							</td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</details>
					<?php endif; ?>
					<p style="margin:12px 0 0"><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'pg-suppliers', 'edit' => $r['id'], 'from' => $from, 'to' => $to ), admin_url( 'admin.php' ) ) ); ?>#pg-sup-form"><?php esc_html_e( 'Edit supplier & books', 'product-glide' ); ?></a></p>
				</div>
			<?php endforeach; ?>
			<?php if ( ! empty( $rep['unassigned'] ) && $rep['unassigned']['qty'] ) : $u = $rep['unassigned']; ?>
				<div class="card2" style="background:#fffaf0">
					<h3><?php esc_html_e( 'Books with no supplier', 'product-glide' ); ?></h3>
					<div class="stat"><span><?php esc_html_e( 'Sold in this period', 'product-glide' ); ?></span><b><?php echo esc_html( $u['qty'] ); ?></b></div>
					<div class="stat"><span><?php esc_html_e( 'Cost', 'product-glide' ); ?></span><b><?php echo self::money( $u['cost'] ); // phpcs:ignore ?></b></div>
					<p class="muted"><?php echo esc_html( implode( ', ', wp_list_pluck( $u['products'], 'name' ) ) ); ?></p>
				</div>
			<?php endif; ?>
			</div>

			<?php $cur = $edit && isset( $all[ $edit ] ) ? $all[ $edit ] : array( 'id' => '', 'name' => '', 'phone' => '', 'note' => '', 'start' => wp_date( 'Y-m-d', null, $tz ), 'opening' => 0 ); $mine = $cur['id'] ? array_map( 'intval', self::product_ids( $cur['id'] ) ) : array(); ?>
			<div class="card2" id="pg-sup-form" style="max-width:560px">
				<h3><?php echo $cur['id'] ? esc_html__( 'Edit supplier', 'product-glide' ) : esc_html__( 'Add a supplier', 'product-glide' ); ?></h3>
				<form method="post" action="<?php echo $post; // phpcs:ignore ?>">
					<?php echo $nonce; // phpcs:ignore ?>
					<input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>">
					<input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>"><input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
					<p><label><?php esc_html_e( 'Name', 'product-glide' ); ?><br><input type="text" name="name" value="<?php echo esc_attr( $cur['name'] ); ?>" class="regular-text" required></label></p>
					<p><label><?php esc_html_e( 'Phone', 'product-glide' ); ?><br><input type="text" name="phone" value="<?php echo esc_attr( $cur['phone'] ); ?>" class="regular-text"></label></p>
					<p><label><?php esc_html_e( 'Account starts on', 'product-glide' ); ?><br><input type="date" name="start" value="<?php echo esc_attr( isset( $cur['start'] ) ? $cur['start'] : '' ); ?>"></label>
					<label style="margin-left:12px"><?php esc_html_e( 'Due on that day (opening balance)', 'product-glide' ); ?><br><input type="number" step="0.01" name="opening" value="<?php echo esc_attr( isset( $cur['opening'] ) ? $cur['opening'] : 0 ); ?>" style="width:140px"></label></p>
					<p><label><?php esc_html_e( 'What you owe is counted by', 'product-glide' ); ?><br><select name="basis"><option value="received" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'received' ); ?>><?php esc_html_e( 'Books received (deliveries / challans)', 'product-glide' ); ?></option><option value="sold" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'sold' ); ?>><?php esc_html_e( 'Books sold (delivered orders × cost price)', 'product-glide' ); ?></option></select></label></p>
					<p class="muted"><?php esc_html_e( 'Only deliveries, sales and payments from the start date on are counted. Put what you owed on that day as the opening balance.', 'product-glide' ); ?></p>
					<p><label><?php esc_html_e( 'Note', 'product-glide' ); ?><br><textarea name="note" rows="2" class="large-text"><?php echo esc_textarea( $cur['note'] ); ?></textarea></label></p>
					<p><b><?php esc_html_e( 'Books from this supplier', 'product-glide' ); ?></b></p>
					<div class="plist">
					<?php foreach ( $products as $p ) : $other = self::of_product( $p->get_id() ); $is_combo = class_exists( 'PG_Combo' ) && PG_Combo::is_combo( $p ); ?>
						<label><input type="checkbox" name="products[]" value="<?php echo esc_attr( $p->get_id() ); ?>" <?php checked( in_array( $p->get_id(), $mine, true ) ); ?>> <?php echo esc_html( $p->get_name() ); ?>
						<?php if ( $is_combo ) : ?><span class="muted">(<?php esc_html_e( 'combo — counted by its books, leave unticked', 'product-glide' ); ?>)</span><?php elseif ( $other && $other !== $cur['id'] && isset( $all[ $other ] ) ) : ?><span class="muted">(<?php echo esc_html( $all[ $other ]['name'] ); ?>)</span><?php endif; ?></label>
					<?php endforeach; ?>
					</div>
					<p><button class="button button-primary"><?php esc_html_e( 'Save supplier', 'product-glide' ); ?></button>
					<?php if ( $cur['id'] ) : ?> <a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'pg-suppliers', 'from' => $from, 'to' => $to ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'product-glide' ); ?></a><?php endif; ?></p>
				</form>
				<?php if ( $cur['id'] ) : ?>
				<form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this supplier? Its books will have no supplier. Payments stay in the history.')"><?php echo $nonce; // phpcs:ignore ?><input type="hidden" name="action" value="pg_suppliers"><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>"><button class="button-link-delete" style="border:0;background:none;cursor:pointer;color:#b32d2e"><?php esc_html_e( 'Delete supplier', 'product-glide' ); ?></button></form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
