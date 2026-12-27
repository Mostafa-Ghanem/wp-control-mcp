<?php
/** PV1: elementor-preview-check: does the page really render? Task: docs/tasks/PV1.md */
require __DIR__ . '/../lib/harness.php';

/* Missing WordPress and Elementor helpers stubbed locally (do not edit tests/lib/). */
$GLOBALS['pv1_remote_calls']    = array();
$GLOBALS['pv1_remote_response'] = null;
$GLOBALS['pv1_css_files']       = array();

function admin_url( $path = '' ) {
	return home_url( '/wp-admin/' . ltrim( (string) $path, '/' ) );
}
function get_preview_post_link( $post = null ) {
	$p = is_object( $post ) ? $post : get_post( $post );
	if ( ! $p ) {
		return null;
	}
	return home_url( '/?p=' . $p->ID . '&preview=true' );
}
function setup_postdata( $post ) {
	$GLOBALS['pv1_setup_postdata_id'] = is_object( $post ) ? $post->ID : 0;
	return true;
}
function wp_reset_postdata() {
	$GLOBALS['pv1_reset_postdata_called'] = true;
}
function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['pv1_remote_calls'][] = array( 'url' => $url, 'args' => $args );
	return $GLOBALS['pv1_remote_response'];
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}
function wp_remote_retrieve_headers( $response ) {
	return is_array( $response ) && isset( $response['headers'] ) ? $response['headers'] : array();
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
}

/* Minimal Elementor runtime stubs for preview rendering. */
eval( '
namespace Elementor\Core\Files\CSS {
	class Post {
		private $post_id;
		public function __construct( $post_id ) { $this->post_id = (int) $post_id; }
		public static function create( $post_id ) { return new self( $post_id ); }
		public function get_path() {
			return isset( $GLOBALS["pv1_css_files"][ $this->post_id ] ) ? $GLOBALS["pv1_css_files"][ $this->post_id ] : "";
		}
	}
}
namespace Elementor {
	class PV1_Fake_Document {
		public $id;
		public $elements;
		public $built = true;
		public $editable = true;
		public function __construct( $id, $elements = array(), $built = true, $editable = true ) {
			$this->id = (int) $id;
			$this->elements = $elements;
			$this->built = $built;
			$this->editable = $editable;
		}
		public function get_main_id() { return $this->id; }
		public function get_elements_data() { return $this->elements; }
		public function is_built_with_elementor() { return $this->built; }
		public function is_editable_by_current_user() { return $this->editable; }
		public function get_edit_url() { return home_url( "/wp-admin/post.php?post=" . $this->id . "&action=elementor" ); }
	}
	class PV1_Fake_Documents {
		public $docs = array();
		public $current = null;
		public $stack = array();
		public function get( $id ) { return isset( $this->docs[ (int) $id ] ) ? $this->docs[ (int) $id ] : null; }
		public function get_current() { return $this->current; }
		public function switch_to_document( $doc ) {
			$this->stack[] = $this->current;
			$this->current = $doc;
		}
		public function restore_document() {
			$this->current = array_pop( $this->stack );
		}
	}
	class PV1_Fake_Frontend {
		public $renderer = null;
		public function get_builder_content( $post_id, $with_css = false ) {
			if ( is_callable( $this->renderer ) ) {
				return call_user_func( $this->renderer, $post_id, $with_css );
			}
			return "";
		}
	}
	class Plugin {
		public static $instance;
		public $documents;
		public $frontend;
		public function __construct() {
			$this->documents = new PV1_Fake_Documents();
			$this->frontend  = new PV1_Fake_Frontend();
		}
	}
}
' );

\Elementor\Plugin::$instance = new \Elementor\Plugin();

load_module( 'elementor-preview' );
manifest_check( 'elementor-preview' );

/* Helper to build a 3-widget tree. */
function pv1_sample_tree( $att_id = 0 ) {
	$img_settings = $att_id > 0 ? array( 'image' => array( 'id' => $att_id, 'url' => 'https://example.test/img.jpg' ) ) : array();
	return array(
		array(
			'id'       => 'sec1',
			'elType'   => 'container',
			'settings' => array(),
			'elements' => array(
				array( 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'مرحبا' ) ),
				array( 'id' => 'w2', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array() ),
				array( 'id' => 'w3', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => $img_settings ),
			),
		),
	);
}

