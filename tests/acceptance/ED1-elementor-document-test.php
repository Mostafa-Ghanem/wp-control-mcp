<?php
/** ED1: shared Elementor document state, exact restore and widget policy. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $fail = false;
		public static $seen = array(); // The page settings that each CSS generation used.
		private $post_id;
		public static function create( $post_id ) { return new self( $post_id ); }
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public function update() {
			self::$seen[] = \Elementor\Core\Settings\Manager::get_settings_managers( 'page' )->model( $this->post_id );
			if ( self::$fail ) { throw new \RuntimeException( 'css failed at C:\\secret\\path' ); }
		}
		public function delete() {}
	}
}

namespace Elementor\Core\Settings {
	/** Like the page settings manager of 4.4.4: it keeps one model per post until save_settings() drops it. */
	class Page_Stub {
		public $cache = array();
		public $css_fails = false; // 4.4.4 rebuilds the CSS inside save_settings().
		public function model( $id ) {
			if ( ! isset( $this->cache[ $id ] ) ) { $this->cache[ $id ] = \get_post_meta( $id, '_elementor_page_settings', true ); }
			return $this->cache[ $id ];
		}
		public function save_settings( array $settings, $id = 0 ) {
			if ( $settings ) { \update_metadata( 'post', $id, '_elementor_page_settings', \wp_slash( $settings ) ); } else { \delete_post_meta( $id, '_elementor_page_settings' ); }
			unset( $this->cache[ $id ] );
			if ( $this->css_fails ) { throw new \RuntimeException( 'css failed' ); }
		}
	}
	class Manager {
		public static $page;
		public static function get_settings_managers( $name ) { return self::$page; }
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	function update_metadata( $type, $id, $key, $value ) { return update_post_meta( $id, $key, $value ); }
	function wp_get_post_revisions( $id, $args = array() ) {
		$out = array();
		foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'revision' === $p->post_type && (int) $p->post_parent === (int) $id && ( ! isset( $args['name'] ) || $args['name'] === $p->post_name ) ) { $out[] = clone $p; } }
		return $out;
	}

	/** Behaves like Document::save() of Elementor 4.4.4 where it matters here. */
	class ED1_Document {
		public $id;
		public $editable = true;
		public $saves = array();
		public function __construct( $id ) { $this->id = $id; }
		public function is_built_with_elementor() { return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true ); }
		public function is_editable_by_current_user() { return $this->editable && current_user_can( 'edit_post', $this->id ); }
		public function get_newer_autosave() { return false; }
		public function get_elements_data() {
			$data = json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true );
			return is_array( $data ) ? $data : array();
		}
		public function save( $data ) {
			$this->saves[] = $data;
			$elements = $data['elements'];
			if ( ! current_user_can( 'unfiltered_html' ) ) { $elements = $this->filter( $elements ); }
			update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );
			update_post_meta( $this->id, '_elementor_element_cache', 'stale' );
			update_post_meta( $this->id, '_elementor_version', '4.4.4' );
			wp_update_post( array( 'ID' => $this->id ) ); // save_plain_text() of Elementor moves modified_gmt.
			return true;
		}
		private function filter( $v ) {
			if ( is_array( $v ) ) { return array_map( array( $this, 'filter' ), $v ); }
			return is_string( $v ) ? preg_replace( '#</?(?:script|iframe)\b[^>]*>#i', '', $v ) : $v;
		}
	}
	class ED1_Documents {
		public $docs = array();
		public function get( $id ) { if ( ! isset( $this->docs[ $id ] ) ) { $this->docs[ $id ] = new ED1_Document( $id ); } return $this->docs[ $id ]; }
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	// The registry boots only once, so all three are loaded before that.
	foreach ( array( 'checkpoint-info', 'rollback', 'elementor-document' ) as $slug ) {
		need( "modules/$slug/module.php" );
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	const ED1_HTML = "<script>var a = \"q\\\\n\";</script><iframe src=\"https://example.test/?a=1&b=2\"></iframe> مرحبا 'x' \\ 😀";
	const ED1_SECRET = 'SECRET-SETTING عنوان "x" \\y';

	function ed1_widget( $id, $type, $settings = array() ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array() ); }
	function ed1_box( $id, $elements = array(), $settings = array() ) { return array( 'id' => $id, 'elType' => 'container', 'settings' => $settings, 'elements' => $elements ); }
	function ed1_tree() {
		return array( ed1_box( 'box', array(
			ed1_widget( 'head', 'heading', array( 'title' => ED1_SECRET, '__globals__' => array( 'title_color' => 'globals/colors?id=primary' ) ) ),
			ed1_widget( 'raw', 'html', array( 'html' => ED1_HTML ) ),
			ed1_widget( 'list', 'icon-list', array( 'icon_list' => array( array( '_id' => 'a1', 'text' => 'واحد', 'link' => array( 'url' => '#a' ) ) ) ) ),
		) ) );
	}
	function ed1_settings() { return array( 'hide_title' => 'yes', 'background_color' => '#000', 'custom' => ED1_SECRET ); }

	function ed1_setup( $type = 'page', $status = 'draft' ) {
		wps_reset();
		$GLOBALS['wps']['denied'] = array( 'unfiltered_html' );
		\Elementor\Core\Files\CSS\Post::$fail = false;
		\Elementor\Core\Files\CSS\Post::$seen = array();
		\Elementor\Core\Settings\Manager::$page = new \Elementor\Core\Settings\Page_Stub();
		\Elementor\Plugin::$instance = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new ED1_Documents();
		wps_post( 5, array( 'post_type' => $type, 'post_status' => $status, 'post_title' => 'صفحة "A" \\ B' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( ed1_tree() ) ) );
		update_post_meta( 5, '_elementor_page_settings', wp_slash( ed1_settings() ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( 5, '_elementor_edit_mode', 'builder' );
		return \Elementor\Plugin::$instance->documents->get( 5 );
	}
	function ed1_state() { return WPCMCP_Elementor_Document::state( 5 ); }
	function ed1_damage() {
		$tree = ed1_tree();
		$tree[0]['elements'][0]['settings']['title'] = 'Changed';
		array_pop( $tree[0]['elements'] );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
		update_post_meta( 5, '_elementor_page_settings', wp_slash( array( 'hide_title' => '', 'added' => 'new' ) ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_header_footer' );
		\Elementor\Core\Settings\Manager::$page->model( 5 ); // A CSS build earlier in this request cached the damaged settings.
	}
	function ed1_without_time( $s ) { unset( $s['modified_gmt'] ); return WPCMCP_Guard::state_hash( $s ); }

	// State.
	ed1_setup();
	$s = ed1_state();
	$keys = array( 'id', 'post_type', 'status', 'title', 'modified_gmt', 'elements', 'page_settings', 'template', 'edit_mode' );
	check( 'state has exactly the documented keys', is_array( $s ) && $keys === array_keys( $s ), $s );
	check( 'state holds the values', 5 === $s['id'] && 'page' === $s['post_type'] && 'draft' === $s['status'] && 'elementor_canvas' === $s['template'] && 'builder' === $s['edit_mode'] && ed1_settings() === $s['page_settings'] && ed1_tree() === $s['elements'], $s );
	ed1_setup( 'elementor_library' );
	check( 'elementor_library is supported', is_array( ed1_state() ) );
	ed1_setup( 'post' );
	check( 'other post types are refused', 'wpcmcp_page_not_found' === code( ed1_state() ), ed1_state() );
	ed1_setup();
	delete_post_meta( 5, '_elementor_edit_mode' );
	check( 'a page that is not built with Elementor is refused', 'wpcmcp_not_elementor_page' === code( ed1_state() ), ed1_state() );
	ed1_setup();
	update_post_meta( 5, '_elementor_data', '{broken' );
	check( 'unreadable stored data is refused', 'wpcmcp_elementor_data_invalid' === code( ed1_state() ), ed1_state() );

	// Lock, autosave, no edit_post.
	ed1_setup();
	update_post_meta( 5, '_edit_lock', time() . ':3' );
	$r = ed1_state();
	check( 'a lock is refused', 'wpcmcp_content_locked' === code( $r ) && 409 === err( $r, 'status' ), $r );
	ed1_setup();
	wps_post( 90, array( 'post_type' => 'revision', 'post_parent' => 5, 'post_name' => '5-autosave-v1', 'post_modified_gmt' => '2026-03-03 00:00:00', 'post_author' => 3 ) );
	$r = ed1_state();
	check( 'a newer autosave of any user is refused', 'wpcmcp_elementor_staged_changes' === code( $r ) && 409 === err( $r, 'status' ), $r );
	ed1_setup();
	wps_post( 90, array( 'post_type' => 'revision', 'post_parent' => 5, 'post_name' => '5-autosave-v1', 'post_modified_gmt' => '2025-01-01 00:00:00' ) );
	check( 'an older autosave does not block', is_array( ed1_state() ) );
	ed1_setup();
	$GLOBALS['wps']['denied'][] = 'edit_post:5';
	$r = ed1_state();
	check( 'no edit_post is refused', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );

	// Restore: exact, without unfiltered_html.
	$doc = ed1_setup();
	$before = ed1_state();
	ed1_damage();
	$r = WPCMCP_Elementor_Document::restore( 5, $before );
	$after = ed1_state();
	check( 'restore succeeds', true === $r, $r );
	check( 'state, restore and state give the same hash apart from modified_gmt', ed1_without_time( $before ) === ed1_without_time( $after ), $after );
	check( 'same() agrees although modified_gmt moved', $before['modified_gmt'] !== $after['modified_gmt'] && WPCMCP_Elementor_Document::same( $after, $before ) );
	check( 'the HTML widget is exact', ED1_HTML === $after['elements'][0]['elements'][1]['settings']['html'] );
	check( 'page settings are exact and the added key is gone', ed1_settings() === get_post_meta( 5, '_elementor_page_settings', true ), get_post_meta( 5, '_elementor_page_settings', true ) );
	check( 'the template is exact', 'elementor_canvas' === get_post_meta( 5, '_wp_page_template', true ) );
	check( 'no element cache is left', '' === get_post_meta( 5, '_elementor_element_cache', true ) );
	$css = \Elementor\Core\Files\CSS\Post::$seen;
	check( 'the last CSS build used the restored page settings, not a cached copy', ed1_settings() === end( $css ), $css );
	check( 'only elements go through Document::save(), so the status cannot change', array( 'elements' ) === array_keys( $doc->saves[0] ), $doc->saves );

	// Keys that were not there are removed.
	ed1_setup();
	delete_post_meta( 5, '_elementor_page_settings' );
	delete_post_meta( 5, '_wp_page_template' );
	$bare = ed1_state();
	check( 'missing meta is null', null === $bare['page_settings'] && null === $bare['template'], $bare );
	ed1_damage();
	$r = WPCMCP_Elementor_Document::restore( 5, $bare );
	check( 'meta that was not there is removed', true === $r && ! metadata_exists( 'post', 5, '_elementor_page_settings' ) && ! metadata_exists( 'post', 5, '_wp_page_template' ), $r );

	// Published in the meantime.
	ed1_setup();
	$before = ed1_state();
	ed1_damage();
	wp_update_post( array( 'ID' => 5, 'post_status' => 'publish' ) );
	$r = WPCMCP_Elementor_Document::restore( 5, $before );
	check( 'restore keeps a status published in the meantime', true === $r && 'publish' === get_post( 5 )->post_status, $r );
	check( 'same() reports the status difference', ! WPCMCP_Elementor_Document::same( ed1_state(), $before ) );
	check( 'same() sees a change in any other field', ! WPCMCP_Elementor_Document::same( array( 'template' => 'x' ) + $before, $before ) && ! WPCMCP_Elementor_Document::same( array( 'title' => 'x' ) + $before, $before ) && ! WPCMCP_Elementor_Document::same( new WP_Error( 'x' ), $before ) );

	// Bad restore input writes nothing.
	$doc = ed1_setup();
	$good = ed1_state();
	$other = $good; $other['id'] = 6;
	$short = $good; unset( $short['page_settings'] );
	foreach ( array( 'another document' => $other, 'a missing key' => $short, 'not an array' => 'x' ) as $what => $bad ) {
		check( "restore refuses $what", is_wp_error( WPCMCP_Elementor_Document::restore( 5, $bad ) ) && array() === $doc->saves );
	}
	$GLOBALS['wps']['denied'][] = 'edit_post:5';
	check( 'restore refuses without edit_post', 'wpcmcp_forbidden' === code( WPCMCP_Elementor_Document::restore( 5, $good ) ) && array() === $doc->saves );
	$doc = ed1_setup();
	$before = ed1_state();
	$doc->editable = false;
	ed1_damage();
	$r = WPCMCP_Elementor_Document::restore( 5, $before );
	check( 'a document that refuses the user gets no meta write', is_wp_error( $r ) && 'elementor_header_footer' === get_post_meta( 5, '_wp_page_template', true ), $r );

	// A CSS failure is reported, and the data is still restored.
	ed1_setup();
	$before = ed1_state();
	ed1_damage();
	\Elementor\Core\Files\CSS\Post::$fail = true;
	$r = WPCMCP_Elementor_Document::restore( 5, $before );
	check( 'a CSS failure is an error without the exception text', 'wpcmcp_elementor_css_failed' === code( $r ) && false === strpos( $r->get_error_message(), 'secret' ), $r );
	check( 'and the document is restored anyway', WPCMCP_Elementor_Document::same( ed1_state(), $before ) );

	// public_view never holds settings.
	ed1_setup();
	$s = ed1_state();
	$p = WPCMCP_Elementor_Document::public_view( $s );
	check( 'public view has these keys only', array( 'state_hash', 'status', 'title', 'element_count', 'template' ) === array_keys( $p ), $p );
	check( 'public view counts elements and gives the state hash', 4 === $p['element_count'] && WPCMCP_Guard::state_hash( $s ) === $p['state_hash'], $p );
	check( 'public view holds no setting', false === strpos( serialize( $p ), 'SECRET' ) && false === strpos( serialize( $p ), '<script' ) );

	// The restorer, also through checkpoint-restore.
	$list = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
	check( 'elementor_document is registered with four callables', isset( $list['elementor_document'] ) && 4 === count( array_filter( array_intersect_key( $list['elementor_document'], array_flip( array( 'read', 'restore', 'same', 'public' ) ) ), 'is_callable' ) ) );
	ed1_setup();
	$cp = WPCMCP_State_Checkpoint::create( 'elementor_document', '5', 'elementor-edit', ed1_state() );
	$start = ed1_state();
	ed1_damage();
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
	check( 'dry run works', ! is_wp_error( $dry ), $dry );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => is_wp_error( $dry ) ? '' : $dry['state_hash'] ) );
	check( 'checkpoint-restore restores the document', ! is_wp_error( $r ) && true === $r['applied'] && WPCMCP_Elementor_Document::same( ed1_state(), $start ), $r );
	foreach ( array( 'dry run' => $dry, 'result' => $r ) as $what => $answer ) {
		$text = serialize( is_wp_error( $answer ) ? $answer->get_error_data() : $answer );
		check( "checkpoint-restore $what never contains settings", false === strpos( $text, 'SECRET' ) && false === strpos( $text, '<script' ) && false === strpos( $text, 'hide_title' ), $text );
	}
	check( 'the checkpoint is described as restorable', ! is_wp_error( $r ) && true === $r['checkpoint']['restorable'], $r );

	ed1_setup();
	$cp = WPCMCP_State_Checkpoint::create( 'elementor_document', '5', 'elementor-edit', ed1_state() );
	// Published and renamed since the checkpoint: the data comes back, the status and the title stay as they are now.
	ed1_damage();
	wp_update_post( array( 'ID' => 5, 'post_status' => 'publish', 'post_title' => 'Renamed' ) );
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	$now = ed1_state();
	check( 'a document published and renamed since the checkpoint is restored', ! is_wp_error( $r ) && true === $r['applied'] && ed1_tree() === $now['elements'] && ed1_settings() === $now['page_settings'] && 'elementor_canvas' === $now['template'], $r );
	check( 'and keeps its present status and title', 'publish' === $now['status'] && 'Renamed' === $now['title'], $now );
	check( 'the client sees the present status before it confirms', 'publish' === $dry['before']['status'] && 'Renamed' === $dry['before']['title'], $dry );
	check( 'the answer says that status and title were not restored, and that the CSS was built', ! is_wp_error( $r ) && array( 'title', 'status' ) === array_slice( $r['not_restored'], 0, 2 ) && true === $r['css_regenerated'] && false === $dry['css_regenerated'], $r );
	check( 'that restore returns no settings', false === strpos( serialize( $r ), 'SECRET' ) );

	// A status that moves during the restore is a failure, and is not reported as rolled back.
	ed1_setup();
	$cp = WPCMCP_State_Checkpoint::create( 'elementor_document', '5', 'elementor-edit', ed1_state() );
	ed1_damage();
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
	\Elementor\Plugin::$instance->documents->docs[5] = new class( 5 ) extends ED1_Document {
		public function save( $data ) { parent::save( $data ); wp_update_post( array( 'ID' => $this->id, 'post_status' => 'publish' ) ); return true; }
	};
	$r = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( 'a status that moves during the restore fails and is not called rolled back', 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_verify_failed' === err( $r, 'cause' ) && false === err( $r, 'rolled_back' ), $r );
	check( 'the failed restore returns no settings', false === strpos( serialize( is_wp_error( $r ) ? $r->get_error_data() : $r ), 'SECRET' ) );

	// The settings manager builds CSS too. When that fails, everything after it must still be restored.
	ed1_setup();
	$before = ed1_state();
	ed1_damage();
	\Elementor\Core\Settings\Manager::$page->css_fails = true;
	WPCMCP_Elementor_Document::restore( 5, $before );
	check( 'a settings manager that throws does not stop the restore half way', WPCMCP_Elementor_Document::same( ed1_state(), $before ), ed1_state() );

	// Policy: widgets.
	$allowed = array( 'container', 'heading', 'text-editor', 'image', 'button', 'icon', 'icon-box', 'image-box', 'icon-list', 'divider', 'spacer', 'counter', 'progress', 'testimonial', 'tabs', 'accordion', 'toggle', 'alert', 'social-icons', 'image-gallery', 'image-carousel', 'star-rating', 'video' );
	foreach ( $allowed as $type ) { check( "$type is allowed", true === WPCMCP_Elementor_Policy::widget_allowed( $type ) ); }
	foreach ( array( 'html', 'shortcode', 'form', 'global', 'template', 'wp-widget-text', 'code-highlight', 'e-heading', 'e-flexbox', 'HTML', 'Heading', '', array() ) as $type ) {
		check( 'refused widget ' . json_encode( $type ), false === WPCMCP_Elementor_Policy::widget_allowed( $type ) );
	}
	$add = static function ( $list ) { $list[] = 'html'; return $list; };
	add_filter( 'wpcmcp_elementor_allowed_widgets', $add );
	check( 'a filter cannot add html', false === WPCMCP_Elementor_Policy::widget_allowed( 'html' ) && true === WPCMCP_Elementor_Policy::widget_allowed( 'heading' ) );
	check( 'a filter cannot add html to a tree', is_wp_error( WPCMCP_Elementor_Policy::check_tree( array( ed1_box( 'b', array( ed1_widget( 'h', 'html' ) ) ) ) ) ) );
	remove_all_filters( 'wpcmcp_elementor_allowed_widgets' );
	add_filter( 'wpcmcp_elementor_allowed_widgets', static function () { return array( 'button', 'html' ); } );
	check( 'a filter can remove entries', true === WPCMCP_Elementor_Policy::widget_allowed( 'button' ) && false === WPCMCP_Elementor_Policy::widget_allowed( 'heading' ) && false === WPCMCP_Elementor_Policy::widget_allowed( 'html' ) );
	remove_all_filters( 'wpcmcp_elementor_allowed_widgets' );
	foreach ( array( 'returns nothing' => static function () { return null; }, 'throws' => static function () { throw new RuntimeException( 'x' ); } ) as $what => $filter ) {
		add_filter( 'wpcmcp_elementor_allowed_widgets', $filter );
		check( "a filter that $what allows nothing", false === WPCMCP_Elementor_Policy::widget_allowed( 'heading' ) );
		remove_all_filters( 'wpcmcp_elementor_allowed_widgets' );
	}

	// Policy: settings.
	wps_reset();
	wps_post( 20, array( 'post_type' => 'attachment' ) );
	wps_post( 21, array( 'post_type' => 'page' ) );
	$ok = array(
		'title'    => 'مرحبا "x" \\ y',
		'link'     => array( 'url' => 'https://example.test/a?b=1', 'is_external' => 'on', 'custom_attributes' => '' ),
		'image'    => array( 'id' => 20, 'url' => 'https://example.test/i.png' ),
		'icon_list' => array( array( 'link' => array( 'url' => 'mailto:a@example.test' ) ), array( 'link' => array( 'url' => 'tel:+20100' ) ), array( 'link' => array( 'url' => '#top' ) ), array( 'link' => array( 'url' => '/about' ) ), array( 'link' => array( 'url' => 'about/us' ) ), array( 'link' => array( 'url' => 'HTTP://example.test' ) ), array( 'link' => array( 'url' => '' ) ) ),
		'_element_id' => 'my_id-1',
		'selected_image' => array( 'id' => '', 'url' => 'https://example.test/placeholder.png' ),
	);
	$r = WPCMCP_Elementor_Policy::check_settings( 'icon-list', $ok );
	check( 'good settings pass and are returned', is_array( $r ) && isset( $r['title'], $r['icon_list'] ), $r );
	$links = array(
		'javascript:' => 'javascript:alert(1)', 'data:' => 'data:text/html;base64,AAAA', 'a mixed-case scheme' => 'JaVaScRiPt:alert(1)', 'mixed-case data' => 'DaTa:text/html,x',
		'a tab inside the scheme' => "java\tscript:alert(1)", 'an entity colon' => 'javascript&#58;alert(1)', 'vbscript' => 'vbscript:x', 'file' => 'file:///etc/passwd', 'ftp' => 'ftp://example.test', 'protocol relative' => '//evil.test', 'backslashes' => '\\\\evil.test', 'leading space data' => '  data:text/html,x',
	);
	foreach ( $links as $what => $url ) {
		check( "$what in a link is refused", is_wp_error( WPCMCP_Elementor_Policy::check_settings( 'button', array( 'link' => array( 'url' => $url ) ) ) ), $url );
		check( "$what nested in a repeater is refused", is_wp_error( WPCMCP_Elementor_Policy::check_settings( 'icon-list', array( 'icon_list' => array( array( 'text' => 'a' ), array( 'link' => array( 'url' => $url ) ) ) ) ) ), $url );
	}
	check( 'a bad URL in a _url setting is refused', is_wp_error( WPCMCP_Elementor_Policy::check_settings( 'video', array( 'youtube_url' => 'data:text/html,x' ) ) ) );
	foreach ( array(
		'custom_attributes' => array( 'link' => array( 'url' => '/a', 'custom_attributes' => 'onx|1' ) ),
		'custom_attributes on top' => array( 'custom_attributes' => 'a|b' ),
		'custom_css' => array( 'custom_css' => 'selector{}' ),
		'__dynamic__' => array( 'link' => array( '__dynamic__' => array( 'url' => 'x' ) ) ),
		'_element_id with a space' => array( '_element_id' => 'a b' ),
		'_element_id with a quote' => array( '_element_id' => 'a"b' ),
		'_element_id that is not text' => array( '_element_id' => array( 'x' ) ),
		'a media ID of a page' => array( 'image' => array( 'id' => 21, 'url' => '/x.png' ) ),
		'a missing media ID in a gallery' => array( 'gallery' => array( array( 'id' => 999, 'url' => '/x.png' ) ) ),
		'a media ID without url' => array( 'image' => array( 'id' => 21 ) ),
		'a list, not an object' => array( 'a', 'b' ),
	) as $what => $settings ) {
		check( "$what is refused", is_wp_error( WPCMCP_Elementor_Policy::check_settings( 'image', $settings ) ), $settings );
	}

	// Policy: tree.
	$many = static function ( $n ) { $out = array(); for ( $i = 0; $i < $n; $i++ ) { $out[] = ed1_widget( "w$i", 'heading' ); } return $out; };
	$deep = static function ( $levels ) { $node = ed1_box( 'd' . $levels ); for ( $i = $levels - 1; $i > 0; $i-- ) { $node = ed1_box( "d$i", array( $node ) ); } return array( $node ); };
	check( '500 elements pass', true === WPCMCP_Elementor_Policy::check_tree( array( ed1_box( 'r', $many( 499 ) ) ) ) );
	check( '501 elements are refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( array( ed1_box( 'r', $many( 500 ) ) ) ) ) );
	check( 'depth 12 passes', true === WPCMCP_Elementor_Policy::check_tree( $deep( 12 ) ) );
	check( 'depth 13 is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $deep( 13 ) ) ) );
	check( 'more than 1 MB is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( array( ed1_widget( 'a', 'heading', array( 'title' => str_repeat( 'x', 1048576 ) ) ) ) ) ) );
	check( 'a duplicate ID is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( array( ed1_box( 'a', array( ed1_widget( 'a', 'heading' ) ) ) ) ) ) );
	$with_child = ed1_widget( 'w', 'heading' ); $with_child['elements'] = array( ed1_widget( 'c', 'heading' ) );
	check( 'a child in a widget is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( array( $with_child ) ) ) );
	foreach ( array(
		'a new html widget' => array( ed1_widget( 'n', 'html' ) ), 'a new section' => array( array( 'id' => 's', 'elType' => 'section', 'settings' => array(), 'elements' => array() ) ),
		'an element without id' => array( array( 'elType' => 'container', 'elements' => array() ) ), 'an element that is not an object' => array( 'x' ), 'children that are not a list' => array( array( 'id' => 'a', 'elType' => 'container', 'elements' => 'x' ) ), 'not a list' => 'x',
	) as $what => $tree ) {
		check( "$what is refused", is_wp_error( WPCMCP_Elementor_Policy::check_tree( $tree ) ), $tree );
	}

	// Elements already on the page are not checked against the widget list; new or changed ones are.
	$nested = ed1_widget( 'nest', 'nested-tabs' ); $nested['elements'] = array( ed1_box( 'n1' ) );
	$legacy = array( 'id' => 'sec', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'col', 'elType' => 'column', 'settings' => array(), 'elements' => array( ed1_widget( 'old', 'shortcode', array( 'shortcode' => '[x]' ) ) ) ) ) );
	$page = array_merge( ed1_tree(), array( $legacy, $nested ) );
	check( 'an untouched page passes', true === WPCMCP_Elementor_Policy::check_tree( $page, $page ), WPCMCP_Elementor_Policy::check_tree( $page, $page ) );
	$edited = $page; $edited[0]['elements'][0]['settings']['title'] = 'new'; $edited[0]['elements'][] = ed1_widget( 'fresh', 'button' );
	check( 'an edit next to old widgets passes', true === WPCMCP_Elementor_Policy::check_tree( $edited, $page ), WPCMCP_Elementor_Policy::check_tree( $edited, $page ) );
	$moved = $page; $html = $moved[0]['elements'][1]; array_splice( $moved[0]['elements'], 1, 1 ); $moved[] = $html;
	check( 'a moved html widget is unchanged', true === WPCMCP_Elementor_Policy::check_tree( $moved, $page ) );
	$changed = $page; $changed[0]['elements'][1]['settings']['html'] = '<b>x</b>';
	check( 'a changed html widget is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $changed, $page ) ) );
	$copy = $page; $copy[0]['elements'][] = array( 'id' => 'raw2' ) + $page[0]['elements'][1];
	check( 'a copy of an html widget is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $copy, $page ) ) );
	$grown = $page; $grown[2]['elements'][] = ed1_box( 'n2' );
	check( 'a new child in an old widget is refused', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $grown, $page ) ) );

	$emptied = $page; $emptied[2]['elements'] = array();
	check( 'an old widget cannot lose its children', is_wp_error( WPCMCP_Elementor_Policy::check_tree( $emptied, $page ) ) );
	$removed = $page; array_pop( $removed );
	check( 'an old widget can be deleted as a whole', true === WPCMCP_Elementor_Policy::check_tree( $removed, $page ) );

	check( 'the module has no abilities, like its manifest', array() === WPCMCP_Elementor_Document::abilities() && '' === trim( file_get_contents( __DIR__ . '/../manifest/elementor-document.txt' ) ) );
	finish();
}
