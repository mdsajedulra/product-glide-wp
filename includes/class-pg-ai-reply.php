<?php
/**
 * AI auto-reply link for WhatsApp.
 *
 * Product Glide keeps the WhatsApp number and its inbox. When the link is on, each customer message
 * is passed to an outside AI reply service (for example a Mozhu Auto Reply app), which answers by
 * asking this site to send the text. Replies a person sends from the inbox are passed on too, so the
 * AI stays quiet for that customer for a while. Both sides sign every call with a shared secret.
 *
 * Settings → WhatsApp → AI auto-reply: turn it on, paste the service address, copy the secret.
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

class PG_AI_Reply {

	const NS     = 'pg/v1';
	const OPTION = 'pg_ai_secret';

	public static function init() {
		add_action( 'pg_wa_incoming', array( __CLASS__, 'forward' ), 20, 3 );
		add_action( 'pg_wa_manual_reply', array( __CLASS__, 'human' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function on() {
		return (int) PG_Settings::get( 'ai_reply_on', 0 ) && '' !== self::url() && PG_WhatsApp::configured();
	}

	public static function url() {
		$u = (string) PG_Settings::get( 'ai_reply_url', '' );
		return 0 === strpos( $u, 'https://' ) ? $u : '';
	}

	/** The shared secret, made once per site. Shown in the settings to copy into the AI service. */
	public static function secret() {
		$s = (string) get_option( self::OPTION, '' );
		if ( strlen( $s ) < 32 ) {
			$s = wp_generate_password( 48, false, false );
			update_option( self::OPTION, $s, false );
		}
		return $s;
	}

	public static function sign( $data ) {
		return 'sha256=' . hash_hmac( 'sha256', $data, self::secret() );
	}

	private static function post( array $payload ) {
		$payload['site'] = home_url();
		$payload['ts']   = time();
		$raw             = wp_json_encode( $payload );
		// Not waiting for the answer keeps Meta's webhook call fast; the AI replies through /send.
		wp_remote_post(
			self::url(),
			array(
				'timeout'  => 3,
				'blocking' => false,
				'headers'  => array(
					'Content-Type'   => 'application/json',
					'X-PG-Signature' => self::sign( $raw ),
				),
				'body'     => $raw,
			)
		);
	}

	/** A customer message arrived (runs after the order-confirmation handler). */
	public static function forward( $key, $type, $body ) {
		if ( ! self::on() || in_array( $type, array( 'reaction', 'sticker' ), true ) ) {
			return;
		}
		// Yes / no / send-now answers about an open order are handled by Product Glide itself.
		$kind = PG_Confirm::classify( $body );
		if ( 'other' !== $kind ) {
			$all = PG_Confirm::phone_orders( $key );
			if ( $all['open'] || $all['resched'] || $all['failed'] ) {
				return;
			}
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT wa_mid, media_id, mime FROM ' . PG_WA_Inbox::t_msg() . " WHERE phone = %s AND direction = 'in' ORDER BY id DESC LIMIT 1", $key ) ); // phpcs:ignore
		$contact = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . PG_WA_Inbox::t_contact() . ' WHERE phone = %s', $key ) ); // phpcs:ignore
		self::post(
			array(
				'event'    => 'message',
				'phone'    => $key,
				'name'     => $contact ? $contact : '',
				'type'     => $type,
				'text'     => (string) $body,
				'media_id' => $row && $row->media_id ? $row->media_id : '',
				'mime'     => $row && $row->mime ? $row->mime : '',
				'msg_id'   => $row && $row->wa_mid ? $row->wa_mid : '',
			)
		);
	}

	/** A person replied from the inbox: tell the AI service so it stays quiet for this customer. */
	public static function human( $key, $text ) {
		if ( ! self::on() ) {
			return;
		}
		self::post(
			array(
				'event' => 'human',
				'phone' => $key,
				'text'  => (string) $text,
			)
		);
	}

	public static function routes() {
		foreach ( array( 'ping', 'send' ) as $r ) {
			register_rest_route(
				self::NS,
				'/ai/' . $r,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'rest_' . $r ),
					'permission_callback' => array( __CLASS__, 'signed_body' ),
				)
			);
		}
		register_rest_route(
			self::NS,
			'/ai/media',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_media' ),
				'permission_callback' => array( __CLASS__, 'signed_media' ),
			)
		);
	}

	public static function signed_body( WP_REST_Request $req ) {
		if ( ! (int) PG_Settings::get( 'ai_reply_on', 0 ) ) {
			return new WP_Error( 'pg_ai_off', 'AI auto-reply is off in Product Glide.', array( 'status' => 403 ) );
		}
		$raw = $req->get_body();
		$sig = (string) $req->get_header( 'x_pg_signature' );
		$b   = json_decode( $raw, true );
		$ts  = is_array( $b ) && isset( $b['ts'] ) ? (int) $b['ts'] : 0;
		if ( ! $sig || ! hash_equals( self::sign( $raw ), $sig ) || abs( time() - $ts ) > 600 ) {
			return new WP_Error( 'pg_ai_sig', 'Bad signature.', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function signed_media( WP_REST_Request $req ) {
		if ( ! (int) PG_Settings::get( 'ai_reply_on', 0 ) ) {
			return new WP_Error( 'pg_ai_off', 'AI auto-reply is off in Product Glide.', array( 'status' => 403 ) );
		}
		$id  = (string) $req->get_param( 'id' );
		$ts  = (int) $req->get_param( 'ts' );
		$sig = (string) $req->get_header( 'x_pg_signature' );
		if ( '' === $id || ! $sig || ! hash_equals( self::sign( 'media:' . $id . ':' . $ts ), $sig ) || abs( time() - $ts ) > 600 ) {
			return new WP_Error( 'pg_ai_sig', 'Bad signature.', array( 'status' => 401 ) );
		}
		return true;
	}

	public static function rest_ping() {
		return new WP_REST_Response( array( 'ok' => true, 'whatsapp' => PG_WhatsApp::configured() ), 200 );
	}

	/** Send the AI's answer as a WhatsApp text (only inside the customer's 24-hour window). */
	public static function rest_send( WP_REST_Request $req ) {
		$b    = json_decode( $req->get_body(), true );
		$key  = PG_WA_Inbox::key( isset( $b['phone'] ) ? $b['phone'] : '' );
		$text = trim( isset( $b['text'] ) ? (string) $b['text'] : '' );
		if ( '' === $key || '' === $text ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'phone and text are needed' ), 400 );
		}
		if ( ! PG_WA_Inbox::window_left( $key ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'The 24-hour reply window is closed' ), 409 );
		}
		$res = PG_WA_Inbox::send_text( $key, mb_substr( $text, 0, 4000 ) );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => $res->get_error_message() ), 502 );
		}
		return new WP_REST_Response( array( 'ok' => true, 'id' => isset( $res['messages'][0]['id'] ) ? $res['messages'][0]['id'] : '' ), 200 );
	}

	/** Stream a customer's picture or voice clip to the AI service (Meta media needs the token). */
	public static function rest_media( WP_REST_Request $req ) {
		$id   = (string) $req->get_param( 'id' );
		$info = PG_WhatsApp::api( 'GET', rawurlencode( $id ) );
		if ( is_wp_error( $info ) || empty( $info['url'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'media not found' ), 404 );
		}
		$res = wp_remote_get( $info['url'], array( 'timeout' => 40, 'headers' => array( 'Authorization' => 'Bearer ' . PG_Settings::get( 'wa_token', '' ) ) ) );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'download failed' ), 502 );
		}
		$mime = ! empty( $info['mime_type'] ) ? $info['mime_type'] : wp_remote_retrieve_header( $res, 'content-type' );
		header( 'Content-Type: ' . preg_replace( '/[^\w\/\.\-\+;= ]/', '', $mime ) );
		header( 'Cache-Control: no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_remote_retrieve_body( $res ); // phpcs:ignore -- binary media
		exit;
	}
}
