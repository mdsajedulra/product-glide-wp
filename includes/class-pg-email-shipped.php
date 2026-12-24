<?php
defined( 'ABSPATH' ) || exit;

/**
 * Customer email sent when an order moves to the courier status ("courier_sent"),
 * with the courier, tracking code, cash to pay and a tracking button.
 * Off until switched on in WooCommerce → Settings → Emails or Product Glide → Email → Order emails.
 */
class PG_Email_Shipped extends WC_Email {

	public function __construct() {
		$this->id             = 'pg_shipped';
		$this->customer_email = true;
		$this->title          = __( 'Order sent to courier (Product Glide)', 'product-glide' );
		$this->description    = __( 'Sent to the customer when the order moves to the courier status, with the tracking code and link.', 'product-glide' );
		$this->template_base  = PG_DIR . 'templates/';
		$this->template_html  = 'emails/pg-shipped.php';
		$this->template_plain = 'emails/pg-shipped-plain.php';
		$this->placeholders   = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);
		add_action( 'woocommerce_order_status_courier_sent_notification', array( $this, 'trigger' ), 10, 2 );
		parent::__construct();
	}

	public function get_default_subject() {
		return PG_Mail_Woo::texts( 'pg_shipped' )['subject'];
	}

	public function get_default_heading() {
		return PG_Mail_Woo::texts( 'pg_shipped' )['heading'];
	}

	public function trigger( $order_id, $order = false ) {
		$this->setup_locale();
		if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( is_a( $order, 'WC_Order' ) ) {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();
		}
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array(
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array(
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	public function get_default_additional_content() {
		return '';
	}

	public function init_form_fields() {
		parent::init_form_fields();
		$this->form_fields['enabled']['default'] = 'no';
	}
}
