<?php
/**
 * GR1: guardrail rules refuse writes on every path. Loads the whole plugin.
 * Run with an argument to run one of the constant scenarios (the script starts them itself).
 */
require __DIR__ . '/../lib/harness.php';

$scenario = isset( $argv[1] ) ? $argv[1] : '';
if ( 'constant-valid' === $scenario ) {
	define( 'WPCMCP_GUARDRAILS', '[{"id":"wpconfig-front","type":"front_page","value":null,"note":"ثابت \"q\" \\\\"}]' );
} elseif ( 'constant-corrupt' === $scenario ) {
	define( 'WPCMCP_GUARDRAILS', '[{"type":"no-such-type"' );
}

/* Functions the whole plugin needs that the stubs do not have. */
if ( ! function_exists( 'get_bloginfo' ) ) { function get_bloginfo( $k = '' ) { return '6.9'; } }
function register_setting() {}
function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return (string) $value; } function wp_encode_emoji( $s ) { return (string) $s; }
function url_to_postid( $url ) { return isset( $GLOBALS['t_urls'][ (string) parse_url( $url, PHP_URL_PATH ) ] ) ? $GLOBALS['t_urls'][ (string) parse_url( $url, PHP_URL_PATH ) ] : 0; }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => isset( $GLOBALS['t_roles'] ) ? $GLOBALS['t_roles'] : array( 'administrator' ) ); }

need( 'wp-control-mcp.php' );
need( 'modules/guardrails/module.php' );
do_action( 'init' );
do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

$G = 'WPCMCP_Guardrails';
$permission = static function () { return true; };
$GLOBALS['t_ran'] = array();
function t_third_party( $name, $meta = array() ) {
	return wp_register_ability( $name, array(
		'label' => 'T', 'description' => 'T', 'category' => 'x', 'meta' => $meta,
		'input_schema' => array( 'type' => 'object' ), 'output_schema' => array( 'type' => 'object' ),
		'permission_callback' => static function () { return true; },
		'execute_callback' => static function ( $input = null ) use ( $name ) { $GLOBALS['t_ran'][] = $name; return array( 'ok' => true ); },
	) );
}
t_third_party( 'acme/do-thing' );
t_third_party( 'acme/claims-readonly', array( 'annotations' => array( 'readonly' => true ) ) );
t_third_party( 'core/get-things' );
t_third_party( 'core/things-query' );
t_third_party( 'elementor/manage-site-parts' );
t_third_party( 'woocommerce/orders-query' );
check( 'no registration was refused', array() === $GLOBALS['wps']['wrong'], $GLOBALS['wps']['wrong'] );

function t_run( $name, $input = array() ) {
	$full = false === strpos( $name, '/' ) ? WPT_PREFIX . $name : $name;
	return wp_has_ability( $full ) ? wp_get_ability( $full )->execute( $input ) : new WP_Error( 'test_ability_missing', $full );
}
function t_rule( $type, $value = null, $id = 'r1', $note = 'do not touch' ) { return array( 'id' => $id, 'type' => $type, 'value' => $value, 'note' => $note ); }
function t_rules( array $rules, $managed = 'allow' ) { update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'rules' => $rules, 'managed_code' => $managed ) ); }

