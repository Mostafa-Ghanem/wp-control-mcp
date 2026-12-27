<?php
/** V130-T2: section/column settings edits, new widget setting keys and the reviewed nav-menu policy. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $widgets_manager;
		public $elements_manager;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $hook = null;
		private $id;
		public function __construct( $id = 0 ) { $this->id = (int) $id; }
		public static function create( $post_id ) { return new self( $post_id ); }
		public function update() { if ( self::$hook ) { call_user_func( self::$hook, $this->id ); } }
		public function delete() {}
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	function update_metadata( $type, $id, $key, $value ) { return update_post_meta( $id, $key, $value ); }
	function wp_get_post_revisions( $id, $args = array() ) { return array(); }

	class T2_Document {
		public $id;
		public $mode = ''; // 'side' also changes the page template, so verification fails.
		public function __construct( $id ) { $this->id = $id; }
		public function is_built_with_elementor() { return true; }
		public function is_editable_by_current_user() { return true; }
		public function get_newer_autosave() { return false; }
		public function get_elements_data() {
			$data = json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true );
			return is_array( $data ) ? $data : array();
		}
		public function save( $data ) {
			update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $data['elements'] ) ) );
			if ( 'side' === $this->mode ) { $this->mode = ''; update_post_meta( $this->id, '_wp_page_template', 'changed_by_a_hook' ); }
			return true;
		}
	}
	class T2_Documents {
		public $docs = array();
		public function get( $id ) { if ( ! isset( $this->docs[ $id ] ) ) { $this->docs[ $id ] = new T2_Document( $id ); } return $this->docs[ $id ]; }
	}
	class T2_Widget {
		private $name;
		private $controls;
		public function __construct( $name, $controls ) { $this->name = $name; $this->controls = $controls; }
		public function get_name() { return $this->name; }
		public function get_title() { return $this->name; }
		public function get_categories() { return array( 'basic' ); }
		public function get_controls() { return $this->controls; }
	}
	class T2_Widgets {
		public $widgets = array();
		public function get_widget_types( $name = null ) {
			if ( null === $name ) { return $this->widgets; }
			return isset( $this->widgets[ $name ] ) ? $this->widgets[ $name ] : null;
		}
	}

	function t2_control( $type, $extra = array() ) { return $extra + array( 'type' => $type, 'tab' => 'content', 'label' => ucfirst( $type ) ); }
	function t2_opts( $values ) { return array( 'options' => array_combine( $values, $values ) ); }

	function t2_nav_controls() {
		$c = array(
			'menu'                                 => t2_control( 'select', t2_opts( array( 'main', 'footer' ) ) + array( 'default' => 'main' ) ),
			'layout'                               => t2_control( 'select', t2_opts( array( 'horizontal', 'vertical', 'dropdown' ) ) ),
			'align_items'                          => t2_control( 'choose', t2_opts( array( 'start', 'center', 'end', 'justify' ) ) + array( 'is_responsive' => true ) ),
			'pointer'                              => t2_control( 'select', t2_opts( array( 'none', 'underline', 'overline', 'framed' ) ) ),
			'animation_line'                       => t2_control( 'select', t2_opts( array( 'fade', 'slide', 'grow' ) ) ),
			'dropdown'                             => t2_control( 'select', t2_opts( array( 'mobile', 'tablet', 'none' ) ) ),
			'color_menu_item'                      => t2_control( 'color', array( 'tab' => 'style' ) ),
			'menu_typography_typography'           => t2_control( 'popover_toggle', array( 'tab' => 'style', 'return_value' => 'custom' ) ),
			'menu_typography_font_size'            => t2_control( 'slider', array( 'tab' => 'style', 'is_responsive' => true ) ),
			'menu_typography_font_weight'          => t2_control( 'select', array( 'tab' => 'style' ) + t2_opts( array( '400', '700' ) ) ),
			'padding_horizontal_menu_item'         => t2_control( 'slider', array( 'tab' => 'style', 'is_responsive' => true ) ),
			'_padding'                             => t2_control( 'dimensions', array( 'tab' => 'advanced' ) ),
			'addon_html'                           => t2_control( 'textarea' ),
		);
		return $c;
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	foreach ( array( 'checkpoint-info', 'rollback', 'guardrails', 'elementor-document', 'elementor-edit', 'elementor-widget-schema' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();
	WPCMCP_Elementor_Checkpoint::register_post_type();

	const T2_HTML = "<script>var a = \"q\\\\n\";</script><iframe src=\"https://example.test/?a=1&b=2\"></iframe> مرحبا 'x' \\";

	function t2_el( $id, $el_type, $elements = array(), $settings = array(), $inner = false ) { return array( 'id' => $id, 'elType' => $el_type, 'settings' => $settings, 'elements' => $elements, 'isInner' => $inner ); }
	function t2_widget( $id, $type, $settings = array() ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array(), 'isInner' => false ); }
	function t2_tree() {
		return array(
			t2_el( 'sec0001', 'section', array(
				t2_el( 'col0001', 'column', array(
					t2_widget( 'html001', 'html', array( 'html' => T2_HTML ) ),
					t2_widget( 'nav0001', 'nav-menu', array( 'menu' => 'main', 'addon_html' => T2_HTML ) ),
					t2_widget( 'head001', 'heading', array( 'title' => 'Old', 'note' => T2_HTML ) ),
				), array( '_column_size' => 50, 'custom_css' => 'selector{color:red}' ) ),
				t2_el( 'col0002', 'column', array(), array( '_column_size' => 50 ) ),
			), array( 'structure' => '20', 'padding' => array( 'unit' => 'px', 'top' => '500', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => false ) ) ),
		);
	}

	function t2_setup( $status = 'draft' ) {
		wps_reset();
		$GLOBALS['wps']['denied'] = array( 'unfiltered_html' );
		\Elementor\Core\Files\CSS\Post::$hook = null;
		$plugin                  = new \Elementor\Plugin();
		$plugin->documents       = new T2_Documents();
		$plugin->widgets_manager = new T2_Widgets();
		$plugin->widgets_manager->widgets = array(
			'nav-menu' => new T2_Widget( 'nav-menu', t2_nav_controls() ),
			'heading'  => new T2_Widget( 'heading', array(
				'title'       => t2_control( 'textarea' ),
				'header_size' => t2_control( 'select', t2_opts( array( 'h2', 'h3' ) ) ),
				'link'        => t2_control( 'url' ),
				'title_color' => t2_control( 'color', array( 'tab' => 'style' ) ),
				'blob'        => t2_control( 'code' ),
				'rows'        => t2_control( 'repeater' ),
				'subtitle'    => t2_control( 'text' ),
			) ),
			'html'     => new T2_Widget( 'html', array( 'html' => t2_control( 'code' ), 'subtitle' => t2_control( 'text' ) ) ),
		);
		\Elementor\Plugin::$instance = $plugin;
		$GLOBALS['wps']['menus'] = array(
			3 => (object) array( 'term_id' => 3, 'name' => 'Main', 'slug' => 'main' ),
			4 => (object) array( 'term_id' => 4, 'name' => 'Footer', 'slug' => 'footer' ),
		);
		wps_post( 5, array( 'post_type' => 'page', 'post_status' => $status, 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( t2_tree() ) ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( 5, '_elementor_edit_mode', 'builder' );
		return $plugin->documents->get( 5 );
	}

	function t2_raw() { return (string) get_post_meta( 5, '_elementor_data', true ); }
	function t2_find( $id, $tree = null ) {
		foreach ( null === $tree ? json_decode( t2_raw(), true ) : $tree as $e ) {
			if ( $e['id'] === $id ) { return $e; }
			$found = t2_find( $id, $e['elements'] );
			if ( $found ) { return $found; }
		}
		return null;
	}
	function t2_hash() { return WPCMCP_Guard::state_hash( WPCMCP_Elementor_Document::state( 5 ) ); }
	function t2_up( $id, $settings, $unset = array() ) { return array( 'op' => 'update', 'element_id' => $id, 'settings' => $settings, 'unset' => $unset ); }
	function t2_dry( $ops ) { return call( 'elementor-edit', array( 'post_id' => 5, 'operations' => $ops, 'dry_run' => true ) ); }
	function t2_apply( $ops ) { return call( 'elementor-edit', array( 'post_id' => 5, 'operations' => $ops, 'confirm' => true, 'expected_state_hash' => t2_hash() ) ); }
	function t2_refused( $label, $ops, $code ) {
		t2_setup();
		$raw = t2_raw();
		foreach ( array( 'dry run' => t2_dry( $ops ), 'apply' => t2_apply( $ops ) ) as $how => $r ) {
			check( "$label ($how): $code", $code === code( $r ), $r );
		}
		check( "$label: nothing changed", $raw === t2_raw() );
	}
	function t2_update( $widget, $patch, $extra = array() ) {
		return WPCMCP_Elementor_Write_Abilities::update_widget( $extra + array( 'page_id' => 5, 'widget_id' => $widget, 'settings_patch' => $patch, 'expected_modified_gmt' => '2026-01-01 00:00:00' ) );
	}
	function t2_update_refused( $label, $widget, $patch, $code ) {
		t2_setup();
		$raw = t2_raw();
		foreach ( array( true, false ) as $dry ) {
			$r = t2_update( $widget, $patch, array( 'dry_run' => $dry ) );
			check( "$label (dry_run " . (int) $dry . "): $code", $code === code( $r ), $r );
		}
		check( "$label: nothing changed", $raw === t2_raw() );
	}

	const T2_BLOCKED = 'wpcmcp_elementor_setting_blocked';
	const T2_INVALID = 'wpcmcp_elementor_setting_invalid';
	const T2_UNKNOWN = 'wpcmcp_elementor_setting_not_present';

	/* ---- Sections and columns. ---- */
	t2_setup();
	$r = t2_apply( array(
		t2_up( 'sec0001', array( 'layout' => 'full_width', 'gap' => 'no', 'structure' => '21', 'background_background' => 'classic', 'background_color' => '#112233', 'margin_tablet' => array( 'unit' => 'em', 'top' => '2' ), 'hide_mobile' => 'hidden-mobile', 'css_classes' => 'hero dark-1' ), array( 'padding' ) ),
		t2_up( 'col0001', array( 'padding' => array( 'unit' => 'px', 'top' => '10' ), '_inline_size_tablet' => 50, 'content_position' => 'center' ) ),
	) );
	check( 'a section and a column are updated', ! is_wp_error( $r ) && true === $r['applied'], $r );
	$sec = t2_find( 'sec0001' );
	$col = t2_find( 'col0001' );
	check( 'section settings are merged and unset', ! isset( $sec['settings']['padding'] ) && 'full_width' === $sec['settings']['layout'] && '21' === $sec['settings']['structure'] && 'hero dark-1' === $sec['settings']['css_classes'], $sec['settings'] );
	check( 'column keeps its other settings', 50 === $col['settings']['_column_size'] && 'selector{color:red}' === $col['settings']['custom_css'] && 50 === $col['settings']['_inline_size_tablet'], $col['settings'] );
	$want = t2_tree();
	check( 'children, order and hierarchy are identical', $want[0]['elements'][0]['elements'] === $col['elements'] && array( 'col0001', 'col0002' ) === array( $sec['elements'][0]['id'], $sec['elements'][1]['id'] ) && false === $sec['isInner'] );
	$r = t2_apply( array( t2_up( 'sec0001', array(), array( 'css_classes', 'margin_tablet' ) ) ) );
	$sec = t2_find( 'sec0001' );
	check( 'unset removes section keys', ! is_wp_error( $r ) && ! isset( $sec['settings']['css_classes'] ) && ! isset( $sec['settings']['margin_tablet'] ), $r );
	t2_setup();
	$r = t2_apply( array( t2_up( 'col0002', array( 'css_classes' => 'side' ) ), array( 'op' => 'add', 'parent_id' => 'col0002', 'position' => 0, 'element' => array( 'type' => 'heading', 'settings' => array( 'title' => 'Added' ) ) ) ) );
	check( 'a column can be updated and filled in one batch', ! is_wp_error( $r ), $r );

	foreach ( array(
		'unknown section key'          => array( array( 'bogus' => 'x' ), T2_BLOCKED ),
		'custom css'                   => array( array( 'custom_css' => 'a{}' ), T2_BLOCKED ),
		'unknown responsive suffix'    => array( array( 'padding_huge' => array() ), T2_BLOCKED ),
		'suffix on a fixed key'        => array( array( 'layout_mobile' => 'boxed' ), T2_BLOCKED ),
		'bad enum'                     => array( array( 'gap' => 'huge' ), T2_INVALID ),
		'unbounded spacing'            => array( array( 'padding' => array( 'unit' => 'px', 'top' => '999999' ) ), T2_INVALID ),
		'bad unit'                     => array( array( 'padding' => array( 'unit' => 'ex', 'top' => '1' ) ), T2_INVALID ),
		'merged value out of range'    => array( array( 'padding' => array( 'unit' => 'em' ) ), T2_INVALID ),
		'structure of another count'   => array( array( 'structure' => '30' ), T2_INVALID ),
		'unknown structure preset'     => array( array( 'structure' => '29' ), T2_INVALID ),
		'class with a quote'           => array( array( 'css_classes' => 'a" onload' ), T2_INVALID ),
		'css injection as color'       => array( array( 'background_color' => 'red;}body{x:y' ), T2_INVALID ),
		'nested script'                => array( array( 'background_image' => array( 'url' => '<script>x</script>' ) ), 'wpcmcp_elementor_setting_unsafe' ),
		'executable background url'    => array( array( 'background_image' => array( 'id' => '', 'url' => 'javascript:alert(1)' ) ), 'wpcmcp_elementor_setting_unsafe' ),
		'media that is no attachment'  => array( array( 'background_image' => array( 'id' => 5, 'url' => '' ) ), T2_BLOCKED ),
	) as $label => $case ) {
		t2_refused( $label, array( t2_up( 'sec0001', $case[0] ) ), $case[1] );
	}
	t2_refused( 'unknown unset key', array( t2_up( 'col0001', array(), array( 'custom_css' ) ) ), T2_BLOCKED );
	t2_refused( 'section add', array( array( 'op' => 'add', 'parent_id' => 'document', 'position' => 0, 'element' => array( 'type' => 'section' ) ) ), 'wpcmcp_elementor_parent_invalid' );

	// A patch that sets only one part of a stored media value is checked against the merged value.
	t2_setup();
	wps_post( 20, array( 'post_type' => 'attachment' ) );
	$r = t2_apply( array( t2_up( 'sec0001', array( 'background_image' => array( 'id' => 20, 'url' => 'https://example.test/a.jpg' ) ) ) ) );
	$r = t2_apply( array( t2_up( 'sec0001', array( 'background_image' => array( 'id' => 20 ) ) ) ) );
	check( 'the ID of a stored background image can be set alone', ! is_wp_error( $r ), $r );
	$r = t2_apply( array( t2_up( 'sec0001', array( 'background_image' => array( 'id' => 5 ) ) ) ) );
	check( 'but not to a post that is no attachment', 'wpcmcp_elementor_setting_blocked' === code( $r ), $r );

	// check_tree() itself accepts only settings changes of a legacy element.
	t2_setup();
	$old = t2_tree();
	$new = $old; $new[0]['settings']['gap'] = 'no';
	check( 'check_tree accepts a section settings change', true === WPCMCP_Elementor_Policy::check_tree( $new, $old ) );
	foreach ( array( 'isInner' => true, 'elType' => 'column' ) as $key => $value ) {
		$bad = $new; $bad[0][ $key ] = $value;
		check( "check_tree refuses a changed $key", is_wp_error( WPCMCP_Elementor_Policy::check_tree( $bad, $old ) ) );
	}
	$bad = $new; $bad[0]['elements'][] = t2_widget( 'new0001', 'heading' );
	check( 'check_tree refuses a widget directly in a section', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $bad, $old ) ) );
	$bad = $old; $bad[] = t2_el( 'sec0009', 'section' );
	check( 'check_tree refuses a new section', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $bad, $old ) ) );

	/* ---- New keys on widgets through elementor-update-widget. ---- */
	t2_setup();
	$r = t2_update( 'head001', array( 'header_size' => 'h3', 'title_color' => '#abc', 'link' => array( 'url' => 'https://example.test/a', 'is_external' => 'on' ) ) );
	$head = t2_find( 'head001' );
	check( 'known new keys are saved', ! is_wp_error( $r ) && 'h3' === $head['settings']['header_size'] && '#abc' === $head['settings']['title_color'] && 'Old' === $head['settings']['title'], $r );
	check( 'untouched script and iframe siblings stay byte for byte', T2_HTML === t2_find( 'html001' )['settings']['html'] && T2_HTML === $head['settings']['note'] && T2_HTML === t2_find( 'nav0001' )['settings']['addon_html'] );

	t2_update_refused( 'unknown new key', 'head001', array( 'bogus' => 'x' ), T2_UNKNOWN );
	t2_update_refused( 'code control', 'head001', array( 'blob' => 'x' ), T2_UNKNOWN );
	t2_update_refused( 'repeater without validator', 'head001', array( 'rows' => array( array( 'a' => 'b' ) ) ), T2_UNKNOWN );
	t2_update_refused( 'new key on an embed widget', 'html001', array( 'subtitle' => 'x' ), T2_UNKNOWN );
	t2_update_refused( 'bad new enum', 'head001', array( 'header_size' => 'script' ), T2_INVALID );
	t2_update_refused( 'new script', 'head001', array( 'subtitle' => '<script>x</script>' ), 'wpcmcp_elementor_setting_unsafe' );
	t2_update_refused( 'new iframe', 'head001', array( 'subtitle' => '<iframe src="x"></iframe>' ), 'wpcmcp_elementor_setting_unsafe' );
	t2_update_refused( 'new event handler', 'head001', array( 'subtitle' => '<img onerror=x>' ), 'wpcmcp_elementor_setting_unsafe' );
	t2_update_refused( 'new executable url', 'head001', array( 'link' => array( 'url' => 'vbscript:x' ) ), T2_BLOCKED );
	t2_update_refused( 'custom attributes in a url', 'head001', array( 'link' => array( 'url' => '', 'custom_attributes' => 'onclick|x' ) ), T2_BLOCKED );

	/* ---- nav-menu: schema and both write paths agree. ---- */
	t2_setup();
	$list = call( 'elementor-widget-schema', array() );
	$flags = array();
	foreach ( is_wp_error( $list ) ? array() : $list['widgets'] as $w ) { $flags[ $w['name'] ] = $w['writable']; }
	check( 'nav-menu is writable and embed widgets are not', ! empty( $flags['nav-menu'] ) && false === $flags['html'], $flags );
	$detail = call( 'elementor-widget-schema', array( 'names' => array( 'nav-menu' ), 'include_advanced' => true ) );
	$keys = is_wp_error( $detail ) ? array() : array_column( $detail['widgets'][0]['controls'], 'key' );
	check( 'schema lists the reviewed controls only', in_array( 'menu', $keys, true ) && in_array( 'color_menu_item', $keys, true ) && in_array( '_padding', $keys, true ) && ! in_array( 'addon_html', $keys, true ), $keys );
	$patch = array( 'menu' => 'footer', 'layout' => 'vertical', 'align_items_mobile' => 'center', 'pointer' => 'framed', 'dropdown' => 'tablet', 'color_menu_item' => 'rgba(0,0,0,0.5)', 'menu_typography_typography' => 'custom', 'menu_typography_font_size' => array( 'unit' => 'px', 'size' => 18 ), 'menu_typography_font_weight' => '700', 'padding_horizontal_menu_item' => array( 'unit' => 'px', 'size' => 12 ) );
	foreach ( $keys as $key ) {
		check( "schema key $key has a writer rule", null !== WPCMCP_Elementor_Policy::control_rule( 'nav-menu', $key ), $key );
	}
	if ( ! is_wp_error( $detail ) ) {
		check( 'the schema example passes the writer', ! is_wp_error( WPCMCP_Elementor_Policy::check_settings( 'nav-menu', $detail['widgets'][0]['example'] ) ), $detail['widgets'][0]['example'] );
	}
	$r = t2_update( 'nav0001', $patch );
	check( 'update-widget writes nav-menu', ! is_wp_error( $r ) && 'footer' === t2_find( 'nav0001' )['settings']['menu'] && T2_HTML === t2_find( 'nav0001' )['settings']['addon_html'], $r );
	t2_setup();
	$r = t2_apply( array( t2_up( 'nav0001', $patch ) ) );
	check( 'elementor-edit writes nav-menu', ! is_wp_error( $r ) && 'vertical' === t2_find( 'nav0001' )['settings']['layout'] && T2_HTML === t2_find( 'html001' )['settings']['html'] && T2_HTML === t2_find( 'nav0001' )['settings']['addon_html'], $r );

	foreach ( array(
		'menu that does not exist'  => array( array( 'menu' => 'gone' ), T2_INVALID ),
		'bad responsive value'      => array( array( 'align_items_mobile' => 'diagonal' ), T2_INVALID ),
		'bad color'                 => array( array( 'color_menu_item' => 'expression(1)' ), T2_INVALID ),
		'option that the installed widget lacks' => array( array( 'pointer' => 'double-line' ), T2_INVALID ),
		'unbounded font size'       => array( array( 'menu_typography_font_size' => array( 'unit' => 'px', 'size' => 100000 ) ), T2_INVALID ),
	) as $label => $case ) {
		t2_refused( "edit: $label", array( t2_up( 'nav0001', $case[0] ) ), $case[1] );
		t2_update_refused( "update-widget: $label", 'nav0001', $case[0], $case[1] );
	}
	t2_refused( 'edit: unreviewed nav-menu key', array( t2_up( 'nav0001', array( 'addon_html' => 'x' ) ) ), T2_BLOCKED );
	t2_update_refused( 'update-widget: unreviewed new nav-menu key', 'nav0001', array( 'bogus' => 'x' ), T2_UNKNOWN );
	t2_setup();
	unset( \Elementor\Plugin::$instance->widgets_manager->widgets['nav-menu'] );
	check( 'nav-menu is not writable when it is not installed', false === WPCMCP_Elementor_Policy::widget_allowed( 'nav-menu' ) );
	t2_setup();
	add_filter( 'wpcmcp_elementor_allowed_widgets', static function () { return array( 'heading' ); } );
	check( 'the site filter can remove nav-menu', false === WPCMCP_Elementor_Policy::widget_allowed( 'nav-menu' ) );
	remove_all_filters( 'wpcmcp_elementor_allowed_widgets' );

	/* ---- Rollback after a failed verification. ---- */
	$doc = t2_setup(); $before = t2_raw(); $doc->mode = 'side';
	$r = t2_apply( array( t2_up( 'sec0001', array( 'gap' => 'wide' ) ) ) );
	check( 'edit: a failed verification restores the tree and template', 'wpcmcp_write_failed' === code( $r ) && json_decode( $before, true ) === json_decode( t2_raw(), true ) && 'elementor_canvas' === get_post_meta( 5, '_wp_page_template', true ), $r );
	t2_setup(); $before = t2_raw(); $once = false;
	\Elementor\Core\Files\CSS\Post::$hook = static function ( $id ) use ( &$once ) {
		if ( ! $once ) { $once = true; update_post_meta( $id, '_elementor_data', wp_slash( '[]' ) ); }
	};
	$r = t2_update( 'nav0001', array( 'layout' => 'dropdown' ) );
	check( 'update-widget: a failed verification restores the exact tree', 'wpcmcp_elementor_verification_failed' === code( $r ) && true === err( $r, 'rollback_success' ) && $before === t2_raw(), $r );

	finish();
}
