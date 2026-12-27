<?php
/** EL2: bridged Elementor V4 writes with checkpoints that can be restored. The native abilities are stubs. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $widgets_manager;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static function create( $post_id ) { return new self(); }
		public function update() {}
		public function delete() {}
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	function update_metadata( $type, $id, $key, $value ) { return update_post_meta( $id, $key, $value ); }
	function wp_get_post_revisions( $id, $args = array() ) { return array(); }
	function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => array( 'administrator' ) ); }

	class EL2_Document {
		public $id;
		public function __construct( $id ) { $this->id = $id; }
		public function is_built_with_elementor() { return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true ); }
		public function is_editable_by_current_user() { return current_user_can( 'edit_post', $this->id ); }
		public function get_newer_autosave() { return false; }
		public function get_elements_data() { return el2_tree( $this->id ); }
		public function save( $data ) {
			el2_put( $this->id, $data['elements'] );
			return true;
		}
	}
	class EL2_Documents {
		public function get( $id ) { return new EL2_Document( $id ); }
	}

	const EL2_SECRET = 'SECRET-SETTING عنوان "x" \\y';

	function el2_widget( $id, $type, $settings = array() ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array() ); }
	function el2_box( $id, $elements = array(), $type = 'e-div-block' ) { return array( 'id' => $id, 'elType' => $type, 'settings' => array(), 'elements' => $elements ); }
	function el2_start() {
		return array(
			el2_box( 'box', array( el2_widget( 'head', 'e-heading', array( 'title' => EL2_SECRET ) ), el2_widget( 'text', 'e-paragraph', array( 'paragraph' => 'مرحبا' ) ) ) ),
			el2_box( 'old', array( el2_widget( 'raw', 'html', array( 'html' => '<script>a()</script>' ) ) ), 'container' ),
		);
	}
	function el2_tree( $id ) {
		$data = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
		return is_array( $data ) ? $data : array();
	}
	function el2_put( $id, $tree ) {
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
		wp_update_post( array( 'ID' => $id ) );
	}
	function el2_setup( $status = 'draft', $type = 'page' ) {
		wps_reset();
		$GLOBALS['el2_ran']  = array();
		$GLOBALS['el2_mode'] = 'ok';
		\Elementor\Plugin::$instance            = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new EL2_Documents();
		$GLOBALS['shortcode_tags'] = array( 'gallery' => 'x', 'contact-form-7' => 'x' );
		foreach ( array( 5, 6 ) as $id ) {
			wps_post( $id, array( 'post_type' => $type, 'post_status' => $status, 'post_title' => 'صفحة "A" \\ B', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
			update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( el2_start() ) ) );
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		}
		update_option( 'wpcmcp_external_profiles', array( 'elementor' ) );
	}

	/* Stand-ins for the two native writes, with the response shapes of Elementor 4.4.4. */
	function el2_build( $input ) {
		$GLOBALS['el2_ran'][] = 'build';
		$tree   = el2_tree( $input['post_id'] );
		$tree[] = el2_box( 'new' . count( $tree ), array( el2_widget( 'n' . count( $tree ), 'e-heading', array( 'title' => 'جديد' ) ) ) );
		if ( 'filter' === $GLOBALS['el2_mode'] ) { $tree[1]['elements'][0]['settings']['html'] = 'a()'; } // What the save filter does without unfiltered_html.
		el2_put( $input['post_id'], $tree );
		if ( 'throw' === $GLOBALS['el2_mode'] ) { throw new RuntimeException( 'secret detail' ); }
		return array( 'success' => true, 'post_id' => $input['post_id'], 'root_element_ids' => array( 'new2' ) );
	}
	function el2_manage( $input ) {
		$GLOBALS['el2_ran'][] = 'manage';
		$tree = el2_tree( $input['post_id'] );
		$rows = array();
		$bad  = 0;
		foreach ( $input['operations'] as $i => $op ) {
			if ( 'missing' === $op['element_id'] ) {
				$bad++;
				$rows[] = array( 'index' => $i, 'action' => $op['action'], 'status' => 'error', 'code' => 'elementor_not_found', 'message' => 'Element not found.' );
				continue;
			}
			if ( 'update' === $op['action'] ) { $tree[0]['elements'][0]['settings']['title'] = 'Changed ' . count( $GLOBALS['el2_ran'] ); }
			if ( 'delete' === $op['action'] ) { array_pop( $tree[0]['elements'] ); }
			$rows[] = array( 'index' => $i, 'action' => $op['action'], 'status' => 'ok', 'element_id' => $op['element_id'] );
		}
		if ( 'moved' === $GLOBALS['el2_mode'] ) { $tree = array( el2_box( 'box', array( el2_start()[0]['elements'][0] ) ) ); } // "text" went into "old", then "old" was deleted.
		el2_put( $input['post_id'], $tree );
		$response = array( 'status' => $bad ? ( $bad < count( $rows ) ? 'partial_error' : 'error' ) : 'ok', 'results' => $rows, 'post_id' => $input['post_id'] );
		if ( 'save_error' === $GLOBALS['el2_mode'] ) { $response['status'] = 'error'; $response['save_error'] = 'no'; }
		return $response;
	}

	load_foundation();
	foreach ( array( 'page-support', 'elementor-checkpoint', 'elementor-support', 'elementor-write-abilities', 'content-checkpoint' ) as $f ) {
		need( "includes/class-wpcmcp-$f.php" );
	}
	foreach ( array( 'checkpoint-info', 'rollback', 'elementor-document', 'external-bridge', 'guardrails', 'meta-tools' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	$GLOBALS['el2_profiles'] = array();
	add_filter( 'wpcmcp_meta_resolve_tool', static function ( $resolved, $name ) {
		return null === $resolved && isset( $GLOBALS['el2_profiles'][ $name ] ) && wp_has_ability( $name ) ? array( 'ability' => wp_get_ability( $name ), 'profile' => $GLOBALS['el2_profiles'][ $name ] ) : $resolved;
	}, 20, 2 );

	function el2_fake( $name, $callback, $properties ) {
		return array( $name, array(
			'label' => $name, 'description' => 'x', 'category' => 'x', 'output_schema' => array( 'type' => 'object' ),
			'input_schema' => array( 'type' => 'object', 'properties' => $properties, 'additionalProperties' => false ),
			'execute_callback' => $callback, 'permission_callback' => static function () { return true; },
		) );
	}
	$int = array( 'type' => 'integer' );
	$obj = array( 'type' => 'object' );
	$str = array( 'type' => 'string' );
	$fakes = array(
		el2_fake( 'elementor/build-composition', 'el2_build', array( 'post_id' => $int, 'xml_structure' => $str, 'element_config' => $obj, 'editor_settings' => $obj, 'style' => $obj, 'classes' => $obj, 'interactions' => $obj, 'parent_id' => $str, 'mode' => $str, 'dry_run' => array( 'type' => 'boolean' ) ) ),
		el2_fake( 'elementor/manage-elements', 'el2_manage', array( 'post_id' => $int, 'operations' => array( 'type' => 'array' ) ) ),
		el2_fake( 'elementor/list-widget-schemas', static function () { return array( 'widgets' => array() ); }, array() ),
		el2_fake( 'elementor/get-widget-schemas', static function () { return array( 'schemas' => array() ); }, array( 'widget_type' => $str ) ),
		el2_fake( 'vendor/plain', static function () { $GLOBALS['el2_ran'][] = 'plain'; $GLOBALS['el2_value'] = 'after'; return array( 'done' => true ); }, array() ),
	);
	// wps_reset() empties the ability list, so they are registered after every setup.
	function el2_reset( $status = 'draft', $type = 'page' ) {
		el2_setup( $status, $type );
		foreach ( $GLOBALS['el2_fakes'] as $fake ) { wp_register_ability( $fake[0], $fake[1] ); }
		WPCMCP_Module_Registry::register_abilities();
	}
	$GLOBALS['el2_fakes'] = $fakes;

	$one = static function ( $name, $arguments ) {
		$r = call( 'tools-execute', array( 'calls' => array( array( 'name' => $name, 'arguments' => $arguments, 'confirm' => true ) ) ) );
		return is_wp_error( $r ) ? array( 'status' => 'error', 'error' => array( 'code' => $r->get_error_code() ) ) : $r['results'][0];
	};
	$error_of = static function ( $r ) { return isset( $r['error']['code'] ) ? $r['error']['code'] : ''; };
	$xml      = '<e-div-block configuration-id="a"><e-heading configuration-id="b"></e-heading></e-div-block>';
	$build    = static function ( $extra = array(), $post_id = 5 ) use ( $one, $xml ) {
		return $one( 'elementor/build-composition', $extra + array( 'post_id' => $post_id, 'xml_structure' => $xml ) );
	};
	$op     = static function ( $action, $id, $extra = array() ) { return array( 'action' => $action, 'element_id' => $id ) + $extra; };
	$manage = static function ( $operations, $post_id = 5 ) use ( $one ) { return $one( 'elementor/manage-elements', array( 'post_id' => $post_id, 'operations' => $operations ) ); };
	$checkpoints = static function () { return count( array_filter( $GLOBALS['wps']['posts'], static function ( $p ) { return 'wpcmcp_state_cp' === $p->post_type; } ) ); };
	$statuses    = static function ( $name ) { return array_column( array_values( array_filter( audits(), static function ( $a ) use ( $name ) { return $name === $a['ability_name']; } ) ), 'status' ); };

	// The profile.
	el2_reset();
	$profile = include WPT_PLUGIN . '/modules/external-bridge/profiles/elementor.php';
	check( 'the profile holds exactly the five names', array( 'elementor/build-composition', 'elementor/get-widget-schemas', 'elementor/list-widget-schemas', 'elementor/manage-elements', 'elementor/manage-site-parts' ) === array_values( array_intersect( array( 'elementor/build-composition', 'elementor/get-widget-schemas', 'elementor/list-widget-schemas', 'elementor/manage-elements', 'elementor/manage-site-parts' ), array_keys( $profile ) ) ) && 5 === count( $profile ), array_keys( $profile ) );
	foreach ( array( 'elementor/list-widget-schemas' => array(), 'elementor/get-widget-schemas' => array( 'widget_type' => 'e-heading' ) ) as $name => $args ) {
		$r = call( 'tools-execute', array( 'calls' => array( array( 'name' => $name, 'arguments' => $args ) ) ) );
		check( "$name is a read that runs without confirm", 'ok' === $r['results'][0]['status'], $r );
	}
	$targets = WPCMCP_Guardrails::targets();
	foreach ( array( 'elementor/build-composition', 'elementor/manage-elements' ) as $name ) {
		check( "$name has a guardrail target for the post", isset( $targets[ $name ] ) && array( 'posts' => array( 5 ) ) === $targets[ $name ]( array( 'post_id' => 5 ) ) && null === $targets[ $name ]( array() ), isset( $targets[ $name ] ) );
	}

	// A write with a resource: checkpoint under elementor_document, restored by ID.
	foreach ( array( 'build', 'manage' ) as $kind ) {
		el2_reset();
		$before = el2_tree( 5 );
		$r      = 'build' === $kind ? $build() : $manage( array( $op( 'update', 'head', array( 'settings' => array( 'title' => 'نص "q" \\ <strong>b</strong>' ) ) ) ) );
		check( "$kind: the write succeeds", 'ok' === $r['status'] && true === ( $r['data']['reversible'] ?? null ) && el2_tree( 5 ) !== $before, $r );
		$cp = $r['data']['checkpoint_id'] ?? 0;
		check( "$kind: checkpoint under elementor_document", is_array( WPCMCP_State_Checkpoint::load( $cp, 'elementor_document', '5' ) ) );
		check( "$kind: before and after contain no settings", isset( $r['data']['before']['state_hash'], $r['data']['after']['element_count'] ) && ! isset( $r['data']['before']['elements'] ) && false === strpos( json_encode( array( $r['data']['before'], $r['data']['after'] ) ), 'SECRET' ) && false === strpos( json_encode( $r ), 'SECRET' ), $r );
		$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
		check( "$kind: restore dry run works by ID", ! is_wp_error( $dry ) && 'elementor_document' === ( $dry['resource_type'] ?? '' ), $dry );
		$done = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => is_wp_error( $dry ) ? '' : $dry['state_hash'] ) );
		check( "$kind: restore puts the tree back", ! is_wp_error( $done ) && el2_tree( 5 ) === $before, $done );
	}

	// A widget with a reviewed key list is writable only where that list is enforced, which the native writes do not do.
	el2_reset();
	\Elementor\Plugin::$instance->widgets_manager = new class() {
		public function get_widget_types( $name = null ) {
			return 'nav-menu' === $name ? new class() { public function get_controls() { return array( 'menu' => array( 'type' => 'select' ) ); } } : null;
		}
	};
	$tree   = el2_tree( 5 );
	$tree[] = el2_box( 'navbox', array( el2_widget( 'nav', 'nav-menu', array( 'menu' => 'main' ) ) ), 'container' );
	el2_put( 5, $tree );
	check( 'nav-menu is writable for our own writers', true === WPCMCP_Elementor_Policy::widget_allowed( 'nav-menu' ) );
	foreach ( array(
		'update'    => $manage( array( $op( 'update', 'nav', array( 'settings' => array( 'unreviewed' => 'x' ) ) ) ) ),
		'duplicate' => $manage( array( $op( 'duplicate', 'navbox' ) ) ),
		'build'     => $build( array( 'xml_structure' => '<nav-menu configuration-id="a"></nav-menu>' ) ),
	) as $kind => $r ) {
		check( "nav-menu $kind is refused through the bridge", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'] && $tree === el2_tree( 5 ), $r );
	}

	// Pruning is per page.
	el2_reset();
	$other = $manage( array( $op( 'update', 'head', array( 'settings' => array( 'title' => 'b' ) ) ) ), 6 );
	for ( $i = 0; $i < 11; $i++ ) {
		$manage( array( $op( 'update', 'head', array( 'settings' => array( 'title' => "a$i" ) ) ) ), 5 );
	}
	check( '11 writes on page A leave the checkpoint of page B', is_array( WPCMCP_State_Checkpoint::load( $other['data']['checkpoint_id'] ?? 0, 'elementor_document', '6' ) ) && 11 === $checkpoints(), $checkpoints() );

	// An entry without resource behaves as before.
	el2_reset();
	$GLOBALS['el2_value']    = 'before';
	$GLOBALS['el2_profiles'] = array( 'vendor/plain' => array( 'mode' => 'write', 'state' => static function () { return array( 'value' => $GLOBALS['el2_value'] ); }, 'restore' => static function ( $b ) { $GLOBALS['el2_value'] = $b['value']; return true; } ) );
	$r = $one( 'vendor/plain', array() );
	check( 'no resource: same answer keys', array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after', 'result', 'reversible' ) === array_keys( $r['data'] ?? array() ), $r );
	check( 'no resource: full state and external checkpoint', array( 'value' => 'before' ) === ( $r['data']['before'] ?? null ) && is_array( WPCMCP_State_Checkpoint::load( $r['data']['checkpoint_id'] ?? 0, 'external', 'vendor/plain' ) ), $r );

	// An invalid resource refuses the write.
	$plain = $GLOBALS['el2_profiles']['vendor/plain'];
	$bad   = array(
		'WP_Error'          => new WP_Error( 'vendor_no', 'no' ),
		'null'              => null,
		'no id'             => array( 'type' => 'elementor_document' ),
		'empty id'          => array( 'type' => 'elementor_document', 'id' => '' ),
		'array id'          => array( 'type' => 'elementor_document', 'id' => array( 5 ) ),
		'no restorer'       => array( 'type' => 'nothing', 'id' => '5' ),
		'no public view'    => array( 'type' => 'page', 'id' => '5' ),
		'unclean type name' => array( 'type' => 'Elementor_Document!', 'id' => '5' ),
	);
	foreach ( $bad as $label => $value ) {
		el2_reset();
		$GLOBALS['el2_profiles'] = array( 'vendor/plain' => $plain + array( 'resource' => static function () use ( $value ) { return $value; } ) );
		$r = $one( 'vendor/plain', array() );
		check( "resource $label refuses the write", 'error' === $r['status'] && array() === $GLOBALS['el2_ran'] && 0 === $checkpoints(), $r );
	}
	el2_reset();
	$GLOBALS['el2_profiles'] = array( 'vendor/plain' => $plain + array( 'resource' => static function () { throw new RuntimeException( 'secret detail' ); } ) );
	$r = $one( 'vendor/plain', array() );
	check( 'a throwing resource refuses the write', 'error' === $r['status'] && array() === $GLOBALS['el2_ran'] && false === strpos( json_encode( $r ), 'secret detail' ), $r );
	foreach ( array( 'resource' => 'not_a_function_x', 'targets' => 'not_a_function_x', 'verify' => 'not_a_function_x' ) as $key => $value ) {
		check( "an uncallable $key hides the ability", false === ( new ReflectionMethod( 'WPCMCP_External_Bridge', 'valid_profile' ) )->getClosure()( array( $key => $value ) + $plain ) );
	}
	check( 'resource without state and restore hides the ability', false === ( new ReflectionMethod( 'WPCMCP_External_Bridge', 'valid_profile' ) )->getClosure()( array( 'mode' => 'write', 'resource' => 'strlen' ) ) );
	$GLOBALS['el2_profiles'] = array();

	// Published and other refused documents: the native ability never runs.
	foreach ( array( array( 'publish', 'page' ), array( 'private', 'page' ), array( 'pending', 'page' ), array( 'draft', 'post' ) ) as $case ) {
		el2_reset( $case[0], $case[1] );
		foreach ( array( $build(), $manage( array( $op( 'delete', 'text' ) ) ) ) as $r ) {
			check( "{$case[0]} {$case[1]}: refused before the native ability", 'error' === $r['status'] && array() === $GLOBALS['el2_ran'] && 0 === $checkpoints() && '' !== ( $r['error']['message'] ?? '' ), $r );
		}
	}
	el2_reset( 'draft', 'elementor_library' );
	check( 'a draft template is accepted', 'ok' === $build()['status'] );
	el2_reset();
	$r = $build( array( 'dry_run' => true ) );
	check( 'the native dry_run is refused: it would report a write that did not happen', 'error' === $r['status'] && array() === $GLOBALS['el2_ran'] && 0 === $checkpoints(), $r );

	// One of three operations fails.
	el2_reset();
	$before = el2_tree( 5 );
	$r      = $manage( array( $op( 'update', 'head', array( 'settings' => array( 'title' => 'x' ) ) ), $op( 'delete', 'missing' ), $op( 'delete', 'text' ) ) );
	check( 'partial failure fails the write and rolls back', 'wpcmcp_write_failed' === $error_of( $r ) && true === ( $r['error']['data']['rolled_back'] ?? null ), $r );
	check( 'partial failure restores everything', el2_tree( 5 ) === $before );
	check( 'partial failure names the failed operation', array( array( 'index' => 1, 'code' => 'elementor_not_found' ) ) === ( $r['error']['data']['operation_errors'] ?? null ), $r );
	check( 'partial failure is audited', array( 'started', 'rolled_back' ) === $statuses( 'elementor/manage-elements' ), $statuses( 'elementor/manage-elements' ) );
	el2_reset();
	$GLOBALS['el2_mode'] = 'save_error';
	$r = $manage( array( $op( 'delete', 'text' ) ) );
	check( 'a save error fails the write', true === ( $r['error']['data']['rolled_back'] ?? null ) && el2_tree( 5 ) === el2_start(), $r );

	// Something that was not asked for changed.
	el2_reset();
	$GLOBALS['el2_mode'] = 'filter';
	$r = $build();
	check( 'a changed untouched element fails the write and is put back', 'wpcmcp_write_failed' === $error_of( $r ) && true === ( $r['error']['data']['rolled_back'] ?? null ) && el2_tree( 5 ) === el2_start(), $r );

	// The native ability throws.
	el2_reset();
	$GLOBALS['el2_mode'] = 'throw';
	$r = $build();
	check( 'a thrown native ability is restored', 'wpcmcp_write_failed' === $error_of( $r ) && true === ( $r['error']['data']['rolled_back'] ?? null ) && el2_tree( 5 ) === el2_start() && false === strpos( json_encode( $r ), 'secret detail' ), $r );
	check( 'a thrown native ability is audited', array( 'started', 'rolled_back' ) === $statuses( 'elementor/build-composition' ), $statuses( 'elementor/build-composition' ) );

	// Custom HTML, shortcode, script and form elements in build-composition.
	$wrap = static function ( $inner ) { return '<e-div-block configuration-id="a">' . $inner . '</e-div-block>'; };
	$refused_xml = array(
		'html widget'         => $wrap( '<html configuration-id="b"></html>' ),
		'html odd case'       => $wrap( '<HtMl configuration-id="b"/>' ),
		'shortcode'           => $wrap( '<ShortCode configuration-id="b"/>' ),
		'form'                => '<form configuration-id="b"/>',
		'atomic form'         => '<e-form configuration-id="b"/>',
		'atomic form odd'     => '<E-Form-Input configuration-id="b"/>',
		'script tag'          => $wrap( '<script/>' ),
		'component'           => '<e-component configuration-id="b"/>',
		'wp widget'           => '<wp-widget-custom_html configuration-id="b"/>',
		'template'            => '<template configuration-id="b"/>',
		'markup in an id'     => '<e-heading configuration-id="&lt;img src=x onerror=a()&gt;"/>',
		'shortcode in an id'  => "<e-heading configuration-id='[gallery]'/>",
		'comment'             => $wrap( '<!-- x -->' ),
		'cdata'               => $wrap( '<![CDATA[<html/>]]>' ),
	);
	foreach ( $refused_xml as $label => $structure ) {
		el2_reset();
		$r = $build( array( 'xml_structure' => $structure ) );
		check( "XML refused: $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
	}
	$refused_values = array(
		'script'        => '<ScRiPt>x()</script>',
		'iframe'        => '<iframe src="https://example.test">',
		'form markup'   => '<form action="/x"><input></form>',
		'event handler' => '<span onmouseover="x()">a</span>',
		'quoted handler' => '<span title="a>b"onclick="x()">a</span>',
		'handler after a quoted <' => '<a title="<" onclick="x()">a</a>',
		'handler glued to a quoted <' => "<b title='<'onmouseover=x()>a</b>",
		'handler on a later line' => "<b title='<'\n\nonclick\n=x()>a</b>",
		'js link'       => '<a href="JavaScript:x()">a</a>',
		'style close'   => 'color:red;} </style><script>x()</script>',
		'shortcode'     => 'انظر [gallery ids="1"]',
		'form code'     => '[contact-form-7 id="2"]',
	);
	foreach ( $refused_values as $label => $value ) {
		foreach ( array( 'element_config', 'style' ) as $field ) {
			el2_reset();
			$r = $build( array( $field => array( 'b' => array( 'title' => $value ) ) ) );
			check( "value refused in $field: $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
		}
		el2_reset();
		$r = $manage( array( $op( 'update', 'head', array( 'settings' => array( 'title' => $value ) ) ) ) );
		check( "value refused in an operation: $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
	}
	foreach ( array( '__dynamic__' => array( '__dynamic__' => array( 'title' => 'x' ) ), 'dynamic value' => array( 'title' => array( '$$type' => 'dynamic', 'value' => array() ) ), 'attributes' => array( 'attributes' => array( 'onclick' => 'x' ) ) ) as $label => $value ) {
		el2_reset();
		$r = $build( array( 'element_config' => array( 'b' => $value ) ) );
		check( "refused setting: $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
	}
	el2_reset();
	$r = $build( array( 'element_config' => array( 'b' => array( 'title' => 'مرحبا "q" \\ [1] <strong>a</strong> <a href="https://example.test/?online=1">b</a>' ) ) ) );
	check( 'ordinary text with inline markup is accepted', 'ok' === $r['status'], $r );
	foreach ( array( 'update raw' => $op( 'update', 'raw', array( 'settings' => array( 'html' => 'plain' ) ) ), 'duplicate raw' => $op( 'duplicate', 'raw' ), 'duplicate its parent' => $op( 'duplicate', 'old' ) ) as $label => $operation ) {
		el2_reset();
		$r = $manage( array( $operation ) );
		check( "an existing HTML element cannot be written: $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
	}

	// Operations apply in order to one tree, so a move decides what a later operation copies or removes.
	$to = static function ( $id, $parent ) use ( $op ) { return $op( 'move', $id, array( 'new_parent_id' => $parent ) ); };
	foreach ( array(
		'the element'          => array( $to( 'raw', 'box' ), $op( 'duplicate', 'box' ) ),
		'its parent'           => array( $to( 'old', 'box' ), $op( 'duplicate', 'box' ) ),
		'through another move' => array( $to( 'old', 'text' ), $to( 'text', 'document' ), $op( 'duplicate', 'text' ) ),
	) as $label => $operations ) {
		el2_reset();
		$r = $manage( $operations );
		check( "an HTML element cannot be copied after a move of $label", 'wpcmcp_elementor_input_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
	}
	el2_reset();
	$r = $manage( array( $to( 'raw', 'document' ), $op( 'delete', 'raw' ) ) );
	check( 'moving and deleting an HTML element is not refused by the check', array( 'manage' ) === $GLOBALS['el2_ran'], $r );
	el2_reset();
	$r = $manage( array( $to( 'box', 'text' ), $to( 'text', 'box' ), $op( 'duplicate', 'box' ) ) );
	check( 'a move into itself does not hang the check', array( 'manage' ) === $GLOBALS['el2_ran'], $r );
	el2_reset();
	$GLOBALS['el2_mode'] = 'moved';
	$r = $manage( array( $to( 'text', 'old' ), $op( 'delete', 'old' ) ) );
	check( 'an element moved into a deleted one was asked for', 'ok' === $r['status'] && 1 === count( el2_tree( 5 ) ), $r );
	el2_reset();
	$GLOBALS['el2_mode'] = 'moved';
	$r = $manage( array( $op( 'delete', 'old' ) ) );
	check( 'without the move the lost element fails the write', true === ( $r['error']['data']['rolled_back'] ?? null ) && el2_tree( 5 ) === el2_start(), $r );

	// The kit holds the global styles of the whole site.
	foreach ( array( 'option', 'meta' ) as $by ) {
		el2_reset( 'draft', 'elementor_library' );
		'option' === $by ? update_option( 'elementor_active_kit', '5' ) : update_post_meta( 5, '_elementor_template_type', 'kit' );
		foreach ( array( $build(), $manage( array( $op( 'delete', 'text' ) ) ) ) as $r ) {
			check( "the kit is refused by $by", 'wpcmcp_elementor_kit_refused' === $error_of( $r ) && array() === $GLOBALS['el2_ran'], $r );
		}
	}

	// A guardrail on the page.
	el2_reset();
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => 'post', 'value' => 5, 'note' => 'keep' ) ) ) );
	foreach ( array( $build(), $manage( array( $op( 'delete', 'text' ) ) ) ) as $r ) {
		check( 'a guardrail on the page refuses', 'wpcmcp_guardrail_blocked' === $error_of( $r ) && array() === $GLOBALS['el2_ran'] && 0 === $checkpoints(), $r );
	}
	check( 'the other page is not guarded', 'ok' === $build( array(), 6 )['status'] );

	finish();
}
