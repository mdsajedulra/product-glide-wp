<?php
defined( 'ABSPATH' ) || exit;

/**
 * Combo products whose stock is their components' stock.
 *
 * A combo is any product with a list of components (other products and how many of each go
 * into one combo), set in the product editor's "Combo" tab. The combo keeps no stock of its own:
 * - selling it takes (combo qty × component qty) from each component;
 * - cancelling, deleting the line or a restocking refund puts them back;
 * - its stock status follows the components (out of stock when one runs out and allows no backorders).
 *
 * Per order line we remember what was taken, so a later change of the combo's recipe never
 * changes what an old order gives back:
 *   _pg_combo_spec      component id => qty per combo (copied when stock is first taken)
 *   _pg_combo_reduced   component id => units taken out now
 *   _pg_combo_restocked combos already put back by refunds
 * A line that WooCommerce reduced itself before the product became a combo (it has _reduced_stock)
 * is left to WooCommerce, so old orders never take or give component stock twice.
 */
class PG_Combo {

	const META  = '_pg_combo';
	const INDEX = 'pg_combo_index';

	/** Stops the status sync from calling itself. */
	private static $syncing = false;

	public static function init() {
		// Product editor.
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_action( 'deleted_post', array( __CLASS__, 'rebuild_index' ) );
		add_action( 'trashed_post', array( __CLASS__, 'rebuild_index' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'rebuild_index' ) );

		// Combo status follows its components.
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_component_change' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_component_change' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_component_status' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_component_status' ), 10, 3 );

		// Orders.
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'reduce_order' ) );
		add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'restore_order' ) );
		add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( __CLASS__, 'adjust_item' ), 10, 3 );
		add_action( 'woocommerce_refund_created', array( __CLASS__, 'refund' ), 10, 2 );

		// Cart: do not sell more combos than the components allow (when they allow no backorders).
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ) );
	}

	/* Recipe ------------------------------------------------------------- */

	/**
	 * Components of a product: array( component id => qty per combo ), empty when it is not a combo.
	 *
	 * @param int|WC_Product $product Product or id.
	 */
	public static function components( $product ) {
		$id = is_object( $product ) ? $product->get_id() : absint( $product );
		if ( ! $id ) {
			return array();
		}
		$raw = get_post_meta( $id, self::META, true );
		$out = array();
		foreach ( (array) $raw as $cid => $qty ) {
			$cid = absint( $cid );
			$qty = wc_stock_amount( $qty );
			if ( $cid && $cid !== $id && $qty > 0 ) {
				$out[ $cid ] = $qty;
			}
		}
		return $out;
	}

	public static function is_combo( $product ) {
		return (bool) self::components( $product );
	}

	/** How many combos the components allow now; null when no component tracks stock. */
	public static function available( $product ) {
		$min = null;
		foreach ( self::components( $product ) as $cid => $qty ) {
			$c = wc_get_product( $cid );
			if ( ! $c ) {
				return 0;
			}
			if ( ! $c->managing_stock() ) {
				if ( ! $c->is_in_stock() ) {
					return 0;
				}
				continue;
			}
			$n   = (int) floor( max( 0, (float) $c->get_stock_quantity() ) / $qty );
			$min = null === $min ? $n : min( $min, $n );
		}
		return $min;
	}

	/** instock | onbackorder | outofstock, from the components. */
	public static function status_for( $product ) {
		return self::status_for_list( self::components( $product ) );
	}

	/** Component id => array of combo ids that use it. */
	public static function index() {
		$i = get_option( self::INDEX, null );
		if ( ! is_array( $i ) ) {
			$i = self::rebuild_index();
		}
		return $i;
	}

	public static function rebuild_index( $post_id = 0 ) {
		if ( $post_id && ! in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			return self::index();
		}
		global $wpdb;
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status NOT IN ('trash','auto-draft')", self::META ) );
		$index = array();
		foreach ( $rows as $combo_id ) {
			foreach ( array_keys( self::components( (int) $combo_id ) ) as $cid ) {
				$index[ $cid ][] = (int) $combo_id;
			}
		}
		update_option( self::INDEX, $index, true );
		return $index;
	}

	/** Bring a combo's stored stock status in line with its components. */
	public static function sync( $combo_id ) {
		$p = wc_get_product( $combo_id );
		if ( ! $p || ! self::is_combo( $p ) ) {
			return;
		}
		$status = self::status_for( $p );
		if ( $p->get_stock_status() !== $status || $p->managing_stock() ) {
			$was           = self::$syncing;
			self::$syncing = true;
			$p->set_manage_stock( false );
			$p->set_stock_status( $status );
			$p->save();
			self::$syncing = $was;
		}
	}

	public static function on_component_change( $product ) {
		if ( self::$syncing || ! $product ) {
			return;
		}
		$index = self::index();
		$id    = $product->get_id();
		if ( empty( $index[ $id ] ) ) {
			return;
		}
		foreach ( $index[ $id ] as $combo_id ) {
			self::sync( $combo_id );
		}
	}

	public static function on_component_status( $id, $status = '', $product = null ) {
		if ( self::$syncing ) {
			return;
		}
		self::on_component_change( $product ? $product : wc_get_product( $id ) );
	}

	/* Product editor ----------------------------------------------------- */

	public static function tab( $tabs ) {
		$tabs['pg_combo'] = array(
			'label'    => __( 'Combo', 'product-glide' ),
			'target'   => 'pg_combo_data',
			'class'    => array( 'show_if_simple' ),
			'priority' => 25,
		);
		return $tabs;
	}

	public static function panel() {
		global $post;
		$id    = $post ? (int) $post->ID : 0;
		$comps = self::components( $id );
		echo '<div id="pg_combo_data" class="panel woocommerce_options_panel hidden"><div class="options_group" style="padding:12px">';
		echo '<p style="margin:0 0 8px">' . esc_html__( 'Make this product a combo: pick the products that go into one combo and how many of each. The combo then keeps no stock of its own. Each sale takes the books from these products, a cancelled order puts them back, and the combo shows out of stock when one of them runs out.', 'product-glide' ) . '</p>';
		echo '<p class="description" style="margin:0 0 10px">' . esc_html__( 'Leave the list empty for a normal product. Old orders keep what they already took.', 'product-glide' ) . '</p>';
		wp_nonce_field( 'pg_combo_save', 'pg_combo_nonce' );
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>' . esc_html__( 'Product', 'product-glide' ) . '</th><th style="width:90px">' . esc_html__( 'Qty in one combo', 'product-glide' ) . '</th><th style="width:40px"></th></tr></thead><tbody id="pg-combo-rows">';
		$rows = $comps ? $comps : array( 0 => 1 );
		foreach ( $rows as $cid => $qty ) {
			self::row( $id, $cid, $qty );
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="pg-combo-add">' . esc_html__( '+ Add product', 'product-glide' ) . '</button></p>';
		echo '<script type="text/html" id="tmpl-pg-combo-row">';
		self::row( $id, 0, 1 );
		echo '</script>';
		if ( $comps ) {
			$p     = wc_get_product( $id );
			$avail = $p ? self::available( $p ) : null;
			$parts = array();
			foreach ( $comps as $cid => $qty ) {
				$c       = wc_get_product( $cid );
				$parts[] = ( $c ? $c->get_name() : '#' . $cid ) . ': ' . ( $c && $c->managing_stock() ? (int) $c->get_stock_quantity() : '—' );
			}
			echo '<p><strong>' . esc_html__( 'Combos available from stock now:', 'product-glide' ) . '</strong> ' . esc_html( null === $avail ? '—' : (string) $avail ) . '<br><span class="description">' . esc_html( implode( ' · ', $parts ) ) . '</span></p>';
		}
		echo '</div></div>';
		?>
		<script>
		jQuery(function ($) {
			var $rows = $('#pg-combo-rows');
			$('#pg-combo-add').on('click', function () {
				$rows.append($('#tmpl-pg-combo-row').html());
				$(document.body).trigger('wc-enhanced-select-init');
			});
			$rows.on('click', '.pg-combo-del', function () {
				var $tr = $(this).closest('tr');
				if ($rows.find('tr').length > 1) { $tr.remove(); } else { $tr.find('select').val(null).trigger('change'); }
			});
		});
		</script>
		<?php
	}

	private static function row( $self_id, $cid, $qty ) {
		$label = '';
		if ( $cid ) {
			$c     = wc_get_product( $cid );
			$label = $c ? wp_strip_all_tags( $c->get_formatted_name() ) : '#' . $cid;
		}
		echo '<tr><td><select class="wc-product-search" style="width:100%" name="pg_combo_id[]" data-placeholder="' . esc_attr__( 'Search for a product…', 'product-glide' ) . '" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-exclude="' . esc_attr( (string) $self_id ) . '">';
		if ( $cid ) {
			echo '<option value="' . esc_attr( (string) $cid ) . '" selected="selected">' . esc_html( $label ) . '</option>';
		}
		echo '</select></td><td><input type="number" min="1" step="1" name="pg_combo_qty[]" value="' . esc_attr( (string) $qty ) . '" style="width:70px"></td><td><button type="button" class="button-link pg-combo-del" aria-label="' . esc_attr__( 'Remove', 'product-glide' ) . '">✕</button></td></tr>';
	}

	public static function save( $product ) {
		if ( ! isset( $_POST['pg_combo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pg_combo_nonce'] ) ), 'pg_combo_save' ) ) {
			return;
		}
		$ids  = isset( $_POST['pg_combo_id'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['pg_combo_id'] ) ) : array();
		$qtys = isset( $_POST['pg_combo_qty'] ) ? (array) wp_unslash( $_POST['pg_combo_qty'] ) : array();
		$list = array();
		foreach ( $ids as $i => $cid ) {
			$qty = isset( $qtys[ $i ] ) ? wc_stock_amount( $qtys[ $i ] ) : 1;
			if ( $cid && $cid !== $product->get_id() && $qty > 0 && wc_get_product( $cid ) && ! self::is_combo( $cid ) ) {
				$list[ $cid ] = ( isset( $list[ $cid ] ) ? $list[ $cid ] : 0 ) + $qty;
			}
		}
		self::set_components( $product, $list );
	}

	/**
	 * Save a combo recipe on a product object (not yet saved) and keep the index current.
	 * Combos inside combos are not allowed.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $list    component id => qty; empty = not a combo.
	 */
	public static function set_components( WC_Product $product, array $list ) {
		$was = self::is_combo( $product );
		if ( $list ) {
			$product->update_meta_data( self::META, $list );
			$product->set_manage_stock( false );
			$product->set_stock_status( self::status_for_list( $list ) );
		} else {
			$product->delete_meta_data( self::META );
		}
		if ( $was || $list ) {
			add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'after_save' ) );
		}
	}

	public static function after_save( $product ) {
		remove_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'after_save' ) );
		self::rebuild_index();
	}

	private static function status_for_list( array $list ) {
		$status = 'instock';
		foreach ( $list as $cid => $qty ) {
			$c = wc_get_product( $cid );
			if ( ! $c ) {
				return 'outofstock';
			}
			if ( ! $c->managing_stock() ) {
				if ( 'outofstock' === $c->get_stock_status() ) {
					return 'outofstock';
				}
				if ( 'onbackorder' === $c->get_stock_status() ) {
					$status = 'onbackorder';
				}
				continue;
			}
			if ( (float) $c->get_stock_quantity() >= $qty ) {
				continue;
			}
			if ( $c->backorders_allowed() ) {
				$status = 'onbackorder';
				continue;
			}
			return 'outofstock';
		}
		return $status;
	}

	/* Orders ------------------------------------------------------------- */

	/** Line of an order that sells a combo (and is not an old line WooCommerce already reduced). */
	private static function combo_line( $item ) {
		if ( ! $item || ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return false;
		}
		if ( $item->get_meta( '_pg_combo_spec', true ) ) {
			return true;
		}
		if ( '' !== (string) $item->get_meta( '_reduced_stock', true ) ) {
			return false; // reduced by WooCommerce before the product became a combo
		}
		$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
		return self::is_combo( $pid );
	}

	/**
	 * Move the components of one line to $combos combos (taking or giving back the difference).
	 *
	 * @return string[] Order-note parts like "Book (10→8)".
	 */
	private static function set_line( WC_Order_Item_Product $item, $combos ) {
		$spec = $item->get_meta( '_pg_combo_spec', true );
		if ( ! is_array( $spec ) || ! $spec ) {
			$pid  = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$spec = self::components( $pid );
			if ( ! $spec ) {
				return array();
			}
			$item->update_meta_data( '_pg_combo_spec', $spec );
		}
		$reduced = (array) $item->get_meta( '_pg_combo_reduced', true );
		$notes   = array();
		foreach ( $spec as $cid => $per ) {
			$want = max( 0, wc_stock_amount( $combos ) ) * wc_stock_amount( $per );
			$have = isset( $reduced[ $cid ] ) ? wc_stock_amount( $reduced[ $cid ] ) : 0;
			$diff = $want - $have;
			if ( ! $diff ) {
				continue;
			}
			$c = wc_get_product( $cid );
			if ( ! $c || ! $c->managing_stock() ) {
				$reduced[ $cid ] = $want; // nothing to count, but remember the line is settled
				continue;
			}
			$new = wc_update_product_stock( $c, abs( $diff ), $diff > 0 ? 'decrease' : 'increase' );
			if ( is_wp_error( $new ) ) {
				continue;
			}
			$reduced[ $cid ] = $want;
			$notes[]         = $c->get_name() . ' (' . ( $new + $diff ) . '&rarr;' . $new . ')';
		}
		$reduced = array_filter( $reduced );
		if ( $reduced ) {
			$item->update_meta_data( '_pg_combo_reduced', $reduced );
		} else {
			$item->delete_meta_data( '_pg_combo_reduced' );
		}
		$item->save();
		return $notes;
	}

	private static function note( WC_Order $order, $title, array $parts ) {
		if ( $parts ) {
			$order->add_order_note( $title . ' ' . implode( ', ', $parts ) );
		}
	}

	/** WooCommerce just took stock for the order: take the combos' components too. */
	public static function reduce_order( $order ) {
		$order = is_a( $order, 'WC_Order' ) ? $order : wc_get_order( $order );
		if ( ! $order ) {
			return;
		}
		$parts = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! self::combo_line( $item ) || $item->get_meta( '_pg_combo_reduced', true ) ) {
				continue;
			}
			$qty   = apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );
			$qty  -= (int) $item->get_meta( '_pg_combo_restocked', true );
			$parts = array_merge( $parts, self::set_line( $item, $qty ) );
		}
		self::note( $order, __( 'Combo stock reduced:', 'product-glide' ), $parts );
	}

	/** Cancelled / pending / failed: put the combos' components back. */
	public static function restore_order( $order ) {
		$order = is_a( $order, 'WC_Order' ) ? $order : wc_get_order( $order );
		if ( ! $order ) {
			return;
		}
		$parts = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! self::combo_line( $item ) || ! $item->get_meta( '_pg_combo_reduced', true ) ) {
				continue;
			}
			$parts = array_merge( $parts, self::set_line( $item, 0 ) );
		}
		self::note( $order, __( 'Combo stock restored:', 'product-glide' ), $parts );
	}

	/**
	 * Order editor changed or removed a combo line (WooCommerce screen or Product Glide editor).
	 * Mirrors wc_maybe_adjust_line_item_product_stock for the components and stops WooCommerce's own.
	 */
	public static function adjust_item( $prevent, $item, $item_quantity = -1 ) {
		if ( $prevent || ! $item || ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return $prevent;
		}
		if ( ! self::combo_line( $item ) ) {
			// An old line WooCommerce reduced before the product became a combo is left as it is.
			$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			return self::is_combo( $pid ) ? true : $prevent;
		}
		$qty    = wc_stock_amount( $item_quantity >= 0 ? $item_quantity : $item->get_quantity() );
		$combos = 0 === $qty ? 0 : $qty - (int) $item->get_meta( '_pg_combo_restocked', true );
		$parts  = self::set_line( $item, $combos );
		if ( $qty > 0 && $item->get_order_id() ) {
			$store = WC_Data_Store::load( 'order' );
			if ( ! $store->get_stock_reduced( $item->get_order_id() ) ) {
				$store->set_stock_reduced( $item->get_order_id(), true );
			}
		}
		$order = $item->get_order();
		if ( $order ) {
			self::note( $order, __( 'Combo stock adjusted:', 'product-glide' ), $parts );
		}
		return true;
	}

	/** Refund that restocks items: give back the components of the refunded combos. */
	public static function refund( $refund_id, $args ) {
		if ( empty( $args['restock_items'] ) || empty( $args['line_items'] ) || empty( $args['order_id'] ) ) {
			return;
		}
		$order = wc_get_order( $args['order_id'] );
		if ( ! $order ) {
			return;
		}
		$parts = array();
		foreach ( (array) $args['line_items'] as $item_id => $line ) {
			$item = $order->get_item( $item_id );
			$qty  = isset( $line['qty'] ) ? wc_stock_amount( $line['qty'] ) : 0;
			if ( ! $qty || ! self::combo_line( $item ) || ! $item->get_meta( '_pg_combo_reduced', true ) ) {
				continue;
			}
			$done = (int) $item->get_meta( '_pg_combo_restocked', true ) + $qty;
			$item->update_meta_data( '_pg_combo_restocked', $done );
			$parts = array_merge( $parts, self::set_line( $item, max( 0, $item->get_quantity() - $done ) ) );
		}
		self::note( $order, __( 'Combo stock returned by refund:', 'product-glide' ), $parts );
	}

	/* Cart --------------------------------------------------------------- */

	public static function check_cart() {
		if ( ! WC()->cart ) {
			return;
		}
		$need  = array();
		$names = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$p   = isset( $line['data'] ) ? $line['data'] : null;
			$qty = isset( $line['quantity'] ) ? (int) $line['quantity'] : 0;
			if ( ! $p || ! $qty ) {
				continue;
			}
			$comps = self::components( $p );
			if ( $comps ) {
				foreach ( $comps as $cid => $per ) {
					$need[ $cid ]  = ( isset( $need[ $cid ] ) ? $need[ $cid ] : 0 ) + $per * $qty;
					$names[ $cid ] = $p->get_name();
				}
			}
		}
		if ( ! $need ) {
			return;
		}
		// Plain lines of the same products share the stock.
		foreach ( WC()->cart->get_cart() as $line ) {
			$p = isset( $line['data'] ) ? $line['data'] : null;
			if ( $p && isset( $need[ $p->get_id() ] ) && ! self::is_combo( $p ) ) {
				$need[ $p->get_id() ] += (int) $line['quantity'];
			}
		}
		foreach ( $need as $cid => $units ) {
			$c = wc_get_product( $cid );
			if ( ! $c || ! $c->managing_stock() || $c->backorders_allowed() ) {
				continue;
			}
			if ( (float) $c->get_stock_quantity() < $units ) {
				/* translators: 1: combo name */
				wc_add_notice( sprintf( __( 'Sorry, "%s" is not available in that quantity right now.', 'product-glide' ), $names[ $cid ] ), 'error' );
				return;
			}
		}
	}
}
