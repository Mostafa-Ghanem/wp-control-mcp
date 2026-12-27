<?php
/** KT1: elementor-update-kit. Task: docs/tasks/KT1.md. Stubs only: this proves our logic, not Elementor. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $files_manager;
		public static function instance() { return self::$instance; }
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $fail = false;
		public static $on_update = null; // Runs once inside update(): another plugin's hook.
		public static $updates = array();
		public static $cached = array(); // As in Files\Manager::get(): one object per post and request.
		public static $css = array();    // The stored CSS of each post.
		private $post_id;
		private $rules = array(); // As in Elementor's Stylesheet: rules are added and replaced, never removed.
		public static function create( $post_id ) {
			if ( ! isset( self::$cached[ $post_id ] ) ) { self::$cached[ $post_id ] = new self( $post_id ); }
			return self::$cached[ $post_id ];
		}
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public function delete() { \delete_post_meta( $this->post_id, '_elementor_css' ); }
		public function update() {
			if ( self::$fail ) { throw new \RuntimeException( 'css failed at C:\\secret\\path' ); }
			self::$updates[] = $this->post_id;
			$settings = \get_post_meta( $this->post_id, '_elementor_page_settings', true );
			foreach ( isset( $settings['custom_typography'] ) ? $settings['custom_typography'] : array() as $item ) {
				foreach ( $item as $key => $value ) { if ( is_array( $value ) ) { $this->rules[ $item['_id'] . $key ] = $value['size'] . $value['unit']; } }
			}
			self::$css[ $this->post_id ] = $this->rules;
			\update_post_meta( $this->post_id, '_elementor_css', array( 'time' => time(), 'status' => 'file' ) );
			if ( self::$on_update ) { $hook = self::$on_update; self::$on_update = null; $hook(); }
		}
	}
}

namespace Elementor\Core\Settings {
	class Page_Stub {
		public function save_settings( array $settings, $id = 0 ) {
			foreach ( array( 'id', 'post_title', 'post_status', 'template', 'post_excerpt', 'post_featured_image', 'menu_order', 'comment_status' ) as $key ) { unset( $settings[ $key ] ); }
			if ( $settings ) { \update_post_meta( $id, '_elementor_page_settings', \wp_slash( $settings ) ); } else { \delete_post_meta( $id, '_elementor_page_settings' ); }
		}
	}
	class Manager {
		public static $page;
		public static function get_settings_managers( $name ) { return self::$page; }
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	function wp_get_post_revisions( $id, $args = array() ) {
		$out = array();
		foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'revision' === $p->post_type && (int) $p->post_parent === (int) $id && ( ! isset( $args['name'] ) || $args['name'] === $p->post_name ) ) { $out[] = clone $p; } }
		return $out;
	}
	function wp_using_ext_object_cache() { return ! empty( $GLOBALS['kt1_ext_cache'] ); }
	function wp_cache_delete( $id, $group = '' ) { $GLOBALS['kt1_uncached'][] = array( $id, $group ); return true; }
	function set_theme_mod( $k, $v ) { $GLOBALS['wps']['options'][ 'theme_mod_' . $k ] = $v; }

	function kt1_default_colors() {
		return array(
			array( '_id' => 'primary', 'title' => 'Primary', 'color' => '#6EC1E4' ),
			array( '_id' => 'secondary', 'title' => 'Secondary', 'color' => '#54595F' ),
			array( '_id' => 'text', 'title' => 'Text', 'color' => '#7A7A7A' ),
			array( '_id' => 'accent', 'title' => 'Accent', 'color' => '#61CE70' ),
		);
	}
	function kt1_default_typography() {
		return array(
			array( '_id' => 'primary', 'title' => 'Primary', 'typography_typography' => 'custom', 'typography_font_family' => 'Roboto', 'typography_font_weight' => '600' ),
			array( '_id' => 'secondary', 'title' => 'Secondary', 'typography_typography' => 'custom', 'typography_font_family' => 'Roboto Slab', 'typography_font_weight' => '400' ),
		);
	}

	/** Behaves like Kit::save() of Elementor 4.4.4 where it matters here. */
	class KT1_Kit {
		public $id;
		public static $mode = 'ok'; // ok | false | partial_throw
		public static $editable = true;
		public static $autosave = false;
		public static $saves = array();
		public function __construct( $id ) { $this->id = $id; }
		public function is_built_with_elementor() { return true; }
		public function is_editable_by_current_user() { return self::$editable && current_user_can( 'edit_theme_options' ); }
		public function get_newer_autosave() { return self::$autosave ? $this : false; }
		public function get_settings( $key = null ) {
			$all = get_post_meta( $this->id, '_elementor_page_settings', true );
			$all = ( is_array( $all ) ? $all : array() ) + array( 'system_colors' => kt1_default_colors(), 'system_typography' => kt1_default_typography(), 'custom_colors' => array(), 'custom_typography' => array() );
			return null === $key ? $all : ( isset( $all[ $key ] ) ? $all[ $key ] : null );
		}
		public function save( $data ) {
			self::$saves[] = $data;
			if ( 'false' === self::$mode ) { return false; }
			if ( ! current_user_can( 'unfiltered_html' ) ) { $data = self::kses( $data ); }
			$settings = $data['settings'];
			if ( isset( $settings['post_status'] ) && 'publish' === $settings['post_status'] ) {
				foreach ( array( 'site_name' => 'blogname', 'site_description' => 'blogdescription' ) as $k => $option ) { if ( isset( $settings[ $k ] ) ) { update_option( $option, $settings[ $k ] ); } }
				update_option( 'site_icon', 0 );
				set_theme_mod( 'custom_logo', 0 );
			}
			\Elementor\Core\Settings\Manager::get_settings_managers( 'page' )->save_settings( $settings, $this->id );
			if ( 'partial_throw' === self::$mode ) { self::$mode = 'ok'; throw new RuntimeException( 'save failed at C:\\secret\\path' ); }
			return true;
		}
		private static function kses( $v ) {
			if ( is_array( $v ) ) { return array_map( array( __CLASS__, 'kses' ), $v ); }
			return is_string( $v ) ? str_replace( array( '<', '"' ), array( '&lt;', '&quot;' ), $v ) : $v;
		}
	}
	class KT1_Documents {
		public function get( $id, $from_cache = true ) { return get_post( $id ) ? new KT1_Kit( $id ) : false; }
	}
	class KT1_Files { public $cleared = 0; public function clear_cache() { $this->cleared++; } }

	const KT1_CSS = ".a::before{content:\"<x> 'q'\"}\n.b\\:c{} /* مرحبا */";

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	// The registry boots only once, so all modules are loaded before that.
	foreach ( array( 'checkpoint-info', 'rollback', 'guardrails', 'elementor-kit' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	function kt1_settings() {
		return array(
			'system_colors'     => kt1_default_colors(),
			'custom_colors'     => array(
				array( '_id' => 'brand01', 'title' => 'Brand "عربي" \\ one', 'color' => '#112233' ),
				array( '_id' => 'brand02', 'title' => 'Brand two', 'color' => '#445566' ),
			),
			'system_typography' => kt1_default_typography(),
			'custom_typography' => array(
				array( '_id' => 'head01', 'title' => 'Head', 'typography_typography' => 'custom', 'typography_font_family' => 'Cairo', 'typography_font_size' => array( 'unit' => 'px', 'size' => 32, 'sizes' => array() ) ),
			),
			'custom_css'        => KT1_CSS,
			'site_name'         => 'Kit <name>',
			'site_logo'         => array( 'id' => 55, 'url' => 'https://example.test/logo.png' ),
			'viewport_md'       => 768,
			'container_width'   => array( 'unit' => 'px', 'size' => 1140.0, 'sizes' => array() ),
			'post_status'       => 'publish',
		);
	}

	function kt1_setup( $settings = false ) {
		wps_reset();
		\Elementor\Plugin::$instance                = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents     = new KT1_Documents();
		\Elementor\Plugin::$instance->files_manager = new KT1_Files();
		\Elementor\Core\Settings\Manager::$page     = new \Elementor\Core\Settings\Page_Stub();
		\Elementor\Core\Files\CSS\Post::$fail       = false;
		\Elementor\Core\Files\CSS\Post::$on_update  = null;
		\Elementor\Core\Files\CSS\Post::$updates    = array();
		\Elementor\Core\Files\CSS\Post::$cached     = array();
		\Elementor\Core\Files\CSS\Post::$css        = array();
		$GLOBALS['kt1_uncached']  = array();
		$GLOBALS['kt1_ext_cache'] = false;
		KT1_Kit::$mode     = 'ok';
		KT1_Kit::$editable = true;
		KT1_Kit::$autosave = false;
		KT1_Kit::$saves    = array();
		foreach ( array( 'post', 'page', 'elementor_library' ) as $type ) { register_post_type( $type ); }
		wps_post( 9, array( 'post_type' => 'elementor_library', 'post_status' => 'publish' ) );
		update_option( 'elementor_active_kit', 9 );
		update_option( 'blogname', 'Site' );
		update_option( 'blogdescription', 'Desc' );
		update_option( 'site_icon', 77 );
		update_option( 'theme_mod_custom_logo', 88 );
		$settings = false === $settings ? kt1_settings() : $settings;
		if ( null !== $settings ) { update_post_meta( 9, '_elementor_page_settings', wp_slash( $settings ) ); }
	}

	function kt1_raw( $id = 9 ) { return metadata_exists( 'post', $id, '_elementor_page_settings' ) ? get_post_meta( $id, '_elementor_page_settings', true ) : null; }
	function kt1_hash( $id = 9 ) { return hash( 'sha256', serialize( kt1_raw( $id ) ) ); }
	function kt1_input( $extra ) { return $extra + array( 'confirm_sitewide' => true ); }
	function kt1_dry( $extra ) { return call( 'elementor-update-kit', kt1_input( $extra ) + array( 'dry_run' => true ) ); }
	function kt1_apply( $extra ) {
		$dry = kt1_dry( $extra );
		if ( is_wp_error( $dry ) ) { return $dry; }
		return call( 'elementor-update-kit', kt1_input( $extra ) + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}
	function kt1_options_untouched( $label ) {
		check( "$label: site name, description, logo and icon untouched", 'Site' === get_option( 'blogname' ) && 'Desc' === get_option( 'blogdescription' ) && 77 === get_option( 'site_icon' ) && 88 === get_option( 'theme_mod_custom_logo' ) );
	}
	$red = array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#FF0000' ) ) );

	manifest_check_kit();
	function manifest_check_kit() {
		$defs = WPCMCP_Module_Registry::definitions();
		$def  = isset( $defs['grenada-wp-control/elementor-update-kit'] ) ? $defs['grenada-wp-control/elementor-update-kit'] : array();
		check( 'ability is a write with edit_theme_options', isset( $def['mode'], $def['capability'] ) && 'write' === $def['mode'] && 'edit_theme_options' === $def['capability'], $def );
		check( 'manifest lists the ability', 'elementor-update-kit' === trim( file_get_contents( __DIR__ . '/../manifest/elementor-kit.txt' ) ) );
	}

	// One color changed, by a user without unfiltered_html: every other key identical.
	kt1_setup();
	$GLOBALS['wps']['denied'] = array( 'unfiltered_html' );
	$start = kt1_raw();
	$dry   = kt1_dry( $red );
	check( 'dry run works', ! is_wp_error( $dry ) && true === $dry['dry_run'] && false === $dry['applied'], $dry );
	check( 'dry run shows old and new', array( array( 'kind' => 'color', 'id' => 'brand01', 'field' => 'value', 'old' => '#112233', 'new' => '#FF0000' ) ) === ( is_wp_error( $dry ) ? null : $dry['changes'] ), $dry );
	check( 'dry run writes nothing', $start === kt1_raw() && ! KT1_Kit::$saves );
	$r = kt1_apply( $red );
	check( 'color changed', ! is_wp_error( $r ) && true === $r['applied'], $r );
	$expected                              = $start;
	$expected['custom_colors'][0]['color'] = '#FF0000';
	check( 'only that color differs, custom_css with < and quotes intact', $expected === kt1_raw(), kt1_raw() );
	check( 'post_status is never sent to Elementor', 1 <= count( KT1_Kit::$saves ) && ! array_filter( KT1_Kit::$saves, static function ( $s ) { return isset( $s['settings']['post_status'] ) || array( 'settings' ) !== array_keys( $s ); } ) );
	check( 'the full settings are saved, not a partial payload', isset( KT1_Kit::$saves[0]['settings']['custom_css'], KT1_Kit::$saves[0]['settings']['system_typography'] ) );
	kt1_options_untouched( 'apply' );
	check( 'kit CSS regenerated, site CSS cleared', array( 9 ) === \Elementor\Core\Files\CSS\Post::$updates && \Elementor\Plugin::$instance->files_manager->cleared >= 1 );
	check( 'answer says to purge all', ! is_wp_error( $r ) && 'all' === $r['cache_purge_suggested'] && true === $r['css_regenerated'], $r );
	$answer = json_encode( $r );
	check( 'answer holds no other kit settings', false === strpos( $answer, 'custom_css' ) && false === strpos( $answer, 'viewport_md' ) && false === strpos( $answer, 'site_logo' ) );
	check( 'answer has checkpoint metadata', ! is_wp_error( $r ) && $r['checkpoint_id'] > 0 && isset( $r['checkpoint'] ) && 'elementor_kit' === $r['checkpoint']['resource_type'] && true === $r['checkpoint']['restorable'], $r );

	// Restore by checkpoint ID only.
	$id   = is_wp_error( $r ) ? 0 : $r['checkpoint_id'];
	$dry  = call( 'checkpoint-restore', array( 'checkpoint_id' => $id, 'dry_run' => true ) );
	check( 'restore dry run', ! is_wp_error( $dry ), $dry );
	$back = call( 'checkpoint-restore', array( 'checkpoint_id' => $id, 'confirm' => true, 'expected_state_hash' => is_wp_error( $dry ) ? '' : $dry['state_hash'] ) );
	check( 'restore by checkpoint ID works', ! is_wp_error( $back ) && true === $back['applied'], $back );
	check( 'raw settings identical to the start', hash( 'sha256', serialize( $start ) ) === kt1_hash(), kt1_raw() );
	$answer = json_encode( $back );
	check( 'restore answer has no other kit settings', false === strpos( $answer, 'custom_css' ) && false === strpos( $answer, 'viewport_md' ) && false === strpos( $answer, 'site_logo' ) && false === strpos( $answer, 'Kit <name>' ) );
	kt1_options_untouched( 'restore' );
	check( 'restore says that the CSS was rebuilt and all caches need a purge', ! is_wp_error( $back ) && true === $back['css_regenerated'] && 'all' === ( $back['cache_purge_suggested'] ?? '' ) && array() === $back['restore_info'], $back );
	check( 'the restore dry run says neither', ! is_wp_error( $dry ) && false === $dry['css_regenerated'] && ! isset( $dry['cache_purge_suggested'] ), $dry );

	// The CSS must not keep a rule of the settings that were taken back in the same request.
	$mobile = array( 'typography' => array( array( 'id' => 'head01', 'font_size_mobile' => array( 'size' => 12, 'unit' => 'px' ) ) ) );
	kt1_setup();
	$r = kt1_apply( $mobile );
	check( 'the new rule is in the kit CSS', ! is_wp_error( $r ) && array( 'head01typography_font_size' => '32px', 'head01typography_font_size_mobile' => '12px' ) === \Elementor\Core\Files\CSS\Post::$css[9], \Elementor\Core\Files\CSS\Post::$css );
	kt1_setup();
	$hash = kt1_dry( $mobile )['state_hash'];
	\Elementor\Core\Files\CSS\Post::$on_update = static function () { $s = kt1_raw(); $s['custom_css'] = 'changed'; update_post_meta( 9, '_elementor_page_settings', wp_slash( $s ) ); };
	$r = call( 'elementor-update-kit', kt1_input( $mobile ) + array( 'confirm' => true, 'expected_state_hash' => $hash ) );
	check( 'the kit CSS after a rollback is that of the old settings', true === err( $r, 'rolled_back' ) && array( 'head01typography_font_size' => '32px' ) === \Elementor\Core\Files\CSS\Post::$css[9], \Elementor\Core\Files\CSS\Post::$css );

	// Somebody opens the site settings while a restore is under way and that restore fails: it is still taken back.
	kt1_setup();
	$r     = kt1_apply( $red );
	$dry   = call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'dry_run' => true ) );
	$start = kt1_hash();
	\Elementor\Core\Files\CSS\Post::$on_update = static function () {
		$s = kt1_raw();
		$s['custom_css'] = 'changed';
		update_post_meta( 9, '_elementor_page_settings', wp_slash( $s ) );
		update_post_meta( 9, '_edit_lock', time() . ':3' );
	};
	$back = call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( 'a failed restore is taken back in spite of a new lock', 'wpcmcp_write_failed' === code( $back ) && $start === kt1_hash(), kt1_raw() );

	// Several kinds of value, with Arabic, quotes and backslashes in a title.
	kt1_setup();
	$typo = array(
		'colors'     => array( array( 'id' => 'primary', 'value' => '#abc', 'title' => 'أساسي "x" \\y' ), array( 'id' => 'brand02', 'value' => '#11223344' ) ),
		'typography' => array( array( 'id' => 'head01', 'font_family' => 'Noto Sans Arabic-2', 'font_weight' => '700', 'font_size' => array( 'size' => 40, 'unit' => 'px' ), 'font_size_mobile' => array( 'size' => 1.5, 'unit' => 'rem' ), 'line_height' => array( 'size' => 1.4, 'unit' => 'em' ), 'letter_spacing' => array( 'size' => -0.5, 'unit' => 'px' ), 'text_transform' => 'uppercase', 'font_style' => 'italic' ) ),
	);
	$r = kt1_apply( $typo );
	$raw = kt1_raw();
	$head = $raw['custom_typography'][0];
	check( 'colors and titles changed', ! is_wp_error( $r ) && '#abc' === $raw['system_colors'][0]['color'] && 'أساسي "x" \\y' === $raw['system_colors'][0]['title'] && '#11223344' === $raw['custom_colors'][1]['color'], $r );
	check( 'typography changed', 'Noto Sans Arabic-2' === $head['typography_font_family'] && '700' === $head['typography_font_weight'] && array( 'unit' => 'px', 'size' => 40, 'sizes' => array() ) === $head['typography_font_size'] && array( 'unit' => 'rem', 'size' => 1.5, 'sizes' => array() ) === $head['typography_font_size_mobile'] && 'uppercase' === $head['typography_text_transform'] && 'italic' === $head['typography_font_style'] && -0.5 === $head['typography_letter_spacing']['size'], $head );
	check( 'the order of the lists is unchanged', array( 'brand01', 'brand02' ) === array_column( $raw['custom_colors'], '_id' ) );

	// System colors not stored yet: the other three defaults are still there.
	$bare = array( 'custom_css' => KT1_CSS );
	kt1_setup( $bare );
	$r   = kt1_apply( array( 'colors' => array( array( 'id' => 'primary', 'value' => '#000000' ) ) ) );
	$raw = kt1_raw();
	check( 'defaults materialized', ! is_wp_error( $r ) && 4 === count( $raw['system_colors'] ) && '#000000' === $raw['system_colors'][0]['color'] && array_slice( kt1_default_colors(), 1 ) === array_slice( $raw['system_colors'], 1 ), $r );
	check( 'only the touched list was added', array( 'custom_css', 'system_colors' ) === array_keys( $raw ) );
	$back = is_wp_error( $r ) ? $r : call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'dry_run' => true ) )['state_hash'] ) );
	check( 'restore removes the added list again', ! is_wp_error( $back ) && $bare === kt1_raw(), $back );

	// No stored settings at all.
	kt1_setup( null );
	$r = kt1_dry( array( 'colors' => array( array( 'id' => 'accent', 'value' => '#000' ) ) ) );
	check( 'an empty before and after are JSON objects, as the schema says', ! is_wp_error( $r ) && '{}' === json_encode( $r['before'] ) && '{}' === json_encode( $r['after'] ), $r );
	$r = kt1_apply( array( 'colors' => array( array( 'id' => 'accent', 'value' => '#000' ) ) ) );
	check( 'works without stored settings', ! is_wp_error( $r ) && 4 === count( kt1_raw()['system_colors'] ), $r );
	$dry  = is_wp_error( $r ) ? $r : call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'dry_run' => true ) );
	$back = is_wp_error( $r ) ? $r : call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( 'restore removes the meta again', ! is_wp_error( $back ) && ! metadata_exists( 'post', 9, '_elementor_page_settings' ), $back );

	// Refusals. Nothing is written by any of them.
	$bad = array(
		'unknown color ID'      => array( 'colors' => array( array( 'id' => 'nope', 'value' => '#000' ) ) ),
		'unknown typography ID' => array( 'typography' => array( array( 'id' => 'brand01', 'font_weight' => '400' ) ) ),
		'red'                   => array( 'colors' => array( array( 'id' => 'brand01', 'value' => 'red' ) ) ),
		'rgb()'                 => array( 'colors' => array( array( 'id' => 'brand01', 'value' => 'rgb(1,2,3)' ) ) ),
		'#12'                   => array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#12' ) ) ),
		'url()'                 => array( 'colors' => array( array( 'id' => 'brand01', 'value' => 'url(https://evil.test)' ) ) ),
		'color with newline'    => array( 'colors' => array( array( 'id' => 'brand01', 'value' => "#fff\n" ) ) ),
		'font with ;'           => array( 'typography' => array( array( 'id' => 'head01', 'font_family' => 'Arial;}' ) ) ),
		'font with quotes'      => array( 'typography' => array( array( 'id' => 'head01', 'font_family' => '"Arial"' ) ) ),
		'font too long'         => array( 'typography' => array( array( 'id' => 'head01', 'font_family' => str_repeat( 'a', 81 ) ) ) ),
		'custom unit'           => array( 'typography' => array( array( 'id' => 'head01', 'font_size' => array( 'size' => 1, 'unit' => 'custom' ) ) ) ),
		'bad weight'            => array( 'typography' => array( array( 'id' => 'head01', 'font_weight' => '1;' ) ) ),
		'negative size'         => array( 'typography' => array( array( 'id' => 'head01', 'font_size' => array( 'size' => -1, 'unit' => 'px' ) ) ) ),
		'no field'              => array( 'typography' => array( array( 'id' => 'head01' ) ) ),
		'no change'             => array(),
		'same color ID twice'   => array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#000' ), array( 'id' => 'brand01', 'value' => '#111' ) ) ),
		'same font ID twice'    => array( 'typography' => array( array( 'id' => 'head01', 'font_weight' => '400' ), array( 'id' => 'head01', 'font_weight' => '500' ) ) ),
		'unknown field'         => array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#000', 'custom_css' => 'x' ) ) ),
		'21 changes'            => array( 'colors' => array_map( static function ( $i ) { return array( 'id' => "c$i", 'value' => '#000' ); }, range( 1, 21 ) ) ),
	);
	foreach ( $bad as $label => $input ) {
		kt1_setup();
		$start = kt1_hash();
		$r     = call( 'elementor-update-kit', kt1_input( $input ) + array( 'confirm' => true, 'expected_state_hash' => 'x' ) );
		$d     = kt1_dry( $input );
		check( "$label: refused, dry run too", is_wp_error( $r ) && is_wp_error( $d ) && $start === kt1_hash() && ! KT1_Kit::$saves, $d );
	}
	kt1_setup();
	$r = kt1_dry( $bad['unknown color ID'] );
	$valid = err( $r, 'valid_ids' );
	check( 'unknown ID lists the valid ones', 'wpcmcp_kit_unknown_id' === code( $r ) && in_array( 'brand02', $valid['colors'], true ) && in_array( 'primary', $valid['colors'], true ) && in_array( 'head01', $valid['typography'], true ) && false !== strpos( $r->get_error_message(), 'brand02' ), $r );

	// Without confirm_sitewide.
	kt1_setup();
	$start = kt1_hash();
	$hash  = kt1_dry( $red )['state_hash'];
	foreach ( array( 'missing' => array(), 'false' => array( 'confirm_sitewide' => false ) ) as $label => $extra ) {
		$r = call( 'elementor-update-kit', $red + $extra + array( 'confirm' => true, 'expected_state_hash' => $hash ) );
		check( "confirm_sitewide $label: refused", 'wpcmcp_sitewide_confirmation_required' === code( $r ) && $start === kt1_hash(), $r );
	}

	// Save fails, save throws after writing, CSS fails, another key changes before verify: exact old settings.
	foreach ( array( 'false', 'partial_throw', 'css', 'other_key' ) as $case ) {
		kt1_setup();
		$start = kt1_hash();
		$hash  = kt1_dry( $red )['state_hash'];
		if ( 'css' === $case ) {
			\Elementor\Core\Files\CSS\Post::$fail = true;
		} elseif ( 'other_key' === $case ) {
			\Elementor\Core\Files\CSS\Post::$on_update = static function () { $s = kt1_raw(); $s['custom_css'] = 'changed'; update_post_meta( 9, '_elementor_page_settings', wp_slash( $s ) ); };
		} else {
			KT1_Kit::$mode = $case;
		}
		$r = call( 'elementor-update-kit', kt1_input( $red ) + array( 'confirm' => true, 'expected_state_hash' => $hash ) );
		check( "$case: write fails", 'wpcmcp_write_failed' === code( $r ), $r );
		check( "$case: exact old settings", $start === kt1_hash(), kt1_raw() );
		check( "$case: no path or settings in the error", false === strpos( json_encode( array( $r->get_error_message(), $r->get_error_data() ) ), 'secret' ) );
		if ( 'css' !== $case && 'false' !== $case ) { check( "$case: rolled back", true === err( $r, 'rolled_back' ), $r ); }
		kt1_options_untouched( $case );
	}

	// The service role.
	kt1_setup();
	$GLOBALS['wps']['caps'] = array( 'read', 'edit_posts', 'edit_pages', 'edit_post', 'edit_others_pages' );
	$r = call( 'elementor-update-kit', kt1_input( $red ) + array( 'dry_run' => true ) );
	check( 'service role: ability_invalid_permissions', 'ability_invalid_permissions' === code( $r ), $r );
	// And it cannot restore a kit checkpoint either.
	kt1_setup();
	$r  = kt1_apply( $red );
	$id = is_wp_error( $r ) ? 0 : $r['checkpoint_id'];
	$now = kt1_hash();
	$GLOBALS['wps']['caps'] = array( 'read', 'edit_posts', 'edit_pages', 'edit_post', 'edit_others_pages' );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $id, 'dry_run' => true ) );
	check( 'service role cannot restore the kit', is_wp_error( $r ) && 403 === err( $r, 'status' ) && $now === kt1_hash(), $r );

	// Elementor does not let this user edit the kit.
	kt1_setup();
	KT1_Kit::$editable = false;
	$r = kt1_dry( $red );
	check( 'kit not editable: refused', 'wpcmcp_elementor_document_forbidden' === code( $r ), $r );

	// Another kit became active.
	kt1_setup();
	$hash = kt1_dry( $red )['state_hash'];
	$done = kt1_apply( $red );
	wps_post( 10, array( 'post_type' => 'elementor_library', 'post_status' => 'publish' ) );
	update_post_meta( 10, '_elementor_page_settings', wp_slash( kt1_raw() ) );
	update_option( 'elementor_active_kit', 10 );
	$other = kt1_hash( 10 );
	$r     = call( 'elementor-update-kit', kt1_input( array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#000' ) ) ) ) + array( 'confirm' => true, 'expected_state_hash' => $done['state_hash'] ) );
	check( 'another kit active: conflict', 'wpcmcp_edit_conflict' === code( $r ) && $other === kt1_hash( 10 ), $r );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $done['checkpoint_id'], 'dry_run' => true ) );
	check( 'checkpoint of an inactive kit: conflict', 'wpcmcp_kit_changed' === code( $r ) && 409 === err( $r, 'status' ), $r );

	// Lock and newer autosave.
	kt1_setup();
	update_post_meta( 9, '_edit_lock', time() . ':3' );
	$r = kt1_dry( $red );
	check( 'locked kit: refused', 'wpcmcp_content_locked' === code( $r ), $r );
	kt1_setup();
	KT1_Kit::$autosave = true;
	$r = kt1_dry( $red );
	check( 'newer autosave: refused', 'wpcmcp_elementor_staged_changes' === code( $r ), $r );
	kt1_setup();
	wps_post( 20, array( 'post_type' => 'revision', 'post_parent' => 9, 'post_name' => '9-autosave-v1', 'post_modified_gmt' => '2027-01-01 00:00:00' ) );
	$r = kt1_dry( $red );
	check( 'newer autosave of another user: refused', 'wpcmcp_elementor_staged_changes' === code( $r ), $r );

	// How many published documents refer to the changed IDs.
	kt1_setup();
	$ref = static function ( $kind, $id ) { return wp_json_encode( array( array( 'id' => 'a', 'elements' => array( array( 'id' => 'b', 'settings' => array( '__globals__' => array( 'title_color' => "globals/$kind?id=$id" ) ) ) ) ) ) ); };
	$docs = array( 30 => array( 'publish', $ref( 'colors', 'brand01' ) ), 31 => array( 'publish', $ref( 'colors', 'brand010' ) ), 32 => array( 'draft', $ref( 'colors', 'brand01' ) ), 33 => array( 'publish', $ref( 'typography', 'brand01' ) ), 34 => array( 'publish', $ref( 'typography', 'head01' ) ) );
	foreach ( $docs as $post_id => $doc ) {
		wps_post( $post_id, array( 'post_type' => 'page', 'post_status' => $doc[0] ) );
		update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post_id, '_elementor_data', wp_slash( $doc[1] ) );
	}
	$r = kt1_dry( $red + array( 'typography' => array( array( 'id' => 'head01', 'font_weight' => '900' ) ) ) );
	check( 'published referring documents counted by exact ID and kind', ! is_wp_error( $r ) && array( 'documents' => 2, 'more' => false ) === $r['references'], $r );
	for ( $i = 100; $i < 601; $i++ ) {
		wps_post( $i, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_post_meta( $i, '_elementor_edit_mode', 'builder' );
		update_post_meta( $i, '_elementor_data', wp_slash( $ref( 'colors', 'brand01' ) ) );
	}
	$r = kt1_dry( $red );
	check( 'search stops at 500 and says more', ! is_wp_error( $r ) && true === $r['references']['more'] && $r['references']['documents'] <= 500, $r );

	check( 'the content of the searched pages does not stay in memory', 500 <= count( $GLOBALS['kt1_uncached'] ) && array( 'post_meta' ) === array_values( array_unique( array_column( $GLOBALS['kt1_uncached'], 1 ) ) ) && in_array( 400, array_map( 'intval', array_column( $GLOBALS['kt1_uncached'], 0 ) ), true ), array_slice( $GLOBALS['kt1_uncached'], 0, 8 ) );
	$GLOBALS['kt1_uncached']  = array();
	$GLOBALS['kt1_ext_cache'] = true;
	kt1_dry( $red );
	check( 'a shared object cache is left alone', array() === $GLOBALS['kt1_uncached'] );

	// A guardrail on the kit: the write and the restore are refused.
	kt1_setup();
	$done  = kt1_apply( $red );
	$now   = kt1_hash();
	$saves = count( KT1_Kit::$saves );
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => 'area', 'value' => 'kit', 'note' => '' ) ) ) );
	$r = kt1_dry( array( 'colors' => array( array( 'id' => 'brand01', 'value' => '#000' ) ) ) );
	check( 'guardrail on kit refuses the dry run', 'wpcmcp_guardrail_blocked' === code( $r ), $r );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $done['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $done['state_hash'] ) );
	check( 'guardrail on kit refuses the restore', 'wpcmcp_guardrail_blocked' === code( $r ) && $now === kt1_hash() && $saves === count( KT1_Kit::$saves ), $r );
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r2', 'type' => 'area', 'value' => 'menus', 'note' => '' ) ) ) );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $done['checkpoint_id'], 'dry_run' => true ) );
	check( 'an unrelated rule does not stop the restore', ! is_wp_error( $r ), $r );

	finish();
}
