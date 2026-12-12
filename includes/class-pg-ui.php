<?php
/**
 * Small building blocks for the settings screens: feature cards with an on/off
 * switch, labelled fields with help text, and a preview panel. The look lives in
 * assets/css/admin.css (".pg-fx…") and the behaviour in assets/js/settings-ui.js.
 *
 * @package ProductGlide
 */

defined( 'ABSPATH' ) || exit;

class PG_UI {

	/**
	 * Opens a feature card.
	 *
	 * @param array $a id, icon (dashicon name), tone (blue|green|amber|violet|rose|slate),
	 *                 title, desc, switch (field name or ''), on (bool), auto (bool: badge
	 *                 follows whether any field inside is filled), open (bool), preview (bool).
	 */
	public static function card_open( $a ) {
		$a = wp_parse_args(
			$a,
			array( 'id' => '', 'icon' => 'admin-generic', 'tone' => 'blue', 'title' => '', 'desc' => '', 'switch' => '', 'on' => false, 'auto' => false, 'open' => false, 'preview' => false, 'count' => '', 'badge' => true )
		);
		$cls = 'pg-fx' . ( $a['on'] ? ' is-on' : '' ) . ( $a['open'] ? ' is-open' : '' ) . ( $a['preview'] ? ' has-prev' : '' );
		echo '<section class="' . esc_attr( $cls ) . '" id="pg-fx-' . esc_attr( $a['id'] ) . '" data-fx' . ( $a['auto'] ? ' data-fx-auto' : '' ) . '>';
		echo '<header class="pg-fx-head" data-fx-toggle tabindex="0" role="button" aria-expanded="' . ( $a['open'] ? 'true' : 'false' ) . '">';
		echo '<span class="pg-fx-ic pg-tone-' . esc_attr( $a['tone'] ) . '"><span class="dashicons dashicons-' . esc_attr( $a['icon'] ) . '"></span></span>';
		echo '<span class="pg-fx-tt"><b>' . esc_html( $a['title'] ) . '</b>';
		if ( '' !== $a['desc'] ) {
			echo '<small>' . esc_html( $a['desc'] ) . '</small>';
		}
		echo '</span>';
		if ( '' !== $a['count'] ) {
			echo '<span class="pg-fx-count">' . esc_html( $a['count'] ) . '</span>';
		}
		if ( $a['badge'] ) {
			echo '<span class="pg-fx-badge"><span class="on">' . esc_html__( 'On', 'product-glide' ) . '</span><span class="off">' . esc_html( $a['auto'] ? __( 'Not set', 'product-glide' ) : __( 'Off', 'product-glide' ) ) . '</span></span>';
		}
		if ( '' !== $a['switch'] ) {
			echo '<label class="pg-switch" title="' . esc_attr__( 'Turn on or off', 'product-glide' ) . '"><input type="checkbox" name="' . esc_attr( $a['switch'] ) . '" value="1" data-fx-switch ' . checked( $a['on'], true, false ) . '><i></i></label>';
		}
		echo '<span class="pg-fx-chev dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>';
		echo '</header><div class="pg-fx-body"><div class="pg-fx-main">';
	}

	/** Ends the fields column; what follows goes in the preview column. */
	public static function preview_open( $title = '', $hint = '' ) {
		echo '</div><aside class="pg-fx-prev"><div class="pg-prev-h"><span class="dashicons dashicons-visibility"></span> ' . esc_html( '' !== $title ? $title : __( 'Preview: what customers see', 'product-glide' ) ) . '</div>';
		if ( '' !== $hint ) {
			echo '<p class="pg-prev-hint">' . esc_html( $hint ) . '</p>';
		}
	}

	public static function card_close( $has_preview = false ) {
		echo $has_preview ? '</aside>' : '</div>';
		echo '</div></section>';
	}

	/** A sub-heading inside a card. */
	public static function sub( $text, $hint = '' ) {
		echo '<div class="pg-fx-sub"><b>' . esc_html( $text ) . '</b>' . ( '' !== $hint ? '<span>' . esc_html( $hint ) . '</span>' : '' ) . '</div>';
	}

	public static function help( $text ) {
		echo '<p class="pg-fx-help">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A text field. $o: help, ph, prefix (e.g. ৳), wide (bool), attrs (raw, already escaped), id.
	 */
	public static function text( $name, $value, $label, $o = array() ) {
		$o  = wp_parse_args( $o, array( 'help' => '', 'ph' => '', 'prefix' => '', 'attrs' => '', 'id' => '', 'type' => 'text' ) );
		$id = '' !== $o['id'] ? $o['id'] : 'pg-f-' . md5( $name );
		echo '<div class="pg-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '' !== $o['prefix'] ? '<span class="pg-affix"><i>' . esc_html( $o['prefix'] ) . '</i>' : '';
		echo '<input type="' . esc_attr( $o['type'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $o['ph'] ) . '" ' . $o['attrs'] . '>'; // phpcs:ignore -- attrs are built by the caller with esc_attr.
		echo '' !== $o['prefix'] ? '</span>' : '';
		if ( '' !== $o['help'] ) {
			echo '<small class="pg-fx-hint">' . esc_html( $o['help'] ) . '</small>';
		}
		echo '</div>';
	}

	public static function area( $name, $value, $label, $o = array() ) {
		$o  = wp_parse_args( $o, array( 'help' => '', 'ph' => '', 'rows' => 3, 'attrs' => '', 'id' => '', 'code' => false ) );
		$id = '' !== $o['id'] ? $o['id'] : 'pg-f-' . md5( $name );
		echo '<div class="pg-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . (int) $o['rows'] . '" placeholder="' . esc_attr( $o['ph'] ) . '"' . ( $o['code'] ? ' class="pg-code" spellcheck="false"' : '' ) . ' ' . $o['attrs'] . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore
		if ( '' !== $o['help'] ) {
			echo '<small class="pg-fx-hint">' . esc_html( $o['help'] ) . '</small>';
		}
		echo '</div>';
	}

	/** A plain on/off row inside a card (not the card's own switch). */
	public static function toggle( $name, $on, $label, $help = '' ) {
		echo '<label class="pg-toggle-row"><span class="pg-switch pg-switch-sm"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $on, true, false ) . '><i></i></span><span><b>' . esc_html( $label ) . '</b>' . ( '' !== $help ? '<small>' . esc_html( $help ) . '</small>' : '' ) . '</span></label>';
	}

	/** Collapsible "More options" block. */
	public static function more_open( $label = '' ) {
		echo '<details class="pg-more"><summary>' . esc_html( '' !== $label ? $label : __( 'More options', 'product-glide' ) ) . '</summary><div class="pg-more-in">';
	}

	public static function more_close() {
		echo '</div></details>';
	}

	/** Numbered "how it works" steps. */
	public static function steps( $items ) {
		echo '<ol class="pg-fx-steps">';
		foreach ( $items as $t ) {
			echo '<li>' . esc_html( $t ) . '</li>';
		}
		echo '</ol>';
	}
}
