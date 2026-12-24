<?php
defined( 'ABSPATH' ) || exit;

/**
 * Product Glide → Email: overview report, campaigns, contacts and settings.
 */
class PG_Mail_Admin {

	const SLUG = 'pg-mail';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		foreach ( array( 'save', 'import', 'campaign_save', 'campaign_action', 'contact', 'preview', 'export', 'woo_save', 'woo_preview' ) as $a ) {
			add_action( 'admin_post_pg_mail_' . $a, array( __CLASS__, 'h_' . $a ) );
		}
		add_action( 'wp_ajax_pg_mail_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_pg_mail_camp_test', array( __CLASS__, 'ajax_camp_test' ) );
	}

	public static function menu() {
		add_submenu_page( 'product-glide', __( 'Email', 'product-glide' ), __( 'Email', 'product-glide' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function url( $tab = 'overview', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'product-glide' ) );
		}
		check_admin_referer( $nonce );
	}

	private static function back( $tab, $args = array() ) {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Handlers                                                            */
	/* ------------------------------------------------------------------ */

	public static function h_save() {
		self::guard( 'pg_mail_save' );
		PG_Mail::save( wp_unslash( $_POST ) ); // phpcs:ignore -- sanitized per field in save().
		delete_transient( 'pg_mail_dns_' . md5( (string) substr( strrchr( PG_Mail::from_email(), '@' ), 1 ) ) );
		self::back( 'settings', array( 'msg' => 'saved' ) );
	}

	public static function h_woo_save() {
		self::guard( 'pg_mail_woo_save' );
		$in = wp_unslash( $_POST ); // phpcs:ignore -- sanitized in save_woo() and below.
		PG_Mail::save_woo( $in );
		$on = isset( $in['on'] ) ? array_map( 'sanitize_key', (array) $in['on'] ) : array();
		foreach ( array_keys( PG_Mail_Woo::catalogue() ) as $id ) {
			$e = PG_Mail_Woo::email_by_id( $id );
			if ( $e ) {
				$e->update_option( 'enabled', in_array( $id, $on, true ) ? 'yes' : 'no' );
			}
		}
		self::back( 'orders', array( 'msg' => 'saved' ) );
	}

	public static function h_woo_preview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'product-glide' ) );
		}
		check_admin_referer( 'pg_mail_woo_preview' );
		$id    = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : 'customer_processing_order';
		$new   = ! empty( $_GET['new'] );
		$oid   = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$order = $oid ? wc_get_order( $oid ) : null;
		$p     = PG_Mail_Woo::preview( $id, $new, $order ? $order : null );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		$bar  = '<div style="font:14px/1.5 -apple-system,Segoe UI,Arial,sans-serif;background:#1c1c1a;color:#fff;padding:10px 14px;">';
		$bar .= '<b>' . esc_html( $new ? __( 'New design', 'product-glide' ) : __( 'Current (WooCommerce)', 'product-glide' ) ) . '</b> &middot; ' . esc_html__( 'Subject', 'product-glide' ) . ': ' . esc_html( $p['subject'] );
		$bar .= ' &middot; <a style="color:#fbd38d" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'pg_mail_woo_preview', 'id' => $id, 'new' => $new ? 0 : 1, 'order' => $oid ), admin_url( 'admin-post.php' ) ), 'pg_mail_woo_preview' ) ) . '">' . esc_html( $new ? __( 'See current', 'product-glide' ) : __( 'See new', 'product-glide' ) ) . '</a></div>';
		echo $bar . $p['html']; // phpcs:ignore -- email HTML built by WooCommerce / Product Glide.
		exit;
	}

	public static function h_import() {
		self::guard( 'pg_mail_import' );
		PG_Mail::import_from_orders();
		self::back( 'contacts', array( 'msg' => 'imported' ) );
	}

	public static function h_campaign_save() {
		self::guard( 'pg_mail_campaign_save' );
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$in  = array(
			'title'     => isset( $_POST['title'] ) ? wp_unslash( $_POST['title'] ) : '', // phpcs:ignore
			'subject'   => isset( $_POST['subject'] ) ? wp_unslash( $_POST['subject'] ) : '', // phpcs:ignore
			'preheader' => isset( $_POST['preheader'] ) ? wp_unslash( $_POST['preheader'] ) : '', // phpcs:ignore
			'body'      => isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '', // phpcs:ignore
			'audience'  => isset( $_POST['audience'] ) ? sanitize_key( $_POST['audience'] ) : 'customers',
			'style'     => isset( $_POST['style'] ) ? sanitize_key( $_POST['style'] ) : 'designed',
		);
		$id = PG_Mail::save_campaign( $in, $id );
		self::back( 'campaigns', array( 'edit' => $id, 'msg' => $id ? 'csaved' : 'locked' ) );
	}

	public static function h_campaign_action() {
		self::guard( 'pg_mail_campaign_action' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$msg = 'done';
		switch ( $do ) {
			case 'start':
				$n   = PG_Mail::start_campaign( $id );
				$msg = $n ? 'started' : 'notstarted';
				// No sending inside this page load: a slow mail server could hang it. The
				// background job (every 5 minutes) sends the batches.
				break;
			case 'pause':
				PG_Mail::set_campaign_status( $id, 'paused' );
				break;
			case 'resume':
				PG_Mail::set_campaign_status( $id, 'sending' );
				break;
			case 'delete':
				PG_Mail::delete_campaign( $id );
				self::back( 'campaigns', array( 'msg' => 'deleted' ) );
				break;
		}
		self::back( 'campaigns', array( 'view' => $id, 'msg' => $msg ) );
	}

	public static function h_contact() {
		self::guard( 'pg_mail_contact' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$st = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '';
		if ( 'delete' === $st ) {
			global $wpdb;
			$wpdb->delete( PG_Install::table( 'mail_contacts' ), array( 'id' => $id ) );
		} else {
			PG_Mail::set_status( $id, $st );
		}
		$keep = array();
		foreach ( array( 'q', 'st', 'p' ) as $k ) {
			if ( isset( $_POST[ 'r_' . $k ] ) && '' !== $_POST[ 'r_' . $k ] ) {
				$keep[ $k ] = sanitize_text_field( wp_unslash( $_POST[ 'r_' . $k ] ) );
			}
		}
		self::back( 'contacts', $keep );
	}

	public static function h_preview() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed', 'product-glide' ) );
		}
		check_admin_referer( 'pg_mail_preview' );
		$c = PG_Mail::campaign( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 );
		if ( ! $c ) {
			wp_die( 'Not found' );
		}
		$row  = PG_Mail::sample_contact( '', isset( $_GET['contact'] ) ? absint( $_GET['contact'] ) : 0 );
		$demo = (object) array( 'name' => $row ? $row->name : __( 'Customer Name', 'product-glide' ), 'token' => 'preview', 'email' => $row ? $row->email : '' );
		$html = PG_Mail::render_campaign( $c, $demo, 0 );
		$next = wp_nonce_url( add_query_arg( array( 'action' => 'pg_mail_preview', 'id' => $c->id ), admin_url( 'admin-post.php' ) ), 'pg_mail_preview' );
		$bar  = '<div style="font:13px/1.5 Arial,sans-serif;background:#1c1c1a;color:#fff;padding:8px 14px;text-align:center;">Preview as ' . esc_html( $row ? $row->name . ' (' . $row->email . ')' : 'a sample customer' ) . ' &nbsp;·&nbsp; <a style="color:#ffd27a" href="' . esc_url( $next ) . '">Show another customer</a> &nbsp;·&nbsp; Subject: ' . esc_html( html_entity_decode( $c->subject ) ) . '</div>';
		header( 'Content-Type: text/html; charset=UTF-8' );
		echo preg_replace( '/(<body[^>]*>)/', '$1' . $bar, $html, 1 ); // phpcs:ignore -- built from sanitized content.
		exit;
	}

	public static function h_export() {
		self::guard( 'pg_mail_export' );
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT email, name, phone, status, orders_count, first_order, last_order, subscribed_at, unsubscribed_at FROM ' . PG_Install::table( 'mail_contacts' ) . ' ORDER BY id', ARRAY_A ); // phpcs:ignore
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename=email-contacts-' . gmdate( 'Y-m-d' ) . '.csv' );
		$f = fopen( 'php://output', 'w' );
		fwrite( $f, "\xEF\xBB\xBF" ); // phpcs:ignore
		fputcsv( $f, array( 'email', 'name', 'phone', 'status', 'orders', 'first_order', 'last_order', 'subscribed_at', 'unsubscribed_at' ) );
		foreach ( $rows as $r ) {
			fputcsv( $f, $r );
		}
		fclose( $f ); // phpcs:ignore
		exit;
	}

	public static function ajax_test() {
		PG_Helpers::guard_ajax( true );
		list( $ok, $msg ) = PG_Mail::send_test( sanitize_email( PG_Helpers::post( 'to' ) ), 'camp' === PG_Helpers::post( 'which' ) ? 'camp' : 'main' );
		$ok ? wp_send_json_success( array( 'message' => $msg ) ) : wp_send_json_error( array( 'message' => $msg ) );
	}

	public static function ajax_camp_test() {
		PG_Helpers::guard_ajax( true );
		list( $ok, $msg ) = PG_Mail::test_campaign( PG_Helpers::post_int( 'id' ), sanitize_email( PG_Helpers::post( 'to' ) ) );
		$ok ? wp_send_json_success( array( 'message' => __( 'Test sent. Check that inbox.', 'product-glide' ) ) ) : wp_send_json_error( array( 'message' => $msg ) );
	}

	/* ------------------------------------------------------------------ */
	/* Screens                                                             */
	/* ------------------------------------------------------------------ */

	public static function render() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview'; // phpcs:ignore
		$tabs = array(
			'overview'  => array( __( 'Overview', 'product-glide' ), 'chart-bar' ),
			'campaigns' => array( __( 'Campaigns', 'product-glide' ), 'email-alt' ),
			'contacts'  => array( __( 'Contacts', 'product-glide' ), 'groups' ),
			'orders'    => array( __( 'Order emails', 'product-glide' ), 'cart' ),
			'log'       => array( __( 'Sent log', 'product-glide' ), 'list-view' ),
			'settings'  => array( __( 'Settings', 'product-glide' ), 'admin-generic' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		echo '<div class="pg-wrap" id="pg-mail"><div class="pg-header"><h1>' . esc_html__( 'Email', 'product-glide' ) . '</h1></div>';
		self::notice();
		echo '<div class="pg-tabs pg-settings-tabs">';
		foreach ( $tabs as $k => $t ) {
			echo '<a class="pg-tab ' . ( $k === $tab ? 'is-active' : '' ) . '" href="' . esc_url( self::url( $k ) ) . '"><span class="dashicons dashicons-' . esc_attr( $t[1] ) . '"></span>' . esc_html( $t[0] ) . '</a>';
		}
		echo '</div>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div>';
		self::script();
	}

	private static function notice() {
		$m = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : ''; // phpcs:ignore
		$list = array(
			'saved'      => array( 'ok', __( 'Settings saved.', 'product-glide' ) ),
			'imported'   => array( 'ok', __( 'Contact list updated from orders.', 'product-glide' ) ),
			'csaved'     => array( 'ok', __( 'Campaign saved as a draft. Nothing is sent until you press Start sending.', 'product-glide' ) ),
			'locked'     => array( 'bad', __( 'Only draft campaigns can be edited.', 'product-glide' ) ),
			'started'    => array( 'ok', __( 'Sending started. Mails go out in small batches every 5 minutes.', 'product-glide' ) ),
			'notstarted' => array( 'bad', __( 'Could not start: SMTP is not ready, the campaign is not a draft, or nobody is in the audience.', 'product-glide' ) ),
			'deleted'    => array( 'ok', __( 'Campaign deleted.', 'product-glide' ) ),
		);
		if ( isset( $list[ $m ] ) ) {
			echo '<div class="pg-alert pg-alert-' . esc_attr( $list[ $m ][0] ) . '">' . esc_html( $list[ $m ][1] ) . '</div>';
		}
	}

	private static function kpi( $label, $value, $cls = '' ) {
		echo '<div class="pg-kpi ' . esc_attr( $cls ) . '"><span>' . esc_html( $label ) . '</span><b>' . esc_html( $value ) . '</b></div>';
	}

	private static function check_row( $label, $ok, $detail ) {
		echo '<tr><td>' . esc_html( $label ) . '</td><td><span class="pg-badge ' . ( $ok ? 'pg-badge-ok' : 'pg-badge-dup' ) . '">' . ( $ok ? 'OK' : esc_html__( 'Missing', 'product-glide' ) ) . '</span></td><td style="word-break:break-all">' . esc_html( $detail ) . '</td></tr>';
	}

	private static function tab_overview() {
		$counts = PG_Mail::contact_counts();
		$log    = PG_Mail::log_counts( 30 );
		$dns    = PG_Mail::dns_check();
		$test   = get_option( 'pg_mail_last_test' );
		$ready  = PG_Mail::smtp_ready();

		echo '<div class="pg-kpis">';
		self::kpi( __( 'Contacts who can get mail', 'product-glide' ), number_format_i18n( $counts['customer'] + $counts['subscribed'] ) );
		self::kpi( __( 'Said yes to regular mails', 'product-glide' ), number_format_i18n( $counts['subscribed'] ), 'pg-kpi-ok' );
		self::kpi( __( 'Unsubscribed', 'product-glide' ), number_format_i18n( $counts['unsubscribed'] ), 'pg-kpi-warn' );
		self::kpi( __( 'Site mails failed (30 days)', 'product-glide' ), number_format_i18n( $log['failed'] ), $log['failed'] ? 'pg-kpi-bad' : '' );
		echo '</div>';

		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Delivery health', 'product-glide' ) . '</h2><a class="pg-btn pg-btn-sm" href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'product-glide' ) . '</a></div>';
		echo '<div class="pg-table-wrap"><table class="pg-table"><tbody>';
		self::check_row( __( 'Sending through your mailbox (SMTP)', 'product-glide' ), $ready, $ready ? PG_Mail::from_email() . ' via ' . PG_Mail::get( 'host' ) : __( 'Off — the site uses the server\'s PHP mail, which often lands in spam.', 'product-glide' ) );
		self::check_row( __( 'Last test email', 'product-glide' ), is_array( $test ) && ! empty( $test['ok'] ), is_array( $test ) ? PG_Helpers::bd_time( (int) $test['time'] ) . ' → ' . $test['to'] . ( $test['msg'] ? ' — ' . $test['msg'] : '' ) : __( 'Not sent yet', 'product-glide' ) );
		if ( PG_Mail::get( 'camp_on' ) ) {
			$ct = get_option( 'pg_mail_last_test_camp' );
			self::check_row( __( 'Campaign mailbox', 'product-glide' ), PG_Mail::camp_ready(), PG_Mail::camp_ready() ? PG_Mail::camp_from_email() : __( 'Switched on but the address or password is missing — campaigns cannot start.', 'product-glide' ) );
			self::check_row( __( 'Last campaign mailbox test', 'product-glide' ), is_array( $ct ) && ! empty( $ct['ok'] ), is_array( $ct ) ? PG_Helpers::bd_time( (int) $ct['time'] ) . ' → ' . $ct['to'] . ( $ct['msg'] ? ' — ' . $ct['msg'] : '' ) : __( 'Not sent yet', 'product-glide' ) );
		}
		self::check_row( 'SPF (' . $dns['domain'] . ')', '' !== $dns['spf'], $dns['spf'] ? $dns['spf'] : __( 'No SPF record', 'product-glide' ) );
		self::check_row( 'DKIM', ! empty( $dns['dkim'] ), $dns['dkim'] ? implode( ', ', $dns['dkim'] ) : __( 'No DKIM key found for common selectors', 'product-glide' ) );
		self::check_row( 'DMARC', '' !== $dns['dmarc'], $dns['dmarc'] ? $dns['dmarc'] : __( 'No DMARC record', 'product-glide' ) );
		self::check_row( 'MX', ! empty( $dns['mx'] ), implode( ', ', $dns['mx'] ) );
		echo '</tbody></table></div>';
		echo '<p class="pg-muted">' . esc_html( sprintf( 'Site mails in the last 30 days: %d sent, %d failed (%d through SMTP, %d through PHP mail). DNS is re-read every hour.', $log['sent'], $log['failed'], $log['smtp'], $log['php'] ) ) . '</p></div>';

		$camps = array_slice( PG_Mail::campaigns(), 0, 10 );
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Campaigns', 'product-glide' ) . '</h2><a class="pg-btn pg-btn-sm pg-btn-primary" href="' . esc_url( self::url( 'campaigns', array( 'edit' => 'new' ) ) ) . '">+ ' . esc_html__( 'New campaign', 'product-glide' ) . '</a></div>';
		self::camp_table( $camps );
		echo '</div>';
	}

	private static function camp_table( $camps ) {
		if ( ! $camps ) {
			echo '<p class="pg-muted">' . esc_html__( 'No campaigns yet.', 'product-glide' ) . '</p>';
			return;
		}
		echo '<div class="pg-table-wrap"><table class="pg-table"><thead><tr><th>' . esc_html__( 'Campaign', 'product-glide' ) . '</th><th>' . esc_html__( 'Status', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Sent', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Waiting', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Opened', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Clicked', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Said yes', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Unsub', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Failed', 'product-glide' ) . '</th></tr></thead><tbody>';
		foreach ( $camps as $c ) {
			$st  = PG_Mail::campaign_stats( $c->id );
			$pct = function ( $n ) use ( $st ) {
				return $st['sent'] ? $n . ' (' . round( 100 * $n / $st['sent'] ) . '%)' : (string) $n;
			};
			echo '<tr><td><a href="' . esc_url( self::url( 'campaigns', array( 'draft' === $c->status ? 'edit' : 'view' => $c->id ) ) ) . '"><b>' . esc_html( $c->title ) . '</b></a></td><td><span class="pg-badge">' . esc_html( ucfirst( $c->status ) ) . '</span></td><td class="r">' . esc_html( $st['sent'] ) . '</td><td class="r">' . esc_html( $st['queued'] ) . '</td><td class="r">' . esc_html( $pct( $st['opened'] ) ) . '</td><td class="r">' . esc_html( $pct( $st['clicked'] ) ) . '</td><td class="r">' . esc_html( $st['optin'] ) . '</td><td class="r">' . esc_html( $st['unsub'] ) . '</td><td class="r">' . esc_html( $st['failed'] ) . '</td></tr>';
		}
		echo '</tbody></table></div><p class="pg-muted">' . esc_html__( 'Opens are approximate: some mail apps load images for privacy or block them.', 'product-glide' ) . '</p>';
	}

	private static function tab_campaigns() {
		$edit = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : ''; // phpcs:ignore
		$view = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0; // phpcs:ignore
		if ( $edit ) {
			self::camp_form( 'new' === $edit ? null : PG_Mail::campaign( absint( $edit ) ) );
			return;
		}
		if ( $view ) {
			self::camp_view( PG_Mail::campaign( $view ) );
			return;
		}
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Campaigns', 'product-glide' ) . '</h2><a class="pg-btn pg-btn-primary" href="' . esc_url( self::url( 'campaigns', array( 'edit' => 'new' ) ) ) . '">+ ' . esc_html__( 'New campaign', 'product-glide' ) . '</a></div>';
		self::camp_table( PG_Mail::campaigns() );
		echo '</div>';
	}

	private static function camp_form( $c ) {
		if ( $c && 'draft' !== $c->status ) {
			self::camp_view( $c );
			return;
		}
		$v = $c ? $c : (object) array( 'id' => 0, 'title' => '', 'subject' => '', 'preheader' => '', 'body' => '', 'audience' => 'customers', 'style' => 'designed' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pg-card pg-form">';
		echo '<input type="hidden" name="action" value="pg_mail_campaign_save"><input type="hidden" name="id" value="' . esc_attr( $v->id ) . '">';
		wp_nonce_field( 'pg_mail_campaign_save' );
		echo '<div class="pg-card-head"><h2>' . esc_html( $v->id ? __( 'Edit draft', 'product-glide' ) : __( 'New campaign', 'product-glide' ) ) . '</h2></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Name (only you see it)', 'product-glide' ) . '</label><input type="text" name="title" value="' . esc_attr( $v->title ) . '"></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Subject', 'product-glide' ) . '</label><input type="text" name="subject" value="' . esc_attr( $v->subject ) . '" required></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Preview line (shown after the subject in the inbox)', 'product-glide' ) . '</label><input type="text" name="preheader" value="' . esc_attr( $v->preheader ) . '"></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Message', 'product-glide' ) . '</label><textarea name="body" rows="16" style="font-family:inherit">' . esc_textarea( $v->body ) . '</textarea>';
		echo '<p class="pg-muted">' . esc_html__( 'Plain text with empty lines between paragraphs works. A block starting with "# " is a heading, one starting with "> " is a soft box. Tags: {first_name} {name} (with a fallback: {first_name|friend}) {books} (cards of the books this customer bought) {book_names} {brand} {site_url} {optin_url} (yes to regular mails) {unsubscribe_url}. A button: [[Button text|https://link]] or [[Yes, send me mails|{optin_url}]]. Links are counted when clicked. An unsubscribe link is added at the bottom automatically.', 'product-glide' ) . '</p></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Look', 'product-glide' ) . '</label><select name="style">';
		foreach ( PG_Mail::styles() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( isset( $v->style ) ? $v->style : 'designed', $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Gmail often files designed mails under Promotions. A plain letter with a question to reply to reaches Primary more often (never guaranteed).', 'product-glide' ) . '</p></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Send to', 'product-glide' ) . '</label><select name="audience">';
		foreach ( PG_Mail::audiences() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $v->audience, $k, false ) . '>' . esc_html( $l . ' — ' . number_format_i18n( PG_Mail::audience_count( $k ) ) ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="pg-form-actions"><a class="pg-btn" href="' . esc_url( self::url( 'campaigns' ) ) . '">' . esc_html__( 'Back', 'product-glide' ) . '</a><button class="pg-btn pg-btn-primary" type="submit">' . esc_html__( 'Save draft', 'product-glide' ) . '</button></div>';
		echo '</form>';
		if ( $v->id ) {
			self::camp_tools( $v );
		}
	}

	private static function camp_tools( $c ) {
		$preview = wp_nonce_url( add_query_arg( array( 'action' => 'pg_mail_preview', 'id' => $c->id ), admin_url( 'admin-post.php' ) ), 'pg_mail_preview' );
		$n       = PG_Mail::audience_count( $c->audience );
		$ready   = PG_Mail::camp_ready();
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Check and send', 'product-glide' ) . '</h2><a class="pg-btn pg-btn-sm" target="_blank" rel="noopener" href="' . esc_url( $preview ) . '">' . esc_html__( 'Open preview', 'product-glide' ) . ' ↗</a></div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Send a test to', 'product-glide' ) . '</label><div class="pg-copyrow"><input type="email" id="pg-ct-to" value="' . esc_attr( wp_get_current_user()->user_email ) . '"><button type="button" class="pg-btn" data-camp-test="' . esc_attr( $c->id ) . '">' . esc_html__( 'Send test', 'product-glide' ) . '</button></div><span class="pg-muted" id="pg-ct-out"></span></div>';
		if ( 'draft' === $c->status ) {
			$s    = PG_Mail::all();
			$days = max( 1, (int) ceil( $n / max( 1, (int) $s['daily_cap'] ) ) );
			echo '<p>' . esc_html( sprintf( /* translators: 1 people 2 batch 3 cap 4 days */ __( 'Start sending goes to %1$d people, %2$d every 5 minutes, at most %3$d a day (about %4$d day(s)).', 'product-glide' ), $n, $s['batch'], $s['daily_cap'], $days ) ) . '</p>';
			if ( ! $ready ) {
				echo '<p class="pg-alert pg-alert-warn">' . esc_html__( 'Set up the mailbox in Settings (campaign mailbox, or the main one) and send a test email first. Campaigns only go through your own mailbox.', 'product-glide' ) . '</p>';
			}
			self::action_btn( $c->id, 'start', __( 'Start sending', 'product-glide' ), 'pg-btn-primary', sprintf( 'Send this campaign to %d people now?', $n ), ! $ready || ! $n );
			self::action_btn( $c->id, 'delete', __( 'Delete draft', 'product-glide' ), 'pg-btn-bad', 'Delete this draft?' );
		}
		echo '</div>';
	}

	private static function action_btn( $id, $do, $label, $cls = '', $confirm = '', $disabled = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0"' . ( $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="pg_mail_campaign_action"><input type="hidden" name="id" value="' . esc_attr( $id ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( 'pg_mail_campaign_action' );
		echo '<button type="submit" class="pg-btn ' . esc_attr( $cls ) . '"' . disabled( $disabled, true, false ) . '>' . esc_html( $label ) . '</button></form>';
	}

	private static function camp_view( $c ) {
		if ( ! $c ) {
			echo '<div class="pg-alert pg-alert-bad">' . esc_html__( 'Campaign not found.', 'product-glide' ) . '</div>';
			return;
		}
		$st = PG_Mail::campaign_stats( $c->id );
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html( $c->title ) . ' <span class="pg-badge">' . esc_html( ucfirst( $c->status ) ) . '</span></h2><a class="pg-btn pg-btn-sm" href="' . esc_url( self::url( 'campaigns' ) ) . '">' . esc_html__( 'All campaigns', 'product-glide' ) . '</a></div>';
		echo '<p><b>' . esc_html__( 'Subject', 'product-glide' ) . ':</b> ' . esc_html( $c->subject ) . '</p>';
		if ( $c->last_error ) {
			echo '<div class="pg-alert pg-alert-bad">' . esc_html( $c->last_error ) . '</div>';
		}
		echo '<div class="pg-kpis">';
		self::kpi( __( 'Sent', 'product-glide' ), $st['sent'] . ' / ' . $st['total'], 'pg-kpi-ok' );
		self::kpi( __( 'Opened', 'product-glide' ), $st['opened'] );
		self::kpi( __( 'Clicked', 'product-glide' ), $st['clicked'] );
		self::kpi( __( 'Said yes / Unsub', 'product-glide' ), $st['optin'] . ' / ' . $st['unsub'], 'pg-kpi-warn' );
		echo '</div>';
		if ( $c->started_at ) {
			echo '<p class="pg-muted">' . esc_html( sprintf( 'Started %s%s. Waiting: %d. Failed: %d. Skipped (unsubscribed meanwhile): %d. Sent today across campaigns: %d of %d.', PG_Helpers::bd_time( $c->started_at ), $c->finished_at ? ', finished ' . PG_Helpers::bd_time( $c->finished_at ) : '', $st['queued'], $st['failed'], $st['skipped'], PG_Mail::sent_today(), PG_Mail::get( 'daily_cap' ) ) ) . '</p>';
		}
		if ( 'sending' === $c->status ) {
			self::action_btn( $c->id, 'pause', __( 'Pause', 'product-glide' ) );
		} elseif ( 'paused' === $c->status ) {
			self::action_btn( $c->id, 'resume', __( 'Resume', 'product-glide' ), 'pg-btn-primary' );
		}
		if ( in_array( $c->status, array( 'done', 'paused' ), true ) ) {
			self::action_btn( $c->id, 'delete', __( 'Delete', 'product-glide' ), 'pg-btn-bad', 'Delete this campaign and its report?' );
		}
		echo '</div>';
		self::camp_tools( $c );
		global $wpdb;
		$fails = $wpdb->get_results( $wpdb->prepare( 'SELECT email, error FROM ' . PG_Install::table( 'mail_sends' ) . " WHERE campaign_id = %d AND status = 'failed' ORDER BY id DESC LIMIT 20", $c->id ) ); // phpcs:ignore
		if ( $fails ) {
			echo '<div class="pg-card"><h2>' . esc_html__( 'Failed addresses', 'product-glide' ) . '</h2><div class="pg-table-wrap"><table class="pg-table"><tbody>';
			foreach ( $fails as $f ) {
				echo '<tr><td>' . esc_html( $f->email ) . '</td><td>' . esc_html( $f->error ) . '</td></tr>';
			}
			echo '</tbody></table></div></div>';
		}
	}

	private static function tab_contacts() {
		global $wpdb;
		$t     = PG_Install::table( 'mail_contacts' );
		$q     = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore
		$sf    = isset( $_GET['st'] ) ? sanitize_key( $_GET['st'] ) : ''; // phpcs:ignore
		$p     = max( 1, isset( $_GET['p'] ) ? absint( $_GET['p'] ) : 1 ); // phpcs:ignore
		$per   = 50;
		$where = '1=1';
		$args  = array();
		if ( $q ) {
			$where .= ' AND (email LIKE %s OR name LIKE %s OR phone LIKE %s)';
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$args   = array( $like, $like, $like );
		}
		if ( $sf && isset( PG_Mail::statuses()[ $sf ] ) ) {
			$where .= ' AND status = %s';
			$args[] = $sf;
		}
		$count_sql = "SELECT COUNT(*) FROM {$t} WHERE {$where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore
		$list_sql  = "SELECT * FROM {$t} WHERE {$where} ORDER BY last_order DESC, id DESC LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per, ( $p - 1 ) * $per ) ) ) ); // phpcs:ignore
		$counts    = PG_Mail::contact_counts();
		$imp       = get_option( 'pg_mail_last_import' );

		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Customer list', 'product-glide' ) . '</h2><div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
		wp_nonce_field( 'pg_mail_import' );
		echo '<input type="hidden" name="action" value="pg_mail_import"><button class="pg-btn pg-btn-primary pg-btn-sm" type="submit">' . esc_html__( 'Update from orders', 'product-glide' ) . '</button></form> ';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
		wp_nonce_field( 'pg_mail_export' );
		echo '<input type="hidden" name="action" value="pg_mail_export"><button class="pg-btn pg-btn-sm" type="submit">' . esc_html__( 'Export CSV', 'product-glide' ) . '</button></form></div></div>';
		$st_names = array_map(
			function ( $s ) {
				return $s;
			},
			(array) PG_Mail::get( 'import_statuses' )
		);
		echo '<p class="pg-muted">' . esc_html( sprintf( 'Built from orders with status: %s. Addresses that look fake or mistyped (e.g. gamil.com) are left out. Updating never re-subscribes anyone who unsubscribed.', implode( ', ', $st_names ) ) ) . '</p>';
		if ( is_array( $imp ) && ! empty( $imp['result'] ) ) {
			$r  = $imp['result'];
			$sk = array();
			foreach ( (array) $r['skipped'] as $k => $n ) {
				$sk[] = $k . ': ' . $n;
			}
			echo '<p class="pg-muted">' . esc_html( sprintf( 'Last update %s: %d orders, %d good addresses (%d new, %d already there). Left out: %s.', PG_Helpers::bd_time( (int) $imp['time'] ), $r['orders'], $r['emails'], $r['added'], $r['updated'], $sk ? implode( ', ', $sk ) : 'none' ) ) . '</p>';
		}
		echo '<div class="pg-status-tabs">';
		echo '<a class="pg-status-tab ' . ( '' === $sf ? 'is-active' : '' ) . '" href="' . esc_url( self::url( 'contacts' ) ) . '">' . esc_html__( 'All', 'product-glide' ) . ' (' . esc_html( array_sum( $counts ) ) . ')</a>';
		foreach ( PG_Mail::statuses() as $k => $l ) {
			echo '<a class="pg-status-tab ' . ( $sf === $k ? 'is-active' : '' ) . '" href="' . esc_url( self::url( 'contacts', array( 'st' => $k ) ) ) . '">' . esc_html( strtok( $l, ' (' ) ) . ' (' . esc_html( $counts[ $k ] ) . ')</a>';
		}
		echo '</div>';
		echo '<form method="get" class="pg-toolbar"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="contacts"><input type="hidden" name="st" value="' . esc_attr( $sf ) . '"><input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search email, name or phone…', 'product-glide' ) . '"><button class="pg-btn" type="submit">' . esc_html__( 'Search', 'product-glide' ) . '</button></form>';
		echo '<div class="pg-table-wrap"><table class="pg-table"><thead><tr><th>' . esc_html__( 'Email', 'product-glide' ) . '</th><th>' . esc_html__( 'Name', 'product-glide' ) . '</th><th>' . esc_html__( 'Phone', 'product-glide' ) . '</th><th class="r">' . esc_html__( 'Orders', 'product-glide' ) . '</th><th>' . esc_html__( 'Last order', 'product-glide' ) . '</th><th>' . esc_html__( 'Status', 'product-glide' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r->email ) . '</td><td>' . esc_html( $r->name ) . '</td><td>' . esc_html( $r->phone ) . '</td><td class="r">' . esc_html( $r->orders_count ) . '</td><td>' . esc_html( $r->last_order ? PG_Helpers::bd_time( $r->last_order, 'd M Y' ) : '' ) . '</td><td><span class="pg-badge ' . ( 'subscribed' === $r->status ? 'pg-badge-ok' : ( 'customer' === $r->status ? '' : 'pg-badge-dup' ) ) . '">' . esc_html( $r->status ) . '</span></td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px">';
			wp_nonce_field( 'pg_mail_contact' );
			echo '<input type="hidden" name="action" value="pg_mail_contact"><input type="hidden" name="id" value="' . esc_attr( $r->id ) . '"><input type="hidden" name="r_q" value="' . esc_attr( $q ) . '"><input type="hidden" name="r_st" value="' . esc_attr( $sf ) . '"><input type="hidden" name="r_p" value="' . esc_attr( $p ) . '">';
			echo '<select name="status" style="min-height:32px">';
			foreach ( PG_Mail::statuses() as $k => $l ) {
				echo '<option value="' . esc_attr( $k ) . '" ' . selected( $r->status, $k, false ) . '>' . esc_html( strtok( $l, ' (' ) ) . '</option>';
			}
			echo '<option value="delete">' . esc_html__( 'Delete', 'product-glide' ) . '</option></select><button class="pg-btn pg-btn-sm" type="submit">' . esc_html__( 'Save', 'product-glide' ) . '</button></form></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="7" class="pg-muted">' . esc_html__( 'No contacts yet. Press "Update from orders".', 'product-glide' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="pg-pager">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				echo '<a class="pg-btn pg-btn-sm ' . ( $i === $p ? 'pg-btn-primary' : '' ) . '" href="' . esc_url( self::url( 'contacts', array( 'p' => $i, 'q' => $q, 'st' => $sf ) ) ) . '">' . esc_html( $i ) . '</a> ';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	private static function tab_log() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . PG_Install::table( 'mail_log' ) . ' ORDER BY id DESC LIMIT 100' ); // phpcs:ignore
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Last 100 site emails', 'product-glide' ) . '</h2></div>';
		echo '<p class="pg-muted">' . esc_html__( 'Order emails, password resets, tests and other mail the site sends. Campaign mails are counted in each campaign\'s report. Kept for 90 days.', 'product-glide' ) . '</p>';
		echo '<div class="pg-table-wrap"><table class="pg-table"><thead><tr><th>' . esc_html__( 'Time', 'product-glide' ) . '</th><th>' . esc_html__( 'Type', 'product-glide' ) . '</th><th>' . esc_html__( 'To', 'product-glide' ) . '</th><th>' . esc_html__( 'Subject', 'product-glide' ) . '</th><th>' . esc_html__( 'Result', 'product-glide' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $rows as $r ) {
			echo '<tr><td>' . esc_html( PG_Helpers::bd_time( $r->created_at, 'd M, h:i A' ) ) . '</td><td>' . esc_html( str_replace( array( 'woo:', 'customer_' ), '', $r->context ) ) . '</td><td>' . esc_html( $r->to_email ) . '</td><td>' . esc_html( $r->subject ) . '</td><td><span class="pg-badge ' . ( 'sent' === $r->status ? 'pg-badge-ok' : 'pg-badge-dup' ) . '">' . esc_html( $r->status . ' · ' . $r->via ) . '</span>' . ( $r->error ? '<br><small>' . esc_html( $r->error ) . '</small>' : '' ) . '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="5" class="pg-muted">' . esc_html__( 'Nothing logged yet.', 'product-glide' ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private static function tab_settings() {
		$s = PG_Mail::all();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pg-card pg-form">';
		echo '<input type="hidden" name="action" value="pg_mail_save">';
		wp_nonce_field( 'pg_mail_save' );
		echo '<h3 class="pg-set-h">' . esc_html__( 'Your mailbox (SMTP)', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'With this on, every email the site sends (order emails, password resets, campaigns) goes through your own mailbox, so Gmail and others trust it. Make the mailbox in your hosting panel first, e.g. noreply@yourdomain.', 'product-glide' ) . '</p>';
		self::check( 'smtp_on', __( 'Send all site email through this mailbox', 'product-glide' ), $s );
		echo '<div class="pg-field"><label>' . esc_html__( 'Mail provider (fills in the server details)', 'product-glide' ) . '</label><select id="pg-mail-preset"><option value="">' . esc_html__( 'Choose…', 'product-glide' ) . '</option>';
		foreach ( PG_Mail::presets() as $k => $p ) {
			echo '<option value="' . esc_attr( $k ) . '" data-host="' . esc_attr( $p['host'] ) . '" data-port="' . esc_attr( $p['port'] ) . '" data-secure="' . esc_attr( $p['secure'] ) . '">' . esc_html( $p['label'] ) . '</option>';
		}
		echo '</select></div><div class="pg-grid pg-grid-3">';
		self::text( 'host', __( 'SMTP server', 'product-glide' ), $s );
		self::text( 'port', __( 'Port', 'product-glide' ), $s, 'number' );
		echo '<div class="pg-field"><label for="pg-m-secure">' . esc_html__( 'Security', 'product-glide' ) . '</label><select id="pg-m-secure" name="secure">';
		foreach ( array( 'ssl' => 'SSL (465)', 'tls' => 'TLS / STARTTLS (587)', '' => 'None' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $s['secure'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></div></div><div class="pg-grid pg-grid-2">';
		self::text( 'user', __( 'Mailbox address (username)', 'product-glide' ), $s );
		$has = ! empty( $s['pass'] );
		echo '<div class="pg-field"><label for="pg-m-pass">' . esc_html__( 'Mailbox password', 'product-glide' ) . '</label><input type="password" autocomplete="new-password" id="pg-m-pass" name="pass" value="" placeholder="' . esc_attr( $has ? '•••••••• ' . __( 'saved — leave blank to keep', 'product-glide' ) : '' ) . '">' . ( $has ? '<label class="pg-check"><input type="checkbox" name="clear_pass" value="1"> ' . esc_html__( 'Remove saved password', 'product-glide' ) . '</label>' : '' ) . '<p class="pg-muted">' . esc_html__( 'Stored encrypted and never shown again.', 'product-glide' ) . '</p></div>';
		self::text( 'from_email', __( 'From address (empty = the mailbox address)', 'product-glide' ), $s );
		self::text( 'from_name', __( 'From name', 'product-glide' ), $s );
		self::text( 'reply_to', __( 'Replies go to (optional, a mailbox you read)', 'product-glide' ), $s );
		echo '</div>';
		self::check( 'force_from', __( 'Use this From name and address on every site email (recommended: most mail servers refuse other From addresses)', 'product-glide' ), $s );

		echo '<div class="pg-field"><label>' . esc_html__( 'Send a test email', 'product-glide' ) . '</label><div class="pg-copyrow"><input type="email" id="pg-mt-to" value="' . esc_attr( wp_get_current_user()->user_email ) . '"><button type="button" class="pg-btn" id="pg-mt-send">' . esc_html__( 'Send test', 'product-glide' ) . '</button></div><span class="pg-muted" id="pg-mt-out">' . esc_html__( 'Save the settings first, then send a test.', 'product-glide' ) . '</span></div>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Campaign mailbox (optional)', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'Send campaigns from a second mailbox (for example hello@yourdomain), so order emails keep their own mailbox. Empty server = the same server as above. When this is off, campaigns use the main mailbox.', 'product-glide' ) . '</p>';
		self::check( 'camp_on', __( 'Send campaigns from a separate mailbox', 'product-glide' ), $s );
		echo '<div class="pg-grid pg-grid-2">';
		self::text( 'camp_user', __( 'Campaign mailbox address (username)', 'product-glide' ), $s );
		$hc = ! empty( $s['camp_pass'] );
		echo '<div class="pg-field"><label for="pg-m-camp_pass">' . esc_html__( 'Campaign mailbox password', 'product-glide' ) . '</label><input type="password" autocomplete="new-password" id="pg-m-camp_pass" name="camp_pass" value="" placeholder="' . esc_attr( $hc ? '•••••••• ' . __( 'saved — leave blank to keep', 'product-glide' ) : '' ) . '">' . ( $hc ? '<label class="pg-check"><input type="checkbox" name="clear_camp_pass" value="1"> ' . esc_html__( 'Remove saved password', 'product-glide' ) . '</label>' : '' ) . '</div>';
		self::text( 'camp_from_email', __( 'Campaign From address (empty = that mailbox)', 'product-glide' ), $s );
		self::text( 'camp_from_name', __( 'Campaign From name (empty = the main From name)', 'product-glide' ), $s );
		self::text( 'camp_reply_to', __( 'Campaign replies go to', 'product-glide' ), $s );
		self::text( 'camp_host', __( 'Campaign SMTP server (empty = same as above)', 'product-glide' ), $s );
		echo '</div>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Send a test from the campaign mailbox', 'product-glide' ) . '</label><div class="pg-copyrow"><input type="email" id="pg-mt2-to" value="' . esc_attr( wp_get_current_user()->user_email ) . '"><button type="button" class="pg-btn" id="pg-mt2-send">' . esc_html__( 'Send test', 'product-glide' ) . '</button></div><span class="pg-muted" id="pg-mt2-out">' . esc_html__( 'Save the settings first, then send a test.', 'product-glide' ) . '</span></div>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Customer list', 'product-glide' ) . '</h3>';
		echo '<div class="pg-field"><label>' . esc_html__( 'Take customers from orders with these statuses', 'product-glide' ) . '</label><div class="pg-checks">';
		foreach ( wc_get_order_statuses() as $k => $l ) {
			$k = substr( $k, 3 );
			echo '<label class="pg-check"><input type="checkbox" name="import_statuses[]" value="' . esc_attr( $k ) . '" ' . checked( in_array( $k, (array) $s['import_statuses'], true ), true, false ) . '> ' . esc_html( $l ) . '</label>';
		}
		echo '</div></div>';
		self::check( 'auto_add', __( 'Add new buyers automatically when an order is completed (as customers, not subscribed)', 'product-glide' ), $s );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Campaign sending', 'product-glide' ) . '</h3><div class="pg-grid pg-grid-2">';
		self::text( 'batch', __( 'Mails every 5 minutes', 'product-glide' ), $s, 'number' );
		self::text( 'daily_cap', __( 'Most campaign mails per day (check your mailbox plan\'s limit)', 'product-glide' ), $s, 'number' );
		echo '</div>';
		self::check( 'track', __( 'Count opens and link clicks', 'product-glide' ), $s );
		self::text( 'footer_line', __( 'Footer line on campaign mails (business name and city)', 'product-glide' ), $s );
		echo '<div class="pg-grid pg-grid-2">';
		self::text( 'optin_title', __( 'Page title after someone says yes', 'product-glide' ), $s );
		self::text( 'unsub_title', __( 'Page title after unsubscribing', 'product-glide' ), $s );
		self::area( 'optin_text', __( 'Text after someone says yes', 'product-glide' ), $s );
		self::area( 'unsub_text', __( 'Text after unsubscribing', 'product-glide' ), $s );
		echo '</div>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'WooCommerce order emails', 'product-glide' ) . '</h3>';
		self::check( 'wc_polish', __( 'Use a Bangla-friendly font in order emails and replace the footer text below', 'product-glide' ), $s );
		self::text( 'wc_footer', __( 'Order email footer (instead of "Built with WooCommerce")', 'product-glide' ), $s );
		echo '<p class="pg-muted"><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">' . esc_html__( 'Subjects, headings and colours of each order email are in WooCommerce → Settings → Emails.', 'product-glide' ) . '</a></p>';
		echo '<div class="pg-form-actions"><button class="pg-btn pg-btn-primary" type="submit">' . esc_html__( 'Save settings', 'product-glide' ) . '</button></div></form>';
	}

	private static function tab_orders() {
		if ( ! function_exists( 'WC' ) ) {
			echo '<div class="pg-card"><p>' . esc_html__( 'WooCommerce is not active.', 'product-glide' ) . '</p></div>';
			return;
		}
		$s    = PG_Mail::all();
		$prev = function ( $id, $new ) {
			return wp_nonce_url( add_query_arg( array( 'action' => 'pg_mail_woo_preview', 'id' => $id, 'new' => $new ? 1 : 0 ), admin_url( 'admin-post.php' ) ), 'pg_mail_woo_preview' );
		};
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'pg_mail_woo_save' );
		echo '<input type="hidden" name="action" value="pg_mail_woo_save">';
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Design of customer order emails', 'product-glide' ) . '</h2></div>';
		echo '<p class="description">' . esc_html__( 'One light design with your logo, a colour per order status, short texts, the items with pictures and the delivery address. Off = WooCommerce\'s own emails. Your own subjects or headings typed in WooCommerce → Settings → Emails are kept.', 'product-glide' ) . '</p>';
		self::check( 'wc_design', __( 'Use the Product Glide design for customer order emails', 'product-glide' ), $s );
		echo '<div class="pg-field"><label for="pg-m-wc_lang">' . esc_html__( 'Email language', 'product-glide' ) . '</label><select id="pg-m-wc_lang" name="wc_lang"><option value="bn" ' . selected( $s['wc_lang'], 'bn', false ) . '>বাংলা</option><option value="en" ' . selected( $s['wc_lang'], 'en', false ) . '>English</option></select></div>';
		self::text( 'wc_help_url', __( 'Help button link (for example your WhatsApp chat link, https://wa.me/8801XXXXXXXXX). Empty = "reply to this email".', 'product-glide' ), $s, 'url' );
		self::text( 'wc_cta_text', __( 'After delivery: a short line (shown in the Completed email; leave empty for none)', 'product-glide' ), $s );
		self::text( 'wc_cta_button', __( 'After delivery: button text', 'product-glide' ), $s );
		self::text( 'wc_cta_url', __( 'After delivery: button link', 'product-glide' ), $s, 'url' );
		echo '</div>';
		echo '<div class="pg-card"><div class="pg-card-head"><h2>' . esc_html__( 'Which emails customers get', 'product-glide' ) . '</h2></div>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Send', 'product-glide' ) . '</th><th>' . esc_html__( 'Email', 'product-glide' ) . '</th><th>' . esc_html__( 'Preview', 'product-glide' ) . '</th></tr></thead><tbody>';
		foreach ( PG_Mail_Woo::catalogue() as $id => $row ) {
			$e = PG_Mail_Woo::email_by_id( $id );
			if ( ! $e ) {
				continue;
			}
			echo '<tr><td><input type="checkbox" name="on[]" value="' . esc_attr( $id ) . '" ' . checked( $e->is_enabled(), true, false ) . '></td><td><b>' . esc_html( $row[1] ) . '</b></td><td><a target="_blank" href="' . esc_url( $prev( $id, true ) ) . '">' . esc_html__( 'New design', 'product-glide' ) . '</a>';
			if ( 'pg_shipped' !== $id ) {
				echo ' &middot; <a target="_blank" href="' . esc_url( $prev( $id, false ) ) . '">' . esc_html__( 'Current', 'product-glide' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Previews use a made-up order. Emails to you (new order, cancelled, failed) are not changed.', 'product-glide' ) . '</p></div>';
		echo '<p><button class="pg-btn pg-btn-primary" type="submit">' . esc_html__( 'Save', 'product-glide' ) . '</button></p></form>';
	}

	private static function text( $k, $label, $s, $type = 'text' ) {
		printf( '<div class="pg-field"><label for="pg-m-%1$s">%2$s</label><input type="%4$s" id="pg-m-%1$s" name="%1$s" value="%3$s"></div>', esc_attr( $k ), esc_html( $label ), esc_attr( $s[ $k ] ), esc_attr( $type ) );
	}

	private static function area( $k, $label, $s ) {
		printf( '<div class="pg-field"><label for="pg-m-%1$s">%2$s</label><textarea id="pg-m-%1$s" name="%1$s" rows="3">%3$s</textarea></div>', esc_attr( $k ), esc_html( $label ), esc_textarea( $s[ $k ] ) );
	}

	private static function check( $k, $label, $s ) {
		printf( '<div class="pg-field"><label class="pg-check"><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label></div>', esc_attr( $k ), checked( ! empty( $s[ $k ] ), true, false ), esc_html( $label ) );
	}

	private static function script() {
		?>
		<script>
		(function () {
			function run(btn, action, data, out) {
				var A = window.PGA;
				if (!A) { out.textContent = 'Reload the page and try again.'; return; }
				btn.classList.add('is-loading');
				out.textContent = '…';
				A.ajax(action, data).then(function (d) { out.textContent = d.message; out.style.color = '#166534'; })
					.catch(function (e) { out.textContent = e.message; out.style.color = '#b91c1c'; })
					.then(function () { btn.classList.remove('is-loading'); });
			}
			var p = document.getElementById('pg-mail-preset');
			if (p) {
				p.addEventListener('change', function () {
					var o = p.options[p.selectedIndex];
					if (!o.value) { return; }
					document.getElementById('pg-m-host').value = o.getAttribute('data-host');
					document.getElementById('pg-m-port').value = o.getAttribute('data-port');
					document.getElementById('pg-m-secure').value = o.getAttribute('data-secure');
				});
			}
			var t = document.getElementById('pg-mt-send');
			if (t) {
				t.addEventListener('click', function () { run(t, 'pg_mail_test', { to: document.getElementById('pg-mt-to').value }, document.getElementById('pg-mt-out')); });
			}
			var t2 = document.getElementById('pg-mt2-send');
			if (t2) {
				t2.addEventListener('click', function () { run(t2, 'pg_mail_test', { to: document.getElementById('pg-mt2-to').value, which: 'camp' }, document.getElementById('pg-mt2-out')); });
			}
			document.querySelectorAll('[data-camp-test]').forEach(function (b) {
				b.addEventListener('click', function () { run(b, 'pg_mail_camp_test', { id: b.getAttribute('data-camp-test'), to: document.getElementById('pg-ct-to').value }, document.getElementById('pg-ct-out')); });
			});
		})();
		</script>
		<?php
	}
}
