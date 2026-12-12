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
		$s     = self::all();
		$n     = self::OPT;
		$text  = function ( $k, $label, $ph = '' ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label for="pg-seo-%1$s">%2$s</label><input type="text" id="pg-seo-%1$s" name="%3$s[%1$s]" value="%4$s" placeholder="%5$s"></div>', esc_attr( $k ), esc_html( $label ), esc_attr( $n ), esc_attr( $s[ $k ] ), esc_attr( $ph ) );
		};
		$area  = function ( $k, $label, $rows = 4, $ph = '' ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label for="pg-seo-%1$s">%2$s</label><textarea id="pg-seo-%1$s" name="%3$s[%1$s]" rows="%5$d" placeholder="%6$s">%4$s</textarea></div>', esc_attr( $k ), esc_html( $label ), esc_attr( $n ), esc_textarea( $s[ $k ] ), (int) $rows, esc_attr( $ph ) );
		};
		$check = function ( $k, $label ) use ( $s, $n ) {
			printf( '<div class="pg-field"><label class="pg-check"><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label></div>', esc_attr( $n ), esc_attr( $k ), checked( ! empty( $s[ $k ] ), true, false ), esc_html( $label ) );
		};

		echo '<p class="pg-muted">' . esc_html__( 'Everything here is off or empty until you set it. The schema parts add to Rank Math\'s schema, so they need Rank Math.', 'product-glide' ) . '</p>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Language', 'product-glide' ) . '</h3><div class="pg-grid pg-grid-3">';
		$text( 'html_lang', __( 'Page language tag', 'product-glide' ), 'bn-BD' );
		$text( 'og_locale', __( 'Facebook / Open Graph locale', 'product-glide' ), 'bn_BD' );
		$text( 'schema_lang', __( 'Schema language (Rank Math)', 'product-glide' ), 'bn-BD' );
		echo '</div>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Redirects', 'product-glide' ) . '</h3>';
		$area( 'redirects', __( 'Old address => new address, one per line (301)', 'product-glide' ), 3, "contact-us => /contact/" );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Reading style for plain pages', 'product-glide' ) . '</h3>';
		$text( 'content_pages', __( 'Page slugs (comma separated)', 'product-glide' ), 'about, guide' );
		$check( 'content_posts', __( 'Also blog posts and category pages', 'product-glide' ) );
		$area( 'content_css', __( 'CSS', 'product-glide' ), 4 );

		echo '<h3 class="pg-set-h">' . esc_html__( 'FAQ schema', 'product-glide' ) . '</h3>';
		$area( 'faq', __( 'Questions per page: a line [page-slug], then Q: and A: lines', 'product-glide' ), 8, "[about]\nQ: How do I order?\nA: Order on the website or message us on WhatsApp." );

		echo '<h3 class="pg-set-h">' . esc_html__( 'Book schema on product pages', 'product-glide' ) . '</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'Reads the two-column details table in the product description. A product shows as a Book only when an author or ISBN is found.', 'product-glide' ) . '</p>';
		$check( 'book_schema', __( 'Mark products as books', 'product-glide' ) );
		$area( 'book_labels', __( 'Table label = field (author, isbn, publisher, edition, pages, languages)', 'product-glide' ), 6 );
		echo '<div class="pg-grid pg-grid-3">';
		$text( 'book_author_meta', __( 'Author custom field (fallback)', 'product-glide' ) );
		$text( 'book_pub_meta', __( 'Publisher custom field (fallback)', 'product-glide' ) );
		$text( 'book_skip_cats', __( 'Category IDs that are sets, not single books', 'product-glide' ) );
		echo '</div>';
		$area( 'book_langs', __( 'Language word = code', 'product-glide' ), 4 );
		echo '<div class="pg-field"><label>' . esc_html__( 'Book format', 'product-glide' ) . '</label><select name="' . esc_attr( $n ) . '[book_format]">';
		foreach ( array( 'Paperback', 'Hardcover', 'EBook' ) as $f ) {
			echo '<option value="' . esc_attr( $f ) . '" ' . selected( $s['book_format'], $f, false ) . '>' . esc_html( $f ) . '</option>';
		}
		echo '</select></div>';

		echo '<h3 class="pg-set-h">' . esc_html__( 'Organization details', 'product-glide' ) . '</h3>';
		$text( 'org_alt', __( 'Other names (comma separated)', 'product-glide' ) );
		$area( 'org_desc', __( 'Description', 'product-glide' ), 3 );
		$text( 'org_knows', __( 'Topics it knows about (comma separated)', 'product-glide' ) );
		$text( 'org_area', __( 'Country served', 'product-glide' ), 'Bangladesh' );

		echo '<h3 class="pg-set-h">/llms.txt</h3>';
		echo '<p class="pg-muted">' . esc_html__( 'A plain-text summary for AI assistants at yoursite/llms.txt. Products, pages and posts are read live, so it stays up to date by itself.', 'product-glide' ) . ' <a href="' . esc_url( home_url( '/llms.txt' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open', 'product-glide' ) . '</a></p>';
		$check( 'llms_enabled', __( 'Serve /llms.txt', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-2">';
		$text( 'llms_title', __( 'Title (first line)', 'product-glide' ) );
		$text( 'llms_site_name', __( 'Site name used for %sitename% in SEO descriptions', 'product-glide' ) );
		echo '</div>';
		$area( 'llms_summary', __( 'Summary (an empty line starts a new paragraph)', 'product-glide' ), 6 );
		$text( 'llms_facts_h', __( 'Key facts heading', 'product-glide' ) );
		$area( 'llms_facts', __( 'Key facts, one per line ({home} = website address, {shop} = shop address)', 'product-glide' ), 8 );
		$check( 'llms_products', __( 'List products', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-3">';
		$text( 'llms_products_h', __( 'Products heading', 'product-glide' ) );
		$text( 'llms_author_label', __( 'Word before the author', 'product-glide' ) );
		$text( 'llms_pages_label', __( 'Word after the page count', 'product-glide' ) );
		echo '</div><div class="pg-grid pg-grid-2">';
		$text( 'llms_pages', __( 'Pages to list (slugs, comma separated)', 'product-glide' ) );
		$text( 'llms_pages_h', __( 'Pages heading', 'product-glide' ) );
		echo '</div>';
		$check( 'llms_cats', __( 'List blog categories', 'product-glide' ) );
		echo '<div class="pg-grid pg-grid-3">';
		$text( 'llms_cats_h', __( 'Categories heading', 'product-glide' ) );
		$text( 'llms_posts', __( 'Latest posts to list (0 = none)', 'product-glide' ) );
		$text( 'llms_posts_h', __( 'Posts heading', 'product-glide' ) );
		echo '</div>';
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
