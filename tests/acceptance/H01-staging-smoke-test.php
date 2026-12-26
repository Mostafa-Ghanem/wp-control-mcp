<?php
/** H01: the staging smoke test is host-restricted, exercises both MCP routes, and cleans up its temporary draft. */
require __DIR__ . '/../lib/harness.php';

$root = dirname( __DIR__, 2 );
$smoke_path = $root . '/tests/staging/smoke.sh';
$readme_path = $root . '/tests/staging/README.md';
$blueprint_path = $root . '/tests/staging/blueprint.json';

check( 'staging smoke script exists', is_file( $smoke_path ), basename( $smoke_path ) );
check( 'staging instructions exist', is_file( $readme_path ), basename( $readme_path ) );
check( 'Playground blueprint exists', is_file( $blueprint_path ), basename( $blueprint_path ) );

if ( is_file( $smoke_path ) ) {
	$smoke = file_get_contents( $smoke_path );
	$host_check = strpos( $smoke, 'STAGING_HOSTS' );
	$first_request = strpos( $smoke, 'curl' );
	check( 'the script validates the allowlist before its first request', false !== $host_check && false !== $first_request && $host_check < $first_request );
	check( 'the script accepts only local hosts or explicit staging hosts', false !== strpos( $smoke, 'localhost' ) && false !== strpos( $smoke, '127.0.0.1' ) && false !== strpos( $smoke, 'STAGING_HOSTS' ) );
	check( 'the script uses only the documented credential variables', false !== strpos( $smoke, 'SITE_URL' ) && false !== strpos( $smoke, 'WP_USER' ) && false !== strpos( $smoke, 'WP_APP_PASSWORD' ) );
	check( 'the script reports an authentication failure clearly', false !== strpos( $smoke, '401' ) && ( false !== stripos( $smoke, 'application password' ) || false !== stripos( $smoke, 'authentication' ) ) );
	check( 'the script verifies the frozen and meta tool counts', false !== strpos( $smoke, '43' ) && false !== strpos( $smoke, '3' ) );
	check( 'the script exercises discovery and schema lookup', false !== strpos( $smoke, 'tools-search' ) && false !== strpos( $smoke, 'tools-get-schemas' ) );
	check( 'the script checks stale writes and forbidden access', false !== strpos( $smoke, 'wpcmcp_edit_conflict' ) && ( false !== strpos( $smoke, '403' ) || false !== strpos( $smoke, '401' ) ) );
	check( 'the script removes its draft during exit cleanup', false !== strpos( $smoke, 'trap' ) && false !== strpos( $smoke, 'force=true' ) );
}

if ( is_file( $readme_path ) ) {
	$readme = file_get_contents( $readme_path );
	check( 'README explains the staging host allowlist', false !== strpos( $readme, 'STAGING_HOSTS' ) );
	check( 'README documents the run-twice cleanup case', false !== stripos( $readme, 'twice' ) && false !== stripos( $readme, 'cleanup' ) );
	check( 'README documents the wrong-password case', false !== stripos( $readme, 'wrong password' ) );
}

if ( is_file( $blueprint_path ) ) {
	$blueprint = json_decode( file_get_contents( $blueprint_path ), true );
	check( 'Playground blueprint is valid JSON', is_array( $blueprint ), json_last_error_msg() );
	$encoded = is_array( $blueprint ) ? json_encode( $blueprint ) : '';
	check( 'Playground blueprint installs the MCP Adapter', false !== strpos( $encoded, 'mcp-adapter' ) );
	check( 'Playground blueprint mounts and activates this plugin', false !== strpos( $encoded, 'wp-control-mcp' ) );
}

finish();