/* A small site: 10 front page, 11 its Arabic translation, 12 another page, 20 a template, 30 a revision of 10. */
function t_site() {
	wps_reset();
	$GLOBALS['t_roles'] = array( 'administrator' );
	register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
	register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
	register_post_type( 'elementor_library', array( 'show_ui' => true ) );
	wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'الرئيسية "q" \\' ) );
	wps_post( 11, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	wps_post( 12, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	wps_post( 20, array( 'post_type' => 'elementor_library', 'post_status' => 'publish' ) );
	wps_post( 30, array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 10 ) );
	wps_post( 40, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', 10 );
	$GLOBALS['t_urls'] = array( '/about/' => 12, '/home/' => 10 );
}
add_filter( 'wpml_element_type', static function ( $t ) { return 'post_' . $t; } );
add_filter( 'wpml_element_trid', static function ( $v, $id ) { $map = array( 10 => 5, 11 => 5, 12 => 6 ); return isset( $map[ $id ] ) ? $map[ $id ] : null; }, 10, 3 );

$refused = static function ( $label, $r, $code = 'wpcmcp_guardrail_blocked' ) {
	check( $label, $code === code( $r ), is_wp_error( $r ) ? $r : 'success' );
};
$allowed = static function ( $label, $r ) {
	check( $label, 0 !== strpos( code( $r ), 'wpcmcp_guardrail' ) && 'test_ability_missing' !== code( $r ), $r );
};

/* ---- Constant scenarios. ---- */
if ( 'constant-valid' === $scenario ) {
	t_site();
	$r = $G::rules();
	check( 'constant rule is listed and locked', is_array( $r ) && 1 === count( $r ) && true === $r[0]['locked'] && 'wpconfig-front' === $r[0]['id'], $r );
	$refused( 'constant rule refuses', t_run( 'wordpress-trash-page', array( 'page_id' => 10, 'confirm' => true, 'expected_modified_gmt' => 'x' ) ) );
	$s = $G::save( array(), 'allow' );
	check( 'save without the locked rule succeeds', true === $s, $s );
	$r = $G::rules();
	check( 'a locked rule stays after save() without it', 1 === count( $r ) && 'wpconfig-front' === $r[0]['id'] && true === $r[0]['locked'], $r );
	$s = $G::save( $r, 'allow' );
	check( 'saving the listed rules back works and keeps one copy', true === $s && 1 === count( $G::rules() ), $s );
	$s = $G::save( array( t_rule( 'post', 12, 'wpconfig-front' ) ), 'allow' );
	check( 'a submitted rule cannot replace a locked one', 'front_page' === $G::rules()[0]['type'], $G::rules() );
	finish();
}
if ( 'constant-corrupt' === $scenario ) {
	t_site();
	$refused( 'corrupt constant refuses a write', t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) ), 'wpcmcp_guardrails_corrupt' );
	$refused( 'corrupt constant refuses a third party write', t_run( 'acme/do-thing', array() ), 'wpcmcp_guardrails_corrupt' );
	$r = t_run( 'guardrail-list' );
	check( 'reads work with a corrupt constant', ! is_wp_error( $r ) && true === $r['corrupt'], $r );
	$refused( 'corrupt constant: core read passes', new WP_Error( code( t_run( 'core/get-things' ) ) ), '' );
	check( 'corrupt constant: managed code is blocked', true === $G::managed_code_blocked() );
	finish();
}

/* ---- Completeness: every non-read ability has a target entry or is on the blocked list. ---- */
t_site();
$targets = $G::targets();
$blocked = $G::blocked_tools();
$walked  = 0;
foreach ( wp_get_abilities() as $name => $ability ) {
	if ( 0 !== strpos( $name, WPT_PREFIX ) ) { continue; }
	$meta = $ability->get_meta();
	$mode = isset( $meta['wpcmcp']['mode'] ) ? $meta['wpcmcp']['mode'] : ( ! empty( $meta['annotations']['readonly'] ) ? 'read' : 'write' );
	if ( 'read' === $mode || 'meta' === $mode ) { continue; }
	$walked++;
	check( "a target entry or blocked list: $name", isset( $targets[ $name ] ) || in_array( $name, $blocked, true ) );
}
check( 'the walk saw the write abilities', $walked >= 47, $walked );
foreach ( glob( WPT_PLUGIN . '/modules/external-bridge/profiles/*.php' ) as $file ) {
	foreach ( include $file as $name => $profile ) {
		if ( 'read' !== $profile['mode'] ) { check( "bridged write has a target entry: $name", isset( $targets[ $name ] ) ); }
	}
}
check( 'there is no ability that changes a rule', array( WPT_PREFIX . 'guardrail-list' ) === array_values( array_filter( array_keys( wp_get_abilities() ), static function ( $n ) { return false !== strpos( $n, 'guardrail' ); } ) ) );
$defs = array_keys( WPCMCP_Module_Registry::definitions() );
check( 'guardrail-list is a read with edit_pages', isset( WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'guardrail-list' ] ) && 'read' === WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'guardrail-list' ]['mode'] && 'edit_pages' === WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'guardrail-list' ]['capability'] );

/* ---- No rules: no change. ---- */
t_site();
$allowed( 'no rules: third party write runs', t_run( 'acme/do-thing', array() ) );
$allowed( 'no rules: front page dry run', t_run( 'content-set-status', array( 'post_id' => 40, 'status' => 'draft', 'dry_run' => true ) ) );
$r = t_run( 'code-run-php', array( 'code' => 'return 1;', 'dry_run' => true ) );
$allowed( 'no rules: code tools are not refused by guardrails', $r );
check( 'no rules: nothing audited as denied by guardrails', ! array_filter( audits(), static function ( $a ) { return 0 === strpos( $a['error'], 'wpcmcp_guardrail' ); } ) );

