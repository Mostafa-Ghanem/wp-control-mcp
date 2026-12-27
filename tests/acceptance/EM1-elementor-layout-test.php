<?php
/**
 * EM1: Site-matched Elementor page creation (template: auto), WPCMCP_Elementor_Layout::detect(),
 * and site-context-get layout hints strictly under 2048 bytes.
 */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $elements_manager;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $fail    = false;
		public static $updated = array();
		private $post_id;
		public static function create( $post_id ) { return new self( $post_id ); }
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public function update() {
			if ( self::$fail ) {
				throw new \RuntimeException( 'css update failed' );
			}
			self::$updated[] = $this->post_id;
		}
		public function delete() {}
	}
}

namespace Elementor\Core\Settings {
	class Page_Stub {
		public function save_settings( array $settings, $id = 0 ) {
			if ( $settings ) {
				\update_post_meta( $id, '_elementor_page_settings', \wp_slash( $settings ) );
			} else {
				\delete_post_meta( $id, '_elementor_page_settings' );
			}
		}
	}
	class Manager {
		public static $page;
		public static function get_settings_managers( $name ) { return self::$page; }
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	$scenario = isset( $argv[1] ) ? $argv[1] : '';
	if ( 'with-wpml' === $scenario ) {
		define( 'ICL_SITEPRESS_VERSION', '4.7.0' );
	}
	if ( 'no-elementor' !== $scenario && ! defined( 'ELEMENTOR_VERSION' ) ) {
		define( 'ELEMENTOR_VERSION', '4.4.4' );
	}

