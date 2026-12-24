<?php
/**
 * Product Glide "sent to courier" email, plain text.
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

$pg_t    = PG_Mail_Woo::texts( 'pg_shipped', $email );
$pg_code = (string) $order->get_meta( '_pg_sf_tracking' );
echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";
echo esc_html( $pg_t['intro'] ) . "\n\n";
echo esc_html( sprintf( PG_Mail_Woo::labels()['order'], $order->get_order_number() ) ) . "\n";
if ( $pg_code ) {
	echo esc_html( PG_Mail_Woo::labels()['tracking'] . ': ' . $pg_code ) . "\n";
	$pg_url = class_exists( 'PG_Courier' ) ? PG_Courier::tracking_url( (string) $order->get_meta( '_pg_courier' ), $pg_code ) : '';
	if ( $pg_url ) {
		echo esc_url_raw( $pg_url ) . "\n";
	}
}
echo "\n" . esc_html( wp_strip_all_tags( wc_price( $order->get_total() ) ) ) . "\n";
