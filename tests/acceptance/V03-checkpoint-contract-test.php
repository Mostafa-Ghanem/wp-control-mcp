<?php
/** V03: checkpoint contract, restore by ID, and restorer public view. Task: docs/tasks/V03.md */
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

	function post_type_supports( $type, $feature ) {
		$object = get_post_type_object( (string) $type );
		return null !== $object && isset( $object->supports ) && in_array( $feature, $object->supports, true );
	}
	function wp_revisions_enabled( $post ) { return post_type_supports( $post->post_type, 'revisions' ); }
	function wp_get_post_revisions( $post_id, $args = array() ) { return array(); }
	function get_date_from_gmt( $date ) { return (string) $date; }
	function get_post_field( $field, $post_id ) { $post = get_post( $post_id ); return $post && isset( $post->$field ) ? $post->$field : ''; }
	function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return (string) $value; }
	function wp_encode_emoji( $s ) { return (string) $s; }
	if ( ! function_exists( 'wp_cache_delete' ) ) { function wp_cache_delete( $key, $group = '' ) { return true; } }

	class V03_Document {
		public $page_id;
		public $elements = array();
		public $built    = true;
		public $editable = true;
		public function __construct( $page_id, $elements ) { $this->page_id = (int) $page_id; $this->elements = $elements; }
		public function is_built_with_elementor() { return $this->built; }
		public function is_editable_by_current_user() { return $this->editable; }
		public function get_elements_data() { return $this->elements; }
		public function get_newer_autosave() { return false; }
		public function save( $data ) {
			$this->elements = $data['elements'];
			update_post_meta( $this->page_id, '_elementor_data', wp_slash( wp_json_encode( $this->elements ) ) );
			return true;
		}
	}
	class V03_Documents {
		public $items = array();
		public function get( $id ) { return isset( $this->items[ (int) $id ] ) ? $this->items[ (int) $id ] : null; }
	}

	register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Post', 'supports' => array( 'title', 'editor', 'excerpt', 'revisions' ) ) );
	register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true, 'label' => 'Page', 'supports' => array( 'title', 'editor', 'excerpt', 'revisions' ) ) );
	register_post_type( 'elementor_library', array( 'public' => true, 'show_ui' => true, 'label' => 'Template', 'supports' => array( 'title', 'editor', 'revisions' ) ) );
	register_post_type( 'wpcmcp_audit', array() );

	foreach ( array(
		'page-support',
		'read-abilities',
		'elementor-checkpoint',
		'elementor-support',
		'elementor-read-abilities',
		'write-abilities',
		'elementor-write-abilities',
		'plugin-theme-support',
		'code-checkpoint',
		'managed-code-support',
		'plugin-theme-abilities',
		'managed-code-abilities',
		'diagnostic-support',
		'diagnostic-abilities',
		'content-checkpoint',
		'media-abilities',
		'page-lifecycle-abilities',
		'redirect-support',
		'redirect-abilities',
		'user-enum-guard',
		'user-enum-abilities',
		'seo-abilities',
		'abilities',
	) as $inc ) {
		need( "includes/class-wpcmcp-$inc.php" );
	}

	load_foundation();
	foreach ( array( 'checkpoint-info', 'content-read', 'content-write', 'rollback', 'audit-read' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$loaded = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $loaded, $loaded );
	}
	/* Boot before registering abilities, matching WPCMCP_Plugin::boot(). */
	WPCMCP_Module_Registry::boot();
	WPCMCP_Abilities::register_abilities();
	WPCMCP_SEO_Abilities::register_abilities();
	WPCMCP_Module_Registry::register_abilities();

	/* Manifest check for checkpoint-info alone. */
	$manifest_file = dirname( __DIR__ ) . '/manifest/checkpoint-info.txt';
	$manifest_want = is_file( $manifest_file ) ? preg_split( '/\s+/', trim( file_get_contents( $manifest_file ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
	check( 'checkpoint-info has no abilities', array() === $manifest_want && array() === WPCMCP_Checkpoint_Info::abilities() );

	$documents = new V03_Documents();
	\Elementor\Plugin::$instance            = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->documents = $documents;

	/* ------------------------------------------------------------------
	 * 1. Restore by ID only: dry run shows type and ID; confirm restores.
	 * ------------------------------------------------------------------ */
	wps_reset();
	$original_title = 'مرحبا "العالم" \\ path';
	wps_post( 201, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => $original_title, 'post_content' => 'Original body', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	$read1 = call( 'content-get', array( 'post_id' => 201 ) );
	$upd1  = call( 'content-update', array( 'post_id' => 201, 'title' => 'Changed title', 'confirm' => true, 'expected_state_hash' => $read1['state_hash'] ) );
	check( 'content-update returns checkpoint metadata', is_array( $upd1 ) && isset( $upd1['checkpoint'] ) && is_array( $upd1['checkpoint'] ) && $upd1['checkpoint_id'] === $upd1['checkpoint']['id'] && 'content' === $upd1['checkpoint']['resource_type'] && '201' === $upd1['checkpoint']['resource_id'] && true === $upd1['checkpoint']['restorable'], $upd1 );

	$dry_id_only = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd1['checkpoint_id'], 'dry_run' => true ) );
	check( 'restore by ID only dry run shows type and ID', is_array( $dry_id_only ) && true === $dry_id_only['dry_run'] && 'content' === $dry_id_only['resource_type'] && '201' === $dry_id_only['resource_id'] && ! empty( $dry_id_only['state_hash'] ), $dry_id_only );
	check( 'restore dry run with checkpoint_id 0 has no checkpoint key', is_array( $dry_id_only ) && 0 === $dry_id_only['checkpoint_id'] && ! array_key_exists( 'checkpoint', $dry_id_only ), $dry_id_only );

	$restored_id_only = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd1['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $dry_id_only['state_hash'] ) );
	check( 'restore by ID only confirm restores exact content', is_array( $restored_id_only ) && true === $restored_id_only['applied'] && $original_title === get_post( 201 )->post_title && isset( $restored_id_only['checkpoint']['restorable'] ) && true === $restored_id_only['checkpoint']['restorable'], $restored_id_only );

	/* ------------------------------------------------------------------
	 * 2. Wrong resource_type with a valid ID: refused, nothing changed.
	 * ------------------------------------------------------------------ */
	$before_wrong = get_post( 201 )->post_title;
	$wrong_type   = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd1['checkpoint_id'], 'resource_type' => 'page', 'dry_run' => true ) );
	check( 'wrong resource_type with valid checkpoint_id is refused', is_wp_error( $wrong_type ) && 'wpcmcp_state_checkpoint_mismatch' === code( $wrong_type ), $wrong_type );
	check( 'wrong resource_type leaves post unchanged', $before_wrong === get_post( 201 )->post_title );

	/* ------------------------------------------------------------------
	 * 3. elementor-update-widget result: checkpoint.resource_type is
	 *    elementor, and it can be passed back as it is.
	 * ------------------------------------------------------------------ */
	wps_reset();
	$el_before = array(
		array(
			'id'         => 'w-head',
			'elType'     => 'widget',
			'widgetType' => 'heading',
			'settings'   => array( 'title' => 'عنوان "أصلي" \\ 1' ),
			'elements'   => array(),
		),
	);
	wps_post( 301, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'El Page', 'post_modified_gmt' => '2026-01-01 10:00:00' ) );
	update_post_meta( 301, '_elementor_data', wp_slash( wp_json_encode( $el_before ) ) );
	$documents->items = array( 301 => new V03_Document( 301, $el_before ) );

	$el_dry = call(
		'elementor-update-widget',
		array(
			'page_id'               => 301,
			'widget_id'             => 'w-head',
			'settings_patch'        => array( 'title' => 'Updated Heading' ),
			'expected_modified_gmt' => '2026-01-01 10:00:00',
			'dry_run'               => true,
		)
	);
	check( 'elementor-update-widget dry_run with checkpoint_id 0 has no checkpoint key', is_array( $el_dry ) && 0 === $el_dry['checkpoint_id'] && ! array_key_exists( 'checkpoint', $el_dry ), $el_dry );

	$el_upd = call(
		'elementor-update-widget',
		array(
			'page_id'               => 301,
			'widget_id'             => 'w-head',
			'settings_patch'        => array( 'title' => 'Updated Heading' ),
			'expected_modified_gmt' => '2026-01-01 10:00:00',
		)
	);
	check( 'elementor-update-widget returns checkpoint with resource_type elementor', is_array( $el_upd ) && isset( $el_upd['checkpoint'] ) && 'elementor' === $el_upd['checkpoint']['resource_type'] && '301' === $el_upd['checkpoint']['resource_id'] && true === $el_upd['checkpoint']['restorable'] && $el_upd['checkpoint_id'] === $el_upd['checkpoint']['id'], $el_upd );

	$cp       = $el_upd['checkpoint'];
	$el_r_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp['id'], 'resource_type' => $cp['resource_type'], 'resource_id' => $cp['resource_id'], 'dry_run' => true ) );
	check( 'elementor checkpoint metadata can be passed directly to checkpoint-restore dry_run', is_array( $el_r_dry ) && true === $el_r_dry['dry_run'] && 'elementor' === $el_r_dry['resource_type'], $el_r_dry );
	$el_r_go = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp['id'], 'resource_type' => $cp['resource_type'], 'resource_id' => $cp['resource_id'], 'confirm' => true, 'expected_state_hash' => $el_r_dry['state_hash'] ) );
	check( 'elementor checkpoint restores original heading', is_array( $el_r_go ) && true === $el_r_go['applied'] && 'عنوان "أصلي" \\ 1' === $documents->items[301]->elements[0]['settings']['title'], $el_r_go );

	/* ------------------------------------------------------------------
	 * 4. External, code, SEO, redirect, term and WPML checkpoints:
	 *    restorable false (both describe() and checkpoint-list).
	 * ------------------------------------------------------------------ */
	wps_reset();
	$cp_external = WPCMCP_State_Checkpoint::create( 'external', '99', 'external-execute', array( 'ability' => 'other/op' ) );
	$cp_code     = WPCMCP_Code_Checkpoint::create( 'plugin', 'demo/demo.php', '<?php // secret' );
	$seo_ref     = new ReflectionMethod( 'WPCMCP_SEO_Abilities', 'create_checkpoint' );
	$seo_ref->setAccessible( true );
	$cp_seo      = $seo_ref->invoke( null, new WP_Post( array( 'ID' => 12 ) ), 'yoast', array( 'title' => 'SEO' ) );
	$cp_redirect = WPCMCP_Redirect_Support::create_checkpoint( 'hash-1', 3, array( 'url' => '/old', 'action_data' => array( 'url' => '/new' ) ) );
	$cp_term     = WPCMCP_State_Checkpoint::create( 'term', '15', 'term-update', array( 'name' => 'News' ) );
	$cp_wpml     = WPCMCP_State_Checkpoint::create( 'wpml-translation', '22', 'wpml-link', array( 'lang' => 'ar' ) );

	foreach ( array(
		'external' => $cp_external,
		'code'     => $cp_code,
		'seo'      => $cp_seo,
		'redirect' => $cp_redirect,
		'term'     => $cp_term,
		'wpml'     => $cp_wpml,
	) as $label => $cp_id ) {
		$desc = WPCMCP_Checkpoint_Info::describe( $cp_id );
		check( "$label checkpoint has restorable false", is_array( $desc ) && $cp_id === $desc['id'] && false === $desc['restorable'], $desc );
	}

	/* checkpoint-list includes restore_resource_type and restorable. */
	$cp_el_list = WPCMCP_Elementor_Checkpoint::create( new WP_Post( array( 'ID' => 12, 'post_modified_gmt' => '2026-01-01 00:00:00' ) ), array( array( 'id' => 'w1' ) ), 'elementor-update-widget' );
	$list       = call( 'checkpoint-list' );
	$list_by_id = array();
	foreach ( is_array( $list ) && isset( $list['items'] ) ? $list['items'] : array() as $row ) {
		$list_by_id[ $row['checkpoint_id'] ] = $row;
	}
	check( 'checkpoint-list keeps resource_type page and adds restore_resource_type elementor + restorable true', isset( $list_by_id[ $cp_el_list ] ) && 'page' === $list_by_id[ $cp_el_list ]['resource_type'] && 'elementor' === $list_by_id[ $cp_el_list ]['restore_resource_type'] && true === $list_by_id[ $cp_el_list ]['restorable'], isset( $list_by_id[ $cp_el_list ] ) ? $list_by_id[ $cp_el_list ] : $list );
	check( 'checkpoint-list marks non-restorable checkpoints restorable false', isset( $list_by_id[ $cp_code ], $list_by_id[ $cp_seo ], $list_by_id[ $cp_redirect ], $list_by_id[ $cp_external ], $list_by_id[ $cp_term ], $list_by_id[ $cp_wpml ] ) && false === $list_by_id[ $cp_code ]['restorable'] && false === $list_by_id[ $cp_seo ]['restorable'] && false === $list_by_id[ $cp_redirect ]['restorable'] && false === $list_by_id[ $cp_external ]['restorable'] && false === $list_by_id[ $cp_term ]['restorable'] && false === $list_by_id[ $cp_wpml ]['restorable'], $list );

	/* ------------------------------------------------------------------
	 * 5. Deleted or corrupt checkpoint: restorable false and no exception.
	 * ------------------------------------------------------------------ */
	$deleted_desc = WPCMCP_Checkpoint_Info::describe( 999999 );
	check( 'deleted checkpoint returns restorable false without exception', array( 'id' => 999999, 'resource_type' => null, 'resource_id' => null, 'restorable' => false ) === $deleted_desc, $deleted_desc );

	$corrupt_state = wp_insert_post( array( 'post_type' => 'wpcmcp_state_cp', 'post_status' => 'private', 'post_title' => 'bad' ) );
	update_post_meta( $corrupt_state, '_wpcmcp_state', '{not-json' );
	$corrupt_desc = WPCMCP_Checkpoint_Info::describe( $corrupt_state );
	check( 'corrupt state checkpoint returns restorable false without exception', array( 'id' => $corrupt_state, 'resource_type' => null, 'resource_id' => null, 'restorable' => false ) === $corrupt_desc, $corrupt_desc );

	$corrupt_el = wp_insert_post( array( 'post_type' => 'wpcmcp_checkpoint', 'post_status' => 'private', 'post_title' => 'bad-el' ) );
	update_post_meta( $corrupt_el, '_wpcmcp_page_id', 12 );
	update_post_meta( $corrupt_el, '_wpcmcp_snapshot', '{"broken":true}' );
	$corrupt_el_desc = WPCMCP_Checkpoint_Info::describe( $corrupt_el );
	check( 'corrupt elementor checkpoint returns restorable false without exception', false === $corrupt_el_desc['restorable'], $corrupt_el_desc );

	/* ------------------------------------------------------------------
	 * 6. An ability without checkpoint_id, and one of another plugin: unchanged.
	 * ------------------------------------------------------------------ */
	$no_cp_ability = wp_get_ability( WPT_PREFIX . 'content-get' );
	$no_cp_schema  = $no_cp_ability ? $no_cp_ability->get_output_schema() : array();
	check( 'ability without checkpoint_id has no checkpoint property in schema', ! isset( $no_cp_schema['properties']['checkpoint'] ), $no_cp_schema );

	$other_called = false;
	wp_register_ability(
		'other-plugin/write-thing',
		array(
			'label'               => 'Other Write',
			'description'         => 'Belongs to another plugin.',
			'category'            => 'other',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array( 'checkpoint_id' => array( 'type' => 'integer' ) ),
				'required'             => array( 'checkpoint_id' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => static function () use ( &$other_called, $cp_el_list ) {
				$other_called = true;
				return array( 'checkpoint_id' => $cp_el_list );
			},
			'permission_callback' => static function () { return true; },
		)
	);
	$other_ab  = wp_get_ability( 'other-plugin/write-thing' );
	$other_out = $other_ab ? $other_ab->execute( array() ) : null;
	check( 'ability of another plugin is unchanged', $other_called && is_array( $other_out ) && ! array_key_exists( 'checkpoint', $other_out ) && ! isset( $other_ab->get_output_schema()['properties']['checkpoint'] ), $other_out );

	/* Wrapped ability has checkpoint optional (never in required). */
	$upd_schema = wp_get_ability( WPT_PREFIX . 'content-update' )->get_output_schema();
	check( 'wrapped ability adds checkpoint to properties but never to required', isset( $upd_schema['properties']['checkpoint'] ) && ( ! isset( $upd_schema['required'] ) || ! in_array( 'checkpoint', $upd_schema['required'], true ) ), $upd_schema );

	/* Write error carrying checkpoint_id in its data gets checkpoint added too. */
	wp_register_ability(
		WPT_PREFIX . 'v03-error-test',
		array(
			'label'               => 'Error Test',
			'description'         => 'Returns WP_Error with checkpoint_id.',
			'category'            => 'grenada-wp-control',
			'input_schema'        => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array( 'checkpoint_id' => array( 'type' => 'integer' ) ),
				'required'             => array( 'checkpoint_id' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => static function () use ( $cp_el_list ) {
				return new WP_Error( 'wpcmcp_write_failed', 'Failed', array( 'status' => 500, 'checkpoint_id' => $cp_el_list ) );
			},
			'permission_callback' => static function () { return true; },
		)
	);
	$err_res = call( 'v03-error-test', array() );
	$err_cp  = err( $err_res, 'checkpoint' );
	check( 'write error with checkpoint_id gets checkpoint added to error data', is_wp_error( $err_res ) && is_array( $err_cp ) && $cp_el_list === $err_cp['id'] && 'elementor' === $err_cp['resource_type'] && true === $err_cp['restorable'], $err_res );

	/* ------------------------------------------------------------------
	 * 7. Result with checkpoint_id 0 (dry run): no checkpoint key.
	 *    (Already checked above on both checkpoint-restore and elementor-update-widget.)
	 * ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------
	 * 8. The user may not edit the object: restore by ID is refused
	 *    before anything is read back to them.
	 * ------------------------------------------------------------------ */
	wps_reset();
	wps_post( 401, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Secret Title', 'post_content' => 'Secret Body' ) );
	$read401 = call( 'content-get', array( 'post_id' => 401 ) );
	$upd401  = call( 'content-update', array( 'post_id' => 401, 'title' => 'New Title', 'confirm' => true, 'expected_state_hash' => $read401['state_hash'] ) );
	$GLOBALS['wps']['denied'] = array( 'edit_post:401' );
	$denied_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd401['checkpoint_id'], 'dry_run' => true ) );
	$denied_json = json_encode( is_wp_error( $denied_dry ) ? array( $denied_dry->get_error_code(), $denied_dry->get_error_message(), $denied_dry->get_error_data() ) : $denied_dry );
	check( 'unauthorized restore by ID is refused before anything is read back', is_wp_error( $denied_dry ) && 'wpcmcp_forbidden' === code( $denied_dry ) && false === strpos( (string) $denied_json, 'Secret' ) && false === strpos( (string) $denied_json, '401' ) && false === strpos( (string) $denied_json, 'state_hash' ), $denied_dry );
	$GLOBALS['wps']['denied'] = array();

	/* ------------------------------------------------------------------
	 * 9. Restorer without public: no raw state in the answer.
	 *    And restorer WITH public: before/after go through public.
	 * ------------------------------------------------------------------ */
	wps_reset();
	$custom_store = array( 'secret_token' => 'TOP-SECRET-XYZ', 'label' => 'after' );
	$custom_cp    = WPCMCP_State_Checkpoint::create( 'custom-secret', '55', 'custom-write', array( 'secret_token' => 'TOP-SECRET-OLD', 'label' => 'before' ) );
	$custom_filter = static function ( $restorers ) use ( &$custom_store ) {
		$restorers['custom-secret'] = array(
			'read'    => static function ( $id ) use ( &$custom_store ) { return $custom_store; },
			'restore' => static function ( $id, $state ) use ( &$custom_store ) { $custom_store = $state; return true; },
			'same'    => static function ( $now, $state ) { return $now === $state; },
		);
		$restorers['custom-public'] = array(
			'read'    => static function ( $id ) use ( &$custom_store ) { return $custom_store; },
			'restore' => static function ( $id, $state ) use ( &$custom_store ) { $custom_store = $state; return true; },
			'same'    => static function ( $now, $state ) { return $now === $state; },
			'public'  => static function ( $state ) { return array( 'label' => $state['label'] ); },
		);
		return $restorers;
	};
	add_filter( 'wpcmcp_checkpoint_restorers', $custom_filter );

	$sec_dry  = call( 'checkpoint-restore', array( 'checkpoint_id' => $custom_cp, 'dry_run' => true ) );
	$sec_json = json_encode( $sec_dry );
	check( 'restorer without public returns only state_hash in before/after (dry run)', is_array( $sec_dry ) && array( 'state_hash' ) === array_keys( $sec_dry['before'] ) && array( 'state_hash' ) === array_keys( $sec_dry['after'] ) && false === strpos( (string) $sec_json, 'TOP-SECRET' ), $sec_dry );

	$sec_go      = call( 'checkpoint-restore', array( 'checkpoint_id' => $custom_cp, 'confirm' => true, 'expected_state_hash' => $sec_dry['state_hash'] ) );
	$sec_go_json = json_encode( $sec_go );
	check( 'restorer without public returns no raw state on confirm', is_array( $sec_go ) && true === $sec_go['applied'] && array( 'state_hash' ) === array_keys( $sec_go['before'] ) && array( 'state_hash' ) === array_keys( $sec_go['after'] ) && false === strpos( (string) $sec_go_json, 'TOP-SECRET' ), $sec_go );

	$custom_store = array( 'secret_token' => 'TOP-SECRET-XYZ', 'label' => 'after' );
	$pub_cp       = WPCMCP_State_Checkpoint::create( 'custom-public', '56', 'custom-write', array( 'secret_token' => 'TOP-SECRET-OLD', 'label' => 'before' ) );
	$pub_dry      = call( 'checkpoint-restore', array( 'checkpoint_id' => $pub_cp, 'dry_run' => true ) );
	$pub_go       = call( 'checkpoint-restore', array( 'checkpoint_id' => $pub_cp, 'confirm' => true, 'expected_state_hash' => $pub_dry['state_hash'] ) );
	check( 'restorer with public callback filters before and after', is_array( $pub_go ) && true === $pub_go['applied'] && array( 'label' => 'after' ) === $pub_go['before'] && array( 'label' => 'before' ) === $pub_go['after'] && false === strpos( (string) json_encode( $pub_go ), 'TOP-SECRET' ), $pub_go );
	remove_filter( 'wpcmcp_checkpoint_restorers', $custom_filter );

	/* ------------------------------------------------------------------
	 * 10. elementor_library checkpoint: restored.
	 * ------------------------------------------------------------------ */
	wps_reset();
	$tpl_before = array(
		array(
			'id'         => 'tpl-w1',
			'elType'     => 'widget',
			'widgetType' => 'heading',
			'settings'   => array( 'title' => 'قالب "ترويسة" \\ v1' ),
			'elements'   => array(),
		),
	);
	wps_post( 501, array( 'post_type' => 'elementor_library', 'post_status' => 'publish', 'post_title' => 'Header Template', 'post_modified_gmt' => '2026-01-01 12:00:00' ) );
	update_post_meta( 501, '_elementor_data', wp_slash( wp_json_encode( $tpl_before ) ) );
	$documents->items = array( 501 => new V03_Document( 501, $tpl_before ) );

	$tpl_upd = call(
		'elementor-update-widget',
		array(
			'page_id'               => 501,
			'widget_id'             => 'tpl-w1',
			'settings_patch'        => array( 'title' => 'Header v2' ),
			'expected_modified_gmt' => '2026-01-01 12:00:00',
			'confirm_live'          => true,
		)
	);
	check( 'elementor_library update produces restorable elementor checkpoint', is_array( $tpl_upd ) && isset( $tpl_upd['checkpoint'] ) && 'elementor' === $tpl_upd['checkpoint']['resource_type'] && '501' === $tpl_upd['checkpoint']['resource_id'] && true === $tpl_upd['checkpoint']['restorable'], $tpl_upd );

	$tpl_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $tpl_upd['checkpoint_id'], 'dry_run' => true ) );
	check( 'elementor_library checkpoint dry run succeeds', is_array( $tpl_dry ) && true === $tpl_dry['dry_run'] && 'elementor' === $tpl_dry['resource_type'] && '501' === $tpl_dry['resource_id'], $tpl_dry );

	$tpl_res = call( 'checkpoint-restore', array( 'checkpoint_id' => $tpl_upd['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $tpl_dry['state_hash'] ) );
	check( 'elementor_library checkpoint restores original elements', is_array( $tpl_res ) && true === $tpl_res['applied'] && 'قالب "ترويسة" \\ v1' === $documents->items[501]->elements[0]['settings']['title'], $tpl_res );

	/* Permission check on elementor_library restore by ID. */
	$GLOBALS['wps']['denied'] = array( 'edit_post:501' );
	$tpl_denied = call( 'checkpoint-restore', array( 'checkpoint_id' => $tpl_upd['checkpoint_id'], 'dry_run' => true ) );
	check( 'elementor_library restore by ID refuses when edit_post is denied', is_wp_error( $tpl_denied ) && 'wpcmcp_forbidden' === code( $tpl_denied ), $tpl_denied );
	$GLOBALS['wps']['denied'] = array();

	/* Incomplete restorer (missing same) is not restorable. */
	$incomplete_cp = WPCMCP_State_Checkpoint::create( 'incomplete-type', '77', 'custom-write', array( 'a' => 1 ) );
	$inc_filter    = static function ( $restorers ) {
		$restorers['incomplete-type'] = array(
			'read'    => static function ( $id ) { return array(); },
			'restore' => static function ( $id, $state ) { return true; },
		);
		return $restorers;
	};
	add_filter( 'wpcmcp_checkpoint_restorers', $inc_filter );
	$inc_desc = WPCMCP_Checkpoint_Info::describe( $incomplete_cp );
	check( 'incomplete restorer has restorable false', is_array( $inc_desc ) && 'incomplete-type' === $inc_desc['resource_type'] && false === $inc_desc['restorable'], $inc_desc );
	remove_filter( 'wpcmcp_checkpoint_restorers', $inc_filter );

	/* All 43 /mcp tools remain registered and never have checkpoint in required. */
	$legacy_names = WPCMCP_Abilities::tool_names();
	$legacy_ok    = 43 === count( $legacy_names );
	foreach ( $legacy_names as $lname ) {
		$ab = wp_has_ability( $lname ) ? wp_get_ability( $lname ) : null;
		if ( ! $ab ) {
			$legacy_ok = false;
			break;
		}
		$out_schema = $ab->get_output_schema();
		if ( isset( $out_schema['required'] ) && is_array( $out_schema['required'] ) && in_array( 'checkpoint', $out_schema['required'], true ) ) {
			$legacy_ok = false;
			break;
		}
	}
	check( 'all 43 /mcp tools keep their names and never add checkpoint to required', $legacy_ok );

	/* ------------------------------------------------------------------
	 * 11. Review: Elementor stores the kses-filtered tree and then runs hooks of other plugins.
	 *     A hook that throws must not leave a restored document without its stored markup.
	 * ------------------------------------------------------------------ */
	class V03_Filtering_Document extends V03_Document {
		public $throws = true;
		public $saves  = 0;
		public function get_elements_data() { return json_decode( (string) get_post_meta( $this->page_id, '_elementor_data', true ), true ); }
		public function save( $data ) {
			$this->saves++;
			update_post_meta( $this->page_id, '_elementor_data', wp_slash( str_replace( array( '<script>', '<\/script>' ), '', wp_json_encode( $data['elements'] ) ) ) );
			if ( $this->throws ) {
				throw new RuntimeException( 'hook of another plugin' );
			}
			return true;
		}
	}
	$tree = static function ( $html ) { return array( array( 'id' => 'h1', 'elType' => 'widget', 'widgetType' => 'html', 'settings' => array( 'html' => $html ), 'elements' => array() ) ); };
	$old  = $tree( '<script>old("قديم \\ 1")</script>' );
	$new  = $tree( '<script>new()</script>' );
	$put  = static function ( $id, $elements ) { update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) ); };

	wps_reset();
	wps_post( 601, array( 'post_type' => 'elementor_library', 'post_status' => 'draft', 'post_title' => 'Html', 'post_modified_gmt' => '2026-01-01 12:00:00' ) );
	$put( 601, $new );
	$documents->items = array( 601 => new V03_Filtering_Document( 601, $new ) );
	$html_cp  = WPCMCP_Elementor_Checkpoint::create( get_post( 601 ), $old, 'elementor-update-widget' );
	$html_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $html_cp, 'dry_run' => true ) );
	$html_go  = call( 'checkpoint-restore', array( 'checkpoint_id' => $html_cp, 'confirm' => true, 'expected_state_hash' => $html_dry['state_hash'] ) );
	check( 'elementor restore keeps the exact tree when a save hook throws', is_array( $html_go ) && true === $html_go['applied'] && $documents->items[601]->saves > 0 && $old === $documents->items[601]->get_elements_data(), array( $html_go, $documents->items[601]->get_elements_data() ) );

	wps_reset();
	wps_post( 602, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Old title', 'post_content' => 'Old body' ) );
	$put( 602, $old );
	$documents->items = array( 602 => new V03_Filtering_Document( 602, $old ) );
	$restorers  = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
	$content_cp = WPCMCP_State_Checkpoint::create( 'content', '602', 'content-update', call_user_func( $restorers['content']['read'], 602 ) );
	$put( 602, $new );
	$c_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $content_cp, 'dry_run' => true ) );
	$c_go  = call( 'checkpoint-restore', array( 'checkpoint_id' => $content_cp, 'confirm' => true, 'expected_state_hash' => $c_dry['state_hash'] ) );
	check( 'content restore keeps the exact Elementor tree when a save hook throws', is_array( $c_go ) && true === $c_go['applied'] && $old === $documents->items[602]->get_elements_data(), array( $c_go, $documents->items[602]->get_elements_data() ) );

	/* ------------------------------------------------------------------
	 * 12. Review: the write is already done when its checkpoint is described. A broken restorer
	 *     of another module must not turn it into an exception.
	 * ------------------------------------------------------------------ */
	wps_post( 603, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Before' ) );
	$throwing = static function () { throw new RuntimeException( 'broken restorer' ); };
	add_filter( 'wpcmcp_checkpoint_restorers', $throwing, 99 );
	$read603 = call( 'content-get', array( 'post_id' => 603 ) );
	try {
		$safe = call( 'content-update', array( 'post_id' => 603, 'title' => 'Written', 'confirm' => true, 'expected_state_hash' => $read603['state_hash'] ) );
	} catch ( Throwable $error ) {
		$safe = $error->getMessage();
	}
	remove_filter( 'wpcmcp_checkpoint_restorers', $throwing, 99 );
	check( 'a restorer filter that throws gives restorable false, not an exception after the write', is_array( $safe ) && true === $safe['applied'] && 'Written' === get_post( 603 )->post_title && 'content' === $safe['checkpoint']['resource_type'] && false === $safe['checkpoint']['restorable'], $safe );

	finish();
}
