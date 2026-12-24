<?php
defined( 'ABSPATH' ) || exit;

/**
 * Email: sends every site email through your own mailbox (SMTP), keeps a log,
 * builds a customer list from orders and sends campaigns in small batches with
 * open / click / opt-in / unsubscribe tracking.
 *
 * Settings live in their own option `pg_mail`. Everything is off until set, so a
 * new site changes nothing.
 */
class PG_Mail {

	const OPT      = 'pg_mail';
	const CRON     = 'pg_mail_cron';
	const LOG_DAYS = 90;

	/** Context of the mail being sent right now (for the log). */
	private static $ctx = '';
	/** Which mailbox sends the mail being sent right now: 'main' or 'camp'. */
	private static $acct = 'main';
	/** Plain-text part for the campaign mail being sent right now. */
	private static $alt = '';
	/** Last PHPMailer error text (for the test button). */
	private static $last_error = '';
	private static $cache = null;

	public static function init() {
		add_action( 'phpmailer_init', array( __CLASS__, 'phpmailer' ), 99 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'log_ok' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'log_fail' ) );
		add_filter( 'woocommerce_mail_callback_params', array( __CLASS__, 'woo_ctx' ), 10, 2 );
		add_filter( 'woocommerce_email_footer_text', array( __CLASS__, 'woo_footer' ), 99 );
		add_filter( 'woocommerce_email_styles', array( __CLASS__, 'woo_styles' ), 99 );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'run_cron' ) );
		add_action( 'init', array( __CLASS__, 'endpoint' ), 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ), 20 );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'pg_five_minutes', self::CRON );
		}
	}

	public static function schedules( $s ) {
		$s['pg_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Every 5 minutes (Product Glide)' );
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'smtp_on'         => 0,
			'host'            => '',
			'port'            => 465,
			'secure'          => 'ssl',
			'user'            => '',
			'pass'            => '',
			'from_email'      => '',
			'from_name'       => get_bloginfo( 'name' ),
			'reply_to'        => '',
			'camp_on'         => 0,
			'camp_host'       => '',
			'camp_user'       => '',
			'camp_pass'       => '',
			'camp_from_email' => '',
			'camp_from_name'  => '',
			'camp_reply_to'   => '',
			'force_from'      => 1,
			'batch'           => 15,
			'daily_cap'       => 60,
			'track'           => 1,
			'auto_add'        => 1,
			'import_statuses' => array( 'completed' ),
			'footer_line'     => '',
			'unsub_title'     => 'আনসাবস্ক্রাইব',
			'unsub_text'      => 'আপনি আর আমাদের কাছ থেকে এই ধরনের মেইল পাবেন না। অর্ডারের মেইল আগের মতোই পাবেন।',
			'optin_title'     => 'ধন্যবাদ!',
			'optin_text'      => 'এখন থেকে আপনি আমাদের নিয়মিত মেইল পাবেন। যেকোনো সময় মেইলের নিচের লিংক থেকে বন্ধ করতে পারবেন।',
			'wc_polish'       => 0,
			'wc_footer'       => '',
			'wc_design'       => 0,
			'wc_lang'         => 'bn',
			'wc_cta_text'     => '',
			'wc_cta_button'   => '',
			'wc_cta_url'      => '',
			'wc_help_url'     => '',
			'secret'          => '',
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			$o = (array) get_option( self::OPT, array() );
			if ( empty( $o['secret'] ) ) {
				$o['secret'] = wp_generate_password( 40, false, false );
				update_option( self::OPT, $o, false );
			}
			self::$cache = wp_parse_args( $o, self::defaults() );
		}
		return self::$cache;
	}

	public static function get( $k ) {
		$a = self::all();
		return isset( $a[ $k ] ) ? $a[ $k ] : null;
	}

	public static function flush() {
		self::$cache = null;
	}

	/** SMTP presets for the settings screen. */
	public static function presets() {
		return array(
			'titan'     => array( 'label' => 'Titan Email (Hostinger)', 'host' => 'smtp.titan.email', 'port' => 465, 'secure' => 'ssl' ),
			'hostinger' => array( 'label' => 'Hostinger Email', 'host' => 'smtp.hostinger.com', 'port' => 465, 'secure' => 'ssl' ),
			'gmail'     => array( 'label' => 'Google Workspace / Gmail (app password)', 'host' => 'smtp.gmail.com', 'port' => 465, 'secure' => 'ssl' ),
			'zoho'      => array( 'label' => 'Zoho Mail', 'host' => 'smtp.zoho.com', 'port' => 465, 'secure' => 'ssl' ),
			'brevo'     => array( 'label' => 'Brevo', 'host' => 'smtp-relay.brevo.com', 'port' => 587, 'secure' => 'tls' ),
		);
	}

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . 'pg_mail_pass', true );
	}

	public static function encrypt( $plain ) {
		if ( '' === $plain ) {
			return '';
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 16 );
			$enc = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
			if ( false !== $enc ) {
				return 'e1:' . base64_encode( $iv . $enc ); // phpcs:ignore
			}
		}
		return 'b64:' . base64_encode( $plain ); // phpcs:ignore
	}

	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 === strpos( $stored, 'e1:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $stored, 3 ) ); // phpcs:ignore
			if ( strlen( $raw ) > 16 ) {
				$dec = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
				return false === $dec ? '' : $dec;
			}
			return '';
		}
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			return (string) base64_decode( substr( $stored, 4 ) ); // phpcs:ignore
		}
		return $stored;
	}

	/** True when SMTP is switched on and has everything it needs. */
	public static function smtp_ready() {
		$s = self::all();
		return ! empty( $s['smtp_on'] ) && $s['host'] && $s['user'] && $s['pass'] && is_email( self::from_email() );
	}

	public static function from_email() {
		$s = self::all();
		return $s['from_email'] ? $s['from_email'] : ( is_email( $s['user'] ) ? $s['user'] : '' );
	}

	public static function from_name() {
		$s = self::all();
		return $s['from_name'] ? $s['from_name'] : get_bloginfo( 'name' );
	}

	/**
	 * Server and sender for one mailbox. 'camp' is the separate campaign mailbox when it is
	 * switched on (server details left empty are taken from the main mailbox).
	 */
	public static function account( $which = 'main' ) {
		$s = self::all();
		if ( 'camp' === $which && ! empty( $s['camp_on'] ) ) {
			$user = $s['camp_user'];
			$from = $s['camp_from_email'] ? $s['camp_from_email'] : ( is_email( $user ) ? $user : '' );
			return array(
				'on'       => 1,
				'host'     => $s['camp_host'] ? $s['camp_host'] : $s['host'],
				'port'     => (int) $s['port'],
				'secure'   => $s['secure'],
				'user'     => $user,
				'pass'     => $s['camp_pass'],
				'from'     => $from,
				'name'     => $s['camp_from_name'] ? $s['camp_from_name'] : self::from_name(),
				'reply_to' => $s['camp_reply_to'],
			);
		}
		return array(
			'on'       => (int) $s['smtp_on'],
			'host'     => $s['host'],
			'port'     => (int) $s['port'],
			'secure'   => $s['secure'],
			'user'     => $s['user'],
			'pass'     => $s['pass'],
			'from'     => self::from_email(),
			'name'     => self::from_name(),
			'reply_to' => $s['reply_to'],
		);
	}

	private static function account_ready( array $a ) {
		return ! empty( $a['on'] ) && $a['host'] && $a['user'] && $a['pass'] && is_email( $a['from'] );
	}

	/** True when campaigns can be sent: the campaign mailbox if it is on, else the main one. */
	public static function camp_ready() {
		return self::account_ready( self::account( 'camp' ) );
	}

	public static function camp_from_email() {
		return self::account( 'camp' )['from'];
	}

	public static function save( array $in ) {
		$old = (array) get_option( self::OPT, array() );
		$new = wp_parse_args( $old, self::defaults() );
		foreach ( array( 'host', 'user', 'from_name', 'footer_line', 'unsub_title', 'optin_title', 'wc_footer', 'camp_host', 'camp_user', 'camp_from_name' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$new[ $k ] = sanitize_text_field( $in[ $k ] );
			}
		}
		foreach ( array( 'unsub_text', 'optin_text' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$new[ $k ] = sanitize_textarea_field( $in[ $k ] );
			}
		}
		foreach ( array( 'from_email', 'reply_to', 'camp_from_email', 'camp_reply_to' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$v         = sanitize_email( $in[ $k ] );
				$new[ $k ] = is_email( $v ) ? $v : '';
			}
		}
		if ( isset( $in['port'] ) ) {
			$new['port'] = min( 65535, max( 1, absint( $in['port'] ) ) );
		}
		if ( isset( $in['secure'] ) ) {
			$new['secure'] = in_array( $in['secure'], array( 'ssl', 'tls', '' ), true ) ? $in['secure'] : 'ssl';
		}
		if ( isset( $in['batch'] ) ) {
			$new['batch'] = min( 100, max( 1, absint( $in['batch'] ) ) );
		}
		if ( isset( $in['daily_cap'] ) ) {
			$new['daily_cap'] = min( 5000, max( 1, absint( $in['daily_cap'] ) ) );
		}
		foreach ( array( 'smtp_on', 'force_from', 'track', 'auto_add', 'wc_polish', 'camp_on' ) as $k ) {
			$new[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$ok_status = array_map(
			function ( $k ) {
				return substr( $k, 3 );
			},
			array_keys( wc_get_order_statuses() )
		);
		$new['import_statuses'] = isset( $in['import_statuses'] ) ? array_values( array_intersect( array_map( 'sanitize_key', (array) $in['import_statuses'] ), $ok_status ) ) : array();
		if ( isset( $in['pass'] ) && '' !== trim( $in['pass'] ) ) {
			$new['pass'] = self::encrypt( trim( $in['pass'] ) );
		}
		if ( ! empty( $in['clear_pass'] ) ) {
			$new['pass'] = '';
		}
		if ( isset( $in['camp_pass'] ) && '' !== trim( $in['camp_pass'] ) ) {
			$new['camp_pass'] = self::encrypt( trim( $in['camp_pass'] ) );
		}
		if ( ! empty( $in['clear_camp_pass'] ) ) {
			$new['camp_pass'] = '';
		}
		update_option( self::OPT, $new, false );
		self::flush();
	}

	/* ------------------------------------------------------------------ */
	/* Sending through SMTP                                                */
	/* ------------------------------------------------------------------ */

	public static function phpmailer( $m ) {
		$a = self::account( 'camp' === self::$acct ? 'camp' : 'main' );
		if ( ! self::account_ready( $a ) ) {
			return;
		}
		$s = self::all();
		$m->isSMTP();
		$m->Host        = $a['host'];
		$m->Port        = (int) $a['port'];
		$m->SMTPAuth    = true;
		$m->Username    = $a['user'];
		$m->Password    = self::decrypt( $a['pass'] );
		$m->SMTPSecure  = $a['secure'];
		$m->SMTPAutoTLS = 'tls' === $a['secure'];
		$m->Timeout     = 15;
		$smtp           = $m->getSMTPInstance();
		if ( $smtp ) {
			$smtp->Timelimit = 30; // Never wait on one server reply for more than 30 seconds.
		}
		$m->CharSet     = 'UTF-8';
		if ( ! empty( $s['force_from'] ) || 'camp' === self::$acct ) {
			$m->setFrom( $a['from'], $a['name'], false );
		}
		$m->Sender = $a['from'];
		if ( $a['reply_to'] && ! $m->getReplyToAddresses() ) {
			$m->addReplyTo( $a['reply_to'], $a['name'] );
		}
		if ( 'campaign' === self::$ctx && self::$alt ) {
			$m->AltBody = self::$alt;
		}
	}

	public static function woo_ctx( $params, $email ) {
		self::$ctx = 'woo:' . ( is_object( $email ) && isset( $email->id ) ? $email->id : 'email' );
		return $params;
	}

	public static function woo_footer( $text ) {
		$s = self::all();
		if ( ! empty( $s['wc_polish'] ) && '' !== trim( (string) $s['wc_footer'] ) ) {
			return $s['wc_footer'];
		}
		return $text;
	}

	public static function woo_styles( $css ) {
		if ( ! empty( self::all()['wc_polish'] ) ) {
			$css .= "\nbody, table, td, p, h1, h2, h3, a, span, div { font-family: 'Noto Sans Bengali', 'Hind Siliguri', 'Segoe UI', Roboto, Arial, sans-serif !important; }\n#template_footer #credit p { line-height: 1.6; }\n";
		}
		return $css;
	}

	/* ------------------------------------------------------------------ */
	/* Log                                                                 */
	/* ------------------------------------------------------------------ */

	private static function to_list( $to ) {
		$to = is_array( $to ) ? $to : explode( ',', (string) $to );
		return substr( implode( ', ', array_map( 'trim', $to ) ), 0, 190 );
	}

	private static function write_log( $to, $subject, $status, $error = '' ) {
		global $wpdb;
		$ctx = self::$ctx ? self::$ctx : 'site';
		if ( 0 === strpos( self::$ctx, 'woo:' ) ) {
			self::$ctx = '';
		}
		if ( 'campaign' === $ctx ) {
			return; // Campaign mails are counted in their own table.
		}
		$wpdb->insert(
			PG_Install::table( 'mail_log' ),
			array(
				'created_at' => current_time( 'mysql', true ),
				'context'    => substr( $ctx, 0, 60 ),
				'to_email'   => self::to_list( $to ),
				'subject'    => substr( wp_strip_all_tags( (string) $subject ), 0, 190 ),
				'status'     => $status,
				'via'        => self::account_ready( self::account( 'camp' === self::$acct ? 'camp' : 'main' ) ) ? 'smtp' : 'php',
				'error'      => substr( (string) $error, 0, 500 ),
			)
		);
	}

	public static function log_ok( $data ) {
		self::$last_error = '';
		self::write_log( isset( $data['to'] ) ? $data['to'] : '', isset( $data['subject'] ) ? $data['subject'] : '', 'sent' );
	}

	public static function log_fail( $err ) {
		$data             = is_wp_error( $err ) ? (array) $err->get_error_data() : array();
		self::$last_error = is_wp_error( $err ) ? $err->get_error_message() : 'Unknown error';
		self::write_log( isset( $data['to'] ) ? $data['to'] : '', isset( $data['subject'] ) ? $data['subject'] : '', 'failed', self::$last_error );
	}

	/** Send a test email from the main mailbox or the campaign mailbox ($which = 'camp'). Returns [ok, message]. */
	public static function send_test( $to, $which = 'main' ) {
		if ( ! is_email( $to ) ) {
			return array( false, __( 'Type a valid email address.', 'product-glide' ) );
		}
		$a                = self::account( $which );
		if ( 'camp' === $which && ! self::account_ready( $a ) ) {
			return array( false, self::not_ready_msg( $a ) );
		}
		self::$ctx        = 'test';
		self::$acct       = 'camp' === $which ? 'camp' : 'main';
		self::$last_error = '';
		$via              = self::account_ready( $a ) ? 'SMTP ' . $a['host'] . ' as ' . $a['from'] : 'PHP mail';
		$html             = self::wrap( '<p>' . esc_html__( 'This is a test email from Product Glide. If it reached your inbox (not spam), sending works.', 'product-glide' ) . '</p><p>' . esc_html( sprintf( 'Sent %s (Dhaka time) via %s.', PG_Helpers::bd_time( time() ), $via ) ) . '</p>', '', '' );
		$ok               = wp_mail( $to, $a['name'] . ' — test email' . ( 'camp' === $which ? ' (campaign mailbox)' : '' ), $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		self::$ctx        = '';
		self::$acct       = 'main';
		$key              = 'camp' === $which ? 'pg_mail_last_test_camp' : 'pg_mail_last_test';
		if ( $ok ) {
			update_option( $key, array( 'time' => time(), 'ok' => 1, 'to' => $to, 'msg' => '', 'from' => $a['from'] ), false );
			return array( true, __( 'Sent. Check the inbox (and the spam folder) of that address.', 'product-glide' ) );
		}
		$msg = self::explain_error( self::$last_error, $a );
		update_option( $key, array( 'time' => time(), 'ok' => 0, 'to' => $to, 'msg' => $msg, 'from' => $a['from'] ), false );
		return array( false, $msg ? $msg : __( 'Sending failed.', 'product-glide' ) );
	}

	/** Why a mailbox cannot send yet, in plain words. */
	private static function not_ready_msg( array $a ) {
		if ( empty( $a['user'] ) ) {
			return __( 'This mailbox has no address (username) yet.', 'product-glide' );
		}
		if ( empty( $a['pass'] ) ) {
			/* translators: %s: mailbox address */
			return sprintf( __( 'No password is saved for %s yet. Type it and press Save first.', 'product-glide' ), $a['user'] );
		}
		return __( 'This mailbox is not fully set up yet (server or From address missing).', 'product-glide' );
	}

	/** Turn a raw PHPMailer error into a message that says which mailbox failed and what to check. */
	public static function explain_error( $err, array $a ) {
		$err = (string) $err;
		if ( false !== stripos( $err, 'authenticate' ) ) {
			/* translators: 1: mailbox address, 2: server */
			return sprintf( __( 'Login failed for %1$s on %2$s: the mail server says this address and password do not match. Check that %1$s is a real mailbox (not an alias or forwarder), re-type its password here (or reset it at your email host) and press Save, then test again.', 'product-glide' ), $a['user'], $a['host'] );
		}
		if ( false !== stripos( $err, 'connect' ) ) {
			/* translators: 1: server, 2: port */
			return sprintf( __( 'Could not reach %1$s on port %2$d. Check the server and port.', 'product-glide' ), $a['host'], (int) $a['port'] );
		}
		if ( false !== stripos( $err, 'instantiate mail' ) ) {
			return __( 'This mailbox is not set up yet, so the server tried plain PHP mail, which this host does not allow. Save the mailbox password first.', 'product-glide' );
		}
		return $err;
	}

	/** Save only the Order emails tab (design switch, language, after-delivery box). */
	public static function save_woo( array $in ) {
		$o              = (array) get_option( self::OPT, array() );
		$o['wc_design'] = empty( $in['wc_design'] ) ? 0 : 1;
		$o['wc_lang']   = isset( $in['wc_lang'] ) && 'en' === $in['wc_lang'] ? 'en' : 'bn';
		foreach ( array( 'wc_cta_text', 'wc_cta_button' ) as $k ) {
			$o[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		}
		$o['wc_cta_url'] = isset( $in['wc_cta_url'] ) ? esc_url_raw( trim( $in['wc_cta_url'] ) ) : '';
		$o['wc_help_url'] = isset( $in['wc_help_url'] ) ? esc_url_raw( trim( $in['wc_help_url'] ) ) : '';
		update_option( self::OPT, $o, false );
		self::flush();
	}

	/* ------------------------------------------------------------------ */
	/* Database                                                            */
	/* ------------------------------------------------------------------ */

	public static function create_tables( $c ) {
		$log   = PG_Install::table( 'mail_log' );
		$cont  = PG_Install::table( 'mail_contacts' );
		$camp  = PG_Install::table( 'mail_campaigns' );
		$sends = PG_Install::table( 'mail_sends' );
		dbDelta(
			"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			context varchar(60) NOT NULL DEFAULT '',
			to_email varchar(190) NOT NULL DEFAULT '',
			subject varchar(190) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT '',
			via varchar(10) NOT NULL DEFAULT '',
			error varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY status (status)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$cont} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			name varchar(150) NOT NULL DEFAULT '',
			phone varchar(20) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'customer',
			source varchar(20) NOT NULL DEFAULT 'orders',
			orders_count int(11) NOT NULL DEFAULT 0,
			first_order datetime DEFAULT NULL,
			last_order datetime DEFAULT NULL,
			token varchar(40) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			subscribed_at datetime DEFAULT NULL,
			unsubscribed_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY status (status),
			KEY token (token)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$camp} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(190) NOT NULL DEFAULT '',
			subject varchar(190) NOT NULL DEFAULT '',
			preheader varchar(190) NOT NULL DEFAULT '',
			body longtext NULL,
			audience varchar(20) NOT NULL DEFAULT 'customers',
			style varchar(10) NOT NULL DEFAULT 'designed',
			status varchar(20) NOT NULL DEFAULT 'draft',
			last_error varchar(500) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			started_at datetime DEFAULT NULL,
			finished_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$sends} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) unsigned NOT NULL,
			contact_id bigint(20) unsigned NOT NULL,
			email varchar(190) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'queued',
			sent_at datetime DEFAULT NULL,
			opened_at datetime DEFAULT NULL,
			opens int(11) NOT NULL DEFAULT 0,
			clicked_at datetime DEFAULT NULL,
			clicks int(11) NOT NULL DEFAULT 0,
			error varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY camp_contact (campaign_id,contact_id),
			KEY status (status),
			KEY sent_at (sent_at)
			) {$c};"
		);
	}

	/* ------------------------------------------------------------------ */
	/* Contacts                                                            */
	/* ------------------------------------------------------------------ */

	public static function statuses() {
		return array(
			'customer'     => __( 'Customer (one-off mails only)', 'product-glide' ),
			'subscribed'   => __( 'Subscribed (regular mails)', 'product-glide' ),
			'unsubscribed' => __( 'Unsubscribed', 'product-glide' ),
			'bounced'      => __( 'Bounced / bad address', 'product-glide' ),
		);
	}

	/** Why an address should be skipped ('' = fine). */
	public static function bad_reason( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return 'invalid';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$typos = array( 'gamil.com', 'gmial.com', 'gmai.com', 'gmail.co', 'gmail.con', 'gmail.cm', 'gmaill.com', 'gnail.com', 'gmali.com', 'gmil.com', 'yahoo.con', 'yaho.com', 'yahooo.com', 'hotmial.com', 'hotmai.com', 'outlok.com' );
		if ( in_array( $domain, $typos, true ) ) {
			return 'typo';
		}
		$fake = array( 'example.com', 'example.org', 'test.com', 'email.com', 'mail.com', 'domain.com', 'mailinator.com', 'yopmail.com', 'tempmail.com', '10minutemail.com', 'guerrillamail.com' );
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$own  = preg_replace( '/^www\./', '', $own );
		if ( in_array( $domain, $fake, true ) || $domain === $own ) {
			return 'fake';
		}
		if ( preg_match( '/^(test|testing|asdf|abc|abcd|xyz|no-?reply|noemail|none|na|nai|demo|admin|user|customer|sample)\d*$/', $local ) ) {
			return 'fake';
		}
		if ( preg_match( '/^0?1[3-9]\d{8}$/', $local ) && 'gmail.com' !== $domain && 'yahoo.com' !== $domain ) {
			return 'fake';
		}
		return '';
	}

	private static function contacts_table() {
		return PG_Install::table( 'mail_contacts' );
	}

	/** Add or update one contact from an order. Never changes an existing status. */
	private static function upsert( $email, $name, $phone, $date, $count = 1, $is_full = false ) {
		global $wpdb;
		$t     = self::contacts_table();
		$email = strtolower( trim( $email ) );
		$now   = current_time( 'mysql', true );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, orders_count, first_order, last_order FROM {$t} WHERE email = %s", $email ) ); // phpcs:ignore
		if ( $row ) {
			$upd = array( 'updated_at' => $now );
			if ( $name ) {
				$upd['name'] = substr( $name, 0, 150 );
			}
			if ( $phone ) {
				$upd['phone'] = $phone;
			}
			if ( $is_full ) {
				$upd['orders_count'] = (int) $count;
			} elseif ( ! $row->last_order || $date > $row->last_order ) {
				$upd['orders_count'] = (int) $row->orders_count + 1;
			}
			if ( $date && ( ! $row->first_order || $date < $row->first_order ) ) {
				$upd['first_order'] = $date;
			}
			if ( $date && ( ! $row->last_order || $date > $row->last_order ) ) {
				$upd['last_order'] = $date;
			}
			$wpdb->update( $t, $upd, array( 'id' => $row->id ) );
			return 'updated';
		}
		$wpdb->insert(
			$t,
			array(
				'email'        => $email,
				'name'         => substr( (string) $name, 0, 150 ),
				'phone'        => (string) $phone,
				'status'       => 'customer',
				'source'       => 'orders',
				'orders_count' => max( 1, (int) $count ),
				'first_order'  => $date ? $date : null,
				'last_order'   => $date ? $date : null,
				'token'        => wp_generate_password( 32, false, false ),
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		return 'added';
	}

	/** Build / refresh the list from orders. Returns counts. */
	public static function import_from_orders() {
		global $wpdb;
		$statuses = (array) self::get( 'import_statuses' );
		$out      = array( 'orders' => 0, 'emails' => 0, 'added' => 0, 'updated' => 0, 'skipped' => array() );
		if ( ! $statuses ) {
			return $out;
		}
		$rows = array();
		if ( PG_Helpers::hpos() ) {
			$o    = $wpdb->prefix . 'wc_orders';
			$a    = $wpdb->prefix . 'wc_order_addresses';
			$in   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$args = array_map(
				function ( $s ) {
					return 'wc-' . $s;
				},
				$statuses
			);
			// phpcs:ignore WordPress.DB.PreparedSQL
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT LOWER(TRIM(o.billing_email)) email, COUNT(*) n, MIN(o.date_created_gmt) first_d, MAX(o.date_created_gmt) last_d, MAX(o.id) last_id FROM {$o} o WHERE o.type = 'shop_order' AND o.status IN ({$in}) AND o.billing_email <> '' GROUP BY LOWER(TRIM(o.billing_email))", $args ), ARRAY_A );
			foreach ( $rows as &$r ) {
				$ad          = $wpdb->get_row( $wpdb->prepare( "SELECT first_name, last_name, phone FROM {$a} WHERE order_id = %d AND address_type = 'billing'", $r['last_id'] ) ); // phpcs:ignore
				$r['name']   = $ad ? trim( $ad->first_name . ' ' . $ad->last_name ) : '';
				$r['phone']  = $ad ? PG_Helpers::bd_phone( $ad->phone ) : '';
			}
			unset( $r );
			$out['orders'] = array_sum( wp_list_pluck( $rows, 'n' ) );
		} else {
			$page = 1;
			$agg  = array();
			do {
				$orders = wc_get_orders( array( 'status' => $statuses, 'limit' => 200, 'paged' => $page, 'orderby' => 'date', 'order' => 'ASC', 'type' => 'shop_order' ) );
				foreach ( $orders as $order ) {
					$e = strtolower( trim( (string) $order->get_billing_email() ) );
					++$out['orders'];
					if ( '' === $e ) {
						continue;
					}
					$d = $order->get_date_created() ? gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) : null;
					if ( ! isset( $agg[ $e ] ) ) {
						$agg[ $e ] = array( 'email' => $e, 'n' => 0, 'first_d' => $d, 'last_d' => $d );
					}
					++$agg[ $e ]['n'];
					$agg[ $e ]['last_d'] = $d;
					$agg[ $e ]['name']   = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
					$agg[ $e ]['phone']  = PG_Helpers::bd_phone( $order->get_billing_phone() );
				}
				++$page;
			} while ( count( $orders ) === 200 );
			$rows = array_values( $agg );
		}
		foreach ( $rows as $r ) {
			$why = self::bad_reason( $r['email'] );
			if ( $why ) {
				$out['skipped'][ $why ] = ( isset( $out['skipped'][ $why ] ) ? $out['skipped'][ $why ] : 0 ) + 1;
				continue;
			}
			++$out['emails'];
			$res = self::upsert( $r['email'], $r['name'], $r['phone'], $r['first_d'], (int) $r['n'], true );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::contacts_table() . ' SET first_order = %s, last_order = %s WHERE email = %s', $r['first_d'], $r['last_d'], $r['email'] ) ); // phpcs:ignore
			++$out[ $res ];
		}
		update_option( 'pg_mail_last_import', array( 'time' => time(), 'result' => $out ), false );
		return $out;
	}

	/** New completed order: add the buyer to the list (as a customer, not subscribed). */
	public static function on_completed( $order_id ) {
		if ( empty( self::all()['auto_add'] ) || ! in_array( 'completed', (array) self::get( 'import_statuses' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$e = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( '' === $e || self::bad_reason( $e ) ) {
			return;
		}
		$d = $order->get_date_created() ? gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) : current_time( 'mysql', true );
		self::upsert( $e, trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ), PG_Helpers::bd_phone( $order->get_billing_phone() ), $d );
	}

	public static function contact_counts() {
		global $wpdb;
		$out = array_fill_keys( array_keys( self::statuses() ), 0 );
		foreach ( (array) $wpdb->get_results( 'SELECT status, COUNT(*) n FROM ' . self::contacts_table() . ' GROUP BY status' ) as $r ) { // phpcs:ignore
			$out[ $r->status ] = (int) $r->n;
		}
		return $out;
	}

	public static function set_status( $contact_id, $status ) {
		global $wpdb;
		if ( ! isset( self::statuses()[ $status ] ) ) {
			return false;
		}
		$now = current_time( 'mysql', true );
		$upd = array( 'status' => $status, 'updated_at' => $now );
		if ( 'subscribed' === $status ) {
			$upd['subscribed_at'] = $now;
		}
		if ( 'unsubscribed' === $status ) {
			$upd['unsubscribed_at'] = $now;
		}
		return false !== $wpdb->update( self::contacts_table(), $upd, array( 'id' => (int) $contact_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Campaigns                                                           */
	/* ------------------------------------------------------------------ */

	public static function audiences() {
		return array(
			'customers'  => __( 'Everyone who can get mail (customers + subscribed)', 'product-glide' ),
			'subscribed' => __( 'Only people who said yes to regular mails', 'product-glide' ),
		);
	}

	public static function audience_count( $audience ) {
		global $wpdb;
		$st = 'subscribed' === $audience ? "'subscribed'" : "'customer','subscribed'";
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::contacts_table() . " WHERE status IN ({$st})" ); // phpcs:ignore
	}

	public static function campaign( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . PG_Install::table( 'mail_campaigns' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore
	}

	public static function campaigns() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . PG_Install::table( 'mail_campaigns' ) . ' ORDER BY id DESC LIMIT 100' ); // phpcs:ignore
	}

	public static function campaign_stats( $id ) {
		global $wpdb;
		$s     = PG_Install::table( 'mail_sends' );
		$c     = self::contacts_table();
		$camp  = self::campaign( $id );
		$since = $camp && $camp->started_at ? $camp->started_at : '2000-01-01 00:00:00';
		$r     = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) total, SUM(status='queued') queued, SUM(status='sent') sent, SUM(status='failed') failed, SUM(status='skipped') skipped, SUM(opened_at IS NOT NULL) opened, SUM(clicked_at IS NOT NULL) clicked FROM {$s} WHERE campaign_id = %d", $id ), ARRAY_A ); // phpcs:ignore
		$cs    = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(c.status='subscribed' AND c.subscribed_at >= %s) optin, SUM(c.status='unsubscribed' AND c.unsubscribed_at >= %s) unsub FROM {$s} s JOIN {$c} c ON c.id = s.contact_id WHERE s.campaign_id = %d AND s.status = 'sent'", $since, $since, $id ), ARRAY_A ); // phpcs:ignore
		return array_map( 'intval', array_merge( (array) $r, (array) $cs ) );
	}

	public static function save_campaign( array $in, $id = 0 ) {
		global $wpdb;
		$t    = PG_Install::table( 'mail_campaigns' );
		$data = array(
			'title'     => sanitize_text_field( isset( $in['title'] ) ? $in['title'] : '' ),
			'subject'   => sanitize_text_field( isset( $in['subject'] ) ? $in['subject'] : '' ),
			'preheader' => sanitize_text_field( isset( $in['preheader'] ) ? $in['preheader'] : '' ),
			'body'      => wp_kses_post( isset( $in['body'] ) ? $in['body'] : '' ),
			'audience'  => isset( $in['audience'] ) && isset( self::audiences()[ $in['audience'] ] ) ? $in['audience'] : 'customers',
			'style'     => isset( $in['style'] ) && isset( self::styles()[ $in['style'] ] ) ? $in['style'] : 'designed',
		);
		if ( '' === $data['title'] ) {
			$data['title'] = $data['subject'] ? $data['subject'] : 'Campaign';
		}
		if ( $id ) {
			$c = self::campaign( $id );
			if ( ! $c || 'draft' !== $c->status ) {
				return 0;
			}
			$wpdb->update( $t, $data, array( 'id' => $id ) );
			return $id;
		}
		$data['status']     = 'draft';
		$data['created_at'] = current_time( 'mysql', true );
		$wpdb->insert( $t, $data );
		return (int) $wpdb->insert_id;
	}

	/** Queue the audience and start sending. Returns queued count. */
	public static function start_campaign( $id ) {
		global $wpdb;
		$c = self::campaign( $id );
		if ( ! $c || 'draft' !== $c->status || ! self::camp_ready() ) {
			return 0;
		}
		$st = 'subscribed' === $c->audience ? "'subscribed'" : "'customer','subscribed'";
		$s  = PG_Install::table( 'mail_sends' );
		$ct = self::contacts_table();
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$s} (campaign_id, contact_id, email, status) SELECT %d, id, email, 'queued' FROM {$ct} WHERE status IN ({$st}) ORDER BY last_order DESC", $id ) ); // phpcs:ignore
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$s} WHERE campaign_id = %d", $id ) ); // phpcs:ignore
		$wpdb->update( PG_Install::table( 'mail_campaigns' ), array( 'status' => 'sending', 'started_at' => current_time( 'mysql', true ), 'last_error' => '' ), array( 'id' => $id ) );
		return $n;
	}

	public static function set_campaign_status( $id, $status ) {
		global $wpdb;
		$c = self::campaign( $id );
		if ( ! $c ) {
			return;
		}
		$ok = array( 'sending' => array( 'paused' ), 'paused' => array( 'sending' ) );
		if ( isset( $ok[ $status ] ) && in_array( $c->status, $ok[ $status ], true ) ) {
			$wpdb->update( PG_Install::table( 'mail_campaigns' ), array( 'status' => $status, 'last_error' => '' ), array( 'id' => $id ) );
		}
	}

	public static function delete_campaign( $id ) {
		global $wpdb;
		$c = self::campaign( $id );
		if ( $c && in_array( $c->status, array( 'draft', 'done', 'paused' ), true ) ) {
			$wpdb->delete( PG_Install::table( 'mail_campaigns' ), array( 'id' => $id ) );
			$wpdb->delete( PG_Install::table( 'mail_sends' ), array( 'campaign_id' => $id ) );
		}
	}

	/** Campaign mails sent today (Dhaka day). */
	public static function sent_today() {
		global $wpdb;
		list( $from, $to ) = PG_Helpers::bd_day_bounds_utc();
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . PG_Install::table( 'mail_sends' ) . " WHERE status IN ('sent','failed') AND sent_at >= %s AND sent_at < %s", $from, $to ) ); // phpcs:ignore
	}

	public static function run_cron() {
		global $wpdb;
		if ( ! self::camp_ready() ) {
			return;
		}
		$ct  = PG_Install::table( 'mail_campaigns' );
		$cid = (int) $wpdb->get_var( "SELECT id FROM {$ct} WHERE status = 'sending' ORDER BY started_at ASC LIMIT 1" ); // phpcs:ignore
		if ( ! $cid ) {
			self::cleanup();
			return;
		}
		if ( get_transient( 'pg_mail_running' ) ) {
			return;
		}
		set_transient( 'pg_mail_running', 1, 4 * MINUTE_IN_SECONDS );
		self::send_batch( $cid );
		delete_transient( 'pg_mail_running' );
	}

	public static function send_batch( $cid, $limit = 0 ) {
		global $wpdb;
		$s     = self::all();
		$left  = max( 0, (int) $s['daily_cap'] - self::sent_today() );
		$limit = min( $limit ? $limit : (int) $s['batch'], $left );
		if ( $limit < 1 ) {
			return 0;
		}
		$c = self::campaign( $cid );
		if ( ! $c || 'sending' !== $c->status ) {
			return 0;
		}
		$st    = PG_Install::table( 'mail_sends' );
		$ctt   = self::contacts_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.contact_id, c.email, c.name, c.token, c.status cstatus FROM {$st} s JOIN {$ctt} c ON c.id = s.contact_id WHERE s.campaign_id = %d AND s.status = 'queued' ORDER BY s.id ASC LIMIT %d", $cid, $limit ) ); // phpcs:ignore
		if ( ! $rows ) {
			$wpdb->update( PG_Install::table( 'mail_campaigns' ), array( 'status' => 'done', 'finished_at' => current_time( 'mysql', true ) ), array( 'id' => $cid ) );
			return 0;
		}
		// A run that stopped mid-send leaves its row as 'sending': mark it failed, never retry
		// it, so nobody gets the same mail twice.
		$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET status = 'failed', error = 'Stopped while sending (server too slow); not retried to avoid a double mail.' WHERE campaign_id = %d AND status = 'sending' AND sent_at < %s", $cid, gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore
		$fails = 0;
		$sent  = 0;
		$t0    = time();
		foreach ( $rows as $r ) {
			if ( time() - $t0 > 60 ) {
				break; // Keep each run short; the next run picks up the rest.
			}
			$allowed = 'subscribed' === $c->audience ? array( 'subscribed' ) : array( 'customer', 'subscribed' );
			if ( ! in_array( $r->cstatus, $allowed, true ) ) {
				$wpdb->update( $st, array( 'status' => 'skipped', 'sent_at' => current_time( 'mysql', true ) ), array( 'id' => $r->id ) );
				continue;
			}
			$wpdb->update( $st, array( 'status' => 'sending', 'sent_at' => current_time( 'mysql', true ) ), array( 'id' => $r->id ) );
			list( $ok, $err ) = self::send_one( $c, $r );
			$wpdb->update( $st, array( 'status' => $ok ? 'sent' : 'failed', 'sent_at' => current_time( 'mysql', true ), 'error' => substr( (string) $err, 0, 500 ) ), array( 'id' => $r->id ) );
			if ( $ok ) {
				++$sent;
				$fails = 0;
			} else {
				++$fails;
				if ( $fails >= 3 ) {
					$wpdb->update( PG_Install::table( 'mail_campaigns' ), array( 'status' => 'paused', 'last_error' => substr( 'Paused after 3 failures in a row: ' . $err, 0, 500 ) ), array( 'id' => $cid ) );
					break;
				}
			}
		}
		return $sent;
	}

	/* ------------------------------------------------------------------ */
	/* Building one campaign mail                                          */
	/* ------------------------------------------------------------------ */

	private static function sig( $data ) {
		return substr( hash_hmac( 'sha256', $data, (string) self::get( 'secret' ) ), 0, 20 );
	}

	public static function link( $type, $args ) {
		return add_query_arg( array_merge( array( 'pg_mail' => $type ), $args ), home_url( '/' ) );
	}

	public static function unsub_url( $token, $send_id = 0 ) {
		return self::link( 'u', array( 't' => $token, 's' => (int) $send_id ) );
	}

	public static function optin_url( $token, $send_id = 0 ) {
		return self::link( 'y', array( 't' => $token, 's' => (int) $send_id ) );
	}

	private static function logo() {
		$info = class_exists( 'PG_Invoice' ) ? PG_Invoice::site_info() : array();
		return ! empty( $info['logo'] ) ? $info['logo'] : '';
	}

	/** First name without common prefixes such as Md., Mohammad, Mst. */
	public static function first_name( $name ) {
		$parts = preg_split( '/\s+/u', trim( (string) $name ) );
		$skip  = array( 'md', 'md.', 'mohammad', 'mohammed', 'muhammad', 'mohd', 'mst', 'mst.', 'mrs', 'mrs.', 'mr', 'mr.', 'ms', 'ms.', 'sk', 'sk.', 'dr', 'dr.', 'engr', 'engr.', 'মো.', 'মোঃ', 'মোহাম্মদ', 'মুহাম্মদ', 'মোসা.', 'মোছাঃ', 'মোসাম্মৎ' );
		foreach ( (array) $parts as $i => $p ) {
			if ( '' === $p ) {
				continue;
			}
			if ( in_array( function_exists( 'mb_strtolower' ) ? mb_strtolower( $p ) : strtolower( $p ), $skip, true ) && isset( $parts[ $i + 1 ] ) ) {
				continue;
			}
			return $p;
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* What each customer bought                                           */
	/* ------------------------------------------------------------------ */

	private static $books_cache = array();

	/**
	 * Products this email address bought in orders with the list statuses. Combos are
	 * opened into their books. Returns [ ['name','img','url'] ... ] newest first.
	 */
	public static function contact_books( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		if ( isset( self::$books_cache[ $email ] ) ) {
			return self::$books_cache[ $email ];
		}
		$statuses = (array) self::get( 'import_statuses' );
		$orders   = $statuses ? wc_get_orders( array( 'billing_email' => $email, 'status' => $statuses, 'limit' => 20, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ) ) : array();
		$ids      = array();
		$loose    = array();
		foreach ( $orders as $order ) {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$pid = (int) $item->get_product_id();
				$p   = $pid ? wc_get_product( $pid ) : null;
				if ( ! $p ) {
					$loose[ $item->get_name() ] = true;
					continue;
				}
				$parts = class_exists( 'PG_Combo' ) ? (array) PG_Combo::components( $p ) : array();
				if ( $parts ) {
					foreach ( array_keys( $parts ) as $cid ) {
						$ids[ (int) $cid ] = true;
					}
				} else {
					$ids[ $pid ] = true;
				}
			}
		}
		$out = array();
		foreach ( array_keys( $ids ) as $pid ) {
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$img   = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
			$out[] = array(
				'name' => wp_strip_all_tags( $p->get_name() ),
				'img'  => $img ? $img : '',
				'url'  => 'publish' === $p->get_status() && $p->is_visible() ? get_permalink( $pid ) : '',
			);
		}
		foreach ( array_keys( $loose ) as $name ) {
			$out[] = array( 'name' => wp_strip_all_tags( $name ), 'img' => '', 'url' => '' );
		}
		self::$books_cache[ $email ] = $out;
		return $out;
	}

	/** "A", "A ও B", "A, B ও C". */
	private static function join_names( array $names ) {
		$names = array_values( array_filter( array_map( 'trim', $names ) ) );
		if ( count( $names ) < 2 ) {
			return implode( '', $names );
		}
		$last = array_pop( $names );
		return implode( ', ', $names ) . ' ও ' . $last;
	}

	/** Book cards for the mail. */
	private static function books_html( array $books ) {
		if ( ! $books ) {
			return '';
		}
		$books = array_slice( $books, 0, 4 );
		$color = get_option( 'woocommerce_email_base_color', '#1e3a8a' );
		$html  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:4px 0 18px;border-collapse:separate;border-spacing:0 10px;">';
		foreach ( $books as $b ) {
			$img   = $b['img'] ? '<img src="' . esc_url( $b['img'] ) . '" width="64" height="64" alt="" style="display:block;width:64px;height:64px;border-radius:10px;object-fit:cover;border:0;">' : '<div style="width:64px;height:64px;border-radius:10px;background:#f3ece0;"></div>';
			$title = esc_html( $b['name'] );
			$link  = $b['url'] ? '<br><a href="' . esc_url( $b['url'] ) . '" style="font-size:13px;color:' . esc_attr( $color ) . ';text-decoration:none;">বইটির পাতা দেখুন &rsaquo;</a>' : '';
			$html .= '<tr><td width="76" style="padding:10px 0 10px 12px;background:#fbf8f2;border-radius:12px 0 0 12px;vertical-align:middle;">' . $img . '</td><td style="padding:10px 14px;background:#fbf8f2;border-radius:0 12px 12px 0;vertical-align:middle;font-size:16px;line-height:1.5;color:#1c1c1a;"><b>' . $title . '</b>' . $link . '</td></tr>';
		}
		return $html . '</table>';
	}

	/** Replace merge tags in a campaign text. $email = the contact's address (for {books}). */
	private static function merge( $text, $contact, $send_id, $plain = false ) {
		$name  = trim( (string) ( $contact ? $contact->name : '' ) );
		$first = self::first_name( $name );
		$tok   = $contact ? $contact->token : 'preview';
		$email = $contact && ! empty( $contact->email ) ? $contact->email : '';
		// {first_name|fallback}, {name|fallback}, {book_names|fallback}.
		$text = preg_replace_callback(
			'/\{(first_name|name|book_names)\|([^}]*)\}/u',
			function ( $m ) use ( $first, $name, $email ) {
				if ( 'book_names' === $m[1] ) {
					$v = self::join_names( wp_list_pluck( self::contact_books( $email ), 'name' ) );
				} else {
					$v = 'first_name' === $m[1] ? $first : $name;
				}
				return esc_html( '' !== $v ? $v : $m[2] );
			},
			$text
		);
		$map = array(
			'{name}'            => esc_html( $name ),
			'{first_name}'      => esc_html( $first ),
			'{brand}'           => esc_html( self::from_name() ),
			'{site_url}'        => esc_url( home_url( '/' ) ),
			'{optin_url}'       => esc_url( self::optin_url( $tok, $send_id ) ),
			'{unsubscribe_url}' => esc_url( self::unsub_url( $tok, $send_id ) ),
		);
		if ( false !== strpos( $text, '{book_names}' ) ) {
			$map['{book_names}'] = esc_html( self::join_names( wp_list_pluck( self::contact_books( $email ), 'name' ) ) );
		}
		if ( false !== strpos( $text, '{books}' ) ) {
			$books         = self::contact_books( $email );
			$map['{books}'] = $plain ? implode( "\n", array_map( function ( $b ) { return '- ' . $b['name']; }, $books ) ) : self::books_html( $books );
		}
		return strtr( $text, $map );
	}

	/** [[Button text|https://link]] becomes a coloured button. */
	private static function buttons( $text ) {
		$color = get_option( 'woocommerce_email_base_color', '#1e3a8a' );
		return preg_replace_callback(
			'/\[\[([^\]|]+)\|([^\]\s]+)\]\]/u',
			function ( $m ) use ( $color ) {
				return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '" style="display:inline-block;background:' . esc_attr( $color ) . ';color:#ffffff;padding:13px 26px;border-radius:999px;text-decoration:none;font-weight:700;font-size:16px;line-height:1.2;">' . esc_html( trim( $m[1] ) ) . '</a>';
			},
			$text
		);
	}

	private static function has_html( $body ) {
		return (bool) preg_match( '/<(p|div|table|br|h[1-6]|ul|ol)\b/i', $body );
	}

	/**
	 * Plain text into styled blocks (separated by an empty line):
	 * "# Heading", "> box text", a block holding only buttons, book cards, or a paragraph.
	 */
	private static function to_blocks( $body ) {
		$color  = get_option( 'woocommerce_email_base_color', '#1e3a8a' );
		$blocks = preg_split( "/\r?\n\s*\r?\n/", trim( str_replace( "\r", '', $body ) ) );
		$out    = '';
		foreach ( $blocks as $bl ) {
			$bl = preg_replace( '/^&gt;\s?/m', '> ', trim( $bl ) ); // The editor stores ">" as "&gt;".
			if ( '' === $bl ) {
				continue;
			}
			if ( 0 === strpos( $bl, '<table' ) ) {
				$out .= $bl;
				continue;
			}
			if ( 0 === strpos( $bl, '# ' ) ) {
				$out .= '<h1 style="margin:0 0 14px;font-size:24px;line-height:1.4;font-weight:700;color:#1c1c1a;">' . substr( $bl, 2 ) . '</h1>';
				continue;
			}
			if ( 0 === strpos( $bl, '> ' ) || 0 === strpos( $bl, '>' ) ) {
				$inner = preg_replace( '/^>\s?/m', '', $bl );
				$out  .= '<div style="margin:6px 0 20px;padding:16px 18px;background:#fbf8f2;border-left:4px solid ' . esc_attr( $color ) . ';border-radius:10px;font-size:15px;line-height:1.75;color:#2b2b28;">' . nl2br( $inner ) . '</div>';
				continue;
			}
			if ( preg_match( '/^(\s*<a [^>]+>[^<]*<\/a>\s*)+$/u', $bl ) ) {
				$out .= '<p style="margin:6px 0 22px;text-align:center;">' . $bl . '</p>';
				continue;
			}
			$out .= '<p style="margin:0 0 16px;">' . nl2br( make_clickable( $bl ) ) . '</p>';
		}
		return $out;
	}

	/** Rewrite links for click tracking. */
	private static function track_links( $html, $send_id ) {
		if ( ! $send_id || empty( self::all()['track'] ) ) {
			return $html;
		}
		return preg_replace_callback(
			'/href="(https?:\/\/[^"]+)"/i',
			function ( $m ) use ( $send_id ) {
				$url = html_entity_decode( $m[1] );
				if ( false !== strpos( $url, 'pg_mail=' ) ) {
					return $m[0]; // Opt-in / unsubscribe links are counted on their own.
				}
				$u = rtrim( strtr( base64_encode( $url ), '+/', '-_' ), '=' ); // phpcs:ignore
				return 'href="' . esc_url( self::link( 'c', array( 's' => $send_id, 'u' => $u, 'k' => self::sig( 'c' . $send_id . $url ) ) ) ) . '"';
			},
			$html
		);
	}

	/** The branded HTML frame around any message. */
	public static function wrap( $inner, $preheader = '', $unsub_url = '', $color = '' ) {
		$brand  = self::from_name();
		$logo   = self::logo();
		$footer = (string) self::get( 'footer_line' );
		$color  = $color ? $color : get_option( 'woocommerce_email_base_color', '#1e3a8a' );
		$font   = "'Noto Sans Bengali','Hind Siliguri','Segoe UI',Roboto,Arial,sans-serif";
		ob_start();
		?>
<!DOCTYPE html><html lang="bn"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light"><title><?php echo esc_html( $brand ); ?></title></head>
<body style="margin:0;padding:0;background:#f6f1e7;">
<?php if ( $preheader ) : ?><div style="display:none;max-height:0;overflow:hidden;opacity:0;"><?php echo esc_html( $preheader ); ?>&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;</div><?php endif; ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f1e7;"><tr><td align="center" style="padding:28px 12px 32px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;">
<tr><td style="padding:0 0 16px;text-align:center;">
<?php if ( $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $brand ); ?>" width="56" style="width:56px;max-width:56px;height:auto;border:0;border-radius:12px;"><?php endif; ?>
<div style="font-family:<?php echo esc_attr( $font ); ?>;font-size:15px;font-weight:700;color:#1c1c1a;margin-top:6px;letter-spacing:.2px;"><?php echo esc_html( $brand ); ?></div>
</td></tr>
<tr><td style="background:#ffffff;border-radius:18px;border:1px solid #ece3d3;overflow:hidden;">
<div style="height:5px;background:<?php echo esc_attr( $color ); ?>;border-radius:18px 18px 0 0;line-height:5px;font-size:0;">&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:30px 32px 28px;font-family:<?php echo esc_attr( $font ); ?>;font-size:16px;line-height:1.8;color:#2b2b28;">
<?php echo $inner; // phpcs:ignore -- built from sanitized campaign content. ?>
</td></tr></table>
</td></tr>
<tr><td style="padding:20px 24px 0;font-family:<?php echo esc_attr( $font ); ?>;font-size:12px;line-height:1.7;color:#8a8478;text-align:center;">
<?php echo esc_html( $footer ? $footer : $brand ); ?><br>
<a href="<?php echo esc_url( home_url( '/' ) ); ?>" style="color:#8a8478;text-decoration:none;"><?php echo esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></a>
<?php if ( $unsub_url ) : ?> &nbsp;·&nbsp; <a href="<?php echo esc_url( $unsub_url ); ?>" style="color:#8a8478;"><?php echo esc_html( 'আর মেইল চাই না' ); ?></a><?php endif; ?>
</td></tr></table>
</td></tr></table>
</body></html>
		<?php
		return ob_get_clean();
	}

	/** How a campaign looks: a designed card, or a plain personal letter (lands in Gmail's Primary tab more often). */
	public static function styles() {
		return array(
			'designed' => __( 'Designed card (logo, book pictures, buttons)', 'product-glide' ),
			'letter'   => __( 'Plain letter (looks like a personal email)', 'product-glide' ),
		);
	}

	/** Plain-letter body: paragraphs and simple links only, no colours, pictures or boxes. */
	private static function letter_blocks( $body ) {
		$body   = preg_replace_callback(
			'/\[\[([^\]|]+)\|([^\]\s]+)\]\]/u',
			function ( $m ) {
				return '<a href="' . esc_url( html_entity_decode( $m[2] ) ) . '">' . esc_html( trim( $m[1] ) ) . '</a>';
			},
			$body
		);
		$blocks = preg_split( "/\r?\n\s*\r?\n/", trim( str_replace( "\r", '', $body ) ) );
		$out    = '';
		foreach ( $blocks as $bl ) {
			$bl = preg_replace( '/^(#\s+|&gt;\s?|>\s?)/m', '', trim( $bl ) );
			if ( '' === $bl ) {
				continue;
			}
			$out .= '<p style="margin:0 0 14px;">' . nl2br( make_clickable( $bl ) ) . '</p>';
		}
		return $out;
	}

	/** The plain frame for a letter-style campaign. */
	private static function wrap_letter( $inner, $unsub_url = '' ) {
		$html  = '<!DOCTYPE html><html lang="bn"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>';
		$html .= '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#222222;max-width:600px;">' . $inner . '</div>';
		if ( $unsub_url ) {
			$html .= '<p style="font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#888888;margin:28px 0 0;">' . esc_html( 'আর মেইল না চাইলে' ) . ' <a href="' . esc_url( $unsub_url ) . '" style="color:#888888;">' . esc_html( 'এখানে চাপুন' ) . '</a>।</p>';
		}
		return $html . '</body></html>';
	}

	/** Full HTML for one recipient (or a preview when $contact is null). */
	public static function render_campaign( $c, $contact = null, $send_id = 0 ) {
		$tok   = $contact ? $contact->token : 'preview';
		if ( isset( $c->style ) && 'letter' === $c->style ) {
			$inner = self::letter_blocks( self::merge( (string) $c->body, $contact, $send_id, true ) );
			$inner = self::track_links( $inner, $send_id );
			if ( $send_id && ! empty( self::all()['track'] ) ) {
				$inner .= '<img src="' . esc_url( self::link( 'o', array( 's' => $send_id, 'k' => self::sig( 'o' . $send_id ) ) ) ) . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;">';
			}
			return self::wrap_letter( $inner, self::unsub_url( $tok, $send_id ) );
		}
		$raw   = (string) $c->body;
		$body  = self::buttons( self::merge( $raw, $contact, $send_id ) );
		$inner = self::has_html( $raw ) ? $body : self::to_blocks( $body );
		$inner = self::track_links( $inner, $send_id );
		if ( $send_id && ! empty( self::all()['track'] ) ) {
			$inner .= '<img src="' . esc_url( self::link( 'o', array( 's' => $send_id, 'k' => self::sig( 'o' . $send_id ) ) ) ) . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px;">';
		}
		return self::wrap( $inner, self::merge( (string) $c->preheader, $contact, $send_id, true ), self::unsub_url( $tok, $send_id ) );
	}

	private static function plain( $c, $contact, $send_id ) {
		$text = self::merge( (string) $c->body, $contact, $send_id, true );
		$text = preg_replace( '/\[\[([^\]|]+)\|([^\]\s]+)\]\]/u', '$1: $2', $text );
		$text = preg_replace( '/^#\s+/m', '', $text );
		$text = preg_replace( '/^(>|&gt;)\s?/m', '', $text );
		$text = preg_replace( '/<a\s[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/is', '$2 ($1)', $text );
		$text = html_entity_decode( wp_strip_all_tags( str_replace( array( '<br>', '<br/>', '<br />', '</p>' ), "\n", $text ) ) );
		return trim( $text ) . "\n\n--\n" . self::from_name() . ' · ' . home_url( '/' ) . "\n" . __( 'Unsubscribe', 'product-glide' ) . ': ' . self::unsub_url( $contact->token, $send_id );
	}

	/** Send one campaign mail. Returns [ok, error]. */
	public static function send_one( $c, $r, $to_override = '' ) {
		$contact = (object) array( 'name' => $r->name, 'token' => $r->token, 'email' => isset( $r->email ) ? $r->email : '' );
		$send_id = $to_override ? 0 : (int) $r->id;
		$to      = $to_override ? $to_override : $r->email;
		$html    = self::render_campaign( $c, $contact, $send_id );
		$unsub   = self::unsub_url( $r->token, $send_id );
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'List-Unsubscribe: <' . add_query_arg( 'one', 1, $unsub ) . '>, <mailto:' . self::camp_from_email() . '?subject=unsubscribe>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
		$a = self::account( 'camp' );
		if ( ! self::account_ready( $a ) ) {
			return array( false, self::not_ready_msg( $a ) );
		}
		self::$ctx        = $to_override ? 'test' : 'campaign';
		self::$acct       = 'camp';
		self::$alt        = self::plain( $c, $contact, $send_id );
		self::$last_error = '';
		$ok               = wp_mail( $to, html_entity_decode( self::merge( (string) $c->subject, $contact, $send_id, true ) ), $html, $headers );
		self::$ctx        = '';
		self::$acct       = 'main';
		self::$alt        = '';
		return array( (bool) $ok, $ok ? '' : ( self::$last_error ? self::explain_error( self::$last_error, $a ) : 'wp_mail returned false' ) );
	}

	/** A real contact for previews and tests: that address if it is on the list, else the one with most orders. */
	public static function sample_contact( $email = '', $id = 0 ) {
		global $wpdb;
		$t = self::contacts_table();
		if ( $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore
		} elseif ( $email ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE email = %s", strtolower( $email ) ) ); // phpcs:ignore
		} else {
			$row = $wpdb->get_row( "SELECT * FROM {$t} WHERE status IN ('customer','subscribed') ORDER BY RAND() LIMIT 1" ); // phpcs:ignore
		}
		return $row ? $row : null;
	}

	/** Send a campaign test to one address (does not count in stats). Uses a real customer's books. */
	public static function test_campaign( $id, $to, $contact_id = 0 ) {
		$c = self::campaign( $id );
		if ( ! $c || ! is_email( $to ) ) {
			return array( false, __( 'Pick a campaign and type a valid email.', 'product-glide' ) );
		}
		$row  = self::sample_contact( $contact_id ? '' : $to, $contact_id );
		$row  = $row ? $row : self::sample_contact();
		$fake = (object) array( 'id' => 0, 'name' => $row ? $row->name : wp_get_current_user()->display_name, 'token' => 'preview', 'email' => $row ? $row->email : '' );
		return self::send_one( $c, $fake, $to );
	}

	/* ------------------------------------------------------------------ */
	/* Public links: open pixel, click, opt-in, unsubscribe                */
	/* ------------------------------------------------------------------ */

	public static function endpoint() {
		if ( empty( $_GET['pg_mail'] ) ) { // phpcs:ignore
			return;
		}
		global $wpdb;
		do_action( 'litespeed_control_set_nocache', 'product glide mail link' );
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		}
		$type = sanitize_key( wp_unslash( $_GET['pg_mail'] ) ); // phpcs:ignore
		$sid  = isset( $_GET['s'] ) ? absint( $_GET['s'] ) : 0; // phpcs:ignore
		$st   = PG_Install::table( 'mail_sends' );
		$now  = current_time( 'mysql', true );

		if ( 'o' === $type ) {
			$k = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore
			if ( $sid && hash_equals( self::sig( 'o' . $sid ), $k ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET opens = opens + 1, opened_at = IFNULL(opened_at, %s) WHERE id = %d", $now, $sid ) ); // phpcs:ignore
			}
			nocache_headers();
			header( 'Content-Type: image/gif' );
			echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore
			exit;
		}

		if ( 'c' === $type ) {
			$u   = isset( $_GET['u'] ) ? sanitize_text_field( wp_unslash( $_GET['u'] ) ) : ''; // phpcs:ignore
			$url = (string) base64_decode( strtr( $u, '-_', '+/' ) ); // phpcs:ignore
			$k   = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore
			if ( ! $sid || ! preg_match( '#^https?://#i', $url ) || ! hash_equals( self::sig( 'c' . $sid . $url ), $k ) ) {
				wp_safe_redirect( home_url( '/' ) );
				exit;
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET clicks = clicks + 1, clicked_at = IFNULL(clicked_at, %s), opened_at = IFNULL(opened_at, %s) WHERE id = %d", $now, $now, $sid ) ); // phpcs:ignore
			wp_redirect( $url ); // phpcs:ignore -- signed link from our own mail.
			exit;
		}

		if ( 'u' === $type || 'y' === $type ) {
			$tok = isset( $_GET['t'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore
			$row = $tok && 'preview' !== $tok ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, email, status FROM ' . self::contacts_table() . ' WHERE token = %s', $tok ) ) : null; // phpcs:ignore
			$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
			if ( $sid && $row ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$st} SET clicked_at = IFNULL(clicked_at, %s), opened_at = IFNULL(opened_at, %s) WHERE id = %d AND contact_id = %d", $now, $now, $sid, $row->id ) ); // phpcs:ignore
			}
			if ( 'preview' === $tok ) {
				self::page( 'u' === $type ? self::get( 'unsub_title' ) : self::get( 'optin_title' ), __( 'This is a preview link. Real mails carry a personal link.', 'product-glide' ) );
			}
			if ( ! $row ) {
				self::page( __( 'Link not valid', 'product-glide' ), __( 'This link is old or incomplete.', 'product-glide' ) );
			}
			if ( 'u' === $type ) {
				if ( $is_post ) {
					if ( 'unsubscribed' !== $row->status ) {
						self::set_status( $row->id, 'unsubscribed' );
					}
					if ( ! empty( $_GET['one'] ) ) { // phpcs:ignore -- RFC 8058 one-click.
						status_header( 200 );
						exit;
					}
					self::page( self::get( 'unsub_title' ), self::get( 'unsub_text' ) );
				}
				self::page( self::get( 'unsub_title' ), sprintf( /* translators: email */ __( 'Stop mails to %s?', 'product-glide' ), $row->email ), __( 'Yes, unsubscribe', 'product-glide' ) . ' / হ্যাঁ, আনসাবস্ক্রাইব করুন' );
			}
			// Opt-in.
			if ( $is_post ) {
				if ( 'bounced' !== $row->status ) {
					self::set_status( $row->id, 'subscribed' );
				}
				self::page( self::get( 'optin_title' ), self::get( 'optin_text' ) );
			}
			if ( 'subscribed' === $row->status ) {
				self::page( self::get( 'optin_title' ), self::get( 'optin_text' ) );
			}
			self::page( self::from_name(), sprintf( /* translators: email */ __( 'Get regular mails at %s?', 'product-glide' ), $row->email ), 'হ্যাঁ, মেইল পেতে চাই' );
		}
	}

	/** A small standalone page; with $button it shows a confirm form that posts to the same link. */
	private static function page( $title, $text, $button = '' ) {
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		$logo  = self::logo();
		$color = get_option( 'woocommerce_email_base_color', '#1e3a8a' );
		echo '<!DOCTYPE html><html lang="bn"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title></head>';
		echo '<body style="margin:0;background:#f4f1ea;font-family:\'Noto Sans Bengali\',\'Hind Siliguri\',Arial,sans-serif;color:#1c1c1a;"><div style="max-width:460px;margin:60px auto;background:#fff;border-radius:14px;padding:32px 28px;text-align:center;border-top:4px solid ' . esc_attr( $color ) . ';">';
		if ( $logo ) {
			echo '<img src="' . esc_url( $logo ) . '" alt="" style="max-height:56px;max-width:200px;margin-bottom:14px;">';
		}
		echo '<h1 style="font-size:22px;margin:0 0 10px;">' . esc_html( $title ) . '</h1><p style="font-size:16px;line-height:1.7;margin:0 0 18px;">' . nl2br( esc_html( $text ) ) . '</p>';
		if ( $button ) {
			echo '<form method="post"><button type="submit" style="background:' . esc_attr( $color ) . ';color:#fff;border:0;border-radius:10px;padding:12px 22px;font-size:16px;font-family:inherit;cursor:pointer;">' . esc_html( $button ) . '</button></form>';
		}
		echo '<p style="margin-top:22px;"><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#555;">' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a></p></div></body></html>';
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Health check + housekeeping                                         */
	/* ------------------------------------------------------------------ */

	/** SPF / DKIM / DMARC for the sending domain, read from public DNS. */
	public static function dns_check() {
		$from = self::from_email();
		$dom  = $from ? substr( strrchr( $from, '@' ), 1 ) : preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out  = array( 'domain' => $dom, 'mx' => array(), 'spf' => '', 'dkim' => array(), 'dmarc' => '' );
		if ( ! function_exists( 'dns_get_record' ) || ! $dom ) {
			return $out;
		}
		$cached = get_transient( 'pg_mail_dns_' . md5( $dom ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		foreach ( (array) @dns_get_record( $dom, DNS_MX ) as $r ) { // phpcs:ignore
			if ( ! empty( $r['target'] ) ) {
				$out['mx'][] = $r['target'];
			}
		}
		foreach ( (array) @dns_get_record( $dom, DNS_TXT ) as $r ) { // phpcs:ignore
			$t = isset( $r['txt'] ) ? $r['txt'] : '';
			if ( 0 === stripos( $t, 'v=spf1' ) ) {
				$out['spf'] = $t;
			}
		}
		foreach ( array( 'titan1', 'hostingermail1', 'hostingermail2', 'default', 'google', 'zmail', 'mail', 's1', 'k1' ) as $sel ) {
			foreach ( (array) @dns_get_record( $sel . '._domainkey.' . $dom, DNS_TXT ) as $r ) { // phpcs:ignore
				if ( ! empty( $r['txt'] ) && false !== stripos( $r['txt'], 'p=' ) ) {
					$out['dkim'][] = $sel;
					break;
				}
			}
		}
		foreach ( (array) @dns_get_record( '_dmarc.' . $dom, DNS_TXT ) as $r ) { // phpcs:ignore
			if ( ! empty( $r['txt'] ) && 0 === stripos( $r['txt'], 'v=DMARC1' ) ) {
				$out['dmarc'] = $r['txt'];
			}
		}
		set_transient( 'pg_mail_dns_' . md5( $dom ), $out, HOUR_IN_SECONDS );
		return $out;
	}

	public static function log_counts( $days = 30 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT status, via, COUNT(*) n FROM ' . PG_Install::table( 'mail_log' ) . ' WHERE created_at >= %s GROUP BY status, via', $since ) ); // phpcs:ignore
		$out   = array( 'sent' => 0, 'failed' => 0, 'smtp' => 0, 'php' => 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r->status ] = ( isset( $out[ $r->status ] ) ? $out[ $r->status ] : 0 ) + (int) $r->n;
			$out[ $r->via ]    = ( isset( $out[ $r->via ] ) ? $out[ $r->via ] : 0 ) + (int) $r->n;
		}
		return $out;
	}

	public static function cleanup() {
		global $wpdb;
		if ( get_transient( 'pg_mail_cleaned' ) ) {
			return;
		}
		set_transient( 'pg_mail_cleaned', 1, DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . PG_Install::table( 'mail_log' ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - self::LOG_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}
}