/* ---- Front page rule on every path. ---- */
t_site();
t_rules( array( t_rule( 'front_page' ) ) );
$cp = WPCMCP_State_Checkpoint::create( 'page', '10', 'x', array( 'status' => 'publish' ) );
$front = array(
	'wordpress-update-page'   => array( 'page_id' => 10, 'title' => 'x', 'expected_modified_gmt' => '2026-01-01 00:00:00', 'confirm_live' => true ),
	'content-update'          => array( 'post_id' => 10, 'title' => 'x', 'dry_run' => true ),
	'elementor-update-widget' => array( 'page_id' => 10, 'widget_id' => 'abc', 'settings_patch' => array( 'title' => 'x' ), 'expected_modified_gmt' => '2026-01-01 00:00:00', 'confirm_live' => true ),
	'content-set-status'      => array( 'post_id' => 10, 'status' => 'draft', 'confirm' => true, 'expected_state_hash' => 'x' ),
	'seo-update-meta'         => array( 'page_id' => 10, 'title' => 'x', 'confirm' => true, 'expected_modified_gmt' => 'x', 'expected_seo_hash' => str_repeat( 'a', 64 ) ),
	'wordpress-trash-page'    => array( 'page_id' => 10, 'confirm' => true, 'expected_modified_gmt' => 'x' ),
	'checkpoint-restore'      => array( 'checkpoint_id' => $cp, 'dry_run' => true ),
	'revision-restore'        => array( 'post_id' => 10, 'revision_id' => 30, 'dry_run' => true ),
);
foreach ( $front as $name => $input ) {
	$r = t_run( $name, $input );
	$refused( "front page: $name refused", $r );
	check( "front page: $name carries rule_id, note and 403", 'r1' === err( $r, 'rule_id' ) && 'do not touch' === err( $r, 'note' ) && 403 === err( $r, 'status' ), $r );
	check( "front page: $name audited as denied with the rule ID", 'denied' === last_audit( 'status' ) && 'r1' === last_audit( 'resource_id' ) && WPT_PREFIX . $name === last_audit( 'ability_name' ), end( $GLOBALS['wps']['posts'] )->post_content );
}
check( 'the front page is untouched', 'publish' === get_post( 10 )->post_status && 'الرئيسية "q" \\' === get_post( 10 )->post_title );
$refused( 'a revision as target resolves to its parent', t_run( 'content-update', array( 'post_id' => 30, 'title' => 'x', 'dry_run' => true ) ) );

/* A bridged write: through the meta-tools and by direct execution. */
update_option( 'wpcmcp_external_profiles', array( 'elementor' ) );
$args = array( 'operations' => array( array( 'action' => 'update', 'post_id' => 10, 'conditions' => array() ) ) );
$r = t_run( 'tools-execute', array( 'calls' => array( array( 'name' => 'elementor/manage-site-parts', 'arguments' => $args, 'confirm' => true ) ) ) );
check( 'front page: bridged write returns the guardrail code', ! is_wp_error( $r ) && 'wpcmcp_guardrail_blocked' === $r['results'][0]['error']['code'], $r );
$refused( 'front page: the bridged ability is refused when executed directly', t_run( 'elementor/manage-site-parts', $args ) );
check( 'the bridged callback never ran', ! in_array( 'elementor/manage-site-parts', $GLOBALS['t_ran'], true ) );

/* A batch in tools-execute. */
$r = t_run( 'tools-execute', array( 'calls' => array(
	array( 'name' => WPT_PREFIX . 'content-update', 'arguments' => array( 'post_id' => 10, 'title' => 'x', 'dry_run' => true ) ),
) ) );
check( 'batch: the blocked call returns the guardrail code', ! is_wp_error( $r ) && 'error' === $r['results'][0]['status'] && 'wpcmcp_guardrail_blocked' === $r['results'][0]['error']['code'], $r );

