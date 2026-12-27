<?php
/** E03: Elementor writes keep the whole tree, roll back exactly, block dynamic tags and respect the editor lock. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $fail = false;
		public static $seen = array(); // What was stored at each CSS generation.
		public static $hook = null;
		private $post_id;
		public static function create( $post_id ) { return new self( $post_id ); }
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public function update() {
			self::$seen[] = array(
				'data'  => \get_post_meta( $this->post_id, '_elementor_data', true ),
				'cache' => \get_post_meta( $this->post_id, '_elementor_element_cache', true ),
			);
			if ( self::$hook ) { call_user_func( self::$hook, $this->post_id ); }
			if ( self::$fail ) { throw new \RuntimeException( 'css failed at C:\\secret\\path' ); }
		}
		public function delete() {}
	}
}

namespace {
	// The shared stub for wp_kses_post() changes nothing. Load the stubs and the harness with a filtering one, so that "client text is filtered" means something.
	$lib   = __DIR__ . '/../lib/';
	$stubs = str_replace( 'function wp_kses_post( $s ) { return (string) $s; }', 'function wp_kses_post( $s ) { return preg_replace( "#</?(?:script|iframe)\\b[^>]*>#i", "", (string) $s ); }', file_get_contents( $lib . 'wp-stubs.php' ), $replaced );
	if ( 1 !== $replaced ) { echo "FAIL: the wp_kses_post stub changed\n"; exit( 1 ); }
	eval( '?>' . $stubs );
	eval( '?>' . str_replace( "require_once __DIR__ . '/wp-stubs.php';", '', file_get_contents( $lib . 'harness.php' ) ) );

	function wp_get_post_revisions( $id, $args = array() ) { return array(); }

	/** Behaves like Document::save() of Elementor 4.4.4 where it matters here. */
	class E03_Document {
		public $id = 5;
		public $saves = 0;
		public $drop_type = '';      // Widget type of an "inactive plugin": save() leaves it out.
		public $fail_from = 0;       // save() returns false from this call on.
		public $throw_from = 0;      // save() throws from this call on.
		public $throw_after = false; // Every save() throws after storing, as a hook of another plugin can.
		public $read_drops = '';     // Widget type that no read ever returns.
		public function is_built_with_elementor() { return true; }
		public function is_editable_by_current_user() { return true; }
		public function get_newer_autosave() { return false; }
		public function get_elements_data() {
			$data = json_decode( (string) get_post_meta( $this->id, '_elementor_data', true ), true );
			$data = is_array( $data ) ? $data : array();
			return '' === $this->read_drops ? $data : $this->without( $data, $this->read_drops );
		}
		public function save( $data ) {
			$this->saves++;
			if ( $this->throw_from && $this->saves >= $this->throw_from ) { throw new RuntimeException( 'boom at C:\\secret\\path' ); }
			if ( $this->fail_from && $this->saves >= $this->fail_from ) { return false; }
			$elements = $data['elements'];
			if ( ! current_user_can( 'unfiltered_html' ) ) { $elements = $this->filter( $elements ); }
			if ( '' !== $this->drop_type ) { $elements = $this->without( $elements, $this->drop_type ); }
			update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );
			update_post_meta( $this->id, '_elementor_element_cache', 'stale' );
			if ( $this->throw_after ) { throw new RuntimeException( 'after_save hook at C:\\secret\\path' ); }
			return true;
		}
		private function filter( $value ) {
			if ( is_array( $value ) ) { return array_map( array( $this, 'filter' ), $value ); }
			return is_string( $value ) ? wp_kses_post( $value ) : $value;
		}
		private function without( $nodes, $type ) {
			$out = array();
			foreach ( $nodes as $node ) {
				if ( isset( $node['widgetType'] ) && $type === $node['widgetType'] ) { continue; }
				if ( ! empty( $node['elements'] ) ) { $node['elements'] = $this->without( $node['elements'], $type ); }
				$out[] = $node;
			}
			return $out;
		}
	}
	class E03_Documents {
		public $doc;
		public function get( $id ) { return $this->doc; }
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	WPCMCP_Audit::register_post_type();
	WPCMCP_Elementor_Checkpoint::register_post_type();

	const E03_HTML = "<script>var a = \"q\\\\n\";</script><iframe src=\"https://example.test/?a=1&b=2\"></iframe> مرحبا 'x' \\ 😀";
	const E03_TEXT = "عنوان \"جديد\" it's C:\\new\\\\ 😀 / end";

	function e03_widget( $id, $type, $settings ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array() ); }
	function e03_tree() {
		return array( array(
			'id' => 'box', 'elType' => 'container', 'settings' => array(),
			'elements' => array(
				e03_widget( 'head', 'heading', array( 'title' => 'Old title', 'link' => array( 'url' => '', 'is_external' => '' ), '__dynamic__' => array( 'title' => '[elementor-tag name="post-title"]' ) ) ),
				e03_widget( 'raw', 'html', array( 'html' => E03_HTML ) ),
				e03_widget( 'addon', 'inactive-addon', array( 'text' => 'keep me' ) ),
				e03_widget( 'form', 'form', array( 'button_text' => 'Send', 'email_to' => 'a@example.test', 'email_to_2' => '', 'email_cc' => '', 'email_bcc' => '', 'email_bcc_2' => '', 'webhooks' => '' ) ),
			),
		) );
	}
	function e03_setup() {
		wps_reset();
		$GLOBALS['wps']['denied'] = array( 'unfiltered_html' );
		\Elementor\Core\Files\CSS\Post::$fail = false;
		\Elementor\Core\Files\CSS\Post::$seen = array();
		\Elementor\Core\Files\CSS\Post::$hook = null;
		wps_post( 5, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( e03_tree() ) ) );
		\Elementor\Plugin::$instance = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new E03_Documents();
		return \Elementor\Plugin::$instance->documents->doc = new E03_Document();
	}
	function e03_update( $widget, $patch, $extra = array() ) {
		return WPCMCP_Elementor_Write_Abilities::update_widget( $extra + array( 'page_id' => 5, 'widget_id' => $widget, 'settings_patch' => $patch, 'expected_modified_gmt' => '2026-01-01 00:00:00' ) );
	}
	function e03_raw() { return (string) get_post_meta( 5, '_elementor_data', true ); }
	function e03_tree_now() { return json_decode( e03_raw(), true ); }

	// Keep the whole tree.
	$doc = e03_setup();
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'heading update succeeds for a user without unfiltered_html', ! is_wp_error( $r ) && true === $r['applied'] && 'verified' === $r['verification'] && true === $r['css_regenerated'], $r );
	$expected = e03_tree();
	$expected[0]['elements'][0]['settings']['title'] = 'New title';
	check( 'the HTML widget keeps its script and iframe byte for byte', E03_HTML === e03_tree_now()[0]['elements'][1]['settings']['html'], e03_tree_now() );
	check( 'nothing but the heading changed', $expected === e03_tree_now() );
	check( 'success is audited', 'success' === last_audit( 'status' ) );

	$doc = e03_setup(); $doc->drop_type = 'inactive-addon';
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'an element that save() drops is still there', ! is_wp_error( $r ) && 'keep me' === e03_tree_now()[0]['elements'][2]['settings']['text'], $r );

	// Order: cache deletion and CSS generation come after the last meta write.
	$doc = e03_setup();
	e03_update( 'head', array( 'title' => 'New title' ) );
	$seen = \Elementor\Core\Files\CSS\Post::$seen;
	check( 'CSS is generated once, from the final data, with the element cache already deleted', 1 === count( $seen ) && e03_raw() === $seen[0]['data'] && '' === $seen[0]['cache'], $seen );
	check( 'no element cache is left', '' === get_post_meta( 5, '_elementor_element_cache', true ) );

	// Slashes, quotes, Arabic and emoji survive the exact write.
	$doc = e03_setup();
	$r = e03_update( 'head', array( 'title' => E03_TEXT ) );
	check( 'special text survives the exact write', ! is_wp_error( $r ) && E03_TEXT === e03_tree_now()[0]['elements'][0]['settings']['title'] && E03_HTML === e03_tree_now()[0]['elements'][1]['settings']['html'], $r );

	// Client text is still filtered.
	$doc = e03_setup();
	$r = e03_update( 'raw', array( 'html' => '<p>ok</p><script>alert(1)</script><iframe src="x"></iframe>' ) );
	$stored = is_wp_error( $r ) ? '' : e03_tree_now()[0]['elements'][1]['settings']['html'];
	check( 'a patch with a script never stores a script', ! is_wp_error( $r ) && false === stripos( $stored, '<script' ) && false === stripos( $stored, '<iframe' ) && false !== strpos( $stored, '<p>ok</p>' ), $r );
	$public = WPCMCP_Elementor_Write_Abilities::sanitize_settings_patch( array( 'title' => '<script>x</script>' ), 'heading' );
	check( 'sanitize_settings_patch is public and filters', array( 'title' => 'x' ) === $public, $public );

	// Dynamic tags are blocked at every depth.
	foreach ( array(
		'top level' => array( '__dynamic__' => array( 'title' => '[elementor-tag name="shortcode"]' ) ),
		'nested'    => array( 'link' => array( 'deep' => array( array( '__dynamic__' => array( 'url' => 'x' ) ) ) ) ),
	) as $where => $patch ) {
		foreach ( array( false, true ) as $dry ) {
			$doc = e03_setup(); $before = e03_raw();
			$r = e03_update( 'head', $patch, array( 'dry_run' => $dry ) );
			check( "__dynamic__ $where is blocked (dry_run " . (int) $dry . ')', 'wpcmcp_elementor_setting_blocked' === code( $r ) && 0 === $doc->saves && $before === e03_raw(), $r );
		}
	}

	// Editor lock.
	foreach ( array( false, true ) as $dry ) {
		$doc = e03_setup(); $before = e03_raw();
		update_post_meta( 5, '_edit_lock', time() . ':3' );
		$r = e03_update( 'head', array( 'title' => 'New title' ), array( 'dry_run' => $dry ) );
		check( 'a fresh lock refuses with 409 (dry_run ' . (int) $dry . ')', 'wpcmcp_content_locked' === code( $r ) && 409 === err( $r, 'status' ) && 0 === $doc->saves && $before === e03_raw(), $r );
		check( 'a refused write leaves no checkpoint', array() === get_posts( array( 'post_type' => WPCMCP_Elementor_Checkpoint::POST_TYPE, 'post_status' => 'private' ) ) );
	}

	// CSS regeneration fails: exact old tree, rolled_back.
	$doc = e03_setup(); $before = e03_raw(); $doc->drop_type = 'inactive-addon';
	\Elementor\Core\Files\CSS\Post::$fail = true;
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'a CSS failure is reported', 'wpcmcp_elementor_css_failed' === code( $r ), $r );
	check( 'the error does not carry the exception message', is_wp_error( $r ) && false === strpos( $r->get_error_message(), 'secret' ) );
	check( 'the exact old tree is back after a CSS failure', $before === e03_raw(), e03_raw() );
	check( 'the rollback is reported and audited as rolled_back', true === err( $r, 'rollback_success' ) && 'rolled_back' === last_audit( 'status' ), array( $r, last_audit( 'status' ) ) );

	// The restore fails too: Elementor refuses the document. A hook that throws is another case, see below.
	foreach ( array( 'fail_from' ) as $mode ) {
		$doc = e03_setup(); $doc->$mode = 2;
		\Elementor\Core\Files\CSS\Post::$fail = true;
		$r = e03_update( 'head', array( 'title' => 'New title' ) );
		check( "a failed restore ($mode) has rollback_success false", is_wp_error( $r ) && false === err( $r, 'rollback_success' ), $r );
		check( "a failed restore ($mode) is audited as failed", 'failed' === last_audit( 'status' ), last_audit( 'status' ) );
	}

	// A failed save follows the same path.
	foreach ( array( 'fail_from', 'throw_from' ) as $mode ) {
		$doc = e03_setup(); $doc->$mode = 1; $before = e03_raw();
		$r = e03_update( 'head', array( 'title' => 'New title' ) );
		// The restore cannot save either, but nothing was written, so the tree equals the checkpoint.
		check( "a failed save ($mode) reports the truth about the tree", 'wpcmcp_elementor_save_failed' === code( $r ) && true === err( $r, 'rollback_success' ) && 'rolled_back' === last_audit( 'status' ) && $before === e03_raw(), $r );
		check( "a failed save ($mode) hides the exception message", is_wp_error( $r ) && false === strpos( $r->get_error_message(), 'secret' ) );
	}

	// The tree cannot be stored as planned.
	$doc = e03_setup();
	\Elementor\Core\Files\CSS\Post::$hook = null;
	$raw = e03_raw();
	$doc->read_drops = 'never';
	$r = WPCMCP_Elementor_Support::save_exact( 5, array( e03_widget( 'n', 'never', array() ) ) );
	check( 'save_exact refuses when the stored tree still differs', 'wpcmcp_elementor_save_mismatch' === code( $r ), $r );

	// The whole tree is compared, not only the target widget.
	$doc = e03_setup(); $before = e03_raw();
	\Elementor\Core\Files\CSS\Post::$hook = static function ( $id ) {
		\Elementor\Core\Files\CSS\Post::$hook = null;
		$tree = e03_tree_now();
		$tree[0]['elements'][2]['settings']['text'] = 'changed behind our back';
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
	};
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'a change to another widget fails verification and rolls back', 'wpcmcp_elementor_verification_failed' === code( $r ) && $before === e03_raw() && 'rolled_back' === last_audit( 'status' ), $r );

	// Restoring a checkpoint uses the exact path.
	$doc = e03_setup(); $before = e03_raw(); $doc->drop_type = 'inactive-addon';
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	$restored = is_wp_error( $r ) ? $r : WPCMCP_Elementor_Checkpoint::restore( $r['checkpoint_id'] );
	check( 'a checkpoint restore gives back the exact start', true === $restored && $before === e03_raw(), $restored );

	// Form delivery destinations.
	foreach ( array( 'webhooks' => 'https://hooks.example.test/x', 'email_to_2' => 'b@example.test', 'email_cc' => 'b@example.test', 'email_bcc' => 'b@example.test', 'email_bcc_2' => 'b@example.test' ) as $key => $value ) {
		$doc = e03_setup();
		$r = e03_update( 'form', array( $key => $value ) );
		check( "$key without confirm_recipient is refused", 'wpcmcp_recipient_confirmation_required' === code( $r ) && 0 === $doc->saves, $r );
	}

	// A hook that throws on every save, after Elementor stored the filtered tree. The checkpoint must still come back whole.
	$doc = e03_setup(); $before = e03_raw(); $doc->throw_after = true;
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'a hook that always throws still ends with the exact old tree', 'wpcmcp_elementor_save_failed' === code( $r ) && $before === e03_raw(), e03_raw() );
	check( 'and that is reported as rolled back', true === err( $r, 'rollback_success' ) && 'rolled_back' === last_audit( 'status' ), $r );

	// 1.0 in stored JSON reads as a float and is written back as 1. That is the same tree.
	$doc = e03_setup(); $doc->fail_from = 1;
	update_post_meta( 5, '_elementor_data', wp_slash( str_replace( '"keep me"', '1.0', e03_raw() ) ) );
	$r = e03_update( 'head', array( 'title' => 'New title' ) );
	check( 'an untouched tree with 1.0 counts as unchanged', true === err( $r, 'rollback_success' ), $r );

	// Elementor V4: a dynamic tag is a typed value, not a __dynamic__ key.
	$e03_v4 = static function () {
		$doc  = e03_setup();
		$tag  = array( '$$type' => 'dynamic', 'value' => array( 'name' => 'post-title', 'group' => 'post', 'settings' => array() ) );
		$text = static function ( $value ) { return array( '$$type' => 'string', 'value' => $value ); };
		$tree = e03_tree();
		$tree[0]['elements'][] = e03_widget( 'v4', 'e-heading', array( 'title' => $tag, 'tag' => $text( 'h2' ) ) );
		$form = e03_widget( 'v4form', '', array(
			'form-name'   => $text( 'Contact' ),
			'webhook_url' => $text( 'https://old.example.test' ),
			'email'       => array( '$$type' => 'emails', 'value' => array( 'to' => array( '$$type' => 'string-array', 'value' => array( $text( 'a@example.test' ) ) ), 'subject' => $text( 'Hi' ) ) ),
		) );
		$form['elType'] = 'e-form'; unset( $form['widgetType'] );
		$tree[0]['elements'][] = $form;
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( $tree ) ) );
		return $doc;
	};
	foreach ( array(
		'a new dynamic value'                    => array( 'tag' => array( '$$type' => 'dynamic', 'value' => array( 'name' => 'shortcode', 'group' => 'site', 'settings' => array() ) ) ),
		'a dynamic type in capitals'             => array( 'tag' => array( '$$type' => 'Dynamic', 'value' => array( 'name' => 'shortcode' ) ) ),
		'a new tag name inside a dynamic value'  => array( 'title' => array( 'value' => array( 'name' => 'shortcode' ) ) ),
		'new settings inside a dynamic value'    => array( 'title' => array( 'value' => array( 'settings' => array( 'shortcode' => 'x' ) ) ) ),
	) as $what => $patch ) {
		$doc = $e03_v4(); $before = e03_raw();
		$r = e03_update( 'v4', $patch );
		check( "$what is blocked", 'wpcmcp_elementor_setting_blocked' === code( $r ) && 0 === $doc->saves && $before === e03_raw(), $r );
	}
	$doc = $e03_v4();
	$r = e03_update( 'v4', array( 'tag' => array( '$$type' => 'string', 'value' => 'h3' ) ) );
	check( 'another setting next to a dynamic value can change', ! is_wp_error( $r ), $r );
	$doc = $e03_v4();
	$r = e03_update( 'v4', array( 'title' => array( '$$type' => 'string', 'value' => 'Plain' ) ) );
	check( 'a dynamic value can be replaced by plain text', ! is_wp_error( $r ) && array( '$$type' => 'string', 'value' => 'Plain' ) === e03_tree_now()[0]['elements'][4]['settings']['title'], $r );

	// Elementor V4 form.
	$hook = array( 'webhook_url' => array( '$$type' => 'string', 'value' => 'https://new.example.test' ) );
	$mail = array( 'email' => array( 'value' => array( 'to' => array( 'value' => array( array( '$$type' => 'string', 'value' => 'b@example.test' ) ) ) ) ) );
	foreach ( array( 'https://new.example.test' => $hook, 'b@example.test' => $mail ) as $target => $patch ) {
		$doc = $e03_v4();
		$r = e03_update( 'v4form', $patch );
		check( "V4 form: $target without confirm_recipient is refused", 'wpcmcp_recipient_confirmation_required' === code( $r ) && 0 === $doc->saves, $r );
		$r = e03_update( 'v4form', $patch, array( 'confirm_recipient' => $target ) );
		check( "V4 form: $target with the exact confirmation is saved", ! is_wp_error( $r ), $r );
	}
	$doc = $e03_v4();
	$r = e03_update( 'v4form', array( 'form-name' => array( '$$type' => 'string', 'value' => 'New name' ) ) );
	check( 'V4 form: another setting needs no confirmation', ! is_wp_error( $r ), $r );

	finish();
}
