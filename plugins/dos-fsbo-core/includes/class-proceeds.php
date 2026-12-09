<?php
/**
 * The seller net-proceeds calculator: [fsbo_net_proceeds], the same widget inside the seller
 * dashboard, and the "<!-- fsbo_net_proceeds -->" marker that guide pages can carry instead of a
 * shortcode. The transfer-tax lines are settings (fsbo_proceeds_taxes), so no market's numbers live
 * in the code. assets/proceeds.js does the math in the browser.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Proceeds {

	const OPTION = 'fsbo_proceeds_taxes';
	const MARKER = 'fsbo_net_proceeds';

	const MAX_CITIES = 400;

	/** Whether the inline config for the shortcode has already been printed on this page. */
	private static $printed = false;

	public static function hooks() {
		add_shortcode( 'fsbo_net_proceeds', array( __CLASS__, 'render' ) );
		add_filter( 'the_content', array( __CLASS__, 'replace_marker' ), 12 );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		// One handle for both the dashboard and the calculator, so the fonts load once.
		wp_register_style( 'fsbo-fonts', 'https://fonts.googleapis.com/css2?family=Oswald:wght@400;500&family=Source+Sans+3:wght@400;600;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_register_script( 'fsbo-proceeds', plugins_url( 'assets/proceeds.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	/** Tax lines as saved, already clean. */
	public static function taxes() {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? self::clean( $value ) : array();
	}

	/** What the script gets. */
	/**
	 * The calculator's settings. Lines may list the cities they apply in (0.24.0); only the seller dashboard
	 * gets those lists (to tick a line's box for the listing's city), the public calculator doesn't.
	 */
	public static function config( $with_cities = false ) {
		$taxes = self::taxes();
		if ( ! $with_cities ) {
			foreach ( $taxes as $i => $line ) {
				unset( $taxes[ $i ]['cities'] );
			}
		}
		return array( 'taxes' => $taxes );
	}

	/**
	 * Clean a list of tax lines. Lines without a label or with a bad basis are dropped. Tiers are
	 * sorted by their "over" price.
	 *
	 * @param mixed $lines Decoded JSON, or an already-saved array.
	 * @return array
	 */
	public static function clean( $lines ) {
		$out = array();
		if ( ! is_array( $lines ) ) {
			return $out;
		}
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$label = isset( $line['label'] ) ? sanitize_text_field( (string) $line['label'] ) : '';
			$basis = isset( $line['basis'] ) ? (string) $line['basis'] : '';
			if ( '' === $label || ! in_array( $basis, array( 'per_1000', 'percent' ), true ) || ! isset( $line['rate'] ) || ! is_numeric( $line['rate'] ) ) {
				continue;
			}
			$item = array(
				'label' => $label,
				'basis' => $basis,
				'rate'  => max( 0.0, (float) $line['rate'] ),
			);
			$tiers = array();
			if ( isset( $line['tiers'] ) && is_array( $line['tiers'] ) ) {
				foreach ( $line['tiers'] as $tier ) {
					if ( is_array( $tier ) && isset( $tier['over'], $tier['rate'] ) && is_numeric( $tier['over'] ) && is_numeric( $tier['rate'] ) ) {
						$tiers[] = array( 'over' => max( 0.0, (float) $tier['over'] ), 'rate' => max( 0.0, (float) $tier['rate'] ) );
					}
				}
				usort(
					$tiers,
					static function ( $a, $b ) {
						return $a['over'] <=> $b['over'];
					}
				);
			}
			if ( $tiers ) {
				$item['tiers'] = $tiers;
			}
			$toggle = isset( $line['toggle_label'] ) ? sanitize_text_field( (string) $line['toggle_label'] ) : '';
			if ( '' !== $toggle ) {
				$item['toggle_label'] = $toggle;
				// Optional, with a toggle only: cities where the box starts ticked on the dashboard (0.24.0).
				$cities = array();
				foreach ( array_slice( (array) ( $line['cities'] ?? array() ), 0, self::MAX_CITIES ) as $city ) {
					$key = is_string( $city ) ? Paperwork::city_key( mb_substr( sanitize_text_field( $city ), 0, 80 ) ) : '';
					if ( '' !== $key ) {
						$cities[ $key ] = true;
					}
				}
				if ( $cities ) {
					$item['cities'] = array_keys( $cities );
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Settings sanitizer for the JSON textarea. Bad JSON keeps the saved value and says why.
	 *
	 * @param mixed $value The submitted text, or an array when saved by code.
	 * @return array
	 */
	public static function sanitize_option( $value ) {
		if ( is_array( $value ) ) {
			return self::clean( $value );
		}
		$text = trim( (string) $value );
		if ( '' === $text ) {
			return array();
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			add_settings_error( self::OPTION, 'fsbo_proceeds_json', __( 'The transfer tax lines are not valid JSON, so they were not saved. Check for a missing comma, quote or bracket.', 'dos-fsbo-core' ) );
			return self::taxes();
		}
		if ( array_keys( $data ) !== range( 0, count( $data ) - 1 ) ) {
			add_settings_error( self::OPTION, 'fsbo_proceeds_json', __( 'The transfer tax lines must be a list in square brackets, one object per tax. They were not saved.', 'dos-fsbo-core' ) );
			return self::taxes();
		}
		$clean = self::clean( $data );
		if ( count( $clean ) !== count( $data ) ) {
			add_settings_error( self::OPTION, 'fsbo_proceeds_json', __( 'Some tax lines were left out: each needs a label, a basis of "per_1000" or "percent", and a numeric rate.', 'dos-fsbo-core' ), 'warning' );
		}
		return $clean;
	}

	/** The settings row: a JSON textarea with an example. */
	public static function settings_field_html() {
		$taxes = self::taxes();
		$json  = $taxes ? wp_json_encode( $taxes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
		return '<textarea id="' . esc_attr( self::OPTION ) . '" name="' . esc_attr( self::OPTION ) . '" rows="12" class="large-text code" spellcheck="false">' . esc_textarea( (string) $json ) . '</textarea>';
	}

	public static function settings_help() {
		return __( 'A JSON list, one object per tax line. "basis" is "per_1000" (dollars per $1,000 of price) or "percent". Optional "tiers" is a list of {"over": price, "rate": rate}: the highest tier the price exceeds replaces the base rate on the whole price. Optional "toggle_label" shows a checkbox with that label, and the line applies only when it is ticked. Optional "cities" (with a toggle) lists the cities where the seller dashboard ticks that box for a listing in one of them. Example: [{"label":"County transfer tax","basis":"per_1000","rate":1.1},{"label":"City transfer tax","basis":"percent","rate":0.5,"tiers":[{"over":5000000,"rate":4.5}],"toggle_label":"The home is inside the city"}]. Leave blank for no tax lines.', 'dos-fsbo-core' );
	}

	/** Enqueue the script and style, returning nothing. Shared by the shortcode and the dashboard. */
	public static function enqueue() {
		wp_enqueue_style( 'fsbo-fonts' );
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-proceeds' );
	}

	public static function render() {
		self::enqueue();
		if ( ! self::$printed ) {
			self::$printed = true;
			wp_add_inline_script( 'fsbo-proceeds', 'window.fsboProceeds = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		}
		return '<div class="fsbo-proceeds" data-fsbo-proceeds="1"><noscript><p>' . esc_html__( 'The net-proceeds calculator needs JavaScript. Please turn it on and reload.', 'dos-fsbo-core' ) . '</p></noscript></div>';
	}

	/** Swap the HTML comment marker in a guide page for the calculator. */
	public static function replace_marker( $content ) {
		if ( ! is_singular( 'page' ) || ! is_main_query() || false === strpos( $content, self::MARKER ) ) {
			return $content;
		}
		$pattern = '#(?:<p>\s*)?<!--\s*' . self::MARKER . '\s*-->(?:\s*</p>)?#';
		if ( ! preg_match( $pattern, $content ) ) {
			return $content;
		}
		$html = self::render();
		return preg_replace_callback(
			$pattern,
			static function () use ( $html ) {
				return $html;
			},
			$content
		);
	}
}