/* Dry run of a blocked write, on both layers. */
$read = 0;
$spec = array(
	'ability' => 'content-update', 'operation' => 'update', 'resource_type' => 'content', 'resource_id' => '10',
	'input' => array( 'dry_run' => true ),
	'read' => static function () use ( &$read ) { $read++; return array( 'a' => 1 ); },
);
$r = WPCMCP_Guard::run_write( $spec );
$refused( 'layer 2 refuses a dry run', $r );
check( 'layer 2 refuses before the first read', 0 === $read );
check( 'layer 2 refusal is audited', 'denied' === last_audit( 'status' ) && 'r1' === last_audit( 'resource_id' ) );
foreach ( array( 'content_seo', 'page', 'media', 'elementor', 'wpml-translation' ) as $type ) {
	$spec['resource_type'] = $type;
	$refused( "layer 2 covers resource type $type", WPCMCP_Guard::run_write( $spec ) );
}
$spec['resource_id'] = '12';
check( 'layer 2 lets another page through', ! is_wp_error( WPCMCP_Guard::run_write( $spec ) ) );

/* Redirects from the front page URL. */
$refused( 'redirect from / is refused', t_run( 'redirect-create', array( 'url' => '/', 'target_url' => '/about/', 'dry_run' => true ) ) );
$refused( 'redirect from the front page permalink is refused', t_run( 'redirect-create', array( 'url' => '/home/', 'target_url' => '/about/', 'dry_run' => true ) ) );
$allowed( 'redirect from another URL passes the guardrail', t_run( 'redirect-create', array( 'url' => '/about/', 'target_url' => '/x/', 'dry_run' => true ) ) );
$refused( 'a regex source cannot be resolved', t_run( 'redirect-create', array( 'url' => '^/.*', 'target_url' => '/x/', 'flag_regex' => true, 'dry_run' => true ) ), 'wpcmcp_guardrail_unresolved' );
$refused( 'redirect delete without the Redirection API is unresolved', t_run( 'redirect-delete', array( 'id' => 3, 'dry_run' => true ) ), 'wpcmcp_guardrail_unresolved' );

/* The front page changes in the settings: the rule follows. */
update_option( 'page_on_front', 12 );
$refused( 'the new front page is protected', t_run( 'content-update', array( 'post_id' => 12, 'title' => 'x', 'dry_run' => true ) ) );
$allowed( 'the old front page is free', t_run( 'content-update', array( 'post_id' => 10, 'title' => 'x', 'dry_run' => true ) ) );

/* WPML translations. */
t_site();
t_rules( array( t_rule( 'post', 10 ) ) );
$refused( 'a write to the translation of a protected page is refused', t_run( 'wordpress-trash-page', array( 'page_id' => 11, 'confirm' => true, 'expected_modified_gmt' => 'x' ) ) );
$refused( 'creating a translation of a protected page is refused', t_run( 'wpml-translation-create', array( 'original_post_id' => 11, 'language_code' => 'fr', 'dry_run' => true ) ) );
$refused( 'linking onto a protected page is refused', t_run( 'wpml-translation-link', array( 'original_post_id' => 40, 'translation_post_id' => 10, 'language_code' => 'fr', 'dry_run' => true ) ) );
$r = t_run( 'wordpress-update-page', array( 'page_id' => 12, 'title' => 'New', 'expected_modified_gmt' => '2026-01-01 00:00:00', 'confirm_live' => true ) );
check( 'another page works', ! is_wp_error( $r ) && 'New' === get_post( 12 )->post_title, $r );
$allowed( 'duplicating a protected page does not change it', t_run( 'page-duplicate', array( 'source_id' => 10, 'dry_run' => true ) ) );

/* post_type rule on page: create is refused. */
t_site();
t_rules( array( t_rule( 'post_type', 'page' ) ) );
$refused( 'wordpress-create-page refused', t_run( 'wordpress-create-page', array( 'title' => 'x' ) ) );
$refused( 'content-create of a page refused', t_run( 'content-create', array( 'post_type' => 'page', 'title' => 'x', 'dry_run' => true ) ) );
$refused( 'page-duplicate creates a page: refused', t_run( 'page-duplicate', array( 'source_id' => 10, 'dry_run' => true ) ) );
$allowed( 'a post is not a page', t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) ) );
$spec = array( 'ability' => 'content-create', 'resource_type' => 'content-create', 'resource_id' => 'page:abc', 'input' => array( 'dry_run' => true ), 'read' => static function () { return array(); } );
$refused( 'layer 2 reads the type of a create', WPCMCP_Guard::run_write( $spec ) );

