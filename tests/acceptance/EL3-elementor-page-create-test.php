<?php
/**
 * EL3: elementor-page-create: a draft that opens in Elementor.
 * Covers every case in docs/tasks/EL3.md.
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
				throw new \RuntimeException( 'css update failed at C:\\secret\\path' );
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
	if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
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

	/** Behaves like Elementor 4.4.4 Document::save() and Page Settings Manager. */
	class EL3_Document {
		public static $fail_save        = false;
		public static $throw_save       = false;
		public static $omit_version     = false;
		public static $save_calls       = array();

		public $id;
		public $editable = true;

		public function __construct( $id ) { $this->id = (int) $id; }

		public function is_built_with_elementor() {
			return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true );
		}

		public function is_editable_by_current_user() {
			return $this->editable && current_user_can( 'edit_post', $this->id );
		}

		public function get_newer_autosave() { return false; }

		public function get_edit_url() {
			return admin_url( 'post.php?post=' . $this->id . '&action=elementor' );
		}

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
			if ( self::$throw_save ) {
				throw new \RuntimeException( 'Elementor save exception' );
			}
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
				update_post_meta( $this->id, '_elementor_element_cache', 'stale' );
			}
			update_post_meta( $this->id, '_elementor_template_type', 'wp-page' );
			if ( ! self::$omit_version ) {
				update_post_meta( $this->id, '_elementor_version', ELEMENTOR_VERSION );
			}
			wp_update_post( array( 'ID' => $this->id ) );
			return true;
		}
	}

	class EL3_Documents {
		public $docs = array();
		public function get( $id ) {
			$id = (int) $id;
			if ( ! get_post( $id ) ) {
				return false;
			}
			if ( ! isset( $this->docs[ $id ] ) ) {
				$this->docs[ $id ] = new EL3_Document( $id );
			}
			return $this->docs[ $id ];
		}
	}

	/** Elementor registers "container" only while that feature is active. */
	class EL3_Elements_Manager {
		public $types = array();
		public function get_element_types( $name = null ) { return isset( $this->types[ $name ] ) ? $this->types[ $name ] : null; }
	}

	/** Fires the status hook when a post row is stored, as wp_insert_post() does before it returns the ID. */
	class EL3_Posts extends ArrayObject {
		#[\ReturnTypeWillChange]
		public function offsetSet( $id, $post ) {
			parent::offsetSet( $id, $post );
			do_action( 'transition_post_status', $post->post_status, 'new', $post );
		}
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	foreach ( array( 'checkpoint-info', 'guardrails', 'elementor-document', 'elementor-edit', 'elementor-page-create' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	function el3_reset() {
		wps_reset();
		register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true ) );
		register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
		\Elementor\Core\Files\CSS\Post::$fail    = false;
		\Elementor\Core\Files\CSS\Post::$updated = array();
		\Elementor\Core\Settings\Manager::$page  = new \Elementor\Core\Settings\Page_Stub();
		\Elementor\Plugin::$instance             = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents  = new EL3_Documents();
		\Elementor\Plugin::$instance->elements_manager = new EL3_Elements_Manager();
		\Elementor\Plugin::$instance->elements_manager->types['container'] = new stdClass();
		EL3_Document::$fail_save                 = false;
		EL3_Document::$throw_save                = false;
		EL3_Document::$omit_version              = false;
		EL3_Document::$save_calls                = array();
		$GLOBALS['el3_wpml_langs']               = array();
		$GLOBALS['el3_wpml_active']              = array(
			'en' => array( 'language_code' => 'en' ),
			'ar' => array( 'language_code' => 'ar' ),
		);
		wps_post( 50, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Existing Parent' ) );
		wps_post( 51, array( 'post_type' => 'page', 'post_status' => 'trash', 'post_title' => 'Trashed Parent' ) );
		wps_post( 52, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Not A Page' ) );
	}

	function el3_page_ids() {
		$ids = array();
		foreach ( $GLOBALS['wps']['posts'] as $p ) {
			if ( 'page' === $p->post_type ) {
				$ids[] = (int) $p->ID;
			}
		}
		sort( $ids );
		return $ids;
	}

	function el3_create_confirmed( $args ) {
		$dry = call( 'elementor-page-create', $args + array( 'dry_run' => true ) );
		if ( is_wp_error( $dry ) ) {
			return $dry;
		}
		return call( 'elementor-page-create', $args + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}

	if ( 'with-wpml' === $scenario ) {
		add_filter( 'wpml_active_languages', static function () { return $GLOBALS['el3_wpml_active']; }, 10, 2 );
		add_filter( 'wpml_element_type', static function ( $t ) { return 'post_' . $t; } );
		add_action( 'wpml_set_element_language_details', static function ( $args ) {
			$GLOBALS['el3_wpml_langs'][ (int) $args['element_id'] ] = array(
				'trid'                 => (int) $args['element_id'] + 900,
				'language_code'        => (string) $args['language_code'],
				'source_language_code' => $args['source_language_code'],
			);
		} );
		add_filter( 'wpml_element_language_details', static function ( $v, $args ) {
			$id = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
			return isset( $GLOBALS['el3_wpml_langs'][ $id ] ) ? $GLOBALS['el3_wpml_langs'][ $id ] : null;
		}, 10, 2 );

		el3_reset();
		$before_ids = el3_page_ids();
		$bad_lang   = call( 'elementor-page-create', array( 'title' => 'Bad Lang', 'language' => 'zz', 'dry_run' => true ) );
		check( 'unknown WPML language refused', 'wpcmcp_wpml_language_unknown' === code( $bad_lang ) && 400 === err( $bad_lang, 'status' ), $bad_lang );
		check( 'unknown WPML language creates nothing', el3_page_ids() === $before_ids, el3_page_ids() );

		$ok_lang = el3_create_confirmed( array( 'title' => 'Arabic Landing', 'language' => 'ar', 'template' => 'elementor_canvas' ) );
		check( 'active WPML language succeeds', ! is_wp_error( $ok_lang ) && true === $ok_lang['applied'] && 'ar' === $ok_lang['language'], $ok_lang );
		$pid = is_array( $ok_lang ) ? (int) $ok_lang['page_id'] : 0;
		check( 'WPML language details set on created draft', isset( $GLOBALS['el3_wpml_langs'][ $pid ] ) && 'ar' === $GLOBALS['el3_wpml_langs'][ $pid ]['language_code'], $GLOBALS['el3_wpml_langs'] );
		finish();
	}

	/* ---- Manifest check. ---- */
	el3_reset();
	$defs = array_keys( WPCMCP_Module_Registry::definitions() );
	check( 'elementor-page-create is registered', in_array( WPT_PREFIX . 'elementor-page-create', $defs, true ), $defs );

	/* ---- Dry run creates nothing. ---- */
	el3_reset();
	$before_ids = el3_page_ids();
	$dry        = call( 'elementor-page-create', array( 'title' => 'Dry Run Page', 'template' => 'elementor_canvas', 'hide_title' => true, 'starter' => 'container', 'dry_run' => true ) );
	check( 'dry run succeeds and reports dry_run=true', ! is_wp_error( $dry ) && true === $dry['dry_run'] && false === $dry['applied'] && 0 === $dry['page_id'] && '' !== $dry['state_hash'], $dry );
	check( 'dry run creates no post', el3_page_ids() === $before_ids, el3_page_ids() );

	/* ---- Confirmation required without dry_run. ---- */
	$no_confirm = call( 'elementor-page-create', array( 'title' => 'Dry Run Page' ) );
	check( 'missing confirm is refused', 'wpcmcp_confirmation_required' === code( $no_confirm ), $no_confirm );
	check( 'missing confirm creates nothing', el3_page_ids() === $before_ids, el3_page_ids() );

	/* ---- Each template value stores the right meta + hide_title + returned state_hash matches WPCMCP_Elementor_Document::state(). ---- */
	$templates = array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
	foreach ( $templates as $index => $tpl ) {
		el3_reset();
		$hide = ( 1 === $index % 2 );
		$res  = el3_create_confirmed( array(
			'title'      => 'Template Test ' . $tpl,
			'slug'       => 'tpl-' . $tpl,
			'parent_id'  => 50,
			'template'   => $tpl,
			'hide_title' => $hide,
			'starter'    => 'none',
		) );
		check( "template $tpl succeeds", ! is_wp_error( $res ) && true === $res['applied'] && 'draft' === $res['status'] && $tpl === $res['template'] && $hide === $res['hide_title'], $res );
		$pid  = is_array( $res ) ? (int) $res['page_id'] : 0;
		$post = get_post( $pid );
		check( "template $tpl: draft page with parent and slug", $post && 'page' === $post->post_type && 'draft' === $post->post_status && 50 === (int) $post->post_parent && 'tpl-' . $tpl === $post->post_name, $post );
		check( "template $tpl: _elementor_edit_mode is builder", 'builder' === get_post_meta( $pid, '_elementor_edit_mode', true ), get_post_meta( $pid, '_elementor_edit_mode', true ) );
		check( "template $tpl: _elementor_template_type stored", '' !== (string) get_post_meta( $pid, '_elementor_template_type', true ), get_post_meta( $pid, '_elementor_template_type', true ) );
		check( "template $tpl: _elementor_version stored", ELEMENTOR_VERSION === get_post_meta( $pid, '_elementor_version', true ), get_post_meta( $pid, '_elementor_version', true ) );
		check( "template $tpl: _wp_page_template equals $tpl", $tpl === get_post_meta( $pid, '_wp_page_template', true ), get_post_meta( $pid, '_wp_page_template', true ) );
		$page_settings = get_post_meta( $pid, '_elementor_page_settings', true );
		if ( $hide ) {
			check( "template $tpl: hide_title stored as yes", is_array( $page_settings ) && isset( $page_settings['hide_title'] ) && 'yes' === $page_settings['hide_title'], $page_settings );
		} else {
			check( "template $tpl: hide_title not set when false", ! is_array( $page_settings ) || empty( $page_settings['hide_title'] ), $page_settings );
		}
		check( "template $tpl: edit_url and elementor_editor_url returned", false !== strpos( $res['edit_url'], "post={$pid}&action=edit" ) && false !== strpos( $res['elementor_editor_url'], "post={$pid}&action=elementor" ), $res );

		// The returned state_hash must equal the hash in the next elementor-edit dry run (WPCMCP_Elementor_Document::state()).
		$doc_state = WPCMCP_Elementor_Document::state( $pid );
		check( "template $tpl: state_hash matches WPCMCP_Elementor_Document::state()", is_array( $doc_state ) && WPCMCP_Guard::state_hash( $doc_state ) === $res['state_hash'], array( 'got' => $res['state_hash'], 'doc' => is_array( $doc_state ) ? WPCMCP_Guard::state_hash( $doc_state ) : $doc_state ) );
		check( "template $tpl: state_hash matches public_view", is_array( $doc_state ) && WPCMCP_Elementor_Document::public_view( $doc_state )['state_hash'] === $res['state_hash'] );
	}

	/* ---- Starter container: one empty container with server-made ID, saved via save_exact(), matching WPCMCP_Elementor_Document state_hash. ---- */
	el3_reset();
	$starter_res = el3_create_confirmed( array( 'title' => 'Container Starter', 'template' => 'elementor_header_footer', 'starter' => 'container' ) );
	check( 'starter container succeeds', ! is_wp_error( $starter_res ) && true === $starter_res['applied'] && 'container' === $starter_res['starter'], $starter_res );
	$spid     = is_array( $starter_res ) ? (int) $starter_res['page_id'] : 0;
	$elements = WPCMCP_Elementor_Support::get_raw_data( $spid );
	check( 'starter container creates exactly one empty container with server-made ID', is_array( $elements ) && 1 === count( $elements ) && 'container' === $elements[0]['elType'] && ! empty( $elements[0]['id'] ) && is_string( $elements[0]['id'] ) && array() === $elements[0]['elements'], $elements );
	check( 'starter container regenerated page CSS via save_exact()', in_array( $spid, \Elementor\Core\Files\CSS\Post::$updated, true ), \Elementor\Core\Files\CSS\Post::$updated );
	$sdoc = WPCMCP_Elementor_Document::state( $spid );
	check( 'starter container state_hash matches WPCMCP_Elementor_Document::state()', is_array( $sdoc ) && WPCMCP_Guard::state_hash( $sdoc ) === $starter_res['state_hash'], $starter_res );

	// elementor-edit starts from the returned hash, without a dry run of its own.
	foreach ( array( 'none', 'container' ) as $starter ) {
		el3_reset();
		$made  = el3_create_confirmed( array( 'title' => 'Edit Next', 'starter' => $starter, 'hide_title' => true ) );
		$batch = array( 'post_id' => $made['page_id'], 'operations' => array( array( 'op' => 'add', 'parent_id' => 'document', 'position' => 0, 'element' => array( 'type' => 'container' ) ) ) );
		$next  = call( 'elementor-edit', $batch + array( 'dry_run' => true ) );
		check( "starter $starter: the next elementor-edit dry run has the same hash", ! is_wp_error( $next ) && $next['state_hash'] === $made['state_hash'], $next );
		$edit = call( 'elementor-edit', $batch + array( 'confirm' => true, 'expected_state_hash' => $made['state_hash'] ) );
		check( "starter $starter: elementor-edit accepts the returned hash", ! is_wp_error( $edit ) && true === $edit['applied'], $edit );
	}

	/* ---- The container feature is off by default on sites older than Elementor 3.16. The editor would hide the starter. ---- */
	foreach ( array( 'not registered', 'no elements manager' ) as $label ) {
		el3_reset();
		$before_ids = el3_page_ids();
		if ( 'not registered' === $label ) {
			\Elementor\Plugin::$instance->elements_manager->types = array();
		} else {
			\Elementor\Plugin::$instance->elements_manager = null;
		}
		$r = call( 'elementor-page-create', array( 'title' => 'No Container', 'starter' => 'container', 'dry_run' => true ) );
		check( "starter container refused: $label", 'wpcmcp_elementor_container_inactive' === code( $r ) && 409 === err( $r, 'status' ) && el3_page_ids() === $before_ids, $r );
		$r = el3_create_confirmed( array( 'title' => 'No Container' ) );
		check( "starter none still works: $label", ! is_wp_error( $r ) && true === $r['applied'], $r );
	}

	/* ---- Another plugin's hook throws while WordPress is still inserting, so wp_insert_post() never returns the ID. ---- */
	el3_reset();
	$before_ids = el3_page_ids();
	$throwing   = static function ( $new, $old, $post ) {
		if ( 'page' === $post->post_type && 'Hook Throws' === $post->post_title ) {
			// A hook may also insert its own page first. That page is not ours to delete.
			wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Made by a hook' ) );
			throw new RuntimeException( 'hook failed' );
		}
	};
	add_action( 'transition_post_status', $throwing, 10, 3 );
	$GLOBALS['wps']['posts'] = new EL3_Posts( $GLOBALS['wps']['posts'] );
	$thrown = el3_create_confirmed( array( 'title' => 'Hook Throws' ) );
	$left   = array_column( array_filter( $GLOBALS['wps']['posts']->getArrayCopy(), static function ( $p ) { return 'page' === $p->post_type; } ), 'post_title' );
	check( 'a throwing insert hook fails the write and rolls back', 'wpcmcp_write_failed' === code( $thrown ) && true === err( $thrown, 'rolled_back' ), $thrown );
	check( 'only the draft of this call is deleted after a throwing hook', array( 'Existing Parent', 'Trashed Parent', 'Made by a hook' ) === array_values( $left ), $left );
	remove_all_filters( 'transition_post_status' );
	$r = el3_create_confirmed( array( 'title' => 'After The Hook' ) );
	wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Later' ) );
	check( 'the listener is removed after the insert', ! is_wp_error( $r ) && empty( $GLOBALS['wps_hooks']['transition_post_status'][ PHP_INT_MIN ] ), $r );

	/* ---- Same title again with the old hash: wpcmcp_edit_conflict. ---- */
	el3_reset();
	$dry1 = call( 'elementor-page-create', array( 'title' => 'Duplicate Title Test', 'dry_run' => true ) );
	$ok1  = call( 'elementor-page-create', array( 'title' => 'Duplicate Title Test', 'confirm' => true, 'expected_state_hash' => $dry1['state_hash'] ) );
	check( 'first create with title succeeds', ! is_wp_error( $ok1 ) && true === $ok1['applied'], $ok1 );
	$ids_after_first = el3_page_ids();
	$conflict        = call( 'elementor-page-create', array( 'title' => 'Duplicate Title Test', 'confirm' => true, 'expected_state_hash' => $dry1['state_hash'] ) );
	check( 'same title again with old hash returns wpcmcp_edit_conflict', 'wpcmcp_edit_conflict' === code( $conflict ) && 409 === err( $conflict, 'status' ) && '' !== (string) err( $conflict, 'current_state_hash' ), $conflict );
	check( 'conflict creates no second post', el3_page_ids() === $ids_after_first, el3_page_ids() );

	/* ---- Elementor save fails: draft is gone, no other post touched. ---- */
	el3_reset();
	$before_ids              = el3_page_ids();
	EL3_Document::$fail_save = true;
	$failed_save             = el3_create_confirmed( array( 'title' => 'Fail Save Page' ) );
	check( 'Elementor save returning false fails write and rolls back', 'wpcmcp_write_failed' === code( $failed_save ) && true === err( $failed_save, 'rolled_back' ), $failed_save );
	check( 'failed save deletes only the created draft, no other post touched', el3_page_ids() === $before_ids && null !== get_post( 50 ) && null !== get_post( 51 ) && null !== get_post( 52 ), el3_page_ids() );

	el3_reset();
	$before_ids               = el3_page_ids();
	EL3_Document::$throw_save = true;
	$thrown_save              = el3_create_confirmed( array( 'title' => 'Throw Save Page' ) );
	check( 'Elementor save throwing fails write and rolls back', 'wpcmcp_write_failed' === code( $thrown_save ) && true === err( $thrown_save, 'rolled_back' ), $thrown_save );
	check( 'thrown save leaves existing posts untouched', el3_page_ids() === $before_ids, el3_page_ids() );

	el3_reset();
	$before_ids                         = el3_page_ids();
	\Elementor\Core\Files\CSS\Post::$fail = true;
	$css_fail                           = el3_create_confirmed( array( 'title' => 'CSS Fail Container', 'starter' => 'container' ) );
	check( 'starter container CSS failure fails write and rolls back', 'wpcmcp_write_failed' === code( $css_fail ) && true === err( $css_fail, 'rolled_back' ), $css_fail );
	check( 'starter container failure deletes draft and touches no other post', el3_page_ids() === $before_ids, el3_page_ids() );

	el3_reset();
	$before_ids                 = el3_page_ids();
	EL3_Document::$omit_version = true;
	$missing_meta               = el3_create_confirmed( array( 'title' => 'Missing Version Meta' ) );
	check( 'missing _elementor_version fails verify and rolls back', 'wpcmcp_write_failed' === code( $missing_meta ) && true === err( $missing_meta, 'rolled_back' ), $missing_meta );
	check( 'missing meta deletes draft', el3_page_ids() === $before_ids, el3_page_ids() );

	/* ---- Unknown template, language without WPML, parent in Trash, non-page parent, forbidden parent. ---- */
	el3_reset();
	$before_ids = el3_page_ids();
	$bad_tpl    = call( 'elementor-page-create', array( 'title' => 'Bad Tpl', 'template' => 'custom_unknown', 'dry_run' => true ) );
	check( 'unknown template refused', is_wp_error( $bad_tpl ) && 400 === err( $bad_tpl, 'status' ), $bad_tpl );

	$no_wpml = call( 'elementor-page-create', array( 'title' => 'Lang Without WPML', 'language' => 'ar', 'dry_run' => true ) );
	check( 'language without WPML refused', 'wpcmcp_wpml_inactive' === code( $no_wpml ) && 409 === err( $no_wpml, 'status' ), $no_wpml );

	$trash_parent = call( 'elementor-page-create', array( 'title' => 'Trashed Parent Test', 'parent_id' => 51, 'dry_run' => true ) );
	check( 'parent in Trash refused', 'wpcmcp_parent_not_found' === code( $trash_parent ) && 400 === err( $trash_parent, 'status' ), $trash_parent );

	$post_parent = call( 'elementor-page-create', array( 'title' => 'Post Parent Test', 'parent_id' => 52, 'dry_run' => true ) );
	check( 'non-page parent refused', 'wpcmcp_parent_not_found' === code( $post_parent ) && 400 === err( $post_parent, 'status' ), $post_parent );

	$GLOBALS['wps']['denied'] = array( 'edit_post:50' );
	$forbid_parent            = call( 'elementor-page-create', array( 'title' => 'Forbidden Parent Test', 'parent_id' => 50, 'dry_run' => true ) );
	check( 'parent without edit_post refused', 'wpcmcp_parent_forbidden' === code( $forbid_parent ) && 403 === err( $forbid_parent, 'status' ), $forbid_parent );

	$GLOBALS['wps']['denied'] = array();
	$GLOBALS['wps']['post_types']['page']->cap->create_posts = 'create_custom_pages';
	$GLOBALS['wps']['denied'] = array( 'create_custom_pages' );
	$no_create_cap            = call( 'elementor-page-create', array( 'title' => 'No Create Cap', 'dry_run' => true ) );
	check( 'missing page create_posts capability refused', 'wpcmcp_forbidden' === code( $no_create_cap ) && 403 === err( $no_create_cap, 'status' ), $no_create_cap );

	check( 'all refused inputs created nothing', el3_page_ids() === $before_ids, el3_page_ids() );

	/* ---- Guardrail on type page refuses the write. ---- */
	el3_reset();
	$before_ids = el3_page_ids();
	update_option( 'wpcmcp_guardrails', array(
		'version'      => 1,
		'rules'        => array( array( 'id' => 'no-pages', 'type' => 'post_type', 'value' => 'page', 'note' => 'Pages locked' ) ),
		'managed_code' => 'allow',
	) );
	$blocked = call( 'elementor-page-create', array( 'title' => 'Blocked Page', 'dry_run' => true ) );
	check( 'guardrail on post_type page refuses write', 'wpcmcp_guardrail_blocked' === code( $blocked ) && 403 === err( $blocked, 'status' ), $blocked );
	check( 'guardrail refusal creates nothing', el3_page_ids() === $before_ids, el3_page_ids() );

	/* ---- Title with quotes, a backslash and Arabic stored exactly. ---- */
	el3_reset();
	$tricky_title = "صفحة \"الاقتباس\" \\ 'مفرد' واختبار";
	$tricky_dry   = call( 'elementor-page-create', array( 'title' => $tricky_title, 'dry_run' => true ) );
	$tricky_res   = call( 'elementor-page-create', array( 'title' => $tricky_title, 'confirm' => true, 'expected_state_hash' => $tricky_dry['state_hash'] ) );
	check( 'tricky title with quotes, backslash and Arabic succeeds', ! is_wp_error( $tricky_res ) && true === $tricky_res['applied'], $tricky_res );
	$tpost = is_array( $tricky_res ) ? get_post( (int) $tricky_res['page_id'] ) : null;
	check( 'tricky title stored exactly', $tpost && $tricky_title === (string) $tpost->post_title, $tpost ? $tpost->post_title : null );
	$tricky_retry = call( 'elementor-page-create', array( 'title' => $tricky_title, 'confirm' => true, 'expected_state_hash' => $tricky_dry['state_hash'] ) );
	check( 'tricky title retry with old hash returns wpcmcp_edit_conflict', 'wpcmcp_edit_conflict' === code( $tricky_retry ), $tricky_retry );

	/* ---- Run WPML active scenario in a child process (ICL_SITEPRESS_VERSION is a constant). ---- */
	$out = array();
	$rc  = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' with-wpml', $out, $rc );
	check( 'WPML active scenario passes', 0 === $rc, implode( "\n", $out ) );

	finish();
}
