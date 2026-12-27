<?php
/** EL5: elementor-edit on published pages and templates. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
		public $frontend;
	}
}

namespace Elementor\Core\Files\CSS {
	/** As in 4.4.4: create() gives one object per request, and the rules of an object only accumulate. */
	class Post {
		public static $cached = array();
		public static $css    = array(); // Post ID => the element IDs in its stylesheet.
		private $post_id;
		private $rules = array();
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public static function create( $post_id ) {
			if ( ! isset( self::$cached[ $post_id ] ) ) { self::$cached[ $post_id ] = new self( $post_id ); }
			return self::$cached[ $post_id ];
		}
		public function update() {
			preg_match_all( '/"id":"([a-z0-9]+)"/', (string) \get_post_meta( $this->post_id, '_elementor_data', true ), $match );
			$this->rules = array_values( array_unique( array_merge( $this->rules, $match[1] ) ) );
			self::$css[ $this->post_id ] = $this->rules;
		}
		public function delete() { unset( self::$css[ $this->post_id ] ); }
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';

	function update_metadata( $type, $id, $key, $value ) { return update_post_meta( $id, $key, $value ); }
	function wp_get_post_revisions( $id, $args = array() ) { return array(); }
	function post_password_required( $post = null ) {
		$post = get_post( $post );
		return (bool) apply_filters( 'post_password_required', $post && ! empty( $post->post_password ), $post );
	}

	class EL5_Document {
		public $id;
		public $saves = 0;
		public function __construct( $id ) { $this->id = $id; }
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
	class EL5_Documents {
		public $docs = array();
		public $current = null;
		public $stack = array();
		public function get( $id ) { if ( ! isset( $this->docs[ $id ] ) ) { $this->docs[ $id ] = new EL5_Document( $id ); } return $this->docs[ $id ]; }
		public function get_current() { return $this->current; }
		public function switch_to_document( $doc ) { $this->stack[] = $this->current; $this->current = $doc; }
		public function restore_document() { $this->current = array_pop( $this->stack ); }
	}
	/** Renders like Frontend::get_builder_content() of 4.4.4 where it matters: password gate, element cache, data-id wrappers. */
	class EL5_Frontend {
		public $mode = ''; // 'empty', 'wrapper', 'throw', 'drop_new'
		public $calls = 0;
		public function get_builder_content( $post_id, $with_css = false ) {
			$this->calls++;
			if ( post_password_required( $post_id ) ) { return ''; }
			$documents = \Elementor\Plugin::$instance->documents;
			$documents->switch_to_document( $documents->get( $post_id ) );
			echo 'STRAY';
			update_post_meta( $post_id, '_elementor_element_cache', 'rendered' );
			if ( 'throw' === $this->mode ) { throw new \RuntimeException( 'render failed at C:\\secret' ); }
			if ( 'empty' === $this->mode ) { $documents->restore_document(); return ''; }
			$html = 'wrapper' === $this->mode ? '' : $this->render( $documents->get( $post_id )->get_elements_data() );
			$documents->restore_document();
			return '<div data-elementor-id="' . $post_id . '" class="elementor">' . $html . '</div>';
		}
		private function render( $elements ) {
			$html = '';
			foreach ( $elements as $e ) {
				// Elementor prints no wrapper for a widget that renders nothing.
				if ( 'drop_new' === $this->mode && 'heading' === ( isset( $e['widgetType'] ) ? $e['widgetType'] : '' ) && 'ccccccc' !== $e['id'] ) { continue; }
				$html .= '<div class="elementor-element" data-id="' . $e['id'] . '">' . $this->render( $e['elements'] ) . '</div>';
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
	need( 'modules/site-context/class-wpcmcp-site-context.php' );
	foreach ( array( 'checkpoint-info', 'rollback', 'guardrails', 'elementor-document', 'elementor-edit' ) as $slug ) {
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	const EL5_TITLE = 'عنوان "x" \\ y';

	function el5_widget( $id, $type, $settings = array() ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array(), 'isInner' => false ); }
	function el5_box( $id, $elements = array() ) { return array( 'id' => $id, 'elType' => 'container', 'settings' => array(), 'elements' => $elements, 'isInner' => false ); }
	/* Six elements: aaaaaaa holds bbbbbbb, ccccccc, ddddddd; eeeeeee holds fffffff. */
	function el5_tree() {
		return array(
			el5_box( 'aaaaaaa', array( el5_widget( 'bbbbbbb', 'html', array( 'html' => "<b>مرحبا \\ 'x'</b>" ) ), el5_widget( 'ccccccc', 'heading', array( 'title' => EL5_TITLE ) ), el5_widget( 'ddddddd', 'button', array( 'text' => 'ابدأ' ) ) ) ),
			el5_box( 'eeeeeee', array( el5_widget( 'fffffff', 'icon-list' ) ) ),
		);
	}

	function el5_setup( $status = 'publish', $type = 'page' ) {
		wps_reset();
		register_post_type( 'page' );
		register_post_type( 'elementor_library' );
		\Elementor\Core\Files\CSS\Post::$cached = array();
		\Elementor\Core\Files\CSS\Post::$css    = array();
		\Elementor\Plugin::$instance            = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new EL5_Documents();
		\Elementor\Plugin::$instance->frontend  = new EL5_Frontend();
		wps_post( 5, array( 'post_type' => $type, 'post_status' => $status, 'post_title' => 'صفحة "A" \\ B' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( el5_tree() ) ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( 5, '_elementor_edit_mode', 'builder' );
		if ( 'elementor_library' === $type ) { update_post_meta( 5, '_elementor_template_type', 'header' ); }
		return \Elementor\Plugin::$instance->documents->get( 5 );
	}

	function el5_data() { return json_decode( (string) get_post_meta( 5, '_elementor_data', true ), true ); }
	function el5_hash() { $s = WPCMCP_Elementor_Document::state( 5 ); return is_wp_error( $s ) ? 'unreadable' : WPCMCP_Guard::state_hash( $s ); }
	function el5_checkpoints() { $n = 0; foreach ( $GLOBALS['wps']['posts'] as $p ) { $n += 'wpcmcp_state_cp' === $p->post_type ? 1 : 0; } return $n; }
	function el5_input( $ops, $extra = array() ) { return $extra + array( 'post_id' => 5, 'operations' => $ops ); }
	function el5_dry( $ops ) { return call( 'elementor-edit', el5_input( $ops, array( 'dry_run' => true ) ) ); }
	function el5_apply( $ops, $extra = array(), $hash = null ) { return call( 'elementor-edit', el5_input( $ops, $extra + array( 'confirm' => true, 'expected_state_hash' => null === $hash ? el5_hash() : $hash ) ) ); }
	function el5_add( $title = EL5_TITLE ) { return array( 'op' => 'add', 'parent_id' => 'aaaaaaa', 'position' => 0, 'element' => array( 'type' => 'heading', 'settings' => array( 'title' => $title ) ) ); }
	function el5_delete( $id, $n = 0 ) { return array( 'op' => 'delete', 'element_id' => $id, 'expected_descendants' => $n ); }
	function el5_updates( $n ) { $o = array(); for ( $i = 0; $i < $n; $i++ ) { $o[] = array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'title' => "t$i" ) ); } return $o; }
	const EL5_LIVE = array( 'confirm_live' => true );
	/** Nothing was written: tree, status, checkpoints, saves. */
	function el5_untouched( $label, $doc, $status = 'publish' ) {
		check( "$label: nothing saved", el5_tree() === el5_data() && 0 === $doc->saves && 0 === el5_checkpoints() && $status === get_post( 5 )->post_status, array( $doc->saves, el5_checkpoints() ) );
	}

	// Published, private, scheduled: confirm_live is needed; the dry run says the page is live.
	foreach ( array( 'publish', 'private', 'future' ) as $status ) {
		$doc = el5_setup( $status );
		$dry = el5_dry( array( el5_add() ) );
		check( "$status: the dry run says live and gives the URL", ! is_wp_error( $dry ) && true === $dry['live'] && get_permalink( 5 ) === $dry['url'] && false !== stripos( implode( ' ', $dry['plan']['warnings'] ), 'confirm_live' ), $dry );
		check( "$status: a page is not a template", ! is_wp_error( $dry ) && ! isset( $dry['affects'] ) && ! isset( $dry['cache_purge_suggested'] ), $dry );
		$r = el5_apply( array( el5_add() ) );
		check( "$status: refused without confirm_live", 'wpcmcp_elementor_live_confirmation_required' === code( $r ), $r );
		el5_untouched( "$status without confirm_live", $doc, $status );
		$r = el5_apply( array( el5_add() ), EL5_LIVE );
		check( "$status: applied with confirm_live, status unchanged", ! is_wp_error( $r ) && true === $r['applied'] && true === $r['live'] && $status === get_post( 5 )->post_status && 7 === $r['element_count'], $r );
		check( "$status: the page was rendered once", 1 === \Elementor\Plugin::$instance->frontend->calls );
		check( "$status: the render leaves no element cache and no current document", ! metadata_exists( 'post', 5, '_elementor_element_cache' ) && null === \Elementor\Plugin::$instance->documents->get_current() );
	}

	// Only strict true counts, and a "false" string for dry_run is a write.
	$doc = el5_setup();
	foreach ( array( 'the string true' => 'true', 'one' => 1, 'false' => false ) as $what => $value ) {
		$r = WPCMCP_Elementor_Edit::edit( el5_input( array( el5_add() ), array( 'confirm' => true, 'confirm_live' => $value, 'expected_state_hash' => el5_hash() ) ) );
		check( "confirm_live as $what is refused", 'wpcmcp_elementor_live_confirmation_required' === code( $r ), $r );
	}
	$r = WPCMCP_Elementor_Edit::edit( el5_input( array( el5_add() ), array( 'confirm' => true, 'dry_run' => 'false', 'expected_state_hash' => el5_hash() ) ) );
	check( 'dry_run "false" does not skip confirm_live', 'wpcmcp_elementor_live_confirmation_required' === code( $r ), $r );
	el5_untouched( 'loose flags', $doc );

	// confirm_live does not replace confirm.
	$doc = el5_setup();
	$r   = call( 'elementor-edit', el5_input( array( el5_add() ), EL5_LIVE + array( 'expected_state_hash' => el5_hash() ) ) );
	check( 'confirm is still required', 'wpcmcp_confirmation_required' === code( $r ), $r );
	el5_untouched( 'without confirm', $doc );

	// Drafts are unchanged: no confirm_live, no render, not live.
	$doc = el5_setup( 'draft' );
	$r   = el5_apply( array( el5_add() ) );
	check( 'a draft needs no confirm_live and is not rendered', ! is_wp_error( $r ) && false === $r['live'] && ! isset( $r['url'] ) && ! isset( $r['cache_purge_suggested'] ) && 0 === \Elementor\Plugin::$instance->frontend->calls, $r );

	// Other statuses stay refused.
	foreach ( array( 'pending', 'trash' ) as $status ) {
		$doc = el5_setup( $status );
		$r   = el5_apply( array( el5_add() ), EL5_LIVE );
		check( "$status is refused", 'wpcmcp_elementor_status_refused' === code( $r ), $r );
		el5_untouched( $status, $doc, $status );
	}

	// Draft published after the dry run: conflict.
	$doc  = el5_setup( 'draft' );
	$hash = el5_dry( array( el5_add() ) )['state_hash'];
	wp_update_post( array( 'ID' => 5, 'post_status' => 'publish' ) );
	foreach ( array( 'without confirm_live' => array(), 'with confirm_live' => EL5_LIVE ) as $what => $extra ) {
		$r = el5_apply( array( el5_add() ), $extra, $hash );
		check( "published after the dry run ($what): conflict", 'wpcmcp_edit_conflict' === code( $r ), $r );
	}
	$r = el5_apply( el5_updates( 21 ), array(), $hash );
	check( 'the conflict comes before the live limit', 'wpcmcp_edit_conflict' === code( $r ), $r );
	el5_untouched( 'published after the dry run', $doc );

	// Publish permission of the post type.
	foreach ( array( 'publish', 'private', 'future' ) as $status ) {
		$doc                        = el5_setup( $status );
		$GLOBALS['wps']['denied']   = array( 'publish_pages' );
		$r                          = el5_apply( array( el5_add() ), EL5_LIVE );
		check( "$status without publish_pages: refused", 'wpcmcp_publish_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
		check( "$status without publish_pages: dry run refused", 'wpcmcp_publish_forbidden' === code( el5_dry( array( el5_add() ) ) ) );
		el5_untouched( "$status without publish_pages", $doc, $status );
	}
	$doc                      = el5_setup( 'draft' );
	$GLOBALS['wps']['denied'] = array( 'publish_pages' );
	check( 'a draft needs no publish_pages', ! is_wp_error( el5_apply( array( el5_add() ) ) ) );

	// At most 20 operations on a live page; 50 on a draft.
	$doc = el5_setup();
	$r   = el5_apply( el5_updates( 21 ), EL5_LIVE );
	check( '21 operations on a live page: refused', 'wpcmcp_elementor_live_operations_limit' === code( $r ), $r );
	check( '21 operations on a live page: the dry run is refused too', 'wpcmcp_elementor_live_operations_limit' === code( el5_dry( el5_updates( 21 ) ) ) );
	el5_untouched( '21 operations', $doc );
	check( '20 operations on a live page work', ! is_wp_error( el5_apply( el5_updates( 20 ), EL5_LIVE ) ) );
	$doc = el5_setup( 'draft' );
	check( '50 operations on a draft work', ! is_wp_error( el5_apply( el5_updates( 50 ) ) ) );

	// Errors of single operations still count from 1.
	$doc = el5_setup();
	$r   = el5_apply( array( el5_add(), el5_delete( 'zzzzzzz' ) ), EL5_LIVE );
	check( 'operation_index counts from 1', 'wpcmcp_elementor_element_not_found' === code( $r ) && 2 === err( $r, 'operation_index' ), $r );

	// Large delete: more than half of 6 elements.
	$big = array(
		'one delete'             => array( array( el5_delete( 'aaaaaaa', 3 ) ), 1 ),
		'two deletes together'   => array( array( el5_delete( 'eeeeeee', 1 ), el5_delete( 'bbbbbbb' ), el5_delete( 'ccccccc' ) ), 3 ),
		'padded with new copies' => array( array( el5_add(), el5_add(), el5_add(), el5_delete( 'aaaaaaa', 6 ) ), 4 ),
		'moved in, then deleted' => array( array( array( 'op' => 'move', 'element_id' => 'fffffff', 'parent_id' => 'aaaaaaa', 'position' => 0 ), el5_delete( 'aaaaaaa', 4 ) ), 2 ),
	);
	foreach ( $big as $what => $case ) {
		$doc = el5_setup();
		$r   = el5_apply( $case[0], EL5_LIVE );
		check( "large delete, $what: refused without confirm_large_delete", 'wpcmcp_elementor_large_delete_confirmation_required' === code( $r ) && $case[1] === err( $r, 'operation_index' ), $r );
		el5_untouched( "large delete, $what", $doc );
		$dry = el5_dry( $case[0] );
		check( "large delete, $what: the dry run warns", ! is_wp_error( $dry ) && false !== strpos( implode( ' ', $dry['plan']['warnings'] ), 'confirm_large_delete' ), $dry );
		$r = WPCMCP_Elementor_Edit::edit( el5_input( $case[0], EL5_LIVE + array( 'confirm' => true, 'confirm_large_delete' => 'true', 'expected_state_hash' => el5_hash() ) ) );
		check( "large delete, $what: only strict true", 'wpcmcp_elementor_large_delete_confirmation_required' === code( $r ), $r );
		$r = el5_apply( $case[0], EL5_LIVE + array( 'confirm_large_delete' => true ) );
		check( "large delete, $what: applied with it", ! is_wp_error( $r ) && true === $r['applied'], $r );
	}
	el5_setup();
	check( 'deleting exactly half needs nothing extra', ! is_wp_error( el5_apply( array( el5_delete( 'eeeeeee', 1 ), el5_delete( 'bbbbbbb' ) ), EL5_LIVE ) ) );
	el5_setup( 'draft' );
	check( 'a draft needs no confirm_large_delete', ! is_wp_error( el5_apply( array( el5_delete( 'aaaaaaa', 3 ) ) ) ) );

	// Render fails after the save: exact old tree, rolled back.
	$cases = array(
		'empty output'        => array( 'empty', array( el5_add() ), 'wpcmcp_elementor_render_failed' ),
		'only the wrapper'    => array( 'wrapper', array( el5_add() ), 'wpcmcp_elementor_render_failed' ),
		'an exception'        => array( 'throw', array( el5_add() ), 'wpcmcp_elementor_render_failed' ),
		'a missing new one'   => array( 'drop_new', array( el5_add() ), 'wpcmcp_elementor_render_missing' ),
		'a missing copy'      => array( 'drop_new', array( array( 'op' => 'duplicate', 'element_id' => 'ccccccc' ) ), 'wpcmcp_elementor_render_missing' ),
	);
	foreach ( $cases as $what => $case ) {
		el5_setup();
		$hash = el5_hash();
		\Elementor\Plugin::$instance->frontend->mode = $case[0];
		$level = ob_get_level();
		$r     = el5_apply( $case[1], EL5_LIVE, $hash );
		check( "$what: rolled back", 'wpcmcp_write_failed' === code( $r ) && $case[2] === err( $r, 'cause' ) && true === err( $r, 'rolled_back' ), $r );
		check( "$what: exact old tree, template and status", el5_tree() === el5_data() && 'elementor_canvas' === get_post_meta( 5, '_wp_page_template', true ) && 'publish' === get_post( 5 )->post_status );
		check( "$what: buffers, document, cache and audit are clean", $level === ob_get_level() && null === \Elementor\Plugin::$instance->documents->get_current() && ! metadata_exists( 'post', 5, '_elementor_element_cache' ) && 'rolled_back' === last_audit( 'status' ), last_audit( 'status' ) );
		check( "$what: the page CSS has no rules of the change that was taken back", array( 'aaaaaaa', 'bbbbbbb', 'ccccccc', 'ddddddd', 'eeeeeee', 'fffffff' ) === \Elementor\Core\Files\CSS\Post::$css[5], \Elementor\Core\Files\CSS\Post::$css );
		check( "$what: no page cache, no purge suggestion", null === err( $r, 'cache_purge_suggested' ), $r );
		check( "$what: no paths in the error", false === strpos( serialize( is_wp_error( $r ) ? $r->get_error_data() : $r ), 'secret' ) );
	}

	// A batch that leaves nothing to render is rolled back.
	el5_setup();
	$r = el5_apply( array( el5_delete( 'aaaaaaa', 3 ), el5_delete( 'eeeeeee', 1 ) ), EL5_LIVE + array( 'confirm_large_delete' => true ) );
	check( 'deleting everything on a live page is rolled back', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && el5_tree() === el5_data(), $r );

	// A password does not make the render empty, and stays on the page.
	el5_setup();
	$GLOBALS['wps']['posts'][5]->post_password = 'سر';
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'a password-protected page can be edited', ! is_wp_error( $r ) && true === $r['applied'], $r );
	check( 'the password gate is back after the render', true === post_password_required( 5 ) );

	// No renderer: refuse before anything is written.
	$doc = el5_setup();
	\Elementor\Plugin::$instance->frontend = null;
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'without a renderer a live page is refused', 'wpcmcp_elementor_render_unavailable' === code( $r ), $r );
	el5_untouched( 'no renderer', $doc );

	// Guardrails.
	$rules = array( 'front_page' => array( 'front_page', null, 'page' ), 'templates' => array( 'area', 'templates', 'elementor_library' ) );
	foreach ( $rules as $what => $rule ) {
		$doc = el5_setup( 'publish', $rule[2] );
		update_option( 'page_on_front', 5 );
		update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => $rule[0], 'value' => $rule[1], 'note' => '' ) ) ) );
		$r = el5_apply( array( el5_add() ), EL5_LIVE );
		check( "a guardrail on $what: refused", 'wpcmcp_guardrail_blocked' === code( $r ), $r );
		el5_untouched( "guardrail on $what", $doc );
	}

	// The target of a published library template has the area templates.
	$target = apply_filters( 'wpcmcp_guardrail_targets', array() )[ WPT_PREFIX . 'elementor-edit' ];
	el5_setup( 'publish', 'elementor_library' );
	check( 'published template target', array( 'posts' => array( 5 ), 'areas' => array( 'templates' ) ) === call_user_func( $target, array( 'post_id' => 5 ) ) );
	el5_setup();
	check( 'published page target', array( 'posts' => array( 5 ) ) === call_user_func( $target, array( 'post_id' => 5 ) ) );

	// Published header template: affects is there, and publish permission is that of its type.
	$doc = el5_setup( 'publish', 'elementor_library' );
	$dry = el5_dry( array( el5_add() ) );
	check( 'published template: the dry run says live and affects', ! is_wp_error( $dry ) && true === $dry['live'] && 'template' === $dry['affects'], $dry );
	$r = el5_apply( array( el5_add() ) );
	check( 'published template: confirm_live is needed', 'wpcmcp_elementor_live_confirmation_required' === code( $r ), $r );
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'published template: applied with affects', ! is_wp_error( $r ) && 'template' === $r['affects'], $r );
	$doc                      = el5_setup( 'publish', 'elementor_library' );
	$GLOBALS['wps']['denied'] = array( 'publish_posts' );
	$r                        = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'a template needs publish_posts', 'wpcmcp_publish_forbidden' === code( $r ), $r );
	el5_untouched( 'template without publish_posts', $doc );
	el5_setup( 'draft', 'elementor_library' );
	$r = el5_dry( array( el5_add() ) );
	check( 'a draft template is not live', ! is_wp_error( $r ) && false === $r['live'] && ! isset( $r['affects'] ), $r );

	// cache_purge_suggested: only when a page cache is active, only after an applied write on a live page.
	el5_setup();
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'no page cache: no suggestion', ! is_wp_error( $r ) && ! isset( $r['cache_purge_suggested'] ), $r );
	define( 'WP_ROCKET_VERSION', '3.0' );
	el5_setup();
	$dry = el5_dry( array( el5_add() ) );
	check( 'a dry run suggests no purge', ! is_wp_error( $dry ) && ! isset( $dry['cache_purge_suggested'] ), $dry );
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'a page cache: the page is suggested', ! is_wp_error( $r ) && array( 'post_ids' => array( 5 ) ) === $r['cache_purge_suggested'], $r );
	// The new tree was live until it was taken back, so a page cache may hold it.
	el5_setup();
	\Elementor\Plugin::$instance->frontend->mode = 'drop_new';
	$r = el5_apply( array( el5_add() ), EL5_LIVE );
	check( 'a write that was taken back suggests the purge too', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && 500 === err( $r, 'status' ) && array( 'post_ids' => array( 5 ) ) === err( $r, 'cache_purge_suggested' ), $r );
	$r = el5_apply( array( el5_add() ), EL5_LIVE, 'stale' );
	check( 'a conflict suggests no purge', 'wpcmcp_edit_conflict' === code( $r ) && null === err( $r, 'cache_purge_suggested' ), $r );
	el5_setup( 'draft' );
	$r = el5_apply( array( el5_add() ) );
	check( 'a draft gets no suggestion', ! is_wp_error( $r ) && ! isset( $r['cache_purge_suggested'] ), $r );

	// The answer still holds no settings.
	el5_setup();
	$r = el5_apply( array( el5_add( 'سري-جدا' ) ), EL5_LIVE );
	check( 'the answer of a live write holds no settings', ! is_wp_error( $r ) && false === strpos( serialize( $r ), 'سري-جدا' ) && false === strpos( serialize( $r ), 'مرحبا' ), $r );

	finish();
}