/* Area rules. */
$areas = array(
	'menus'     => array( 'menu-create', array( 'name' => 'x', 'dry_run' => true ) ),
	'redirects' => array( 'redirect-create', array( 'url' => '/zz/', 'target_url' => '/x/', 'dry_run' => true ) ),
	'plugins'   => array( 'plugin-deactivate', array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'confirm' => true ) ),
	'templates' => array( 'elementor-update-widget', array( 'page_id' => 20, 'widget_id' => 'abc', 'settings_patch' => array( 'title' => 'x' ), 'expected_modified_gmt' => '2026-01-01 00:00:00', 'confirm_live' => true ) ),
);
foreach ( $areas as $area => $call ) {
	t_site();
	t_rules( array( t_rule( 'area', $area ) ) );
	$refused( "area $area refuses {$call[0]}", t_run( $call[0], $call[1] ) );
	$allowed( "area $area leaves a post alone", t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) ) );
}
t_site();
t_rules( array( t_rule( 'area', 'kit' ) ) );
update_option( 'elementor_active_kit', 20 );
$refused( 'area kit refuses the active kit', t_run( 'elementor-clear-cache', array( 'page_id' => 20 ) ) );
t_site();
t_rules( array( t_rule( 'area', 'templates' ) ) );
$refused( 'area templates refuses elementor/manage-site-parts', t_run( 'elementor/manage-site-parts', array( 'operations' => array() ) ) );

/* ability rule. */
t_site();
t_rules( array( t_rule( 'ability', 'acme/do-thing' ) ) );
$refused( 'ability rule refuses a third party ability', t_run( 'acme/do-thing', array() ) );
$allowed( 'ability rule alone needs no targets', t_run( 'acme/claims-readonly', array() ) );
$allowed( 'ability rule leaves others', t_run( 'content-update', array( 'post_id' => 10, 'title' => 'x', 'dry_run' => true ) ) );
t_rules( array( t_rule( 'ability', 'grenada-wp-control/content-update' ) ) );
$refused( 'ability rule refuses our ability', t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) ) );

/* External write without an entry, readonly claims, core reads. */
t_site();
$allowed( 'no rule: an unknown external write works', t_run( 'acme/do-thing', array() ) );
t_rules( array( t_rule( 'front_page' ) ) );
$GLOBALS['t_ran'] = array();
$refused( 'a rule exists: an external write without an entry is unresolved', t_run( 'acme/do-thing', array() ), 'wpcmcp_guardrail_unresolved' );
$refused( 'a readonly claim of another plugin is not trusted', t_run( 'acme/claims-readonly', array() ), 'wpcmcp_guardrail_unresolved' );
check( 'neither callback ran', array() === $GLOBALS['t_ran'], $GLOBALS['t_ran'] );
foreach ( array( 'core/get-things', 'core/things-query', 'woocommerce/orders-query' ) as $name ) { $allowed( "read passes: $name", t_run( $name, array() ) ); }

/* A resolver that throws, or returns rubbish. */
$boom = static function ( $map ) { $map[ WPT_PREFIX . 'content-update' ] = static function () { throw new RuntimeException( 'secret detail' ); }; return $map; };
add_filter( 'wpcmcp_guardrail_targets', $boom );
$r = t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) );
$refused( 'a resolver that throws is refused', $r, 'wpcmcp_guardrail_unresolved' );
check( 'no exception text in the refusal', is_wp_error( $r ) && false === strpos( $r->get_error_message() . json_encode( $r->get_error_data() ), 'secret' ) );
remove_filter( 'wpcmcp_guardrail_targets', $boom );
$junk = static function ( $map ) { $map['acme/do-thing'] = static function () { return array( 'posts' => 'all' ); }; return $map; };
add_filter( 'wpcmcp_guardrail_targets', $junk );
$refused( 'a resolver that returns rubbish is refused', t_run( 'acme/do-thing', array() ), 'wpcmcp_guardrail_unresolved' );
remove_filter( 'wpcmcp_guardrail_targets', $junk );
$mine = static function ( $map ) { $map['acme/do-thing'] = static function () { return array( 'posts' => array( 40 ) ); }; return $map; };
add_filter( 'wpcmcp_guardrail_targets', $mine );
$allowed( 'a later module can add its own entry', t_run( 'acme/do-thing', array() ) );
remove_filter( 'wpcmcp_guardrail_targets', $mine );