/* 1. Tree with 3 widgets, one renders empty: its ID is in missing. Also checks CSS generation, Arabic & entities, alt, empty links, headings, warnings, no mutations, and < 8 KB without HTML. */
wps_reset();
$css_tmp = sys_get_temp_dir() . '/wpcmcp-pv1-css-' . getmypid() . '.css';
if ( is_file( $css_tmp ) ) {
	@unlink( $css_tmp );
}
$GLOBALS['pv1_css_files'] = array( 10 => $css_tmp );
$page = wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Arabic Draft' ) );
update_post_meta( 10, '_elementor_edit_mode', 'builder' );
$meta_before = $GLOBALS['wps']['meta'][10];
$post_before = clone $GLOBALS['wps']['posts'][10];

/* Valid attachment 50, deleted attachment 999 referenced in HTML. */
wps_post( 50, array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
$doc10 = new \Elementor\PV1_Fake_Document( 10, pv1_sample_tree( 50 ) );
\Elementor\Plugin::$instance->documents->docs    = array( 10 => $doc10 );
\Elementor\Plugin::$instance->documents->current = null;
\Elementor\Plugin::$instance->documents->stack   = array();

$outer_post      = wps_post( 77, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
$GLOBALS['post'] = $outer_post;

\Elementor\Plugin::$instance->frontend->renderer = static function ( $post_id, $with_css ) use ( $doc10, $css_tmp ) {
	\Elementor\Plugin::$instance->documents->switch_to_document( $doc10 );
	echo 'STRAY OUTPUT THAT MUST BE DISCARDED';
	trigger_error( 'pv1 synthetic warning', E_USER_WARNING );
	if ( $with_css ) {
		file_put_contents( $css_tmp, '.elementor-10 { color: red; }' );
	}
	return '<div class="elementor-element" data-id="sec1">'
		. '<div class="elementor-element elementor-widget" data-id="w1"><div class="elementor-widget-container"><h1>مرحباً &amp; &quot;أهلاً&quot;</h1><h3>Skipped H2</h3></div></div>'
		. '<div class="elementor-element elementor-widget" data-id="w2"><div class="elementor-widget-container">   </div></div>'
		. '<div class="elementor-element elementor-widget" data-id="w3"><div class="elementor-widget-container"><img src="a.jpg" class="wp-image-50" /><img src="b.jpg" class="wp-image-999" alt="ok" /><a href="#"></a></div></div>'
		. '</div>';
};

ob_start();
$r = call(
	'elementor-preview-check',
	array(
		'post_id'     => 10,
		'expect_ids'  => array( 'w1', 'w2', 'w3', 'missing-explicit' ),
		'expect_text' => array( 'مرحباً & "أهلاً"', 'not-on-page' ),
	)
);
$stray = ob_get_clean();
if ( is_file( $css_tmp ) ) {
	@unlink( $css_tmp );
}

check( 'stray output during render is discarded', '' === $stray, $stray );
check( 'draft preview check succeeds', ! is_wp_error( $r ) && is_array( $r ), $r );
check( 'rendered is true and html_bytes > 0', true === $r['rendered'] && $r['html_bytes'] > 0, $r );
check( 'widget w2 rendering empty is in missing', in_array( 'w2', $r['missing'], true ), $r['missing'] );
check( 'explicitly expected missing id is in missing', in_array( 'missing-explicit', $r['missing'], true ), $r['missing'] );
check( 'rendered widgets w1 and w3 are not in missing', ! in_array( 'w1', $r['missing'], true ) && ! in_array( 'w3', $r['missing'], true ), $r['missing'] );
check( 'elements_in_tree is 4 and elements_in_html is 4', 4 === $r['elements_in_tree'] && 4 === $r['elements_in_html'], array( $r['elements_in_tree'], $r['elements_in_html'] ) );
check( 'Arabic text with HTML entities is found', isset( $r['expected_text'][0] ) && true === $r['expected_text'][0]['found'], $r['expected_text'] );
check( 'absent expected text is false', isset( $r['expected_text'][1] ) && false === $r['expected_text'][1]['found'], $r['expected_text'] );
check( 'images_without_alt counts image missing alt', 1 === $r['images_without_alt'], $r['images_without_alt'] );
check( 'deleted attachment 999 is listed in missing_attachments', in_array( 999, $r['missing_attachments'], true ) && ! in_array( 50, $r['missing_attachments'], true ), $r['missing_attachments'] );
check( 'empty_links counts empty anchor', 1 === $r['empty_links'], $r['empty_links'] );
check( 'headings detects skipped level h1 -> h3', false === $r['headings']['in_order'] && array( 1, 3 ) === $r['headings']['levels'], $r['headings'] );
check( 'css reports exists and generated', true === $r['css']['exists'] && true === $r['css']['generated'], $r['css'] );
check( 'php_warnings counted', $r['php_warnings'] >= 1, $r['php_warnings'] );
check( 'edit_url and preview_url returned', false !== strpos( $r['edit_url'], 'action=elementor' ) && false !== strpos( $r['preview_url'], 'preview=true' ), array( $r['edit_url'], $r['preview_url'] ) );
check( 'limitations mentions header/footer, scripts, visual', false !== stripos( $r['limitations'], 'header' ) && false !== stripos( $r['limitations'], 'script' ) && false !== stripos( $r['limitations'], 'visual' ), $r['limitations'] );
check( 'global post restored after render', isset( $GLOBALS['post'] ) && 77 === $GLOBALS['post']->ID, $GLOBALS['post'] );
check( 'Elementor current document restored after render', null === \Elementor\Plugin::$instance->documents->get_current(), \Elementor\Plugin::$instance->documents->get_current() );
check( 'post and meta unchanged by preview check', $GLOBALS['wps']['meta'][10] === $meta_before && $GLOBALS['wps']['posts'][10] == $post_before );

$encoded = wp_json_encode( $r );
check( 'answer has no HTML and stays under 8 KB', is_string( $encoded ) && strlen( $encoded ) < 8192 && false === strpos( $encoded, '<div' ) && false === strpos( $encoded, '<h1' ) && false === strpos( $encoded, '<img' ), strlen( (string) $encoded ) );

/* 2. Attachment deleted in tree settings (even if not in HTML) is listed. */
$doc11 = new \Elementor\PV1_Fake_Document( 10, pv1_sample_tree( 888 ) );
\Elementor\Plugin::$instance->documents->docs[10] = $doc11;
\Elementor\Plugin::$instance->frontend->renderer  = static function () {
	return '<div data-id="sec1"><div data-id="w1"><h2>Title</h2></div><div data-id="w2"><p>Body</p></div><div data-id="w3"><img src="x.jpg" alt="desc" /></div></div>';
};
$r_att = call( 'elementor-preview-check', array( 'post_id' => 10 ) );
check( 'deleted attachment 888 from tree settings is listed', ! is_wp_error( $r_att ) && in_array( 888, $r_att['missing_attachments'], true ), $r_att );

/* 3. A widget that throws while rendering: rendered false, clear code, global post and current document restored. */
$prev_doc = new \Elementor\PV1_Fake_Document( 77, array() );
\Elementor\Plugin::$instance->documents->current = $prev_doc;
\Elementor\Plugin::$instance->documents->stack   = array();
$GLOBALS['post']                                 = $outer_post;
\Elementor\Plugin::$instance->frontend->renderer = static function () use ( $doc10 ) {
	\Elementor\Plugin::$instance->documents->switch_to_document( $doc10 );
	$GLOBALS['post'] = get_post( 10 );
	throw new RuntimeException( 'Secret internal path /var/www/secret.php failed' );
};
$r_throw = call( 'elementor-preview-check', array( 'post_id' => 10 ) );
check( 'throwing widget returns structured response with rendered false', ! is_wp_error( $r_throw ) && false === $r_throw['rendered'], $r_throw );
check( 'throwing widget has clear error_code and leaks no exception message', 'wpcmcp_elementor_render_exception' === $r_throw['error_code'] && false === strpos( (string) wp_json_encode( $r_throw ), '/var/www/secret.php' ), $r_throw );
check( 'global post restored after throwing widget', isset( $GLOBALS['post'] ) && 77 === $GLOBALS['post']->ID, $GLOBALS['post'] );
check( 'Elementor current document restored after throwing widget', $prev_doc === \Elementor\Plugin::$instance->documents->get_current(), \Elementor\Plugin::$instance->documents->get_current() );

/* 4. Draft with check_live: refused. */
$GLOBALS['pv1_remote_calls'] = array();
$r_draft_live                = call( 'elementor-preview-check', array( 'post_id' => 10, 'check_live' => true ) );
check( 'draft with check_live is refused', 'wpcmcp_preview_not_published' === code( $r_draft_live ) && 400 === err( $r_draft_live, 'status' ), $r_draft_live );
check( 'draft with check_live makes no remote HTTP call', array() === $GLOBALS['pv1_remote_calls'], $GLOBALS['pv1_remote_calls'] );

/* 5. Redirect from the permalink: reported, not followed. */
wps_post( 20, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Published Page' ) );
$doc20 = new \Elementor\PV1_Fake_Document( 20, pv1_sample_tree( 50 ) );
\Elementor\Plugin::$instance->documents->docs[20] = $doc20;
\Elementor\Plugin::$instance->frontend->renderer  = static function () {
	return '<div data-id="sec1"><div data-id="w1"><h1>مرحبا</h1></div><div data-id="w2"><p>ok</p></div><div data-id="w3"><img src="a.jpg" alt="a" /></div></div>';
};
$GLOBALS['pv1_remote_calls']    = array();
$GLOBALS['pv1_remote_response'] = array(
	'response' => array( 'code' => 301 ),
	'headers'  => array(
		'location'          => 'https://example.test/new-slug/',
		'x-litespeed-cache' => 'hit',
	),
	'body'     => '<html><body>Redirecting...</body></html>',
);
$r_redir = call( 'elementor-preview-check', array( 'post_id' => 20, 'check_live' => true, 'expect_text' => array( 'مرحبا' ) ) );
check( 'redirect check succeeds and reports redirect without following', ! is_wp_error( $r_redir ) && is_array( $r_redir['live'] ) && 301 === $r_redir['live']['status'] && true === $r_redir['live']['redirected'] && false === $r_redir['live']['ok'], $r_redir );
check( 'redirect_location and LiteSpeed header reported', 'https://example.test/new-slug/' === $r_redir['live']['redirect_location'] && 'hit' === $r_redir['live']['cache_headers']['x-litespeed-cache'], $r_redir['live'] );
check( 'wp_safe_remote_get called once with permalink, timeout 8, redirection 0, limit 1MB', 1 === count( $GLOBALS['pv1_remote_calls'] ) && get_permalink( 20 ) === $GLOBALS['pv1_remote_calls'][0]['url'] && 8 === $GLOBALS['pv1_remote_calls'][0]['args']['timeout'] && 0 === $GLOBALS['pv1_remote_calls'][0]['args']['redirection'] && 1048576 === $GLOBALS['pv1_remote_calls'][0]['args']['limit_response_size'], $GLOBALS['pv1_remote_calls'] );

/* 6. Published page with check_live 200: reports WP Rocket header and expected text found, no HTML returned. */
$GLOBALS['pv1_remote_calls']    = array();
$GLOBALS['pv1_remote_response'] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array(
		'X-Rocket-Nginx-Serving-Static' => 'HIT',
		'X-LiteSpeed-Cache'             => 'miss',
	),
	'body'     => '<html><body><h1>مرحبا بكم &amp; أهلاً</h1></body></html>',
);
$r_live_ok = call( 'elementor-preview-check', array( 'post_id' => 20, 'check_live' => true, 'expect_text' => array( 'مرحبا بكم & أهلاً' ) ) );
check( 'live 200 reports ok true and cache headers', ! is_wp_error( $r_live_ok ) && true === $r_live_ok['live']['ok'] && 200 === $r_live_ok['live']['status'] && 'HIT' === $r_live_ok['live']['cache_headers']['x-rocket-nginx-serving-static'], $r_live_ok['live'] );
check( 'live 200 finds expected Arabic text with entities', true === $r_live_ok['live']['expected_text'][0]['found'], $r_live_ok['live']['expected_text'] );
check( 'live 200 response contains no HTML', false === strpos( (string) wp_json_encode( $r_live_ok ), '<html' ) && false === strpos( (string) wp_json_encode( $r_live_ok ), '<h1' ) );

/* 7. Spacer, divider, and font-icon widgets in HTML are NOT reported as missing. */
wps_post( 25, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Spacer Divider Icon' ) );
$tree_sdi = array(
	array(
		'id'       => 'sec-sdi',
		'elType'   => 'container',
		'settings' => array(),
		'elements' => array(
			array( 'id' => 'spc', 'elType' => 'widget', 'widgetType' => 'spacer', 'settings' => array() ),
			array( 'id' => 'div', 'elType' => 'widget', 'widgetType' => 'divider', 'settings' => array() ),
			array( 'id' => 'ico', 'elType' => 'widget', 'widgetType' => 'icon', 'settings' => array() ),
			array( 'id' => 'emp', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array() ),
		),
	),
);
\Elementor\Plugin::$instance->documents->docs[25] = new \Elementor\PV1_Fake_Document( 25, $tree_sdi );
\Elementor\Plugin::$instance->frontend->renderer  = static function () {
	return '<div class="elementor-element" data-id="sec-sdi">'
		. '<div class="elementor-element elementor-widget elementor-widget-spacer" data-id="spc"><div class="elementor-widget-container"><div class="elementor-spacer"><div class="elementor-spacer-inner"></div></div></div></div>'
		. '<div class="elementor-element elementor-widget elementor-widget-divider" data-id="div"><div class="elementor-widget-container"><div class="elementor-divider"><span class="elementor-divider-separator"></span></div></div></div>'
		. '<div class="elementor-element elementor-widget elementor-widget-icon" data-id="ico"><div class="elementor-widget-container"><div class="elementor-icon-wrapper"><div class="elementor-icon"><i aria-hidden="true" class="fas fa-star"></i></div></div></div></div>'
		. '<div class="elementor-element elementor-widget elementor-widget-text-editor" data-id="emp"><div class="elementor-widget-container">   </div></div>'
		. '</div>';
};
$r_sdi = call( 'elementor-preview-check', array( 'post_id' => 25 ) );
check(
	'spacer, divider, and icon widgets are not reported as missing',
	! is_wp_error( $r_sdi )
		&& ! in_array( 'spc', $r_sdi['missing'], true )
		&& ! in_array( 'div', $r_sdi['missing'], true )
		&& ! in_array( 'ico', $r_sdi['missing'], true ),
	is_wp_error( $r_sdi ) ? $r_sdi : $r_sdi['missing']
);
check( 'truly empty widget emp is still reported as missing', ! is_wp_error( $r_sdi ) && in_array( 'emp', $r_sdi['missing'], true ), is_wp_error( $r_sdi ) ? $r_sdi : $r_sdi['missing'] );

/* 8. 10 long Arabic expect_text needles (90+ Arabic chars each) with check_live stay under 8 KB and still match accurately. */
$long_needles = array();
$body_parts   = array();
for ( $i = 1; $i <= 10; $i++ ) {
	$needle         = 'فقرة عربية لاختبار الحجم ' . str_repeat( 'العربية ', 8 ) . $i;
	$long_needles[] = $needle;
	$body_parts[]   = '<p>' . $needle . '</p>';
}
$long_html = '<div data-id="sec1"><div data-id="w1">' . implode( '', $body_parts ) . '</div><div data-id="w2"><p>ok</p></div><div data-id="w3"><img src="a.jpg" alt="a" /></div></div>';
\Elementor\Plugin::$instance->frontend->renderer = static function () use ( $long_html ) {
	return $long_html;
};
$GLOBALS['pv1_remote_calls']    = array();
$GLOBALS['pv1_remote_response'] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array(
		'X-LiteSpeed-Cache' => 'hit',
	),
	'body'     => '<html><body>' . $long_html . '</body></html>',
);
$r_long      = call( 'elementor-preview-check', array( 'post_id' => 20, 'check_live' => true, 'expect_text' => $long_needles ) );
$long_json   = wp_json_encode( $r_long );
$all_found   = ! is_wp_error( $r_long ) && 10 === count( $r_long['expected_text'] ) && 10 === count( $r_long['live']['expected_text'] );
if ( $all_found ) {
	foreach ( $r_long['expected_text'] as $item ) {
		if ( true !== $item['found'] ) {
			$all_found = false;
		}
	}
	foreach ( $r_long['live']['expected_text'] as $item ) {
		if ( true !== $item['found'] ) {
			$all_found = false;
		}
	}
}
check( '10 long Arabic needles with check_live match in both render and live', $all_found, is_wp_error( $r_long ) ? $r_long : array( 'render' => count( $r_long['expected_text'] ), 'live' => count( $r_long['live']['expected_text'] ) ) );
check( '10 long Arabic needles with check_live stays under 8 KB', is_string( $long_json ) && strlen( $long_json ) < 8192, is_string( $long_json ) ? strlen( $long_json ) : $long_json );

/* 9. No edit_post: refused. */
$GLOBALS['wps']['denied'] = array( 'edit_post:20' );
$r_no_edit                = call( 'elementor-preview-check', array( 'post_id' => 20 ) );
check( 'no edit_post capability is refused', 'wpcmcp_forbidden' === code( $r_no_edit ) && 403 === err( $r_no_edit, 'status' ), $r_no_edit );
$GLOBALS['wps']['denied'] = array();

/* Also check without edit_pages ability capability. */
$GLOBALS['wps']['caps'] = array( 'read' );
check( 'without edit_pages is refused at ability permission check', 'ability_invalid_permissions' === code( call( 'elementor-preview-check', array( 'post_id' => 20 ) ) ) );
$GLOBALS['wps']['caps'] = null;

finish();
