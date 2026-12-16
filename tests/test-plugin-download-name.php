<?php
/**
 * Toolkit's "Download plugin" utility names the file <slug>-<version>.zip, the
 * same as a release ZIP, so a downloaded copy says which version it holds.
 */

define( 'ABSPATH', '/tmp/' );
function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', $s ); }

require __DIR__ . '/../plugins/dos-toolkit/modules/utilities/class-dos-plugin-download.php';

$fail = 0;
function check( $label, $ok, $got = '' ) {
	global $fail;
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label" . ( $ok ? '' : "  got: $got" ) . "\n";
	if ( ! $ok ) { $fail++; }
}

$n = DOS_Plugin_Download::download_name( 'dos-fsbo-core', '0.32.0' );
check( 'slug and version', 'dos-fsbo-core-0.32.0.zip' === $n, $n );
$n = DOS_Plugin_Download::download_name( 'dos-fsbo-core', ' 1.2.0-beta ' );
check( 'trims and keeps a pre-release tag', 'dos-fsbo-core-1.2.0-beta.zip' === $n, $n );
$n = DOS_Plugin_Download::download_name( 'hello', '' );
check( 'no version falls back to the slug', 'hello.zip' === $n, $n );
$n = DOS_Plugin_Download::download_name( 'hello', '1.0"; rm' );
check( 'odd characters in the version are left out', 'hello.zip' === $n, $n );

exit( $fail ? 1 : 0 );