/* Custom ability_class: the permission callback is wrapped too. */
$args = apply_filters( 'wp_register_ability_args', array(
	'ability_class' => 'Acme_Ability', 'label' => 'T', 'description' => 'T',
	'input_schema' => array( 'type' => 'object' ),
	'permission_callback' => static function () { return true; },
	'execute_callback' => static function () { return array(); },
), 'acme/custom' );
$p = call_user_func( $args['permission_callback'], array() );
$refused( 'custom ability_class: permission_callback refuses', $p, 'wpcmcp_guardrail_unresolved' );
$args = apply_filters( 'wp_register_ability_args', array( 'ability_class' => 'Acme_Ability', 'permission_callback' => static function () { return false; } ), 'acme/custom2' );
check( 'custom ability_class: a refused permission stays false', false === call_user_func( $args['permission_callback'], array() ) );

/* Corrupt option. */
foreach ( array(
	'a string' => 'garbage',
	'bad managed_code' => array( 'version' => 1, 'rules' => array(), 'managed_code' => 'maybe' ),
	'bad rule' => array( 'version' => 1, 'rules' => array( array( 'id' => 'a', 'type' => 'post', 'value' => 'ten', 'note' => '' ) ), 'managed_code' => 'allow' ),
	'no version' => array( 'rules' => array(), 'managed_code' => 'allow' ),
	'stored false' => false,
) as $label => $bad ) {
	t_site();
	update_option( 'wpcmcp_guardrails', $bad );
	$refused( "corrupt option ($label) refuses a write", t_run( 'content-update', array( 'post_id' => 40, 'title' => 'x', 'dry_run' => true ) ), 'wpcmcp_guardrails_corrupt' );
	$refused( "corrupt option ($label) refuses a third party write", t_run( 'acme/do-thing', array() ), 'wpcmcp_guardrails_corrupt' );
	$r = t_run( 'guardrail-list' );
	check( "corrupt option ($label): reads work", ! is_wp_error( $r ) && true === $r['corrupt'], $r );
}
t_site();
update_option( 'wpcmcp_guardrails', 'garbage' );
check( 'save() by an administrator repairs a corrupt option', true === $G::save( array(), 'allow' ) );
$allowed( 'writes work after the repair', t_run( 'acme/do-thing', array() ) );

/* save(). */
t_site();
$s = $G::save( array( array( 'type' => 'post', 'value' => '10', 'note' => 'ملاحظة "q" \\' ), array( 'type' => 'area', 'value' => 'menus', 'id' => 'menus' ) ), 'block' );
check( 'save() stores valid rules', true === $s, $s );
$r = $G::rules();
check( 'rules() returns them with ids, unlocked', 2 === count( $r ) && '' !== $r[0]['id'] && 10 === $r[0]['value'] && false === $r[0]['locked'] && 'ملاحظة "q" \\' === $r[0]['note'], $r );
check( 'save() audits', 'success' === last_audit( 'status' ) && 'guardrails' === last_audit( 'resource_type' ) );
$stored = get_option( 'wpcmcp_guardrails' );
foreach ( array(
	'unknown type' => array( array( 'type' => 'x', 'value' => 1 ) ),
	'bad area' => array( array( 'type' => 'area', 'value' => 'everything' ) ),
	'bad post' => array( array( 'type' => 'post', 'value' => -1 ) ),
	'bad type name' => array( array( 'type' => 'post_type', 'value' => 'Bad Type' ) ),
	'bad ability' => array( array( 'type' => 'ability', 'value' => 'Bad Name' ) ),
	'unknown key' => array( array( 'type' => 'front_page', 'bypass' => true ) ),
	'duplicate id' => array( t_rule( 'front_page', null, 'a' ), t_rule( 'front_page', null, 'a' ) ),
	'not a list' => array( 'x' ),
) as $label => $bad ) {
	check( "save() refuses $label", is_wp_error( $G::save( $bad, 'allow' ) ) && $stored === get_option( 'wpcmcp_guardrails' ) );
}
check( 'save() refuses a bad managed_code', is_wp_error( $G::save( array(), 'sometimes' ) ) && $stored === get_option( 'wpcmcp_guardrails' ) );
$GLOBALS['wps']['denied'] = array( 'manage_options' );
$s = $G::save( array(), 'allow' );
check( 'save() without manage_options is refused, nothing stored', is_wp_error( $s ) && $stored === get_option( 'wpcmcp_guardrails' ), $s );

