<?php
/** EL4: elementor-edit: change a draft with one batch. */

namespace Elementor {
	class Plugin {
		public static $instance;
		public $documents;
	}
}

namespace Elementor\Core\Files\CSS {
	class Post {
		public static $fail = false;
		public static function create( $post_id ) { return new self(); }
		public function update() { if ( self::$fail ) { throw new \RuntimeException( 'css failed at C:\\secret\\path' ); } }
		public function delete() {}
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

	/** Behaves like Document::save() of Elementor 4.4.4 where it matters here: it filters markup without unfiltered_html. */
	class EL4_Document {
		public $id;
		public $saves = 0;
		public $mode = ''; // 'fail' refuses the save, 'side' also changes the page template.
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
			$mode = $this->mode;
			if ( 'fail' === $mode ) { $this->mode = ''; return false; }
			$elements = current_user_can( 'unfiltered_html' ) ? $data['elements'] : $this->filter( $data['elements'] );
			update_post_meta( $this->id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) );
			if ( 'side' === $mode ) { $this->mode = ''; update_post_meta( $this->id, '_wp_page_template', 'changed_by_a_hook' ); }
			wp_update_post( array( 'ID' => $this->id ) );
			return true;
		}
		private function filter( $v ) {
			if ( is_array( $v ) ) { return array_map( array( $this, 'filter' ), $v ); }
			return is_string( $v ) ? preg_replace( '#</?(?:script|iframe)\b[^>]*>#i', '', $v ) : $v;
		}
	}
	class EL4_Documents {
		public $docs = array();
		public function get( $id ) { if ( ! isset( $this->docs[ $id ] ) ) { $this->docs[ $id ] = new EL4_Document( $id ); } return $this->docs[ $id ]; }
	}

	load_foundation();
	need( 'includes/class-wpcmcp-page-support.php' );
	need( 'includes/class-wpcmcp-elementor-checkpoint.php' );
	need( 'includes/class-wpcmcp-elementor-support.php' );
	need( 'includes/class-wpcmcp-elementor-write-abilities.php' );
	need( 'includes/class-wpcmcp-content-checkpoint.php' );
	need( 'modules/elementor-edit/module.php' );
	// The registry boots only once, so all modules are loaded before that.
	foreach ( array( 'checkpoint-info', 'rollback', 'guardrails', 'elementor-document', 'elementor-edit' ) as $slug ) {
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	const EL4_HTML  = "<script>var a = \"q\\\\n\";</script><iframe src=\"https://example.test/?a=1&b=2\"></iframe> مرحبا 'x' \\ 😀";
	const EL4_TITLE = 'عنوان "x" \\ y';

	function el4_widget( $id, $type, $settings = array() ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array(), 'isInner' => false ); }
	function el4_box( $id, $elements = array(), $settings = array(), $inner = false ) { return array( 'id' => $id, 'elType' => 'container', 'settings' => $settings, 'elements' => $elements, 'isInner' => $inner ); }
	function el4_tree() {
		return array(
			el4_box( 'aaaaaaa', array(
				el4_widget( 'bbbbbbb', 'html', array( 'html' => EL4_HTML ) ),
				el4_widget( 'ccccccc', 'heading', array( 'title' => EL4_TITLE, '__globals__' => array( 'title_color' => 'globals/colors?id=primary' ), 'link' => array( '$$type' => 'dynamic', 'value' => array( 'name' => 'post-url' ) ) ) ),
				el4_box( 'eeeeeee', array( el4_widget( 'fffffff', 'icon-list', array( 'icon_list' => array( array( '_id' => 'a1', 'text' => 'واحد' ) ) ) ) ), array( 'gap' => 'x' ), true ),
			) ),
			el4_box( '1111111', array( el4_widget( 'ddddddd', 'form', array( 'email_to' => 'a@example.test' ) ), el4_widget( '2222222', 'posts', array( 'n' => 3 ) ) ) ),
		);
	}

	function el4_setup( $status = 'draft', $tree = null ) {
		wps_reset();
		$GLOBALS['wps']['denied'] = array( 'unfiltered_html' );
		\Elementor\Core\Files\CSS\Post::$fail = false;
		\Elementor\Plugin::$instance = new \Elementor\Plugin();
		\Elementor\Plugin::$instance->documents = new EL4_Documents();
		wps_post( 5, array( 'post_type' => 'page', 'post_status' => $status, 'post_title' => 'صفحة "A" \\ B' ) );
		wps_post( 20, array( 'post_type' => 'attachment' ) );
		update_post_meta( 5, '_elementor_data', wp_slash( wp_json_encode( null === $tree ? el4_tree() : $tree ) ) );
		update_post_meta( 5, '_wp_page_template', 'elementor_canvas' );
		update_post_meta( 5, '_elementor_edit_mode', 'builder' );
		return \Elementor\Plugin::$instance->documents->get( 5 );
	}

	function el4_raw() { return (string) get_post_meta( 5, '_elementor_data', true ); }
	function el4_data() { return json_decode( el4_raw(), true ); }
	function el4_hash() { $s = WPCMCP_Elementor_Document::state( 5 ); return is_wp_error( $s ) ? 'unreadable' : WPCMCP_Guard::state_hash( $s ); }
	function el4_checkpoints() { $n = 0; foreach ( $GLOBALS['wps']['posts'] as $p ) { $n += 'wpcmcp_state_cp' === $p->post_type ? 1 : 0; } return $n; }
	function el4_find( $id, $tree = null ) {
		foreach ( null === $tree ? el4_data() : $tree as $e ) {
			if ( $e['id'] === $id ) { return $e; }
			$found = el4_find( $id, $e['elements'] );
			if ( $found ) { return $found; }
		}
		return null;
	}
	function el4_ids( $tree ) { $ids = array(); foreach ( $tree as $e ) { $ids[] = $e['id']; $ids = array_merge( $ids, el4_ids( $e['elements'] ) ); } return $ids; }
	function el4_dry( $ops ) { return call( 'elementor-edit', array( 'post_id' => 5, 'operations' => $ops, 'dry_run' => true ) ); }
	function el4_apply( $ops, $hash = null ) { return call( 'elementor-edit', array( 'post_id' => 5, 'operations' => $ops, 'confirm' => true, 'expected_state_hash' => null === $hash ? el4_hash() : $hash ) ); }

	/** A batch that must be refused: dry run and apply give the code, nothing is written and no checkpoint is made. */
	function el4_refused( $label, $ops, $code, $index = null ) {
		$raw  = el4_raw();
		$hash = el4_hash();
		foreach ( array( 'dry run' => el4_dry( $ops ), 'apply' => el4_apply( $ops, $hash ) ) as $how => $r ) {
			check( "$label ($how): $code", $code === code( $r ) && ( null === $index || $index === err( $r, 'operation_index' ) ), $r );
		}
		check( "$label: nothing changed and no checkpoint", $raw === el4_raw() && 0 === el4_checkpoints(), el4_checkpoints() );
	}

	function el4_add( $parent, $position, $element ) { return array( 'op' => 'add', 'parent_id' => $parent, 'position' => $position, 'element' => $element ); }
	$heading = array( 'type' => 'heading', 'settings' => array( 'title' => EL4_TITLE ) );

	manifest_check_el4();
	function manifest_check_el4() {
		$want = preg_split( '/\s+/', trim( file_get_contents( __DIR__ . '/../manifest/elementor-edit.txt' ) ) );
		check( 'the manifest lists the ability', array( 'elementor-edit' ) === $want && wp_has_ability( WPT_PREFIX . 'elementor-edit' ) );
	}
	$def = WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'elementor-edit' ];
	check( 'mode write, capability edit_pages', 'write' === $def['mode'] && 'edit_pages' === $def['capability'] );

	// Hero in one batch with refs.
	el4_setup( 'draft', array() );
	$hero = array(
		el4_add( 'document', 0, array( 'type' => 'container', 'ref' => 'hero', 'settings' => array( 'content_width' => 'boxed' ) ) ),
		el4_add( '@hero', 0, array( 'type' => 'heading', 'ref' => 'title', 'settings' => array( 'title' => EL4_TITLE ) ) ),
		el4_add( '@hero', 1, array( 'type' => 'text-editor', 'settings' => array( 'editor' => '<p>نص "quoted" \\ back</p>' ) ) ),
		el4_add( '@hero', 2, array( 'type' => 'button', 'ref' => 'cta', 'settings' => array( 'text' => 'ابدأ', 'link' => array( 'url' => 'https://example.test/?a=1' ) ) ) ),
		array( 'op' => 'update', 'element_id' => '@title', 'settings' => array( 'align' => 'center' ) ),
	);
	$start = el4_hash();
	$dry   = el4_dry( $hero );
	check( 'dry run returns the state hash and a plan', ! is_wp_error( $dry ) && false === $dry['applied'] && true === $dry['dry_run'] && $start === $dry['state_hash'] && isset( $dry['plan']['counts'] ) && 4 === $dry['plan']['counts']['added'] && 4 === $dry['plan']['counts']['elements_after'] && is_array( $dry['plan']['changed_ids'] ) && is_array( $dry['plan']['warnings'] ), $dry );
	check( 'dry run writes nothing', '[]' === el4_raw() && 0 === el4_checkpoints() );
	$r = el4_apply( $hero, $dry['state_hash'] );
	check( 'the hero is built', ! is_wp_error( $r ) && true === $r['applied'] && 4 === $r['element_count'] && true === $r['css_regenerated'] && $r['checkpoint_id'] > 0, $r );
	$data = el4_data();
	$map  = (array) $r['id_map'];
	check( 'id_map names every ref', array( 'hero', 'title', 'cta' ) === array_keys( $map ), $map );
	$ids = el4_ids( $data );
	check( 'the server made unique 7 hex IDs', 4 === count( array_unique( $ids ) ) && 4 === count( preg_grep( '/\A[0-9a-f]{7}\z/', $ids ) ), $ids );
	check( 'the structure and order are as asked', 1 === count( $data ) && $map['hero'] === $data[0]['id'] && array( 'heading', 'text-editor', 'button' ) === array_column( $data[0]['elements'], 'widgetType' ), $data );
	check( 'text is stored exactly', EL4_TITLE === $data[0]['elements'][0]['settings']['title'] && 'center' === $data[0]['elements'][0]['settings']['align'] );
	check( 'the new state hash is the hash of the page', el4_hash() === $r['state_hash'] );
	check( 'changed IDs are reported', 4 === $r['changed_total'] && ! array_diff( $ids, $r['changed_ids'] ), $r['changed_ids'] );

	el4_setup( 'draft', array() );
	$n = el4_apply( array( el4_add( 'document', 0, array( 'type' => 'container', 'ref' => '0' ) ) ) );
	check( 'id_map stays an object for a numeric ref', ! is_wp_error( $n ) && '{"0":"' === substr( wp_json_encode( $n['id_map'] ), 0, 6 ), $n );
	el4_setup( 'draft', array() );
	$r   = el4_apply( $hero );
	$map = (array) $r['id_map'];

	// Two batches with the hash from the first answer.
	$second = el4_apply( array( array( 'op' => 'update', 'element_id' => $map['title'], 'settings' => array( 'title' => 'ثاني' ) ) ), $r['state_hash'] );
	check( 'the second batch needs no dry run', ! is_wp_error( $second ) && 'ثاني' === el4_find( $map['title'] )['settings']['title'], $second );
	$stale = el4_apply( array( array( 'op' => 'delete', 'element_id' => $map['cta'], 'expected_descendants' => 0 ) ), $r['state_hash'] );
	check( 'a stale hash is a conflict', 'wpcmcp_edit_conflict' === code( $stale ) && null !== el4_find( $map['cta'] ), $stale );
	$stale = el4_apply( array( array( 'op' => 'delete', 'element_id' => 'nothere', 'expected_descendants' => 0 ) ), $r['state_hash'] );
	check( 'a stale hash is reported before an operation error', 'wpcmcp_edit_conflict' === code( $stale ), $stale );
	check( 'confirm is required', 'wpcmcp_confirmation_required' === code( call( 'elementor-edit', array( 'post_id' => 5, 'operations' => $hero, 'expected_state_hash' => el4_hash() ) ) ) );

	// Operation 7 of 10 is invalid.
	el4_setup();
	$ops = array();
	for ( $i = 1; $i <= 10; $i++ ) { $ops[] = 7 === $i ? array( 'op' => 'delete', 'element_id' => 'zzzzzzz', 'expected_descendants' => 0 ) : el4_add( 'aaaaaaa', 0, $heading ); }
	el4_refused( 'operation 7 of 10', $ops, 'wpcmcp_elementor_element_not_found', 7 );

	// Move into its own descendant, and other structure rules.
	el4_refused( 'move into a descendant', array( array( 'op' => 'move', 'element_id' => 'aaaaaaa', 'parent_id' => 'eeeeeee', 'position' => 0 ) ), 'wpcmcp_elementor_move_into_self', 1 );
	el4_refused( 'move into itself', array( array( 'op' => 'move', 'element_id' => 'eeeeeee', 'parent_id' => 'eeeeeee', 'position' => 0 ) ), 'wpcmcp_elementor_move_into_self', 1 );
	el4_refused( 'a widget as parent of add', array( el4_add( 'ccccccc', 0, $heading ) ), 'wpcmcp_elementor_parent_invalid', 1 );
	el4_refused( 'a widget as parent of move', array( array( 'op' => 'move', 'element_id' => 'fffffff', 'parent_id' => 'bbbbbbb', 'position' => 0 ) ), 'wpcmcp_elementor_parent_invalid', 1 );
	el4_refused( 'a widget at the document root', array( el4_add( 'document', 0, $heading ) ), 'wpcmcp_elementor_parent_invalid', 1 );
	$twice = el4_tree();
	$twice[1]['elements'][] = el4_widget( 'ccccccc', 'heading' );
	el4_setup( 'draft', $twice );
	el4_refused( 'a second element with the same ID', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'title' => 'x' ) ) ), 'wpcmcp_elementor_id_not_unique', 1 );
	el4_setup();
	el4_refused( 'a client ID on a new element', array( el4_add( 'aaaaaaa', 0, array( 'id' => 'abcdef1' ) + $heading ) ), 'wpcmcp_elementor_client_id', 1 );
	el4_refused( 'a client ID on a nested element', array( el4_add( 'aaaaaaa', 0, array( 'type' => 'container', 'children' => array( array( 'id' => 'abcdef1' ) + $heading ) ) ) ), 'wpcmcp_elementor_client_id', 1 );
	el4_refused( 'children on a widget', array( el4_add( 'aaaaaaa', 0, array( 'children' => array( $heading ) ) + $heading ) ), 'wpcmcp_elementor_operation_invalid', 1 );
	el4_refused( 'raw keys on a new element', array( el4_add( 'aaaaaaa', 0, array( 'elements' => array() ) + $heading ) ), 'wpcmcp_elementor_operation_invalid', 1 );
	el4_refused( 'an extra key on an operation', array( array( 'op' => 'delete', 'element_id' => 'ccccccc', 'expected_descendants' => 0, 'settings' => array() ) ), 'wpcmcp_elementor_operation_invalid', 1 );

	// delete with a wrong expected_descendants.
	$r = el4_dry( array( array( 'op' => 'delete', 'element_id' => 'aaaaaaa', 'expected_descendants' => 1 ) ) );
	check( 'a wrong expected_descendants is refused with the right number', 'wpcmcp_elementor_descendants_mismatch' === code( $r ) && 4 === err( $r, 'descendants' ) && 1 === err( $r, 'operation_index' ), $r );
	el4_refused( 'a wrong expected_descendants', array( array( 'op' => 'delete', 'element_id' => 'aaaaaaa', 'expected_descendants' => 0 ) ), 'wpcmcp_elementor_descendants_mismatch', 1 );
	$r = el4_apply( array( array( 'op' => 'delete', 'element_id' => 'aaaaaaa', 'expected_descendants' => 4 ) ) );
	check( 'delete with the right number', ! is_wp_error( $r ) && 3 === $r['element_count'] && null === el4_find( 'ccccccc' ) && 5 === $r['changed_total'], $r );

	// The HTML widget elsewhere on the page stays byte for byte, without unfiltered_html.
	el4_setup();
	$before_html = wp_json_encode( el4_tree()[0]['elements'][0] );
	$r = el4_apply( array(
		el4_add( '1111111', 0, $heading ),
		array( 'op' => 'update', 'element_id' => 'fffffff', 'settings' => array( 'icon_list' => array( array( '_id' => 'a1', 'text' => 'اثنان' ) ) ) ),
		array( 'op' => 'move', 'element_id' => 'ccccccc', 'parent_id' => '1111111', 'position' => 0 ),
	) );
	check( 'the batch is applied', ! is_wp_error( $r ) && true === $r['applied'], $r );
	check( 'the HTML widget is byte for byte the same', $before_html === wp_json_encode( el4_find( 'bbbbbbb' ) ) && EL4_HTML === el4_find( 'bbbbbbb' )['settings']['html'] );
	check( 'untouched elements are identical', el4_find( '2222222' ) === el4_tree()[1]['elements'][1] && el4_find( 'ddddddd' ) === el4_tree()[1]['elements'][0] );
	check( 'the moved element is identical', el4_find( 'ccccccc' ) === el4_tree()[0]['elements'][1] );

	// Other widgets: move, delete, duplicate only.
	el4_setup();
	el4_refused( 'update of a widget that is not allowed', array( array( 'op' => 'update', 'element_id' => '2222222', 'settings' => array( 'n' => 4 ) ) ), 'wpcmcp_elementor_widget_not_allowed', 1 );
	el4_refused( 'update of the html widget', array( array( 'op' => 'update', 'element_id' => 'bbbbbbb', 'settings' => array( 'html' => 'x' ) ) ), 'wpcmcp_elementor_widget_not_allowed', 1 );
	el4_refused( 'unset on the form', array( array( 'op' => 'update', 'element_id' => 'ddddddd', 'unset' => array( 'email_to' ) ) ), 'wpcmcp_elementor_widget_not_allowed', 1 );
	foreach ( array( 'html widget' => 'bbbbbbb', 'form' => 'ddddddd', 'container with an html widget' => 'aaaaaaa', 'container with a form' => '1111111' ) as $what => $id ) {
		el4_refused( "duplicate of a $what", array( array( 'op' => 'duplicate', 'element_id' => $id ) ), 'wpcmcp_elementor_duplicate_refused', 1 );
	}
	$r = el4_apply( array( array( 'op' => 'duplicate', 'element_id' => '2222222' ), array( 'op' => 'move', 'element_id' => 'bbbbbbb', 'parent_id' => '1111111', 'position' => 0 ) ) );
	check( 'another widget can be duplicated and the html widget moved', ! is_wp_error( $r ) && 'posts' === el4_data()[1]['elements'][3]['widgetType'] && 'bbbbbbb' === el4_data()[1]['elements'][0]['id'], $r );
	$r = el4_apply( array( array( 'op' => 'delete', 'element_id' => 'bbbbbbb', 'expected_descendants' => 0 ) ) );
	check( 'the html widget can be deleted', ! is_wp_error( $r ) && null === el4_find( 'bbbbbbb' ), $r );

	// add of types that may not be written.
	el4_setup();
	foreach ( array( 'html', 'shortcode', 'form', 'e-heading', 'template', 'global', 'section', 'column', '' ) as $type ) {
		el4_refused( 'add of ' . ( '' === $type ? 'no type' : $type ), array( el4_add( 'aaaaaaa', 0, array( 'type' => $type ) ) ), 'wpcmcp_elementor_widget_not_allowed', 1 );
		el4_refused( "nested add of $type", array( el4_add( 'aaaaaaa', 0, array( 'type' => 'container', 'children' => array( array( 'type' => $type ) ) ) ) ), 'wpcmcp_elementor_widget_not_allowed', 1 );
	}

	// Script, unsafe links, custom CSS, dynamic values, media.
	$script = 'مرحبا <script>alert(1)</script>';
	el4_refused( 'script in a new heading', array( el4_add( 'aaaaaaa', 0, array( 'type' => 'heading', 'settings' => array( 'title' => $script ) ) ) ), 'wpcmcp_elementor_setting_unsafe', 1 );
	el4_refused( 'script in an updated heading', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'title' => '</SCRIPT >' ) ) ), 'wpcmcp_elementor_setting_unsafe', 1 );
	el4_refused( 'a javascript link', array( array( 'op' => 'update', 'element_id' => 'fffffff', 'settings' => array( 'link' => array( 'url' => 'javascript:alert(1)' ) ) ) ), 'wpcmcp_elementor_setting_unsafe', 1 );
	el4_refused( 'custom css', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'custom_css' => 'a{}' ) ) ), 'wpcmcp_elementor_setting_blocked', 1 );
	el4_refused( 'a new dynamic value', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'title' => array( '$$type' => 'dynamic', 'value' => array() ) ) ) ), 'wpcmcp_elementor_setting_blocked', 1 );
	el4_refused( 'the inside of a stored dynamic value', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'link' => array( 'value' => array( 'name' => 'shortcode' ) ) ) ) ), 'wpcmcp_elementor_setting_blocked', 1 );
	$r = el4_apply( array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'link' => array( '$$type' => 'string', 'value' => 'x' ) ) ) ) );
	check( 'a stored dynamic value can be replaced with a plain one', ! is_wp_error( $r ) && 'string' === el4_find( 'ccccccc' )['settings']['link']['$$type'], $r );
	el4_setup();
	$stored = el4_tree();
	$stored[0]['elements'][1]['settings']['selected'] = array( 'id' => 20, 'url' => '/i.png' );
	el4_setup( 'draft', $stored );
	el4_refused( 'a media ID merged into a stored media value', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'selected' => array( 'id' => 999 ) ) ) ), 'wpcmcp_elementor_setting_blocked', 1 );
	el4_setup();

	// update: merge, new keys, unset.
	$r = el4_apply( array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'size' => 'xl' ), 'unset' => array( 'link' ) ) ) );
	$s = el4_find( 'ccccccc' )['settings'];
	check( 'update adds a new key, removes an unset one and keeps the rest', ! is_wp_error( $r ) && 'xl' === $s['size'] && ! isset( $s['link'] ) && EL4_TITLE === $s['title'] && isset( $s['__globals__'] ), $s );
	// JSON {} arrives as an empty array. Merged into a stored object it changes nothing, as in elementor-update-widget.
	$stored = el4_tree();
	$stored[0]['elements'][1]['settings']['typography_font_size'] = array( 'unit' => 'px', 'size' => 40 );
	$stored[0]['elements'][1]['settings']['gallery'] = array( array( 'id' => 20 ) );
	el4_setup( 'draft', $stored );
	$r = el4_apply( array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'settings' => array( 'typography_font_size' => array(), 'link' => array(), 'gallery' => array(), 'size' => 'xl' ) ) ) );
	$s = el4_find( 'ccccccc' )['settings'];
	check( 'an empty object does not wipe a stored object', ! is_wp_error( $r ) && array( 'unit' => 'px', 'size' => 40 ) === $s['typography_font_size'] && 'dynamic' === $s['link']['$$type'], $s );
	check( 'an empty list replaces a stored list', array() === $s['gallery'], $s );
	el4_refused_after_reset();
	function el4_refused_after_reset() {
		el4_setup();
		el4_refused( 'unset of __globals__', array( array( 'op' => 'update', 'element_id' => 'ccccccc', 'unset' => array( '__globals__' ) ) ), 'wpcmcp_elementor_operation_invalid', 1 );
		el4_refused( 'update with nothing to do', array( array( 'op' => 'update', 'element_id' => 'ccccccc' ) ), 'wpcmcp_elementor_operation_invalid', 1 );
	}

	// position and refs.
	el4_refused( 'position below 0', array( el4_add( 'aaaaaaa', -1, $heading ) ), 'wpcmcp_elementor_position_invalid', 1 );
	el4_refused( 'position past the end', array( el4_add( 'aaaaaaa', 4, $heading ) ), 'wpcmcp_elementor_position_invalid', 1 );
	el4_refused( 'move past the end of the same list', array( array( 'op' => 'move', 'element_id' => 'bbbbbbb', 'parent_id' => 'aaaaaaa', 'position' => 3 ) ), 'wpcmcp_elementor_position_invalid', 1 );
	el4_refused( 'an unknown ref', array( el4_add( '@nope', 0, $heading ) ), 'wpcmcp_elementor_ref_unknown', 1 );
	el4_refused( 'a ref before its add', array( array( 'op' => 'update', 'element_id' => '@late', 'settings' => array( 'title' => 'x' ) ), el4_add( 'aaaaaaa', 0, array( 'ref' => 'late' ) + $heading ) ), 'wpcmcp_elementor_ref_unknown', 1 );
	el4_refused( 'a ref used twice', array( el4_add( 'aaaaaaa', 0, array( 'ref' => 'a' ) + $heading ), el4_add( 'aaaaaaa', 0, array( 'ref' => 'a' ) + $heading ) ), 'wpcmcp_elementor_ref_invalid', 2 );
	foreach ( array( 'no operations' => array(), '51 operations' => array_fill( 0, 51, el4_add( 'aaaaaaa', 0, $heading ) ) ) as $what => $ops ) {
		check( "$what is refused", is_wp_error( el4_dry( $ops ) ) && 0 === el4_checkpoints() );
	}

	// Duplicate of a nested container.
	el4_setup();
	$r = el4_apply( array( array( 'op' => 'duplicate', 'element_id' => 'eeeeeee' ) ) );
	$list = el4_data()[0]['elements'];
	check( 'the copy follows the original', ! is_wp_error( $r ) && 4 === count( $list ) && 'eeeeeee' === $list[2]['id'] && el4_tree()[0]['elements'][2] === $list[2], $r );
	$copy = $list[3];
	check( 'all IDs of the copy are new', ! array_intersect( el4_ids( array( $copy ) ), el4_ids( el4_tree() ) ) && 2 === count( array_unique( el4_ids( array( $copy ) ) ) ) );
	check( 'settings are equal', $copy['settings'] === $list[2]['settings'] && $copy['elements'][0]['settings'] === $list[2]['elements'][0]['settings'] );
	check( 'both new IDs are reported', 2 === $r['changed_total'], $r );

	el4_setup();
	$r = el4_dry( array( array( 'op' => 'duplicate', 'element_id' => 'eeeeeee' ) ) );
	check( 'the source of a copy does not change, so the plan does not list it', ! is_wp_error( $r ) && array() === $r['plan']['changed_ids'] && 2 === $r['plan']['counts']['duplicated'], $r );

	// Legacy sections: an inner section belongs in a column. Its isInner flag cannot be changed here.
	$inner  = array( 'id' => 'innersc', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'innerco', 'elType' => 'column', 'settings' => array( '_column_size' => 100 ), 'elements' => array(), 'isInner' => true ) ), 'isInner' => true );
	$legacy = array( array( 'id' => 'outersc', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'outerco', 'elType' => 'column', 'settings' => array( '_column_size' => 100 ), 'elements' => array( $inner ), 'isInner' => false ) ), 'isInner' => false ), el4_box( 'aaaaaaa' ) );
	el4_setup( 'draft', $legacy );
	el4_refused( 'an inner section at the document root', array( array( 'op' => 'move', 'element_id' => 'innersc', 'parent_id' => 'document', 'position' => 0 ) ), 'wpcmcp_elementor_parent_invalid', 1 );
	$r = el4_apply( array( array( 'op' => 'move', 'element_id' => 'outersc', 'parent_id' => 'document', 'position' => 1 ) ) );
	check( 'a top section can be moved', ! is_wp_error( $r ) && 'outersc' === el4_data()[1]['id'], $r );

	// Published page, lock, autosave, kit.
	el4_setup( 'publish' );
	register_post_type( 'page' );
	check( 'a published page needs confirm_live', 'wpcmcp_elementor_live_confirmation_required' === code( el4_apply( array( el4_add( 'aaaaaaa', 0, $heading ) ) ) ) && 0 === el4_checkpoints() );
	el4_setup();
	update_post_meta( 5, '_edit_lock', time() . ':3' );
	$r = el4_dry( array( el4_add( 'aaaaaaa', 0, $heading ) ) );
	check( 'a locked page is refused', 'wpcmcp_content_locked' === code( $r ), $r );
	$r = el4_apply( array( el4_add( 'aaaaaaa', 0, $heading ) ), 'x' );
	check( 'a locked page is refused on apply', 'wpcmcp_content_locked' === code( $r ) && 0 === el4_checkpoints(), $r );
	el4_setup();
	wps_post( 90, array( 'post_type' => 'revision', 'post_parent' => 5, 'post_name' => '5-autosave-v1', 'post_modified_gmt' => '2027-03-03 00:00:00' ) );
	$r = el4_apply( array( el4_add( 'aaaaaaa', 0, $heading ) ), 'x' );
	check( 'a newer autosave is refused', 'wpcmcp_elementor_staged_changes' === code( $r ) && 0 === el4_checkpoints(), $r );
	el4_setup();
	$GLOBALS['wps']['posts'][5]->post_type = 'elementor_library';
	update_option( 'elementor_active_kit', 5 );
	el4_refused( 'the kit', array( el4_add( 'aaaaaaa', 0, $heading ) ), 'wpcmcp_elementor_kit_refused' );

	// Save, verify or CSS fails: exact old tree.
	foreach ( array( 'save' => 'fail', 'verify' => 'side', 'css' => '' ) as $what => $mode ) {
		$doc = el4_setup();
		$raw = el4_data();
		$hash = el4_hash();
		$doc->mode = $mode;
		\Elementor\Core\Files\CSS\Post::$fail = 'css' === $what;
		$r = el4_apply( array( array( 'op' => 'delete', 'element_id' => 'aaaaaaa', 'expected_descendants' => 4 ) ), $hash );
		\Elementor\Core\Files\CSS\Post::$fail = false;
		check( "a $what failure is rolled back", 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ), $r );
		check( "after a $what failure the tree and template are exactly as before", $raw === el4_data() && 'elementor_canvas' === get_post_meta( 5, '_wp_page_template', true ) );
		check( "the $what error holds no settings or paths", false === strpos( serialize( is_wp_error( $r ) ? $r->get_error_data() : $r ), 'secret' ) && false === strpos( serialize( is_wp_error( $r ) ? $r->get_error_data() : $r ), 'example.test' ) );
	}

	// before and after contain no settings.
	el4_setup();
	foreach ( array( 'dry run' => el4_dry( array( el4_add( 'aaaaaaa', 0, $heading ) ) ), 'apply' => el4_apply( array( el4_add( 'aaaaaaa', 0, $heading ) ) ) ) as $what => $r ) {
		check( "$what: before and after are the public view", ! is_wp_error( $r ) && array( 'state_hash', 'status', 'title', 'element_count', 'template' ) === array_keys( $r['before'] ) && array( 'state_hash', 'status', 'title', 'element_count', 'template' ) === array_keys( $r['after'] ), $r );
		$text = serialize( $r );
		check( "$what: the answer holds no settings", false === strpos( $text, '<script' ) && false === strpos( $text, 'example.test' ) && false === strpos( $text, 'globals' ) && false === strpos( $text, 'واحد' ) && false === strpos( $text, EL4_TITLE ), $text );
	}

	// 30 elements in 2 calls, one restore returns the exact start.
	el4_setup( 'draft', array() );
	$start = WPCMCP_Elementor_Document::state( 5 );
	$ops = array( el4_add( 'document', 0, array( 'type' => 'container', 'ref' => 'root' ) ) );
	for ( $i = 0; $i < 29; $i++ ) { $ops[] = el4_add( '@root', $i, array( 'type' => 'heading', 'settings' => array( 'title' => "عنوان $i" ) ) ); }
	$dry = el4_dry( $ops );
	$r = el4_apply( $ops, is_wp_error( $dry ) ? '' : $dry['state_hash'] );
	check( '30 elements in two calls', ! is_wp_error( $r ) && 30 === $r['element_count'] && 1 === el4_checkpoints(), $r );
	$rd = call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'dry_run' => true ) );
	$back = call( 'checkpoint-restore', array( 'checkpoint_id' => $r['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => is_wp_error( $rd ) ? '' : $rd['state_hash'] ) );
	check( 'one restore returns the exact start', ! is_wp_error( $back ) && true === $back['applied'] && WPCMCP_Elementor_Document::same( WPCMCP_Elementor_Document::state( 5 ), $start ), $back );
	check( 'the checkpoint is described as restorable', ! is_wp_error( $r ) && true === $r['checkpoint']['restorable'], $r );

	// The answer to a batch of 50 stays under 8 KB, at its largest.
	$big = array();
	for ( $i = 0; $i < 12; $i++ ) { $big[] = el4_box( "c$i", array_map( static function ( $j ) use ( $i ) { return el4_widget( "w{$i}x$j", 'heading' ); }, range( 0, 29 ) ) ); }
	el4_setup( 'draft', $big );
	$GLOBALS['wps']['posts'][5]->post_title = str_repeat( 'ع', 2000 );
	$ops = array();
	for ( $i = 0; $i < 39; $i++ ) { $ops[] = el4_add( 'c0', 0, array( 'type' => 'heading', 'ref' => str_pad( "r$i", 32, 'r' ) ) ); }
	for ( $i = 1; $i < 12; $i++ ) { $ops[] = array( 'op' => 'delete', 'element_id' => "c$i", 'expected_descendants' => 30 ); }
	check( 'the batch has 50 operations', 50 === count( $ops ) );
	$dry = el4_dry( $ops );
	$r   = el4_apply( $ops );
	foreach ( array( 'dry run' => $dry, 'apply' => $r ) as $what => $answer ) {
		check( "$what of 50 operations stays under 8 KB", ! is_wp_error( $answer ) && strlen( wp_json_encode( $answer ) ) < 8192, is_wp_error( $answer ) ? $answer : strlen( wp_json_encode( $answer ) ) );
	}
	check( 'a long list of changed IDs is cut and says so', ! is_wp_error( $r ) && true === $r['changed_truncated'] && $r['changed_total'] > count( $r['changed_ids'] ), $r );

	// Guardrails: the post is the target.
	$targets = apply_filters( 'wpcmcp_guardrail_targets', array() );
	check( 'the guardrail target is the post', isset( $targets[ WPT_PREFIX . 'elementor-edit' ] ) && array( 'posts' => array( 5 ) ) === call_user_func( $targets[ WPT_PREFIX . 'elementor-edit' ], array( 'post_id' => 5 ) ) && null === call_user_func( $targets[ WPT_PREFIX . 'elementor-edit' ], array() ) );
	el4_setup();
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => 'post', 'value' => 5, 'note' => '' ) ) ) );
	el4_refused( 'a protected post', array( el4_add( 'aaaaaaa', 0, $heading ) ), 'wpcmcp_guardrail_blocked' );
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => 'post', 'value' => 77, 'note' => '' ) ) ) );
	$r = el4_apply( array( el4_add( 'aaaaaaa', 0, $heading ) ) );
	check( 'a rule for another post does not block', ! is_wp_error( $r ) && true === $r['applied'], $r );

	finish();
}
