<?php
/**
 * DoS - Agents: places with two city pages redirect to one, and are listed once (includes/duplicates.php).
 */

require __DIR__ . '/wp-stubs-agents.php';
require dirname( __DIR__ ) . '/plugins/dos-agents/dos-agents.php';

/** Runs the hook on this page; returns array( url, status ) or null when it did not redirect. */
function du_run( $page, $is_page = true ) {
	$GLOBALS['wp']['page']        = $is_page;
	$GLOBALS['wp']['queried_obj'] = $page;
	try {
		dos_agents_duplicate_redirect();
	} catch ( RedirectHalt $e ) {
		return array( $e->url, $e->status );
	}
	return null;
}

$dups = dos_agents_duplicates();
$card = '[breanm_agents city="x"]';

echo "The list\n";
check( '10 duplicates, 10 distinct IDs and targets', 10 === count( $dups ) && 10 === count( array_unique( array_column( $dups, 0 ) ) ) && 10 === count( array_unique( array_column( $dups, 1 ) ) ) );
check( 'no page kept is itself a duplicate', array() === array_intersect( array_column( $dups, 1 ), array_keys( $dups ) ) );
$same_state = true;
foreach ( $dups as $from => $d ) {
	$same_state = $same_state && substr( $from, -3 ) === substr( $d[1], -3 );
}
check( 'each pair is in one state', $same_state );
check( 'hooked at template_redirect priority 1', in_array( 'dos_agents_duplicate_redirect', $GLOBALS['actions']['template_redirect'][1] ?? array(), true ) );

echo "\nRedirect\n";
foreach ( $dups as $from => $d ) {
	agents_reset();
	$page = agents_add_page( $from, $card, 'publish', $d[0] );
	$keep = agents_add_page( $d[1], $card );
	check( "$from goes to $d[1]", array( 'https://example.com/' . $d[1] . '/', 301 ) === du_run( $page ) );
	check( "$d[1] stays", null === du_run( $keep ) );
}
agents_reset();
$page = agents_add_page( 'in-grove-oh', $card, 'publish', 63618 );
check( 'page kept is missing: no redirect', null === du_run( $page ) );
agents_add_page( 'in-grove-city-oh', $card, 'draft' );
check( 'page kept is a draft: no redirect', null === du_run( $page ) );
agents_add_page( 'in-grove-city-oh', $card );
check( 'not a page view: no redirect', null === du_run( $page, false ) );
check( 'another city: no redirect', null === du_run( agents_add_page( 'in-boise-id', $card ) ) );

echo "\nListed once\n";
$agents = array( 'agents' => array( agents_make() ), 'state' => 'OH' );
$GLOBALS['options']['breanm_agents_grove-oh']      = $agents + array( 'city' => 'Grove' );
$GLOBALS['options']['breanm_agents_grove-city-oh'] = $agents + array( 'city' => 'Grove City' );
dos_agents_index_touch( 'grove-oh' );
dos_agents_index_touch( 'grove-city-oh' );
check( 'the index offers only the page kept', array( 'grove-city-oh' ) === array_keys( dos_agents_index() ) );
check( 'the state count is 1', array( 'OH' => 1 ) === dos_agents_index_states() );
check( 'the stored index keeps both', 2 === count( dos_agents_index_stored() ) );
$ver = dos_agents_index_ver();
dos_agents_index_touch( 'grove-oh' );
check( 'an unchanged city does not bump the version', $ver === dos_agents_index_ver() );
$args = dos_agents_duplicates_sitemap_args( array( 'post__not_in' => array( 7 ) ), 'page' );
check( 'the sitemap drops the duplicate and keeps earlier exclusions', array( 7, 63618 ) === $args['post__not_in'] );
check( 'other sitemaps are untouched', array() === dos_agents_duplicates_sitemap_args( array(), 'post' ) );

$table = '<h2>All Cities in Ohio (3)</h2><table class="breanm-city-table"><tbody><tr><td><a href="/in-grove-oh/">Grove</a></td><td><a href="/in-grove-city-oh/">Grove City</a></td><td><a href="/in-amanda-oh/">Amanda</a></td></tr></tbody></table>';
$rest  = dos_agents_hub_rest_list( $table, 'OH', $left );
check( 'the hub lists neither the duplicate nor the carded city', 1 === $left && false === strpos( $rest, 'in-grove' ) && false !== strpos( $rest, 'in-amanda-oh' ) );
add_filter( 'dos_agents_pre_hub_city_pages', static function () { return array( array( 63618, 'in-grove-oh', 'Grove' ) ); } );
add_filter( 'dos_agents_pre_empty_city_ids', static function () { return array(); } );
$bare = str_replace( '<td><a href="/in-grove-oh/">Grove</a></td>', '', $table );
check( 'the hub does not add a duplicate as a missing city', $bare === dos_agents_hub_merge_cities( $bare, 'OH' ) );

echo "\nUndo\n";
add_filter( 'dos_agents_duplicates', static function () { return array(); } );
check( 'an empty filter stops the redirect', null === du_run( $page ) );
check( 'and lists both again', 2 === count( dos_agents_index() ) );
check( 'and leaves the sitemap alone', array() === dos_agents_duplicates_sitemap_args( array(), 'page' ) );

finish();
