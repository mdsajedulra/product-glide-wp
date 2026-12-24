<?php
defined( 'ABSPATH' ) || exit;

/**
 * Mozhu invoice, made for a black-and-white printer on half an A4 sheet (A5 landscape, 210 x 148 mm).
 *
 * - Front: the invoice itself (outline style, no solid colour areas, so it prints crisp in black ink).
 * - Back : a fixed brand sheet to print once in bulk (print bar -> "Back design only"), put the pre-printed
 *          sheets back in the printer, then invoices print on the blank side.
 * - QR   : settings inv_qr (link or any text) and inv_qr_label (caption). The QR is drawn in the browser
 *          from whatever is set, so a link opens as a link and plain text shows as text.
 */
class PG_Invoice_Mozhu {

	/** Plain data for the renderer, taken from a WC_Order. */
	public static function from_order( WC_Order $o ) {
		$pick  = function ( $k ) use ( $o ) {
			$b = $o->{'get_billing_' . $k}();
			return $b ? $b : $o->{'get_shipping_' . $k}();
		};
		$state = $pick( 'state' );
		if ( $state ) {
			$country = $pick( 'country' );
			$states  = WC()->countries ? WC()->countries->get_states( $country ? $country : 'BD' ) : array();
			$state   = isset( $states[ $state ] ) ? $states[ $state ] : $state;
		}
		$lines   = array_values( array_filter( array_map( 'trim', array( $pick( 'address_1' ), $pick( 'address_2' ), $pick( 'city' ), $state, $pick( 'postcode' ) ) ) ) );
		$phone   = $o->get_billing_phone() ? $o->get_billing_phone() : $o->get_shipping_phone();
		$alt     = $o->get_shipping_phone() && $o->get_shipping_phone() !== $phone ? $o->get_shipping_phone() : '';
		$name    = trim( $o->get_formatted_billing_full_name() ) ? $o->get_formatted_billing_full_name() : $o->get_formatted_shipping_full_name();
		$created = $o->get_date_created();
		$items   = array();
		foreach ( $o->get_items() as $it ) {
			$q       = max( 1, (int) $it->get_quantity() );
			$items[] = array( $it->get_name(), (int) $it->get_quantity(), (float) $it->get_subtotal() / $q, (float) $it->get_subtotal() );
		}
		$fees = array();
		foreach ( $o->get_fees() as $f ) {
			$fees[] = array( $f->get_name(), (float) $f->get_total() );
		}
		$cid = '';
		foreach ( array( '_pg_sf_cid', '_pg_cb_cid' ) as $mk ) {
			$v = trim( (string) $o->get_meta( $mk ) );
			if ( '' !== $v ) {
				$cid = $v;
				break;
			}
		}
		return array(
			'cid'      => $cid,
			'id'       => (int) $o->get_id(),
			'number'   => (string) $o->get_order_number(),
			'date'     => $created ? $created->date_i18n( 'd-m-Y' ) : '',
			'name'     => $name,
			'phone'    => $phone,
			'alt'      => $alt,
			'address'  => $lines,
			'payment'  => $o->get_payment_method_title(),
			'note'     => $o->get_customer_note(),
			'items'    => $items,
			'subtotal' => (float) $o->get_subtotal(),
			'discount' => (float) $o->get_total_discount(),
			'fees'     => $fees,
			'shipping' => (float) $o->get_shipping_total(),
			'ship_via' => $o->get_shipping_method(),
			'tax'      => (float) $o->get_total_tax(),
			'total'    => (float) $o->get_total(),
		);
	}

	private static function bamboo( $size ) {
		$shapes = '<rect x="50" y="16" width="14" height="27" rx="3"/><rect x="50" y="47" width="14" height="27" rx="3"/><rect x="50" y="78" width="14" height="26" rx="3"/><path d="M64 46 Q84 28 105 29 Q88 48 64 46Z"/><path d="M64 49 Q83 55 97 68 Q78 64 64 49Z"/><path d="M50 77 Q31 64 15 66 Q30 83 50 77Z"/>';
		return '<svg viewBox="10 10 100 100" width="' . (float) $size . '" height="' . (float) $size . '" aria-hidden="true" class="mz-glyph"><g fill="#444">' . $shapes . '</g></svg>';
	}

