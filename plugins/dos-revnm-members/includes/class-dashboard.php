<?php
/**
 * The dashboard's tabs and the revnm/v1/me routes behind them.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	const LIST_ID = 'revnm_monthly';

	public static function hooks() {
		add_action( 'dos_accounts_register', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'dos_accounts_page', array( __CLASS__, 'page' ) );
	}

	/** What the account page is called here, when it is made from Settings → DoS Accounts. */
	public static function page() {
		return array(
			'title' => 'My Home Values',
			'slug'  => 'my-home-values',
		);
	}

	public static function register() {
		Track_Box::register_assets();
		wp_register_script( 'revnm-members', plugins_url( 'assets/members.js', PLUGIN_FILE ), array( 'dos-accounts', 'revnm-door' ), VERSION, true );
		wp_register_style( 'revnm-members', plugins_url( 'assets/members.css', PLUGIN_FILE ), array( 'dos-accounts', 'revnm-door' ), VERSION );
		$assets = array(
			'scripts' => array( 'revnm-members' ),
			'styles'  => array( 'revnm-members' ),
		);
		dos_accounts_register_tab( 'overview', array( 'label' => 'Overview', 'order' => 10 ) + $assets );
		dos_accounts_register_tab( 'cities', array( 'label' => 'My cities', 'order' => 20 ) + $assets );
		dos_accounts_register_tab( 'homes', array( 'label' => 'My homes', 'order' => 30 ) + $assets );
		dos_accounts_register_tab( 'next', array( 'label' => 'My next home', 'order' => 35 ) + $assets );
		dos_accounts_register_tab( 'info', array( 'label' => 'Your info', 'order' => 40 ) + $assets );
		dos_accounts_register_list(
			self::LIST_ID,
			array(
				'label'       => 'Monthly home value update',
				'description' => 'Once a month: the new numbers for your cities and your home.',
				'default'     => true,
			)
		);
	}

	public static function routes() {
		if ( ! class_exists( '\DOS_Accounts\Rest' ) ) {
			return;
		}
		$add = static function ( $path, $method, $fn ) {
			register_rest_route(
				'revnm/v1',
				'/me/' . $path,
				array(
					'methods'             => $method,
					'permission_callback' => array( '\DOS_Accounts\Rest', 'member_only' ),
					'callback'            => static function ( $req ) use ( $fn ) {
						$out = self::$fn( wp_get_current_user(), $req );
						return is_wp_error( $out ) ? $out : \DOS_Accounts\Rest::reply( $out );
					},
				)
			);
		};
		$add( 'overview', 'GET', 'overview' );
		$add( 'search', 'GET', 'search' );
		$add( 'front', 'GET', 'front' );
		$add( 'door/(?P<id>\d+)', 'GET', 'door' );
		$add( 'cities', 'GET', 'cities' );
		$add( 'cities', 'POST', 'follow' );
		$add( 'cities/(?P<id>\d+)', 'DELETE', 'unfollow' );
		$add( 'homes', 'GET', 'homes' );
		$add( 'homes', 'POST', 'save_home' );
		$add( 'homes/lookup', 'POST', 'look_up' );
		$add( 'homes/(?P<id>\d+)', 'DELETE', 'remove_home' );
		$add( 'homes/(?P<id>\d+)/value', 'POST', 'value' );
		$add( 'homes/(?P<id>\d+)/opened', 'POST', 'opened' );
		$add( 'next', 'GET', 'next_home' );
		$add( 'next', 'POST', 'save_next' );
		$add( 'next', 'DELETE', 'clear_next' );
		$add( 'next/(?P<id>\d+)', 'POST', 'search_next' );
		$add( 'answers', 'GET', 'answers' );
		$add( 'answers', 'POST', 'answer' );
	}

	/* ---------- Pieces ---------- */

	/** Everything a city card shows. Null when the page is gone. */
	public static function city_card( $id, $tag ) {
		$city = City_Data::city( $id );
		if ( ! $city ) {
			return array(
				'id'      => (int) $id,
				'name'    => 'City no longer available',
				'tag'     => $tag,
				'hasData' => false,
				'gone'    => true,
			);
		}
		$s    = City_Data::snapshot( $id );
		$card = array(
			'id'       => $city['id'],
			'name'     => $city['name'],
			'url'      => $city['url'],
			'tag'      => $tag,
			'sentence' => Market::sentence( $s, $city['city'] ),
			'hasData'  => $s && $s['summary']['All']['count'] > 0,
		);
		if ( ! $card['hasData'] ) {
			return $card;
		}
		$all          = $s['summary']['All'];
		$card['mode'] = $s['mode'];
		$card['date'] = Market::date( $s['date'], 'M j, Y' );
		$card['prev'] = $s['prev'] ? Market::date( $s['prev']['date'] ) : '';
		$card['all']  = $all;
		$card['change'] = array();
		foreach ( array( 'median', 'ppsf', 'count', 'days' ) as $field ) {
			$card['change'][ $field ] = Market::change( $s, $field );
		}
		$card['partial'] = ! empty( $s['partial'] );
		$card['capped']  = $card['partial'] || ! empty( $s['capped'] );
		$card['zips']    = isset( $s['zips'] ) ? $s['zips'] : array();
		$card['beds']    = isset( $s['beds'] ) ? $s['beds'] : array();
		$state           = City_Data::state_pace( $id, $city['state'], $s['date'] );
		$card['prices']  = Market::ranges( $s, $city['city'], gmdate( 'Y-m-d' ), $state );
		$card['advice']  = Value::ADVICE;
		$card['house']   = $s['summary']['singleFamily'];
		$card['condo']   = $s['summary']['condoTownhome'];
		$card['history'] = array_slice( City_Data::history( $id ), -12 );
		$card['speed']   = Market::speed( $s, City_Data::rows( $id ), $city['city'], gmdate( 'Y-m-d' ), $state );
		// Price ranges come with their own count of every sale, so the city's line and the section under it agree.
		if ( ! empty( $card['prices']['groups'][0]['speed']['counts'] ) ) {
			$card['speed'] = $card['prices']['groups'][0]['speed'];
		}
		return $card;
	}

	/** Whether a city's numbers arrived after the member's last visit. */
	private static function fresh( $user_id, $id ) {
		$since = (int) get_user_meta( $user_id, \DOS_Accounts\Members::PREV_VISIT, true );
		$s     = City_Data::snapshot( $id );
		return $since && $s && $s['received'] > $since;
	}

	private static function city_cards( $user_id ) {
		$out = array();
		foreach ( Homes::cities( $user_id ) as $id => $tag ) {
			$out[] = self::city_card( $id, $tag ) + array( 'fresh' => self::fresh( $user_id, $id ) );
		}
		return $out;
	}

	/** A home as the member sees it: facts, value range and the market around it. */
	public static function home_card( array $home ) {
		$city = City_Data::city( $home['page_id'] );
		return array(
			'id'    => $home['id'],
			'title' => Homes::title( $home ),
			'city'  => $city ? $city['name'] : '',
			'owned' => Homes::owned( $home ),
			'facts' => array_diff_key( $home, array( 'analysis' => 1, 'analyzed' => 1 ) ),
			'range' => Value::brief( $home ),
			'value' => Value::card( $home, $city ),
			'place' => $home['analysis'] ? Value::placing( $home['analysis'] ) : '',
			'due'   => Value::due( $home ),
		);
	}

	public static function news( array $page_ids, $limit = 3 ) {
		$out    = array();
		$oldest = gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS );
		foreach ( $page_ids as $id ) {
			$items = get_post_meta( $id, 'revnm_news', true );
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				if ( ! empty( $item['title'] ) && ! empty( $item['url'] ) && ! empty( $item['publishedAt'] ) && $item['publishedAt'] >= $oldest ) {
					$out[ $item['url'] ] = array(
						'title'   => self::headline( $item['title'] ),
						'url'     => $item['url'],
						'source'  => isset( $item['source'] ) ? $item['source'] : '',
						'summary' => isset( $item['summary'] ) ? $item['summary'] : '',
						'sort'    => $item['publishedAt'],
						'date'    => Market::date( $item['publishedAt'] ),
					);
				}
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b['sort'], $a['sort'] );
			}
		);
		return array_slice( $out, 0, $limit );
	}

	/** A page title without the site's branding after a bar: "Rates hold – A Name | A Team" is "Rates hold". */
	public static function headline( $title ) {
		$parts = preg_split( '/\s+\|\s+/u', $title );
		if ( count( $parts ) < 2 || mb_strlen( $parts[0] ) < 20 ) {
			return $title;
		}
		$short = preg_replace( '/\s+[–—-]\s+[^–—]{1,40}$/u', '', $parts[0] );
		return mb_strlen( $short ) < 20 ? $parts[0] : $short;
	}

	/** The city to lead with: My home's, else the first one followed. */
	public static function lead_city( array $cities, array $homes ) {
		if ( $homes && 'home' === $homes[0]['tag'] ) {
			return $homes[0]['page_id'];
		}
		return $cities ? (int) array_keys( $cities )[0] : 0;
	}

	/* ---------- Routes ---------- */

	private static function overview( $user ) {
		$cities = Homes::cities( $user->ID );
		$homes  = Homes::homes( $user->ID );
		$lead   = self::lead_city( $cities, $homes );
		if ( isset( $cities[ $lead ] ) ) {
			$cities = array( $lead => $cities[ $lead ] ) + $cities;
		}
		$cards = array();
		foreach ( $cities as $id => $tag ) {
			$card          = array_intersect_key( self::city_card( $id, $tag ), array_flip( array( 'id', 'name', 'hasData', 'gone', 'mode', 'date', 'prev', 'all', 'change', 'partial', 'speed' ) ) );
			$card['fresh'] = self::fresh( $user->ID, $id );
			$cards[]       = $card;
		}
		return array(
			'homes'    => array_map( array( __CLASS__, 'home_line' ), $homes ),
			'cities'   => $cards,
			'next'     => Next_Home::saved( $user->ID ) ? Next_Home::view( $user->ID ) : null,
			'advice'   => Value::ADVICE,
			'news'     => self::news( array_keys( $cities ) ),
			'question' => Questions::for_member( $user ),
		);
	}

	/** A home on the Overview: its card without the sales and listings behind it. */
	private static function home_line( array $home ) {
		$card = self::home_card( $home );
		$v    = $card['value'];
		return array(
			'id'       => $card['id'],
			'title'    => $card['title'],
			'city'     => $card['city'],
			'tag'      => Homes::TAGS[ $home['tag'] ],
			'estimate' => $v && $v['estimate'] ? array_intersect_key( $v['estimate'], array_flip( array( 'low', 'mid', 'high', 'confidence', 'count' ) ) ) : null,
			'label'    => $v && $v['speed'] ? $v['speed']['label'] : '',
			'months'   => $v && $v['speed'] ? $v['speed']['monthsOfSupply'] : null,
			'date'     => $v ? $v['date'] : '',
		);
	}

	/** What a member sees in the box on one city's page: their home there, or whether they follow it. */
	private static function door( $user, $req ) {
		$id   = (int) $req['id'];
		$city = City_Data::city( $id, true );
		if ( ! $city ) {
			return new \WP_Error( 'revnm_city', "We don't have a page for that city yet.", array( 'status' => 404 ) );
		}
		$here = array_values(
			array_filter(
				Homes::homes( $user->ID ),
				static function ( $home ) use ( $id ) {
					return $home['page_id'] === $id;
				}
			)
		);
		$out  = array(
			'follows' => isset( Homes::cities( $user->ID )[ $id ] ),
			'change'  => self::moved( City_Data::snapshot( $id ), $city['city'] ),
			'more'    => count( $here ) > 1,
			'home'    => null,
		);
		if ( $here ) {
			// Homes come with "My home" first.
			$out['home'] = self::home_brief( $here[0] );
		}
		return $out;
	}

	/** A home in a few words, for the box on a city page and the homepage. */
	public static function home_brief( array $home ) {
		$line = self::home_line( $home );
		$e    = $line['estimate'];
		return array(
			'id'         => $line['id'],
			'title'      => $line['title'],
			'range'      => $e ? '$' . number_format( $e['low'] ) . ' – $' . number_format( $e['high'] ) : '',
			'confidence' => $e ? (string) $e['confidence'] : '',
			'speed'      => $line['label'],
			'months'     => $line['months'],
		);
	}

	/** The top of the homepage. */
	private static function front( $user ) {
		return Home_Page::mine( $user->ID );
	}

	/** "Kennewick's median sale price is down 1% since Dec 16.", or '' when there is nothing to compare. */
	public static function moved( $s, $city ) {
		if ( ! $s || empty( $s['prev'] ) || ! empty( $s['partial'] ) ) {
			return '';
		}
		$n = Market::change( $s, 'median' );
		if ( null === $n ) {
			return '';
		}
		$n = (int) round( $n );
		return sprintf( '%s’s median %s price is %s since %s.', $city, 'active' === $s['mode'] ? 'asking' : 'sale', 0 === $n ? 'about the same' : ( $n > 0 ? 'up ' : 'down ' ) . abs( $n ) . '%', Market::date( $s['prev']['date'] ) );
	}

	private static function search( $user, $req ) {
		return is_string( $req['q'] ) ? City_Data::search( $req['q'] ) : array();
	}

	private static function cities( $user ) {
		return array(
			'cities' => self::city_cards( $user->ID ),
			'max'    => Homes::MAX_CITIES,
			'tags'   => Homes::CITY_TAGS,
		);
	}

	private static function follow( $user, $req ) {
		$ok = Homes::follow( $user->ID, (int) $req['id'], is_string( $req['tag'] ) ? $req['tag'] : null );
		return is_wp_error( $ok ) ? $ok : self::cities( $user );
	}

	private static function unfollow( $user, $req ) {
		$ok = Homes::unfollow( $user->ID, (int) $req['id'] );
		return is_wp_error( $ok ) ? $ok : self::cities( $user );
	}

	private static function homes( $user ) {
		$cities = array();
		foreach ( array_keys( Homes::cities( $user->ID ) ) as $id ) {
			$city = City_Data::city( $id );
			if ( $city ) {
				$cities[] = array( 'id' => $id, 'name' => $city['name'] );
			}
		}
		return array(
			'homes'  => array_map( array( __CLASS__, 'home_card' ), Homes::homes( $user->ID ) ),
			'cities' => $cities,
			'tags'   => Homes::TAGS,
			'max'    => Homes::MAX_HOMES,
			'lookup' => Lookup::ready(),
		);
	}

	/** The home at a picked address, for the member to confirm. Nothing is saved to the account yet. */
	private static function look_up( $user, $req ) {
		return Lookup::find( $user->ID, (array) $req->get_json_params() );
	}

	private static function save_home( $user, $req ) {
		$ok = Homes::save( $user->ID, (int) $req['id'], (array) $req->get_json_params() );
		return is_wp_error( $ok ) ? $ok : self::homes( $user );
	}

	private static function remove_home( $user, $req ) {
		Homes::remove( $user->ID, (int) $req['id'] );
		return self::homes( $user );
	}

	/** Works out one home's value when it has none or an old one, and answers with its card. */
	private static function value( $user, $req ) {
		$home = Homes::home( $user->ID, (int) $req['id'] );
		if ( ! $home ) {
			return new \WP_Error( 'revnm_home', 'That home is not in your account any more.', array( 'status' => 404 ) );
		}
		$ok = Value::refresh( $home );
		return is_wp_error( $ok ) ? $ok : self::home_card( Homes::home( $user->ID, $home['id'] ) );
	}

	/** The member opened "If you listed today" for a home of theirs. */
	private static function opened( $user, $req ) {
		$home = Homes::home( $user->ID, (int) $req['id'] );
		if ( $home && Homes::owned( $home ) ) {
			Questions::opened_report( $user->ID );
		}
		return array( 'ok' => true );
	}

	private static function answers( $user ) {
		$next = Next_Home::saved( $user->ID );
		return Questions::info( $user->ID ) + array(
			'next' => $next ? array(
				'budget'  => Next_Home::budget( $next['home'] ),
				'details' => Next_Home::details( $next['home'] ),
			) : null,
		);
	}

	private static function next_home( $user ) {
		return Next_Home::tab( $user->ID );
	}

	private static function save_next( $user, $req ) {
		$ok = Next_Home::save( $user->ID, (array) $req->get_json_params() );
		return is_wp_error( $ok ) ? $ok : self::next_home( $user );
	}

	private static function clear_next( $user ) {
		Next_Home::clear( $user->ID );
		return self::next_home( $user );
	}

	/** One city of the comparison. The page asks for each city that has no answer yet. */
	private static function search_next( $user, $req ) {
		return Next_Home::search( $user->ID, (int) $req['id'] );
	}

	private static function answer( $user, $req ) {
		$ok = Questions::set( $user->ID, $req['key'], $req['answer'], ! empty( $req['skip'] ) );
		return is_wp_error( $ok ) ? $ok : self::answers( $user );
	}
}
