<?php
/** V02 review: checkpoint-restore for menus, through the ability, with the menu setup of the N02 test. */
$setup = file_get_contents( __DIR__ . '/N02-menus-write-test.php' );
$end   = strpos( $setup, "\n\$w = &\$GLOBALS['wps'];" );
if ( false === $end ) { echo "FAIL: the N02 test changed; update the setup in this test\n"; exit( 1 ); }
eval( '?>' . substr( $setup, 0, $end ) );
foreach ( array( 'menus-read', 'menus-write', 'content-read', 'content-write', 'rollback' ) as $slug ) { load_module( $slug ); }
/* The registry boots once, after all modules are loaded. Here the first load used that up, so boot these two by hand. */
WPCMCP_Menus_Write::boot();
WPCMCP_Rollback::boot();

$w = &$GLOBALS['wps'];
$w['menus'][1] = (object) array( 'term_id' => 1, 'name' => 'Main', 'slug' => 'main', 'count' => 2 );
n02_seed_item( 11, array( 'title' => 'Parent', 'post_status' => 'draft' ) );
n02_seed_item( 12, array( 'title' => 'Child', 'menu_item_parent' => '11' ) );
function v02_restore( $checkpoint, $id = '1' ) {
	$in  = array( 'checkpoint_id' => (int) $checkpoint, 'resource_type' => 'menu', 'resource_id' => (string) $id );
	$dry = call( 'checkpoint-restore', $in + array( 'dry_run' => true ) );
	return is_wp_error( $dry ) ? $dry : call( 'checkpoint-restore', $in + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
$start = n02_stored( 1 );
$saved = n02_write( 'menu-item-save', array( 'item' => array( 'id' => 12, 'title' => 'Renamed' ) ) );
check( 'setup: an item is renamed', is_array( $saved ), $saved );
$renamed = n02_stored( 1 );
$r = v02_restore( is_array( $saved ) ? $saved['checkpoint_id'] : 0 );
check( 'a menu checkpoint is restored through the ability', is_array( $r ) && true === $r['applied'] && $start === n02_stored( 1 ), $r );
$u = v02_restore( is_array( $r ) ? $r['checkpoint_id'] : 0 );
check( 'and that restore can be undone', is_array( $u ) && $renamed === n02_stored( 1 ), $u );

$gone = n02_write( 'menu-item-delete', array( 'item_id' => 11 ) );
check( 'setup: an item is deleted', is_array( $gone ) && ! get_post( 11 ), $gone );
$first = is_array( $gone ) ? $gone['checkpoint_id'] : 0;
for ( $i = 1; $i < WPCMCP_State_Checkpoint::KEEP; $i++ ) { n02_write( 'menu-item-save', array( 'item' => array( 'id' => 12, 'title' => "Name $i" ) ) ); }
$r   = v02_restore( $first );
$new = n02_item_by_title( 1, 'Parent' );
check( 'the oldest checkpoint gives a deleted item back with its status, and the answer names its new ID', is_array( $r ) && $new && array( 11 => $new['id'] ) === ( $r['restore_info']['id_changes'] ?? null ) && 'draft' === get_post_status( $new['id'] ) && empty( $r['restore_info']['status_unknown'] ), $r );
$w['denied'] = array( 'wpcmcp_manage_menus' );
check( 'wpcmcp_manage_menus is needed', 'wpcmcp_forbidden' === code( v02_restore( $first ) ) );
$w['denied'] = array();
$w['menus'][2] = (object) array( 'term_id' => 2, 'name' => 'Other', 'slug' => 'other', 'count' => 0 );
check( 'a checkpoint of another menu is refused', 'wpcmcp_state_checkpoint_mismatch' === code( v02_restore( $first, 2 ) ) );
finish();