	function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
	function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return (string) $value; }
	function wp_encode_emoji( $s ) { return (string) $s; }
	function sanitize_title( $s ) {
		return trim( preg_replace( '/[^a-z0-9%_]+/', '-', strtolower( preg_replace_callback( '/[^\x00-\x7F]/', static function ( $m ) { return rawurlencode( $m[0] ); }, wp_unslash( (string) $s ) ) ) ), '-' );
	}
	function wp_get_post_revisions( $id, $args = array() ) { return array(); }
	function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => array( 'grenada_mcp_service' ) ); }

	$GLOBALS['em1_bloginfo'] = array(
		'name'    => 'Layout Site',
		'version' => '6.9.2',
	);
	$GLOBALS['em1_locale']  = 'en_US';
	$GLOBALS['em1_plugins'] = array();
	$GLOBALS['em1_theme']   = array(
		'name'           => 'Twenty Twenty-Five',
		'stylesheet'     => 'twentytwentyfive',
		'template'       => 'twentytwentyfive',
		'parent'         => null,
		'page_templates' => array(),
	);

	function get_bloginfo( $show = '' ) { return isset( $GLOBALS['em1_bloginfo'][ $show ] ) ? $GLOBALS['em1_bloginfo'][ $show ] : ''; }
	function get_locale() { return $GLOBALS['em1_locale']; }
	function get_plugins() { return $GLOBALS['em1_plugins']; }

	class EM1_Fake_Theme {
		private $name;
		private $stylesheet;
		private $template;
		private $parent_obj;
		private $page_templates;

		public function __construct( $name, $stylesheet, $template, $parent_obj = false, $page_templates = array() ) {
			$this->name           = $name;
			$this->stylesheet     = $stylesheet;
			$this->template       = $template;
			$this->parent_obj     = $parent_obj;
			$this->page_templates = $page_templates;
		}
		public function get( $header ) { return 'Name' === $header ? $this->name : ''; }
		public function get_stylesheet() { return $this->stylesheet; }
		public function get_template() { return $this->template; }
		public function parent() { return $this->parent_obj; }
		public function get_page_templates( $post = null, $post_type = 'page' ) { return $this->page_templates; }
	}

	function wp_get_theme() {
		$t      = $GLOBALS['em1_theme'];
		$parent = ! empty( $t['parent'] )
			? new EM1_Fake_Theme( $t['parent']['name'], $t['parent']['slug'], $t['parent']['slug'], false, array() )
			: false;
		return new EM1_Fake_Theme( $t['name'], $t['stylesheet'], $t['template'], $parent, $t['page_templates'] );
	}

	class EM1_Document {
		public static $fail_save  = false;
		public static $save_calls = array();
		public $id;
		public $editable = true;

		public function __construct( $id ) { $this->id = (int) $id; }
		public function is_built_with_elementor() { return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true ); }
		public function is_editable_by_current_user() { return $this->editable && current_user_can( 'edit_post', $this->id ); }
		public function get_newer_autosave() { return false; }
		public function get_edit_url() { return admin_url( 'post.php?post=' . $this->id . '&action=elementor' ); }
		public function set_is_built_with_elementor( $is_built ) {
			if ( $is_built ) {
				update_post_meta( $this->id, '_elementor_edit_mode', 'builder' );
			} else {
				delete_post_meta( $this->id, '_elementor_edit_mode' );
			}
			return $this;
		}
		public function get_elements_data() {
			$data = json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true );
			return is_array( $data ) ? $data : array();
		}
		public function save( $data ) {
			self::$save_calls[] = array( 'id' => $this->id, 'data' => $data );
			if ( self::$fail_save ) {
				return false;
			}
			if ( ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
				$settings = $data['settings'];
				$tpl      = isset( $settings['template'] ) && '' !== (string) $settings['template'] ? (string) $settings['template'] : 'default';
				update_post_meta( $this->id, '_wp_page_template', $tpl );
				$stored_settings = $settings;
				unset( $stored_settings['template'] );
				if ( $stored_settings ) {
					update_post_meta( $this->id, '_elementor_page_settings', wp_slash( $stored_settings ) );
				}
			}
			if ( array_key_exists( 'elements', $data ) ) {
				update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $data['elements'] ) ) );
			}
			update_post_meta( $this->id, '_elementor_template_type', 'wp-page' );
			update_post_meta( $this->id, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '4.4.4' );
			wp_update_post( array( 'ID' => $this->id ) );
			return true;
		}
	}

	class EM1_Documents {
		public $docs = array();
		public function get( $id ) {
			$id = (int) $id;
			if ( ! get_post( $id ) ) {
				return false;
			}
			if ( ! isset( $this->docs[ $id ] ) ) {
				$this->docs[ $id ] = new EM1_Document( $id );
			}
			return $this->docs[ $id ];
		}
	}

	class EM1_Elements_Manager {
		public $types = array();
		public function get_element_types( $name = null ) { return isset( $this->types[ $name ] ) ? $this->types[ $name ] : null; }
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	need( 'modules/elementor-page-create/class-wpcmcp-elementor-layout.php' );
	foreach ( array( 'checkpoint-info', 'guardrails', 'elementor-document', 'elementor-edit', 'elementor-page-create', 'site-context' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	function em1_reset() {
		wps_reset();
		unset( $GLOBALS['wps_home'] );
		register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true ) );
		register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
		\Elementor\Core\Files\CSS\Post::$fail    = false;
		\Elementor\Core\Files\CSS\Post::$updated = array();
		\Elementor\Core\Settings\Manager::$page  = new \Elementor\Core\Settings\Page_Stub();
		\Elementor\Plugin::$instance             = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents  = new EM1_Documents();
		\Elementor\Plugin::$instance->elements_manager = new EM1_Elements_Manager();
		\Elementor\Plugin::$instance->elements_manager->types['container'] = new stdClass();
		EM1_Document::$fail_save  = false;
		EM1_Document::$save_calls = array();
		$GLOBALS['em1_bloginfo']  = array( 'name' => 'Layout Site', 'version' => '6.9.2' );
		$GLOBALS['em1_locale']    = 'en_US';
		$GLOBALS['em1_plugins']   = array();
		$GLOBALS['em1_theme']     = array(
			'name'           => 'Twenty Twenty-Five',
			'stylesheet'     => 'twentytwentyfive',
			'template'       => 'twentytwentyfive',
			'parent'         => null,
			'page_templates' => array(),
		);
		$GLOBALS['em1_wpml_langs'] = array();
	}

	function em1_seed_builder_page( $id, $template = '', $opts = array() ) {
		$status   = isset( $opts['status'] ) ? $opts['status'] : 'publish';
		$password = isset( $opts['password'] ) ? $opts['password'] : '';
		wps_post( $id, array(
			'post_type'     => 'page',
			'post_status'   => $status,
			'post_title'    => "Builder Page $id",
			'post_password' => $password,
		) );
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		if ( '' !== $template ) {
			update_post_meta( $id, '_wp_page_template', $template );
		}
		if ( isset( $opts['elements'] ) ) {
			update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $opts['elements'] ) ) );
		}
		if ( isset( $opts['meta'] ) && is_array( $opts['meta'] ) ) {
			foreach ( $opts['meta'] as $k => $v ) {
				update_post_meta( $id, $k, wp_slash( $v ) );
			}
		}
		if ( isset( $opts['lang'] ) ) {
			$GLOBALS['em1_wpml_langs'][ $id ] = array(
				'trid'                 => $id + 900,
				'language_code'        => $opts['lang'],
				'source_language_code' => null,
			);
		}
	}

	function em1_create_confirmed( $args ) {
		$dry = call( 'elementor-page-create', $args + array( 'dry_run' => true ) );
		if ( is_wp_error( $dry ) ) {
			return $dry;
		}
		return call( 'elementor-page-create', $args + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}

	function em1_page_ids() {
		$ids = array();
		foreach ( $GLOBALS['wps']['posts'] as $p ) {
			if ( 'page' === $p->post_type ) {
				$ids[] = (int) $p->ID;
			}
		}
		sort( $ids );
		return $ids;
	}

	/* ---- Child scenario: Elementor inactive. ---- */
	if ( 'no-elementor' === $scenario ) {
		em1_reset();
		\Elementor\Plugin::$instance = null;
		$d = WPCMCP_Elementor_Layout::detect();
		check( 'inactive Elementor detect() returns unknown mode and default template', 'default' === $d['template'] && 'default' === $d['template_source'] && 'unknown' === $d['mode'] && false === $d['containers_active'] && array() === $d['astra_meta'], $d );
		$ctx = call( 'site-context-get' );
		check( 'inactive Elementor site-context-get returns elementor null', ! is_wp_error( $ctx ) && null === $ctx['elementor'], $ctx );
		finish();
	}

	/* ---- Child scenario: WPML active. ---- */
	if ( 'with-wpml' === $scenario ) {
		$wpml_switched = false;
		add_action( 'wpml_switch_language', static function () use ( &$wpml_switched ) { $wpml_switched = true; } );
		add_filter( 'wpml_active_languages', static function () {
			return array(
				'en' => array( 'language_code' => 'en', 'native_name' => 'English' ),
				'ar' => array( 'language_code' => 'ar', 'native_name' => 'العربية' ),
				'fr' => array( 'language_code' => 'fr', 'native_name' => 'Français' ),
			);
		}, 10, 2 );
		add_filter( 'wpml_element_type', static function ( $t ) { return 'post_' . $t; } );
		add_action( 'wpml_set_element_language_details', static function ( $args ) {
			$GLOBALS['em1_wpml_langs'][ (int) $args['element_id'] ] = array(
				'trid'                 => (int) $args['element_id'] + 900,
				'language_code'        => (string) $args['language_code'],
				'source_language_code' => $args['source_language_code'],
			);
		} );
		add_filter( 'wpml_element_language_details', static function ( $v, $args ) {
			$id = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
			return isset( $GLOBALS['em1_wpml_langs'][ $id ] ) ? $GLOBALS['em1_wpml_langs'][ $id ] : null;
		}, 10, 2 );

		em1_reset();
		// 4 English pages use elementor_canvas; 3 Arabic pages use elementor_header_footer; 1 French page uses default.
		for ( $i = 1; $i <= 4; $i++ ) {
			em1_seed_builder_page( 100 + $i, 'elementor_canvas', array( 'lang' => 'en' ) );
		}
		for ( $i = 1; $i <= 3; $i++ ) {
			em1_seed_builder_page( 200 + $i, 'elementor_header_footer', array( 'lang' => 'ar' ) );
		}
		em1_seed_builder_page( 301, 'default', array( 'lang' => 'fr' ) );

		$ar = WPCMCP_Elementor_Layout::detect( 'ar' );
		check( 'WPML detect(ar) uses Arabic convention', 'elementor_header_footer' === $ar['template'] && 'site_pages' === $ar['template_source'] && 'ar' === $ar['language'], $ar );
		check( 'WPML detect(ar) never switches global language', false === $wpml_switched );

		// French has only 1 page (< 3), so it falls back to sitewide (4 canvas out of 8? Wait: 4/8 is tie -> add 1 more en page for 5/9 majority).
		em1_seed_builder_page( 105, 'elementor_canvas', array( 'lang' => 'en' ) );
		$fr = WPCMCP_Elementor_Layout::detect( 'fr' );
		check( 'WPML detect(fr) sparse language falls back to sitewide convention', 'elementor_canvas' === $fr['template'] && 'site_pages' === $fr['template_source'] && '' === $fr['language'], $fr );
		check( 'WPML fallback never switches global language', false === $wpml_switched );

		// Creating an Arabic page with omitted template picks Arabic convention (elementor_header_footer).
		$created = em1_create_confirmed( array( 'title' => 'صفحة عربية تلقائية', 'language' => 'ar' ) );
		check( 'WPML auto create matches Arabic template', ! is_wp_error( $created ) && true === $created['applied'] && 'elementor_header_footer' === $created['template'] && 'ar' === $created['language'], $created );
		finish();
	}

	/* ---- 1. Omitted / auto template matches site majority; excludes front, posts, password-protected, drafts. ---- */
	em1_reset();
	update_option( 'page_on_front', 10 );
	update_option( 'page_for_posts', 11 );
	// Front page, posts page, password-protected page, and drafts all have elementor_canvas — must be excluded!
	em1_seed_builder_page( 10, 'elementor_canvas' );
	em1_seed_builder_page( 11, 'elementor_canvas' );
	em1_seed_builder_page( 12, 'elementor_canvas', array( 'password' => 'secret' ) );
	em1_seed_builder_page( 13, 'elementor_canvas', array( 'status' => 'draft' ) );
	em1_seed_builder_page( 14, 'elementor_canvas', array( 'status' => 'draft' ) );
	// 3 eligible published pages with elementor_header_footer.
	em1_seed_builder_page( 21, 'elementor_header_footer', array( 'elements' => array( array( 'id' => 'a1', 'elType' => 'container', 'elements' => array() ) ) ) );
	em1_seed_builder_page( 22, 'elementor_header_footer', array( 'elements' => array( array( 'id' => 'a2', 'elType' => 'container', 'elements' => array() ) ) ) );
	em1_seed_builder_page( 23, 'elementor_header_footer', array( 'elements' => array( array( 'id' => 'a3', 'elType' => 'container', 'elements' => array() ) ) ) );

	$d = WPCMCP_Elementor_Layout::detect();
	check( 'detect() finds strict majority elementor_header_footer excluding special/password/draft pages', 'elementor_header_footer' === $d['template'] && 'site_pages' === $d['template_source'] && 3 === $d['sample_count'] && 'container' === $d['mode'], $d );

	$auto_omitted = em1_create_confirmed( array( 'title' => 'Auto Omitted Page' ) );
	check( 'omitted template uses auto convention without inserting starter tree', ! is_wp_error( $auto_omitted ) && true === $auto_omitted['applied'] && 'elementor_header_footer' === $auto_omitted['template'] && 'site_pages' === $auto_omitted['template_source'] && 'none' === $auto_omitted['starter'] && 'container' === $auto_omitted['layout_mode'], $auto_omitted );
	$pid = is_array( $auto_omitted ) ? (int) $auto_omitted['page_id'] : 0;
	check( 'omitted template stores detected _wp_page_template', 'elementor_header_footer' === get_post_meta( $pid, '_wp_page_template', true ) );
	check( 'omitted template does not silently insert elements', array() === WPCMCP_Elementor_Support::get_raw_data( $pid ) );
	// Created draft does not join sample.
	$d_after = WPCMCP_Elementor_Layout::detect();
	check( 'created draft does not join sample', 3 === $d_after['sample_count'], $d_after );

	// Explicit template: auto behaves identically.
	$auto_explicit = em1_create_confirmed( array( 'title' => 'Auto Explicit Page', 'template' => 'auto' ) );
	check( 'template: auto uses site convention', ! is_wp_error( $auto_explicit ) && true === $auto_explicit['applied'] && 'elementor_header_footer' === $auto_explicit['template'], $auto_explicit );

	// Hash chaining into elementor-edit works after auto create.
	$batch = array( 'post_id' => $pid, 'operations' => array( array( 'op' => 'add', 'parent_id' => 'document', 'position' => 0, 'element' => array( 'type' => 'container' ) ) ) );
	$edit  = call( 'elementor-edit', $batch + array( 'confirm' => true, 'expected_state_hash' => $auto_omitted['state_hash'] ) );
	check( 'auto-created page state_hash chains directly into elementor-edit', ! is_wp_error( $edit ) && true === $edit['applied'], $edit );

	/* ---- 2. Explicit templates preserved and avoid auto detection query. ---- */
	em1_reset();
	for ( $i = 1; $i <= 4; $i++ ) {
		em1_seed_builder_page( 20 + $i, 'elementor_header_footer' );
	}
	$GLOBALS['wps']['last_query'] = array();
	$exp_default = call( 'elementor-page-create', array( 'title' => 'Explicit Default', 'template' => 'default', 'dry_run' => true ) );
	check( 'explicit template: default preserves default and template_source is explicit', ! is_wp_error( $exp_default ) && 'default' === $exp_default['template'] && 'explicit' === $exp_default['template_source'], $exp_default );
	check( 'explicit template avoids builder-page sampling query', ! isset( $GLOBALS['wps']['last_query']['meta_key'] ) || '_elementor_edit_mode' !== $GLOBALS['wps']['last_query']['meta_key'], $GLOBALS['wps']['last_query'] );

	foreach ( array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' ) as $tpl ) {
		$res = em1_create_confirmed( array( 'title' => 'Explicit ' . $tpl, 'template' => $tpl, 'hide_title' => true ) );
		check( "explicit $tpl preserved with hide_title", ! is_wp_error( $res ) && true === $res['applied'] && $tpl === $res['template'] && 'explicit' === $res['template_source'] && true === $res['hide_title'], $res );
	}

	/* ---- 3. Sparse, tied, and inheritance samples + Kit fallback. ---- */
	// Sparse (2 pages < 3).
	em1_reset();
	em1_seed_builder_page( 21, 'elementor_canvas' );
	em1_seed_builder_page( 22, 'elementor_canvas' );
	$d_sparse = WPCMCP_Elementor_Layout::detect();
	check( 'sparse sample (<3) falls back to default when no kit default', 'default' === $d_sparse['template'] && 'default' === $d_sparse['template_source'] && 2 === $d_sparse['sample_count'], $d_sparse );

	// Tied (2 canvas vs 2 header_footer).
	em1_seed_builder_page( 23, 'elementor_header_footer' );
	em1_seed_builder_page( 24, 'elementor_header_footer' );
	$d_tied = WPCMCP_Elementor_Layout::detect();
	check( 'tied sample (2 vs 2) has no strict majority and falls back to default', 'default' === $d_tied['template'] && 'default' === $d_tied['template_source'], $d_tied );

	// Kit fallback when tied.
	update_option( 'elementor_active_kit', 500 );
	update_post_meta( 500, '_elementor_page_settings', array( 'default_page_template' => 'elementor_header_footer' ) );
	$d_kit = WPCMCP_Elementor_Layout::detect();
	check( 'kit default_page_template used when sample is tied', 'elementor_header_footer' === $d_kit['template'] && 'kit' === $d_kit['template_source'], $d_kit );

	// Inheritance (3 pages with missing/default template, 1 with canvas) -> kit fallback.
	em1_reset();
	em1_seed_builder_page( 31, '' );
	em1_seed_builder_page( 32, 'default' );
	em1_seed_builder_page( 33, '' );
	em1_seed_builder_page( 34, 'elementor_canvas' );
	update_option( 'elementor_active_kit', 500 );
	update_post_meta( 500, '_elementor_page_settings', array( 'default_page_template' => 'elementor_theme' ) );
	$d_inherit = WPCMCP_Elementor_Layout::detect();
	check( 'inheriting pages consult kit default_page_template', 'elementor_theme' === $d_inherit['template'] && 'kit' === $d_inherit['template_source'], $d_inherit );

	// Kit with unknown/unregistered template falls back to default.
	update_post_meta( 500, '_elementor_page_settings', array( 'default_page_template' => 'deleted-plugin-tpl.php' ) );
	$d_bad_kit = WPCMCP_Elementor_Layout::detect();
	check( 'kit with unknown template falls back to default', 'default' === $d_bad_kit['template'] && 'default' === $d_bad_kit['template_source'], $d_bad_kit );

	/* ---- 4. Unknown templates vs registered theme templates. ---- */
	em1_reset();
	for ( $i = 1; $i <= 4; $i++ ) {
		em1_seed_builder_page( 40 + $i, 'orphan-template.php' );
	}
	$d_unknown = WPCMCP_Elementor_Layout::detect();
	check( 'unregistered/unknown templates are ignored', 'default' === $d_unknown['template'] && 'default' === $d_unknown['template_source'], $d_unknown );

	// Register a theme template via wp_get_theme()->get_page_templates().
	$GLOBALS['em1_theme']['page_templates'] = array(
		'templates/full-width.php' => 'Full Width',
		'elementor_header_footer'  => 'Elementor Full Width',
	);
	em1_reset();
	$GLOBALS['em1_theme']['page_templates'] = array(
		'templates/full-width.php' => 'Full Width',
		'elementor_header_footer'  => 'Elementor Full Width',
	);
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 50 + $i, 'templates/full-width.php' );
	}
	$d_theme_tpl = WPCMCP_Elementor_Layout::detect();
	check( 'registered theme template is recognized', 'templates/full-width.php' === $d_theme_tpl['template'] && 'site_pages' === $d_theme_tpl['template_source'], $d_theme_tpl );
	$c_theme_tpl = em1_create_confirmed( array( 'title' => 'Theme Template Auto' ) );
	check( 'auto create applies registered theme template', ! is_wp_error( $c_theme_tpl ) && true === $c_theme_tpl['applied'] && 'templates/full-width.php' === $c_theme_tpl['template'], $c_theme_tpl );

	/* ---- 5. Astra and Astra child themes: sidebar & content layout hints only for compatible templates. ---- */
	foreach ( array( 'astra', 'astra-child' ) as $theme_case ) {
		em1_reset();
		if ( 'astra' === $theme_case ) {
			$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
		} else {
			$GLOBALS['em1_theme'] = array( 'name' => 'Astra Child', 'stylesheet' => 'astra-child', 'template' => 'astra', 'parent' => array( 'name' => 'Astra', 'slug' => 'astra' ), 'page_templates' => array() );
		}
		for ( $i = 1; $i <= 3; $i++ ) {
			em1_seed_builder_page( 60 + $i, 'default', array(
				'meta' => array(
					'site-sidebar-layout'     => 'no-sidebar',
					'ast-site-content-layout' => 'full-width-container',
					'arbitrary-custom-meta'   => 'must-not-copy',
				),
			) );
		}
		$d_astra = WPCMCP_Elementor_Layout::detect();
		check( "$theme_case: detects sidebar and content layout hints for default template", 'no-sidebar' === $d_astra['sidebar'] && 'full-width-container' === $d_astra['content_layout'] && array( 'site-sidebar-layout' => 'no-sidebar', 'ast-site-content-layout' => 'full-width-container' ) === $d_astra['astra_meta'], $d_astra );

		$c_astra = em1_create_confirmed( array( 'title' => 'Astra Auto ' . $theme_case ) );
		check( "$theme_case: auto create applies verified Astra meta", ! is_wp_error( $c_astra ) && true === $c_astra['applied'] && 'no-sidebar' === get_post_meta( $c_astra['page_id'], 'site-sidebar-layout', true ) && 'full-width-container' === get_post_meta( $c_astra['page_id'], 'ast-site-content-layout', true ), $c_astra );
		check( "$theme_case: never copies arbitrary meta", '' === get_post_meta( $c_astra['page_id'], 'arbitrary-custom-meta', true ) );
	}

	// Astra legacy site-content-layout key fallback (Astra < 4.0).
	em1_reset();
	$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 72 + $i, 'default', array(
			'meta' => array(
				'site-sidebar-layout' => 'no-sidebar',
				'site-content-layout' => 'page-builder',
			),
		) );
	}
	$d_astra_legacy = WPCMCP_Elementor_Layout::detect();
	check( 'Astra legacy site-content-layout detected when ast-site-content-layout absent', 'page-builder' === $d_astra_legacy['content_layout'] && array( 'site-sidebar-layout' => 'no-sidebar', 'site-content-layout' => 'page-builder' ) === $d_astra_legacy['astra_meta'], $d_astra_legacy );

	// Astra with incompatible template (elementor_canvas): Astra layout hints must NOT be applied.
	em1_reset();
	$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 70 + $i, 'elementor_canvas', array(
			'meta' => array(
				'site-sidebar-layout'     => 'no-sidebar',
				'ast-site-content-layout' => 'full-width-container',
			),
		) );
	}
	$d_astra_canvas = WPCMCP_Elementor_Layout::detect();
	check( 'Astra hints skipped for incompatible elementor_canvas template', 'elementor_canvas' === $d_astra_canvas['template'] && null === $d_astra_canvas['sidebar'] && null === $d_astra_canvas['content_layout'] && array() === $d_astra_canvas['astra_meta'], $d_astra_canvas );

	// Astra with unsafe/unverified meta values: ignored.
	em1_reset();
	$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 75 + $i, 'default', array(
			'meta' => array(
				'site-sidebar-layout'     => '<script>bad</script>',
				'ast-site-content-layout' => 'invalid-layout',
			),
		) );
	}
	$d_astra_bad = WPCMCP_Elementor_Layout::detect();
	check( 'Astra ignores unverified meta values', null === $d_astra_bad['sidebar'] && null === $d_astra_bad['content_layout'] && array() === $d_astra_bad['astra_meta'], $d_astra_bad );

	// Non-Astra theme ignores Astra meta even if present on pages.
	em1_reset();
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 80 + $i, 'default', array( 'meta' => array( 'site-sidebar-layout' => 'no-sidebar' ) ) );
	}
	$d_non_astra = WPCMCP_Elementor_Layout::detect();
	check( 'non-Astra theme never emits Astra hints', null === $d_non_astra['sidebar'] && array() === $d_non_astra['astra_meta'], $d_non_astra );

	/* ---- 6. No query overrun: bounded to 24 recent pages with stable sorting, IDs, no totals. ---- */
	em1_reset();
	for ( $i = 1; $i <= 40; $i++ ) {
		em1_seed_builder_page( 100 + $i, 'elementor_header_footer' );
	}
	$d_bounded = WPCMCP_Elementor_Layout::detect();
	$q         = $GLOBALS['wps']['last_query'];
	check( 'sample bounded to at most 24 pages', 24 === $d_bounded['sample_count'], $d_bounded );
	check( 'query uses bounded IDs, no_found_rows, has_password=false, suppress_filters, stable date/ID orderby',
		24 === $q['posts_per_page']
		&& 'ids' === $q['fields']
		&& true === $q['no_found_rows']
		&& false === $q['has_password']
		&& true === $q['suppress_filters']
		&& false === $q['update_post_meta_cache']
		&& false === $q['update_post_term_cache']
		&& array( 'date' => 'DESC', 'ID' => 'DESC' ) === $q['orderby'],
		$q
	);

	/* ---- 7. Version conflict when convention changes between dry_run and confirm. ---- */
	em1_reset();
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 200 + $i, 'elementor_header_footer' );
	}
	$dry_conv = call( 'elementor-page-create', array( 'title' => 'Convention Shift Page', 'dry_run' => true ) );
	check( 'empty layout hints encode as an object', ! is_wp_error( $dry_conv ) && '{}' === json_encode( $dry_conv['layout_hints'] ) && '{}' === json_encode( $dry_conv['before']['layout_hints'] ), $dry_conv );
	check( 'dry_run resolves initial elementor_header_footer', ! is_wp_error( $dry_conv ) && 'elementor_header_footer' === $dry_conv['template'], $dry_conv );
	// Flip majority to elementor_canvas before confirm.
	for ( $i = 1; $i <= 4; $i++ ) {
		em1_seed_builder_page( 210 + $i, 'elementor_canvas' );
	}
	$before_ids = em1_page_ids();
	$conflict   = call( 'elementor-page-create', array( 'title' => 'Convention Shift Page', 'confirm' => true, 'expected_state_hash' => $dry_conv['state_hash'] ) );
	check( 'convention change after dry_run returns wpcmcp_edit_conflict (409)', 'wpcmcp_edit_conflict' === code( $conflict ) && 409 === err( $conflict, 'status' ) && '' !== (string) err( $conflict, 'current_state_hash' ), $conflict );
	check( 'convention conflict creates no post', em1_page_ids() === $before_ids );

	/* ---- 8. Active/inactive containers & section/mixed mode reporting. ---- */
	em1_reset();
	em1_seed_builder_page( 301, 'default', array( 'elements' => array( array( 'id' => 's1', 'elType' => 'section', 'elements' => array() ) ) ) );
	em1_seed_builder_page( 302, 'default', array( 'elements' => array( array( 'id' => 's2', 'elType' => 'section', 'elements' => array() ) ) ) );
	em1_seed_builder_page( 303, 'default', array( 'elements' => array( array( 'id' => 's3', 'elType' => 'section', 'elements' => array() ) ) ) );
	$d_sec = WPCMCP_Elementor_Layout::detect();
	check( 'active containers with only section pages reports mode section', 'section' === $d_sec['mode'] && true === $d_sec['containers_active'], $d_sec );
	$deep = array( 'id' => 'x', 'elType' => 'widget', 'elements' => array() );
	for ( $i = 0; $i < 12; $i++ ) {
		$deep = array( 'id' => 'x', 'elType' => 'section', 'elements' => array( $deep ) );
	}
	foreach ( em1_page_ids() as $id ) {
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( array( $deep ) ) ) );
	}
	check( 'deeply nested pages still count for the mode', 'section' === WPCMCP_Elementor_Layout::detect()['mode'] );

	em1_seed_builder_page( 304, 'default', array( 'elements' => array( array( 'id' => 'c1', 'elType' => 'container', 'elements' => array() ) ) ) );
	$d_mix = WPCMCP_Elementor_Layout::detect();
	check( 'active containers with both section and container pages reports mode mixed', 'mixed' === $d_mix['mode'], $d_mix );

	\Elementor\Plugin::$instance->elements_manager->types = array();
	$d_inact = WPCMCP_Elementor_Layout::detect();
	check( 'inactive containers reports mode section and containers_active false', 'section' === $d_inact['mode'] && false === $d_inact['containers_active'], $d_inact );

	/* ---- 9. Rollback cleanup on failure with Astra meta. ---- */
	em1_reset();
	$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 320 + $i, 'default', array( 'meta' => array( 'site-sidebar-layout' => 'no-sidebar' ) ) );
	}
	$before_ids              = em1_page_ids();
	EM1_Document::$fail_save = true;
	$failed                  = em1_create_confirmed( array( 'title' => 'Astra Fail Save' ) );
	check( 'failed save rolls back cleanly', 'wpcmcp_write_failed' === code( $failed ) && true === err( $failed, 'rolled_back' ), $failed );
	check( 'failed save leaves no draft behind', em1_page_ids() === $before_ids );

	/* ---- 10. site-context-get layout hints and strict < 2048 byte budget (multibyte + long URL). ---- */
	em1_reset();
	$GLOBALS['em1_theme'] = array( 'name' => 'Astra', 'stylesheet' => 'astra', 'template' => 'astra', 'parent' => null, 'page_templates' => array() );
	for ( $i = 1; $i <= 3; $i++ ) {
		em1_seed_builder_page( 400 + $i, 'default', array(
			'elements' => array( array( 'id' => "c$i", 'elType' => 'container', 'elements' => array() ) ),
			'meta'     => array( 'site-sidebar-layout' => 'no-sidebar' ),
		) );
	}
	$ctx = call( 'site-context-get' );
	check( 'site-context-get includes elementor template, mode, and Astra sidebar hint', ! is_wp_error( $ctx ) && 'default' === $ctx['elementor']['template'] && 'container' === $ctx['elementor']['mode'] && 'no-sidebar' === $ctx['elementor']['sidebar'], $ctx );

	// Extreme worst-case byte budget: long multibyte names, 100 plugins, 40 colors, 10 fonts, 15 guardrails, AND a 1500-char home_url.
	$GLOBALS['em1_bloginfo']['name'] = str_repeat( 'موقع ', 30 );
	$GLOBALS['em1_theme']            = array(
		'name'           => str_repeat( 'قالب ', 30 ),
		'stylesheet'     => str_repeat( 'astra-child-', 10 ),
		'template'       => 'astra',
		'parent'         => array( 'name' => str_repeat( 'أسترا ', 30 ), 'slug' => 'astra' ),
		'page_templates' => array(),
	);
	$GLOBALS['wps_home'] = 'https://sub.example.test/' . str_repeat( 'very-long-path-segment/', 65 );
	$active_plugins      = array();
	$all_plugins         = array();
	for ( $i = 1; $i <= 100; $i++ ) {
		$slug                 = "plugin-$i/plugin-$i.php";
		$active_plugins[]     = $slug;
		$all_plugins[ $slug ] = array( 'Name' => "إضافة رقم $i لإدارة المحتوى" );
	}
	$GLOBALS['wps']['options']['active_plugins']       = $active_plugins;
	$GLOBALS['em1_plugins']                            = $all_plugins;
	$GLOBALS['wps']['options']['elementor_active_kit'] = 500;
	$colors = array();
	for ( $i = 1; $i <= 40; $i++ ) {
		$colors[] = array( '_id' => "c$i", 'title' => "لون $i", 'color' => '#112233' );
	}
	$fonts = array();
	for ( $i = 1; $i <= 10; $i++ ) {
		$fonts[] = array( '_id' => "f$i", 'title' => "خط $i", 'typography_font_family' => 'Cairo' );
	}
	update_post_meta( 500, '_elementor_page_settings', array( 'system_colors' => $colors, 'system_typography' => $fonts ) );
	$ctx_big = call( 'site-context-get' );
	$json    = wp_json_encode( $ctx_big );
	$decoded = is_string( $json ) ? json_decode( $json, true ) : null;
	check( 'worst-case site-context-get JSON is valid and strictly below 2048 bytes', ! is_wp_error( $ctx_big ) && is_string( $json ) && is_array( $decoded ) && strlen( $json ) < 2048 && true === $ctx_big['truncated'], is_string( $json ) ? strlen( $json ) : $ctx_big );

	/* ---- 11. Run child scenarios (no-elementor, with-wpml). ---- */
	foreach ( array( 'no-elementor', 'with-wpml' ) as $child ) {
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $child ), $out, $rc );
		check( "child scenario $child passes", 0 === $rc, implode( "\n", $out ) );
	}

	finish();
}