/* Tools that could go around the rules. */
$danger = array(
	'code-run-php'    => array( 'code' => 'return 1;', 'dry_run' => true ),
	'code-run-sql'    => array( 'sql' => 'SELECT 1', 'dry_run' => true ),
	'code-run-wpcli'  => array( 'arguments' => array( 'plugin', 'list' ), 'dry_run' => true ),
	'backup-restore'  => array( 'backup_id' => 'x', 'parts' => array( 'config' ), 'confirm' => true, 'confirm_text' => 'x' ),
	'plugin-activate' => array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'confirm' => true ),
	'plugin-create-managed' => array( 'slug' => 'grenada-managed-x', 'name' => 'x', 'confirm' => true ),
	'plugin-update-managed-file' => array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'content' => '<?php', 'expected_sha256' => str_repeat( 'a', 64 ), 'confirm' => true ),
	'code-query-sql'  => array( 'sql' => 'UPDATE wp_posts SET post_title = 1', 'confirm' => true ),
);
t_site();
t_rules( array( t_rule( 'ability', 'acme/do-thing' ) ) ); // Any rule.
foreach ( $danger as $name => $input ) {
	$r = t_run( $name, $input );
	$refused( "any rule: $name is refused", $r );
	check( "any rule: $name refusal audited", 'denied' === last_audit( 'status' ) && 'r1' === last_audit( 'resource_id' ), last_audit( 'error' ) );
}
foreach ( array( 'SELECT post_title FROM wp_posts WHERE post_title = \'update\'', 'SHOW TABLES', 'describe wp_posts', 'EXPLAIN SELECT 1' ) as $sql ) {
	$allowed( "a reading query passes: $sql", t_run( 'code-query-sql', array( 'sql' => $sql, 'confirm' => true ) ) );
}
foreach ( array( 'SELECT 1; DELETE FROM wp_posts', 'WITH a AS (SELECT 1) DELETE FROM wp_posts', 'SELECT * FROM wp_posts INTO OUTFILE \'x\'', 'EXPLAIN ANALYZE DELETE FROM wp_posts', '/*!50000 DELETE FROM wp_posts */' ) as $sql ) {
	$refused( "a writing query is refused: $sql", t_run( 'code-query-sql', array( 'sql' => $sql, 'confirm' => true ) ) );
}

/* Review: the Elementor document state of ED1, on both layers. */
t_site();
t_rules( array( t_rule( 'front_page' ) ) );
$doc_cp   = WPCMCP_State_Checkpoint::create( 'elementor_document', '10', 'elementor-edit', array( 'id' => 10 ) );
$other_cp = WPCMCP_State_Checkpoint::create( 'elementor_document', '12', 'elementor-edit', array( 'id' => 12 ) );
$refused( 'restore of an elementor_document checkpoint of the front page is refused', t_run( 'checkpoint-restore', array( 'checkpoint_id' => $doc_cp, 'dry_run' => true ) ) );
$allowed( 'restore of an elementor_document checkpoint of another page passes', t_run( 'checkpoint-restore', array( 'checkpoint_id' => $other_cp, 'dry_run' => true ) ) );
$spec = array( 'ability' => 'elementor-edit', 'resource_type' => 'elementor_document', 'resource_id' => '10', 'input' => array( 'dry_run' => true ), 'read' => static function () { return array( 'a' => 1 ); } );
$refused( 'layer 2 covers resource type elementor_document', WPCMCP_Guard::run_write( $spec ) );

/* Review: a new template is a change of the templates area too. */
t_site();
t_rules( array( t_rule( 'area', 'templates' ) ) );
$refused( 'area templates refuses creating a template', t_run( 'content-create', array( 'post_type' => 'elementor_library', 'title' => 'x', 'dry_run' => true ) ) );
$refused( 'area templates refuses duplicating a template', t_run( 'page-duplicate', array( 'source_id' => 20, 'dry_run' => true ) ) );
$allowed( 'area templates allows creating a post', t_run( 'content-create', array( 'post_type' => 'post', 'title' => 'x', 'dry_run' => true ) ) );

