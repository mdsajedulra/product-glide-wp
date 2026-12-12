<?php
/**
 * Store tools for the shop front (Settings → Store). Everything is off or empty
 * until it is set, so the module changes nothing on a new site.
 *
 *  - Checkout: own labels / placeholders for name, phone and address, hide the
 *    "added to cart" notice on the checkout, hide any element by CSS selector,
 *    a short note above the order button.
 *  - Add-on at checkout ("order bump"): one product with a tick box above the
 *    order button, at its own price or an offer price.
 *  - Bundles: two or more products at one total price. A box on each product's
 *    page puts the whole set in the cart and opens the checkout; the price only
 *    applies while every product of the set is in the cart.
 *  - Returning-buyer discount: when the phone typed at checkout already has a
 *    completed order, a fixed discount is added. No message is sent to anyone.
 *  - Product page note style (warm or calm) for the Product page note.
 *
 * Settings live in their own option, `pg_store`.
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

class PG_Store {

	const OPT         = 'pg_store';
	const MAX_BUNDLES = 5;

	private static $cache = null;

	/* =========================================================
	 * Settings
	 * ======================================================= */

	public static function defaults() {
		$bundles = array();
		for ( $i = 0; $i < self::MAX_BUNDLES; $i++ ) {
			$bundles[] = array( 'enabled' => 0, 'title' => '', 'products' => array(), 'price' => '' );
		}
		return array(
			'label_name'      => '',
			'ph_name'         => '',
			'label_phone'     => '',
			'ph_phone'        => '',
			'label_address'   => '',
			'ph_address'      => '',
			'hide_atc_notice' => 0,
			'hide_selectors'  => '',
			'note_enabled'    => 0,
			'note_title'      => '',
			'note_body'       => '',
			'note_ship'       => '',
			'pp_note_style'   => 'warm',
			'bump_enabled'    => 0,
			'bump_product'    => 0,
			'bump_price'      => '',
			'bump_title'      => 'সাথে এটাও নিন',
			'bump_text'       => 'একই ডেলিভারিতে এটাও চলে আসবে, আলাদা ডেলিভারি চার্জ লাগবে না।',
			'bundles'         => $bundles,
			'ret_enabled'     => 0,
			'ret_amount'      => '',
			'ret_min'         => '',
			'ret_label'       => 'আগের ক্রেতা হিসেবে ছাড়',
			'ret_hint'        => '',
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$saved = (array) get_option( self::OPT, array() );
			$all   = wp_parse_args( $saved, self::defaults() );
			$def   = self::defaults();
			$rows  = array();
			for ( $i = 0; $i < self::MAX_BUNDLES; $i++ ) {
				$r          = isset( $all['bundles'][ $i ] ) && is_array( $all['bundles'][ $i ] ) ? $all['bundles'][ $i ] : array();
				$rows[ $i ] = wp_parse_args( $r, $def['bundles'][ $i ] );
				$rows[ $i ]['products'] = array_map( 'absint', (array) $rows[ $i ]['products'] );
			}
			$all['bundles'] = $rows;
			self::$cache    = $all;
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Bangla or Latin digits → a plain number string ('' when empty). */
	private static function num( $v ) {
		$v = strtr( trim( (string) $v ), array( '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9' ) );
		$v = preg_replace( '/[^0-9.]/', '', $v );
		return '' === $v ? '' : (string) (float) $v;
	}

	/** Called from Settings → Store → Save. */
	public static function save( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$out = self::defaults();
		foreach ( array( 'label_name', 'ph_name', 'label_phone', 'ph_phone', 'label_address', 'ph_address', 'note_title', 'bump_title', 'ret_label', 'ret_hint' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		}
		foreach ( array( 'note_body', 'note_ship', 'bump_text' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_textarea_field( $in[ $k ] ) : '';
		}
		foreach ( array( 'hide_atc_notice', 'note_enabled', 'bump_enabled', 'ret_enabled' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$sel = array();
		foreach ( preg_split( '/\R/u', isset( $in['hide_selectors'] ) ? (string) $in['hide_selectors'] : '' ) as $line ) {
			$line = trim( wp_strip_all_tags( $line ) );
			$line = str_replace( array( '{', '}', ';', '<', '>' ), '', $line ) === $line ? $line : '';
			if ( '' !== $line ) {
				$sel[] = $line;
			}
		}
		$out['hide_selectors'] = implode( "\n", $sel );
		$out['pp_note_style']  = isset( $in['pp_note_style'] ) && 'calm' === $in['pp_note_style'] ? 'calm' : 'warm';
		$out['bump_product']   = isset( $in['bump_product'] ) ? absint( $in['bump_product'] ) : 0;
		$out['bump_price']     = self::num( isset( $in['bump_price'] ) ? $in['bump_price'] : '' );
		$out['ret_amount']     = self::num( isset( $in['ret_amount'] ) ? $in['ret_amount'] : '' );
		$out['ret_min']        = self::num( isset( $in['ret_min'] ) ? $in['ret_min'] : '' );
		$rows                  = isset( $in['bundles'] ) ? (array) $in['bundles'] : array();
		for ( $i = 0; $i < self::MAX_BUNDLES; $i++ ) {
			$r                    = isset( $rows[ $i ] ) ? (array) $rows[ $i ] : array();
			$out['bundles'][ $i ] = array(
				'enabled'  => empty( $r['enabled'] ) ? 0 : 1,
				'title'    => sanitize_text_field( isset( $r['title'] ) ? $r['title'] : '' ),
				'products' => isset( $r['products'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) $r['products'] ) ) ) ) : array(),
				'price'    => self::num( isset( $r['price'] ) ? $r['price'] : '' ),
			);
		}
		update_option( self::OPT, $out, false );
		self::$cache = null;
		do_action( 'litespeed_purge_all' );
	}

	private static function product_options() {
		$list = array();
		foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => -1, 'type' => array( 'simple' ), 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$price                  = $p->get_price();
			$list[ $p->get_id() ] = $p->get_name() . ( '' !== $price ? ' (৳' . $price . ')' : '' );
		}
		return $list;
	}

	/** Settings → Store tab (inside the Product Glide settings form). */
	public static function render_settings() {
		$s     = self::all();
		$prods = self::product_options();
		$n     = self::OPT;
		$text  = function ( $k, $label, $ph = '' ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label for="pg-st-%1$s">%2$s</label><input type="text" id="pg-st-%1$s" name="%3$s[%1$s]" value="%4$s" placeholder="%5$s"></div>', esc_attr( $k ), esc_html( $label ), esc_attr( $n ), esc_attr( $s[ $k ] ), esc_attr( $ph ) );
		};
		$area  = function ( $k, $label, $ph = '' ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label for="pg-st-%1$s">%2$s</label><textarea id="pg-st-%1$s" name="%3$s[%1$s]" rows="3" placeholder="%5$s">%4$s</textarea></div>', esc_attr( $k ), esc_html( $label ), esc_attr( $n ), esc_textarea( $s[ $k ] ), esc_attr( $ph ) );
		};
		$check = function ( $k, $label ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label class="pg-check"><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label></div>', esc_attr( $n ), esc_attr( $k ), checked( ! empty( $s[ $k ] ), true, false ), esc_html( $label ) );
		};
		$pick  = function ( $name, $selected, $multiple ) use ( $prods ) {
			$selected = array_map( 'absint', (array) $selected );
			echo '<select name="' . esc_attr( $name ) . '"' . ( $multiple ? ' multiple size="7" style="min-height:150px"' : '' ) . '>';
			if ( ! $multiple ) {
				echo '<option value="0">' . esc_html__( '— choose a product —', 'product-glide' ) . '</option>';
			}
			foreach ( $prods as $id => $label ) {
				echo '<option value="' . esc_attr( $id ) . '" ' . selected( in_array( (int) $id, $selected, true ), true, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		};

		echo '<p class="pg-muted">' . esc_html__( 'Everything here is off or empty until you set it. After saving, the page cache is cleared so customers see the change.', 'product-glide' ) . '</p>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Add-on at checkout', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'A tick box above the order button. Ticking it adds the product to the order, unticking removes it. It is not shown when the product is already in the cart.', 'product-glide' ) . '</p>';
		$check( 'bump_enabled', __( 'Show the add-on at checkout', 'product-glide' ) );
		echo '<div class="pg-field"><label>' . esc_html__( 'Product', 'product-glide' ) . '</label>';
		$pick( $n . '[bump_product]', $s['bump_product'], false );
		echo '</div>';
		$text( 'bump_price', __( 'Offer price (BDT) — empty = the product\'s own price', 'product-glide' ) );
		$text( 'bump_title', __( 'Heading', 'product-glide' ) );
		$area( 'bump_text', __( 'Small text under the product name', 'product-glide' ) );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Bundles', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'Pick two or more products and one total price. Each product\'s page shows a box with the set; its button puts every product in the cart and opens the checkout. The bundle price applies only while the whole set is in the cart. Hold Ctrl (Cmd on a Mac) to pick more than one product. The box can also be placed anywhere with [pg_bundles] or [pg_bundles product="123"].', 'product-glide' ) . '</p>';
		foreach ( $s['bundles'] as $i => $b ) {
			echo '<div class="pg-field" style="border:1px solid #e5e7eb;border-radius:10px;padding:12px">';
			echo '<label class="pg-check"><input type="checkbox" name="' . esc_attr( $n ) . '[bundles][' . (int) $i . '][enabled]" value="1" ' . checked( ! empty( $b['enabled'] ), true, false ) . '> <b>' . esc_html( sprintf( /* translators: number */ __( 'Bundle %d', 'product-glide' ), $i + 1 ) ) . '</b> — ' . esc_html__( 'show on the site', 'product-glide' ) . '</label>';
			echo '<div class="pg-grid pg-grid-2" style="margin-top:8px">';
			echo '<div class="pg-field"><label>' . esc_html__( 'Name', 'product-glide' ) . '</label><input type="text" name="' . esc_attr( $n ) . '[bundles][' . (int) $i . '][title]" value="' . esc_attr( $b['title'] ) . '"></div>';
			echo '<div class="pg-field"><label>' . esc_html__( 'Bundle total price (BDT)', 'product-glide' ) . '</label><input type="text" name="' . esc_attr( $n ) . '[bundles][' . (int) $i . '][price]" value="' . esc_attr( $b['price'] ) . '"></div>';
			echo '</div><div class="pg-field"><label>' . esc_html__( 'Products', 'product-glide' ) . '</label>';
			$pick( $n . '[bundles][' . $i . '][products][]', $b['products'], true );
			echo '</div></div>';
		}

		echo '<h3 class="pg-set-h">' . esc_html__( 'Returning-buyer discount', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'When the mobile number typed at checkout already has a completed order on this site, this discount is added to the order by itself. Nothing is sent to anyone.', 'product-glide' ) . '</p>';
		$check( 'ret_enabled', __( 'Give the discount', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-2">';
		$text( 'ret_amount', __( 'Discount (BDT)', 'product-glide' ) );
		$text( 'ret_min', __( 'Only for orders of at least (BDT, products only) — empty = every order', 'product-glide' ) );
		echo '</div>';
		$text( 'ret_label', __( 'Discount line name in the order', 'product-glide' ) );
		$text( 'ret_hint', __( 'Small hint under the phone field (empty = hidden)', 'product-glide' ) );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Checkout fields', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'Empty = keep what the checkout shows now.', 'product-glide' ) . '</p>';
		echo '<div class="pg-grid pg-grid-2">';
		$text( 'label_name', __( 'Name: label', 'product-glide' ) );
		$text( 'ph_name', __( 'Name: placeholder', 'product-glide' ) );
		$text( 'label_phone', __( 'Phone: label', 'product-glide' ) );
		$text( 'ph_phone', __( 'Phone: placeholder', 'product-glide' ) );
		$text( 'label_address', __( 'Address: label', 'product-glide' ) );
		$text( 'ph_address', __( 'Address: placeholder', 'product-glide' ) );
		echo '</div>';
		$check( 'hide_atc_notice', __( 'Hide the "added to your cart" notice on the checkout page', 'product-glide' ) );
		$area( 'hide_selectors', __( 'Hide these elements on the checkout (one CSS selector per line)', 'product-glide' ), '.some-block' );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Note above the order button', 'product-glide' ) . '</h3>';
		$check( 'note_enabled', __( 'Show the note', 'product-glide' ) );
		$text( 'note_title', __( 'Bold first line', 'product-glide' ) );
		$area( 'note_body', __( 'Text', 'product-glide' ) );
		$area( 'note_ship', __( 'Delivery line (shown under a thin line, empty = hidden)', 'product-glide' ) );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Product page note look', 'product-glide' ) . '</h3>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Style of the "Important note" box (Incomplete & Checkout → Product page)', 'product-glide' ) . '</label><select name="' . esc_attr( $n ) . '[pp_note_style]">';
		foreach ( array( 'warm' => __( 'Warm (yellow)', 'product-glide' ), 'calm' => __( 'Calm (grey)', 'product-glide' ) ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $s['pp_note_style'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';
	}

	/* =========================================================
	 * Front end
	 * ======================================================= */

	public static function init() {
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'fields' ), 99999 );
		add_filter( 'wc_add_to_cart_message_html', array( __CLASS__, 'atc_notice' ), 99 );
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'before_submit' ), 5 );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'update_review' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'line_meta' ), 10, 3 );
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'returning_fee' ) );
		add_action( 'woocommerce_after_add_to_cart_form', array( __CLASS__, 'bundle_after_form' ), 5 );
		add_shortcode( 'pg_bundles', array( __CLASS__, 'bundle_shortcode' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'bundle_link' ), 30 );
		add_action( 'wp_head', array( __CLASS__, 'css' ), 99 );
		add_action( 'wp_footer', array( __CLASS__, 'js' ), 50 );
	}

	private static function bn( $n ) {
		return strtr( (string) $n, array( '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯' ) );
	}

	private static function money( $n ) {
		return '৳' . self::bn( number_format( (float) $n, 0, '.', ',' ) );
	}

	private static function base_price( $pid, $variation_id = 0 ) {
		$p = wc_get_product( $variation_id ? $variation_id : $pid );
		return $p ? (float) $p->get_price() : 0.0;
	}

	private static function is_checkout_page() {
		return ( function_exists( 'is_checkout' ) && is_checkout() ) || is_singular( 'cartflows_step' );
	}

	/** True for a request to the checkout address (also before the query runs, e.g. ?add-to-cart=). */
	private static function is_checkout_request() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore
		$path = (string) wp_parse_url( wc_get_checkout_url(), PHP_URL_PATH );
		return $path && '/' !== $path && 0 === strpos( trailingslashit( $uri ), trailingslashit( $path ) );
	}

	public static function fields( $fields ) {
		$s   = self::all();
		$map = array(
			'billing_first_name' => array( 'label_name', 'ph_name' ),
			'billing_phone'      => array( 'label_phone', 'ph_phone' ),
			'billing_address_1'  => array( 'label_address', 'ph_address' ),
		);
		foreach ( $map as $key => $k ) {
			if ( ! isset( $fields['billing'][ $key ] ) ) {
				continue;
			}
			if ( '' !== $s[ $k[0] ] ) {
				$fields['billing'][ $key ]['label'] = $s[ $k[0] ];
			}
			if ( '' !== $s[ $k[1] ] ) {
				$fields['billing'][ $key ]['placeholder'] = $s[ $k[1] ];
			}
		}
		if ( ! empty( $s['ret_enabled'] ) && '' !== $s['ret_hint'] && isset( $fields['billing']['billing_phone'] ) ) {
			$fields['billing']['billing_phone']['description'] = $s['ret_hint'];
		}
		return $fields;
	}

	public static function atc_notice( $msg ) {
		return self::get( 'hide_atc_notice' ) && self::is_checkout_request() ? '' : $msg;
	}

	/* ---------- Add-on at checkout ---------- */

	private static function bump_product() {
		$s = self::all();
		if ( empty( $s['bump_enabled'] ) || empty( $s['bump_product'] ) ) {
			return null;
		}
		$p = wc_get_product( $s['bump_product'] );
		if ( ! $p || 'publish' !== $p->get_status() || ! $p->is_purchasable() || ! $p->is_in_stock() ) {
			return null;
		}
		return $p;
	}

	private static function bump_price( WC_Product $p ) {
		$v = self::get( 'bump_price' );
		return '' !== $v ? (float) $v : (float) $p->get_price();
	}

	private static function in_cart( $pid, $skip_bump = false ) {
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
			if ( (int) $item['product_id'] === (int) $pid && ! ( $skip_bump && ! empty( $item['pg_bump'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function bump_key() {
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $key => $item ) {
			if ( ! empty( $item['pg_bump'] ) ) {
				return $key;
			}
		}
		return '';
	}

	public static function before_submit() {
		$s = self::all();
		$p = self::bump_product();
		if ( $p && ! self::in_cart( $p->get_id(), true ) ) {
			$price = self::bump_price( $p );
			$reg   = (float) $p->get_price();
			echo '<div class="pg-bump"><input type="hidden" name="pg_bump_shown" value="1">';
			echo '<label class="pg-bump-row"><input type="checkbox" id="pg_bump" name="pg_bump" value="1" ' . checked( '' !== self::bump_key(), true, false ) . '>';
			echo $p->get_image( 'thumbnail', array( 'class' => 'pg-bump-img' ) ); // phpcs:ignore
			echo '<span class="pg-bump-txt"><b>' . esc_html( $s['bump_title'] ) . '</b><span>' . esc_html( $p->get_name() ) . '</span><span class="pg-bump-price">';
			if ( $price < $reg ) {
				echo '<del>' . esc_html( self::money( $reg ) ) . '</del> ';
			}
			echo esc_html( self::money( $price ) ) . '</span>';
			if ( '' !== $s['bump_text'] ) {
				echo '<span class="pg-bump-sub">' . esc_html( $s['bump_text'] ) . '</span>';
			}
			echo '</span></label></div>';
		}
		if ( ! empty( $s['note_enabled'] ) && ( '' !== $s['note_title'] || '' !== $s['note_body'] ) ) {
			echo '<div class="pg-co-note">';
			if ( '' !== $s['note_title'] ) {
				echo '<b>' . esc_html( $s['note_title'] ) . '</b>';
			}
			echo esc_html( $s['note_body'] );
			if ( '' !== $s['note_ship'] ) {
				echo '<span class="pg-co-ship">' . esc_html( $s['note_ship'] ) . '</span>';
			}
			echo '</div>';
		}
	}

	/** The checkout's own refresh request carries the tick box and the phone. */
	public static function update_review( $post_data ) {
		$data = array();
		parse_str( (string) $post_data, $data );
		if ( isset( $data['billing_phone'] ) && WC()->session ) {
			WC()->session->set( 'pg_store_phone', (string) PG_Helpers::bd_phone( $data['billing_phone'] ) );
		}
		if ( empty( $data['pg_bump_shown'] ) ) {
			return;
		}
		$p   = self::bump_product();
		$key = self::bump_key();
		if ( ! empty( $data['pg_bump'] ) && $p ) {
			if ( '' === $key && ! self::in_cart( $p->get_id(), true ) ) {
				WC()->cart->add_to_cart( $p->get_id(), 1, 0, array(), array( 'pg_bump' => 1 ) );
			}
		} elseif ( '' !== $key ) {
			WC()->cart->remove_cart_item( $key );
		}
	}

	/* ---------- Bundles ---------- */

	public static function active_bundles() {
		$out = array();
		foreach ( self::get( 'bundles' ) as $i => $b ) {
			if ( empty( $b['enabled'] ) || count( $b['products'] ) < 2 || '' === $b['price'] || (float) $b['price'] <= 0 ) {
				continue;
			}
			foreach ( $b['products'] as $pid ) {
				$p = wc_get_product( $pid );
				if ( ! $p || 'publish' !== $p->get_status() || ! $p->is_purchasable() || ! $p->is_in_stock() ) {
					continue 2;
				}
			}
			$out[ $i ] = $b;
		}
		return $out;
	}

	private static function bundle_regular( $b ) {
		$sum = 0.0;
		foreach ( $b['products'] as $pid ) {
			$sum += self::base_price( $pid );
		}
		return $sum;
	}

	public static function bundle_box( $product_id ) {
		$html = '';
		foreach ( self::active_bundles() as $i => $b ) {
			if ( ! in_array( (int) $product_id, $b['products'], true ) ) {
				continue;
			}
			$reg   = self::bundle_regular( $b );
			$price = (float) $b['price'];
			$names = array();
			foreach ( $b['products'] as $pid ) {
				$names[] = esc_html( get_the_title( $pid ) );
			}
			$html .= '<div class="pg-bundle"><b class="pg-bundle-t">' . esc_html( '' !== $b['title'] ? $b['title'] : 'একসাথে নিন' ) . '</b>';
			$html .= '<span class="pg-bundle-i">' . implode( ' + ', $names ) . '</span><span class="pg-bundle-p">';
			if ( $price < $reg ) {
				$html .= '<del>' . esc_html( self::money( $reg ) ) . '</del> ';
			}
			$html .= '<strong>' . esc_html( self::money( $price ) ) . '</strong>';
			if ( $price < $reg ) {
				$html .= ' <em>' . esc_html( self::money( $reg - $price ) ) . ' কম</em>';
			}
			$html .= '</span><a class="pg-bundle-b" rel="nofollow" href="' . esc_url( add_query_arg( 'pg_bundle', $i + 1, home_url( '/' ) ) ) . '">এই সেটটা অর্ডার করুন</a></div>';
		}
		return $html;
	}

	public static function bundle_shortcode( $atts ) {
		$a = shortcode_atts( array( 'product' => 0 ), $atts, 'pg_bundles' );
		return self::bundle_box( $a['product'] ? absint( $a['product'] ) : get_the_ID() );
	}

	public static function bundle_after_form() {
		global $product;
		if ( $product instanceof WC_Product ) {
			echo self::bundle_box( $product->get_id() ); // phpcs:ignore
		}
	}

	/** The bundle button: every product of the set into the cart, then the checkout. */
	public static function bundle_link() {
		if ( empty( $_GET['pg_bundle'] ) || is_admin() || ! function_exists( 'WC' ) || ! WC()->cart ) { // phpcs:ignore
			return;
		}
		$i   = absint( $_GET['pg_bundle'] ) - 1; // phpcs:ignore
		$all = self::active_bundles();
		if ( ! isset( $all[ $i ] ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		foreach ( $all[ $i ]['products'] as $pid ) {
			if ( ! self::in_cart( $pid, true ) ) {
				WC()->cart->add_to_cart( $pid, 1 );
			}
		}
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/* ---------- Prices in the cart ---------- */

	public static function prices( $cart ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! $cart || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}
		$bump    = self::bump_product();
		$bundles = self::active_bundles();
		$items   = $cart->get_cart();
		$touched = false;
		foreach ( $items as $item ) {
			if ( ! empty( $item['pg_bump'] ) || ! empty( $item['pg_bundle_name'] ) ) {
				$touched = true;
			}
		}
		if ( ! $bump && ! $bundles && ! $touched ) {
			return;
		}

		// Start every line we may change from the product's own price, so repeated runs agree.
		foreach ( $items as $key => $item ) {
			if ( ! empty( $item['pg_bump'] ) || ! empty( $item['pg_bundle_name'] ) || $bundles ) {
				$item['data']->set_price( self::base_price( $item['product_id'], isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0 ) );
				unset( $cart->cart_contents[ $key ]['pg_bundle_name'] );
			}
		}
		foreach ( $items as $item ) {
			if ( ! empty( $item['pg_bump'] ) && $bump && (int) $item['product_id'] === $bump->get_id() ) {
				$item['data']->set_price( self::bump_price( $bump ) );
			}
		}

		$used = array();
		$dec  = wc_get_price_decimals();
		foreach ( $bundles as $b ) {
			$lines = array();
			foreach ( $b['products'] as $pid ) {
				foreach ( $items as $key => $item ) {
					if ( ! isset( $used[ $key ] ) && empty( $item['pg_bump'] ) && (int) $item['product_id'] === (int) $pid ) {
						$lines[] = $key;
						break;
					}
				}
			}
			$reg = self::bundle_regular( $b );
			if ( count( $lines ) !== count( $b['products'] ) || $reg <= 0 ) {
				continue;
			}
			$target = (float) $b['price'];
			$left   = $target;
			$last   = count( $lines ) - 1;
			foreach ( $lines as $n => $key ) {
				$pid  = $items[ $key ]['product_id'];
				$unit = $n === $last ? round( $left, $dec ) : round( $target * self::base_price( $pid ) / $reg, $dec );
				$left -= $unit;
				$items[ $key ]['data']->set_price( max( 0, $unit ) );
				$cart->cart_contents[ $key ]['pg_bundle_name'] = '' !== $b['title'] ? $b['title'] : 'বান্ডেল';
				$used[ $key ] = true;
			}
		}
	}

	public static function item_data( $data, $item ) {
		if ( ! empty( $item['pg_bump'] ) ) {
			$data[] = array( 'key' => 'অফার', 'value' => 'চেকআউটে সাথে নেওয়া' );
		} elseif ( ! empty( $item['pg_bundle_name'] ) ) {
			$data[] = array( 'key' => 'বান্ডেল', 'value' => $item['pg_bundle_name'] );
		}
		return $data;
	}

	public static function line_meta( $line, $key, $values ) {
		if ( ! empty( $values['pg_bump'] ) ) {
			$line->add_meta_data( 'অফার', 'চেকআউটে সাথে নেওয়া', true );
		} elseif ( ! empty( $values['pg_bundle_name'] ) ) {
			$line->add_meta_data( 'বান্ডেল', $values['pg_bundle_name'], true );
		}
	}

	/* ---------- Returning-buyer discount ---------- */

	public static function is_past_buyer( $phone ) {
		$phone = (string) PG_Helpers::bd_phone( $phone );
		if ( ! preg_match( '/^01[3-9]\d{8}$/', $phone ) ) {
			return false;
		}
		$tkey = 'pg_pb_' . md5( $phone );
		$hit  = get_transient( $tkey );
		if ( false !== $hit ) {
			return 'y' === $hit;
		}
		$key   = PG_Helpers::phone_key( $phone );
		$found = false;
		$map   = PG_Helpers::orders_by_phone_keys( array( $key ) );
		foreach ( isset( $map[ $key ] ) ? $map[ $key ] : array() as $o ) {
			if ( 'completed' === $o['status'] ) {
				$found = true;
				break;
			}
		}
		set_transient( $tkey, $found ? 'y' : 'n', $found ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		return $found;
	}

	public static function returning_fee( $cart ) {
		$s = self::all();
		if ( empty( $s['ret_enabled'] ) || '' === $s['ret_amount'] || (float) $s['ret_amount'] <= 0 ) {
			return;
		}
		$phone = isset( $_POST['billing_phone'] ) ? wp_unslash( $_POST['billing_phone'] ) : ( WC()->session ? WC()->session->get( 'pg_store_phone', '' ) : '' ); // phpcs:ignore
		if ( ! self::is_past_buyer( $phone ) ) {
			return;
		}
		$sub = (float) $cart->get_subtotal();
		if ( '' !== $s['ret_min'] && $sub < (float) $s['ret_min'] ) {
			return;
		}
		$cart->add_fee( '' !== $s['ret_label'] ? $s['ret_label'] : 'আগের ক্রেতার ছাড়', -min( (float) $s['ret_amount'], $sub ), false );
	}

	/* ---------- Styles and script ---------- */

	public static function css() {
		$s        = self::all();
		$checkout = self::is_checkout_page();
		$product  = function_exists( 'is_product' ) && is_product();
		$css      = '';
		if ( $checkout ) {
			$sel = array_filter( array_map( 'trim', preg_split( '/\R/u', (string) $s['hide_selectors'] ) ) );
			if ( $sel ) {
				$css .= implode( ',', $sel ) . '{display:none!important}';
			}
			if ( ! empty( $s['note_enabled'] ) ) {
				$css .= '.pg-co-note{background:#fff8e6;border:1px solid #f3d38a;border-radius:10px;padding:10px 12px;margin:0 0 12px;font-size:13.5px;line-height:1.55;color:#5b4a1e}.pg-co-note b{display:block;color:#3d2f0a;font-size:14px;margin-bottom:2px}.pg-co-ship{display:block;margin-top:6px;padding-top:6px;border-top:1px dashed #f3d38a}';
			}
			if ( ! empty( $s['bump_enabled'] ) ) {
				$css .= '.pg-bump{border:2px dashed #16a34a;background:#f0fdf4;border-radius:10px;padding:10px 12px;margin:0 0 12px}.pg-bump-row{display:flex;gap:10px;align-items:flex-start;cursor:pointer;margin:0}.pg-bump-row input{margin-top:4px;width:20px;height:20px;flex:0 0 auto}.pg-bump-img{width:54px!important;height:auto!important;border-radius:6px;flex:0 0 auto}.pg-bump-txt{display:flex;flex-direction:column;font-size:13.5px;line-height:1.5;color:#14532d}.pg-bump-txt b{font-size:14.5px}.pg-bump-price{font-weight:700}.pg-bump-price del{color:#6b7280;margin-right:4px}.pg-bump-sub{color:#3f6212;font-size:12.5px}';
			}
		}
		if ( $product ) {
			if ( 'calm' === $s['pp_note_style'] ) {
				$css .= '.pgl-warn{background:#f8fafc!important;border:1px solid #e5e7eb!important;border-left:4px solid #cbd5e1!important;color:#374151!important;box-shadow:none!important}.pgl-warn .t{color:#111827!important}.pgl-warn p{font-size:14px!important}';
			}
			if ( self::active_bundles() ) {
				$css .= '.pg-bundle{display:flex;flex-direction:column;gap:4px;border:2px solid #16a34a;background:#f0fdf4;border-radius:12px;padding:12px 14px;margin:14px 0;color:#14532d}.pg-bundle-t{font-size:16px}.pg-bundle-i{font-size:14px;color:#1f2937}.pg-bundle-p del{color:#6b7280}.pg-bundle-p strong{font-size:18px}.pg-bundle-p em{font-style:normal;background:#dcfce7;border-radius:6px;padding:1px 6px;font-size:13px}.pg-bundle-b{display:block;text-align:center;background:#16a34a;color:#fff!important;border-radius:8px;padding:10px;font-weight:700;text-decoration:none;margin-top:6px}';
			}
		}
		if ( $css ) {
			echo '<style id="pg-store">' . $css . '</style>' . "\n"; // phpcs:ignore
		}
	}

	public static function js() {
		if ( ! self::is_checkout_page() ) {
			return;
		}
		$ret  = ! empty( self::get( 'ret_enabled' ) );
		$bump = (bool) self::bump_product();
		if ( ! $ret && ! $bump ) {
			return;
		}
		?>
		<script>
		jQuery(function ($) {
			$(document.body).on('change', '#pg_bump', function () { $(document.body).trigger('update_checkout'); });
			<?php if ( $ret ) : ?>
			var last = '';
			$(document.body).on('change blur', '#billing_phone', function () {
				var v = ($(this).val() || '').replace(/\D/g, '');
				if (v.length >= 11 && v !== last) { last = v; $(document.body).trigger('update_checkout'); }
			});
			<?php endif; ?>
		});
		</script>
		<?php
	}
}
