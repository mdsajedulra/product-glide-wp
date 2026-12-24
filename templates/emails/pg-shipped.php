<?php
/**
 * Product Glide order email (replaces WooCommerce's customer order body templates).
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

echo PG_Mail_Woo::order_email( get_defined_vars() ); // phpcs:ignore -- escaped inside.
