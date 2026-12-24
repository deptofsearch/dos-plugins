<?php
/**
 * Plugins ship every file publicly readable under /wp-content/plugins/, and
 * these sites must never name an individual: realestatevaluesnearme.com and the
 * Agents, Best Lenders, Outdoor Seating, For Sale By Owner and Tax Votes sites.
 * Credit decisions to Department of Search LLC instead.
 */

$root    = dirname( __DIR__ );
$plugins = array( 'dos-toolkit', 'dos-city-search', 'dos-market-images', 'dos-revnm-styles', 'dos-noindex', 'dos-market-news', 'dos-agents', 'dos-best-lenders', 'dos-outdoor-seating', 'dos-fsbo-core', 'dos-tax-votes', 'dos-leads', 'dos-accounts', 'dos-revnm-members' );
$banned  = '/\bRyan\b/i';
$pass    = 0;
$fail    = 0;

foreach ( $plugins as $slug ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/plugins/$slug", FilesystemIterator::SKIP_DOTS ) );
	$hits = array();
	foreach ( $it as $file ) {
		$path = $file->getPathname();
		if ( false !== strpos( $path, "/plugins/$slug/tests/" ) || false !== strpos( $path, "/plugins/$slug/dist/" ) ) {
			continue; // Not shipped: the release workflow drops tests/ and dist/.
		}
		if ( preg_match( $banned, (string) file_get_contents( $path ) ) ) {
			$hits[] = substr( $path, strlen( $root ) + 1 );
		}
	}
	if ( $hits ) { $fail++; echo "  FAIL  $slug names a person: " . implode( ', ', $hits ) . "\n"; }
	else { $pass++; echo "  PASS  $slug ships no personal name\n"; }
}

echo "$pass passed, $fail failed\n";
exit( $fail > 0 ? 1 : 0 );
