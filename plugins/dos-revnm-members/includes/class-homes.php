<?php
/**
 * What a member tracks: followed cities (DoS Accounts' saved items) and homes in them.
 *
 * Limits: 10 cities, 3 homes per city, 10 homes in all, one marked "My home".
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Homes {

	const CITY         = 'revnm_city';
	const MAX_CITIES   = 10;
	const MAX_PER_CITY = 3;
	const MAX_HOMES    = 10;
	const DB_VERSION   = '2';
	const DB_OPTION    = 'revnm_members_db';
	const TAGS         = array(
		'home'       => 'My home',
		'investment' => 'Investment or rental',
		'second'     => 'Second home',
		'watching'   => 'Watching',
	);
	const CITY_TAGS    = array(
		'watch' => 'Just watching',
		'move'  => 'Considering a move',
	);

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'dos_accounts_delete_user', array( __CLASS__, 'forget' ) );
		add_filter( 'dos_accounts_export', array( __CLASS__, 'export' ), 10, 2 );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'revnm_tracked';
	}

	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * zpid and place_id are set on homes added by address, and empty on homes typed in by hand before
	 * 0.3.0. analysis is Value::clean()'s answer and analyzed is when it was made.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			page_id bigint(20) unsigned NOT NULL,
			zpid varchar(20) NOT NULL DEFAULT '',
			place_id varchar(255) NOT NULL DEFAULT '',
			label varchar(60) NOT NULL DEFAULT '',
			tag varchar(16) NOT NULL,
			facts longtext NOT NULL,
			analysis longtext,
			analyzed int(10) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY by_user (user_id),
			KEY by_zpid (zpid)
			) {$wpdb->get_charset_collate()};"
		);
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			update_option( self::DB_OPTION, self::DB_VERSION );
		}
	}

	private static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ---------- Cities ---------- */

	/** page_id => tag, in the order they were followed. */
	public static function cities( $user_id ) {
		$out = array();
		foreach ( dos_accounts_items( $user_id, self::CITY ) as $id => $item ) {
			$tag        = isset( $item['data']['tag'] ) ? $item['data']['tag'] : '';
			$out[ $id ] = isset( self::CITY_TAGS[ $tag ] ) ? $tag : 'watch';
		}
		return $out;
	}

	public static function follow( $user_id, $page_id, $tag = null ) {
		$mine = self::cities( $user_id );
		if ( ! City_Data::city( $page_id, ! isset( $mine[ $page_id ] ) ) ) {
			return self::error( 'revnm_city', "We don't have a page for that city yet.", 404 );
		}
		if ( null === $tag || ! isset( self::CITY_TAGS[ $tag ] ) ) {
			$tag = isset( $mine[ $page_id ] ) ? $mine[ $page_id ] : 'watch';
		}
		$ok = dos_accounts_save_item( $user_id, self::CITY, $page_id, array( 'tag' => $tag ), self::MAX_CITIES );
		if ( is_wp_error( $ok ) && 'dos_limit' === $ok->get_error_code() ) {
			return self::error( 'revnm_limit', sprintf( 'You can follow up to %d cities. Remove one to add another.', self::MAX_CITIES ), 409 );
		}
		return $ok;
	}

	public static function unfollow( $user_id, $page_id ) {
		foreach ( self::homes( $user_id ) as $home ) {
			if ( $home['page_id'] === (int) $page_id ) {
				return self::error( 'revnm_has_homes', 'You track a home in this city. Remove the home first.', 409 );
			}
		}
		dos_accounts_remove_item( $user_id, self::CITY, $page_id );
		return true;
	}

	/* ---------- Homes ---------- */

	private static function row( $r ) {
		$facts = json_decode( $r->facts, true );
		return array_merge(
			is_array( $facts ) ? $facts : array(),
			array(
				'id'       => (int) $r->id,
				'page_id'  => (int) $r->page_id,
				'label'    => $r->label,
				'tag'      => $r->tag,
				'zpid'     => $r->zpid,
				'analysis' => $r->analysis ? json_decode( $r->analysis, true ) : null,
				'analyzed' => (int) $r->analyzed,
			)
		);
	}

	/** Store a property's analysis with every member who tracks it. */
	public static function analyzed( $zpid, array $analysis, $when ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'analysis' => wp_json_encode( $analysis ), 'analyzed' => (int) $when ), array( 'zpid' => $zpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** The newest stored analysis of a property, whoever tracks it, or null. */
	public static function analysis_of( $zpid ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE zpid=%s AND analyzed>0 ORDER BY analyzed DESC LIMIT 1', $zpid ) ); // phpcs:ignore WordPress.DB
		return $row ? self::row( $row ) : null;
	}

	/** Homes last analyzed before a time, one per property, oldest first. */
	public static function due( $before, $limit ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE id IN ( SELECT MIN(id) FROM " . self::table() . " WHERE zpid<>'' AND analyzed<%d GROUP BY zpid ) ORDER BY analyzed, id LIMIT %d", $before, $limit ) ); // phpcs:ignore WordPress.DB
		return array_map( array( __CLASS__, 'row' ), (array) $rows );
	}

	/** Oldest first, with "My home" in front. */
	public static function homes( $user_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE user_id=%d ORDER BY tag='home' DESC, id", $user_id ) ); // phpcs:ignore WordPress.DB
		return array_map( array( __CLASS__, 'row' ), (array) $rows );
	}

	public static function home( $user_id, $id ) {
		foreach ( self::homes( $user_id ) as $home ) {
			if ( $home['id'] === (int) $id ) {
				return $home;
			}
		}
		return null;
	}

	/** Whether the member already tracks this property. */
	public static function has( $user_id, $zpid ) {
		return '' !== $zpid && in_array( $zpid, array_column( self::homes( $user_id ), 'zpid' ), true );
	}

	/**
	 * Add a home ($id 0) or change one. A new home sends a finished lookup's token, and its address,
	 * city and facts come from that stored lookup, never from the browser. Changing a home changes
	 * its name and tag only.
	 *
	 * @return int|\WP_Error Home ID.
	 */
	public static function save( $user_id, $id, array $in ) {
		$tag   = isset( $in['tag'] ) && is_string( $in['tag'] ) && isset( self::TAGS[ $in['tag'] ] ) ? $in['tag'] : 'watching';
		$label = isset( $in['label'] ) && is_scalar( $in['label'] ) ? trim( mb_substr( sanitize_text_field( (string) $in['label'] ), 0, 60 ) ) : '';
		$found = null;
		if ( ! $id ) {
			$found = Lookup::record( isset( $in['lookup'] ) ? $in['lookup'] : '' );
			if ( ! $found ) {
				return self::error( 'revnm_lookup', 'Please pick the address from the list again.', 409 );
			}
			// Tracking a home follows its city. Outside the lock below, which following takes itself.
			$ok = self::follow( $user_id, $found['page'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		return \DOS_Accounts\Store::locked(
			$user_id,
			static function () use ( $user_id, $id, $tag, $label, $found ) {
				global $wpdb;
				$others = array_filter(
					self::homes( $user_id ),
					static function ( $h ) use ( $id ) {
						return $h['id'] !== (int) $id;
					}
				);
				if ( $id && ! self::home( $user_id, $id ) ) {
					return self::error( 'revnm_home', 'That home is not in your account any more.', 404 );
				}
				if ( $found && self::has( $user_id, $found['zpid'] ) ) {
					return self::error( 'revnm_have', 'You already track ' . $found['address'] . '.', 409 );
				}
				if ( $found && count( $others ) >= self::MAX_HOMES ) {
					return self::error( 'revnm_limit', sprintf( 'You can track up to %d homes. Remove one to add another.', self::MAX_HOMES ), 409 );
				}
				if ( $found && count( array_keys( array_column( $others, 'page_id' ), $found['page'], true ) ) >= self::MAX_PER_CITY ) {
					return self::error( 'revnm_limit', sprintf( 'You can track up to %d homes in one city.', self::MAX_PER_CITY ), 409 );
				}
				if ( 'home' === $tag && in_array( 'home', array_column( $others, 'tag' ), true ) ) {
					return self::error( 'revnm_primary', 'You already have a home marked “My home”. Change that one first.', 409 );
				}
				$now  = gmdate( 'Y-m-d H:i:s' );
				$data = array(
					'label'   => $label,
					'tag'     => $tag,
					'updated' => $now,
				);
				// phpcs:disable WordPress.DB.DirectDatabaseQuery
				if ( $id ) {
					$done = $wpdb->update( self::table(), $data, array( 'id' => (int) $id, 'user_id' => (int) $user_id ) );
				} else {
					$done = $wpdb->insert(
						self::table(),
						$data + array(
							'user_id'  => (int) $user_id,
							'page_id'  => $found['page'],
							'zpid'     => $found['zpid'],
							'place_id' => $found['place_id'],
							'facts'    => wp_json_encode( $found['facts'] + array( 'address' => $found['address'] ) ),
							'created'  => $now,
						)
					);
				}
				// phpcs:enable
				if ( false === $done ) {
					return self::error( 'revnm_db', 'That could not be saved. Please try again.', 500 );
				}
				return $id ? (int) $id : (int) $wpdb->insert_id;
			}
		);
	}

	public static function remove( $user_id, $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id, 'user_id' => (int) $user_id ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	public static function owned( $home ) {
		return 'watching' !== $home['tag'];
	}

	public static function title( $home ) {
		if ( '' !== $home['label'] ) {
			return $home['label'];
		}
		return ! empty( $home['address'] ) ? $home['address'] : self::TAGS[ $home['tag'] ];
	}

	/* ---------- Privacy ---------- */

	public static function forget( $user_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'user_id' => (int) $user_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function export( $groups, $user_id ) {
		$cities = array();
		foreach ( self::cities( $user_id ) as $id => $tag ) {
			$city = City_Data::city( $id );
			$cities[ $city ? $city['name'] : 'Page ' . $id ] = self::CITY_TAGS[ $tag ];
		}
		if ( $cities ) {
			$groups['Followed cities'] = $cities;
		}
		foreach ( self::homes( $user_id ) as $home ) {
			$city                              = City_Data::city( $home['page_id'] );
			$home['city']                      = $city ? $city['name'] : '';
			$home['tag']                       = self::TAGS[ $home['tag'] ];
			$range                             = Value::brief( $home );
			$home['value range']               = $range ? Market::money( $range['low'] ) . ' to ' . Market::money( $range['high'] ) . '. ' . $range['note'] : '';
			$groups[ 'Home ' . $home['id'] ] = array_diff_key( $home, array( 'id' => 1, 'page_id' => 1, 'analysis' => 1, 'analyzed' => 1 ) );
		}
		$next = Next_Home::line( $user_id );
		if ( '' !== $next ) {
			$groups['My next home'] = array( 'The home you want' => $next );
		}
		$answers = array();
		foreach ( Questions::state( $user_id ) as $key => $a ) {
			if ( isset( $a['a'] ) ) {
				$answers[ $key ] = $a['a'];
			}
		}
		if ( $answers ) {
			$groups['Your answers'] = $answers;
		}
		$activity = array(
			'Shown to us as' => Questions::stage_of( $user_id ),
		);
		$opens    = (string) get_user_meta( $user_id, Questions::OPENS, true );
		if ( '' !== $opens ) {
			$activity['Days you opened "If you listed today"'] = $opens;
		}
		$looked = array_filter( array_map( 'intval', (array) get_user_meta( $user_id, Lookup::LOG, true ) ) );
		if ( $looked ) {
			$activity['Address lookups'] = implode( ', ', array_map( static function ( $t ) {
				return gmdate( 'Y-m-d H:i', $t );
			}, $looked ) );
		}
		$groups['Activity'] = $activity;
		return $groups;
	}
}