	private static function tk( $n ) {
		$n = (float) $n;
		return '৳' . number_format( $n, abs( $n - round( $n ) ) > 0.001 ? 2 : 0, '.', ',' );
	}

	/** Lessons: each = array of 3 words [zh, bangla pronunciation, meaning]. */
	private static function lessons() {
		$l = class_exists( 'PG_WA_Followup' ) ? PG_WA_Followup::lessons() : array();
		return is_array( $l ) ? array_values( $l ) : array();
	}

	/** The fixed 7 words printed on the back sheet (first lessons, same for everyone). */
	private static function week_words( array $lessons ) {
		$w = array();
		foreach ( array_slice( $lessons, 0, 3 ) as $l ) {
			foreach ( $l as $x ) {
				$w[] = $x;
			}
		}
		return array_slice( $w, 0, 7 );
	}

	/** Three words for the front: change from order to order, and skip the lessons used on the back. */
	private static function front_words( array $lessons, $id ) {
		$pool = array_slice( $lessons, 3 );
		if ( ! $pool ) {
			return array();
		}
		return array_slice( $pool[ $id % count( $pool ) ], 0, 3 );
	}

	/** Shop name for the header: invoice company name, else the shop name in settings. */
	private static function brand_name() {
		$n = trim( (string) PG_Settings::get( 'inv_company', '' ) );
		return '' !== $n ? $n : PG_WhatsApp::brand();
	}

	private static function brand_sub() {
		return trim( (string) PG_Settings::get( 'inv_brand_sub', '' ) );
	}

	private static function facebook() {
		return preg_replace( '#^https?://(www\.)?#', '', rtrim( trim( (string) PG_Settings::get( 'inv_facebook', '' ) ), '/' ) );
	}

	private static function web( array $co ) {
		$w = ! empty( $co['website'] ) ? $co['website'] : home_url( '/' );
		return preg_replace( '#^https?://#', '', rtrim( $w, '/' ) );
	}

	private static function phone( array $co ) {
		return ! empty( $co['phone'] ) ? $co['phone'] : (string) PG_Settings::get( 'hotline', '' );
	}

	private static function qr_text() {
		$t = trim( (string) PG_Settings::get( 'inv_qr', '' ) );
		return '' !== $t ? $t : home_url( '/' );
	}

	private static function qr_label() {
		$t = trim( (string) PG_Settings::get( 'inv_qr_label', '' ) );
		return '' !== $t ? $t : 'স্ক্যান করুন';
	}

