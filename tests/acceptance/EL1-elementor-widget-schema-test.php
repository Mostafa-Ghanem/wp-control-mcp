<?php
/** EL1: elementor-widget-schema: one discovery tool. Task: docs/tasks/EL1.md */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $widgets_manager;
		public $elements_manager;
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	/** Stub widget implementing the Elementor Widget_Base / Controls_Stack surface used by EL1. */
	class EL1_Stub_Widget {
		private $name;
		private $title;
		private $categories;
		private $controls;
		private $throw_controls;

		public function __construct( $name, $title, $categories = array( 'basic' ), $controls = array(), $throw_controls = false ) {
			$this->name           = $name;
			$this->title          = $title;
			$this->categories     = $categories;
			$this->controls       = $controls;
			$this->throw_controls = $throw_controls;
		}

		public function get_name() {
			return $this->name;
		}

		public function get_title() {
			return $this->title;
		}

		public function get_categories() {
			return $this->categories;
		}

		public function get_controls() {
			if ( $this->throw_controls ) {
				throw new RuntimeException( 'fatal at /var/www/secret/widget.php' );
			}
			return $this->controls;
		}
	}

	/** Stub Widgets_Manager matching Elementor 4.4.4 includes/managers/widgets.php. */
	class EL1_Widgets_Manager {
		public $widgets = array();

		public function get_widget_types( $widget_name = null ) {
			if ( null !== $widget_name ) {
				return isset( $this->widgets[ $widget_name ] ) ? $this->widgets[ $widget_name ] : null;
			}
			return $this->widgets;
		}
	}

	/** Stub Elements_Manager matching Elementor 4.4.4 elements_manager->get_element_types(). */
	class EL1_Elements_Manager {
		public $elements = array();

		public function get_element_types( $element_name = null ) {
			if ( null !== $element_name ) {
				return isset( $this->elements[ $element_name ] ) ? $this->elements[ $element_name ] : null;
			}
			return $this->elements;
		}
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );

	foreach ( array( 'elementor-document', 'elementor-widget-schema' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	manifest_check( 'elementor-widget-schema' );

	function el1_reset_elementor( $widgets = array(), $elements = array() ) {
		$wm           = new EL1_Widgets_Manager();
		$wm->widgets  = $widgets;
		$em           = new EL1_Elements_Manager();
		$em->elements = $elements;

		$plugin                   = new \Elementor\Plugin();
		$plugin->widgets_manager  = $wm;
		$plugin->elements_manager = $em;
		\Elementor\Plugin::$instance = $plugin;
	}

	function el1_heading_controls() {
		return array(
			'section_title'       => array( 'type' => 'section', 'tab' => 'content', 'label' => 'Title' ),
			'tabs_wrapper'        => array( 'type' => 'tabs', 'tab' => 'content' ),
			'tab_normal'          => array( 'type' => 'tab', 'tab' => 'content', 'label' => 'Normal' ),
			'heading_divider'     => array( 'type' => 'heading', 'tab' => 'content', 'label' => 'Subheading' ),
			'info_notice'         => array( 'type' => 'raw_html', 'tab' => 'content', 'raw' => '<div class="notice">Hi</div>' ),
			'old_notice'          => array( 'type' => 'deprecated_notice', 'tab' => 'content' ),
			'alert_box'           => array( 'type' => 'alert', 'tab' => 'content' ),
			'legacy_title'        => array( 'type' => 'text', 'tab' => 'content', 'label' => 'Legacy', 'deprecated' => true ),
			'title'               => array( 'type' => 'textarea', 'tab' => 'content', 'label' => '<b>عنوان "العنوان" \\ 1</b>', 'default' => 'مرحبا "بك" \\ <b>bold</b>' ),
			'header_size'         => array(
				'type'    => 'select',
				'tab'     => 'content',
				'label'   => 'HTML Tag',
				'options' => array( 'h1' => 'H1', 'h2' => 'H2', 'h3' => 'H3' ),
				'default' => 'h2',
			),
			'align'               => array(
				'type'          => 'choose',
				'tab'           => 'content',
				'label'         => 'Alignment',
				'is_responsive' => true,
				'options'       => array(
					'left'   => array( 'title' => 'Left', 'icon' => 'eicon-text-align-left' ),
					'center' => array( 'title' => 'Center', 'icon' => 'eicon-text-align-center' ),
				),
				'default'       => 'left',
			),
			'align_tablet'        => array( 'type' => 'choose', 'tab' => 'content', 'label' => 'Alignment', 'responsive' => array( 'max' => 'tablet' ) ),
			'align_mobile'        => array( 'type' => 'choose', 'tab' => 'content', 'label' => 'Alignment', 'responsive' => array( 'max' => 'mobile' ) ),
			'link'                => array( 'type' => 'url', 'tab' => 'content', 'label' => 'Link', 'default' => array( 'url' => '' ) ),
			'title_color'         => array( 'type' => 'color', 'tab' => 'style', 'label' => 'Text Color', 'default' => '#333333' ),
			'custom_css'          => array( 'type' => 'code', 'tab' => 'advanced', 'label' => 'Custom CSS' ),
			'__dynamic__'         => array( 'type' => 'text', 'tab' => 'content', 'label' => 'Dynamic' ),
			'__globals__'         => array( 'type' => 'text', 'tab' => 'style', 'label' => 'Globals' ),
			'custom_attributes'   => array( 'type' => 'textarea', 'tab' => 'advanced', 'label' => 'Custom Attributes' ),
			'widget_api_key'      => array( 'type' => 'text', 'tab' => 'content', 'label' => 'API Key' ),
			'_element_id'         => array( 'type' => 'text', 'tab' => 'advanced', 'label' => 'CSS ID' ),
		);
	}

	function el1_icon_list_controls() {
		return array(
			'section_icon' => array( 'type' => 'section', 'tab' => 'content', 'label' => 'Icon List' ),
			'icon_list'    => array(
				'type'    => 'repeater',
				'tab'     => 'content',
				'label'   => 'Items',
				'default' => array(
					array( 'text' => '<p>Default HTML item</p>', 'image' => array( 'url' => 'https://example.test/placeholder.png' ) ),
				),
				'fields'  => array(
					'text'          => array( 'name' => 'text', 'type' => 'text', 'label' => 'Text', 'default' => 'List Item #1' ),
					'selected_icon' => array(
						'name'    => 'selected_icon',
						'type'    => 'icons',
						'label'   => 'Icon',
						'default' => array( 'value' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>', 'library' => 'svg' ),
					),
					'link'          => array( 'name' => 'link', 'type' => 'url', 'label' => 'Link' ),
					'custom_css'    => array( 'name' => 'custom_css', 'type' => 'code', 'label' => 'Bad CSS' ),
					'nested_rep'    => array(
						'name'   => 'nested_rep',
						'type'   => 'repeater',
						'label'  => 'Nested',
						'fields' => array(
							'deep_field' => array( 'name' => 'deep_field', 'type' => 'text', 'label' => 'Too Deep' ),
						),
					),
				),
			),
			'space_between' => array( 'type' => 'slider', 'tab' => 'style', 'label' => 'Space Between', 'default' => array( 'size' => 10, 'unit' => 'px' ) ),
		);
	}

	function el1_image_box_controls() {
		return array(
			'image'            => array(
				'type'    => 'media',
				'tab'     => 'content',
				'label'   => 'Choose Image',
				'default' => array( 'id' => '', 'url' => 'https://example.test/wp-content/plugins/elementor/assets/images/placeholder.png' ),
			),
			'title_text'       => array( 'type' => 'text', 'tab' => 'content', 'label' => 'Title', 'default' => 'This is the heading' ),
			'description_text' => array( 'type' => 'textarea', 'tab' => 'content', 'label' => 'Description', 'default' => '<p>Lorem ipsum</p>' ),
			'position'         => array(
				'type'    => 'choose',
				'tab'     => 'content',
				'label'   => 'Image Position',
				'options' => array( 'left' => 'Left', 'top' => 'Top', 'right' => 'Right' ),
				'default' => 'top',
			),
		);
	}

	function el1_container_controls() {
		return array(
			'section_layout' => array( 'type' => 'section', 'tab' => 'layout', 'label' => 'Container' ),
			'content_width'  => array(
				'type'    => 'select',
				'tab'     => 'layout',
				'label'   => 'Content Width',
				'options' => array( 'boxed' => 'Boxed', 'full' => 'Full Width' ),
				'default' => 'boxed',
			),
			'flex_direction' => array(
				'type'          => 'choose',
				'tab'           => 'layout',
				'label'         => 'Direction',
				'is_responsive' => true,
				'options'       => array( 'row' => 'Row', 'column' => 'Column' ),
				'default'       => 'column',
			),
			'padding'        => array( 'type' => 'dimensions', 'tab' => 'advanced', 'label' => 'Padding' ),
		);
	}

	function el1_400_controls() {
		$controls = array();
		for ( $i = 1; $i <= 400; $i++ ) {
			$controls[ sprintf( 'field_%03d', $i ) ] = array(
				'type'    => 'text',
				'tab'     => 'content',
				'label'   => 'Control Label Number ' . $i . ' With Extra Descriptive Words',
				'default' => 'Default value for control number ' . $i,
			);
		}
		return $controls;
	}

	function el1_default_setup() {
		wps_reset();
		el1_reset_elementor(
			array(
				'heading'   => new EL1_Stub_Widget( 'heading', '<b>Heading</b>', array( 'basic' ), el1_heading_controls() ),
				'image-box' => new EL1_Stub_Widget( 'image-box', 'Image Box', array( 'basic' ), el1_image_box_controls() ),
				'icon-list' => new EL1_Stub_Widget( 'icon-list', 'Icon List', array( 'general' ), el1_icon_list_controls() ),
				'html'      => new EL1_Stub_Widget( 'html', 'HTML', array( 'general' ), array( 'html' => array( 'type' => 'code', 'tab' => 'content', 'label' => 'HTML Code' ) ) ),
				'form'      => new EL1_Stub_Widget( 'form', 'Form', array( 'pro-elements' ), array( 'form_name' => array( 'type' => 'text', 'tab' => 'content', 'label' => 'Form Name' ) ) ),
				'e-heading' => new EL1_Stub_Widget( 'e-heading', 'Atomic Heading', array( 'atomic-elements' ), array() ),
				'huge'      => new EL1_Stub_Widget( 'huge', 'Huge Widget', array( 'general' ), el1_400_controls() ),
				'broken'    => new EL1_Stub_Widget( 'broken', 'Broken Widget', array( 'general' ), array(), true ),
			),
			array(
				'container' => new EL1_Stub_Widget( 'container', 'Container', array( 'layout' ), el1_container_controls() ),
			)
		);
	}

	/* 1. Elementor inactive: wpcmcp_elementor_unavailable. */
	wps_reset();
	\Elementor\Plugin::$instance = null;
	$r = call( 'elementor-widget-schema' );
	check( 'Elementor inactive returns wpcmcp_elementor_unavailable', 'wpcmcp_elementor_unavailable' === code( $r ) && 503 === err( $r, 'status' ), $r );

	/* 2. Permission check: without edit_pages refused. */
	el1_default_setup();
	$GLOBALS['wps']['caps'] = array( 'read' );
	check( 'user without edit_pages is refused', 'ability_invalid_permissions' === code( call( 'elementor-widget-schema' ) ) );

	/* 3. List mode: known widgets, right writable flag, container included, atomic e-* has use hint, search works. */
	el1_default_setup();
	$list = call( 'elementor-widget-schema' );
	check( 'list mode succeeds', ! is_wp_error( $list ) && 'list' === $list['mode'] && is_array( $list['widgets'] ), $list );
	$by_name = array();
	foreach ( is_array( $list ) && isset( $list['widgets'] ) ? $list['widgets'] : array() as $item ) {
		$by_name[ $item['name'] ] = $item;
	}
	check( 'list includes container with writable true', isset( $by_name['container'] ) && true === $by_name['container']['writable'], isset( $by_name['container'] ) ? $by_name['container'] : null );
	check( 'list includes heading with writable true and stripped title', isset( $by_name['heading'] ) && true === $by_name['heading']['writable'] && 'Heading' === $by_name['heading']['title'], isset( $by_name['heading'] ) ? $by_name['heading'] : null );
	check( 'list marks html and form writable false', isset( $by_name['html'], $by_name['form'] ) && false === $by_name['html']['writable'] && false === $by_name['form']['writable'] );
	check(
		'list marks atomic e-heading writable false with use hint',
		isset( $by_name['e-heading'] ) && false === $by_name['e-heading']['writable'] && isset( $by_name['e-heading']['use'] ) && 'elementor/get-widget-schemas' === $by_name['e-heading']['use'],
		isset( $by_name['e-heading'] ) ? $by_name['e-heading'] : null
	);

	$filtered = call( 'elementor-widget-schema', array( 'search' => 'image' ) );
	$f_names  = is_array( $filtered ) && isset( $filtered['widgets'] ) ? array_column( $filtered['widgets'], 'name' ) : array();
	check( 'search filters list mode', array( 'image-box' ) === $f_names, $f_names );

	/* 4. Unknown name: in not_found, others still answered. */
	$detail = call( 'elementor-widget-schema', array( 'names' => array( 'heading', 'does-not-exist', 'container' ) ) );
	check( 'detail mode with unknown name succeeds', ! is_wp_error( $detail ) && 'detail' === $detail['mode'], $detail );
	check( 'unknown name reported in not_found', array( 'does-not-exist' ) === $detail['not_found'], $detail['not_found'] );
	$d_by_name = array();
	foreach ( $detail['widgets'] as $w ) {
		$d_by_name[ $w['name'] ] = $w;
	}
	check( 'known widgets still answered alongside unknown', isset( $d_by_name['heading'], $d_by_name['container'] ), array_keys( $d_by_name ) );

	/* 5. Content controls, responsive flag, no style without include_advanced, blocked/structural/deprecated omitted. */
	$h_controls = array();
	foreach ( $d_by_name['heading']['controls'] as $c ) {
		$h_controls[ $c['key'] ] = $c;
	}
	check( 'heading includes content controls title, header_size, align, link', isset( $h_controls['title'], $h_controls['header_size'], $h_controls['align'], $h_controls['link'] ), array_keys( $h_controls ) );
	check( 'heading omits structural, notice, deprecated, style, and responsive duplicates', ! isset( $h_controls['section_title'], $h_controls['tabs_wrapper'], $h_controls['tab_normal'], $h_controls['heading_divider'], $h_controls['info_notice'], $h_controls['old_notice'], $h_controls['alert_box'], $h_controls['legacy_title'], $h_controls['title_color'], $h_controls['align_tablet'], $h_controls['align_mobile'] ), array_keys( $h_controls ) );
	check( 'align control is marked responsive true with normalized options', true === $h_controls['align']['responsive'] && array( 'left' => 'Left', 'center' => 'Center' ) === $h_controls['align']['options'], $h_controls['align'] );
	check( 'Arabic, quotes, backslashes preserved and HTML stripped in label/default', false !== strpos( $h_controls['title']['label'], 'عنوان' ) && false === strpos( $h_controls['title']['label'], '<b>' ) && false === strpos( $h_controls['title']['default'], '<b>' ), $h_controls['title'] );

	/* 6. Blocked keys (custom_css, __dynamic__, __globals__, custom_attributes, widget_api_key) are never listed, even with include_advanced. */
	$adv = call( 'elementor-widget-schema', array( 'names' => array( 'heading' ), 'include_advanced' => true ) );
	$adv_keys = array_column( $adv['widgets'][0]['controls'], 'key' );
	check( 'include_advanced includes style control title_color', in_array( 'title_color', $adv_keys, true ), $adv_keys );
	check(
		'blocked keys custom_css, __dynamic__, __globals__, custom_attributes, widget_api_key never listed',
		! in_array( 'custom_css', $adv_keys, true )
			&& ! in_array( '__dynamic__', $adv_keys, true )
			&& ! in_array( '__globals__', $adv_keys, true )
			&& ! in_array( 'custom_attributes', $adv_keys, true )
			&& ! in_array( 'widget_api_key', $adv_keys, true ),
		$adv_keys
	);

	/* 7. Repeater fields one level deep, no SVG/HTML/default images, and every example passes WPCMCP_Elementor_Policy::check_settings(). */
	$multi = call( 'elementor-widget-schema', array( 'names' => array( 'heading', 'image-box', 'icon-list', 'container', 'e-heading' ) ) );
	$multi_json = wp_json_encode( $multi );
	check( 'no SVG markup or placeholder image URL in answer', false === strpos( $multi_json, '<svg' ) && false === strpos( $multi_json, 'placeholder.png' ) && false === strpos( $multi_json, '<p>' ), $multi_json );

	$m_by_name = array();
	foreach ( $multi['widgets'] as $w ) {
		$m_by_name[ $w['name'] ] = $w;
		$checked = WPCMCP_Elementor_Policy::check_settings( $w['name'], $w['example'] );
		check( 'example for ' . $w['name'] . ' passes WPCMCP_Elementor_Policy::check_settings()', ! is_wp_error( $checked ), $checked );
	}
	$rep_ctrl = null;
	foreach ( $m_by_name['icon-list']['controls'] as $c ) {
		if ( 'icon_list' === $c['key'] ) {
			$rep_ctrl = $c;
		}
	}
	$rep_fields = array();
	foreach ( isset( $rep_ctrl['fields'] ) ? $rep_ctrl['fields'] : array() as $f ) {
		$rep_fields[ $f['key'] ] = $f;
	}
	check( 'repeater includes 1-level fields and omits blocked custom_css', isset( $rep_fields['text'], $rep_fields['link'] ) && ! isset( $rep_fields['custom_css'] ), $rep_fields );
	check( 'nested repeater does not recurse past 1 level', ! isset( $rep_fields['nested_rep']['fields'] ), isset( $rep_fields['nested_rep'] ) ? $rep_fields['nested_rep'] : null );

	/* 8. 11 names: refused. */
	$eleven = array( 'w1', 'w2', 'w3', 'w4', 'w5', 'w6', 'w7', 'w8', 'w9', 'w10', 'w11' );
	$r11    = call( 'elementor-widget-schema', array( 'names' => $eleven ) );
	check( '11 names refused', is_wp_error( $r11 ) && 400 === err( $r11, 'status' ), $r11 );

	/* 9. A widget with 400 controls: under 16 KB limit, truncated true, omitted_keys named. */
	$huge_res   = call( 'elementor-widget-schema', array( 'names' => array( 'huge' ) ) );
	$huge_entry = is_array( $huge_res ) && isset( $huge_res['widgets'][0] ) ? $huge_res['widgets'][0] : array();
	$huge_bytes = strlen( (string) wp_json_encode( $huge_entry ) );
	check( '400-control widget stays under 16 KB', $huge_bytes <= 16384, $huge_bytes );
	check( '400-control widget sets truncated true and names omitted_keys', true === $huge_entry['truncated'] && true === $huge_res['truncated'] && ! empty( $huge_entry['omitted_keys'] ), array( 'truncated' => $huge_entry['truncated'], 'omitted_count' => count( $huge_entry['omitted_keys'] ) ) );

	/* 10. Multiple huge widgets stay under 48 KB total answer limit. */
	$many_widgets = array();
	$many_names   = array();
	for ( $i = 1; $i <= 5; $i++ ) {
		$wn                  = 'huge-' . $i;
		$many_names[]        = $wn;
		$many_widgets[ $wn ] = new EL1_Stub_Widget( $wn, 'Huge ' . $i, array( 'general' ), el1_400_controls() );
	}
	el1_reset_elementor( $many_widgets, array() );
	$big_res   = call( 'elementor-widget-schema', array( 'names' => $many_names ) );
	$big_bytes = strlen( (string) wp_json_encode( $big_res ) );
	check( '5 huge widgets stay under 48 KB total answer limit', ! is_wp_error( $big_res ) && $big_bytes <= 49152 && true === $big_res['truncated'], $big_bytes );

	/* 11. A widget whose get_controls() throws: reported for that widget only, no path/exception leak. */
	el1_default_setup();
	$err_res = call( 'elementor-widget-schema', array( 'names' => array( 'broken', 'heading' ) ) );
	check( 'throwing widget does not fail the whole call', ! is_wp_error( $err_res ) && 2 === count( $err_res['widgets'] ), $err_res );
	$e_by_name = array();
	foreach ( $err_res['widgets'] as $w ) {
		$e_by_name[ $w['name'] ] = $w;
	}
	check( 'throwing widget reports error without leaking exception details', ! empty( $e_by_name['broken']['error'] ) && false === strpos( $e_by_name['broken']['error'], '/var/www/secret' ), $e_by_name['broken'] );
	check( 'sibling widget still has controls when another widget throws', ! empty( $e_by_name['heading']['controls'] ) && empty( $e_by_name['heading']['error'] ), $e_by_name['heading'] );

	finish();
}
