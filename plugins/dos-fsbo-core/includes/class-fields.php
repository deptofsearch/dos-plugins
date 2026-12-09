<?php
/**
 * The listing field list. One definition per field drives sanitizing, the
 * dashboard form, the wp-admin box and the REST arguments.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Fields {

	const META_PREFIX = '_fsbo_';

	const PROPERTY_TYPES = array(
		'house'         => 'House',
		'condo'         => 'Condo',
		'townhouse'     => 'Townhouse',
		'multi_family'  => 'Multi-family',
		'manufactured'  => 'Manufactured',
		'land'          => 'Land',
		'other'         => 'Other',
	);

	const MAX_PHOTOS       = 30;
	const MAX_FEATURES     = 40;
	const MAX_OPEN_HOUSES  = 10;

	/**
	 * Field name => definition.
	 *
	 * type:   text | textarea | int | float | enum | url | zip | state | lat | lng | features | feature_details | open_houses | ids | ts
	 * owner:  the seller may edit it. System fields are written by the plugin or an admin.
	 * public: safe to expose over wp/v2 for a listing the public can read.
	 * submit: must be present before a listing can be submitted for review.
	 */
	public static function definitions() {
		static $defs = null;
		if ( null !== $defs ) {
			return $defs;
		}
		$defs = array(
			'street'          => array( 'type' => 'text', 'label' => __( 'Street address', 'dos-fsbo-core' ), 'group' => 'address', 'owner' => true, 'public' => true, 'submit' => true, 'max' => 120, 'description' => 'Street address without unit, city or state.' ),
			'unit'            => array( 'type' => 'text', 'label' => __( 'Unit or apartment', 'dos-fsbo-core' ), 'group' => 'address', 'owner' => true, 'public' => true, 'max' => 40, 'description' => 'Unit, apartment or suite.' ),
			'city'            => array( 'type' => 'text', 'label' => __( 'City', 'dos-fsbo-core' ), 'group' => 'address', 'owner' => true, 'public' => true, 'submit' => true, 'max' => 80, 'description' => 'City as displayed.' ),
			'state'           => array( 'type' => 'state', 'label' => __( 'State', 'dos-fsbo-core' ), 'group' => 'address', 'owner' => true, 'public' => true, 'submit' => true, 'description' => 'Two-letter state code.' ),
			'zip'             => array( 'type' => 'zip', 'label' => __( 'ZIP code', 'dos-fsbo-core' ), 'group' => 'address', 'owner' => true, 'public' => true, 'description' => '5-digit ZIP or ZIP+4.' ),
			'lat'             => array( 'type' => 'lat', 'label' => __( 'Latitude', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => true, 'description' => 'Decimal degrees.' ),
			'lng'             => array( 'type' => 'lng', 'label' => __( 'Longitude', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => true, 'description' => 'Decimal degrees.' ),
			'price'           => array( 'type' => 'int', 'label' => __( 'Asking price ($)', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'submit' => true, 'min' => 0, 'max' => 1000000000, 'description' => 'Asking price in dollars.' ),
			'beds'            => array( 'type' => 'float', 'label' => __( 'Bedrooms', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 0, 'max' => 99, 'step' => 1, 'description' => 'Bedrooms.' ),
			'baths'           => array( 'type' => 'float', 'label' => __( 'Bathrooms', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 0, 'max' => 99, 'step' => 0.5, 'description' => 'Bathrooms; halves allowed.' ),
			'sqft'            => array( 'type' => 'int', 'label' => __( 'Living area (sq ft)', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 0, 'max' => 1000000, 'description' => 'Living area in square feet.' ),
			'lot_sqft'        => array( 'type' => 'int', 'label' => __( 'Lot size (sq ft)', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 0, 'max' => 1000000000, 'description' => 'Lot size in square feet.' ),
			'year_built'      => array( 'type' => 'int', 'label' => __( 'Year built', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 1600, 'max' => (int) gmdate( 'Y' ) + 2, 'description' => 'Year built.' ),
			'property_type'   => array( 'type' => 'enum', 'label' => __( 'Property type', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'options' => self::PROPERTY_TYPES, 'description' => 'Property type.' ),
			'hoa_monthly'     => array( 'type' => 'int', 'label' => __( 'HOA dues ($ per month)', 'dos-fsbo-core' ), 'group' => 'facts', 'owner' => true, 'public' => true, 'min' => 0, 'max' => 100000, 'description' => 'Monthly HOA dues in dollars.' ),
			'features'        => array( 'type' => 'features', 'label' => __( 'Features', 'dos-fsbo-core' ), 'group' => 'features', 'owner' => true, 'public' => true, 'description' => 'List of feature names.' ),
			'feature_details' => array( 'type' => 'feature_details', 'label' => __( 'Feature details', 'dos-fsbo-core' ), 'group' => 'features', 'owner' => true, 'public' => true, 'description' => 'Answers to the follow-up questions of ticked features: [{feature, label, value}].' ),
			'open_houses'     => array( 'type' => 'open_houses', 'label' => __( 'Open house times', 'dos-fsbo-core' ), 'group' => 'open_houses', 'owner' => true, 'public' => true, 'description' => 'Open house start and end times.' ),
			'virtual_tour_url' => array( 'type' => 'url', 'label' => __( 'Virtual tour link', 'dos-fsbo-core' ), 'group' => 'tour', 'owner' => true, 'public' => true, 'max' => 500, 'description' => 'http(s) link to a video or 3D tour.' ),
			'photo_ids'       => array( 'type' => 'ids', 'label' => __( 'Photos', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => true, 'description' => 'Ordered attachment IDs; the first is the cover.' ),
			'expires_ts'      => array( 'type' => 'ts', 'label' => __( 'Expires', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'description' => 'Unix time the live listing expires.' ),
			'submitted_ts'    => array( 'type' => 'ts', 'label' => __( 'Submitted', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'description' => 'Unix time of the last submission.' ),
			'approved_ts'     => array( 'type' => 'ts', 'label' => __( 'Approved', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'description' => 'Unix time of the last approval.' ),
			'reject_reason'   => array( 'type' => 'textarea', 'label' => __( 'Rejection reason', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'max' => 1000, 'description' => 'Why the listing was rejected.' ),
			'plan'            => array( 'type' => 'text', 'label' => __( 'Plan', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'max' => 40, 'description' => 'Reserved for the paywall.' ),
			'paid_until_ts'   => array( 'type' => 'ts', 'label' => __( 'Paid until', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'description' => 'Reserved for the paywall.' ),
			'source'          => array( 'type' => 'enum', 'label' => __( 'Source', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'options' => array( 'owner' => 'Owner', 'zillow' => 'Zillow' ), 'description' => 'Where the listing came from: a seller on this site, or the Zillow import.' ),
			'zpid'            => array( 'type' => 'text', 'label' => __( 'Zillow listing ID', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'max' => 20, 'description' => 'Zillow listing id (Zillow homes only).' ),
			'zillow_url'      => array( 'type' => 'url', 'label' => __( 'Zillow page', 'dos-fsbo-core' ), 'group' => 'system', 'owner' => false, 'public' => false, 'max' => 500, 'description' => 'The home\'s page on Zillow (Zillow homes only).' ),
		);
		return $defs;
	}

	public static function meta_key( $name ) {
		return self::META_PREFIX . $name;
	}

	const ADDR_KEY_META = '_fsbo_addr_key';

	/** Street words reduced to one form, so "North Main Street" and "N Main St" match. */
	const STREET_WORDS = array(
		'first' => '1st', 'second' => '2nd', 'third' => '3rd', 'fourth' => '4th', 'fifth' => '5th', 'sixth' => '6th', 'seventh' => '7th', 'eighth' => '8th', 'ninth' => '9th', 'tenth' => '10th',
		'street' => 'st', 'avenue' => 'ave', 'boulevard' => 'blvd', 'drive' => 'dr', 'road' => 'rd', 'lane' => 'ln', 'court' => 'ct', 'place' => 'pl', 'terrace' => 'ter', 'circle' => 'cir', 'parkway' => 'pkwy', 'highway' => 'hwy',
		'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w', 'northeast' => 'ne', 'northwest' => 'nw', 'southeast' => 'se', 'southwest' => 'sw',
	);

	/**
	 * A normalized "street|unit|place" key for matching the same home across sources, or '' without a street.
	 *
	 * @param array $values street, unit, zip, city (any may be missing).
	 */
	public static function address_key( array $values ) {
		$plain = static function ( $text ) {
			$text = strtolower( remove_accents( (string) $text ) );
			return trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^a-z0-9]+/', ' ', $text ) ) );
		};
		$street = $plain( isset( $values['street'] ) ? $values['street'] : '' );
		// "Undisclosed address" and land rows carry no number: they must never match anything.
		if ( '' === $street || ! preg_match( '/\d/', $street ) || count( explode( ' ', $street ) ) < 2 ) {
			return '';
		}
		$words = array();
		foreach ( explode( ' ', $street ) as $word ) {
			$words[] = isset( self::STREET_WORDS[ $word ] ) ? self::STREET_WORDS[ $word ] : $word;
		}
		$unit = strtolower( remove_accents( isset( $values['unit'] ) ? (string) $values['unit'] : '' ) );
		$unit = preg_replace( '/\b(apartment|apt|unit|suite|ste)\b/', '', $unit );
		$unit = preg_replace( '/[^a-z0-9]+/', '', $unit );

		$zip = preg_replace( '/\D+/', '', isset( $values['zip'] ) ? (string) $values['zip'] : '' );
		$place = strlen( $zip ) >= 5 ? substr( $zip, 0, 5 ) : $plain( isset( $values['city'] ) ? $values['city'] : '' );
		return implode( '|', array( implode( ' ', $words ), $unit, $place ) );
	}

	public static function owner_names() {
		$names = array();
		foreach ( self::definitions() as $name => $def ) {
			if ( $def['owner'] ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** Default feature checkboxes. Sellers may still type their own through the API. */
	public static function default_features() {
		$saved = get_option( 'fsbo_features', array() );
		if ( is_array( $saved ) && $saved ) {
			return apply_filters( 'fsbo_default_features', wp_list_pluck( self::feature_catalog(), 'name' ) );
		}
		return apply_filters( 'fsbo_default_features', self::builtin_features() );
	}

	/** The built-in feature names, used when the fsbo_features setting is empty. */
	private static function builtin_features() {
		return (
			array(
				'Garage',
				'Central air',
				'Fireplace',
				'Hardwood floors',
				'Updated kitchen',
				'Updated bathrooms',
				'Finished basement',
				'Fenced yard',
				'Deck or patio',
				'Pool',
				'Solar panels',
				'New roof',
				'Washer and dryer included',
				'Mountain or water view',
				'Pet friendly',
			)
		);
	}

	/**
	 * The shape the dashboard script builds its form from.
	 *
	 * @return array[]
	 */
	public static function form_schema() {
		$out = array();
		foreach ( self::definitions() as $name => $def ) {
			if ( ! $def['owner'] ) {
				continue;
			}
			$item = array(
				'name'     => $name,
				'type'     => $def['type'],
				'label'    => $def['label'],
				'group'    => $def['group'],
				'required' => ! empty( $def['submit'] ) || ( 'zip' === $name && self::service_area()['zips'] ),
			);
			foreach ( array( 'min', 'max', 'step', 'options' ) as $key ) {
				if ( isset( $def[ $key ] ) ) {
					$item[ $key ] = $def[ $key ];
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/* ---------- Service area ---------- */

	/**
	 * The area this site lists homes in, from Settings > FSBO: a ZIP allow-list, an optional
	 * state code and a display name. An empty ZIP list means any ZIP is accepted.
	 *
	 * @return array{name: string, state: string, zips: string[]}
	 */
	public static function service_area() {
		$zips = get_option( 'fsbo_service_zips', array() );
		return array(
			'name'  => (string) get_option( 'fsbo_service_area_name', '' ),
			'state' => strtoupper( (string) get_option( 'fsbo_service_state', '' ) ),
			'zips'  => is_array( $zips ) ? array_values( array_map( 'strval', $zips ) ) : array(),
		);
	}

	/**
	 * The fsbo_features setting: one feature per line (or a list), each optionally followed by
	 * follow-up questions, separated by "|":
	 *
	 *   Garage | Spaces: 1, 2, 3, 4+ | Type: Attached, Detached, Carport
	 *   Updated kitchen | Year updated: #          ("#" = a number box)
	 *   View | Looks out on*: City, Mountain, Ocean ("*" after the label = tick any)
	 *
	 * Lines are trimmed and de-duplicated by feature name; at most MAX_FEATURES.
	 */
	public static function parse_feature_list( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/\r\n|\r|\n/', (string) $value );
		$clean = array();
		$names = array();
		foreach ( $items as $item ) {
			$item = is_scalar( $item ) ? mb_substr( sanitize_text_field( (string) $item ), 0, 400 ) : '';
			$name = trim( explode( '|', $item )[0] );
			if ( '' !== $name && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
				$clean[] = $item;
			}
		}
		return array_slice( $clean, 0, self::MAX_FEATURES );
	}

	/**
	 * The feature checkboxes and their follow-up questions, parsed from the fsbo_features setting
	 * (or the built-in names, which have none).
	 *
	 * @return array[] [ { name, details: [ { label, type: select|multi|number, options } ] } ]
	 */
	public static function feature_catalog() {
		static $cache = null;
		$saved = get_option( 'fsbo_features', array() );
		$key   = md5( wp_json_encode( $saved ) );
		if ( null !== $cache && $cache['key'] === $key ) {
			return $cache['catalog'];
		}
		$lines = is_array( $saved ) && $saved ? $saved : self::builtin_features();
		$out   = array();
		foreach ( $lines as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line ) );
			$name  = mb_substr( array_shift( $parts ), 0, 60 );
			if ( '' === $name ) {
				continue;
			}
			$details = array();
			foreach ( $parts as $part ) {
				$pos = strpos( $part, ':' );
				if ( false === $pos ) {
					continue;
				}
				$label = trim( substr( $part, 0, $pos ) );
				$spec  = trim( substr( $part, $pos + 1 ) );
				$multi = '*' === substr( $label, -1 );
				$label = mb_substr( rtrim( $label, '* ' ), 0, 40 );
				if ( '' === $label ) {
					continue;
				}
				if ( '#' === $spec ) {
					$details[] = array( 'label' => $label, 'type' => 'number', 'options' => array() );
					continue;
				}
				$options = array_values( array_filter( array_map( 'trim', explode( ',', $spec ) ), 'strlen' ) );
				if ( $options ) {
					$details[] = array( 'label' => $label, 'type' => $multi ? 'multi' : 'select', 'options' => array_slice( $options, 0, 20 ) );
				}
			}
			$out[] = array( 'name' => $name, 'details' => array_slice( $details, 0, 6 ) );
		}
		$cache = array( 'key' => $key, 'catalog' => $out );
		return $out;
	}

	/** Follow-up answers keyed "feature|label" for quick lookup. */
	private static function catalog_details() {
		$map = array();
		foreach ( self::feature_catalog() as $feature ) {
			foreach ( $feature['details'] as $detail ) {
				$map[ $feature['name'] . '|' . $detail['label'] ] = $detail;
			}
		}
		return $map;
	}

	/**
	 * Clean follow-up answers against the current catalog. Accepts rows [{feature, label, value}] or a
	 * map {feature: {label: value}}. Unknown features, questions and choices are dropped (the catalog
	 * can change); a number answer that is not a whole number from 0 to 9999 is an error.
	 *
	 * @return array|\WP_Error Rows in catalog order.
	 */
	public static function sanitize_feature_details( $value ) {
		if ( ! is_array( $value ) ) {
			return self::invalid( 'must be a list.' );
		}
		$rows = array();
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) && isset( $item['feature'], $item['label'] ) ) {
				$rows[] = $item;
			} elseif ( is_string( $key ) && is_array( $item ) ) {
				foreach ( $item as $label => $answer ) {
					$rows[] = array( 'feature' => $key, 'label' => $label, 'value' => $answer );
				}
			}
		}
		$known = self::catalog_details();
		$found = array();
		foreach ( $rows as $row ) {
			$id = ( is_scalar( $row['feature'] ) ? (string) $row['feature'] : '' ) . '|' . ( is_scalar( $row['label'] ) ? (string) $row['label'] : '' );
			if ( ! isset( $known[ $id ] ) ) {
				continue;
			}
			$detail = $known[ $id ];
			$answer = isset( $row['value'] ) ? $row['value'] : '';
			if ( 'number' === $detail['type'] ) {
				if ( '' === $answer || null === $answer ) {
					continue;
				}
				if ( ! is_numeric( $answer ) || (float) $answer < 0 || (float) $answer > 9999 || floor( (float) $answer ) != (float) $answer ) { // phpcs:ignore Universal.Operators.StrictComparisons
					return self::invalid( sprintf( '%s (%s) must be a whole number.', $detail['label'], $row['feature'] ) );
				}
				$found[ $id ] = (string) (int) $answer;
			} elseif ( 'multi' === $detail['type'] ) {
				$picked = is_array( $answer ) ? $answer : explode( ',', (string) $answer );
				$picked = array_map( 'trim', array_filter( $picked, 'is_scalar' ) );
				$keep   = array_values( array_intersect( $detail['options'], $picked ) );
				if ( $keep ) {
					$found[ $id ] = implode( ', ', $keep );
				}
			} elseif ( is_scalar( $answer ) && in_array( (string) $answer, $detail['options'], true ) ) {
				$found[ $id ] = (string) $answer;
			}
		}
		$out = array();
		foreach ( $known as $id => $detail ) {
			if ( isset( $found[ $id ] ) ) {
				list( $feature, $label ) = explode( '|', $id, 2 );
				$out[] = array( 'feature' => $feature, 'label' => $label, 'value' => $found[ $id ] );
			}
		}
		return $out;
	}

	/** "Spaces: 2 · Type: Attached" for one feature, or ''. */
	public static function feature_detail_text( $details, $feature ) {
		$parts = array();
		foreach ( is_array( $details ) ? $details : array() as $row ) {
			if ( isset( $row['feature'], $row['label'], $row['value'] ) && $row['feature'] === $feature ) {
				$parts[] = $row['label'] . ': ' . $row['value'];
			}
		}
		return implode( ' · ', $parts );
	}

	/** Pull every 5-digit ZIP out of a list or pasted text; unique and sorted. */
	public static function parse_zip_list( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ' ', array_filter( $value, 'is_scalar' ) );
		}
		preg_match_all( '/(?<!\d)\d{5}(?!\d)/', (string) $value, $found );
		$zips = array_values( array_unique( $found[0] ) );
		sort( $zips );
		return $zips;
	}

	/**
	 * Seller-supplied zip/state values that fall outside the service area, keyed by field name.
	 * Only fields present in $values are checked; empty values are left to the submit check.
	 *
	 * @param array $values Sanitized values.
	 * @return array<string, string>
	 */
	public static function area_errors( array $values ) {
		$area   = self::service_area();
		$where  = '' !== $area['name'] ? $area['name'] : __( 'the area this site covers', 'dos-fsbo-core' );
		$errors = array();
		if ( $area['zips'] && isset( $values['zip'] ) && '' !== $values['zip'] && ! in_array( substr( (string) $values['zip'], 0, 5 ), $area['zips'], true ) ) {
			/* translators: %s: service area name, e.g. a county. */
			$errors['zip'] = sprintf( __( 'is outside %s. This site only lists homes there.', 'dos-fsbo-core' ), $where );
		}
		if ( '' !== $area['state'] && isset( $values['state'] ) && '' !== $values['state'] && $values['state'] !== $area['state'] ) {
			/* translators: %s: two-letter state code. */
			$errors['state'] = sprintf( __( 'must be %s. This site only lists homes there.', 'dos-fsbo-core' ), $area['state'] );
		}
		return $errors;
	}

	/** REST args for the listing write routes, built from the same list. */
	public static function rest_args() {
		$args = array();
		foreach ( self::definitions() as $name => $def ) {
			if ( ! $def['owner'] ) {
				continue;
			}
			$args[ $name ] = array(
				'description'       => $def['description'],
				// Values are checked by Fields::sanitize so a bad one names its field.
				'validate_callback' => '__return_true',
			);
		}
		$args['title']       = array( 'description' => 'Listing headline.', 'type' => 'string', 'validate_callback' => '__return_true' );
		$args['description'] = array( 'description' => 'Listing description (plain text).', 'type' => 'string', 'validate_callback' => '__return_true' );
		return $args;
	}

	/**
	 * Sanitize a set of values, keeping only the named fields.
	 *
	 * @param array    $input Raw values keyed by field name.
	 * @param string[] $names Field names allowed.
	 * @return array{values: array, errors: array}
	 */
	public static function sanitize_set( array $input, array $names ) {
		$defs   = self::definitions();
		$values = array();
		$errors = array();
		foreach ( $names as $name ) {
			if ( ! isset( $defs[ $name ] ) || ! array_key_exists( $name, $input ) ) {
				continue;
			}
			$clean = self::sanitize( $defs[ $name ], $input[ $name ] );
			if ( is_wp_error( $clean ) ) {
				$errors[ $name ] = $clean->get_error_message();
				continue;
			}
			$values[ $name ] = $clean;
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Sanitize one value by its definition. Empty input clears the field ('' or array()).
	 *
	 * @param array $def   Field definition.
	 * @param mixed $value Raw value.
	 * @return mixed|\WP_Error
	 */
	public static function sanitize( array $def, $value ) {
		$type = $def['type'];
		$list = in_array( $type, array( 'features', 'feature_details', 'open_houses', 'ids' ), true );

		if ( null === $value || '' === $value || ( is_array( $value ) && ! $value ) ) {
			return $list ? array() : '';
		}

		switch ( $type ) {
			case 'text':
				if ( ! is_scalar( $value ) ) {
					return self::invalid( 'must be text.' );
				}
				return mb_substr( sanitize_text_field( (string) $value ), 0, isset( $def['max'] ) ? $def['max'] : 200 );

			case 'textarea':
				if ( ! is_scalar( $value ) ) {
					return self::invalid( 'must be text.' );
				}
				return mb_substr( sanitize_textarea_field( (string) $value ), 0, isset( $def['max'] ) ? $def['max'] : 2000 );

			case 'int':
			case 'float':
				if ( ! is_numeric( $value ) ) {
					return self::invalid( 'must be a number.' );
				}
				$number = (float) $value;
				if ( isset( $def['min'] ) && $number < $def['min'] ) {
					return self::invalid( sprintf( 'must be at least %s.', $def['min'] ) );
				}
				if ( isset( $def['max'] ) && $number > $def['max'] ) {
					return self::invalid( sprintf( 'must be at most %s.', $def['max'] ) );
				}
				return 'int' === $type ? (int) round( $number ) : round( $number * 2 ) / 2;

			case 'enum':
				$clean = is_string( $value ) ? strtolower( trim( $value ) ) : '';
				return isset( $def['options'][ $clean ] ) ? $clean : self::invalid( 'must be one of ' . implode( ', ', array_keys( $def['options'] ) ) . '.' );

			case 'url':
				$url = is_string( $value ) ? esc_url_raw( trim( $value ), array( 'http', 'https' ) ) : '';
				if ( '' === $url || ! wp_parse_url( $url, PHP_URL_HOST ) || strlen( $url ) > ( isset( $def['max'] ) ? $def['max'] : 500 ) ) {
					return self::invalid( 'must be an http(s) link.' );
				}
				return $url;

			case 'zip':
				$clean = is_scalar( $value ) ? preg_replace( '/[^0-9\-]/', '', (string) $value ) : '';
				return preg_match( '/^\d{5}(-\d{4})?$/', $clean ) ? $clean : self::invalid( 'must be a 5-digit ZIP or ZIP+4.' );

			case 'state':
				$clean = is_string( $value ) ? strtoupper( trim( $value ) ) : '';
				return preg_match( '/^[A-Z]{2}$/', $clean ) ? $clean : self::invalid( 'must be a two-letter state code.' );

			case 'lat':
				return ( is_numeric( $value ) && abs( (float) $value ) <= 90 ) ? (float) $value : self::invalid( 'must be between -90 and 90.' );

			case 'lng':
				return ( is_numeric( $value ) && abs( (float) $value ) <= 180 ) ? (float) $value : self::invalid( 'must be between -180 and 180.' );

			case 'features':
				if ( ! is_array( $value ) ) {
					return self::invalid( 'must be a list.' );
				}
				$clean = array();
				foreach ( $value as $item ) {
					if ( ! is_scalar( $item ) ) {
						continue;
					}
					$item = mb_substr( sanitize_text_field( (string) $item ), 0, 60 );
					if ( '' !== $item && ! in_array( $item, $clean, true ) ) {
						$clean[] = $item;
					}
				}
				return array_slice( $clean, 0, self::MAX_FEATURES );

			case 'feature_details':
				return self::sanitize_feature_details( $value );

			case 'open_houses':
				return self::sanitize_open_houses( $value );

			case 'ids':
				if ( ! is_array( $value ) ) {
					return self::invalid( 'must be a list of IDs.' );
				}
				return array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) );

			case 'ts':
				return self::to_timestamp( $value );
		}

		return self::invalid( 'unknown field type.' );
	}

	/**
	 * Accepts a Unix timestamp or a date string. Strings without an offset are read in the site timezone.
	 *
	 * @param mixed $value Raw value.
	 * @return int|\WP_Error
	 */
	public static function to_timestamp( $value ) {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return (int) $value;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return self::invalid( 'must be a date and time.' );
		}
		try {
			$date = new \DateTimeImmutable( trim( $value ), wp_timezone() );
		} catch ( \Exception $e ) {
			return self::invalid( 'must be a date and time.' );
		}
		return $date->getTimestamp();
	}

	private static function sanitize_open_houses( $value ) {
		if ( ! is_array( $value ) ) {
			return self::invalid( 'must be a list.' );
		}
		$clean = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				return self::invalid( 'each open house needs a start and end.' );
			}
			$start = isset( $row['start_ts'] ) ? $row['start_ts'] : ( isset( $row['start'] ) ? $row['start'] : null );
			$end   = isset( $row['end_ts'] ) ? $row['end_ts'] : ( isset( $row['end'] ) ? $row['end'] : null );
			if ( null === $start || null === $end || '' === $start || '' === $end ) {
				continue;
			}
			$start = self::to_timestamp( $start );
			$end   = self::to_timestamp( $end );
			if ( is_wp_error( $start ) || is_wp_error( $end ) ) {
				return self::invalid( 'has an unreadable date or time.' );
			}
			if ( $end <= $start ) {
				return self::invalid( 'each end time must be after its start time.' );
			}
			$clean[] = array(
				'start_ts' => $start,
				'end_ts'   => $end,
			);
		}
		usort(
			$clean,
			static function ( $a, $b ) {
				return $a['start_ts'] <=> $b['start_ts'];
			}
		);
		return array_slice( $clean, 0, self::MAX_OPEN_HOUSES );
	}

	private static function invalid( $message ) {
		return new \WP_Error( 'fsbo_invalid_field', $message );
	}
}
