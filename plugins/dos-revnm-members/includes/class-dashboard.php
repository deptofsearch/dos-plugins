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
		wp_register_script( 'revnm-members', plugins_url( 'assets/members.js', PLUGIN_FILE ), array( 'dos-accounts' ), VERSION, true );
		wp_register_style( 'revnm-members', plugins_url( 'assets/members.css', PLUGIN_FILE ), array( 'dos-accounts' ), VERSION );
		$assets = array(
			'scripts' => array( 'revnm-members' ),
			'styles'  => array( 'revnm-members' ),
		);
		dos_accounts_register_tab( 'overview', array( 'label' => 'Overview', 'order' => 10 ) + $assets );
		dos_accounts_register_tab( 'cities', array( 'label' => 'My cities', 'order' => 20 ) + $assets );
		dos_accounts_register_tab( 'homes', array( 'label' => 'My homes', 'order' => 30 ) + $assets );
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
		$add( 'cities', 'GET', 'cities' );
		$add( 'cities', 'POST', 'follow' );
		$add( 'cities/(?P<id>\d+)', 'DELETE', 'unfollow' );
		$add( 'homes', 'GET', 'homes' );
		$add( 'homes', 'POST', 'save_home' );
		$add( 'homes/lookup', 'POST', 'look_up' );
		$add( 'homes/(?P<id>\d+)', 'DELETE', 'remove_home' );
		$add( 'homes/(?P<id>\d+)/report', 'GET', 'report' );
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
		$card['all']  = $all + array( 'pace' => Market::pace( $all['perDay'] ) );
		$card['change'] = array();
		foreach ( array( 'median', 'ppsf', 'count', 'days' ) as $field ) {
			$card['change'][ $field ] = Market::change( $s, $field );
		}
		$card['house']   = $s['summary']['singleFamily'];
		$card['condo']   = $s['summary']['condoTownhome'];
		$card['history'] = array_slice( City_Data::history( $id ), -12 );
		$card['speed']   = Market::speed( null, $s, City_Data::rows( $id ), $city['city'], gmdate( 'Y-m-d' ) );
		return $card;
	}

	private static function city_cards( $user_id ) {
		$out = array();
		foreach ( Homes::cities( $user_id ) as $id => $tag ) {
			$out[] = self::city_card( $id, $tag );
		}
		return $out;
	}

	/** A home as the member sees it: facts, value range and equity. */
	public static function home_card( array $home ) {
		$city  = City_Data::city( $home['page_id'] );
		$name  = $city ? $city['city'] : 'your city';
		$range = Market::value_range( $home, City_Data::snapshot( $home['page_id'] ), City_Data::rows( $home['page_id'] ), $name );
		if ( $range ) {
			$range['date'] = Market::date( $range['date'], 'M j, Y' );
		}
		return array(
			'id'     => $home['id'],
			'title'  => Homes::title( $home ),
			'city'   => $city ? $city['name'] : '',
			'owned'  => Homes::owned( $home ),
			'facts'  => $home,
			'range'  => $range,
			'equity' => Homes::owned( $home ) ? Market::equity( $home, $range ) : null,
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
						'title'  => $item['title'],
						'url'    => $item['url'],
						'source' => isset( $item['source'] ) ? $item['source'] : '',
						'sort'   => $item['publishedAt'],
						'date'   => Market::date( $item['publishedAt'] ),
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
		$todo   = array();
		$since  = (int) get_user_meta( $user->ID, \DOS_Accounts\Members::PREV_VISIT, true );
		if ( ! $cities ) {
			$todo[] = array( 'text' => 'Follow your first city', 'tab' => 'cities' );
		}
		if ( ! $homes ) {
			$todo[] = array( 'text' => 'Add your home’s address to see its value range', 'tab' => 'homes' );
		}
		foreach ( array_keys( $cities ) as $id ) {
			$s = City_Data::snapshot( $id );
			if ( $since && $s && $s['received'] > $since && count( $todo ) < 4 ) {
				$city   = City_Data::city( $id );
				$todo[] = array( 'text' => ( $city ? $city['city'] : 'A city you follow' ) . ' has new numbers since your last visit', 'tab' => 'cities' );
			}
		}
		if ( $cities && count( $cities ) < 2 && count( $todo ) < 4 ) {
			$todo[] = array( 'text' => 'Follow a nearby city to compare', 'tab' => 'cities' );
		}
		$reading = array();
		$city    = $lead ? City_Data::city( $lead ) : null;
		if ( $city ) {
			if ( $city['url'] ) {
				$reading[] = array( 'title' => $city['city'] . ' prices by ZIP code, size and age', 'url' => $city['url'] );
			}
			$hub = City_Data::state_hub( $city['state'] );
			if ( $hub ) {
				$reading[] = $hub;
			}
		}
		return array(
			'city'     => $lead ? self::city_card( $lead, isset( $cities[ $lead ] ) ? $cities[ $lead ] : 'watch' ) : null,
			'home'     => $homes && 'home' === $homes[0]['tag'] ? self::home_card( $homes[0] ) : null,
			'todo'     => $todo,
			'news'     => self::news( array_keys( $cities ) ),
			'reading'  => $reading,
			'question' => Questions::for_member( $user ),
		);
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

	/** "If you listed today" for one home. */
	private static function report( $user, $req ) {
		$home = Homes::home( $user->ID, (int) $req['id'] );
		if ( ! $home ) {
			return new \WP_Error( 'revnm_home', 'That home is not in your account any more.', array( 'status' => 404 ) );
		}
		$city = City_Data::city( $home['page_id'] );
		$name = $city ? $city['city'] : 'your city';
		$s    = City_Data::snapshot( $home['page_id'] );
		$rows = City_Data::rows( $home['page_id'] );
		if ( Homes::owned( $home ) ) {
			Questions::opened_report( $user->ID );
		}
		$sales = Market::similar_sales( $home, $rows, $name );
		foreach ( $sales as $i => $sale ) {
			$sales[ $i ]['date'] = Market::date( $sale['date'] );
		}
		return array(
			'range'  => Market::value_range( $home, $s, $rows, $name ),
			'listed' => Market::if_listed( $home, $s, $rows, $name ),
			'speed'  => Market::speed( $home, $s, $rows, $name, gmdate( 'Y-m-d' ) ),
			'sales'  => $sales,
			'active' => $s && 'active' === $s['mode'],
			'days'   => $s ? $s['summary']['All']['days'] : 0,
			'date'   => $s ? Market::date( $s['date'], 'M j, Y' ) : '',
			'state'  => $city ? City_Data::STATES[ $city['state'] ] : '',
		);
	}

	private static function answers( $user ) {
		return array( 'questions' => Questions::info( $user->ID ) );
	}

	private static function answer( $user, $req ) {
		$ok = Questions::set( $user->ID, $req['key'], $req['answer'], ! empty( $req['skip'] ) );
		return is_wp_error( $ok ) ? $ok : self::answers( $user );
	}
}
