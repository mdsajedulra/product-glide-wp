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
	public static function add_receipt( $supplier_id, $product_id, $qty, $unit_cost = '', $date = '', $note = '', $type = 'in' ) {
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
			'type'      => 'return' === $type ? 'return' : 'in',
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
	/* Running ledger                                                      */
	/* ------------------------------------------------------------------ */

	/** Copies sold per Bangladesh day and product since a date (delivered orders). date => pid => qty. */
	private static function sold_daily( array $statuses, $since ) {
		global $wpdb;
		$st  = array_map(
			function ( $x ) {
				return 'wc-' . sanitize_key( $x );
			},
			$statuses
		);
		$in  = implode( ',', array_fill( 0, count( $st ), '%s' ) );
		$off = (int) round( PG_Helpers::tz()->getOffset( new DateTime( 'now' ) ) / 60 );
		list( $start ) = PG_Helpers::bd_day_bounds_utc( $since );
		$oi  = $wpdb->prefix . 'woocommerce_order_items';
		$oim = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( PG_Helpers::hpos() ) {
			$ot   = $wpdb->prefix . 'wc_orders';
			$join = "JOIN {$ot} o ON o.id = i.order_id AND o.type = 'shop_order' AND o.status IN ({$in})";
			$col  = 'o.date_created_gmt';
		} else {
			$join = "JOIN {$wpdb->posts} o ON o.ID = i.order_id AND o.post_type = 'shop_order' AND o.post_status IN ({$in})";
			$col  = 'o.post_date_gmt';
		}
		$sql  = "SELECT DATE( DATE_ADD( {$col}, INTERVAL {$off} MINUTE ) ) AS d,
				IF( CAST(v.meta_value AS UNSIGNED) > 0, CAST(v.meta_value AS UNSIGNED), CAST(p.meta_value AS UNSIGNED) ) AS pid,
				SUM( CAST(q.meta_value AS DECIMAL(12,2)) ) AS qty
			FROM {$oi} i {$join}
			JOIN {$oim} p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id'
			LEFT JOIN {$oim} v ON v.order_item_id = i.order_item_id AND v.meta_key = '_variation_id'
			LEFT JOIN {$oim} q ON q.order_item_id = i.order_item_id AND q.meta_key = '_qty'
			WHERE i.order_item_type = 'line_item' AND {$col} >= %s
			GROUP BY d, pid";
		$args = array_merge( $st, array( $start ) );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['d'] ][ (int) $r['pid'] ] = (int) round( (float) $r['qty'] );
		}
		return $out;
	}

	/**
	 * One supplier's running account, oldest first, with the balance after each line:
	 * opening, books in, returns, payments, and copies sold per day (money only when charged by sales).
	 * Also stock per book: in − returned − sold.
	 */
	public static function ledger( $supplier_id ) {
		$sup = self::get( $supplier_id );
		if ( ! $sup ) {
			return null;
		}
		$start = ! empty( $sup['start'] ) ? $sup['start'] : wp_date( 'Y-m-d', (int) $sup['created'], PG_Helpers::tz() );
		$basis = isset( $sup['basis'] ) ? $sup['basis'] : 'received';
		$lines = array();
		$stock = array();
		$book  = function ( $pid ) use ( &$stock ) {
			if ( ! isset( $stock[ $pid ] ) ) {
				$stock[ $pid ] = array( 'id' => $pid, 'name' => get_the_title( $pid ), 'in' => 0, 'returned' => 0, 'sold' => 0 );
			}
		};
		foreach ( self::product_ids( $supplier_id ) as $pid ) {
			$book( (int) $pid );
		}
		if ( ! empty( $sup['opening'] ) ) {
			$lines[] = array( 'date' => $start, 'sort' => 0, 'type' => 'opening', 'text' => __( 'Opening balance', 'product-glide' ), 'qty' => 0, 'amount' => (float) $sup['opening'], 'id' => '' );
		}
		foreach ( self::receipts( $supplier_id ) as $r ) {
			if ( $r['date'] < $start ) {
				continue;
			}
			$ret = isset( $r['type'] ) && 'return' === $r['type'];
			$book( (int) $r['product'] );
			$stock[ (int) $r['product'] ][ $ret ? 'returned' : 'in' ] += (int) $r['qty'];
			$lines[] = array(
				'date'   => $r['date'],
				'sort'   => 1,
				'type'   => $ret ? 'return' : 'in',
				'text'   => $r['name'],
				'qty'    => (int) $r['qty'],
				'price'  => (float) $r['unit_cost'],
				'amount' => ( $ret ? -1 : 1 ) * (float) $r['total'],
				'note'   => $r['note'],
				'id'     => $r['id'],
				'at'     => isset( $r['at'] ) ? (int) $r['at'] : 0,
			);
		}
		foreach ( self::payments( $supplier_id ) as $p ) {
			if ( $p['date'] < $start ) {
				continue;
			}
			$lines[] = array( 'date' => $p['date'], 'sort' => 2, 'type' => 'payment', 'text' => __( 'Payment', 'product-glide' ), 'qty' => 0, 'amount' => -1 * (float) $p['amount'], 'note' => $p['note'], 'id' => $p['id'], 'at' => isset( $p['at'] ) ? (int) $p['at'] : 0 );
		}
		$cost = function ( $pid ) {
			return class_exists( 'PG_Profit' ) ? (float) PG_Profit::get_cost( $pid ) : 0.0;
		};
		foreach ( self::sold_daily( self::statuses(), $start ) as $d => $per ) {
			$qty = 0;
			$amt = 0.0;
			$names = array();
			foreach ( $per as $pid => $q ) {
				foreach ( self::split( $pid, $q, 0 ) as $part ) {
					list( $cid, $cq ) = $part;
					if ( self::of_product( $cid ) !== $supplier_id ) {
						continue;
					}
					$book( $cid );
					$stock[ $cid ]['sold'] += $cq;
					$qty                   += $cq;
					$amt                   += $cq * $cost( $cid );
					$names[ $cid ]          = ( isset( $names[ $cid ] ) ? $names[ $cid ] : 0 ) + $cq;
				}
			}
			if ( $qty ) {
				$txt = array();
				foreach ( $names as $cid => $q ) {
					$txt[] = get_the_title( $cid ) . ' × ' . $q;
				}
				$lines[] = array( 'date' => $d, 'sort' => 3, 'type' => 'sold', 'text' => implode( ', ', $txt ), 'qty' => $qty, 'amount' => 'sold' === $basis ? $amt : 0.0, 'id' => '' );
			}
		}
		usort(
			$lines,
			function ( $a, $b ) {
				return array( $a['date'], $a['sort'], isset( $a['at'] ) ? $a['at'] : 0 ) <=> array( $b['date'], $b['sort'], isset( $b['at'] ) ? $b['at'] : 0 );
			}
		);
		$bal = 0.0;
		foreach ( $lines as &$l ) {
			$bal          += $l['amount'];
			$l['balance']  = round( $bal, 2 );
			$l['amount']   = round( $l['amount'], 2 );
		}
		unset( $l );
		foreach ( $stock as &$b ) {
			$b['left'] = $b['in'] - $b['returned'] - $b['sold'];
		}
		unset( $b );
		return array(
			'supplier' => $sup,
			'start'    => $start,
			'basis'    => $basis,
			'due'      => round( $bal, 2 ),
			'lines'    => array_reverse( $lines ),
			'stock'    => array_values( $stock ),
		);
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
			$sup  = self::get( $k );
			$sign = isset( $rc['type'] ) && 'return' === $rc['type'] ? -1 : 1;
			if ( ! $sup || empty( $sup['start'] ) || $rc['date'] >= $sup['start'] ) {
				$rows[ $k ]['recv_all']     += $sign * (float) $rc['total'];
				$rows[ $k ]['recv_qty_all'] += $sign * (int) $rc['qty'];
			}
			if ( $rc['date'] >= $from && $rc['date'] <= $to ) {
				$rows[ $k ]['recv']     += $sign * (float) $rc['total'];
				$rows[ $k ]['recv_qty'] += $sign * (int) $rc['qty'];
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
		foreach ( array( 'from', 'to', 'open' ) as $k ) {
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
		if ( 'entry' === $do && ! empty( $in['id'] ) ) {
			$kind = isset( $in['kind'] ) ? sanitize_key( $in['kind'] ) : 'in';
			$keep['open'] = sanitize_key( $in['id'] );
			if ( 'payment' === $kind ) {
				$r = self::add_payment( sanitize_key( $in['id'] ), isset( $in['amount'] ) ? $in['amount'] : 0, isset( $in['date'] ) ? $in['date'] : '', isset( $in['note'] ) ? $in['note'] : '' );
				self::back( array_merge( $keep, array( 'msg' => is_wp_error( $r ) ? 'amount' : 'paid' ) ) );
			}
			$r = self::add_receipt( sanitize_key( $in['id'] ), isset( $in['product'] ) ? $in['product'] : 0, isset( $in['qty'] ) ? $in['qty'] : 0, isset( $in['unit_cost'] ) ? $in['unit_cost'] : '', isset( $in['date'] ) ? $in['date'] : '', isset( $in['note'] ) ? $in['note'] : '', 'return' === $kind ? 'return' : 'in' );
			self::back( array_merge( $keep, array( 'msg' => is_wp_error( $r ) ? 'rcvbad' : ( 'return' === $kind ? 'ret' : 'rcv' ) ) ) );
		}
		if ( 'receive' === $do && ! empty( $in['id'] ) ) {
			$r = self::add_receipt( sanitize_key( $in['id'] ), isset( $in['product'] ) ? $in['product'] : 0, isset( $in['qty'] ) ? $in['qty'] : 0, isset( $in['unit_cost'] ) ? $in['unit_cost'] : '', isset( $in['date'] ) ? $in['date'] : '', isset( $in['note'] ) ? $in['note'] : '', isset( $in['kind'] ) && 'return' === $in['kind'] ? 'return' : 'in' );
			self::back( array_merge( $keep, array( 'msg' => is_wp_error( $r ) ? 'rcvbad' : ( isset( $in['kind'] ) && 'return' === $in['kind'] ? 'ret' : 'rcv' ) ) ) );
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
		$edit  = sanitize_key( $g( 'edit' ) );
		$open  = sanitize_key( $g( 'open' ) );
		$msg   = sanitize_key( $g( 'msg' ) );
		$all   = self::all();
		$today = wp_date( 'Y-m-d', null, $tz );
		$msgs  = array(
			'saved'   => array( 'ok', __( 'Supplier saved.', 'product-glide' ) ),
			'deleted' => array( 'ok', __( 'Supplier deleted.', 'product-glide' ) ),
			'paid'    => array( 'ok', __( 'Payment added.', 'product-glide' ) ),
			'paydel'  => array( 'ok', __( 'Payment deleted.', 'product-glide' ) ),
			'rcv'     => array( 'ok', __( 'Books in added. Website stock was not changed.', 'product-glide' ) ),
			'ret'     => array( 'ok', __( 'Return added. Website stock was not changed.', 'product-glide' ) ),
			'rcvdel'  => array( 'ok', __( 'Entry deleted.', 'product-glide' ) ),
			'name'    => array( 'err', __( 'Write the supplier name.', 'product-glide' ) ),
			'amount'  => array( 'err', __( 'Enter an amount.', 'product-glide' ) ),
			'rcvbad'  => array( 'err', __( 'Choose a book and enter how many copies.', 'product-glide' ) ),
		);
		$ledgers = array();
		foreach ( $all as $sid => $s ) {
			$ledgers[ $sid ] = self::ledger( $sid );
		}
		$total    = array_sum( wp_list_pluck( $ledgers, 'due' ) );
		$products = wc_get_products( array( 'limit' => -1, 'status' => array( 'publish', 'private', 'draft' ), 'orderby' => 'title', 'order' => 'ASC' ) );
		$post     = esc_url( admin_url( 'admin-post.php' ) );
		$nonce    = wp_nonce_field( 'pg_suppliers', '_wpnonce', true, false );
		$hidden   = '<input type="hidden" name="action" value="pg_suppliers">' . $nonce;
		$url      = function ( $args = array() ) {
			return esc_url( add_query_arg( array_merge( array( 'page' => 'pg-suppliers' ), $args ), admin_url( 'admin.php' ) ) );
		};
		$showform = $edit || ! $all || 'new' === $open;
		$cur      = $edit && isset( $all[ $edit ] ) ? $all[ $edit ] : array( 'id' => '', 'name' => '', 'phone' => '', 'note' => '', 'start' => $today, 'opening' => 0, 'basis' => 'received' );
		$mine     = $cur['id'] ? array_map( 'intval', self::product_ids( $cur['id'] ) ) : array();
		$initial  = function ( $name ) {
			return mb_substr( trim( preg_replace( '/^(ড\.|ডঃ|dr\.?|md\.?|মোঃ)\s*/iu', '', $name ) ), 0, 1 );
		};
		$day      = function ( $d ) use ( $tz, $today ) {
			if ( $d === $today ) {
				return __( 'Today', 'product-glide' );
			}
			return wp_date( 'd M Y', strtotime( $d . ' 12:00' ), $tz );
		};
		$types    = array(
			'opening' => array( __( 'Opening balance', 'product-glide' ), '#6b6860', '#f3efe7' ),
			'in'      => array( __( 'Books in', 'product-glide' ), '#2457a6', '#eaf0fa' ),
			'return'  => array( __( 'Returned', 'product-glide' ), '#b7831f', '#fbf3e1' ),
			'payment' => array( __( 'Payment', 'product-glide' ), '#2f6b4f', '#e8f3ec' ),
			'sold'    => array( __( 'Sold', 'product-glide' ), '#6b6860', '#f3efe7' ),
		);
		?>
		<div class="wrap pgs">
		<style>
			.pgs{--ink:#1c1c1a;--muted:#6b6860;--line:#ece6da;--soft:#f8f5ef;--red:#b3261e;--green:#2f6b4f;max-width:1100px;color:var(--ink)}
			.pgs *{box-sizing:border-box}
			.pgs .head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin:18px 0}
			.pgs h1{font-size:26px;font-weight:700;margin:0;padding:0}
			.pgs .sub{color:var(--muted);font-size:13px}
			.pgs .btn{display:inline-flex;align-items:center;gap:6px;height:38px;padding:0 16px;border-radius:10px;border:1px solid var(--line);background:#fff;color:var(--ink);font-weight:600;font-size:13px;text-decoration:none;cursor:pointer}
			.pgs .btn:hover{background:var(--soft);color:var(--ink)}
			.pgs .btn.dark{background:var(--ink);border-color:var(--ink);color:#fff}
			.pgs .btn.link{border:0;background:none;color:var(--red);padding:0;height:auto}
			.pgs .note{padding:12px 16px;border-radius:12px;margin:0 0 16px;font-weight:500}
			.pgs .note.ok{background:#eaf4ee;color:var(--green)}.pgs .note.err{background:#fbeceb;color:var(--red)}
			.pgs .panel{background:#fff;border:1px solid var(--line);border-radius:18px;padding:22px;box-shadow:0 1px 2px rgba(28,28,26,.04)}
			.pgs .summary{display:flex;gap:24px;align-items:center;flex-wrap:wrap;margin-bottom:20px}
			.pgs .summary .big{font-size:38px;font-weight:800;letter-spacing:-1px;margin-top:4px}
			.pgs .lbl{color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.6px}
			.pgs .who{display:flex;gap:10px;flex-wrap:wrap;margin-left:auto}
			.pgs .who a{display:flex;align-items:center;gap:10px;padding:10px 14px;border:1px solid var(--line);border-radius:14px;text-decoration:none;color:var(--ink);background:var(--soft)}
			.pgs .who b{font-size:16px}
			.pgs .av{width:38px;height:38px;border-radius:12px;background:#f3ece0;color:var(--red);display:flex;align-items:center;justify-content:center;font-weight:700;font-size:16px;flex:none}
			.pgs .sup{background:#fff;border:1px solid var(--line);border-radius:18px;margin-bottom:20px;overflow:hidden}
			.pgs .top{display:flex;align-items:center;gap:14px;padding:20px 22px;flex-wrap:wrap}
			.pgs .top .av{width:48px;height:48px;font-size:20px;border-radius:14px}
			.pgs .top h2{margin:0;font-size:19px;font-weight:700}
			.pgs .chip{display:inline-block;font-size:11px;font-weight:600;padding:3px 9px;border-radius:999px;background:var(--soft);color:var(--muted);margin:4px 4px 0 0}
			.pgs .due{margin-left:auto;text-align:right}
			.pgs .due b{display:block;font-size:30px;font-weight:800;color:var(--red);letter-spacing:-.5px}
			.pgs .due b.zero{color:var(--green)}
			.pgs .entry{background:var(--soft);border-top:1px solid var(--line);border-bottom:1px solid var(--line);padding:14px 22px}
			.pgs .seg{display:inline-flex;background:#fff;border:1px solid var(--line);border-radius:12px;padding:3px;margin-bottom:10px}
			.pgs .seg label{padding:7px 14px;border-radius:9px;font-weight:600;font-size:13px;cursor:pointer;color:var(--muted)}
			.pgs .seg input{display:none}
			.pgs .seg input:checked+span{color:#fff}
			.pgs .seg label:has(input:checked){background:var(--ink);color:#fff}
			.pgs .line{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
			.pgs input[type=date],.pgs input[type=text],.pgs input[type=number],.pgs select,.pgs textarea{height:38px;border:1px solid var(--line);border-radius:10px;padding:0 12px;background:#fff;font-size:13px;box-shadow:none;max-width:100%}
			.pgs textarea{height:auto;padding:10px 12px;width:100%}
			.pgs input:focus,.pgs select:focus,.pgs textarea:focus{border-color:var(--ink);box-shadow:0 0 0 2px rgba(28,28,26,.08);outline:0}
			.pgs .stock{display:flex;gap:8px;flex-wrap:wrap;padding:14px 22px 4px}
			.pgs .stock span{font-size:12px;padding:6px 10px;border-radius:10px;background:var(--soft)}
			.pgs .stock b{font-size:13px}
			.pgs table.t{width:100%;border-collapse:collapse;font-size:13px}
			.pgs table.t th{text-align:left;color:var(--muted);font-weight:600;font-size:12px;padding:10px 12px;border-bottom:1px solid var(--line)}
			.pgs table.t td{padding:11px 12px;border-bottom:1px solid #f4efe6;vertical-align:middle}
			.pgs table.t .r{text-align:right;white-space:nowrap}
			.pgs .tag{display:inline-block;font-size:11px;font-weight:700;padding:3px 8px;border-radius:999px;margin-right:6px}
			.pgs .plus{color:var(--red);font-weight:700}.pgs .minus{color:var(--green);font-weight:700}
			.pgs tr.more{display:none}.pgs .showall tr.more{display:table-row}
			.pgs .x{border:0;background:none;color:#c4bdb0;cursor:pointer;font-size:15px}.pgs .x:hover{color:var(--red)}
			.pgs .foot{display:flex;justify-content:space-between;align-items:center;padding:12px 22px 18px;gap:10px;flex-wrap:wrap}
			.pgs .books{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:6px;max-height:280px;overflow:auto;border:1px solid var(--line);border-radius:12px;padding:10px}
			.pgs .books label{display:flex;gap:8px;align-items:flex-start;padding:6px 8px;border-radius:8px;font-size:13px}
			.pgs .books small{color:var(--muted);display:block}
			.pgs .frow{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:12px}
			.pgs .frow label{display:flex;flex-direction:column;gap:5px;font-size:12px;font-weight:600;color:var(--muted)}
			@media (max-width:600px){.pgs .due{margin-left:0;text-align:left;width:100%}.pgs .who{margin-left:0}.pgs table.t .hide-sm{display:none}}
		</style>

		<div class="head">
			<div><h1><?php esc_html_e( 'Suppliers', 'product-glide' ); ?></h1><div class="sub"><?php esc_html_e( 'One running account per supplier: books in, returns, payments and what you owe now.', 'product-glide' ); ?></div></div>
			<a class="btn dark" href="<?php echo $url( array( 'open' => 'new' ) ); // phpcs:ignore ?>#pgs-form">+ <?php esc_html_e( 'Add supplier', 'product-glide' ); ?></a>
		</div>

		<?php if ( isset( $msgs[ $msg ] ) ) : ?><div class="note <?php echo esc_attr( $msgs[ $msg ][0] ); ?>"><?php echo esc_html( $msgs[ $msg ][1] ); ?></div><?php endif; ?>

		<?php if ( $all ) : ?>
		<div class="panel summary">
			<div><div class="lbl"><?php esc_html_e( 'You owe in total', 'product-glide' ); ?></div><div class="big" style="color:<?php echo $total > 0 ? 'var(--red)' : 'var(--green)'; ?>"><?php echo self::money( $total ); // phpcs:ignore ?></div></div>
			<div class="who">
			<?php foreach ( $ledgers as $sid => $L ) : ?>
				<a href="#sup-<?php echo esc_attr( $sid ); ?>"><span class="av"><?php echo esc_html( $initial( $L['supplier']['name'] ) ); ?></span><span><?php echo esc_html( $L['supplier']['name'] ); ?><br><b style="color:<?php echo $L['due'] > 0 ? 'var(--red)' : 'var(--green)'; ?>"><?php echo self::money( $L['due'] ); // phpcs:ignore ?></b></span></a>
			<?php endforeach; ?>
			</div>
		</div>
		<?php endif; ?>

		<?php foreach ( $ledgers as $sid => $L ) : $s = $L['supplier']; $books = self::product_ids( $sid ); ?>
		<div class="sup" id="sup-<?php echo esc_attr( $sid ); ?>">
			<div class="top">
				<div class="av"><?php echo esc_html( $initial( $s['name'] ) ); ?></div>
				<div>
					<h2><?php echo esc_html( $s['name'] ); ?></h2>
					<span class="chip"><?php echo 'received' === $L['basis'] ? esc_html__( 'You owe for books received', 'product-glide' ) : esc_html__( 'You owe for books sold', 'product-glide' ); ?></span>
					<span class="chip"><?php echo esc_html( sprintf( /* translators: date */ __( 'Since %s', 'product-glide' ), $day( $L['start'] ) ) ); ?></span>
					<?php if ( $s['phone'] ) : ?><span class="chip"><?php echo esc_html( $s['phone'] ); ?></span><?php endif; ?>
				</div>
				<div class="due"><b class="<?php echo $L['due'] > 0 ? '' : 'zero'; ?>"><?php echo self::money( $L['due'] ); // phpcs:ignore ?></b><span class="sub"><?php esc_html_e( 'you owe now', 'product-glide' ); ?></span></div>
			</div>

			<form class="entry" method="post" action="<?php echo $post; // phpcs:ignore ?>" data-entry>
				<?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="entry"><input type="hidden" name="id" value="<?php echo esc_attr( $sid ); ?>">
				<div class="seg">
					<label><input type="radio" name="kind" value="in" checked> <?php esc_html_e( 'Books in', 'product-glide' ); ?></label>
					<label><input type="radio" name="kind" value="return"> <?php esc_html_e( 'Return to supplier', 'product-glide' ); ?></label>
					<label><input type="radio" name="kind" value="payment"> <?php esc_html_e( 'Payment', 'product-glide' ); ?></label>
				</div>
				<div class="line">
					<select name="product" data-books style="min-width:220px;flex:2"><?php foreach ( $books as $bid ) : ?><option value="<?php echo esc_attr( $bid ); ?>"><?php echo esc_html( get_the_title( $bid ) ); ?></option><?php endforeach; ?></select>
					<input type="number" name="qty" placeholder="<?php esc_attr_e( 'Copies', 'product-glide' ); ?>" data-books style="width:100px">
					<input type="number" step="0.01" name="unit_cost" placeholder="<?php esc_attr_e( 'Price/copy (cost)', 'product-glide' ); ?>" data-books style="width:150px">
					<input type="number" step="0.01" name="amount" placeholder="<?php esc_attr_e( 'Amount paid', 'product-glide' ); ?>" data-pay style="width:160px;display:none">
					<input type="date" name="date" value="<?php echo esc_attr( $today ); ?>">
					<input type="text" name="note" placeholder="<?php esc_attr_e( 'Note (optional)', 'product-glide' ); ?>" style="flex:1;min-width:140px">
					<button class="btn dark"><?php esc_html_e( 'Add', 'product-glide' ); ?></button>
				</div>
			</form>

			<?php $st = array_filter( $L['stock'], function ( $b ) { return $b['in'] || $b['sold'] || $b['returned']; } ); if ( $st ) : ?>
			<div class="stock">
				<?php foreach ( $st as $b ) : ?>
					<span title="<?php echo esc_attr( sprintf( 'In %d · returned %d · sold %d', $b['in'], $b['returned'], $b['sold'] ) ); ?>"><?php echo esc_html( $b['name'] ); ?> — <b><?php echo esc_html( sprintf( /* translators: n */ __( '%d in hand', 'product-glide' ), $b['left'] ) ); ?></b> <span class="sub">(<?php echo esc_html( sprintf( '%d in, %d sold%s', $b['in'], $b['sold'], $b['returned'] ? ', ' . $b['returned'] . ' returned' : '' ) ); ?>)</span></span>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>

			<div style="padding:8px 10px 0" class="<?php echo $open === $sid ? 'showall' : ''; ?>" data-ledger>
			<?php if ( $L['lines'] ) : ?>
				<table class="t"><thead><tr><th><?php esc_html_e( 'Date', 'product-glide' ); ?></th><th><?php esc_html_e( 'Entry', 'product-glide' ); ?></th><th class="r hide-sm"><?php esc_html_e( 'Copies', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'Amount', 'product-glide' ); ?></th><th class="r"><?php esc_html_e( 'You owe', 'product-glide' ); ?></th><th></th></tr></thead><tbody>
				<?php foreach ( $L['lines'] as $i => $l ) : $t = $types[ $l['type'] ]; ?>
					<tr class="<?php echo $i >= 12 ? 'more' : ''; ?>">
						<td style="white-space:nowrap"><?php echo esc_html( $day( $l['date'] ) ); ?></td>
						<td><span class="tag" style="color:<?php echo esc_attr( $t[1] ); ?>;background:<?php echo esc_attr( $t[2] ); ?>"><?php echo esc_html( $t[0] ); ?></span><?php echo 'payment' === $l['type'] || 'opening' === $l['type'] ? '' : esc_html( $l['text'] ); ?><?php echo ! empty( $l['note'] ) ? ' <span class="sub">· ' . esc_html( $l['note'] ) . '</span>' : ''; ?><?php echo ! empty( $l['price'] ) ? ' <span class="sub">@ ' . self::money( $l['price'] ) . '</span>' : ''; // phpcs:ignore ?></td>
						<td class="r hide-sm"><?php echo $l['qty'] ? esc_html( ( 'in' === $l['type'] ? '+' : '−' ) . number_format_i18n( $l['qty'] ) ) : ''; ?></td>
						<td class="r"><?php if ( $l['amount'] ) : ?><span class="<?php echo $l['amount'] > 0 ? 'plus' : 'minus'; ?>"><?php echo esc_html( $l['amount'] > 0 ? '+' : '−' ); ?><?php echo self::money( abs( $l['amount'] ) ); // phpcs:ignore ?></span><?php else : ?><span class="sub">—</span><?php endif; ?></td>
						<td class="r"><b><?php echo self::money( $l['balance'] ); // phpcs:ignore ?></b></td>
						<td class="r"><?php if ( $l['id'] ) : ?><form method="post" action="<?php echo $post; // phpcs:ignore ?>" onsubmit="return confirm('Delete this entry?')"><?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="open" value="<?php echo esc_attr( $sid ); ?>"><input type="hidden" name="do" value="<?php echo 'payment' === $l['type'] ? 'delpay' : 'delrcv'; ?>"><input type="hidden" name="<?php echo 'payment' === $l['type'] ? 'pay' : 'rcv'; ?>" value="<?php echo esc_attr( $l['id'] ); ?>"><button class="x" title="<?php esc_attr_e( 'Delete', 'product-glide' ); ?>">✕</button></form><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php else : ?><p class="sub" style="padding:14px 12px"><?php esc_html_e( 'No entries yet. Add books in or a payment above.', 'product-glide' ); ?></p><?php endif; ?>
			</div>
			<div class="foot">
				<?php if ( count( $L['lines'] ) > 12 ) : ?><button type="button" class="btn" data-more><?php esc_html_e( 'Show all entries', 'product-glide' ); ?></button><?php else : ?><span></span><?php endif; ?>
				<a class="btn" href="<?php echo $url( array( 'edit' => $sid ) ); // phpcs:ignore ?>#pgs-form"><?php esc_html_e( 'Edit supplier & books', 'product-glide' ); ?></a>
			</div>
		</div>
		<?php endforeach; ?>

		<?php if ( $showform ) : ?>
		<div class="panel" id="pgs-form" style="max-width:760px">
			<h2 style="margin:0 0 16px;font-size:18px"><?php echo $cur['id'] ? esc_html__( 'Edit supplier', 'product-glide' ) : esc_html__( 'Add a supplier', 'product-glide' ); ?></h2>
			<form method="post" action="<?php echo $post; // phpcs:ignore ?>">
				<?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>">
				<div class="frow">
					<label style="flex:2;min-width:220px"><?php esc_html_e( 'Name', 'product-glide' ); ?><input type="text" name="name" value="<?php echo esc_attr( $cur['name'] ); ?>" required></label>
					<label style="flex:1;min-width:160px"><?php esc_html_e( 'Phone', 'product-glide' ); ?><input type="text" name="phone" value="<?php echo esc_attr( $cur['phone'] ); ?>"></label>
				</div>
				<div class="frow">
					<label style="flex:1;min-width:240px"><?php esc_html_e( 'You owe for', 'product-glide' ); ?><select name="basis"><option value="received" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'received' ); ?>><?php esc_html_e( 'Books received (books in − returns)', 'product-glide' ); ?></option><option value="sold" <?php selected( isset( $cur['basis'] ) ? $cur['basis'] : 'received', 'sold' ); ?>><?php esc_html_e( 'Books sold (delivered orders × cost price)', 'product-glide' ); ?></option></select></label>
					<label><?php esc_html_e( 'Account starts on', 'product-glide' ); ?><input type="date" name="start" value="<?php echo esc_attr( isset( $cur['start'] ) ? $cur['start'] : $today ); ?>"></label>
					<label><?php esc_html_e( 'Owed on that day', 'product-glide' ); ?><input type="number" step="0.01" name="opening" value="<?php echo esc_attr( isset( $cur['opening'] ) ? $cur['opening'] : 0 ); ?>" style="width:150px"></label>
				</div>
				<div class="frow"><label style="flex:1"><?php esc_html_e( 'Note', 'product-glide' ); ?><textarea name="note" rows="2"><?php echo esc_textarea( $cur['note'] ); ?></textarea></label></div>
				<div class="lbl" style="margin:8px 0"><?php esc_html_e( 'Books from this supplier', 'product-glide' ); ?></div>
				<div class="books">
				<?php foreach ( $products as $p ) : $other = self::of_product( $p->get_id() ); $is_combo = class_exists( 'PG_Combo' ) && PG_Combo::is_combo( $p ); ?>
					<label><input type="checkbox" name="products[]" value="<?php echo esc_attr( $p->get_id() ); ?>" <?php checked( in_array( $p->get_id(), $mine, true ) ); ?> <?php disabled( $is_combo ); ?>><span><?php echo esc_html( $p->get_name() ); ?><?php if ( $is_combo ) : ?><small><?php esc_html_e( 'Combo, counted by its books', 'product-glide' ); ?></small><?php elseif ( $other && $other !== $cur['id'] && isset( $all[ $other ] ) ) : ?><small><?php echo esc_html( sprintf( /* translators: s */ __( 'Now: %s', 'product-glide' ), $all[ $other ]['name'] ) ); ?></small><?php endif; ?></span></label>
				<?php endforeach; ?>
				</div>
				<div style="display:flex;gap:10px;margin-top:16px"><button class="btn dark"><?php esc_html_e( 'Save supplier', 'product-glide' ); ?></button><?php if ( $all ) : ?><a class="btn" href="<?php echo $url(); // phpcs:ignore ?>"><?php esc_html_e( 'Cancel', 'product-glide' ); ?></a><?php endif; ?></div>
			</form>
			<?php if ( $cur['id'] ) : ?><form method="post" action="<?php echo $post; // phpcs:ignore ?>" style="margin-top:14px" onsubmit="return confirm('Delete this supplier? Its books will have no supplier. Entries stay in the history.')"><?php echo $hidden; // phpcs:ignore ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?php echo esc_attr( $cur['id'] ); ?>"><button class="btn link"><?php esc_html_e( 'Delete supplier', 'product-glide' ); ?></button></form><?php endif; ?>
		</div>
		<?php endif; ?>
		<script>
		document.querySelectorAll('.pgs [data-entry]').forEach(function(f){
			function sync(){var pay=f.querySelector('input[name=kind]:checked').value==='payment';
				f.querySelectorAll('[data-books]').forEach(function(x){x.style.display=pay?'none':'';x.required=!pay&&x.name!=='unit_cost';});
				f.querySelectorAll('[data-pay]').forEach(function(x){x.style.display=pay?'':'none';x.required=pay;});}
			f.querySelectorAll('input[name=kind]').forEach(function(r){r.addEventListener('change',sync);});sync();
		});
		document.querySelectorAll('.pgs [data-more]').forEach(function(b){b.addEventListener('click',function(){var l=b.closest('.sup').querySelector('[data-ledger]');l.classList.toggle('showall');b.textContent=l.classList.contains('showall')?'Show fewer':'Show all entries';});});
		</script>
		</div>
		<?php
	}
}
