<?php
/** P01: live staging polish for Elementor templates, page duplication and media listing. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $updated = array();
		private $post_id;
		public static function create( $post_id ) { return new self( $post_id ); }
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public function update() { self::$updated[] = $this->post_id; }
		public function delete() {}
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';
	define( 'ELEMENTOR_VERSION', '4.4.4' );

	function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
	function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return $value; }
	function wp_encode_emoji( $text ) { return (string) $text; }
	function sanitize_title( $value ) { return strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $value ), '-' ) ); }
	function get_post_mime_type( $post ) { return (string) get_post_meta( is_object( $post ) ? $post->ID : $post, '_mime_type', true ); }
	function wp_get_attachment_url( $post_id ) { return (string) get_post_meta( $post_id, '_attachment_url', true ); }
	function wp_get_attachment_metadata( $post_id ) { return get_post_meta( $post_id, '_wp_attachment_metadata', true ); }
	function get_attached_file( $post_id ) { return (string) get_post_meta( $post_id, '_attached_file', true ); }
	function get_post_custom_keys( $post_id ) { return isset( $GLOBALS['wps']['meta'][ $post_id ] ) ? array_keys( $GLOBALS['wps']['meta'][ $post_id ] ) : false; }
	function wp_get_post_revisions( $post_id, $args = array() ) { return array(); }

	class P01_Document {
		public $elements = array();
		public $saves = 0;
		public $fail_next_save = false;
		public $built_with_elementor = true;
		public function get_elements_data() { return $this->elements; }
		public function is_built_with_elementor() { return $this->built_with_elementor; }
		public function is_editable_by_current_user() { return true; }
		public function get_newer_autosave() { return false; }
		public function save( $data ) {
			$this->saves++;
			if ( $this->fail_next_save ) {
				$this->fail_next_save = false;
				return false;
			}
			$this->elements = $data['elements'];
			return true;
		}
	}

	class P01_Documents {
		public $by_id = array();
		public function get( $post_id ) { return isset( $this->by_id[ (int) $post_id ] ) ? $this->by_id[ (int) $post_id ] : null; }
	}

	load_foundation();
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-read-abilities.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	foreach ( array( 'page-duplicate', 'media-read', 'elementor-widget-read' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$result = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $result, $result );
	}
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Module_Registry::boot();
	$registered = array_map( static function ( $name ) { return substr( $name, strlen( WPT_PREFIX ) ); }, array_keys( WPCMCP_Module_Registry::definitions() ) );
	sort( $registered, SORT_STRING );
	check( 'all three new abilities are registered', array( 'elementor-get-widget', 'media-list', 'page-duplicate' ) === $registered, $registered );

	$documents = new P01_Documents();
	\Elementor\Plugin::$instance = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->documents = $documents;

	wps_post( 5, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Existing page', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	wps_post( 6, array( 'post_type' => 'elementor_library', 'post_status' => 'draft', 'post_title' => 'Template header', 'post_modified_gmt' => '2026-01-02 00:00:00' ) );
	wps_post( 7, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Classic page' ) );
	$tree = array(
		array(
			'id' => 'section-1', 'elType' => 'container', 'title' => 'Main container', 'settings' => array( 'gap' => '20' ),
			'elements' => array(
				array( 'id' => 'heading-1', 'elType' => 'widget', 'widgetType' => 'heading', 'title' => 'Heading', 'settings' => array( 'title' => 'Template title', 'size' => 'xl' ), 'elements' => array() ),
				array( 'id' => 'form-1', 'elType' => 'widget', 'widgetType' => 'form', 'title' => 'Contact form', 'settings' => array( 'button_text' => 'Send', 'email_to' => 'old@example.test', 'email_to_2' => '', 'email_cc' => '', 'email_bcc' => '', 'email_reply_to' => '', 'webhooks' => array() ), 'elements' => array() ),
			),
		),
	);
	$documents->by_id[5] = new P01_Document();
	$documents->by_id[5]->elements = $tree;
	$documents->by_id[6] = new P01_Document();
	$documents->by_id[6]->elements = $tree;
	$documents->by_id[7] = new P01_Document();
	$documents->by_id[7]->built_with_elementor = false;

	check( 'Elementor reads accept a library template with object permission', ! is_wp_error( WPCMCP_Elementor_Support::load_elementor_page( array( 'page_id' => 6 ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'edit_post:6' );
	check( 'Elementor template reads check edit_post for that template ID', 'wpcmcp_forbidden' === code( WPCMCP_Elementor_Support::load_elementor_page( array( 'page_id' => 6 ) ) ) );
	$GLOBALS['wps']['denied'] = array();
	$template_tree = WPCMCP_Elementor_Read_Abilities::get_widget_tree( array( 'page_id' => 6 ) );
	check( 'the existing widget tree read works for elementor_library', ! is_wp_error( $template_tree ) && 2 === $template_tree['count'] && 6 === $template_tree['page']['page_id'], $template_tree );

	$single = call( 'elementor-get-widget', array( 'post_id' => 6, 'widget_id' => 'heading-1' ) );
	check( 'single widget read returns its exact settings and document version', ! is_wp_error( $single ) && 'heading-1' === $single['id'] && 'widget' === $single['elType'] && 'heading' === $single['widgetType'] && 'Template title' === $single['settings']['title'] && '2026-01-02 00:00:00' === $single['modified_gmt'] && strlen( $single['state_hash'] ) === 64, $single );
	check( 'single widget read returns parent path context without sibling data', ! is_wp_error( $single ) && '0' === $single['parent_path'] && 'section-1' === $single['parent_context'][0]['id'] && false === strpos( wp_json_encode( $single ), 'form-1' ) && ! isset( $single['items'] ) && ! isset( $single['structure'] ), $single );
	check( 'single widget read has clear not-Elementor and missing-widget errors', 'wpcmcp_elementor_widget_not_found' === code( call( 'elementor-get-widget', array( 'post_id' => 6, 'widget_id' => 'missing' ) ) ) && 'wpcmcp_not_elementor_page' === code( call( 'elementor-get-widget', array( 'post_id' => 7, 'widget_id' => 'missing' ) ) ) );

	$update = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'heading-1', 'settings_patch' => array( 'title' => 'Updated template title' ), 'expected_modified_gmt' => '2026-01-02 00:00:00' ) );
	check( 'Elementor update accepts elementor_library and keeps checkpoint and CSS behavior', ! is_wp_error( $update ) && true === $update['applied'] && $update['checkpoint_id'] > 0 && true === $update['css_regenerated'] && in_array( 6, \Elementor\Core\Files\CSS\Post::$updated, true ) && 'Updated template title' === $documents->by_id[6]->elements[0]['elements'][0]['settings']['title'], $update );
	$stale_template_update = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'heading-1', 'settings_patch' => array( 'title' => 'Stale update' ), 'expected_modified_gmt' => '2025-12-31 00:00:00' ) );
	check( 'Elementor template updates retain the modified timestamp conflict check', 'wpcmcp_edit_conflict' === code( $stale_template_update ), $stale_template_update );
	$documents->by_id[6]->fail_next_save = true;
	$before_failed_save = $documents->by_id[6]->elements;
	$failed_template_update = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'heading-1', 'settings_patch' => array( 'title' => 'Should roll back' ), 'expected_modified_gmt' => '2026-01-02 00:00:00' ) );
	check( 'template update save failures retain checkpoint rollback compatibility', 'wpcmcp_elementor_save_failed' === code( $failed_template_update ) && true === err( $failed_template_update, 'rollback_success' ) && $before_failed_save === $documents->by_id[6]->elements );

	$saves_before_recipient_attempt = $documents->by_id[6]->saves;
	$no_confirm = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'form-1', 'settings_patch' => array( 'email_to' => 'new@example.test' ), 'expected_modified_gmt' => '2026-01-02 00:00:00' ) );
	check( 'form recipient changes require confirm_recipient before saving', 'wpcmcp_recipient_confirmation_required' === code( $no_confirm ) && $saves_before_recipient_attempt === $documents->by_id[6]->saves, $no_confirm );
	$wrong_confirm = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'form-1', 'settings_patch' => array( 'email_to' => 'new@example.test' ), 'expected_modified_gmt' => '2026-01-02 00:00:00', 'confirm_recipient' => 'other@example.test' ) );
	check( 'form recipient confirmation must match the new destination', 'wpcmcp_recipient_confirmation_mismatch' === code( $wrong_confirm ), $wrong_confirm );
	$field_change = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'form-1', 'settings_patch' => array( 'button_text' => 'Send now' ), 'expected_modified_gmt' => '2026-01-02 00:00:00' ) );
	check( 'non-recipient form edits remain available without confirmation', ! is_wp_error( $field_change ) && true === $field_change['applied'], $field_change );
	$recipient_change = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'form-1', 'settings_patch' => array( 'email_to' => 'new@example.test' ), 'expected_modified_gmt' => '2026-01-02 00:00:00', 'confirm_recipient' => 'new@example.test' ) );
	check( 'matching form recipient confirmation allows the write', ! is_wp_error( $recipient_change ) && true === $recipient_change['applied'] && 'new@example.test' === $documents->by_id[6]->elements[0]['elements'][1]['settings']['email_to'], $recipient_change );
	$multiple_recipients = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'page_id' => 6, 'widget_id' => 'form-1', 'settings_patch' => array( 'email_cc' => 'cc@example.test', 'webhooks' => array( 'https://hooks.example.test/new' ) ), 'expected_modified_gmt' => '2026-01-02 00:00:00', 'confirm_recipient' => 'cc@example.test' ) );
	check( 'one confirm_recipient cannot approve multiple distinct delivery destinations', 'wpcmcp_recipient_confirmation_required' === code( $multiple_recipients ), $multiple_recipients );

	wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Full width home', 'post_name' => 'full-width-home', 'post_content' => '<!-- page content -->', 'post_excerpt' => 'Home excerpt', 'post_parent' => 0 ) );
	$copy_meta = array(
		'_wp_page_template' => 'elementor_canvas',
		'_elementor_data' => '[{"id":"heading-1"}]',
		'_elementor_edit_mode' => 'builder',
		'_elementor_template_type' => 'page',
		'_elementor_version' => '4.4.4',
		'_elementor_pro_version' => '3.28.0',
		'_elementor_page_settings' => array( 'hide_title' => 'yes' ),
		'_elementor_controls_usage' => array( 'heading' => 1 ),
		'site-sidebar-layout' => 'no-sidebar',
		'site-content-layout' => 'page-builder',
		'ast-site-content-layout' => 'full-width',
		'site-post-title' => 'disabled',
		'ast-title-bar-display' => 'disabled',
		'ast-featured-img' => 'disabled',
		'ast-breadcrumbs-content' => 'disabled',
		'theme-transparent-header-meta' => 'enabled',
		'adv-header-id-meta' => '42',
		'stick-header-meta' => 'enabled',
		'header-above-stick-meta' => 'enabled',
		'header-main-stick-meta' => 'enabled',
		'header-below-stick-meta' => 'enabled',
		'footer-sml-layout' => 'disabled',
		'_thumbnail_id' => '44',
		'ast-sidebar-layout-style' => 'compact',
	);
	foreach ( $copy_meta as $key => $value ) { update_post_meta( 10, $key, $value ); }
	foreach ( array( '_edit_lock' => 'lock', '_edit_last' => '7', '_wpml_trid' => '88', '_transient_elementor' => 'cache', '_wpcmcp_state' => 'checkpoint', '_internal-secret-token' => 'private' ) as $key => $value ) { update_post_meta( 10, $key, $value ); }
	$post_count_before_dry_run = count( $GLOBALS['wps']['posts'] );
	$duplicate_dry = call( 'page-duplicate', array( 'source_id' => 10, 'title' => 'Home draft copy', 'slug' => 'home-draft-copy', 'dry_run' => true ) );
	check( 'page duplicate dry_run returns a state hash without creating a post', ! is_wp_error( $duplicate_dry ) && false === $duplicate_dry['applied'] && 64 === strlen( $duplicate_dry['state_hash'] ) && 0 === $duplicate_dry['new_post_id'] && $post_count_before_dry_run === count( $GLOBALS['wps']['posts'] ), $duplicate_dry );
	check( 'page duplicate requires explicit confirmation and a current source hash', 'wpcmcp_confirmation_required' === code( call( 'page-duplicate', array( 'source_id' => 10, 'title' => 'Home draft copy', 'slug' => 'home-draft-copy' ) ) ) && 'wpcmcp_edit_conflict' === code( call( 'page-duplicate', array( 'source_id' => 10, 'title' => 'Home draft copy', 'slug' => 'home-draft-copy', 'confirm' => true, 'expected_state_hash' => str_repeat( 'a', 64 ) ) ) ) );
	$duplicate = call( 'page-duplicate', array( 'source_id' => 10, 'title' => 'Home draft copy', 'slug' => 'home-draft-copy', 'confirm' => true, 'expected_state_hash' => $duplicate_dry['state_hash'] ) );
	$new_id = is_wp_error( $duplicate ) ? 0 : (int) $duplicate['new_post_id'];
	$new_post = $new_id ? get_post( $new_id ) : null;
	check( 'page duplicate always creates a draft with requested title and slug', ! is_wp_error( $duplicate ) && $new_post && 'draft' === $new_post->post_status && 'Home draft copy' === $new_post->post_title && 'home-draft-copy' === $new_post->post_name && 'page' === $new_post->post_type, $duplicate );
	check( 'page duplicate copies Elementor and full-width layout meta', ! is_wp_error( $duplicate ) && 'elementor_canvas' === get_post_meta( $new_id, '_wp_page_template', true ) && '[{"id":"heading-1"}]' === get_post_meta( $new_id, '_elementor_data', true ) && 'builder' === get_post_meta( $new_id, '_elementor_edit_mode', true ) && 'full-width' === get_post_meta( $new_id, 'ast-site-content-layout', true ) && 'no-sidebar' === get_post_meta( $new_id, 'site-sidebar-layout', true ) && '44' === get_post_meta( $new_id, '_thumbnail_id', true ), $duplicate );
	$copied_meta_matches = ! is_wp_error( $duplicate );
	foreach ( $copy_meta as $key => $value ) { if ( get_post_meta( $new_id, $key, true ) !== $value ) { $copied_meta_matches = false; } }
	check( 'page duplicate copies all required Elementor and theme layout metadata', $copied_meta_matches && 'compact' === get_post_meta( $new_id, 'ast-sidebar-layout-style', true ), $duplicate );
	check( 'page duplicate excludes locks, WPML IDs, cache and internal metadata', ! metadata_exists( 'post', $new_id, '_edit_lock' ) && ! metadata_exists( 'post', $new_id, '_edit_last' ) && ! metadata_exists( 'post', $new_id, '_wpml_trid' ) && ! metadata_exists( 'post', $new_id, '_transient_elementor' ) && ! metadata_exists( 'post', $new_id, '_wpcmcp_state' ) && ! metadata_exists( 'post', $new_id, '_internal-secret-token' ), $new_id ? $GLOBALS['wps']['meta'][ $new_id ] : array() );
	check( 'page duplicate returns edit URLs, copied meta summary, audit and Elementor CSS', ! is_wp_error( $duplicate ) && false !== strpos( $duplicate['edit_url'], 'post=' . $new_id ) && false !== strpos( $duplicate['elementor_editor_url'], 'action=elementor' ) && in_array( '_elementor_data', $duplicate['copied_meta']['keys'], true ) && in_array( 'ast-site-content-layout', $duplicate['copied_meta']['keys'], true ) && $duplicate['audit_request_id'] === last_audit( 'id' ) && in_array( $new_id, \Elementor\Core\Files\CSS\Post::$updated, true ), $duplicate );
	$GLOBALS['wps']['denied'] = array( 'edit_post:10' );
	check( 'page duplicate checks edit_post for the source post ID', 'wpcmcp_forbidden' === code( call( 'page-duplicate', array( 'source_id' => 10, 'dry_run' => true ) ) ) );
	$GLOBALS['wps']['denied'] = array();
	wps_post( 11, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'News item', 'post_name' => 'news-item', 'post_content' => 'Post text' ) );
	$post_dry = call( 'page-duplicate', array( 'source_id' => 11, 'dry_run' => true ) );
	$post_copy = call( 'page-duplicate', array( 'source_id' => 11, 'confirm' => true, 'expected_state_hash' => $post_dry['state_hash'] ) );
	$post_copy_item = is_wp_error( $post_copy ) ? null : get_post( $post_copy['new_post_id'] );
	check( 'page duplicate supports eligible posts and defaults title and slug to the source', ! is_wp_error( $post_dry ) && ! is_wp_error( $post_copy ) && $post_copy_item && 'post' === $post_copy_item->post_type && 'draft' === $post_copy_item->post_status && 'News item' === $post_copy_item->post_title && 'news-item' === $post_copy_item->post_name && 'Post text' === $post_copy_item->post_content, $post_copy );

	foreach ( array( 20, 21, 22 ) as $id ) {
		wps_post( $id, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Banner ' . $id ) );
		update_post_meta( $id, '_mime_type', 'image/jpeg' );
		update_post_meta( $id, '_attachment_url', 'https://example.test/uploads/banner-' . $id . '.jpg' );
		update_post_meta( $id, '_wp_attachment_image_alt', 'Banner alt ' . $id );
		update_post_meta( $id, '_wp_attachment_metadata', array( 'width' => 1200 + $id, 'height' => 800, 'filesize' => 3456 + $id ) );
	}
	wps_post( 23, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Document 23' ) );
	update_post_meta( 23, '_mime_type', 'application/pdf' );
	update_post_meta( 23, '_attachment_url', 'https://example.test/uploads/document-23.pdf' );
	$media = call( 'media-list', array( 'mime_type' => 'image/jpeg', 'search' => 'Banner', 'page' => 1, 'per_page' => 1 ) );
	check( 'media list returns bounded attachment fields and pagination', ! is_wp_error( $media ) && 1 === count( $media['items'] ) && 'attachment' === get_post( $media['items'][0]['id'] )->post_type && 'image/jpeg' === $media['items'][0]['mime_type'] && 1200 + $media['items'][0]['id'] === $media['items'][0]['width'] && 800 === $media['items'][0]['height'] && $media['items'][0]['filesize'] > 0 && true === $media['has_more'] && 1 === $media['per_page'], $media );
	check( 'media list passes MIME and search filters to WordPress', isset( $GLOBALS['wps']['last_query']['post_mime_type'] ) && 'image/jpeg' === $GLOBALS['wps']['last_query']['post_mime_type'] && 'Banner' === $GLOBALS['wps']['last_query']['s'] );
	$media_page_two = call( 'media-list', array( 'mime_type' => 'image/jpeg', 'search' => 'Banner', 'page' => 2, 'per_page' => 1 ) );
	check( 'media list pagination advances without repeating the first attachment', ! is_wp_error( $media_page_two ) && 1 === count( $media_page_two['items'] ) && 21 === $media_page_two['items'][0]['id'], $media_page_two );
	$image_media = call( 'media-list', array( 'mime_type' => 'image', 'per_page' => 100 ) );
	check( 'media list accepts MIME category filters', ! is_wp_error( $image_media ) && 3 === count( $image_media['items'] ) && 'image/jpeg' === $image_media['items'][0]['mime_type'], $image_media );
	$media_cap = WPCMCP_Media_Read::list_media( array( 'per_page' => 500 ) );
	check( 'media list caps per_page', ! is_wp_error( $media_cap ) && 100 === $media_cap['per_page'], $media_cap );

	finish();
}
