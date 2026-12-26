<?php
/** V02: restore revisions and checkpoints. Task: docs/tasks/V02.md */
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
	require __DIR__ . '/../lib/harness.php';
	define( 'EMPTY_TRASH_DAYS', 30 );

	function post_type_supports( $type, $feature ) {
		$object = get_post_type_object( (string) $type );
		return null !== $object && isset( $object->supports ) && in_array( $feature, $object->supports, true );
	}
	function wp_revisions_enabled( $post ) { return post_type_supports( $post->post_type, 'revisions' ); }
	function wp_restore_post_revision( $revision, $fields = null ) {
		$revision = get_post( $revision );
		if ( ! $revision || 'revision' !== $revision->post_type ) { return null; }
		$parent = get_post( $revision->post_parent );
		if ( ! $parent ) { return null; }
		return wp_update_post(
			array(
				'ID'           => (int) $parent->ID,
				'post_title'   => (string) $revision->post_title,
				'post_content' => (string) $revision->post_content,
				'post_excerpt' => (string) $revision->post_excerpt,
			),
			true
		);
	}
	function get_date_from_gmt( $date ) { return (string) $date; }
	function get_post_field( $field, $post_id ) { $post = get_post( $post_id ); return $post && isset( $post->$field ) ? $post->$field : ''; }
	function wp_trash_post( $post_id ) { return wp_update_post( array( 'ID' => (int) $post_id, 'post_status' => 'trash' ), true ); }
	function wp_untrash_post( $post_id ) { return wp_update_post( array( 'ID' => (int) $post_id, 'post_status' => 'draft' ), true ); }

	class V02_Document {
		public $page_id;
		public $elements = array();
		public $saves = 0;
		public function __construct( $page_id, $elements ) { $this->page_id = (int) $page_id; $this->elements = $elements; }
		public function is_editable_by_current_user() { return true; }
		public function get_elements_data() { return $this->elements; }
		public function save( $data ) {
			$this->saves++;
			$this->elements = $data['elements'];
			update_post_meta( $this->page_id, '_elementor_data', wp_slash( wp_json_encode( $this->elements ) ) );
			return true;
		}
	}
	class V02_Documents {
		public $items = array();
		public function get( $id ) { return isset( $this->items[ (int) $id ] ) ? $this->items[ (int) $id ] : null; }
	}

	function v02_revision( $id, $parent_id, $title, $content, $excerpt = '' ) {
		return wps_post(
			$id,
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => (int) $parent_id,
				'post_title'   => (string) $title,
				'post_content' => (string) $content,
				'post_excerpt' => (string) $excerpt,
			)
		);
	}
	function v02_checkpoint_call( $checkpoint_id, $type, $resource_id, $hash, $extra = array() ) {
		return call(
			'checkpoint-restore',
			array_merge(
				array(
					'checkpoint_id'       => (int) $checkpoint_id,
					'resource_type'       => (string) $type,
					'resource_id'         => (string) $resource_id,
					'confirm'             => true,
					'expected_state_hash' => (string) $hash,
				),
				$extra
			)
		);
	}
	function v02_preview_checkpoint( $checkpoint_id, $type, $resource_id ) {
		return call(
			'checkpoint-restore',
			array(
				'checkpoint_id' => (int) $checkpoint_id,
				'resource_type' => (string) $type,
				'resource_id'   => (string) $resource_id,
				'dry_run'       => true,
			)
		);
	}
	function v02_value( $result, $key, $fallback = null ) {
		return is_array( $result ) && array_key_exists( $key, $result ) ? $result[ $key ] : $fallback;
	}
	function v02_elementor_json( $elements ) { return wp_json_encode( $elements, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }

	register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Post', 'supports' => array( 'title', 'editor', 'excerpt', 'revisions' ) ) );
	register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true, 'label' => 'Page', 'supports' => array( 'title', 'editor', 'excerpt', 'revisions' ) ) );
	register_post_type( 'wpcmcp_audit', array() );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );

	load_foundation();
	foreach ( array( 'content-read', 'content-write', 'menus-read', 'menus-write', 'rollback' ) as $slug ) {
		$loaded = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/' . $slug );
		check( "module $slug loads", true === $loaded, $loaded );
	}
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Module_Registry::boot();

	$documents = new V02_Documents();
	\Elementor\Plugin::$instance = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->documents = $documents;

	wps_post( 1, array( 'post_status' => 'publish', 'post_title' => 'Start title', 'post_content' => 'Start content', 'post_excerpt' => 'Start excerpt' ) );
	wps_post( 2, array( 'post_status' => 'publish', 'post_title' => 'Other title', 'post_content' => 'Other content' ) );
	v02_revision( 11, 1, 'Revision title', 'Revision content', 'Revision excerpt' );

	$start = call( 'content-get', array( 'post_id' => 1 ) );
	$revised = call(
		'revision-restore',
		array(
			'post_id'             => 1,
			'revision_id'         => 11,
			'confirm'             => true,
			'expected_state_hash' => is_array( $start ) ? $start['state_hash'] : '',
		)
	);
	check( 'revision restore changes the revision fields and returns its undo checkpoint', is_array( $revised ) && true === v02_value( $revised, 'applied', false ) && 1 === v02_value( $revised, 'post_id', 0 ) && 11 === v02_value( $revised, 'revision_id', 0 ) && (int) v02_value( $revised, 'checkpoint_id', 0 ) > 0 && 'Revision title' === get_post( 1 )->post_title && 'Revision content' === get_post( 1 )->post_content, $revised );
	check( 'revision restore lists fields it does not restore', array( 'terms', 'thumbnail', 'SEO meta', 'comments' ) === v02_value( $revised, 'not_restored' ), $revised );
	$undone = v02_checkpoint_call( v02_value( $revised, 'checkpoint_id', 0 ), 'content', 1, v02_value( $revised, 'state_hash', '' ) );
	check( 'the revision undo checkpoint returns the item to its starting state', is_array( $undone ) && true === v02_value( $undone, 'applied', false ) && 'Start title' === get_post( 1 )->post_title && 'Start content' === get_post( 1 )->post_content && 'Start excerpt' === get_post( 1 )->post_excerpt, $undone );

	$stale = call( 'revision-restore', array( 'post_id' => 1, 'revision_id' => 11, 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) );
	check( 'a stale revision restore hash is refused', 'wpcmcp_edit_conflict' === code( $stale ) && 'Start title' === get_post( 1 )->post_title, $stale );

	$other_state = WPCMCP_Content_Read::content_state( get_post( 2 ) );
	$other_checkpoint = WPCMCP_State_Checkpoint::create( 'content', '2', 'content-update', $other_state );
	$mismatch = v02_preview_checkpoint( $other_checkpoint, 'content', 1 );
	check( 'a checkpoint for another resource is refused', 'wpcmcp_state_checkpoint_mismatch' === code( $mismatch ) && 'Start title' === get_post( 1 )->post_title, $mismatch );

	$corrupt_checkpoint = WPCMCP_State_Checkpoint::create( 'content', '1', 'content-update', WPCMCP_Content_Read::content_state( get_post( 1 ) ) );
	update_post_meta( $corrupt_checkpoint, WPCMCP_State_Checkpoint::META_KEY, '{' );
	$corrupt = v02_preview_checkpoint( $corrupt_checkpoint, 'content', 1 );
	check( 'a corrupt checkpoint is refused without changing content', 'wpcmcp_state_checkpoint_corrupt' === code( $corrupt ) && 'Start title' === get_post( 1 )->post_title, $corrupt );

	wps_post( 3, array( 'post_status' => 'publish', 'post_title' => 'Deleted parent' ) );
	v02_revision( 31, 3, 'Deleted revision', 'Deleted content' );
	wp_delete_post( 3, true );
	$deleted_parent = call( 'revision-restore', array( 'post_id' => 3, 'revision_id' => 31, 'confirm' => true, 'expected_state_hash' => str_repeat( '1', 64 ) ) );
	check( 'a deleted revision parent has a clear error', 'wpcmcp_revision_parent_not_found' === code( $deleted_parent ), $deleted_parent );

	$old_elements = array( array( 'id' => 'heading', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'Revision heading' ), 'elements' => array() ) );
	$new_elements = array( array( 'id' => 'heading', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'Current heading' ), 'elements' => array() ) );
	wps_post( 50, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor start', 'post_content' => 'Start page' ) );
	$document = new V02_Document( 50, $new_elements );
	$documents->items[50] = $document;
	update_post_meta( 50, '_elementor_data', v02_elementor_json( $new_elements ) );
	$elementor_revision = v02_revision( 51, 50, 'Elementor revision', 'Revision page' );
	update_post_meta( 51, '_elementor_data', v02_elementor_json( $old_elements ) );
	$preview = call( 'revision-restore', array( 'post_id' => 50, 'revision_id' => 51, 'dry_run' => true ) );
	$css_before = \Elementor\Core\Files\CSS\Post::$updates;
	$elementor = call( 'revision-restore', array( 'post_id' => 50, 'revision_id' => 51, 'confirm' => true, 'expected_state_hash' => v02_value( $preview, 'state_hash', '' ) ) );
	check( 'an Elementor revision restores document settings and regenerates CSS', is_array( $elementor ) && true === v02_value( $elementor, 'elementor_restored', false ) && true === v02_value( $elementor, 'css_regenerated', false ) && $old_elements === $document->elements && $css_before < \Elementor\Core\Files\CSS\Post::$updates, $elementor );

	$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
	check( 'content and menu checkpoint restorers are registered', isset( $restorers['content']['read'], $restorers['content']['restore'], $restorers['content']['same'] ) && isset( $restorers['menu']['read'], $restorers['menu']['restore'], $restorers['menu']['same'] ), $restorers );

	wps_post( 60, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Page status' ) );
	$page_checkpoint = WPCMCP_Content_Checkpoint::create( 'page', 60, 'wordpress-trash-page', WPCMCP_Content_Checkpoint::page_state( get_post( 60 ) ) );
	wp_trash_post( 60 );
	$page_preview = v02_preview_checkpoint( $page_checkpoint, 'page', 60 );
	$page_restore = v02_checkpoint_call( $page_checkpoint, 'page', 60, v02_value( $page_preview, 'state_hash', '' ) );
	check( 'a legacy content checkpoint restores page state and creates an undo checkpoint', is_array( $page_restore ) && true === v02_value( $page_restore, 'applied', false ) && 'publish' === get_post( 60 )->post_status && (int) v02_value( $page_restore, 'checkpoint_id', 0 ) > 0, $page_restore );
	$page_undo_preview = v02_preview_checkpoint( v02_value( $page_restore, 'checkpoint_id', 0 ), 'page', 60 );
	$page_undo = v02_checkpoint_call( v02_value( $page_restore, 'checkpoint_id', 0 ), 'page', 60, v02_value( $page_undo_preview, 'state_hash', '' ) );
	check( 'the undo of a legacy content checkpoint restores the state before it', is_array( $page_undo ) && 'trash' === get_post( 60 )->post_status, $page_undo );

	wps_post( 61, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Image' ) );
	update_post_meta( 61, '_wp_attachment_image_alt', 'Old alt' );
	$media_checkpoint = WPCMCP_Content_Checkpoint::create( 'media', 61, 'media-update-alt', WPCMCP_Content_Checkpoint::media_state( 61 ) );
	update_post_meta( 61, '_wp_attachment_image_alt', 'New alt' );
	$media_preview = v02_preview_checkpoint( $media_checkpoint, 'media', 61 );
	$media_restore = v02_checkpoint_call( $media_checkpoint, 'media', 61, v02_value( $media_preview, 'state_hash', '' ) );
	check( 'a legacy media checkpoint restores attachment alt text', is_array( $media_restore ) && 'Old alt' === get_post_meta( 61, '_wp_attachment_image_alt', true ), $media_restore );

	wps_post( 70, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor checkpoint' ) );
	$checkpoint_doc = new V02_Document( 70, $old_elements );
	$documents->items[70] = $checkpoint_doc;
	$elementor_checkpoint = WPCMCP_Elementor_Checkpoint::create( get_post( 70 ), $old_elements, 'elementor-update-widget' );
	$checkpoint_doc->save( array( 'elements' => $new_elements ) );
	$elementor_preview = v02_preview_checkpoint( $elementor_checkpoint, 'elementor', 70 );
	$elementor_checkpoint_restore = v02_checkpoint_call( $elementor_checkpoint, 'elementor', 70, v02_value( $elementor_preview, 'state_hash', '' ) );
	check( 'an Elementor checkpoint restores settings and regenerates CSS', is_array( $elementor_checkpoint_restore ) && $old_elements === $checkpoint_doc->elements && true === v02_value( $elementor_checkpoint_restore, 'css_regenerated', false ), $elementor_checkpoint_restore );

	$external_checkpoint = WPCMCP_State_Checkpoint::create( 'external', 'core/example', 'core/example', array( 'item_id' => 1 ) );
	$external = v02_preview_checkpoint( $external_checkpoint, 'external', 'core/example' );
	check( 'an external bridge checkpoint is refused because its original arguments are unavailable', 'wpcmcp_external_checkpoint_unsupported' === code( $external ), $external );

	finish();
}
