<?php
/** PV2: opt-in Elementor preflight before content edits and page publication. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $frontend;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $updates = 0;
		public static function create( $post_id ) { return new self(); }
		public function update() { self::$updates++; }
		public function delete() {}
		public function get_path() { return isset( $GLOBALS['pv2_css_path'] ) ? (string) $GLOBALS['pv2_css_path'] : ''; }
	}
}

namespace {
	/* The shared stubs, with a wp_update_post() whose transition hooks can throw after the status is stored. */
	$pv2_lib = dirname( __DIR__ ) . '/lib';
	eval( '?>' . str_replace( 'function wp_update_post(', 'function pv2_stub_update_post(', file_get_contents( "$pv2_lib/wp-stubs.php" ), $pv2_swapped ) );
	if ( 1 !== $pv2_swapped ) { echo "FAIL: tests/lib changed\n"; exit( 1 ); }
	function wp_update_post( $p, $wp_error = false ) {
		$r = pv2_stub_update_post( $p, $wp_error );
		if ( ! empty( $GLOBALS['pv2_throw_on_publish'] ) ) { throw new RuntimeException( 'private hook detail' ); }
		return $r;
	}
	eval( '?>' . str_replace( array( "require_once __DIR__ . '/wp-stubs.php';", '__DIR__' ), array( '', var_export( $pv2_lib, true ) ), file_get_contents( "$pv2_lib/harness.php" ) ) );

	$GLOBALS['pv2_http_calls'] = array();
	$GLOBALS['pv2_http_response'] = array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'image/png' ), 'body' => 'x' );
	$GLOBALS['pv2_fail_title'] = '';
	$GLOBALS['pv2_fail_after_first_render'] = false;
	$GLOBALS['pv2_layout_detect_calls'] = 0;

	function wp_get_post_revisions( $id, $args = array() ) { return array(); }
	function update_metadata( $type, $id, $key, $value ) { return update_post_meta( $id, $key, $value ); }
	function wp_safe_remote_get( $url, $args = array() ) {
		$GLOBALS['pv2_http_calls'][] = array( 'url' => $url, 'args' => $args );
		return $GLOBALS['pv2_http_response'];
	}
	function wp_remote_retrieve_response_code( $response ) { return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0; }
	function wp_remote_retrieve_headers( $response ) { return isset( $response['headers'] ) ? $response['headers'] : array(); }
	function wp_remote_retrieve_body( $response ) { return isset( $response['body'] ) ? (string) $response['body'] : ''; }
	function get_preview_post_link( $post ) { return home_url( '/?p=' . (int) $post->ID . '&preview=true' ); }

	class WPCMCP_Elementor_Layout {
		public static function detect( $language = '' ) {
			$GLOBALS['pv2_layout_detect_calls']++;
			$GLOBALS['pv2_layout_language'] = $language;
			return $GLOBALS['pv2_layout'];
		}
		public static function default_template() { return $GLOBALS['pv2_kit_template']; }
		public static function is_astra_compatible_template( $template ) { return ! in_array( $template, array( 'elementor_canvas', 'elementor_header_footer', 'elementor_theme' ), true ); }
	}

	class PV2_Document {
		public $id;
		public $saves = 0;
		public function __construct( $id ) { $this->id = (int) $id; }
		public function is_built_with_elementor() { return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true ); }
		public function is_editable_by_current_user() { return current_user_can( 'edit_post', $this->id ); }
		public function get_newer_autosave() { return false; }
		public function get_elements_data() {
			$data = json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true );
			return is_array( $data ) ? $data : array();
		}
		public function save( $data ) {
			$this->saves++;
			update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $data['elements'] ) ) );
			wp_update_post( array( 'ID' => $this->id ) );
			return true;
		}
	}
	class PV2_Documents {
		public $docs = array();
		public $current = null;
		public $stack = array();
		public function get( $id ) {
			$id = (int) $id;
			if ( ! isset( $this->docs[ $id ] ) ) { $this->docs[ $id ] = new PV2_Document( $id ); }
			return $this->docs[ $id ];
		}
		public function get_doc_for_frontend( $id ) { return $this->get( $id ); }
		public function get_current() { return $this->current; }
		public function switch_to_document( $doc ) { $this->stack[] = $this->current; $this->current = $doc; }
		public function restore_document() { $this->current = array_pop( $this->stack ); }
	}
	class PV2_CssFile {
		public $id;
		public function __construct( $id ) { $this->id = (int) $id; }
		public function enqueue() { $GLOBALS['pv2_css_enqueue_calls']++; }
		public function print_css() { $GLOBALS['pv2_css_print_calls']++; echo '<style>.generated{color:red}</style>'; }
	}
	class PV2_Frontend {
		public $calls = 0;
		public $last_tree = array();
		public function get_builder_content( $post_id, $with_css = false ) {
			$this->calls++;
			$post_id = (int) $post_id;
			$documents = \Elementor\Plugin::$instance->documents;
			$document = $documents->get( $post_id );
			$documents->switch_to_document( $document );
			$data = apply_filters( 'elementor/frontend/builder_content_data', $document->get_elements_data(), $post_id );
			// Like Elementor's element cache: a stored render wins over the data, and a new render is stored. Core runs these filters.
			$short = apply_filters( 'get_post_metadata', null, $post_id, '_elementor_element_cache', true, 'post' );
			$cached = null === $short ? get_post_meta( $post_id, '_elementor_element_cache', true ) : ( is_array( $short ) ? $short[0] : $short );
			if ( is_array( $cached ) && isset( $cached['html'] ) ) {
				$documents->restore_document();
				return $cached['html'];
			}
			$css = apply_filters( 'elementor/frontend/builder_content/before_enqueue_css_file', new PV2_CssFile( $post_id ) );
			$css->enqueue();
			if ( $with_css ) { $css->print_css(); }
			if ( null === apply_filters( 'update_post_metadata', null, $post_id, '_elementor_element_cache', 'changed-by-render', '' ) ) {
				update_post_meta( $post_id, '_elementor_element_cache', 'changed-by-render' );
			}
			$this->last_tree = $data;
			$html = $this->tree_html( $data );
			if ( $GLOBALS['pv2_fail_title'] && $this->has_title( $data, $GLOBALS['pv2_fail_title'] ) ) {
				$id = $this->id_for_title( $data, $GLOBALS['pv2_fail_title'] );
				$html = str_replace( 'data-id="' . $id . '"', 'data-id="dropped"', $html );
			}
			if ( $GLOBALS['pv2_fail_after_first_render'] && $this->calls > 1 ) {
				$ids = array();
				$this->collect_ids( $data, $ids );
				$id = end( $ids );
				$html = str_replace( 'data-id="' . $id . '"', 'data-id="dropped"', $html );
			}
			$documents->restore_document();
			return $html;
		}
		private function has_title( $tree, $title ) {
			foreach ( $tree as $element ) {
				if ( isset( $element['settings']['title'] ) && $title === $element['settings']['title'] ) { return true; }
				if ( isset( $element['elements'] ) && $this->has_title( $element['elements'], $title ) ) { return true; }
			}
			return false;
		}
		private function id_for_title( $tree, $title ) {
			foreach ( $tree as $element ) {
				if ( isset( $element['settings']['title'] ) && $title === $element['settings']['title'] ) { return (string) $element['id']; }
				if ( isset( $element['elements'] ) ) {
					$id = $this->id_for_title( $element['elements'], $title );
					if ( '' !== $id ) { return $id; }
				}
			}
			return '';
		}
		private function collect_ids( $tree, &$ids ) {
			foreach ( $tree as $element ) {
				$ids[] = (string) $element['id'];
				if ( isset( $element['elements'] ) ) { $this->collect_ids( $element['elements'], $ids ); }
			}
		}
		private function tree_html( $tree ) {
			$html = '';
			foreach ( $tree as $element ) {
				$id = isset( $element['id'] ) ? (string) $element['id'] : '';
				$html .= '<div class="elementor-element" data-id="' . htmlspecialchars( $id, ENT_QUOTES ) . '">';
				if ( isset( $element['settings']['title'] ) ) { $html .= '<h2>' . esc_html( $element['settings']['title'] ) . '</h2>'; }
				if ( isset( $element['settings']['editor'] ) ) { $html .= (string) $element['settings']['editor']; }
				if ( isset( $element['settings']['image']['url'] ) ) { $html .= '<img src="' . htmlspecialchars( $element['settings']['image']['url'], ENT_QUOTES ) . '" alt="" />'; }
				if ( isset( $element['elements'] ) ) { $html .= $this->tree_html( $element['elements'] ); }
				$html .= '</div>';
			}
			return $html;
		}
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	need( 'includes/class-wpcmcp-write-abilities.php' );
	foreach ( array( 'checkpoint-info', 'rollback', 'guardrails', 'elementor-document', 'elementor-preview', 'elementor-edit', 'content-read', 'content-write' ) as $slug ) {
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	function pv2_widget( $id, $title, $type = 'heading' ) {
		return array( 'id' => (string) $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => array( 'title' => $title ), 'elements' => array(), 'isInner' => false );
	}
	function pv2_box( $id, $elements ) {
		return array( 'id' => (string) $id, 'elType' => 'container', 'settings' => array(), 'elements' => $elements, 'isInner' => false );
	}
	function pv2_tree( $title = 'Saved title' ) { return array( pv2_box( 'aaaaaaa', array( pv2_widget( 'bbbbbbb', $title ) ) ) ); }
	function pv2_setup( $status = 'draft', $tree = null ) {
		wps_reset();
		\Elementor\Core\Files\CSS\Post::$updates = 0;
		$GLOBALS['pv2_http_calls'] = array();
		$GLOBALS['pv2_http_response'] = array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'image/png' ), 'body' => 'x' );
		$GLOBALS['pv2_fail_title'] = '';
		$GLOBALS['pv2_fail_after_first_render'] = false;
		$GLOBALS['pv2_layout_detect_calls'] = 0;
		$GLOBALS['pv2_layout'] = array( 'template' => 'elementor_canvas', 'template_source' => 'site_pages', 'sidebar' => 'no-sidebar', 'mode' => 'container' );
		$GLOBALS['pv2_kit_template'] = 'default';
		$GLOBALS['pv2_css_enqueue_calls'] = 0;
		$GLOBALS['pv2_css_print_calls'] = 0;
		$GLOBALS['pv2_css_path'] = __FILE__;
		$GLOBALS['wps']['options']['elementor_css_print_method'] = 'external';
		\Elementor\Plugin::$instance = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new PV2_Documents();
		\Elementor\Plugin::$instance->frontend = new PV2_Frontend();
		wps_post( 5, array( 'post_type' => 'page', 'post_status' => $status, 'post_title' => 'Preflight page', 'post_modified_gmt' => '2026-12-27 12:00:00' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( null === $tree ? pv2_tree() : $tree ) ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( 5, '_elementor_edit_mode', 'builder' );
		update_post_meta( 5, '_elementor_css', array( 'status' => 'file' ) );
		update_post_meta( 5, '_elementor_element_cache', array( 'keep' => 'exactly' ) );
		update_post_meta( 5, 'site-sidebar-layout', 'no-sidebar' );
	}
	function pv2_state_hash() {
		$state = WPCMCP_Elementor_Document::state( 5 );
		return is_wp_error( $state ) ? '' : WPCMCP_Guard::state_hash( $state );
	}
	function pv2_html_ids( $tree, &$ids = array() ) {
		foreach ( $tree as $element ) {
			$ids[] = (string) $element['id'];
			if ( isset( $element['elements'] ) ) { pv2_html_ids( $element['elements'], $ids ); }
		}
		return $ids;
	}
	function pv2_edit_input( $extra = array() ) {
		return $extra + array( 'post_id' => 5, 'operations' => array( array( 'op' => 'add', 'parent_id' => 'aaaaaaa', 'position' => 1, 'element' => array( 'type' => 'heading', 'settings' => array( 'title' => 'Planned title' ) ) ) ) );
	}
	function pv2_apply( $input, $hash = null ) {
		$input['confirm'] = true;
		$input['expected_state_hash'] = null === $hash ? pv2_state_hash() : $hash;
		return WPCMCP_Elementor_Edit::edit( $input );
	}
	function pv2_asset_tree( $urls ) {
		$elements = array();
		foreach ( $urls as $index => $url ) {
			$elements[] = array( 'id' => sprintf( '%07x', 0x100 + $index ), 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( 'image' => array( 'url' => (string) $url ) ), 'elements' => array() );
		}
		return array( pv2_box( 'aaaaaaa', $elements ) );
	}

	$preview_schema = WPCMCP_Elementor_Preview::input_schema();
	$edit_schema = WPCMCP_Elementor_Edit::abilities()[0]['input_schema'];
	$publish_schema = WPCMCP_Write_Abilities::publish_page_input_schema();
	check( 'preview schema makes preflight opt-in', isset( $preview_schema['properties']['preflight'] ) && 'boolean' === $preview_schema['properties']['preflight']['type'] );
	check( 'edit schema accepts strict preflight and layout expectations', isset( $edit_schema['properties']['require_preflight'] ) && isset( $edit_schema['properties']['expected_template'] ) && isset( $edit_schema['properties']['expected_sidebar'] ) );
	check( 'publish schema accepts strict preflight and checked Elementor hash', isset( $publish_schema['properties']['require_preflight'] ) && isset( $publish_schema['properties']['expected_elementor_hash'] ) );

	pv2_setup();
	$plain = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5 ) );
	check( 'omitting preview preflight preserves the existing response and does no asset request', ! is_wp_error( $plain ) && ! array_key_exists( 'preflight', $plain ) && array() === $GLOBALS['pv2_http_calls'], $plain );
	pv2_setup();
	$cache_before = get_post_meta( 5, '_elementor_element_cache', false );
	$css_calls_before = array( $GLOBALS['pv2_css_enqueue_calls'], $GLOBALS['pv2_css_print_calls'] );
	$checked = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'opt-in preview preflight reports pass and a saved Elementor hash', ! is_wp_error( $checked ) && isset( $checked['preflight']['status'], $checked['preflight']['elementor_hash'] ) && 'pass' === $checked['preflight']['status'] && 64 === strlen( $checked['preflight']['elementor_hash'] ), $checked );
	check( 'preflight layout detection runs and restores cached render state', $GLOBALS['pv2_layout_detect_calls'] > 0 && $cache_before === get_post_meta( 5, '_elementor_element_cache', false ), array( $GLOBALS['pv2_layout_detect_calls'], get_post_meta( 5, '_elementor_element_cache', false ) ) );
	check( 'preflight candidate render blocks additional Elementor CSS enqueue and print', $css_calls_before === array( $GLOBALS['pv2_css_enqueue_calls'], $GLOBALS['pv2_css_print_calls'] ), array( $css_calls_before, $GLOBALS['pv2_css_enqueue_calls'], $GLOBALS['pv2_css_print_calls'] ) );
	$prior_post = new WP_Post( array( 'ID' => 99, 'post_type' => 'page', 'post_status' => 'draft' ) );
	$GLOBALS['post'] = $prior_post;
	$restored = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'preflight restores the prior global post and Elementor document stack', $GLOBALS['post'] === $prior_post && null === \Elementor\Plugin::$instance->documents->get_current() && array() === \Elementor\Plugin::$instance->documents->stack && 'pass' === $restored['preflight']['status'] );

	pv2_setup();
	$GLOBALS['pv2_css_path'] = '';
	$css_missing = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'missing external Elementor CSS fails even when metadata says file', 'fail' === $css_missing['preflight']['checks']['css']['status'] && 'wpcmcp_preflight_css_missing' === $css_missing['preflight']['checks']['css']['code'], $css_missing );
	pv2_setup();
	$GLOBALS['wps']['options']['elementor_css_print_method'] = 'internal';
	update_post_meta( 5, '_elementor_css', array( 'status' => 'inline', 'css' => '.elementor-5{color:red}' ) );
	$inline_css = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'internal CSS mode requires stored inline CSS evidence', 'pass' === $inline_css['preflight']['checks']['css']['status'] && 1 === $inline_css['preflight']['checks']['css']['count'], $inline_css );
	update_post_meta( 5, '_elementor_css', array( 'status' => 'file' ) );
	$inline_css_missing = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'internal CSS mode does not accept stale external CSS metadata', 'fail' === $inline_css_missing['preflight']['checks']['css']['status'] && 'wpcmcp_preflight_css_missing' === $inline_css_missing['preflight']['checks']['css']['code'], $inline_css_missing );

	pv2_setup();
	$GLOBALS['pv2_fail_title'] = 'Decorative divider';
	$decorative = array( pv2_box( 'aaaaaaa', array( pv2_widget( 'bbbbbbb', 'Decorative divider', 'divider' ) ) ) );
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $decorative ) ) );
	$nonvisual = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'intentionally empty nonvisual widgets do not fail visible widget checks', 'pass' === $nonvisual['preflight']['status'] && 'pass' === $nonvisual['preflight']['checks']['widgets']['status'] && 0 === $nonvisual['preflight']['counts']['missing_widgets'], $nonvisual );

	pv2_setup();
	$GLOBALS['pv2_fail_title'] = 'Saved title';
	$broken = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'missing visible widget fails preflight without returning markup', ! is_wp_error( $broken ) && isset( $broken['preflight']['status'], $broken['preflight']['checks']['widgets']['code'] ) && 'fail' === $broken['preflight']['status'] && 'wpcmcp_preflight_widget_missing' === $broken['preflight']['checks']['widgets']['code'] && false === strpos( wp_json_encode( $broken ), '<div' ), isset( $broken['preflight'] ) ? $broken['preflight'] : $broken );

	pv2_setup();
	$dry = WPCMCP_Elementor_Edit::edit( pv2_edit_input( array( 'dry_run' => true, 'require_preflight' => true ) ) );
	$planned_ids = pv2_html_ids( \Elementor\Plugin::$instance->frontend->last_tree );
	check( 'edit dry-run preflights the planned candidate tree', ! is_wp_error( $dry ) && false === $dry['applied'] && isset( $dry['preflight']['status'] ) && 'pass' === $dry['preflight']['status'] && 3 === count( $planned_ids ) && 'aaaaaaa' === $planned_ids[0] && 'bbbbbbb' === $planned_ids[1] && 1 === preg_match( '/\A[0-9a-f]{7}\z/', $planned_ids[2] ), $planned_ids );
	check( 'candidate preflight hash matches the exact planned Elementor state', ! is_wp_error( $dry ) && isset( $dry['preflight']['elementor_hash'] ) && 64 === strlen( $dry['preflight']['elementor_hash'] ) && $dry['preflight']['elementor_hash'] !== $dry['state_hash'], $dry );
	check( 'dry-run preflight does not save content or create a checkpoint', 2 === count( pv2_html_ids( json_decode( (string) get_post_meta( 5, '_elementor_data', true ), true ) ) ) && 0 === count( array_filter( $GLOBALS['wps']['posts'], static function ( $post ) { return 'wpcmcp_state_cp' === $post->post_type; } ) ) );

	pv2_setup();
	$base = pv2_state_hash();
	$GLOBALS['pv2_fail_title'] = 'Planned title';
	$refused = pv2_apply( pv2_edit_input( array( 'require_preflight' => true ) ), $base );
	$refused_preflight = err( $refused, 'preflight' );
	check( 'failed strict candidate preflight blocks before checkpoint and mutation', 'wpcmcp_elementor_preflight_failed' === code( $refused ) && is_array( $refused_preflight ) && 'fail' === $refused_preflight['status'] && $base === pv2_state_hash() && 0 === count( array_filter( $GLOBALS['wps']['posts'], static function ( $post ) { return 'wpcmcp_state_cp' === $post->post_type; } ) ), $refused );

	pv2_setup();
	$dry = WPCMCP_Elementor_Edit::edit( pv2_edit_input( array( 'dry_run' => true, 'require_preflight' => true ) ) );
	$apply = pv2_apply( pv2_edit_input( array( 'require_preflight' => true ) ), $dry['state_hash'] );
	check( 'successful strict edit returns the post-save preflight hash', ! is_wp_error( $apply ) && true === $apply['applied'] && isset( $apply['preflight'] ) && 'pass' === $apply['preflight']['status'] && $apply['state_hash'] === $apply['preflight']['elementor_hash'], $apply );

	pv2_setup();
	$before_tree = json_decode( (string) get_post_meta( 5, '_elementor_data', true ), true );
	WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	// Use a strict edit whose candidate succeeds, then make the stored verification fail on its second render.
	pv2_setup();
	$base = pv2_state_hash();
	$GLOBALS['pv2_fail_after_first_render'] = true;
	$rolled = pv2_apply( pv2_edit_input( array( 'require_preflight' => true ) ), $base );
	check( 'post-save strict preflight failure routes through guarded rollback', 'wpcmcp_write_failed' === code( $rolled ) && 'wpcmcp_preflight_post_save_failed' === err( $rolled, 'cause' ) && true === err( $rolled, 'rolled_back' ) && $before_tree === json_decode( (string) get_post_meta( 5, '_elementor_data', true ), true ), $rolled );

	pv2_setup();
	$preview = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	$modified = get_post( 5 )->post_modified_gmt;
	$missing_hash = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => $modified, 'require_preflight' => true ) );
	check( 'strict Elementor publication requires its checked document hash', 'wpcmcp_elementor_hash_required' === code( $missing_hash ) && 'draft' === get_post( 5 )->post_status, $missing_hash );
	$stale_hash = isset( $preview['preflight']['elementor_hash'] ) ? $preview['preflight']['elementor_hash'] : '';
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( pv2_tree( 'Changed at the same modified time' ) ) ) );
	$stale = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => $modified, 'require_preflight' => true, 'expected_elementor_hash' => $stale_hash ) );
	check( 'same-timestamp Elementor changes refuse strict publication', 'wpcmcp_elementor_hash_conflict' === code( $stale ) && $modified === get_post( 5 )->post_modified_gmt && 'draft' === get_post( 5 )->post_status, $stale );
	pv2_setup();
	$modified = get_post( 5 )->post_modified_gmt;
	$fresh = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	$fresh_hash = isset( $fresh['preflight']['elementor_hash'] ) ? $fresh['preflight']['elementor_hash'] : '';
	$published = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => $modified, 'require_preflight' => true, 'expected_elementor_hash' => $fresh_hash ) );
	check( 'checked Elementor draft can publish after a fresh strict preflight', ! is_wp_error( $published ) && 'publish' === $published['page']['status'] && 'pass' === $fresh['preflight']['status'], $published );
	pv2_setup();
	$GLOBALS['pv2_fail_title'] = 'Saved title';
	$failed_preview = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	$failed_hash = $failed_preview['preflight']['elementor_hash'];
	$failed_publish = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => get_post( 5 )->post_modified_gmt, 'require_preflight' => true, 'expected_elementor_hash' => $failed_hash ) );
	check( 'failed required preflight leaves an Elementor draft nonpublic', 'wpcmcp_elementor_preflight_failed' === code( $failed_publish ) && 'draft' === get_post( 5 )->post_status && $failed_hash === pv2_state_hash(), $failed_publish );
	pv2_setup();
	$fresh = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	$GLOBALS['wps']['denied'] = array( 'publish_pages' );
	$render_calls = \Elementor\Plugin::$instance->frontend->calls;
	$denied_publish = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => get_post( 5 )->post_modified_gmt, 'require_preflight' => true, 'expected_elementor_hash' => $fresh['preflight']['elementor_hash'] ) );
	check( 'publish permission is enforced before strict preflight or transition', 'wpcmcp_publish_forbidden' === code( $denied_publish ) && 'draft' === get_post( 5 )->post_status && $render_calls === \Elementor\Plugin::$instance->frontend->calls, $denied_publish );
	pv2_setup();
	$fresh = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	$render_calls = \Elementor\Plugin::$instance->frontend->calls;
	update_post_meta( 5, '_edit_lock', time() . ':2' );
	$locked_publish = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => get_post( 5 )->post_modified_gmt, 'require_preflight' => true, 'expected_elementor_hash' => $fresh['preflight']['elementor_hash'] ) );
	check( 'publication lock is checked before strict preflight or transition', 'wpcmcp_content_locked' === code( $locked_publish ) && 'draft' === get_post( 5 )->post_status && $render_calls === \Elementor\Plugin::$instance->frontend->calls, $locked_publish );

	pv2_setup();
	$GLOBALS['pv2_http_response'] = array( 'response' => array( 'code' => 404 ), 'headers' => array( 'content-type' => 'text/html' ), 'body' => '<html>private body</html>' );
	$asset_tree = array( pv2_box( 'aaaaaaa', array( array( 'id' => 'bbbbbbb', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( 'image' => array( 'url' => 'https://example.test/wp-content/uploads/missing.png' ) ), 'elements' => array() ) ) ) );
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $asset_tree ) ) );
	$asset_check = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'same-origin missing static assets block preflight with bounded ranged GET', ! is_wp_error( $asset_check ) && isset( $asset_check['preflight']['status'], $asset_check['preflight']['assets']['blocked'] ) && 'fail' === $asset_check['preflight']['status'] && 1 === $asset_check['preflight']['assets']['blocked'] && ! empty( $GLOBALS['pv2_http_calls'] ) && 0 === $GLOBALS['pv2_http_calls'][0]['args']['redirection'] && 1024 === $GLOBALS['pv2_http_calls'][0]['args']['limit_response_size'] && isset( $GLOBALS['pv2_http_calls'][0]['args']['headers']['Range'] ), $asset_check );
	check( 'asset responses and raw markup are never returned', false === strpos( wp_json_encode( $asset_check ), 'private body' ) && false === strpos( wp_json_encode( $asset_check ), '<html' ) );
	$GLOBALS['pv2_http_calls'] = array();
	$GLOBALS['pv2_http_response']['response']['code'] = 403;
	$asset_forbidden = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'same-origin forbidden static assets block preflight', 'fail' === $asset_forbidden['preflight']['status'] && 1 === $asset_forbidden['preflight']['assets']['blocked'] && 1 === count( $GLOBALS['pv2_http_calls'] ), $asset_forbidden );

	pv2_setup();
	$relative_tree = pv2_asset_tree( array( '/wp-content/uploads/relative.png' ) );
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $relative_tree ) ) );
	$relative_asset = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'relative static asset paths resolve against the checked page origin', 1 === count( $GLOBALS['pv2_http_calls'] ) && 'https://example.test/wp-content/uploads/relative.png' === $GLOBALS['pv2_http_calls'][0]['url'], $relative_asset );

	pv2_setup();
	$unsafe_tree = pv2_asset_tree( array( 'https://user:secret@example.test/wp-content/uploads/unsafe.png' ) );
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $unsafe_tree ) ) );
	$unsafe_asset = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'asset userinfo is skipped without making a request', 0 === count( $GLOBALS['pv2_http_calls'] ) && 1 === $unsafe_asset['preflight']['assets']['skipped_unsupported'] && false === strpos( wp_json_encode( $unsafe_asset ), 'secret' ), $unsafe_asset );

	pv2_setup();
	$budget_tree = pv2_asset_tree( array( 'a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png' ) );
	foreach ( $budget_tree[0]['elements'] as &$budget_widget ) {
		$budget_widget['settings']['image']['url'] = 'https://example.test/wp-content/uploads/' . $budget_widget['settings']['image']['url'];
	}
	unset( $budget_widget );
	update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $budget_tree ) ) );
	$budget_check = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'shared asset budget caps probes and reports it without blocking', 'pass' === $budget_check['preflight']['status'] && '' === $budget_check['preflight']['code'] && 'inconclusive' === $budget_check['preflight']['checks']['assets']['status'] && 5 === $budget_check['preflight']['assets']['probed'] && 1 === $budget_check['preflight']['assets']['budget_exhausted'] && 5 === count( $GLOBALS['pv2_http_calls'] ), $budget_check );

	pv2_setup();
	$layout_match = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true, 'expected_template' => 'elementor_canvas', 'expected_sidebar' => 'no-sidebar' ) );
	$layout_fail = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true, 'expected_template' => 'default' ) );
	check( 'explicit template and sidebar expectations are checked', isset( $layout_match['preflight']['status'], $layout_fail['preflight']['status'], $layout_fail['preflight']['checks']['layout']['code'] ) && 'pass' === $layout_match['preflight']['status'] && 'fail' === $layout_fail['preflight']['status'] && 'wpcmcp_preflight_template_mismatch' === $layout_fail['preflight']['checks']['layout']['code'], array( $layout_match, $layout_fail ) );

	// Elementor's element cache holds the live tree and must be neither read nor written by a candidate render.
	pv2_setup();
	$cache = array( 'html' => '<div data-id="aaaaaaa"></div><div data-id="bbbbbbb">Saved title</div>', 'path' => 'a\\b' );
	$GLOBALS['wps']['meta'][5]['_elementor_element_cache'] = $cache;
	$dry = WPCMCP_Elementor_Edit::edit( pv2_edit_input( array( 'dry_run' => true, 'require_preflight' => true ) ) );
	check( 'a candidate render ignores the cached live render', ! is_wp_error( $dry ) && 'pass' === $dry['preflight']['status'], $dry );
	check( 'a candidate render leaves the live cache byte for byte', $cache === $GLOBALS['wps']['meta'][5]['_elementor_element_cache'], $GLOBALS['wps']['meta'][5]['_elementor_element_cache'] );
	check( 'the cache filters are gone after the render', null === apply_filters( 'get_post_metadata', null, 5, '_elementor_element_cache', true, 'post' ) && null === apply_filters( 'update_post_metadata', null, 5, '_elementor_element_cache', 'x', '' ) );

	// REST accepts "true" and 1 for a boolean.
	pv2_setup();
	$GLOBALS['pv2_fail_title'] = 'Planned title';
	foreach ( array( 'true', 1 ) as $flag ) {
		$r = pv2_apply( pv2_edit_input( array( 'require_preflight' => $flag ) ) );
		check( 'require_preflight ' . json_encode( $flag ) . ' is not skipped by an edit', 'wpcmcp_elementor_preflight_failed' === code( $r ), $r );
		$r = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => get_post( 5 )->post_modified_gmt, 'require_preflight' => $flag ) );
		check( 'require_preflight ' . json_encode( $flag ) . ' is not skipped by a publish', 'wpcmcp_elementor_hash_required' === code( $r ), $r );
	}
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => 'true' ) );
	check( 'preflight "true" is not skipped by the preview', ! is_wp_error( $r ) && isset( $r['preflight'] ), $r );

	// Elementor deletes the page CSS on save and builds it on the next view.
	pv2_setup();
	$GLOBALS['pv2_css_path'] = '';
	delete_post_meta( 5, '_elementor_css' );
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'CSS that is not built yet does not fail', 'pass' === $r['preflight']['status'] && 'wpcmcp_preflight_css_pending' === $r['preflight']['checks']['css']['code'], $r );
	update_post_meta( 5, '_elementor_css', array( 'status' => 'file' ) );
	$dry = WPCMCP_Elementor_Edit::edit( pv2_edit_input( array( 'dry_run' => true, 'require_preflight' => true ) ) );
	check( 'a planned tree is not judged by the CSS of the stored one', ! is_wp_error( $dry ) && 'pass' === $dry['preflight']['status'], $dry );

	// Layout evidence.
	pv2_setup();
	$GLOBALS['pv2_layout'] = array( 'template' => 'default', 'template_source' => 'default', 'sidebar' => null, 'mode' => 'container' );
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'no site convention is no evidence against a template', 'pass' === $r['preflight']['status'], $r );
	pv2_setup();
	$GLOBALS['pv2_layout']['template_source'] = 'kit';
	$GLOBALS['pv2_kit_template'] = 'elementor_canvas';
	update_post_meta( 5, '_wp_page_template', 'default' );
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'a page that inherits the kit template matches it', 'pass' === $r['preflight']['status'] && 'elementor_canvas' === $r['preflight']['layout']['template'], $r );
	$GLOBALS['pv2_kit_template'] = 'default';
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'a template that differs from the site convention fails', 'wpcmcp_preflight_template_mismatch' === $r['preflight']['code'], $r );
	pv2_setup();
	delete_post_meta( 5, 'site-sidebar-layout' );
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'a template without a sidebar needs no sidebar value', 'pass' === $r['preflight']['status'], $r );
	$GLOBALS['wps']['posts'][5]->post_type = 'elementor_library';
	update_post_meta( 5, '_wp_page_template', 'default' );
	$r = WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'the page convention is not applied to templates', ! is_wp_error( $r ) && 'pass' === $r['preflight']['status'], $r );
	pv2_setup();
	$language = static function ( $value, $args ) { return 5 === $args['element_id'] ? (object) array( 'language_code' => 'ar' ) : $value; };
	add_filter( 'wpml_element_language_details', $language, 10, 2 );
	WPCMCP_Elementor_Preview::preview_check( array( 'post_id' => 5, 'preflight' => true ) );
	check( 'the convention of the page language is used', 'ar' === $GLOBALS['pv2_layout_language'], $GLOBALS['pv2_layout_language'] );
	remove_filter( 'wpml_element_language_details', $language, 10 );

	// A transition hook that throws after the status changed.
	pv2_setup();
	$GLOBALS['pv2_throw_on_publish'] = true;
	$r = WPCMCP_Write_Abilities::publish_page( array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => get_post( 5 )->post_modified_gmt ) );
	$GLOBALS['pv2_throw_on_publish'] = false;
	check( 'a throwing publish hook reports the real status', 'wpcmcp_publish_failed' === code( $r ) && 'publish' === err( $r, 'actual_status' ) && false === strpos( $r->get_error_message(), 'private' ), $r );

	pv2_setup();
	$generic = call( 'content-set-status', array( 'post_id' => 5, 'status' => 'publish', 'confirm' => true, 'expected_state_hash' => 'x' ) );
	check( 'generic status ability refuses pages', 'wpcmcp_content_not_found' === code( $generic ), $generic );

	finish();
}
