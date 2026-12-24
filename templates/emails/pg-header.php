<?php
/**
 * Product Glide email header (customer emails that keep WooCommerce's own body).
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

PG_Mail_Woo::header( isset( $email_heading ) ? $email_heading : '', isset( $email ) ? $email : null );
