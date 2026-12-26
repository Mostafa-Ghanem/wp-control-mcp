<?php
/**
 * V02 review: rollback against what WordPress and Elementor really do on a save. The WordPress part is the setup of the C02 test
 * (save filters, dates, slugs, Trash). Added here: revisions with a limit, revisioned meta, and an Elementor document that writes
 * its plain text to post_content and cleans elements for a user without unfiltered_html, as Elementor's document.php does.
 */
namespace Elementor {
	class Plugin { public static $instance; public $documents; }
}
namespace Elementor\Core\Files\CSS {
	class Post {
		public static $updates = 0;
		public static function create( $id ) { return new self(); }
		public function update() { self::$updates++; }
	}
}
namespace {
	putenv( 'C02_TRASH_DAYS=30' );
	$setup = file_get_contents( __DIR__ . '/C02-content-write-test.php' );
	$end   = strpos( $setup, "/* manifest_check() compares every loaded module" );
	if ( false === $end ) { echo "FAIL: the C02 test changed; update the setup in this test\n"; exit( 1 ); }
	eval( '?>' . substr( $setup, 0, $end ) );

	function post_type_supports( $type, $feature ) { return true; }
	function wp_revisions_enabled( $post ) { return 0 !== wp_revisions_to_keep( $post ); }
	function wp_revisions_to_keep( $post ) { return (int) apply_filters( 'wp_revisions_to_keep', $GLOBALS['v02_keep'], $post ); }
	function wp_post_revision_meta_keys( $type ) { return array( 'footnotes' ); }
	function add_post_meta( $id, $key, $value, $unique = false ) { return update_post_meta( $id, $key, $value ); }
	function get_post_field( $field, $id ) { $p = get_post( $id ); return $p && isset( $p->$field ) ? $p->$field : ''; }
	$GLOBALS['v02_keep'] = -1;
	function v02_revisions( $id ) { $o = array(); foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'revision' === $p->post_type && (int) $id === (int) $p->post_parent ) { $o[] = $p->ID; } } sort( $o ); return $o; }
	/* wp_save_post_revision(): a revision of every save, then the oldest ones go. */
	add_action( 'save_post', static function ( $id ) {
		$p = get_post( $id );
		if ( ! $p || 'revision' === $p->post_type ) { return; }
		$rev = ++$GLOBALS['wps']['next_id'];
		wps_post( $rev, array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $id, 'post_title' => $p->post_title, 'post_content' => $p->post_content, 'post_excerpt' => $p->post_excerpt ) );
		foreach ( array( 'footnotes', '_elementor_data', '_elementor_page_settings', '_elementor_edit_mode' ) as $k ) { if ( metadata_exists( 'post', $id, $k ) ) { $GLOBALS['wps']['meta'][ $rev ][ $k ] = $GLOBALS['wps']['meta'][ $id ][ $k ]; } }
		$keep = wp_revisions_to_keep( $p );
		if ( $keep >= 0 ) { foreach ( array_slice( v02_revisions( $id ), 0, max( 0, count( v02_revisions( $id ) ) - $keep ) ) as $old ) { wp_delete_post( $old, true ); } }
	} );
	function wp_restore_post_revision( $revision, $fields = null ) {
		$r = get_post( $revision );
		if ( ! $r || 'revision' !== $r->post_type ) { return null; }
		$id = wp_update_post( wp_slash( array( 'ID' => (int) $r->post_parent, 'post_title' => $r->post_title, 'post_content' => $r->post_content, 'post_excerpt' => $r->post_excerpt ) ) );
		if ( ! $id ) { return $id; }
		do_action( 'wp_restore_post_revision', $id, $r->ID );
		return $id;
	}
	add_action( 'wp_restore_post_revision', static function ( $id, $rev ) {
		delete_post_meta( $id, 'footnotes' );
		if ( metadata_exists( 'post', $rev, 'footnotes' ) ) { $GLOBALS['wps']['meta'][ $id ]['footnotes'] = $GLOBALS['wps']['meta'][ $rev ]['footnotes']; }
		if ( ! metadata_exists( 'post', $rev, '_elementor_data' ) ) { return; }
		foreach ( array( '_elementor_data', '_elementor_page_settings', '_elementor_edit_mode' ) as $k ) { if ( metadata_exists( 'post', $rev, $k ) ) { $GLOBALS['wps']['meta'][ $id ][ $k ] = $GLOBALS['wps']['meta'][ $rev ][ $k ]; } }
	}, 10, 2 );
	class V02_Doc {
		private $id;
		public function __construct( $id ) { $this->id = $id; }
		public function is_editable_by_current_user() { return true; }
		public function get_elements_data() { return json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true ); }
		public function save( $data ) {
			$json = json_encode( $data['elements'] );
			if ( ! current_user_can( 'unfiltered_html' ) ) { $json = str_replace( array( '<script>', '<\/script>' ), '', $json ); }
			update_post_meta( $this->id, '_elementor_data', wp_slash( $json ) );
			wp_update_post( array( 'ID' => $this->id, 'post_content' => 'plain text by Elementor' ) );
			return true;
		}
	}
	class V02_Docs { public function get( $id ) { return new V02_Doc( (int) $id ); } }
	\Elementor\Plugin::$instance            = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->documents = new V02_Docs();

	foreach ( array( 'content', 'elementor' ) as $n ) { need( "includes/class-wpcmcp-$n-checkpoint.php" ); }
	need( 'includes/class-wpcmcp-elementor-support.php' );
	load_foundation();
	check( 'the module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/rollback' ) );
	manifest_check( 'rollback' );
	foreach ( array( 'content-read', 'content-write' ) as $slug ) { WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/' . $slug ); }
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Module_Registry::boot();

	$w = &$GLOBALS['wps'];
	function v02_run( $ability, $input ) {
		$dry = call( $ability, $input + array( 'dry_run' => true ) );
		return is_wp_error( $dry ) ? $dry : call( $ability, $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}
	function v02_undo( $id, $type, $resource ) { return v02_run( 'checkpoint-restore', array( 'checkpoint_id' => (int) $id, 'resource_type' => $type, 'resource_id' => (string) $resource ) ); }
	function v02_raw( $id ) { $p = get_object_vars( get_post( $id ) ); unset( $p['post_modified_gmt'] ); $m = $GLOBALS['wps']['meta'][ $id ] ?? array(); ksort( $m ); return array( $p, $m, array_filter( $GLOBALS['wps']['terms'][ $id ] ?? array() ) ); }
	function v02_cp( $r ) { return is_array( $r ) ? $r['checkpoint_id'] : 0; }
	function v02_revision( $parent, $fields, $meta = array() ) { $id = ++$GLOBALS['wps']['next_id']; wps_post( $id, array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $parent ) + $fields ); foreach ( $meta as $k => $v ) { $GLOBALS['wps']['meta'][ $id ][ $k ] = $v; } return $id; }

	/* The oldest revision can be restored on a site that limits revisions, although that save removes the oldest. */
	wps_post( 1, array( 'post_status' => 'publish', 'post_title' => 'Now', 'post_content' => 'Now \\ "content"', 'post_name' => 'now' ) );
	$rev = v02_revision( 1, array( 'post_title' => 'Old \\d "title"', 'post_content' => 'Old', 'post_excerpt' => '' ), array( 'footnotes' => '[old]' ) );
	v02_revision( 1, array( 'post_title' => 'Mid', 'post_content' => 'Mid' ) );
	$w['meta'][1]['footnotes'] = '[now]';
	$GLOBALS['v02_keep'] = 2;
	$start = v02_raw( 1 );
	$r = v02_run( 'revision-restore', array( 'post_id' => 1, 'revision_id' => $rev ) );
	check( 'the oldest revision is restored when revisions are limited', is_array( $r ) && 'Old \\d "title"' === get_post( 1 )->post_title && '[old]' === get_post_meta( 1, 'footnotes', true ), $r );
	$GLOBALS['v02_keep'] = -1;
	$u = v02_undo( v02_cp( $r ), 'content', 1 );
	check( 'the undo gives back every field and the revisioned meta', is_array( $u ) && $start === v02_raw( 1 ), array( $u, v02_raw( 1 ) ) );
	wps_post( 5, array( 'post_status' => 'publish', 'post_title' => 'No revisions', 'post_name' => 'no-revisions' ) );
	$rev = v02_revision( 5, array( 'post_title' => 'Older' ) ); $start = v02_raw( 5 );
	$GLOBALS['v02_keep'] = 0;
	$r = v02_run( 'revision-restore', array( 'post_id' => 5, 'revision_id' => $rev ) );
	check( 'a revision is refused when the post type has revisions disabled', 'wpcmcp_revision_not_found' === code( $r ) && $start === v02_raw( 5 ), $r );
	$GLOBALS['v02_keep'] = -1;

	/* A revision without footnotes removes them, and one with footnotes adds them; the undo knows both. */
	wps_post( 2, array( 'post_status' => 'publish', 'post_title' => 'No notes', 'post_name' => 'no-notes' ) );
	$start = v02_raw( 2 );
	$rev   = v02_revision( 2, array( 'post_title' => 'Notes' ), array( 'footnotes' => '[added]' ) );
	$r     = v02_run( 'revision-restore', array( 'post_id' => 2, 'revision_id' => $rev ) );
	check( 'footnotes of the revision are added', is_array( $r ) && '[added]' === get_post_meta( 2, 'footnotes', true ), $r );
	$u = v02_undo( v02_cp( $r ), 'content', 2 );
	check( 'the undo removes footnotes that were not there', is_array( $u ) && $start === v02_raw( 2 ), $u );

	/* A user without unfiltered_html may put back text that is already stored, as in content-write. */
	wps_post( 3, array( 'post_status' => 'publish', 'post_title' => 'Embed', 'post_content' => 'now <iframe></iframe>', 'post_name' => 'embed' ) );
	$rev  = v02_revision( 3, array( 'post_title' => 'Embed', 'post_content' => 'old <iframe></iframe>' ) );
	$kses = static function ( $s ) { return str_replace( array( '<iframe>', '</iframe>' ), '', $s ); };
	add_filter( 'content_save_pre', $kses );
	$r = v02_run( 'revision-restore', array( 'post_id' => 3, 'revision_id' => $rev ) );
	check( 'the stored text of a revision is not filtered again', is_array( $r ) && 'old <iframe></iframe>' === get_post( 3 )->post_content, $r );
	$u = v02_undo( v02_cp( $r ), 'content', 3 );
	check( 'the undo keeps it too', is_array( $u ) && 'now <iframe></iframe>' === get_post( 3 )->post_content, $u );
	remove_filter( 'content_save_pre', $kses );

	wps_post( 4, array( 'post_status' => 'trash', 'post_title' => 'Trashed' ) );
	$rev = v02_revision( 4, array( 'post_title' => 'Older' ) );
	check( 'a revision is not restored into an item in Trash', 'wpcmcp_content_trashed' === code( v02_run( 'revision-restore', array( 'post_id' => 4, 'revision_id' => $rev ) ) ) );
	check( 'a revision of another item is refused', 'wpcmcp_revision_not_found' === code( v02_run( 'revision-restore', array( 'post_id' => 1, 'revision_id' => $rev ) ) ) );
	$w['denied'] = array( 'edit_post:1' );
	check( 'edit_post is needed for a checkpoint', 'wpcmcp_forbidden' === code( v02_undo( WPCMCP_State_Checkpoint::create( 'content', '1', 'x', c02_plain_state( 1 ) ), 'content', 1 ) ) );
	$w['denied'] = array();

	/* Elementor: document, page settings, post_content and CSS, there and back, also without unfiltered_html. */
	$els = static function ( $t ) { return array( array( 'id' => 'a1', 'elType' => 'widget', 'widgetType' => 'html', 'settings' => array( 'html' => "<script>$t</script>", 'api_key' => 'SECRET-' . $t ), 'elements' => array() ) ); };
	wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'E now', 'post_content' => 'stored now', 'post_name' => 'e-now' ) );
	$w['meta'][10] = array( '_elementor_data' => json_encode( $els( 'now' ) ), '_elementor_page_settings' => array( 'hide_title' => 'yes' ), '_elementor_edit_mode' => 'builder' );
	$rev   = v02_revision( 10, array( 'post_title' => 'E old', 'post_content' => 'stored old' ), array( '_elementor_data' => json_encode( $els( 'old' ) ), '_elementor_page_settings' => array( 'hide_title' => '' ), '_elementor_edit_mode' => 'builder' ) );
	$start = v02_raw( 10 );
	$w['denied'] = array( 'unfiltered_html' );
	$css = \Elementor\Core\Files\CSS\Post::$updates;
	$r   = v02_run( 'revision-restore', array( 'post_id' => 10, 'revision_id' => $rev ) );
	check( 'an Elementor revision restores elements, page settings and post_content', is_array( $r ) && $els( 'old' ) === json_decode( get_post_meta( 10, '_elementor_data', true ), true ) && array( 'hide_title' => '' ) === get_post_meta( 10, '_elementor_page_settings', true ) && 'stored old' === get_post( 10 )->post_content && $css < \Elementor\Core\Files\CSS\Post::$updates, $r );
	check( 'Elementor settings are not returned, because they can hold keys', is_array( $r ) && false === strpos( json_encode( $r ), 'SECRET' ), $r );
	$css = \Elementor\Core\Files\CSS\Post::$updates;
	$u   = v02_undo( v02_cp( $r ), 'content', 10 );
	check( 'the undo gives back the whole Elementor page and renews the CSS', is_array( $u ) && $start[0] === v02_raw( 10 )[0] && $start[1] == v02_raw( 10 )[1] && $css < \Elementor\Core\Files\CSS\Post::$updates, array( $u, v02_raw( 10 ) ) );
	$w['denied'] = array();

	$cp = WPCMCP_Elementor_Checkpoint::create( get_post( 10 ), $els( 'older' ), 'elementor-update-widget' );
	$w['denied'] = array( 'unfiltered_html' );
	$r = v02_undo( $cp, 'elementor', 10 );
	check( 'an Elementor checkpoint is put back exactly', is_array( $r ) && $els( 'older' ) === json_decode( get_post_meta( 10, '_elementor_data', true ), true ) && false === strpos( json_encode( $r ), 'SECRET' ), $r );
	$w['denied'] = array();

	wps_post( 11, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Plain', 'post_name' => 'plain' ) );
	$rev = v02_revision( 11, array( 'post_title' => 'Was Elementor' ), array( '_elementor_data' => json_encode( $els( 'x' ) ) ) );
	$r   = v02_run( 'revision-restore', array( 'post_id' => 11, 'revision_id' => $rev ) );
	check( 'an Elementor revision of an item that is not built with Elementor now is refused', 'wpcmcp_revision_elementor_mismatch' === code( $r ) && ! metadata_exists( 'post', 11, '_elementor_data' ), $r );

	/* The oldest kept checkpoint: the guard's own checkpoint would push it out before it is used. */
	wps_post( 20, array( 'post_status' => 'publish', 'post_title' => 'T0', 'post_name' => 't' ) );
	$first = 0;
	for ( $i = 0; $i < WPCMCP_State_Checkpoint::KEEP; $i++ ) { $id = WPCMCP_State_Checkpoint::create( 'content', '20', 'x', c02_plain_state( 20 ) ); $first = $first ? $first : $id; $w['posts'][20]->post_title = 'T' . ( $i + 1 ); }
	$r = v02_undo( $first, 'content', 20 );
	check( 'the oldest checkpoint can be restored', is_array( $r ) && 'T0' === get_post( 20 )->post_title, $r );

	/* Status changes need the same permissions as in content-write. */
	wps_post( 30, array( 'post_status' => 'publish', 'post_title' => 'S', 'post_name' => 's' ) );
	$public = WPCMCP_State_Checkpoint::create( 'content', '30', 'x', c02_plain_state( 30 ) );
	$w['posts'][30]->post_status = 'draft';
	$draft  = WPCMCP_State_Checkpoint::create( 'content', '30', 'x', c02_plain_state( 30 ) );
	$w['denied'] = array( 'publish_posts' );
	$r = v02_undo( $public, 'content', 30 );
	check( 'a checkpoint does not publish without publish_posts', 'wpcmcp_publish_forbidden' === code( $r ) && 'draft' === get_post( 30 )->post_status, $r );
	wps_post( 33, array( 'post_status' => 'publish', 'post_title' => 'Private target', 'post_name' => 'private-target' ) );
	$private_state = c02_plain_state( 33 ); $private_state['status'] = 'private';
	$private = WPCMCP_State_Checkpoint::create( 'content', '33', 'x', $private_state );
	$r = v02_undo( $private, 'content', 33 );
	check( 'a public-to-private checkpoint needs publish_posts', 'wpcmcp_publish_forbidden' === code( $r ) && 'publish' === get_post( 33 )->post_status, $r );
	$w['denied'] = array( 'delete_post:30' );
	$w['posts'][30]->post_status = 'trash';
	$r = v02_undo( $draft, 'content', 30 );
	check( 'leaving Trash needs delete_post', 'wpcmcp_content_delete_forbidden' === code( $r ) && 'trash' === get_post( 30 )->post_status, $r );
	$w['denied'] = array( 'publish_pages' );
	wps_post( 31, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'P', 'post_name' => 'p' ) );
	$cp = WPCMCP_Content_Checkpoint::create( 'page', 31, 'wordpress-trash-page', WPCMCP_Content_Checkpoint::page_state( get_post( 31 ) ) );
	wp_trash_post( 31 );
	$r = v02_undo( $cp, 'page', 31 );
	check( 'a page checkpoint does not publish without publish_pages', 'wpcmcp_publish_forbidden' === code( $r ) && 'trash' === get_post( 31 )->post_status, $r );
	$w['denied'] = array();
	$r = v02_undo( $cp, 'page', 31 );
	check( 'with the permission it does, with its slug', is_array( $r ) && 'publish' === get_post( 31 )->post_status && 'p' === get_post( 31 )->post_name, $r );

	/* WordPress drops the password of a private post, and a checkpoint never holds it. */
	wps_post( 32, array( 'post_status' => 'private', 'post_title' => 'Pw', 'post_name' => 'pw' ) );
	$cp = WPCMCP_State_Checkpoint::create( 'content', '32', 'x', c02_plain_state( 32 ) );
	$w['posts'][32]->post_status = 'publish'; $w['posts'][32]->post_password = 'hidden';
	$r = v02_undo( $cp, 'content', 32 );
	check( 'a checkpoint that would remove a password is refused', 'wpcmcp_checkpoint_removes_password' === code( $r ) && 'hidden' === get_post( 32 )->post_password, $r );

	/* Checkpoints of other kinds. */
	$r = v02_undo( $public, 'content', 30 );
	check( 'the answer lists what a checkpoint does not restore', is_array( $r ) && in_array( 'SEO meta', $r['not_restored'], true ) && in_array( 'password', $r['not_restored'], true ), $r );
	$partial = c02_plain_state( 30 ); unset( $partial['slug'], $partial['terms'] );
	$before  = v02_raw( 30 );
	$r = v02_undo( WPCMCP_State_Checkpoint::create( 'content', '30', 'x', $partial ), 'content', 30 );
	check( 'a checkpoint without all fields is refused, nothing changed', 'wpcmcp_checkpoint_not_restorable' === code( $r ) && $before === v02_raw( 30 ), $r );
	$r = v02_undo( $cp, 'content', '32abc' );
	check( 'a resource ID that is not a plain number is refused', is_wp_error( $r ), $r );
	$r = v02_undo( WPCMCP_Content_Checkpoint::create( 'page', 31, 'x', WPCMCP_Content_Checkpoint::page_state( get_post( 31 ) ) ), 'page', '031' );
	check( 'also for the older checkpoint types', is_wp_error( $r ), $r );
	$cp = WPCMCP_State_Checkpoint::create( 'widget', '7', 'x', array( 'v' => 1 ) );
	check( 'a type without a restorer is refused', in_array( code( v02_undo( $cp, 'widget', 7 ) ), array( 'wpcmcp_checkpoint_restorer_missing', 'wpcmcp_checkpoint_type_unsupported' ), true ) );
	$GLOBALS['v02_widget'] = array( 'v' => 2 );
	add_filter( 'wpcmcp_checkpoint_restorers', static function ( $list ) {
		$list['widget'] = array( 'read' => static function ( $id ) { return $GLOBALS['v02_widget']; }, 'restore' => static function ( $id, $state ) { $GLOBALS['v02_widget'] = $state; return true; }, 'same' => static function ( $now, $state ) { return $now === $state; } );
		return $list;
	} );
	$r = v02_undo( $cp, 'widget', 7 );
	check( 'a type that another module registers can be restored', is_array( $r ) && array( 'v' => 1 ) === $GLOBALS['v02_widget'], $r );

	/* Restoring only a status or an alt text must not filter the stored text of the item. */
	foreach ( array( 'page' => 50, 'media' => 51 ) as $type => $id ) {
		wps_post( $id, array( 'post_type' => 'page' === $type ? 'page' : 'attachment', 'post_status' => 'page' === $type ? 'draft' : 'inherit', 'post_title' => 'T' . $id, 'post_content' => 'a <script>x</script> \\d', 'post_name' => 't' . $id ) );
		$w['meta'][ $id ]['_wp_attachment_image_alt'] = 'old';
		$cp = WPCMCP_Content_Checkpoint::create( $type, $id, 'x', 'page' === $type ? WPCMCP_Content_Checkpoint::page_state( get_post( $id ) ) : WPCMCP_Content_Checkpoint::media_state( $id ) );
		if ( 'page' === $type ) { get_post( $id )->post_status = 'publish'; } else { $w['meta'][ $id ]['_wp_attachment_image_alt'] = 'new'; }
		$w['denied'] = array( 'unfiltered_html' );
		add_filter( 'wp_insert_post_data', $kses = static function ( $data ) { $data['post_content'] = str_replace( array( '<script>', '</script>' ), '', $data['post_content'] ); return $data; } );
		$r = v02_undo( $cp, $type, $id );
		remove_filter( 'wp_insert_post_data', $kses );
		$w['denied'] = array();
		check( "a $type restore keeps the stored text exactly", is_array( $r ) && 'a <script>x</script> \\d' === get_post( $id )->post_content && ( 'page' === $type ? 'draft' === get_post( $id )->post_status : 'old' === get_post_meta( $id, '_wp_attachment_image_alt', true ) ), array( $r, get_post( $id )->post_content ) );
	}

	/* A write that fails half way is rolled back, and says so. */
	wps_post( 40, array( 'post_status' => 'publish', 'post_title' => 'Keep', 'post_name' => 'keep' ) );
	$rev = v02_revision( 40, array( 'post_title' => 'Broken' ), array( 'footnotes' => '[x]' ) );
	$start = v02_raw( 40 );
	add_action( 'wp_restore_post_revision', $boom = static function () { throw new RuntimeException( 'boom' ); }, 99 );
	$r = v02_run( 'revision-restore', array( 'post_id' => 40, 'revision_id' => $rev ) );
	check( 'a failed revision restore is rolled back completely', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && $start === v02_raw( 40 ), array( $r, v02_raw( 40 ) ) );
	remove_filter( 'wp_restore_post_revision', $boom, 99 );
	check( 'no filter of the module is left behind', array() === array_filter( array_merge( $GLOBALS['wps_hooks']['pre_delete_post'][ PHP_INT_MAX ] ?? array(), $GLOBALS['wps_hooks']['wp_revisions_to_keep'][ PHP_INT_MAX ] ?? array(), $GLOBALS['wps_hooks']['wp_insert_post_data'][ PHP_INT_MAX ] ?? array() ) ) );
	finish();

	function c02_plain_state( $id ) { return WPCMCP_Content_Read::content_state( get_post( $id ) ); }
}
