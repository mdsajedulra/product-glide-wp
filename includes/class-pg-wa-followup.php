<?php
defined( 'ABSPATH' ) || exit;

/**
 * Post-delivery WhatsApp follow-ups (help to start, review request, next step).
 *
 * Each follow-up is an approved Meta template mapped to a trigger (fu_start, fu_review, fu_next).
 * Word lessons rotate per customer: a phone number never gets the same lesson twice, and different
 * customers start at different lessons. Lessons live in the option `pg_fu_lessons`
 * (array of lessons, each = array of [ word, pronunciation, meaning ]), so any shop can use its own set.
 */
class PG_WA_Followup {

	const STEPS = array(
		'start'  => 'fu_start',
		'review' => 'fu_review',
		'next'   => 'fu_next',
	);

	/** Values for the template variables word1..word3 while one message is being sent. */
	public static $ctx = array();

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 30, 4 );
		add_action( 'pg_wa_cron', array( __CLASS__, 'cron' ), 20 );
		add_filter( 'pg_wa_vars', array( __CLASS__, 'vars' ), 10, 2 );
	}

	/** Days after delivery for each step (Settings keys fu_start_days, fu_review_days, fu_next_days). */
	public static function days( $step ) {
		$def = array( 'start' => 2, 'review' => 7, 'next' => 30 );
		return max( 0, (float) PG_Settings::get( 'fu_' . $step . '_days', $def[ $step ] ) );
	}

	public static function lessons() {
		$l = get_option( 'pg_fu_lessons', null );
		if ( is_array( $l ) && $l ) {
			return array_values( $l );
		}
		return self::default_lessons();
	}

	public static function default_lessons() {
		return array(
			array( array( '不客气', 'পু খো ছি', 'ধন্যবাদের জবাবে বলা হয়' ), array( '对不起', 'তুই পু ছি', 'দুঃখিত' ), array( '没关系', 'মেই গুয়ান স্বি', 'কোনো ব্যাপার না' ) ),
			array( array( '欢迎', 'হুয়ান ইং', 'স্বাগতম' ), array( '朋友', 'ফ্বং ইয়ো', 'বন্ধু' ), array( '老师', 'লাও শি', 'শিক্ষক' ) ),
			array( array( '学习', 'স্বুয়ে স্বি', 'শেখা' ), array( '汉语', 'হান উয়ি', 'চীনা ভাষা' ), array( '书', 'শু', 'বই' ) ),
			array( array( '水', 'শুয়ি', 'পানি' ), array( '茶', 'ছা', 'চা' ), array( '米饭', 'মি ফান', 'ভাত' ) ),
			array( array( '好吃', 'হাও ছি', 'সুস্বাদু' ), array( '喜欢', 'স্বিঈ হুয়ান', 'পছন্দ করা' ), array( '爱', 'আই', 'ভালোবাসা' ) ),
			array( array( '高兴', 'গাও স্বিং', 'খুশি' ), array( '漂亮', 'ফ্বিয়াও লিয়াং', 'সুন্দর' ), array( '好看', 'হাও খান', 'দেখতে সুন্দর' ) ),
			array( array( '大', 'দা', 'বড়' ), array( '小', 'স্বিয়াও', 'ছোট' ), array( '多少', 'তুঅ শাও', 'কত' ) ),
			array( array( '钱', 'ছিয়েন', 'টাকা' ), array( '便宜', 'ফ্বিয়েন ঈ', 'কম দামি' ), array( '价格', 'যিয়া গঅ', 'দাম' ) ),
			array( array( '买', 'মাই', 'কেনা' ), array( '卖', 'মাই', 'বিক্রি করা' ), array( '老板', 'লাও পান', 'মালিক' ) ),
			array( array( '工作', 'গোং চুঅ', 'কাজ' ), array( '家', 'যিয়া', 'বাড়ি' ), array( '学校', 'স্বুয়ে স্বিয়াও', 'স্কুল' ) ),
			array( array( '今天', 'চিন থিয়েন', 'আজ' ), array( '明天', 'মিং থিয়েন', 'আগামীকাল' ), array( '现在', 'স্বিয়েন চাই', 'এখন' ) ),
			array( array( '看', 'খান', 'দেখা' ), array( '听', 'থিং', 'শোনা' ), array( '说', 'শুঅ', 'বলা' ) ),
			array( array( '读', 'দু', 'পড়া' ), array( '写', 'স্বিয়ে', 'লেখা' ), array( '请', 'ছিং', 'অনুগ্রহ করে' ) ),
			array( array( '爸爸', 'বা বা', 'বাবা' ), array( '妈妈', 'মা মা', 'মা' ), array( '爷爷', 'ইয়ে ইয়ে', 'দাদা' ) ),
			array( array( '弟弟', 'দি দি', 'ছোট ভাই' ), array( '姐姐', 'যিয়ে যিয়ে', 'বড় বোন' ), array( '妹妹', 'মেই মেই', 'ছোট বোন' ) ),
			array( array( '医院', 'ঈ উইয়ান', 'হাসপাতাল' ), array( '银行', 'ইন হাং', 'ব্যাংক' ), array( '手机', 'শৌ যি', 'মোবাইল ফোন' ) ),
			array( array( '天气', 'থিয়েন ছি', 'আবহাওয়া' ), array( '晚安', 'ওয়ান আন', 'শুভ রাত্রি' ), array( '慢慢', 'মান মান', 'ধীরে ধীরে' ) ),
			array( array( '吃', 'ছি', 'খাওয়া' ), array( '有', 'ইঔ', 'আছে' ), array( '没有', 'মেই ইয়োঔ', 'নেই' ) ),
			array( array( '我们', 'ওয়া মেন', 'আমরা' ), array( '名字', 'মিং জি', 'নাম' ), array( '中国', 'চ্বোং গুঅ', 'চীন' ) ),
			array( array( '学生', 'স্বুয়ে শং', 'ছাত্র' ), array( '请坐', 'ছিং চুঅ', 'বসুন' ), array( '请问', 'ছিং ওয়েন', 'মাফ করবেন, একটা প্রশ্ন' ) ),
		);
	}

	/** Delivered → plan the three messages. */
	public static function on_status( $order_id, $from, $to, $order ) {
		if ( 'completed' !== $to || ! $order ) {
			return;
		}
		if ( $order->get_meta( '_pg_fu_plan' ) ) {
			return;
		}
		$now  = time();
		$plan = array();
		foreach ( array_keys( self::STEPS ) as $s ) {
			$plan[ $s ] = (int) ( $now + self::days( $s ) * DAY_IN_SECONDS );
		}
		$order->update_meta_data( '_pg_fu_plan', $plan );
		$order->save_meta_data();
		$q   = get_option( 'pg_fu_queue', array() );
		$q   = is_array( $q ) ? $q : array();
		$q[] = (int) $order_id;
		update_option( 'pg_fu_queue', array_values( array_unique( $q ) ), false );
	}

	/** Every 15 minutes (not at night): send what is due. */
	public static function cron() {
		if ( ! PG_Settings::get( 'wa_auto', 0 ) || ! PG_WhatsApp::configured() || PG_WhatsApp::quiet_now() ) {
			return;
		}
		$q = get_option( 'pg_fu_queue', array() );
		if ( ! is_array( $q ) || ! $q ) {
			return;
		}
		$left = array();
		$sent = 0;
		foreach ( $q as $id ) {
			$order = wc_get_order( $id );
			$plan  = $order ? $order->get_meta( '_pg_fu_plan' ) : null;
			if ( ! $order || ! is_array( $plan ) ) {
				continue;
			}
			$done = (array) $order->get_meta( '_pg_fu_done' );
			foreach ( $plan as $step => $due ) {
				if ( isset( $done[ $step ] ) || $due > time() ) {
					continue;
				}
				if ( $sent >= 15 ) {
					break;
				}
				$r = self::try_send( $order, $step, (int) $due );
				if ( 'wait' === $r ) {
					continue;
				}
				$done[ $step ] = $r . ':' . time();
				if ( 'sent' === $r ) {
					++$sent;
				}
			}
			$order->update_meta_data( '_pg_fu_done', $done );
			$order->save_meta_data();
			if ( count( $done ) < count( $plan ) ) {
				$left[] = (int) $id;
			}
		}
		update_option( 'pg_fu_queue', array_values( array_unique( $left ) ), false );
	}

	/** @return string sent | skip | wait */
	private static function try_send( WC_Order $order, $step, $due ) {
		$trigger = self::STEPS[ $step ];
		$m       = PG_WhatsApp::map_for( $trigger );
		if ( ! $m ) {
			// Template not approved yet: keep waiting, but never send a stale message after 3 days.
			return time() > $due + 3 * DAY_IN_SECONDS ? 'skip' : 'wait';
		}
		if ( 'completed' !== $order->get_status() || 'none' === $order->get_meta( '_pg_wa_state' ) || ! $order->get_billing_phone() ) {
			return 'skip';
		}
		$phone = PG_Helpers::bd_phone( $order->get_billing_phone() );
		if ( ! $phone ) {
			return 'skip';
		}
		$h    = md5( $phone );
		$last = get_option( 'pg_fu_last', array() );
		$last = is_array( $last ) ? $last : array();
		$mine = isset( $last[ $h ] ) ? (array) $last[ $h ] : array();
		// One follow-up per customer per day, and each kind at most once every 20 days.
		foreach ( $mine as $t ) {
			if ( $t > time() - DAY_IN_SECONDS ) {
				return time() > $due + 3 * DAY_IN_SECONDS ? 'skip' : 'wait';
			}
		}
		if ( isset( $mine[ $step ] ) && $mine[ $step ] > time() - 20 * DAY_IN_SECONDS ) {
			return 'skip';
		}
		self::$ctx = ( 'review' === $step ) ? array() : self::words_for( $h, 'next' === $step ? 1 : 3 );
		$res       = PG_WhatsApp::send_template( $order, $m->template_name, $m->language, $m->variables, (bool) $m->has_header_text );
		self::$ctx = array();
		if ( is_wp_error( $res ) ) {
			return 'skip';
		}
		$mine[ $step ] = time();
		$last[ $h ]    = $mine;
		update_option( 'pg_fu_last', $last, false );
		return 'sent';
	}

	/**
	 * Next unseen lesson for this phone (starting point differs per phone). Returns word1..word3.
	 * With $count = 1 only the first word is used (month-word message).
	 */
	public static function words_for( $hash, $count = 3 ) {
		$lessons = self::lessons();
		$n       = count( $lessons );
		if ( ! $n ) {
			return array();
		}
		$seen_all = get_option( 'pg_fu_seen', array() );
		$seen_all = is_array( $seen_all ) ? $seen_all : array();
		$seen     = isset( $seen_all[ $hash ] ) ? (array) $seen_all[ $hash ] : array();
		if ( count( $seen ) >= $n ) {
			$seen = array();
		}
		$start = abs( crc32( $hash ) ) % $n;
		$pick  = $start;
		for ( $i = 0; $i < $n; $i++ ) {
			$c = ( $start + $i ) % $n;
			if ( ! in_array( $c, $seen, true ) ) {
				$pick = $c;
				break;
			}
		}
		$seen[]            = $pick;
		$seen_all[ $hash ] = $seen;
		update_option( 'pg_fu_seen', $seen_all, false );
		$out = array();
		foreach ( array_slice( $lessons[ $pick ], 0, $count ) as $i => $w ) {
			$out[ 'word' . ( $i + 1 ) ] = $w[0] . ' (' . $w[1] . ') = ' . $w[2];
		}
		return $out;
	}

	public static function vars( $vars, $order ) {
		foreach ( array( 'word1', 'word2', 'word3' ) as $k ) {
			$vars[ $k ] = isset( self::$ctx[ $k ] ) ? self::$ctx[ $k ] : '-';
		}
		return $vars;
	}
}
