<?php
/** E02 offline comparison; this exercises project code with WordPress and Elementor stubs only. */
namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
	}
}
namespace Elementor\Core\Files\CSS {
	class Post {
		public static $updates = 0;
		public static function create( $id ) { return new self(); }
		public function update() { self::$updates++; }
		public function delete() {}
	}
}
namespace {
	require_once dirname( __DIR__, 3 ) . '/tests/lib/harness.php';
	define( 'ELEMENTOR_VERSION', '4.4.4' );

	foreach ( array( 'audit', 'elementor-checkpoint', 'page-support', 'elementor-support', 'elementor-read-abilities', 'elementor-write-abilities' ) as $file ) {
		need( 'includes/class-wpcmcp-' . $file . '.php' );
	}

	class E02_Document {
		public $elements = array();
		public $saves = 0;
		public $staged = false;
		public function get_elements_data() { return $this->elements; }
		public function is_built_with_elementor() { return true; }
		public function is_editable_by_current_user() { return true; }
		public function get_newer_autosave() { return $this->staged; }
		public function save( $data ) { $this->saves++; $this->elements = $data['elements']; return true; }
	}
	class E02_Documents {
		public $document;
		public function get( $id ) { return $this->document; }
	}

	function wp_get_post_revisions( $post_id, $args = array() ) { return array(); }
	function e02_manage_elements_stub( $nodes, $element_id, $settings ) {
		foreach ( $nodes as &$node ) {
			if ( ! is_array( $node ) ) { continue; }
			if ( isset( $node['id'] ) && $element_id === (string) $node['id'] ) {
				$node['settings'] = array_replace( isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array(), $settings );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$node['elements'] = e02_manage_elements_stub( $node['elements'], $element_id, $settings );
			}
		}
		unset( $node );
		return $nodes;
	}
	function e02_type_tags( $value, &$tags ) {
		if ( ! is_array( $value ) ) { return; }
		if ( isset( $value['$$type'] ) && is_string( $value['$$type'] ) ) { $tags[] = $value['$$type']; }
		foreach ( $value as $child ) { if ( is_array( $child ) ) { e02_type_tags( $child, $tags ); } }
	}

	$document = new E02_Document();
	$documents = new E02_Documents();
	$documents->document = $document;
	\Elementor\Plugin::$instance = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->documents = $documents;

