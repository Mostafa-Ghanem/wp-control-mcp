<?php
/** F03: shared scaffold — post lock helper and wp_register_ability_args in the test stub. */
require __DIR__ . '/../lib/harness.php';

need( 'includes/class-wpcmcp-page-support.php' );

$lock_conflict = static function ( $post_id ) {
	return method_exists( 'WPCMCP_Page_Support', 'lock_conflict' )
		? WPCMCP_Page_Support::lock_conflict( $post_id )
		: new WP_Error( 'not_implemented', 'WPCMCP_Page_Support::lock_conflict is not implemented' );
};

/* 1. No _edit_lock: true. */
wps_reset();
wps_post( 101, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'صفحة اختبار "بدون" قفل \\' ) );
check( 'no _edit_lock returns true', true === $lock_conflict( 101 ), $lock_conflict( 101 ) );

/* 2. Fresh lock of another user: 409 with retry_after above 0, and lock meta is untouched. */
$other_lock = ( time() - 10 ) . ':42';
update_post_meta( 101, '_edit_lock', $other_lock );
$res_other = $lock_conflict( 101 );
check( 'fresh lock of another user returns wpcmcp_content_locked', 'wpcmcp_content_locked' === code( $res_other ), $res_other );
check( 'fresh lock of another user returns status 409', 409 === err( $res_other, 'status' ), $res_other );
check( 'fresh lock of another user has retry_after above 0', is_int( err( $res_other, 'retry_after' ) ) && err( $res_other, 'retry_after' ) > 0, $res_other );
check( 'lock_conflict does not modify or delete _edit_lock', $other_lock === get_post_meta( 101, '_edit_lock', true ), get_post_meta( 101, '_edit_lock', true ) );

/* 3. Fresh lock of the current user: 409. */
$GLOBALS['wps']['user'] = 7;
$own_lock = ( time() - 5 ) . ':7';
update_post_meta( 101, '_edit_lock', $own_lock );
$res_own = $lock_conflict( 101 );
check( 'fresh lock of the current user returns wpcmcp_content_locked', 'wpcmcp_content_locked' === code( $res_own ), $res_own );
check( 'fresh lock of the current user returns status 409', 409 === err( $res_own, 'status' ), $res_own );
check( 'fresh lock of the current user has retry_after above 0', is_int( err( $res_own, 'retry_after' ) ) && err( $res_own, 'retry_after' ) > 0, $res_own );
check( 'lock_conflict leaves current user lock untouched', $own_lock === get_post_meta( 101, '_edit_lock', true ), get_post_meta( 101, '_edit_lock', true ) );

/* 4. Lock older than the window (default 150s and filtered wp_check_post_lock_window), and malformed lock values: true. */
update_post_meta( 101, '_edit_lock', ( time() - 151 ) . ':42' );
check( 'lock older than default 150s window returns true', true === $lock_conflict( 101 ), $lock_conflict( 101 ) );

update_post_meta( 101, '_edit_lock', ( time() - 60 ) . ':42' );
check( '60s lock is active under default 150s window', 409 === err( $lock_conflict( 101 ), 'status' ) );
$short_window = static function () { return 30; };
add_filter( 'wp_check_post_lock_window', $short_window );
check( 'wp_check_post_lock_window filter shortens the lock window', true === $lock_conflict( 101 ), $lock_conflict( 101 ) );
remove_filter( 'wp_check_post_lock_window', $short_window );

foreach ( array( '', 'malformed', ':42', 'abc:42', '0:42', '-10:42', time() . ':0', time() . ':abc', time() . ':42:extra' ) as $bad ) {
	update_post_meta( 101, '_edit_lock', $bad );
	check( "malformed lock '$bad' returns true", true === $lock_conflict( 101 ), $lock_conflict( 101 ) );
}

/* 5. A filter on wp_register_ability_args changes the registered callback in the stub. */
$seen_name = '';
$filter_cb = static function ( $args, $name ) use ( &$seen_name ) {
	if ( WPT_PREFIX . 'f03-filter-probe' === $name ) {
		$seen_name = $name;
		$orig      = $args['execute_callback'];
		$args['execute_callback'] = static function ( $input = array() ) use ( $orig ) {
			$out = call_user_func( $orig, $input );
			$out['wrapped'] = true;
			return $out;
		};
	}
	return $args;
};
add_filter( 'wp_register_ability_args', $filter_cb, 10, 2 );
wp_register_ability( WPT_PREFIX . 'f03-filter-probe', array(
	'label'               => 'F03 Filter Probe',
	'description'         => 'Verifies wp_register_ability_args runs inside wp_register_ability.',
	'category'            => 'grenada-wp-control',
	'input_schema'        => array( 'type' => 'object', 'additionalProperties' => false ),
	'output_schema'       => array( 'type' => 'object', 'properties' => array( 'value' => array( 'type' => 'string' ), 'wrapped' => array( 'type' => 'boolean' ) ), 'required' => array( 'value' ) ),
	'execute_callback'    => static function () { return array( 'value' => 'مرحبا "عالم" \\' ); },
	'permission_callback' => static function () { return true; },
) );
remove_filter( 'wp_register_ability_args', $filter_cb, 10 );

$probe_result = call( 'f03-filter-probe', array() );
check( 'wp_register_ability_args filter receives ability name', WPT_PREFIX . 'f03-filter-probe' === $seen_name, $seen_name );
check( 'wp_register_ability_args filter wraps execute_callback in the stub', is_array( $probe_result ) && true === ( $probe_result['wrapped'] ?? false ) && 'مرحبا "عالم" \\' === ( $probe_result['value'] ?? '' ), $probe_result );

finish();
