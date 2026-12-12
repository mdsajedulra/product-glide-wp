<?php
/**
 * SEO and AI-search helpers (Settings → SEO). Everything is off or empty until
 * it is set, so the module changes nothing on a new site.
 *
 *  - Page language tag, Open Graph locale and schema language.
 *  - Redirects for old addresses (301).
 *  - Reading style (CSS) for plain pages and posts.
 *  - FAQ schema for chosen pages.
 *  - Book schema on product pages, read from the product's own details table
 *    (author, ISBN, publisher, edition, pages, languages) — needs Rank Math.
 *  - Extra Organization details in Rank Math's schema.
 *  - /llms.txt: a plain summary of the shop for AI assistants, rebuilt from the
 *    live products, pages and posts on every request.
 *
 * Settings live in their own option, `pg_seo`.
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

class PG_SEO {

	const OPT = 'pg_seo';

	private static $cache = null;

	public static function defaults() {
		return array(
			'html_lang'         => '',
			'og_locale'         => '',
			'schema_lang'       => '',
			'redirects'         => '',
			'content_pages'     => '',
			'content_posts'     => 0,
			'content_css'       => '',
			'faq'               => '',
			'book_schema'       => 0,
			'book_labels'       => "লেখক = author\nআন্তর্জাতিক বই নং = isbn\nপ্রকাশনী = publisher\nসংস্করণ = edition\nপৃষ্ঠা সংখ্যা = pages\nভাষা = languages",
			'book_author_meta'  => 'author_name',
			'book_pub_meta'     => 'publication',
			'book_skip_cats'    => '',
			'book_langs'        => "বাংলা = bn\nচাইনিজ = zh\nচীনা = zh\nইংলিশ = en\nইংরেজি = en",
			'book_format'       => 'Paperback',
			'org_alt'           => '',
			'org_desc'          => '',
			'org_knows'         => '',
			'org_area'          => '',
			'llms_enabled'      => 0,
			'llms_title'        => '',
			'llms_site_name'    => '',
			'llms_summary'      => '',
			'llms_facts_h'      => 'Key facts',
			'llms_facts'        => "Website: {home}\nShop: {shop}",
			'llms_products'     => 1,
			'llms_products_h'   => 'Products (price in BDT)',
			'llms_author_label' => 'Author',
			'llms_pages_label'  => 'pages',
			'llms_pages'        => '',
			'llms_pages_h'      => 'Guides and information',
			'llms_cats'         => 1,
			'llms_cats_h'       => 'Blog sections',
			'llms_posts'        => 60,
			'llms_posts_h'      => 'Blog',
		);
	}

	public static function all() {
		if ( null === self::$cache ) {
			self::$cache = wp_parse_args( (array) get_option( self::OPT, array() ), self::defaults() );
		}
		return self::$cache;
	}

	public static function save( $in ) {
		$in   = is_array( $in ) ? $in : array();
		$out  = self::defaults();
		$text = array( 'html_lang', 'og_locale', 'schema_lang', 'content_pages', 'book_author_meta', 'book_pub_meta', 'book_skip_cats', 'org_alt', 'org_knows', 'org_area', 'llms_title', 'llms_site_name', 'llms_facts_h', 'llms_products_h', 'llms_author_label', 'llms_pages_label', 'llms_pages', 'llms_pages_h', 'llms_cats_h', 'llms_posts_h' );
		foreach ( $text as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		}
		foreach ( array( 'redirects', 'faq', 'book_labels', 'book_langs', 'org_desc', 'llms_summary', 'llms_facts' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_textarea_field( $in[ $k ] ) : '';
		}
		foreach ( array( 'content_posts', 'book_schema', 'llms_enabled', 'llms_products', 'llms_cats' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$css                = isset( $in['content_css'] ) ? (string) $in['content_css'] : '';
		$out['content_css'] = trim( str_replace( array( '<', '>' ), '', wp_strip_all_tags( $css ) ) );
		$out['book_format'] = isset( $in['book_format'] ) && in_array( $in['book_format'], array( 'Paperback', 'Hardcover', 'EBook' ), true ) ? $in['book_format'] : 'Paperback';
		$out['llms_posts']  = isset( $in['llms_posts'] ) ? min( 500, absint( $in['llms_posts'] ) ) : 0;
		update_option( self::OPT, $out, false );
		self::$cache = null;
		do_action( 'litespeed_purge_all' );
	}

	public static function render_settings() {
		$s = self::all();
		$n = self::OPT;
		$f = function ( $k ) use ( $n ) {
			return $n . '[' . $k . ']';
		};
		$has = function () use ( $s ) {
			foreach ( func_get_args() as $k ) {
				if ( '' !== trim( (string) $s[ $k ] ) ) {
					return true;
				}
			}
			return false;
		};

		// Book facts of a few products, read with the saved settings, for the Book preview.
		$samples = array();
		if ( function_exists( 'wc_get_products' ) ) {
			foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => 40, 'orderby' => 'date', 'order' => 'DESC' ) ) as $p ) {
				$samples[] = array( 'n' => $p->get_name(), 'f' => self::is_set_product( $p->get_id() ) ? array( '_set' => 1 ) : self::book_facts( $p->get_id() ) );
			}
		}
		echo '<script type="application/json" id="pg-ui-data">' . wp_json_encode( array( 'home' => home_url( '/' ), 'books' => $samples, 'site' => get_bloginfo( 'name' ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG ) . '</script>';
		echo '<div class="pg-fx-intro"><span class="dashicons dashicons-search"></span><div><b>' . esc_html__( 'SEO & AI search', 'product-glide' ) . '</b><p>' . esc_html( 'Google আর AI (ChatGPT, Gemini ইত্যাদি) যেন সাইটটা ঠিকভাবে বোঝে, সেই সেটিং। ক্রেতা পেজে এর বেশিরভাগ দেখতে পান না; এগুলো সার্চ ইঞ্জিনের জন্য। Schema অংশগুলো Rank Math-এর সাথে কাজ করে।' ) . '</p></div></div>';

		/* ---------- Language ---------- */
		PG_UI::card_open(
			array(
				'id' => 'lang', 'icon' => 'translation', 'tone' => 'blue', 'auto' => true, 'on' => $has( 'html_lang', 'og_locale', 'schema_lang' ), 'preview' => true,
				'title' => __( 'Site language', 'product-glide' ),
				'desc' => 'সাইটটা বাংলায়, এটা Google আর ফেসবুককে জানায়। বাংলা সার্চে ঠিকঠাক আসতে সাহায্য করে।',
			)
		);
		echo '<button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-fill=\'' . esc_attr( wp_json_encode( array( $f( 'html_lang' ) => 'bn-BD', $f( 'og_locale' ) => 'bn_BD', $f( 'schema_lang' ) => 'bn-BD' ) ) ) . '\'><span class="dashicons dashicons-flag"></span>' . esc_html( 'বাংলা (বাংলাদেশ) বসিয়ে দিন' ) . '</button>';
		echo '<div class="pg-grid pg-grid-3" style="margin-top:12px">';
		PG_UI::text( $f( 'html_lang' ), $s['html_lang'], __( 'Page language', 'product-glide' ), array( 'ph' => 'bn-BD', 'attrs' => 'data-bind="lang"' ) );
		PG_UI::text( $f( 'og_locale' ), $s['og_locale'], __( 'Facebook share language', 'product-glide' ), array( 'ph' => 'bn_BD', 'attrs' => 'data-bind="og"' ) );
		PG_UI::text( $f( 'schema_lang' ), $s['schema_lang'], __( 'Schema language', 'product-glide' ), array( 'ph' => 'bn-BD' ) );
		echo '</div>';
		PG_UI::preview_open( __( 'In the page code', 'product-glide' ) );
		echo '<pre class="pg-prev-code">&lt;html lang="<i data-out="lang" data-def="en-US"></i>"&gt;' . "\n" . '&lt;meta property="og:locale" content="<i data-out="og" data-def="en_US"></i>"&gt;</pre>';
		PG_UI::card_close( true );

		/* ---------- Redirects ---------- */
		PG_UI::card_open(
			array(
				'id' => 'redirects', 'icon' => 'randomize', 'tone' => 'slate', 'auto' => true, 'on' => $has( 'redirects' ),
				'title' => __( 'Redirects', 'product-glide' ),
				'desc' => 'পুরোনো বা ভুল ঠিকানায় কেউ এলে সঠিক পেজে পাঠিয়ে দেয় (301)। ভাঙা লিংকের কারণে Google-এ র‍্যাংক হারায় না।',
			)
		);
		echo '<div class="pg-rep" data-rep="redirects" data-target="pg-seo-redirects"></div>';
		echo '<button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-rep-add="redirects"><span class="dashicons dashicons-plus-alt2"></span>' . esc_html__( 'Add redirect', 'product-glide' ) . '</button>';
		PG_UI::more_open( __( 'Edit as text', 'product-glide' ) );
		PG_UI::area( $f( 'redirects' ), $s['redirects'], __( 'One per line: old => /new/', 'product-glide' ), array( 'id' => 'pg-seo-redirects', 'rows' => 4, 'code' => true, 'ph' => 'contact-us => /contact/' ) );
		PG_UI::more_close();
		PG_UI::card_close( false );

		/* ---------- FAQ ---------- */
		$faq_n = 0;
		foreach ( self::faq_sets() as $list ) {
			$faq_n += count( $list );
		}
		PG_UI::card_open(
			array(
				'id' => 'faq', 'icon' => 'editor-help', 'tone' => 'violet', 'auto' => true, 'on' => $faq_n > 0, 'preview' => true,
				'count' => $faq_n ? sprintf( '%d Q', $faq_n ) : '',
				'title' => __( 'FAQ for Google', 'product-glide' ),
				'desc' => 'কোন পেজে কোন প্রশ্ন-উত্তর আছে, Google-কে জানায়। Google অনেক সময় সার্চ রেজাল্টেই প্রশ্নগুলো দেখায়, আর AI উত্তর দিতে এগুলো ব্যবহার করে।',
			)
		);
		PG_UI::help( 'যে প্রশ্ন-উত্তর পেজে আগে থেকেই লেখা আছে, শুধু সেগুলোই দিন। পেজের ঠিকানার শেষ অংশটা (slug) লিখুন, যেমন mozhubd.com/about/ হলে about।' );
		echo '<div class="pg-faq" data-faq data-target="pg-seo-faq"></div>';
		echo '<button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-faq-add><span class="dashicons dashicons-plus-alt2"></span>' . esc_html__( 'Add a page', 'product-glide' ) . '</button>';
		PG_UI::more_open( __( 'Edit as text', 'product-glide' ) );
		PG_UI::area( $f( 'faq' ), $s['faq'], __( 'A line [page-slug], then Q: and A: lines', 'product-glide' ), array( 'id' => 'pg-seo-faq', 'rows' => 8, 'code' => true, 'ph' => "[about]\nQ: How do I order?\nA: Order on the website or message us on WhatsApp." ) );
		PG_UI::more_close();
		PG_UI::preview_open( __( 'How Google may show it', 'product-glide' ) );
		echo '<div class="pg-serp"><span class="pg-serp-url" data-out="faq-url"></span><b class="pg-serp-t">' . esc_html( get_bloginfo( 'name' ) ) . '</b><div class="pg-serp-q" data-out="faq-q"></div></div>';
		echo '<div class="pg-prev-empty" data-out="faq-empty">' . esc_html( 'প্রশ্ন যোগ করলে এখানে দেখা যাবে।' ) . '</div>';
		PG_UI::card_close( true );

		/* ---------- Book schema ---------- */
		PG_UI::card_open(
			array(
				'id' => 'book', 'icon' => 'book-alt', 'tone' => 'amber', 'preview' => true,
				'title' => __( 'Products are books', 'product-glide' ),
				'desc' => 'প্রোডাক্টের বিবরণের টেবিল থেকে লেখক, ISBN, প্রকাশনী, পৃষ্ঠা পড়ে Google-কে জানায় এটা একটা বই। লেখক বা ISBN পাওয়া গেলেই শুধু বই হিসেবে দেখায়।',
				'switch' => $f( 'book_schema' ), 'on' => ! empty( $s['book_schema'] ),
			)
		);
		PG_UI::sub( __( 'Which table row is which', 'product-glide' ), 'বাঁয়ে টেবিলে যেভাবে লেখা আছে, ডানে সেটা কী' );
		echo '<div class="pg-rep" data-rep="map" data-target="pg-seo-book_labels" data-opts=\'' . esc_attr( wp_json_encode( array( 'author' => 'Author', 'isbn' => 'ISBN', 'publisher' => 'Publisher', 'edition' => 'Edition', 'pages' => 'Pages', 'languages' => 'Languages' ) ) ) . '\'></div>';
		echo '<button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-rep-add="map"><span class="dashicons dashicons-plus-alt2"></span>' . esc_html__( 'Add row', 'product-glide' ) . '</button>';
		echo '<div class="pg-field" style="margin-top:14px"><label>' . esc_html__( 'Book format', 'product-glide' ) . '</label><div class="pg-seg">';
		foreach ( array( 'Paperback' => 'পেপারব্যাক', 'Hardcover' => 'হার্ডকভার', 'EBook' => 'ই-বুক' ) as $k => $l ) {
			echo '<label><input type="radio" name="' . esc_attr( $f( 'book_format' ) ) . '" value="' . esc_attr( $k ) . '" ' . checked( $s['book_format'], $k, false ) . '><span>' . esc_html( $l ) . '</span></label>';
		}
		echo '</div></div>';
		PG_UI::more_open();
		PG_UI::area( $f( 'book_labels' ), $s['book_labels'], __( 'Table label = field', 'product-glide' ), array( 'id' => 'pg-seo-book_labels', 'rows' => 6, 'code' => true ) );
		PG_UI::area( $f( 'book_langs' ), $s['book_langs'], __( 'Language word = code', 'product-glide' ), array( 'rows' => 4, 'code' => true, 'help' => 'টেবিলে "বাংলা" লেখা থাকলে Google-কে bn পাঠাবে, এরকম।' ) );
		echo '<div class="pg-grid pg-grid-3">';
		PG_UI::text( $f( 'book_author_meta' ), $s['book_author_meta'], __( 'Author custom field', 'product-glide' ), array( 'help' => 'টেবিলে না পেলে এখান থেকে নেয়।' ) );
		PG_UI::text( $f( 'book_pub_meta' ), $s['book_pub_meta'], __( 'Publisher custom field', 'product-glide' ) );
		PG_UI::text( $f( 'book_skip_cats' ), $s['book_skip_cats'], __( 'Set categories (IDs)', 'product-glide' ), array( 'help' => 'বইয়ের সেট/প্যাকেজ, একক বই নয়।' ) );
		echo '</div>';
		PG_UI::more_close();
		PG_UI::preview_open( __( 'Check a product', 'product-glide' ), 'সেভ করা সেটিং দিয়ে পড়া' );
		echo '<select class="pg-book-pick" data-book-pick></select><div class="pg-book-facts" data-out="book-facts"></div>';
		PG_UI::card_close( true );

		/* ---------- Organization ---------- */
		PG_UI::card_open(
			array(
				'id' => 'org', 'icon' => 'building', 'tone' => 'green', 'auto' => true, 'on' => $has( 'org_alt', 'org_desc', 'org_knows', 'org_area' ), 'preview' => true,
				'title' => __( 'About the business', 'product-glide' ),
				'desc' => 'আপনার প্রতিষ্ঠান কী, কোন বিষয়ে কাজ করে, কোন দেশে, এসব Google আর AI-কে জানায়। নাম দিয়ে সার্চ করলে সঠিক তথ্য আসে।',
			)
		);
		PG_UI::text( $f( 'org_alt' ), $s['org_alt'], __( 'Other names', 'product-glide' ), array( 'help' => 'কমা দিয়ে আলাদা করুন। যেমন বাংলা আর ইংরেজি নাম।', 'attrs' => 'data-bind="org-alt"' ) );
		PG_UI::area( $f( 'org_desc' ), $s['org_desc'], __( 'Short description', 'product-glide' ), array( 'rows' => 3, 'attrs' => 'data-bind="org-desc"' ) );
		echo '<div class="pg-grid pg-grid-2">';
		PG_UI::text( $f( 'org_knows' ), $s['org_knows'], __( 'Topics', 'product-glide' ), array( 'help' => 'কমা দিয়ে আলাদা।', 'attrs' => 'data-bind="org-knows"' ) );
		PG_UI::text( $f( 'org_area' ), $s['org_area'], __( 'Country served', 'product-glide' ), array( 'ph' => 'Bangladesh', 'attrs' => 'data-bind="org-area"' ) );
		echo '</div>';
		PG_UI::preview_open( __( 'What search engines learn', 'product-glide' ) );
		echo '<div class="pg-kp"><b>' . esc_html( get_bloginfo( 'name' ) ) . '</b><small data-out="org-alt"></small><p data-out="org-desc"></p><div class="pg-kp-tags" data-out="org-knows"></div><span class="pg-kp-area" data-out="org-area"></span></div>';
		PG_UI::card_close( true );

		/* ---------- Reading style ---------- */
		PG_UI::card_open(
			array(
				'id' => 'read', 'icon' => 'editor-paragraph', 'tone' => 'slate', 'auto' => true, 'on' => $has( 'content_css' ),
				'title' => __( 'Reading style for plain pages', 'product-glide' ),
				'desc' => 'লেখা-ভিত্তিক পেজ আর ব্লগ পোস্টে পড়তে আরাম লাগে এমন ফন্ট আর দূরত্ব। মানুষ পেজে বেশিক্ষণ থাকলে Google সেটা ভালো চোখে দেখে।',
			)
		);
		PG_UI::text( $f( 'content_pages' ), $s['content_pages'], __( 'Pages (slugs, comma separated)', 'product-glide' ), array( 'ph' => 'about, guide' ) );
		PG_UI::toggle( $f( 'content_posts' ), ! empty( $s['content_posts'] ), __( 'Also blog posts and category pages', 'product-glide' ) );
		PG_UI::area( $f( 'content_css' ), $s['content_css'], __( 'Style (CSS)', 'product-glide' ), array( 'rows' => 5, 'code' => true, 'help' => 'না জানলে যা আছে তাই রাখুন।' ) );
		PG_UI::card_close( false );

		/* ---------- llms.txt ---------- */
		PG_UI::card_open(
			array(
				'id' => 'llms', 'icon' => 'superhero-alt', 'tone' => 'rose', 'preview' => true,
				'title' => __( 'Summary for AI assistants (/llms.txt)', 'product-glide' ),
				'desc' => 'ChatGPT, Gemini, Perplexity-র মতো AI যেন আপনার দোকান, প্রোডাক্ট আর দাম ঠিকঠাক জানে। প্রোডাক্ট, পেজ আর পোস্ট নিজে থেকেই হালনাগাদ থাকে।',
				'switch' => $f( 'llms_enabled' ), 'on' => ! empty( $s['llms_enabled'] ),
			)
		);
		PG_UI::sub( __( 'Top of the file', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-2">';
		PG_UI::text( $f( 'llms_title' ), $s['llms_title'], __( 'Title', 'product-glide' ) );
		PG_UI::text( $f( 'llms_site_name' ), $s['llms_site_name'], __( 'Site name', 'product-glide' ), array( 'help' => 'SEO বিবরণের %sitename% এর জায়গায় বসে।' ) );
		echo '</div>';
		PG_UI::area( $f( 'llms_summary' ), $s['llms_summary'], __( 'Summary', 'product-glide' ), array( 'rows' => 5, 'help' => 'ফাঁকা লাইন দিলে নতুন অনুচ্ছেদ।' ) );
		PG_UI::sub( __( 'Key facts', 'product-glide' ), '{home} = ওয়েবসাইট, {shop} = শপ পেজের ঠিকানা' );
		PG_UI::text( $f( 'llms_facts_h' ), $s['llms_facts_h'], __( 'Heading', 'product-glide' ) );
		PG_UI::area( $f( 'llms_facts' ), $s['llms_facts'], __( 'One fact per line', 'product-glide' ), array( 'rows' => 6 ) );
		PG_UI::sub( __( 'What to list', 'product-glide' ) );
		PG_UI::toggle( $f( 'llms_products' ), ! empty( $s['llms_products'] ), __( 'Products with prices', 'product-glide' ), 'বই হলে লেখক আর পৃষ্ঠাসংখ্যাও।' );
		PG_UI::toggle( $f( 'llms_cats' ), ! empty( $s['llms_cats'] ), __( 'Blog categories', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-2">';
		PG_UI::text( $f( 'llms_pages' ), $s['llms_pages'], __( 'Pages to list (slugs)', 'product-glide' ), array( 'ph' => 'about, guide' ) );
		PG_UI::text( $f( 'llms_posts' ), $s['llms_posts'], __( 'Latest blog posts', 'product-glide' ), array( 'help' => '০ = একটাও না।', 'attrs' => 'inputmode="numeric"' ) );
		echo '</div>';
		PG_UI::more_open( __( 'Headings and small words', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-3">';
		PG_UI::text( $f( 'llms_products_h' ), $s['llms_products_h'], __( 'Products heading', 'product-glide' ) );
		PG_UI::text( $f( 'llms_author_label' ), $s['llms_author_label'], __( 'Word before the author', 'product-glide' ) );
		PG_UI::text( $f( 'llms_pages_label' ), $s['llms_pages_label'], __( 'Word after the page count', 'product-glide' ) );
		PG_UI::text( $f( 'llms_pages_h' ), $s['llms_pages_h'], __( 'Pages heading', 'product-glide' ) );
		PG_UI::text( $f( 'llms_cats_h' ), $s['llms_cats_h'], __( 'Categories heading', 'product-glide' ) );
		PG_UI::text( $f( 'llms_posts_h' ), $s['llms_posts_h'], __( 'Posts heading', 'product-glide' ) );
		echo '</div>';
		PG_UI::more_close();
		PG_UI::preview_open( __( 'The live file', 'product-glide' ) );
		if ( ! empty( $s['llms_enabled'] ) ) {
			echo '<div class="pg-llms-bar"><a class="pg-btn pg-btn-ghost pg-btn-sm" href="' . esc_url( home_url( '/llms.txt' ) ) . '" target="_blank" rel="noopener"><span class="dashicons dashicons-external"></span>' . esc_html__( 'Open', 'product-glide' ) . '</a><button type="button" class="pg-btn pg-btn-ghost pg-btn-sm" data-llms-load="' . esc_url( home_url( '/llms.txt' ) ) . '"><span class="dashicons dashicons-update"></span>' . esc_html__( 'Show here', 'product-glide' ) . '</button></div><pre class="pg-prev-code pg-llms-out" data-out="llms" hidden></pre>';
		} else {
			echo '<div class="pg-prev-empty">' . esc_html( 'চালু করে সেভ করলে এখানে ফাইলটা দেখা যাবে।' ) . '</div>';
		}
		PG_UI::card_close( true );
	}

	/* =========================================================
	 * Front end
	 * ======================================================= */

	public static function init() {
		$s = self::all();
		if ( '' !== $s['html_lang'] ) {
			add_filter( 'language_attributes', array( __CLASS__, 'lang_attr' ), 20 );
		}
		if ( '' !== $s['og_locale'] ) {
			add_filter( 'rank_math/opengraph/facebook/og_locale', array( __CLASS__, 'og_locale' ) );
		}
		if ( '' !== $s['schema_lang'] ) {
			add_filter( 'rank_math/schema/language', array( __CLASS__, 'schema_lang' ) );
		}
		if ( '' !== trim( $s['redirects'] ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 1 );
		}
		if ( '' !== $s['content_css'] ) {
			add_action( 'wp_head', array( __CLASS__, 'content_css' ), 25 );
		}
		if ( '' !== trim( $s['faq'] ) ) {
			add_action( 'wp_head', array( __CLASS__, 'faq_schema' ), 30 );
		}
		if ( ! empty( $s['book_schema'] ) || '' !== $s['org_desc'] || '' !== $s['org_alt'] || '' !== $s['org_knows'] || '' !== $s['org_area'] ) {
			add_filter( 'rank_math/json_ld', array( __CLASS__, 'json_ld' ), 100, 2 );
		}
		if ( ! empty( $s['llms_enabled'] ) ) {
			add_action( 'parse_request', array( __CLASS__, 'llms' ), 0 );
		}
	}

	public static function lang_attr( $out ) {
		return preg_replace( '/lang="[^"]*"/', 'lang="' . esc_attr( self::all()['html_lang'] ) . '"', $out );
	}

	public static function og_locale() {
		return self::all()['og_locale'];
	}

	public static function schema_lang() {
		return self::all()['schema_lang'];
	}

	private static function csv( $v ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $v ) ), 'strlen' ) );
	}

	/** "a = b" or "a => b" lines → [a => b]. */
	private static function pairs( $v, $sep = '=' ) {
		$out = array();
		foreach ( preg_split( '/\R/u', (string) $v ) as $line ) {
			$parts = explode( $sep, $line, 2 );
			if ( 2 === count( $parts ) ) {
				$k = trim( $parts[0] );
				$x = trim( ltrim( $parts[1], '>' ) );
				if ( '' !== $k && '' !== $x ) {
					$out[ $k ] = $x;
				}
			}
		}
		return $out;
	}

	public static function redirect() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		$path = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ), '/' ); // phpcs:ignore
		foreach ( self::pairs( self::all()['redirects'] ) as $from => $to ) {
			if ( trim( $from, '/' ) === $path && '' !== $path ) {
				wp_safe_redirect( preg_match( '#^https?://#', $to ) ? $to : home_url( $to ), 301 );
				exit;
			}
		}
	}

	public static function content_css() {
		$s     = self::all();
		$pages = self::csv( $s['content_pages'] );
		$on    = ( $pages && is_page( $pages ) ) || ( ! empty( $s['content_posts'] ) && ( is_singular( 'post' ) || is_category() ) );
		if ( $on ) {
			echo '<style>' . $s['content_css'] . '</style>' . "\n"; // phpcs:ignore -- saved without < and >.
		}
	}

	/** "[slug]" then "Q:" / "A:" lines → [slug => [[q, a], ...]]. */
	public static function faq_sets() {
		$sets = array();
		$slug = '';
		$q    = '';
		foreach ( preg_split( '/\R/u', (string) self::all()['faq'] ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^\[(.+)\]$/', $line, $m ) ) {
				$slug = trim( $m[1] );
				$q    = '';
			} elseif ( $slug && preg_match( '/^Q\s*[:：]\s*(.+)$/iu', $line, $m ) ) {
				$q = trim( $m[1] );
			} elseif ( $slug && $q && preg_match( '/^A\s*[:：]\s*(.+)$/iu', $line, $m ) ) {
				$sets[ $slug ][] = array( $q, trim( $m[1] ) );
				$q               = '';
			}
		}
		return $sets;
	}

	public static function faq_schema() {
		foreach ( self::faq_sets() as $slug => $list ) {
			if ( ! is_page( $slug ) ) {
				continue;
			}
			$items = array();
			foreach ( $list as $pair ) {
				$items[] = array( '@type' => 'Question', 'name' => $pair[0], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $pair[1] ) );
			}
			$schema = array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $items );
			echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n"; // phpcs:ignore
			return;
		}
	}

	/** Author, ISBN, publisher, edition, pages, languages from the product's details table. */
	public static function book_facts( $product_id ) {
		$s      = self::all();
		$facts  = array();
		$labels = self::pairs( $s['book_labels'] );
		$html   = (string) get_post_field( 'post_content', $product_id );
		if ( '' !== $html && $labels && preg_match_all( '/<tr[^>]*>\s*<t[dh][^>]*>(.*?)<\/t[dh]>\s*<t[dh][^>]*>(.*?)<\/t[dh]>/su', $html, $rows, PREG_SET_ORDER ) ) {
			foreach ( $rows as $row ) {
				$label = trim( wp_strip_all_tags( $row[1] ) );
				$value = trim( wp_strip_all_tags( $row[2] ) );
				if ( isset( $labels[ $label ] ) && '' !== $value && ! isset( $facts[ $labels[ $label ] ] ) ) {
					$facts[ $labels[ $label ] ] = $value;
				}
			}
		}
		foreach ( array( 'author' => 'book_author_meta', 'publisher' => 'book_pub_meta' ) as $f => $mk ) {
			if ( empty( $facts[ $f ] ) && '' !== $s[ $mk ] ) {
				$m = trim( (string) get_post_meta( $product_id, $s[ $mk ], true ) );
				if ( '' !== $m && 'N/A' !== $m ) {
					$facts[ $f ] = $m;
				}
			}
		}
		if ( ! empty( $facts['pages'] ) ) {
			$d                  = strtr( $facts['pages'], array( '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9' ) );
			$facts['pages_int'] = (int) preg_replace( '/\D/', '', $d );
		}
		return $facts;
	}

	private static function is_set_product( $product_id ) {
		$cats = array_map( 'absint', self::csv( self::all()['book_skip_cats'] ) );
		return $cats && has_term( $cats, 'product_cat', $product_id );
	}

	public static function json_ld( $data, $jsonld ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$s = self::all();
		foreach ( $data as $key => $entity ) {
			if ( ! is_array( $entity ) || ! isset( $entity['@type'] ) ) {
				continue;
			}
			$types = (array) $entity['@type'];

			if ( in_array( 'Organization', $types, true ) && isset( $entity['@id'] ) && home_url( '/#organization' ) === $entity['@id'] ) {
				if ( '' !== $s['org_alt'] ) {
					$data[ $key ]['alternateName'] = self::csv( $s['org_alt'] );
				}
				if ( '' !== $s['org_desc'] ) {
					$data[ $key ]['description'] = $s['org_desc'];
				}
				if ( '' !== $s['org_knows'] ) {
					$data[ $key ]['knowsAbout'] = self::csv( $s['org_knows'] );
				}
				if ( '' !== $s['org_area'] ) {
					$data[ $key ]['areaServed'] = array( '@type' => 'Country', 'name' => $s['org_area'] );
				}
				continue;
			}

			if ( empty( $s['book_schema'] ) || ! in_array( 'Product', $types, true ) || ! function_exists( 'is_product' ) || ! is_product() ) {
				continue;
			}
			$pid     = get_queried_object_id();
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$data[ $key ]['name'] = $product->get_name();
			if ( self::is_set_product( $pid ) ) {
				continue;
			}
			$f = self::book_facts( $pid );
			if ( empty( $f['author'] ) && empty( $f['isbn'] ) ) {
				continue;
			}
			$data[ $key ]['@type'] = array( 'Product', 'Book' );
			if ( ! empty( $f['author'] ) ) {
				$data[ $key ]['author'] = array( '@type' => 'Person', 'name' => $f['author'] );
			}
			if ( ! empty( $f['isbn'] ) ) {
				$data[ $key ]['isbn']   = $f['isbn'];
				$data[ $key ]['gtin13'] = preg_replace( '/\D/', '', $f['isbn'] );
			}
			if ( ! empty( $f['publisher'] ) ) {
				$data[ $key ]['publisher'] = array( '@type' => 'Organization', 'name' => $f['publisher'] );
				$data[ $key ]['brand']     = array( '@type' => 'Brand', 'name' => $f['publisher'] );
			}
			if ( ! empty( $f['edition'] ) ) {
				$data[ $key ]['bookEdition'] = $f['edition'];
			}
			if ( ! empty( $f['pages_int'] ) ) {
				$data[ $key ]['numberOfPages'] = $f['pages_int'];
			}
			if ( ! empty( $f['languages'] ) ) {
				$map   = self::pairs( $s['book_langs'] );
				$langs = array();
				foreach ( preg_split( '/[,،]\s*/u', $f['languages'] ) as $lang ) {
					$lang = trim( $lang );
					if ( isset( $map[ $lang ] ) ) {
						$langs[] = $map[ $lang ];
					}
				}
				if ( $langs ) {
					$data[ $key ]['inLanguage'] = array_values( array_unique( $langs ) );
				}
			}
			$data[ $key ]['bookFormat'] = 'https://schema.org/' . $s['book_format'];
		}
		return $data;
	}

	/* ---------- /llms.txt ---------- */

	public static function llms() {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore
		if ( '/llms.txt' !== untrailingslashit( $path ) ) {
			return;
		}
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo self::llms_text(); // phpcs:ignore
		exit;
	}

	public static function llms_text() {
		$s     = self::all();
		$site  = '' !== $s['llms_site_name'] ? $s['llms_site_name'] : get_bloginfo( 'name' );
		$clean = function ( $text ) use ( $site ) {
			$text = str_replace( array( '%sep%', '%sitename%' ), array( '|', $site ), (string) $text );
			return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		};
		$shop  = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' );
		$lines = array();

		$lines[] = '# ' . ( '' !== $s['llms_title'] ? $s['llms_title'] : get_bloginfo( 'name' ) );
		$lines[] = '';
		$summary = trim( $s['llms_summary'] );
		if ( '' !== $summary ) {
			foreach ( preg_split( '/\R/u', $summary ) as $l ) {
				$l       = trim( $l );
				$lines[] = '' === $l ? '>' : '> ' . $l;
			}
			$lines[] = '';
		}
		$facts = array_filter( array_map( 'trim', preg_split( '/\R/u', (string) $s['llms_facts'] ) ), 'strlen' );
		if ( $facts ) {
			$lines[] = '## ' . $s['llms_facts_h'];
			$lines[] = '';
			foreach ( $facts as $f ) {
				$lines[] = '- ' . str_replace( array( '{home}', '{shop}' ), array( home_url( '/' ), $shop ), ltrim( $f, '- ' ) );
			}
			$lines[] = '';
		}

		if ( ! empty( $s['llms_products'] ) && function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products( array( 'status' => 'publish', 'limit' => 50, 'orderby' => 'popularity', 'order' => 'DESC' ) );
			if ( $products ) {
				$lines[] = '## ' . $s['llms_products_h'];
				$lines[] = '';
				foreach ( $products as $product ) {
					if ( ! $product->is_visible() ) {
						continue;
					}
					$id = $product->get_id();
					$f  = self::book_facts( $id );
					if ( self::is_set_product( $id ) ) {
						// A set's table describes only its first item, so keep just the author.
						$f = array_intersect_key( $f, array( 'author' => 1 ) );
					}
					$bits = array();
					if ( ! empty( $f['author'] ) ) {
						$bits[] = $s['llms_author_label'] . ': ' . $f['author'];
					}
					if ( ! empty( $f['pages'] ) ) {
						$bits[] = $f['pages'] . ' ' . $s['llms_pages_label'];
					}
					if ( ! empty( $f['edition'] ) ) {
						$bits[] = $f['edition'];
					}
					if ( ! empty( $f['isbn'] ) ) {
						$bits[] = 'ISBN ' . $f['isbn'];
					}
					if ( '' !== $product->get_price() ) {
						$bits[] = '৳' . wc_format_decimal( $product->get_price(), 0 );
					}
					$desc = $clean( get_post_meta( $id, 'rank_math_description', true ) );
					if ( '' === $desc ) {
						$desc = $clean( $product->get_short_description() );
					}
					$line = '- [' . $clean( $product->get_name() ) . '](' . get_permalink( $id ) . ')';
					if ( $bits ) {
						$line .= ': ' . implode( ', ', $bits );
					}
					if ( '' !== $desc ) {
						$line .= '. ' . $desc;
					}
					$lines[] = $line;
				}
				$lines[] = '';
			}
		}

		$page_lines = array();
		foreach ( self::csv( $s['llms_pages'] ) as $slug ) {
			$page = get_page_by_path( $slug );
			if ( ! $page || 'publish' !== $page->post_status ) {
				continue;
			}
			$desc         = $clean( get_post_meta( $page->ID, 'rank_math_description', true ) );
			$page_lines[] = '- [' . $clean( get_the_title( $page ) ) . '](' . get_permalink( $page ) . ')' . ( '' !== $desc ? ': ' . $desc : '' );
		}
		if ( $page_lines ) {
			$lines[] = '## ' . $s['llms_pages_h'];
			$lines[] = '';
			$lines   = array_merge( $lines, $page_lines );
			$lines[] = '';
		}

		if ( ! empty( $s['llms_cats'] ) ) {
			$cat_lines = array();
			foreach ( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => true ) ) as $term ) {
				if ( is_wp_error( $term ) || 'uncategorized' === $term->slug ) {
					continue;
				}
				$desc        = $clean( $term->description );
				$cat_lines[] = '- [' . $clean( $term->name ) . '](' . get_term_link( $term ) . ')' . ( '' !== $desc ? ': ' . $desc : '' );
			}
			if ( $cat_lines ) {
				$lines[] = '## ' . $s['llms_cats_h'];
				$lines[] = '';
				$lines   = array_merge( $lines, $cat_lines );
				$lines[] = '';
			}
		}

		$n = (int) $s['llms_posts'];
		if ( $n > 0 ) {
			$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => $n, 'orderby' => 'date', 'order' => 'DESC' ) );
			if ( $posts ) {
				$lines[] = '## ' . $s['llms_posts_h'];
				$lines[] = '';
				foreach ( $posts as $post ) {
					$desc = $clean( get_post_meta( $post->ID, 'rank_math_description', true ) );
					if ( '' === $desc ) {
						$desc = $clean( get_the_excerpt( $post ) );
					}
					$lines[] = '- [' . $clean( get_the_title( $post ) ) . '](' . get_permalink( $post ) . ')' . ( '' !== $desc ? ': ' . $desc : '' );
				}
				$lines[] = '';
			}
		}
		return implode( "\n", $lines );
	}
}