	$initial = array(
		array(
			'id' => 'container-main', 'elType' => 'container',
			'settings' => array( 'gap' => '20', 'container_width' => 'boxed' ),
			'elements' => array(
				array(
					'id' => 'widget-v3', 'elType' => 'widget', 'widgetType' => 'heading',
					'settings' => array(
						'title' => 'Before', 'size' => 'large', 'align' => 'center',
						'__globals__' => array( 'title_color' => 'globals/colors?id=primary' ),
					),
					'elements' => array(),
				),
				array( 'id' => 'widget-sibling', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => array( 'text' => 'Keep me' ), 'elements' => array() ),
			),
		),
	);
	wps_post( 5, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Offline comparison', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	$expected_v3 = $initial;
	$expected_v3[0]['elements'][0]['settings']['title'] = 'After';
	$document->elements = $initial;
	$input = array(
		'page_id' => 5,
		'widget_id' => 'widget-v3',
		'settings_patch' => array( 'title' => 'After' ),
		'expected_modified_gmt' => '2026-01-01 00:00:00',
	);
	$ours_result = WPCMCP_Elementor_Write_Abilities::update_widget( $input );
	$ours_saved = $document->elements;
	$manage_elements_saved = e02_manage_elements_stub( $initial, 'widget-v3', array( 'title' => 'After' ) );
	check( 'same V3 widget saved data matches the documented manage-elements stub', ! is_wp_error( $ours_result ) && $expected_v3 === $ours_saved && $ours_saved === $manage_elements_saved, array( 'ours' => $ours_saved, 'manage_elements_stub' => $manage_elements_saved ) );
	check( 'V3 fixture keeps sibling, container, and global-reference values', $expected_v3 === $ours_saved, $ours_saved );

	wps_post( 8, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Published offline comparison', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	$document->elements = $initial;
	$published_input = array(
		'page_id' => 8,
		'widget_id' => 'widget-v3',
		'settings_patch' => array( 'title' => 'Published after' ),
		'expected_modified_gmt' => '2026-01-01 00:00:00',
	);
	$published_no_confirm = WPCMCP_Elementor_Write_Abilities::update_widget( $published_input );
	$published_saves_before = $document->saves;
	$published_input['confirm_live'] = true;
	$published_result = WPCMCP_Elementor_Write_Abilities::update_widget( $published_input );
	$published_saved = $document->elements;
	$expected_published = $initial;
	$expected_published[0]['elements'][0]['settings']['title'] = 'Published after';
	check( 'published fixture requires confirm_live and saves with confirmation', 'wpcmcp_elementor_live_confirmation_required' === code( $published_no_confirm ) && ! is_wp_error( $published_result ) && $expected_published === $published_saved && $published_saves_before + 1 === $document->saves, array( 'without_confirm' => code( $published_no_confirm ), 'with_confirm' => code( $published_result ) ) );

	$atomic = array(
		array(
			'id' => 'atomic-heading', 'elType' => 'e-heading',
			'settings' => array(
				'content' => array( '$$type' => 'string', 'value' => 'Atomic before', 'details' => array( '$$type' => 'object', 'text' => array( '$$type' => 'string', 'value' => 'Nested original' ) ) ),
			'style_data' => array( '$$type' => 'object', 'props' => array( 'font-size' => array( '$$type' => 'size', 'value' => array( '$$type' => 'unit', 'value' => 16, 'unit' => 'px' ) ) ) ),
				'global_data' => array( '$$type' => 'object', 'classes' => array( '$$type' => 'array', 'value' => array( 'hero-title' ) ), 'variable' => array( '$$type' => 'variable', 'value' => 'brand-primary' ) ),
			),
			'elements' => array(),
		),
	);
	$document->elements = $atomic;
	$atomic_types_before = array();
	e02_type_tags( $atomic, $atomic_types_before );
	$atomic_result = WPCMCP_Elementor_Write_Abilities::update_widget( array(
		'page_id' => 5,
		'widget_id' => 'atomic-heading',
		'settings_patch' => array( 'content' => array( 'value' => 'Atomic after' ) ),
		'expected_modified_gmt' => '2026-01-01 00:00:00',
	) );
	$atomic_saved = $document->elements;
	$atomic_types_after = array();
	e02_type_tags( $atomic_saved, $atomic_types_after );
	check( 'nested Atomic $$type markers survive a leaf patch', ! is_wp_error( $atomic_result ) && $atomic_types_before === $atomic_types_after && 'Atomic after' === $atomic_saved[0]['settings']['content']['value'] && 'Nested original' === $atomic_saved[0]['settings']['content']['details']['text']['value'], array( 'before' => $atomic_types_before, 'after' => $atomic_types_after, 'saved' => $atomic_saved ) );

	$document->staged = true;
	$staged_before = $document->elements;
	$saves_before = $document->saves;
	$staged_result = WPCMCP_Elementor_Write_Abilities::update_widget( array(
		'page_id' => 8,
		'widget_id' => 'atomic-heading',
		'settings_patch' => array( 'content' => array( 'value' => 'Must not save' ) ),
		'expected_modified_gmt' => '2026-01-01 00:00:00',
		'confirm_live' => true,
		'dry_run' => true,
	) );
	check( 'staged changes refuse our dry-run before any save', 'wpcmcp_elementor_staged_changes' === code( $staged_result ) && 409 === err( $staged_result, 'status' ) && $saves_before === $document->saves && $staged_before === $document->elements, array( 'error' => code( $staged_result ), 'save_calls_before' => $saves_before, 'save_calls_after' => $document->saves ) );
	$document->staged = false;

	$large = array();
	for ( $i = 1; $i <= 240; $i++ ) {
		$large[] = array( 'id' => sprintf( 'large-%03d', $i ), 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'Element ' . $i ), 'elements' => array() );
	}
	wps_post( 6, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Large offline page', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	$document->elements = $large;
	$memory_before = memory_get_peak_usage( true );
	$started = microtime( true );
	$large_result = WPCMCP_Elementor_Read_Abilities::get_widget_tree( array( 'page_id' => 6 ) );
	$elapsed_ms = round( ( microtime( true ) - $started ) * 1000, 3 );
	$memory_after = memory_get_peak_usage( true );
	$memory_delta = max( 0, $memory_after - $memory_before );
	$large_count = is_array( $large_result ) && isset( $large_result['count'] ) ? (int) $large_result['count'] : 0;
	check( '240-element page can be read and measured in stubs', ! is_wp_error( $large_result ) && 240 === $large_count && 240 === count( $large_result['items'] ), array( 'count' => $large_count, 'elapsed_ms' => $elapsed_ms, 'peak_memory_delta_bytes' => $memory_delta ) );

	$output = array(
		'evidence' => 'in-memory WordPress/Elementor stubs; not an Elementor MCP invocation',
		'versions' => array( 'wordpress' => 'stubs', 'elementor_core' => '4.4.4 target constant only', 'elementor_pro' => 'not installed' ),
		'checks' => array(
			'same_v3_widget' => array( 'ours_saved_data' => $ours_saved, 'manage_elements_stub_saved_data' => $manage_elements_saved, 'equal' => $ours_saved === $manage_elements_saved ),
			'preserved_fixture_data' => array( 'container' => $ours_saved[0]['settings'], 'sibling_widget' => $ours_saved[0]['elements'][1], 'global_reference' => $ours_saved[0]['elements'][0]['settings']['__globals__'] ),
			'published_page' => array( 'without_confirm_code' => code( $published_no_confirm ), 'with_confirm_applied' => ! is_wp_error( $published_result ) && ! empty( $published_result['applied'] ), 'saved_title' => $published_saved[0]['elements'][0]['settings']['title'] ),
			'atomic_nested_types' => array( 'type_tags_before' => $atomic_types_before, 'type_tags_after' => $atomic_types_after, 'updated_value' => $atomic_saved[0]['settings']['content']['value'] ),
			'staged_change' => array( 'error_code' => code( $staged_result ), 'status' => err( $staged_result, 'status' ), 'save_calls_before' => $saves_before, 'save_calls_after' => $document->saves ),
			'large_page' => array( 'elements' => $large_count, 'elapsed_ms' => $elapsed_ms, 'php_peak_memory_delta_bytes' => $memory_delta ),
		),
		'site_checks' => array( 'wordpress_elementor_pro_versions' => 'not run', 'registered_abilities' => 'not run', 'editor_open' => 'not run', 'html_after_css_regeneration' => 'not run', 'screenshots' => 'not captured' ),
	);
	file_put_contents( __DIR__ . '/offline-output.json', json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	finish();
}