/* Review: /ar/ is the translated front page, and url_to_postid() does not know it. */
t_site();
$languages = static function () { return array( 'en' => array( 'language_code' => 'en', 'url' => home_url( '/' ) ), 'ar' => array( 'language_code' => 'ar', 'url' => home_url( '/ar/' ) ) ); };
$localize  = static function ( $url, $code = '' ) { return 'ar' === $code ? str_replace( home_url( '/' ), home_url( '/ar/' ), $url ) : $url; };
add_filter( 'wpml_active_languages', $languages );
add_filter( 'wpml_permalink', $localize, 10, 2 );
foreach ( array( 'front_page' => t_rule( 'front_page' ), 'post' => t_rule( 'post', 11 ) ) as $label => $rule ) {
	t_rules( array( $rule ) );
	foreach ( array( '/ar/', '/ar', '/AR/', home_url( '/ar/' ), '/' ) as $url ) {
		$refused( "$label rule: redirect from the language home $url is refused", t_run( 'redirect-create', array( 'url' => $url, 'target_url' => '/x/', 'dry_run' => true ) ) );
	}
	$allowed( "$label rule: redirect from another Arabic URL passes", t_run( 'redirect-create', array( 'url' => '/ar/old/', 'target_url' => '/x/', 'dry_run' => true ) ) );
}
remove_filter( 'wpml_active_languages', $languages );
remove_filter( 'wpml_permalink', $localize, 10 );

/* managed_code = block. */
t_site();
t_rules( array(), 'block' );
check( 'managed_code_blocked() is true', true === $G::managed_code_blocked() );
$GLOBALS['t_roles'] = array( 'grenada_mcp_service' );
foreach ( array( 'plugin-create-managed', 'plugin-update-managed-file', 'plugin-activate' ) as $name ) {
	$r = t_run( $name, $danger[ $name ] );
	$refused( "block: $name refused for the service role", $r );
	check( "block: $name audited", 'denied' === last_audit( 'status' ) && 'managed_code' === last_audit( 'resource_id' ) );
}
$allowed( 'block: deactivate still works for the service role', t_run( 'plugin-deactivate', array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'confirm' => false ) ) );
$allowed( 'block without rules: an external write works', t_run( 'acme/do-thing', array() ) );
$GLOBALS['t_roles'] = array( 'administrator' );
$allowed( 'block: activate works for an administrator', t_run( 'plugin-activate', array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'confirm' => false ) ) );
t_rules( array(), 'allow' );
$GLOBALS['t_roles'] = array( 'grenada_mcp_service' );
$allowed( 'allow: the service role works as today', t_run( 'plugin-activate', array( 'plugin_file' => 'grenada-managed-x/grenada-managed-x.php', 'confirm' => false ) ) );
check( 'managed_code_blocked() is false', false === $G::managed_code_blocked() );

/* A permission failure reveals no rule. */
t_site();
t_rules( array( t_rule( 'front_page' ) ) );
$GLOBALS['wps']['denied'] = array( 'edit_pages' );
$r = t_run( 'wordpress-update-page', $front['wordpress-update-page'] );
check( 'a permission failure stays ability_invalid_permissions', 'ability_invalid_permissions' === code( $r ) && null === err( $r, 'rule_id' ), $r );
check( 'and the rule is not audited for it', array() === audits() );

/* guardrail-list and the filter for site-context. */
t_site();
t_rules( array( t_rule( 'post', 10 ) ), 'block' );
$r = t_run( 'guardrail-list' );
check( 'guardrail-list returns rules, locked and managed_code', ! is_wp_error( $r ) && 'r1' === $r['rules'][0]['id'] && false === $r['rules'][0]['locked'] && 'block' === $r['managed_code'] && false === $r['corrupt'], $r );
$limits = is_wp_error( $r ) ? '' : implode( ' ', $r['limits'] );
foreach ( array( 'wp-admin', '/wp/v2', 'WP-CLI', 'database' ) as $word ) { check( "guardrail-list states the limit: $word", false !== strpos( $limits, $word ) ); }
$active = apply_filters( 'wpcmcp_active_guardrails', array() );
check( 'wpcmcp_active_guardrails is filled', 2 === count( $active ) && 'post' === $active[0]['type'], $active );

/* The constant, in its own processes. */
foreach ( array( 'constant-valid', 'constant-corrupt' ) as $mode ) {
	$out = array(); $status = 1;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $mode . ' 2>&1', $out, $status );
	check( "scenario $mode passes", 0 === $status, $out );
}
finish();
