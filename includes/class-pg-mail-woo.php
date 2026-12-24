<?php
defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce customer emails in the Product Glide look: one light frame with the shop logo,
 * a colour per order status, short texts (Bangla or English), the items with pictures, the
 * delivery address and a help line. Adds a "sent to courier" email with the tracking link.
 *
 * Switched on in Product Glide → Email → Order emails. When it is off, WooCommerce's own
 * templates are used, except for the courier email, which always uses this look.
 */
class PG_Mail_Woo {

	/** Preview switch: null = follow the setting, true/false = force for this render. */
	public static $force = null;

	/** WooCommerce body templates this design replaces. */
	const BODIES = array(
		'emails/customer-processing-order.php' => 'customer_processing_order',
		'emails/customer-on-hold-order.php'    => 'customer_on_hold_order',
		'emails/customer-completed-order.php'  => 'customer_completed_order',
		'emails/customer-cancelled-order.php'  => 'customer_cancelled_order',
		'emails/customer-refunded-order.php'   => 'customer_refunded_order',
		'emails/customer-failed-order.php'     => 'customer_failed_order',
		'emails/customer-note.php'             => 'customer_note',
	);

	public static function init() {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'email_classes' ) );
		add_filter( 'woocommerce_email_actions', array( __CLASS__, 'email_actions' ) );
		add_filter( 'wc_get_template', array( __CLASS__, 'template' ), 20, 5 );
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'styles' ), 100, 2 );
		foreach ( self::ids() as $id ) {
			add_filter( 'woocommerce_email_subject_' . $id, array( __CLASS__, 'subject' ), 20, 3 );
			add_filter( 'woocommerce_email_heading_' . $id, array( __CLASS__, 'heading' ), 20, 3 );
		}
	}

	public static function ids() {
		return array_merge( array_values( self::BODIES ), array( 'pg_shipped' ) );
	}

	public static function active() {
		if ( null !== self::$force ) {
			return (bool) self::$force;
		}
		return ! empty( PG_Mail::get( 'wc_design' ) );
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce hooks                                                   */
	/* ------------------------------------------------------------------ */

	public static function email_classes( $emails ) {
		if ( ! class_exists( 'PG_Email_Shipped' ) && class_exists( 'WC_Email' ) ) {
			require_once PG_DIR . 'includes/class-pg-email-shipped.php';
		}
		if ( class_exists( 'PG_Email_Shipped' ) ) {
			$emails['PG_Email_Shipped'] = new PG_Email_Shipped();
		}
		return $emails;
	}

	public static function email_actions( $actions ) {
		$actions[] = 'woocommerce_order_status_courier_sent';
		return $actions;
	}

	private static function is_customer( $email ) {
		return is_object( $email ) && method_exists( $email, 'is_customer_email' ) && $email->is_customer_email();
	}

	public static function template( $template, $name, $args, $path = '', $default = '' ) {
		if ( ! self::active() || empty( $args['email'] ) || ! self::is_customer( $args['email'] ) ) {
			return $template;
		}
		if ( isset( self::BODIES[ $name ] ) ) {
			return PG_DIR . 'templates/emails/pg-order.php';
		}
		if ( 'emails/email-header.php' === $name ) {
			return PG_DIR . 'templates/emails/pg-header.php';
		}
		if ( 'emails/email-footer.php' === $name ) {
			return PG_DIR . 'templates/emails/pg-footer.php';
		}
		return $template;
	}

	public static function styles( $css, $email = null ) {
		if ( self::active() && self::is_customer( $email ) ) {
			return 'p{margin:0 0 14px;} a{color:' . self::brand() . ';} img{border:0;max-width:100%;}';
		}
		return $css;
	}

	public static function subject( $subject, $object, $email ) {
		return self::own_text( 'subject', $subject, $email );
	}

	public static function heading( $heading, $object, $email ) {
		return self::own_text( 'heading', $heading, $email );
	}

	/** Our text, unless the shop owner typed their own in WooCommerce → Settings → Emails. */
	private static function own_text( $key, $value, $email ) {
		if ( ! is_object( $email ) || ( 'pg_shipped' !== $email->id && ! self::active() ) ) {
			return $value;
		}
		// Read the saved setting itself: WooCommerce fills an empty one with its default.
		$raw = get_option( $email->get_option_key(), array() );
		if ( is_array( $raw ) && isset( $raw[ $key ] ) && '' !== trim( (string) $raw[ $key ] ) ) {
			return $value;
		}
		$t = self::texts( $email->id, $email );
		return isset( $t[ $key ] ) && '' !== $t[ $key ] ? $email->format_string( $t[ $key ] ) : $value;
	}

	/* ------------------------------------------------------------------ */
	/* Texts and colours                                                   */
	/* ------------------------------------------------------------------ */

	public static function brand() {
		return (string) get_option( 'woocommerce_email_base_color', '#B3261E' );
	}

	public static function lang() {
		return 'en' === PG_Mail::get( 'wc_lang' ) ? 'en' : 'bn';
	}

	/** Subject, heading, intro, colour and progress step for one email. */
	public static function texts( $id, $email = null ) {
		$partial = is_object( $email ) && ! empty( $email->partial_refund );
		$bn      = array(
			'customer_processing_order' => array( 'আপনার অর্ডার #{order_number} পেয়েছি', 'অর্ডারের জন্য ধন্যবাদ!', 'আপনার অর্ডারটি আমরা পেয়েছি। নিচে দেখুন আপনার অর্ডার এখন কোন ধাপে আছে।', '', 1 ),
			'customer_on_hold_order'    => array( 'আপনার অর্ডার #{order_number} পেয়েছি', 'অর্ডার পেয়েছি', 'আপনার অর্ডারটি আমরা পেয়েছি। কনফার্ম করার পর খুব শিগগিরই পাঠিয়ে দেব।', '', 1 ),
			'pg_shipped'                => array( 'আপনার অর্ডার #{order_number} কুরিয়ারে পাঠানো হয়েছে', 'আপনার পার্সেল রওনা হচ্ছে', 'আপনার অর্ডারটি কুরিয়ারে দেওয়া হয়েছে। ডেলিভারিম্যান কল করলে অনুগ্রহ করে ফোনটি রিসিভ করবেন।', '#1d4ed8', 2 ),
			'customer_completed_order'  => array( 'আপনার অর্ডার #{order_number} পৌঁছে গেছে', 'অর্ডার পৌঁছে গেছে', 'আপনার অর্ডারের ডেলিভারি সম্পন্ন হয়েছে। আমাদের ওপর ভরসা রাখার জন্য আন্তরিক ধন্যবাদ।', '#15803d', 3 ),
			'customer_cancelled_order'  => array( 'আপনার অর্ডার #{order_number} বাতিল হয়েছে', 'অর্ডার বাতিল হয়েছে', 'আপনার অর্ডারটি বাতিল করা হয়েছে। ভুল করে হয়ে থাকলে বা আবার অর্ডার করতে চাইলে এই মেইলের রিপ্লাই দিন।', '#6b7280', 0 ),
			'customer_refunded_order'   => array( 'আপনার অর্ডার #{order_number}-এর টাকা ফেরত দেওয়া হয়েছে', $partial ? 'কিছু টাকা ফেরত দেওয়া হয়েছে' : 'রিফান্ড সম্পন্ন হয়েছে', $partial ? 'আপনার অর্ডারের কিছু টাকা ফেরত দেওয়া হয়েছে। হিসাব নিচে দেওয়া হলো।' : 'আপনার অর্ডারের টাকা ফেরত দেওয়া হয়েছে। হিসাব নিচে দেওয়া হলো।', '#b45309', 0 ),
			'customer_failed_order'     => array( 'আপনার অর্ডার #{order_number} সম্পন্ন হয়নি', 'অর্ডারটি সম্পন্ন হয়নি', 'কোনো কারণে আপনার অর্ডারটি সম্পন্ন হয়নি। আবার অর্ডার করতে চাইলে বা সাহায্য লাগলে এই মেইলের রিপ্লাই দিন।', '#b45309', 0 ),
			'customer_note'             => array( 'আপনার অর্ডার #{order_number} নিয়ে একটি বার্তা', 'আপনার অর্ডার নিয়ে একটি বার্তা', 'আপনার অর্ডারে আমরা নিচের বার্তাটি যোগ করেছি:', '', 0 ),
		);
		$en      = array(
			'customer_processing_order' => array( 'We got your order #{order_number}', 'Thank you for your order!', 'We have received your order. We will pack it and hand it to the courier very soon.', '', 1 ),
			'customer_on_hold_order'    => array( 'We got your order #{order_number}', 'Order received', 'We have received your order. We will send it as soon as it is confirmed.', '', 1 ),
			'pg_shipped'                => array( 'Your order #{order_number} is with the courier', 'Your parcel is on its way', 'Your order has been handed to the courier. Please pick up when the delivery person calls.', '#1d4ed8', 2 ),
			'customer_completed_order'  => array( 'Your order #{order_number} has been delivered', 'Order delivered', 'Your order has been delivered. Thank you for shopping with us.', '#15803d', 3 ),
			'customer_cancelled_order'  => array( 'Your order #{order_number} was cancelled', 'Order cancelled', 'Your order has been cancelled. If this was a mistake or you want to order again, just reply to this email.', '#6b7280', 0 ),
			'customer_refunded_order'   => array( 'Refund for your order #{order_number}', $partial ? 'Part of your order was refunded' : 'Your refund is done', 'The refund details are below.', '#b45309', 0 ),
			'customer_failed_order'     => array( 'Your order #{order_number} did not go through', 'Your order did not go through', 'Something went wrong with your order. Reply to this email if you want to order again or need help.', '#b45309', 0 ),
			'customer_note'             => array( 'A message about your order #{order_number}', 'A message about your order', 'We added this note to your order:', '', 0 ),
		);
		$all = 'en' === self::lang() ? $en : $bn;
		$row = isset( $all[ $id ] ) ? $all[ $id ] : array( '', '', '', '', 0 );
		$t   = array(
			'subject' => $row[0],
			'heading' => $row[1],
			'intro'   => $row[2],
			'accent'  => $row[3] ? $row[3] : self::brand(),
			'step'    => (int) $row[4],
		);
		return apply_filters( 'pg_mail_woo_texts', $t, $id, $email );
	}

	public static function labels() {
		if ( 'en' === self::lang() ) {
			return array(
				'hi'       => 'Hi %s,',
				'hi_anon'  => 'Hello,',
				'order'    => 'Order #%s',
				'steps'    => array( 'Order received', 'With the courier', 'Delivered' ),
				'nums'     => array( '1', '2', '3' ),
				'now_label' => 'Now:',
				'now'      => array( 'We have your order and are packing it. We will tell you when it is with the courier.', 'Your parcel is with the courier. The delivery person will call you.', 'Your order has reached you.' ),
				'items'    => 'Your order',
				'subtotal' => 'Subtotal',
				'shipping' => 'Delivery charge',
				'discount' => 'Discount',
				'total'    => 'Total',
				'payment'  => 'Payment',
				'refund'   => 'Refunded',
				'address'  => 'Delivery address',
				'note'     => 'Your note',
				'courier'  => 'Courier',
				'tracking' => 'Tracking code',
				'cod'      => 'Pay on delivery',
				'track'    => 'Track your parcel',
				'help'     => 'Questions? Just reply to this email.',
				'help_wa'  => 'Questions? Message us on WhatsApp.',
				'help_btn' => 'Message us on WhatsApp',
			);
		}
		return array(
			'hi'       => 'প্রিয় %s,',
			'hi_anon'  => 'প্রিয় গ্রাহক,',
			'order'    => 'অর্ডার #%s',
			'steps'    => array( 'অর্ডার পেয়েছি', 'কুরিয়ারে দেওয়া হয়েছে', 'আপনার হাতে পৌঁছেছে' ),
			'nums'     => array( '১', '২', '৩' ),
			'now_label' => 'এখন:',
			'now'      => array( 'আমরা আপনার অর্ডার পেয়েছি এবং প্যাক করছি। কুরিয়ারে দেওয়ার পর আবার জানাব।', 'পার্সেল এখন কুরিয়ারের কাছে। ডেলিভারিম্যান কল করে আপনার কাছে পৌঁছে দেবেন।', 'অর্ডার আপনার হাতে পৌঁছে গেছে।' ),
			'items'    => 'আপনার অর্ডার',
			'subtotal' => 'সাবটোটাল',
			'shipping' => 'ডেলিভারি চার্জ',
			'discount' => 'ছাড়',
			'total'    => 'মোট',
			'payment'  => 'পেমেন্ট',
			'refund'   => 'ফেরত',
			'address'  => 'ডেলিভারির ঠিকানা',
			'note'     => 'আপনার নোট',
			'courier'  => 'কুরিয়ার',
			'tracking' => 'ট্র্যাকিং কোড',
			'cod'      => 'ডেলিভারির সময় পরিশোধ করবেন',
			'track'    => 'পার্সেল ট্র্যাক করুন',
			'help'     => 'কোনো প্রশ্ন থাকলে এই মেইলের রিপ্লাই দিন।',
			'help_wa'  => 'কোনো প্রশ্ন থাকলে হোয়াটসঅ্যাপে আমাদের লিখুন।',
			'help_btn' => 'হোয়াটসঅ্যাপে কথা বলুন',
		);
	}

	/** A light tint of a hex colour (for pills and boxes). */
	private static function tint( $hex, $mix = 0.88 ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#f6f1e7';
		}
		$out = '#';
		foreach ( str_split( $hex, 2 ) as $c ) {
			$out .= sprintf( '%02x', (int) round( hexdec( $c ) + ( 255 - hexdec( $c ) ) * $mix ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                           */
	/* ------------------------------------------------------------------ */

	/** Header for customer emails that keep WooCommerce's own body (account emails). */
	public static function header( $heading, $email ) {
		$parts = explode( '%%PG_BODY%%', PG_Mail::wrap( '%%PG_BODY%%', '', '', self::brand() ), 2 );
		echo $parts[0]; // phpcs:ignore -- built by PG_Mail::wrap.
		if ( $heading ) {
			echo '<h1 style="margin:0 0 14px;font-size:22px;line-height:1.4;font-weight:700;color:#1c1c1a;">' . esc_html( $heading ) . '</h1>';
		}
	}

	public static function footer() {
		$parts = explode( '%%PG_BODY%%', PG_Mail::wrap( '%%PG_BODY%%', '', '', self::brand() ), 2 );
		echo isset( $parts[1] ) ? $parts[1] : ''; // phpcs:ignore -- built by PG_Mail::wrap.
	}

	/** The whole email for an order event. $v = the variables WooCommerce passed to the template. */
	public static function order_email( array $v ) {
		$order = isset( $v['order'] ) ? $v['order'] : null;
		$email = isset( $v['email'] ) ? $v['email'] : null;
		if ( ! is_a( $order, 'WC_Order' ) || ! is_object( $email ) ) {
			return '';
		}
		$id      = $email->id;
		$t       = self::texts( $id, $email );
		$l       = self::labels();
		$accent  = $t['accent'];
		$heading = ! empty( $v['email_heading'] ) ? $v['email_heading'] : $email->format_string( $t['heading'] );
		$first   = PG_Mail::first_name( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
		$h       = '';

		$h .= '<div style="margin:0 0 14px;"><span style="display:inline-block;padding:5px 12px;border-radius:999px;background:' . esc_attr( self::tint( $accent ) ) . ';color:' . esc_attr( $accent ) . ';font-size:13px;font-weight:700;line-height:1.2;">' . esc_html( sprintf( $l['order'], $order->get_order_number() ) ) . '</span></div>';
		$h .= '<h1 style="margin:0 0 12px;font-size:24px;line-height:1.35;font-weight:700;color:#1c1c1a;">' . esc_html( $heading ) . '</h1>';
		$h .= '<p style="margin:0 0 6px;">' . esc_html( $first ? sprintf( $l['hi'], $first ) : $l['hi_anon'] ) . '</p>';
		$h .= '<p style="margin:0 0 20px;">' . esc_html( $t['intro'] ) . '</p>';

		if ( 'customer_note' === $id && ! empty( $v['customer_note'] ) ) {
			$h .= '<div style="margin:0 0 22px;padding:14px 16px;background:' . esc_attr( self::tint( $accent, 0.92 ) ) . ';border-left:4px solid ' . esc_attr( $accent ) . ';border-radius:10px;font-size:15px;line-height:1.7;">' . wp_kses_post( wpautop( wptexturize( $v['customer_note'] ) ) ) . '</div>';
		}
		if ( $t['step'] ) {
			$h .= self::steps( $t['step'], $accent, $l );
		}
		if ( 'pg_shipped' === $id ) {
			$h .= self::courier_box( $order, $accent, $l );
		}
		$h .= self::items( $order, $l, $accent );
		$h .= self::address( $order, $l );
		if ( 'customer_completed_order' === $id ) {
			$h .= self::cta( $accent );
		}
		// WooCommerce's stock "Thanks for using..." line is left out; text the shop typed itself is kept.
		$raw = get_option( $email->get_option_key(), array() );
		if ( ! empty( $v['additional_content'] ) && is_array( $raw ) && ! empty( $raw['additional_content'] ) ) {
			$h .= '<div style="margin:0 0 14px;font-size:15px;">' . wp_kses_post( wpautop( wptexturize( $v['additional_content'] ) ) ) . '</div>';
		}
		$h .= self::help( $l );
		return PG_Mail::wrap( $h, $t['intro'], '', $accent );
	}

	/** Progress: numbered circles joined by lines, labels under them, and a line on what happens now. */
	private static function steps( $step, $accent, $l ) {
		$names = $l['steps'];
		$nums  = $l['nums'];
		$tint  = self::tint( $accent, 0.85 );
		$row   = '';
		foreach ( $names as $i => $name ) {
			$n = $i + 1;
			if ( $n < $step ) {
				$c = '<div style="width:34px;height:34px;border-radius:50%;background:' . esc_attr( $accent ) . ';color:#ffffff;font-size:17px;font-weight:700;line-height:34px;text-align:center;">&#10003;</div>';
			} elseif ( $n === $step ) {
				$c = '<div style="width:34px;height:34px;border-radius:50%;background:' . esc_attr( $accent ) . ';color:#ffffff;font-size:16px;font-weight:700;line-height:34px;text-align:center;box-shadow:0 0 0 5px ' . esc_attr( $tint ) . ';">' . esc_html( $nums[ $i ] ) . '</div>';
			} else {
				$c = '<div style="width:30px;height:30px;border-radius:50%;background:#ffffff;border:2px solid #e3d9c6;color:#a49a88;font-size:15px;font-weight:700;line-height:30px;text-align:center;">' . esc_html( $nums[ $i ] ) . '</div>';
			}
			$row .= '<td width="40" align="center" valign="middle" style="padding:6px 0;">' . $c . '</td>';
			if ( $n < count( $names ) ) {
				$row .= '<td valign="middle" style="padding:0 6px;"><div style="height:4px;border-radius:4px;background:' . esc_attr( $n < $step ? $accent : '#ece3d3' ) . ';line-height:4px;font-size:0;">&nbsp;</div></td>';
			}
		}
		$aligns = array( 'left', 'center', 'right' );
		$labels = '';
		foreach ( $names as $i => $name ) {
			$on      = $i + 1 <= $step;
			$labels .= '<td width="33%" valign="top" style="padding:8px 0 0;text-align:' . $aligns[ min( $i, 2 ) ] . ';font-size:13px;line-height:1.35;font-weight:' . ( $i + 1 === $step ? '700' : '400' ) . ';color:' . ( $on ? '#1c1c1a' : '#a49a88' ) . ';">' . esc_html( $name ) . '</td>';
		}
		$h  = '<div style="margin:0 0 22px;padding:16px 16px 14px;background:#fbf8f2;border-radius:14px;">';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $row . '</tr></table>';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $labels . '</tr></table>';
		if ( ! empty( $l['now'][ $step - 1 ] ) ) {
			$h .= '<div style="margin-top:12px;padding-top:12px;border-top:1px solid #ece3d3;font-size:14px;line-height:1.6;color:#2b2b28;"><b style="color:' . esc_attr( $accent ) . ';">' . esc_html( $l['now_label'] ) . '</b> ' . esc_html( $l['now'][ $step - 1 ] ) . '</div>';
		}
		return $h . '</div>';
	}

	private static function courier_box( WC_Order $order, $accent, $l ) {
		$code     = (string) $order->get_meta( '_pg_sf_tracking' );
		$provider = (string) $order->get_meta( '_pg_courier' );
		if ( '' === $code ) {
			$code     = (string) $order->get_meta( '_pg_cb_cid' );
			$provider = $code ? 'carrybee' : $provider;
		}
		$names = array(
			'steadfast' => 'Steadfast',
			'carrybee'  => 'Carrybee',
		);
		$name  = isset( $names[ $provider ] ) ? $names[ $provider ] : ( $provider ? ucfirst( $provider ) : '' );
		$url   = class_exists( 'PG_Courier' ) ? PG_Courier::tracking_url( $provider, $code ) : '';
		$cod   = 'cod' === $order->get_payment_method() ? $order->get_total() : 0;
		$rows  = '';
		if ( $name ) {
			$rows .= '<tr><td style="padding:3px 0;color:#6b665c;font-size:14px;">' . esc_html( $l['courier'] ) . '</td><td style="padding:3px 0;text-align:right;font-size:14px;font-weight:700;">' . esc_html( $name ) . '</td></tr>';
		}
		if ( $code ) {
			$rows .= '<tr><td style="padding:3px 0;color:#6b665c;font-size:14px;">' . esc_html( $l['tracking'] ) . '</td><td style="padding:3px 0;text-align:right;font-size:14px;font-weight:700;">' . esc_html( $code ) . '</td></tr>';
		}
		if ( $cod > 0 ) {
			$rows .= '<tr><td style="padding:3px 0;color:#6b665c;font-size:14px;">' . esc_html( $l['cod'] ) . '</td><td style="padding:3px 0;text-align:right;font-size:14px;font-weight:700;">' . wp_kses_post( wc_price( $cod, array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			return '';
		}
		$h = '<div style="margin:0 0 22px;padding:14px 16px;background:' . esc_attr( self::tint( $accent, 0.92 ) ) . ';border-radius:12px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>';
		if ( $url ) {
			$h .= '<div style="margin-top:12px;text-align:center;"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:' . esc_attr( $accent ) . ';color:#ffffff;padding:11px 24px;border-radius:999px;text-decoration:none;font-weight:700;font-size:15px;">' . esc_html( $l['track'] ) . '</a></div>';
		}
		return $h . '</div>';
	}

	private static function items( WC_Order $order, $l, $accent ) {
		$rows = '';
		foreach ( $order->get_items() as $item ) {
			if ( ! apply_filters( 'woocommerce_order_item_visible', true, $item ) ) {
				continue;
			}
			$product = $item->get_product();
			$img     = $product && $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'medium' ) : '';
			$thumb   = $img ? '<img src="' . esc_url( $img ) . '" width="56" alt="" style="display:block;width:56px;max-width:56px;height:auto;border-radius:6px;border:0;">' : '<div style="width:56px;height:72px;border-radius:6px;background:#f3ece0;"></div>';
			$rows   .= '<tr><td width="68" style="padding:10px 0;vertical-align:middle;">' . $thumb . '</td><td style="padding:8px 8px;vertical-align:middle;font-size:15px;line-height:1.45;color:#1c1c1a;"><b>' . esc_html( $item->get_name() ) . '</b><br><span style="font-size:13px;color:#8a8478;">&times; ' . esc_html( $item->get_quantity() ) . '</span></td><td style="padding:8px 0;vertical-align:middle;text-align:right;font-size:15px;white-space:nowrap;">' . wp_kses_post( $order->get_formatted_line_subtotal( $item ) ) . '</td></tr>';
		}
		$tot = '';
		foreach ( $order->get_order_item_totals() as $key => $row ) {
			$label = rtrim( wp_strip_all_tags( $row['label'] ), ': ' );
			$bold  = false;
			if ( 'cart_subtotal' === $key ) {
				$label = $l['subtotal'];
			} elseif ( 'shipping' === $key ) {
				$label = $l['shipping'];
			} elseif ( 'discount' === $key ) {
				$label = $l['discount'];
			} elseif ( 'order_total' === $key ) {
				$label = $l['total'];
				$bold  = true;
			} elseif ( 'payment_method' === $key ) {
				$label = $l['payment'];
			} elseif ( 0 === strpos( $key, 'refund_' ) ) {
				$label = $l['refund'];
			}
			$val  = 'shipping' === $key ? wc_price( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), array( 'currency' => $order->get_currency() ) ) : $row['value'];
			$val  = 'shipping' === $key && (float) $order->get_shipping_total() <= 0 ? $row['value'] : $val;
			$tot .= '<tr><td style="padding:' . ( $bold ? '10px' : '4px' ) . ' 0 4px;font-size:' . ( $bold ? '17px' : '14px' ) . ';color:' . ( $bold ? '#1c1c1a' : '#6b665c' ) . ';' . ( $bold ? 'font-weight:700;border-top:1px solid #ece3d3;' : '' ) . '">' . esc_html( $label ) . '</td><td style="padding:' . ( $bold ? '10px' : '4px' ) . ' 0 4px;text-align:right;font-size:' . ( $bold ? '17px' : '14px' ) . ';' . ( $bold ? 'font-weight:700;color:' . esc_attr( $accent ) . ';border-top:1px solid #ece3d3;' : 'color:#2b2b28;' ) . '">' . wp_kses_post( $val ) . '</td></tr>';
		}
		$h  = '<div style="margin:0 0 8px;font-size:13px;font-weight:700;letter-spacing:.3px;color:#8a8478;">' . esc_html( $l['items'] ) . '</div>';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 6px;border-top:1px solid #ece3d3;border-bottom:1px solid #ece3d3;">' . $rows . '</table>';
		$h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;">' . $tot . '</table>';
		return $h;
	}

	private static function address( WC_Order $order, $l ) {
		$addr  = $order->get_formatted_shipping_address();
		$addr  = $addr ? $addr : $order->get_formatted_billing_address();
		$phone = $order->get_billing_phone();
		if ( ! $addr && ! $phone ) {
			return '';
		}
		$h  = '<div style="margin:0 0 22px;padding:14px 16px;background:#fbf8f2;border-radius:12px;font-size:14px;line-height:1.65;color:#2b2b28;">';
		$h .= '<div style="font-size:13px;font-weight:700;color:#8a8478;margin-bottom:4px;">' . esc_html( $l['address'] ) . '</div>';
		$h .= wp_kses_post( $addr );
		if ( $phone ) {
			$h .= '<br>' . esc_html( $phone );
		}
		$note = $order->get_customer_note();
		if ( $note ) {
			$h .= '<div style="margin-top:8px;"><b>' . esc_html( $l['note'] ) . ':</b> ' . esc_html( $note ) . '</div>';
		}
		return $h . '</div>';
	}

	/** Help line: a WhatsApp (or other) button when a help link is set, else "reply to this email". */
	private static function help( $l ) {
		$url = trim( (string) PG_Mail::get( 'wc_help_url' ) );
		if ( '' === $url ) {
			return '<p style="margin:18px 0 0;font-size:14px;color:#6b665c;">' . esc_html( $l['help'] ) . '</p>';
		}
		$h  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0 0;border-top:1px solid #ece3d3;"><tr><td style="padding:16px 0 0;font-size:14px;line-height:1.6;color:#6b665c;">' . esc_html( $l['help_wa'] ) . '</td>';
		$h .= '<td align="right" style="padding:16px 0 0 10px;white-space:nowrap;"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#1f9d55;color:#ffffff;padding:9px 16px;border-radius:999px;text-decoration:none;font-weight:700;font-size:14px;">' . esc_html( $l['help_btn'] ) . '</a></td></tr></table>';
		return $h;
	}

	/** Optional link after delivery (for example a WhatsApp channel), set in the Order emails tab. */
	private static function cta( $accent ) {
		$text = trim( (string) PG_Mail::get( 'wc_cta_text' ) );
		$url  = trim( (string) PG_Mail::get( 'wc_cta_url' ) );
		$btn  = trim( (string) PG_Mail::get( 'wc_cta_button' ) );
		if ( '' === $url || '' === $text ) {
			return '';
		}
		$h  = '<div style="margin:0 0 22px;padding:16px 18px;background:#fbf8f2;border-left:4px solid ' . esc_attr( $accent ) . ';border-radius:10px;font-size:15px;line-height:1.7;">' . esc_html( $text );
		$h .= '<div style="margin-top:12px;"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:' . esc_attr( $accent ) . ';color:#ffffff;padding:10px 22px;border-radius:999px;text-decoration:none;font-weight:700;font-size:15px;">' . esc_html( $btn ? $btn : $url ) . '</a></div></div>';
		return $h;
	}

	/* ------------------------------------------------------------------ */
	/* Previews                                                            */
	/* ------------------------------------------------------------------ */

	/** Customer emails shown in the Order emails tab: id => [class, what triggers it]. */
	public static function catalogue() {
		return array(
			'customer_processing_order' => array( 'WC_Email_Customer_Processing_Order', 'New order (Processing)' ),
			'customer_on_hold_order'    => array( 'WC_Email_Customer_On_Hold_Order', 'Order on hold' ),
			'pg_shipped'                => array( 'PG_Email_Shipped', 'Sent to courier (with tracking link)' ),
			'customer_completed_order'  => array( 'WC_Email_Customer_Completed_Order', 'Completed (delivered)' ),
			'customer_cancelled_order'  => array( 'WC_Email_Customer_Cancelled_Order', 'Cancelled' ),
			'customer_refunded_order'   => array( 'WC_Email_Customer_Refunded_Order', 'Refunded' ),
			'customer_failed_order'     => array( 'WC_Email_Customer_Failed_Order', 'Failed' ),
			'customer_note'             => array( 'WC_Email_Customer_Note', 'Note to customer' ),
		);
	}

	public static function email_by_id( $id ) {
		foreach ( WC()->mailer()->get_emails() as $e ) {
			if ( $e->id === $id ) {
				return $e;
			}
		}
		return null;
	}

	/** A made-up order for previews (never saved). */
	public static function sample_order() {
		$cls   = 'Automattic\\WooCommerce\\Internal\\Admin\\EmailPreview\\PreviewOrder';
		$order = class_exists( $cls ) ? new $cls() : new WC_Order();
		$ids   = wc_get_products(
			array(
				'limit'   => 1,
				'status'  => 'publish',
				'orderby' => 'popularity',
				'return'  => 'ids',
			)
		);
		$p     = $ids ? wc_get_product( $ids[0] ) : null;
		if ( $p ) {
			$item = new WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'       => $p->get_name(),
					'product_id' => $p->get_id(),
					'quantity'   => 1,
					'subtotal'   => (float) $p->get_price(),
					'total'      => (float) $p->get_price(),
				)
			);
			$order->add_item( $item );
		}
		$ship = new WC_Order_Item_Shipping();
		$ship->set_props(
			array(
				'method_title' => 'bn' === self::lang() ? 'ঢাকার ভেতরে' : 'Inside Dhaka',
				'method_id'    => 'flat_rate',
				'total'        => 60,
			)
		);
		$order->add_item( $ship );
		$order->set_shipping_total( 60 );
		$order->set_total( ( $p ? (float) $p->get_price() : 0 ) + 60 );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_payment_method( 'cod' );
		$order->set_payment_method_title( 'bn' === self::lang() ? 'ক্যাশ অন ডেলিভারি' : 'Cash on delivery' );
		$order->set_billing_first_name( 'bn' === self::lang() ? 'রাফি' : 'Rafi' );
		$order->set_billing_last_name( 'bn' === self::lang() ? 'আহমেদ' : 'Ahmed' );
		$order->set_billing_address_1( 'বাড়ি ১২, রোড ৫, মিরপুর ১০' );
		$order->set_billing_city( 'ঢাকা' );
		$order->set_billing_country( 'BD' );
		$order->set_billing_phone( '01700-000000' );
		$order->set_billing_email( 'customer@example.com' );
		$order->set_date_created( time() );
		$order->update_meta_data( '_pg_courier', 'steadfast' );
		$order->update_meta_data( '_pg_sf_tracking', 'SFR261224DEMO1' );
		return $order;
	}

	/**
	 * HTML of one customer email. $new: true = this design, false = WooCommerce's own.
	 * $order: a real order, or null for the made-up sample.
	 */
	public static function preview( $id, $new = true, $order = null ) {
		$email = self::email_by_id( $id );
		if ( ! $email ) {
			return array( 'subject' => '', 'html' => '' );
		}
		$order          = $order ? $order : self::sample_order();
		self::$force    = (bool) $new;
		$email->object  = $order;
		$email->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$email->placeholders['{order_number}'] = $order->get_order_number();
		if ( 'customer_note' === $id ) {
			$email->customer_note = 'bn' === self::lang() ? 'আপনার পার্সেলটি আজ সন্ধ্যার মধ্যে কুরিয়ারে দেওয়া হবে।' : 'Your parcel will be handed to the courier this evening.';
		}
		if ( 'customer_refunded_order' === $id ) {
			$email->partial_refund = false;
		}
		add_filter( 'woocommerce_is_email_preview', '__return_true' );
		$html = $email->style_inline( $email->get_content_html() );
		remove_filter( 'woocommerce_is_email_preview', '__return_true' );
		$subject     = $email->get_subject();
		self::$force = null;
		return array(
			'subject' => $subject,
			'html'    => $html,
		);
	}
}