	public static function css() {
		return <<<'CSS'
* { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
html, body { margin: 0; padding: 0; background: #d9dce1; color: #2a2a2a; }
body { font-family: 'Hind Siliguri', 'Noto Sans Bengali', 'Kalpurush', Arial, sans-serif; line-height: 1.4; font-size: 9pt; }
.pg-print-bar { position: sticky; top: 0; z-index: 5; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; padding: 10px 16px; background: #111; color: #fff; font-family: Arial, sans-serif; font-size: 14px; }
.pg-print-bar span { display: flex; gap: 8px; flex-wrap: wrap; }
.pg-print-bar select { font-size: 14px; padding: 7px 8px; border-radius: 6px; border: 0; }
.pg-print-bar button { font-size: 15px; padding: 8px 18px; border: 0; border-radius: 6px; background: #fff; color: #000; font-weight: 700; cursor: pointer; }

/* One A4 sheet = two half-sheet slots (top, bottom). Cut along the middle after printing. */
.mz-sheet { width: 210mm; height: 297mm; margin: 12px auto; background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.18); position: relative; overflow: hidden; break-after: page; page-break-after: always; }
.mz-sheet:last-of-type { break-after: auto; page-break-after: auto; }
.mz-slot { height: 148.5mm; padding: 9mm 11mm 7mm; display: flex; flex-direction: column; position: relative; }
.mz-slot + .mz-slot::before { content: ''; position: absolute; left: 0; top: 0; width: 5mm; border-top: .4px solid #999; }
.mz-slot + .mz-slot::after { content: ''; position: absolute; right: 0; top: 0; width: 5mm; border-top: .4px solid #999; }
.mz-glyph { display: block; flex: none; }
table { border-collapse: collapse; }
.c-no { width: 1.8em; color: #666; }
.c-qty { width: 3.6em; text-align: center; }
.c-r { text-align: right; white-space: nowrap; }
.mut { color: #666; }

/* ---------- front ---------- */
.mz-head { display: flex; justify-content: space-between; align-items: flex-end; padding-bottom: 3mm; border-bottom: .8px solid #555; }
.mz-brand { display: flex; align-items: center; gap: 3mm; }
.mz-brand-name { font-size: 17pt; font-weight: 600; line-height: 1; color: #222; }
.mz-brand-sub { font-size: 6.5pt; letter-spacing: .28em; color: #666; margin-top: 1.2mm; }
.mz-title { text-align: right; line-height: 1.3; }
.mz-title b { display: block; font-size: 12pt; font-weight: 600; letter-spacing: .12em; color: #222; }
.mz-title span { color: #666; }
.mz-mid { display: flex; justify-content: space-between; gap: 10mm; margin-top: 4mm; }
.mz-party { flex: 1.4; }
.mz-side { flex: 1; text-align: right; }
.mz-lbl { display: block; font-size: 7pt; letter-spacing: .12em; color: #777; margin-bottom: .6mm; }
.mz-name { font-size: 10.5pt; font-weight: 600; color: #222; }
.mz-phone { font-size: 11.5pt; font-weight: 600; letter-spacing: .03em; margin-top: .8mm; color: #222; }
.mz-phone small { font-size: 8.5pt; font-weight: 400; color: #555; }
.mz-note { margin-top: 3mm; color: #555; font-size: 8.5pt; }
.mz-items { width: 100%; margin-top: 4.5mm; }
.mz-items th { text-align: left; font-weight: 600; font-size: 8pt; color: #555; padding: 1.4mm 1.5mm; border-top: .6px solid #777; border-bottom: .6px solid #777; white-space: nowrap; }
.mz-items td { padding: 1.6mm 1.5mm; border-bottom: .5px solid #ccc; vertical-align: top; }
.mz-items tr { break-inside: avoid; page-break-inside: avoid; }
.mz-items th.c-qty { text-align: center; }
.mz-items th.c-r { text-align: right; }
.mz-grow { flex: 1; min-height: 2mm; }
.mz-bottom { display: flex; gap: 8mm; align-items: flex-end; break-inside: avoid; page-break-inside: avoid; }
.mz-words { flex: 1; }
.mz-words .mz-lbl { margin-bottom: 1.2mm; }
.mz-wrow { display: flex; gap: 4mm; }
.mz-w { flex: 1; text-align: center; line-height: 1.25; }
.mz-w .zh { font-family: 'Noto Serif SC', 'Songti SC', serif; font-weight: 600; font-size: 14pt; color: #444; }
.mz-w .bn { font-size: 8.5pt; color: #333; }
.mz-w .mn { font-size: 7.5pt; color: #777; }
.mz-totals { width: 58mm; }
.mz-totals td { padding: .9mm 1.5mm; color: #444; }
.mz-totals small { color: #777; }
.mz-totals .grand td { color: #111; font-size: 11pt; font-weight: 600; padding-top: 1.6mm; border-top: .8px solid #555; border-bottom: .8px solid #555; }
.mz-foot { margin-top: 4mm; padding-top: 2mm; border-top: .5px solid #bbb; display: flex; justify-content: space-between; gap: 5mm; font-size: 7.5pt; color: #666; }

/* ---------- back (pre-printed) ---------- */
.mz-bcols { flex: 1; display: flex; gap: 8mm; margin-top: 5mm; min-height: 0; }
.mz-bl { flex: 1; display: flex; flex-direction: column; }
.mz-bm { flex: 1.45; }
.mz-br { flex: .8; display: flex; flex-direction: column; align-items: center; text-align: center; }
.mz-thanks { text-align: center; padding-bottom: 3mm; }
.mz-thanks .zh { font-family: 'Ma Shan Zheng', 'Noto Serif SC', serif; font-size: 40pt; line-height: 1.05; color: #666; }
.mz-thanks .py { font-size: 7.5pt; letter-spacing: .14em; color: #777; }
.mz-thanks .bn { font-size: 13pt; font-weight: 600; color: #333; margin-top: 1mm; }
.mz-thanks .mn { font-size: 8pt; color: #777; }
.mz-copy { font-size: 8.5pt; line-height: 1.6; color: #444; text-align: left; }
.mz-steps { margin-top: 3.5mm; font-size: 8pt; color: #444; line-height: 1.45; }
.mz-steps div { display: flex; gap: 2mm; margin-top: 1.2mm; }
.mz-steps b { flex: none; color: #777; font-weight: 600; }
.mz-ctitle { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 1.5mm; font-weight: 600; color: #333; }
.mz-ctitle small { font-weight: 400; font-size: 7.5pt; color: #777; }
.mz-chart { width: 100%; border-top: .6px solid #777; border-bottom: .6px solid #777; }
.mz-chart th { text-align: left; font-weight: 600; font-size: 7.5pt; color: #666; padding: 1.2mm 1.5mm; border-bottom: .5px solid #aaa; }
.mz-chart td { padding: 1.5mm 1.5mm; border-bottom: .4px solid #ddd; vertical-align: middle; }
.mz-chart tr:last-child td { border-bottom: 0; }
.mz-chart .d { width: 13mm; font-size: 8pt; color: #666; }
.mz-chart .z { font-family: 'Noto Serif SC', serif; font-weight: 600; font-size: 12.5pt; color: #444; white-space: nowrap; }
.mz-chart .b { font-weight: 600; font-size: 8.5pt; color: #333; }
.mz-chart .m { font-size: 8pt; color: #666; }
.mz-chart .ck { width: 9mm; text-align: center; }
.mz-chart .ck i { display: inline-block; width: 3.2mm; height: 3.2mm; border: .6px solid #666; border-radius: .6mm; vertical-align: middle; }
.mz-qrbox { width: 25mm; padding: 1.5mm; border: .6px solid #999; border-radius: 1.5mm; }
.mz-qrbox [data-qr] { width: 100%; line-height: 0; }
.mz-qrbox svg { width: 100%; height: auto; display: block; }
.mz-qrcap { margin-top: 2mm; font-size: 8.5pt; font-weight: 600; color: #333; line-height: 1.3; max-width: 36mm; word-break: break-word; }
.mz-links { margin-top: 3.5mm; font-size: 7.5pt; line-height: 1.6; color: #555; }
.mz-links b { display: block; font-weight: 400; color: #888; font-size: 6.5pt; letter-spacing: .1em; margin-top: 1.2mm; }
@media print {
	html, body { background: #fff; }
	.pg-print-bar { display: none; }
	.mz-sheet { margin: 0; box-shadow: none; }
}
CSS;
	}

	private static function brand_head( $right_title, $right_sub ) {
		ob_start();
		?>
	<header class="mz-head">
		<div class="mz-brand">
			<?php echo self::bamboo( 30 ); // phpcs:ignore ?>
			<div><div class="mz-brand-name"><?php echo esc_html( self::brand_name() ); ?></div><?php if ( '' !== self::brand_sub() ) : ?><div class="mz-brand-sub"><?php echo esc_html( self::brand_sub() ); ?></div><?php endif; ?></div>
		</div>
		<div class="mz-title"><b><?php echo esc_html( $right_title ); ?></b><span><?php echo esc_html( $right_sub ); ?></span></div>
	</header>
		<?php
		return ob_get_clean();
	}

	private static function front( array $o, array $co, array $lessons ) {
		ob_start();
		$words = count( $o['items'] ) <= 4 ? self::front_words( $lessons, $o['id'] ) : array();
		$web   = self::web( $co );
		$ph    = self::phone( $co );
		?>
<div class="mz-slot mz-front">
	<?php echo self::brand_head( 'ইনভয়েস', '#' . $o['number'] . ' · ' . $o['date'] ); // phpcs:ignore ?>

	<div class="mz-mid">
		<div class="mz-party">
			<span class="mz-lbl">প্রাপক</span>
			<div class="mz-name"><?php echo esc_html( $o['name'] ); ?></div>
			<?php foreach ( $o['address'] as $line ) : ?><div><?php echo esc_html( $line ); ?></div><?php endforeach; ?>
			<div class="mz-phone"><?php echo esc_html( $o['phone'] ); ?><?php echo $o['alt'] ? ' <small>/ ' . esc_html( $o['alt'] ) . '</small>' : ''; ?></div>
		</div>
		<div class="mz-side">
			<span class="mz-lbl">পেমেন্ট</span>
			<div><?php echo esc_html( $o['payment'] ? $o['payment'] : 'ক্যাশ অন ডেলিভারি' ); ?></div>
			<?php if ( ! empty( $o['cid'] ) ) : ?><span class="mz-lbl" style="margin-top:2.5mm">কনসাইনমেন্ট আইডি</span><div><b><?php echo esc_html( $o['cid'] ); ?></b></div><?php endif; ?>
			<?php if ( $co['address'] ) : ?><span class="mz-lbl" style="margin-top:2.5mm">প্রেরক</span><div class="mut"><?php echo nl2br( esc_html( $co['address'] ) ); ?></div><?php endif; ?>
		</div>
	</div>

	<?php if ( $o['note'] ) : ?><div class="mz-note">নোট: <?php echo esc_html( $o['note'] ); ?></div><?php endif; ?>

	<table class="mz-items">
		<thead><tr><th class="c-no">#</th><th>পণ্য</th><th class="c-qty">পরিমাণ</th><th class="c-r">একক দাম</th><th class="c-r">মোট</th></tr></thead>
		<tbody>
		<?php foreach ( $o['items'] as $i => $it ) : ?>
			<tr><td class="c-no"><?php echo (int) ( $i + 1 ); ?></td><td><?php echo esc_html( $it[0] ); ?></td><td class="c-qty"><?php echo (int) $it[1]; ?></td><td class="c-r"><?php echo esc_html( self::tk( $it[2] ) ); ?></td><td class="c-r"><?php echo esc_html( self::tk( $it[3] ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<div class="mz-grow"></div>

	<div class="mz-bottom">
		<div class="mz-words">
			<?php if ( $words ) : ?>
			<span class="mz-lbl">আজকের ৩টা শব্দ</span>
			<div class="mz-wrow">
				<?php foreach ( $words as $w ) : ?>
					<div class="mz-w"><div class="zh"><?php echo esc_html( $w[0] ); ?></div><div class="bn"><?php echo esc_html( $w[1] ); ?></div><div class="mn"><?php echo esc_html( $w[2] ); ?></div></div>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
		</div>
		<table class="mz-totals">
			<tr><td>সাবটোটাল</td><td class="c-r"><?php echo esc_html( self::tk( $o['subtotal'] ) ); ?></td></tr>
			<?php if ( $o['discount'] > 0 ) : ?><tr><td>ডিসকাউন্ট</td><td class="c-r">-<?php echo esc_html( self::tk( $o['discount'] ) ); ?></td></tr><?php endif; ?>
			<?php foreach ( $o['fees'] as $f ) : ?><tr><td><?php echo esc_html( $f[0] ); ?></td><td class="c-r"><?php echo esc_html( self::tk( $f[1] ) ); ?></td></tr><?php endforeach; ?>
			<tr><td>ডেলিভারি<?php echo $o['ship_via'] ? ' <small>(' . esc_html( $o['ship_via'] ) . ')</small>' : ''; ?></td><td class="c-r"><?php echo esc_html( self::tk( $o['shipping'] ) ); ?></td></tr>
			<?php if ( $o['tax'] > 0 ) : ?><tr><td>ট্যাক্স</td><td class="c-r"><?php echo esc_html( self::tk( $o['tax'] ) ); ?></td></tr><?php endif; ?>
			<tr class="grand"><td>সর্বমোট</td><td class="c-r"><?php echo esc_html( self::tk( $o['total'] ) ); ?></td></tr>
		</table>
	</div>

	<footer class="mz-foot">
		<span>বাঁশ নুয়ে পড়ে, কিন্তু ভাঙে না।</span>
		<span><?php echo esc_html( implode( ' · ', array_filter( array( $web, self::facebook(), $ph ? 'হোয়াটসঅ্যাপ ' . $ph : '' ) ) ) ); ?></span>
	</footer>
</div>
		<?php
		return ob_get_clean();
	}

	private static function back( array $co, array $lessons ) {
		ob_start();
		$rows = self::week_words( $lessons );
		$days = array( 'প্রথম', 'দ্বিতীয়', 'তৃতীয়', 'চতুর্থ', 'পঞ্চম', 'ষষ্ঠ', 'সপ্তম' );
		$web  = self::web( $co );
		$ph   = self::phone( $co );
		?>
<div class="mz-slot mz-back">
	<?php echo self::brand_head( 'মোচু পরিবারে স্বাগতম', 'প্রতিদিন একটু চাইনিজ' ); // phpcs:ignore ?>
	<div class="mz-bcols">
		<div class="mz-bl">
			<div class="mz-thanks">
				<div class="zh">谢谢</div>
				<div class="py">xiè xie</div>
				<div class="bn">স্বিয়ে স্বিয়ে</div>
				<div class="mn">মানে: ধন্যবাদ</div>
			</div>
			<div class="mz-copy">মোচু মানে কালির বাঁশ। বাঁশ নুয়ে পড়ে, কিন্তু ভাঙে না। চাইনিজ শেখাও তেমন: ধৈর্য ধরে, প্রতিদিন একটু একটু করে।</div>
			<div class="mz-steps">
				<div><b>১</b><span>QR স্ক্যান করে আমাদের সাথে যুক্ত হন</span></div>
				<div><b>২</b><span>প্রতিদিন মাত্র ১০ মিনিট পড়ুন</span></div>
				<div><b>৩</b><span>বই হাতে ছবি পাঠান, পরের অর্ডারে বিশেষ উপহার</span></div>
			</div>
		</div>
		<div class="mz-bm">
			<div class="mz-ctitle"><span>আপনার প্রথম ৭ দিন</span><small>শিখে টিক দিন</small></div>
			<table class="mz-chart">
				<thead><tr><th>দিন</th><th>শব্দ</th><th>উচ্চারণ</th><th>অর্থ</th><th class="ck"></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $k => $w ) : ?>
					<tr><td class="d"><?php echo esc_html( $days[ $k ] ); ?></td><td class="z"><?php echo esc_html( $w[0] ); ?></td><td class="b"><?php echo esc_html( $w[1] ); ?></td><td class="m"><?php echo esc_html( $w[2] ); ?></td><td class="ck"><i></i></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="mz-br">
			<div class="mz-qrbox"><div data-qr="<?php echo esc_attr( self::qr_text() ); ?>"></div></div>
			<div class="mz-qrcap"><?php echo esc_html( self::qr_label() ); ?></div>
			<div class="mz-links">
				<b>ওয়েবসাইট</b><?php echo esc_html( $web ); ?>
				<?php if ( '' !== self::facebook() ) : ?><b>ফেসবুক</b><?php echo esc_html( self::facebook() ); ?><?php endif; ?>
				<b>হোয়াটসঅ্যাপ</b><?php echo esc_html( $ph ); ?>
			</div>
		</div>
	</div>
</div>
		<?php
		return ob_get_clean();
	}

	/** Page head (fonts, css) shared by the print view and the local test. */
	public static function page_head() {
		?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600&family=Ma+Shan+Zheng&family=Noto+Serif+SC:wght@600&display=swap" rel="stylesheet">
<style>
@page { size: 210mm 297mm; margin: 0; }
<?php echo self::css(); // phpcs:ignore ?>
</style>
		<?php
	}

	public static function qr_script() {
		$f = dirname( __DIR__ ) . '/assets/js/pg-qrcode.js';
		if ( is_readable( $f ) ) {
			echo '<script>' . file_get_contents( $f ) . '</script>'; // phpcs:ignore
			echo '<script>(function(){var n=document.querySelectorAll("[data-qr]");for(var i=0;i<n.length;i++){try{var q=qrcode(0,"M");q.addData(n[i].getAttribute("data-qr"));q.make();n[i].innerHTML=q.createSvgTag({scalable:true,margin:0});}catch(e){n[i].textContent=n[i].getAttribute("data-qr");}}})();</script>'; // phpcs:ignore
		}
	}

	/** Sheets of two slots: invoices (2 per A4, or 1 in the top half) or the back design twice per A4. */
	public static function sheets( array $data, array $co, array $lessons, $only_back, $up ) {
		$out = '';
		if ( $only_back ) {
			$b   = self::back( $co, $lessons );
			return '<section class="mz-sheet">' . $b . ( 2 === $up ? $b : '' ) . '</section>';
		}
		foreach ( array_chunk( $data, $up ) as $pair ) {
			$out .= '<section class="mz-sheet">';
			foreach ( $pair as $o ) {
				$out .= self::front( $o, $co, $lessons );
			}
			$out .= '</section>';
		}
		return $out;
	}

	/** Full print page, called from PG_Invoice::render for the "mozhu" design. */
	public static function render( array $orders, array $co, array $sz, $size, array $sizes ) {
		$only_back = isset( $_GET['back_only'] ) && '1' === (string) wp_unslash( $_GET['back_only'] ); // phpcs:ignore
		$up        = isset( $_GET['up'] ) && '2' === (string) wp_unslash( $_GET['up'] ) ? 2 : 1; // phpcs:ignore
		$data      = array_map( array( __CLASS__, 'from_order' ), $orders );
		$lessons   = self::lessons();
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html lang="bn">
<head>
<title><?php echo esc_html( $only_back ? 'Mozhu back design' : sprintf( 'Invoices (%d)', count( $data ) ) ); ?></title>
<?php self::page_head(); ?>
</head>
<body>
<div class="pg-print-bar">
	<strong><?php echo esc_html( $only_back ? 'Back design: print once, in bulk' : sprintf( '%d invoice(s) · A4 sheet, cut in half', count( $data ) ) ); ?></strong>
	<span>
		<?php PG_Invoice::template_select( 'mozhu' ); ?>
		<select onchange="var u=new URL(location.href);u.searchParams.set('up',this.value);location.href=u.toString();" aria-label="Per sheet">
			<option value="1" <?php selected( $up, 1 ); ?>>1 per A4 (top half only)</option>
			<option value="2" <?php selected( $up, 2 ); ?>>2 per A4 (top + bottom)</option>
		</select>
		<select onchange="var u=new URL(location.href);u.searchParams.set('back_only',this.value);location.href=u.toString();" aria-label="Page">
			<option value="0" <?php selected( $only_back, false ); ?>>Invoice (front)</option>
			<option value="1" <?php selected( $only_back, true ); ?>>Back design only</option>
		</select>
		<button onclick="window.print()">Print</button>
	</span>
</div>
<?php
echo self::sheets( $data, $co, $lessons, $only_back, $up ); // phpcs:ignore
self::qr_script();
?>
<script>
(function () {
	var go = function () { setTimeout(function () { window.print(); }, 300); };
	Promise.resolve(document.fonts && document.fonts.ready ? document.fonts.ready : 1).then(go);
})();
</script>
<?php if ( ! $only_back ) { PG_Invoice::confirm_ui( $orders ); } ?>
</body>
</html>
		<?php
	}

	/** Used by the local preview only. */
	public static function preview_parts( array $o, array $co, array $lessons ) {
		return array( self::sheets( array( $o, $o ), $co, $lessons, false, 2 ), self::sheets( array(), $co, $lessons, true, 2 ) );
	}
}
