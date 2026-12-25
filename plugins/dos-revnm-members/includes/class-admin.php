<?php
/**
 * Tools → REVNM Members: two switches, sign-ups, the most-followed cities (the dashboard's input to
 * the content plan) and the member list with a CSV.
 *
 * Purchase prices, loan balances and rents from before 0.3.0 never appear here or in the CSV.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE   = 'revnm-members';
	const OPTION = 'revnm_members';
	const STAGES = array( 'Likely seller', 'Possible seller', 'Buyer', 'Owner', 'Watching' );

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_revnm_members_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_revnm_members_csv', array( __CLASS__, 'csv' ) );
		add_filter( 'dos_accounts_report', array( __CLASS__, 'report' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'needs_accounts' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( __CLASS__, 'link' ) );
	}

	public static function setting( $key ) {
		$o = get_option( self::OPTION, array() );
		return is_array( $o ) && ! empty( $o[ $key ] );
	}

	private static function url( array $args = array() ) {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'tools.php' ) );
	}

	public static function menu() {
		add_management_page( 'REVNM Members', 'REVNM Members', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Settings</a>' );
		return $links;
	}

	public static function needs_accounts() {
		if ( ! function_exists( 'dos_accounts_register_tab' ) && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p><strong>DoS REVNM Members</strong> needs DoS Accounts. Install and activate it to open the member dashboard.</p></div>';
		}
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	public static function save() {
		self::guard( 'revnm_members_save' );
		update_option(
			self::OPTION,
			array(
				'track_box' => ! empty( $_POST['track_box'] ), // phpcs:ignore WordPress.Security.NonceVerification -- guard().
				'home_page' => ! empty( $_POST['home_page'] ), // phpcs:ignore WordPress.Security.NonceVerification -- guard().
				'state_pages' => ! empty( $_POST['state_pages'] ), // phpcs:ignore WordPress.Security.NonceVerification -- guard().
				'city_pages' => isset( $_POST['city_pages'] ) && in_array( $_POST['city_pages'], array( 'trial', 'all' ), true ) ? sanitize_key( $_POST['city_pages'] ) : '', // phpcs:ignore WordPress.Security.NonceVerification -- guard().
				'city_trial' => City_Page::slugs( isset( $_POST['city_trial'] ) ? sanitize_textarea_field( wp_unslash( $_POST['city_trial'] ) ) : '' ), // phpcs:ignore WordPress.Security.NonceVerification -- guard().
				'monthly'   => ! empty( $_POST['monthly'] ), // phpcs:ignore WordPress.Security.NonceVerification -- guard().
			)
		);
		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) );
		exit;
	}

	/* ---------- Reports ---------- */

	/** Members newest first, each with what they track and a computed stage. */
	public static function members( $limit = 0 ) {
		$out = array();
		foreach ( get_users( array( 'role' => \DOS_Accounts\Members::ROLE, 'orderby' => 'registered', 'order' => 'DESC', 'number' => $limit ? $limit : -1 ) ) as $user ) {
			$homes  = Homes::homes( $user->ID );
			$cities = Homes::cities( $user->ID );
			$state  = Questions::state( $user->ID );
			$names  = array();
			foreach ( $cities as $id => $tag ) {
				$city = City_Data::city( $id );
				if ( $city ) {
					$names[] = $city['name'] . ( 'move' === $tag ? ' (considering a move)' : '' );
				}
			}
			$answers = array();
			foreach ( Questions::all() as $key => $q ) {
				$a = Questions::answer_of( $state, $key );
				if ( isset( $q['options'][ $a ] ) ) {
					$answers[] = $q['text'] . ' ' . $q['options'][ $a ];
				}
			}
			$visit = (int) get_user_meta( $user->ID, \DOS_Accounts\Members::LAST_VISIT, true );
			$out[] = array(
				'email'   => function_exists( 'dos_accounts_email' ) ? dos_accounts_email( $user ) : $user->user_email,
				'first'   => $user->first_name,
				'stage'   => Questions::stage_of( $user->ID ),
				'joined'  => substr( $user->user_registered, 0, 10 ),
				'from'    => Track_Box::source( get_user_meta( $user->ID, 'dos_acct_from', true ) ),
				'visit'   => $visit ? gmdate( 'Y-m-d', $visit ) : '',
				'cities'  => implode( '; ', $names ),
				'homes'   => implode(
					'; ',
					array_map(
						static function ( $h ) {
							$city = City_Data::city( $h['page_id'] );
							return Homes::TAGS[ $h['tag'] ] . ' in ' . ( $city ? $city['name'] : '?' ) . ( $h['zip'] ? ' ' . $h['zip'] : '' );
						},
						$homes
					)
				),
				'next'    => Next_Home::line( $user->ID ),
				'answers' => implode( '; ', $answers ),
				'email_on' => dos_accounts_is_member( $user ) && \DOS_Accounts\Lists::is_on( $user->ID, Dashboard::LIST_ID ) && ! \DOS_Accounts\Lists::is_paused( $user->ID ) ? 'yes' : 'no',
			);
		}
		return $out;
	}

	public static function top_cities( $limit = 50 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_id page_id, COUNT(*) n FROM ' . \DOS_Accounts\Store::saved_table() . ' WHERE item_type=%s GROUP BY object_id ORDER BY n DESC, object_id LIMIT %d', Homes::CITY, $limit ) ); // phpcs:ignore WordPress.DB
	}

	/** Counts for DoS Accounts' weekly report. It is emailed, so nothing from the members' answers goes in, labels included. */
	public static function report( $report, $new, $all ) {
		global $wpdb;
		$new    = array_flip( $new );
		$all    = array_flip( $all );
		$cities = array();
		$follow = array();
		$homes  = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, object_id FROM ' . \DOS_Accounts\Store::saved_table() . ' WHERE item_type=%s', Homes::CITY ) ) as $row ) { // phpcs:ignore WordPress.DB
			if ( isset( $all[ (int) $row->user_id ] ) ) {
				$id                             = (int) $row->object_id;
				$follow[ (int) $row->user_id ] = 1;
				$cities[ $id ]                  = isset( $cities[ $id ] ) ? $cities[ $id ] : array( 0, 0 );
				++$cities[ $id ][0];
				$cities[ $id ][1] += isset( $new[ (int) $row->user_id ] ) ? 1 : 0;
			}
		}
		foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT user_id FROM ' . Homes::table() ) as $id ) { // phpcs:ignore WordPress.DB
			if ( isset( $all[ (int) $id ] ) ) {
				$homes[ (int) $id ] = 1;
			}
		}
		$with = static function ( $n, $fresh ) {
			return $n . ( $fresh ? ' (' . $fresh . ' new)' : '' );
		};
		uasort(
			$cities,
			static function ( $a, $b ) {
				return $b <=> $a;
			}
		);
		$top = array();
		foreach ( array_slice( $cities, 0, 5, true ) as $id => $n ) {
			$city = City_Data::city( $id );
			if ( $city ) {
				$top[ $city['name'] ] = $with( $n[0], $n[1] );
			}
		}
		$sources = array();
		foreach ( $report['sources'] as $key => $n ) {
			$sources[ Track_Box::source( $key ) ] = $n;
		}
		$report['sources']                          = $sources;
		$report['sections']['What members track']   = array(
			'Follow a city' => $with( count( $follow ), count( array_intersect_key( $follow, $new ) ) ),
			'Track a home'  => $with( count( $homes ), count( array_intersect_key( $homes, $new ) ) ),
		);
		$report['sections']['Most-followed cities'] = $top;
		$report['url']                              = self::url();
		return $report;
	}

	private static function signups() {
		global $wpdb;
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT MIN(DATE(u.user_registered)) week, COUNT(*) n FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id=u.ID AND m.meta_key=%s AND m.meta_value LIKE %s WHERE u.user_registered > %s GROUP BY YEARWEEK(u.user_registered, 3) ORDER BY week DESC",
				$wpdb->get_blog_prefix() . 'capabilities',
				'%"' . $wpdb->esc_like( \DOS_Accounts\Members::ROLE ) . '"%',
				gmdate( 'Y-m-d', time() - 12 * WEEK_IN_SECONDS )
			)
		);
	}

	/** A spreadsheet runs a cell that starts with one of these as a formula; a quote stops it. */
	public static function cell( $v ) {
		$v = (string) $v;
		return '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ? "'" . $v : $v;
	}

	public static function csv() {
		self::guard( 'revnm_members_csv' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="revnm-members-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Email', 'First name', 'Stage', 'Joined', 'Came from', 'Last visit', 'Cities', 'Homes', 'Next home', 'Answers', 'Monthly email' ), ',', '"', '' );
		foreach ( self::members() as $m ) {
			fputcsv( $out, array_map( array( __CLASS__, 'cell' ), array_values( $m ) ), ',', '"', '' );
		}
		exit;
	}

	public static function render() {
		echo '<div class="wrap"><h1>REVNM Members</h1>';
		if ( ! function_exists( 'dos_accounts_register_tab' ) ) {
			echo '<p>Turn on DoS Accounts first.</p></div>';
			return;
		}
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
		}
		if ( dos_accounts_url() === home_url( '/' ) ) {
			echo '<div class="notice notice-warning"><p>The dashboard page isn\'t published yet. Create and publish it under <a href="' . esc_url( admin_url( 'options-general.php?page=dos-accounts' ) ) . '">Settings → DoS Accounts</a>.</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="revnm_members_save">';
		wp_nonce_field( 'revnm_members_save' );
		echo '<p><label><input type="checkbox" name="track_box" value="1"' . checked( self::setting( 'track_box' ), true, false ) . '> Show the "What’s your home worth?" box on every city page, and carry an address from the homepage search to it</label></p>';
		echo '<p><label><input type="checkbox" name="home_page" value="1"' . checked( self::setting( 'home_page' ), true, false ) . '> Show the new homepage, with a tab each for owners, buyers and people who follow a market</label> (<a href="' . esc_url( Home_Page::preview_url() ) . '">preview it</a>, only you can see it)</p>';
		echo '<p><label><input type="checkbox" name="state_pages" value="1"' . checked( self::setting( 'state_pages' ), true, false ) . '> Show the new state pages, with prices for every city we have numbers for</label> (preview <a href="' . esc_url( State_Page::preview_url( 'washington' ) ) . '">Washington</a> or <a href="' . esc_url( State_Page::preview_url( 'texas' ) ) . '">Texas</a>, only you can see it)</p>';
		echo '<fieldset><legend>New city pages (preview <a href="' . esc_url( City_Page::preview_url( 'seattle-wa' ) ) . '">Seattle</a> or <a href="' . esc_url( City_Page::preview_url( 'houston-tx' ) ) . '">Houston</a>, only you can see it)</legend>';
		foreach ( array( '' => 'Off', 'trial' => 'On for the trial cities below', 'all' => 'On for every city page' ) as $value => $label ) {
			echo '<p><label><input type="radio" name="city_pages" value="' . esc_attr( $value ) . '"' . checked( City_Page::mode(), $value, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p><label for="revnm-city-trial">Trial cities, one address per line, such as seattle-wa</label><br><textarea id="revnm-city-trial" name="city_trial" rows="6" cols="40">' . esc_textarea( implode( "\n", City_Page::trial() ) ) . '</textarea></p></fieldset>';
		echo '<p><label><input type="checkbox" name="monthly" value="1"' . checked( self::setting( 'monthly' ), true, false ) . '> Send the monthly email, starting on the ' . (int) Monthly::DAY . 'th of each month</label></p>';
		echo '<p>Adding a home by its address is <strong>' . ( Lookup::ready() ? 'on' : 'off' ) . '</strong>. It needs DoS City Search and the n8n workflow "REVNM v2 - Home Lookup". My next home uses the workflow "REVNM v2 - Home Match" beside it.</p>';
		echo '<p><button class="button button-primary">Save</button></p></form>';

		$all    = self::members( 500 );
		$counts = array_count_values( array_column( $all, 'stage' ) );
		$stage  = isset( $_GET['stage'] ) ? sanitize_text_field( wp_unslash( $_GET['stage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<h2>Members</h2><p><a href="' . esc_url( self::url() ) . '">All</a> (' . count( $all ) . ')';
		foreach ( self::STAGES as $s ) {
			echo ' | <a href="' . esc_url( self::url( array( 'stage' => rawurlencode( $s ) ) ) ) . '">' . esc_html( $s ) . '</a> (' . (int) ( isset( $counts[ $s ] ) ? $counts[ $s ] : 0 ) . ')';
		}
		echo '</p><p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=revnm_members_csv' ), 'revnm_members_csv' ) ) . '">Download CSV</a> The newest 500 show here; the CSV has everyone. Members were told their details are not shared.</p>';
		self::table(
			array( 'Email', 'First name', 'Stage', 'Joined', 'Came from', 'Last visit', 'Cities', 'Homes', 'Next home', 'Answers', 'Monthly email' ),
			array_filter(
				$all,
				static function ( $m ) use ( $stage ) {
					return '' === $stage || $m['stage'] === $stage;
				}
			),
			'No members yet.'
		);

		$rows = array();
		foreach ( self::top_cities() as $row ) {
			$city   = City_Data::city( $row->page_id );
			$s      = City_Data::snapshot( $row->page_id );
			$rows[] = array( $city ? $city['name'] : 'Page ' . $row->page_id, $row->n, $s ? $s['date'] : 'no data yet' );
		}
		echo '<h2>Most-followed cities</h2>';
		self::table( array( 'City', 'Members', 'Data date' ), $rows, 'Nobody follows a city yet.' );
		$rows = array();
		foreach ( Track_Box::sources() as $name => $n ) {
			$rows[] = array( $name, $n );
		}
		echo '<h2>Where sign-ups came from</h2>';
		self::table( array( 'Button or box', 'Members' ), $rows, 'No sign-ups have been counted yet. Members from before this was added are not counted.' );
		echo '<h2>Sign-ups by week</h2>';
		self::table(
			array( 'Week of', 'Sign-ups' ),
			array_map(
				static function ( $r ) {
					return array( $r->week, $r->n );
				},
				self::signups()
			),
			'No sign-ups in the last 12 weeks.'
		);
		echo '</div>';
	}

	private static function table( array $head, array $rows, $empty ) {
		if ( ! $rows ) {
			echo '<p>' . esc_html( $empty ) . '</p>';
			return;
		}
		echo '<div style="overflow-x:auto"><table class="widefat striped" style="width:auto;min-width:420px"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $v ) {
				echo '<td>' . esc_html( (string) $v ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}
