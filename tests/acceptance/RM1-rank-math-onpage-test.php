<?php
/** RM1: Rank Math and Yoast on-page fields through seo-content-* and seo-*-meta. Each SEO plugin runs in its own process. */
if ( ! isset( $argv[1] ) ) {
	$failed = 0;
	foreach ( array( 'rank_math', 'yoast' ) as $set ) { passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $set, $code ); $failed += 0 === $code ? 0 : 1; }
	exit( $failed ? 1 : 0 );
}
$set = $argv[1];
define( 'yoast' === $set ? 'WPSEO_VERSION' : 'RANK_MATH_VERSION', '1.0.285' );
require dirname( __DIR__ ) . '/lib/rank-math-env.php';
need( 'includes/class-wpcmcp-seo-abilities.php' );
need( 'includes/class-wpcmcp-page-support.php' );
need( 'includes/class-wpcmcp-rank-math-onpage.php' );
need( 'modules/content-read/class-wpcmcp-content-read.php' );
load_module( 'rollback' );
load_module( 'seo-content' );
WPCMCP_SEO_Content::boot(); // The registry boots once per process.
if ( 'yoast' === $set ) { class WPSEO_Options { public static function get( $k, $d = null ) { return true; } } }

register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
function fixture() {
	wps_reset(); $GLOBALS['dupes'] = array();
	register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
	register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
	wps_post( 1, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	wps_post( 3, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	wps_post( 20, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
	wps_post( 21, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ) );
	$GLOBALS['wps']['taxonomies']['post'] = array( 'category' );
	$GLOBALS['wps']['terms'][1]['category'] = array( (object) array( 'term_id' => 5, 'name' => 'A', 'slug' => 'a' ) );
	$GLOBALS['wps']['options']['rank-math-options-titles'] = array( 'pt_post_primary_taxonomy' => 'category' );
	$GLOBALS['wps']['options']['rank_math_modules'] = array( 'rich-snippet' );
}
function hash_of( $id ) { return rm_arr( call( 'seo-content-get', array( 'post_id' => $id ) ) )['state_hash'] ?? ''; }
function upd( $id, $fields, $hash = null ) { return call( 'seo-content-update', array( 'post_id' => $id ) + $fields + array( 'confirm' => true, 'expected_state_hash' => null === $hash ? hash_of( $id ) : $hash ) ); }
function m( $key, $id = 1 ) { return metadata_exists( 'post', $id, $key ) ? $GLOBALS['wps']['meta'][ $id ][ $key ] : null; }
function restore_cp( $checkpoint ) {
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $checkpoint, 'dry_run' => true ) );
	if ( is_wp_error( $dry ) ) { return $dry; }
	return call( 'checkpoint-restore', array( 'checkpoint_id' => $checkpoint, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
fixture();

if ( 'yoast' === $set ) {
	$r = upd( 1, array( 'robots' => array( 'noindex', 'nofollow', 'noarchive', 'nosnippet' ) ) );
	check( 'yoast: robots are written', ! is_wp_error( $r ), $r );
	check( 'yoast: native storage', '1' === m( '_yoast_wpseo_meta-robots-noindex' ) && '1' === m( '_yoast_wpseo_meta-robots-nofollow' ) && 'noarchive,nosnippet' === m( '_yoast_wpseo_meta-robots-adv' ), $GLOBALS['wps']['meta'] );
	check( 'yoast: robots read back', array( 'noindex', 'nofollow', 'noarchive', 'nosnippet' ) === ( $r['overrides']['robots'] ?? null ), $r );
	foreach ( array( 'focus_keyword' => array( 'x' ), 'breadcrumb_title' => 'x', 'advanced_robots' => array( 'max-snippet' => 5 ), 'pillar_content' => true ) as $field => $value ) {
		$r = upd( 1, array( $field => $value ) );
		check( "yoast: $field is refused as unsupported", 'wpcmcp_seo_field_unsupported' === code( $r ), $r );
	}
	$GLOBALS['wps']['denied'] = array( 'wpseo_edit_advanced_metadata', 'wpseo_manage_options' );
	check( 'yoast: robots need the advanced capability', 'wpcmcp_seo_field_forbidden' === code( upd( 1, array( 'robots' => array( 'index' ) ) ) ) );
	finish();
}

/* Absent overrides: the legacy hash and output are unchanged. */
$get = rm_arr( call( 'seo-content-get', array( 'post_id' => 1 ) ) );
$legacy = WPCMCP_Guard::state_hash( array( 'seo_plugin' => 'rank_math', 'title' => null, 'description' => null, 'canonical' => null ) );
check( 'no override: the hash is the legacy one and nothing extra is listed', $legacy === ( $get['state_hash'] ?? '' ) && ! isset( $get['overrides'] ), $get );

$r = upd( 1, array(
	'focus_keyword' => array( 'alpha', 'beta' ), 'robots' => array( 'noindex', 'nofollow' ), 'advanced_robots' => array( 'max-snippet' => -1, 'max-image-preview' => 'large' ),
	'breadcrumb_title' => 'Crumb', 'pillar_content' => true, 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => 5 ),
	'open_graph' => array( 'title' => 'OG', 'image_id' => 20 ), 'twitter' => array( 'use_facebook' => false, 'title' => 'TW' ),
	'schema' => array( 'type' => 'Article', 'headline' => 'Head', 'description' => 'Desc' ),
) );
check( 'all new fields are written', ! is_wp_error( $r ) && true === $r['applied'], $r );
check( 'focus keywords are comma separated', 'alpha,beta' === m( 'rank_math_focus_keyword' ) );
check( 'robots are stored as a list', array( 'noindex', 'nofollow' ) === m( 'rank_math_robots' ) );
check( 'advanced robots use native keys', array( 'max-snippet' => '-1', 'max-image-preview' => 'large' ) === m( 'rank_math_advanced_robots' ), m( 'rank_math_advanced_robots' ) );
check( 'breadcrumb, pillar and primary term', 'Crumb' === m( 'rank_math_breadcrumb_title' ) && 'on' === m( 'rank_math_pillar_content' ) && '5' === m( 'rank_math_primary_category' ) );
check( 'social image keeps id and derived url', '20' === m( 'rank_math_facebook_image_id' ) && wp_get_attachment_url( 20 ) === m( 'rank_math_facebook_image' ) );
check( 'twitter override', 'off' === m( 'rank_math_twitter_use_facebook' ) && 'TW' === m( 'rank_math_twitter_title' ) );
$schema = m( 'rank_math_schema_Article' );
check( 'one owned schema entry', is_array( $schema ) && 'Article' === ( $schema['@type'] ?? '' ) && 'Head' === ( $schema['headline'] ?? '' ) && '1' === ( $schema['metadata']['wpcmcp'] ?? '' ), $schema );
check( 'the overrides are reported', 'Crumb' === ( $r['overrides']['breadcrumb_title'] ?? '' ) && 'Article' === ( $r['overrides']['schema']['type'] ?? '' ) && $legacy !== $r['state_hash'], $r );
check( 'the returned hash matches a fresh read', hash_of( 1 ) === $r['state_hash'] );
$checkpoint = (int) $r['checkpoint_id'];

check( 'a stale hash is refused', 'wpcmcp_edit_conflict' === code( upd( 1, array( 'breadcrumb_title' => 'z' ), $legacy ) ) );
$dry = call( 'seo-content-update', array( 'post_id' => 1, 'breadcrumb_title' => 'z', 'dry_run' => true ) );
check( 'dry run returns the public hash and writes nothing', ! is_wp_error( $dry ) && hash_of( 1 ) === $dry['state_hash'] && 'Crumb' === m( 'rank_math_breadcrumb_title' ), $dry );

$r = upd( 1, array( 'schema' => array( 'type' => 'Service', 'name' => 'Svc' ) ) );
check( 'changing the schema type replaces the owned entry', ! is_wp_error( $r ) && null === m( 'rank_math_schema_Article' ) && 'Svc' === ( m( 'rank_math_schema_Service' )['name'] ?? '' ), $r );
update_post_meta( 1, 'rank_math_schema_WebPage', array( '@type' => 'WebPage', 'metadata' => array( 'title' => 'editor' ) ) );
check( 'an editor-made schema is never overwritten', 'wpcmcp_seo_schema_conflict' === code( upd( 1, array( 'schema' => array( 'type' => 'WebPage', 'name' => 'n' ) ) ) ) );
check( 'it is still there', 'editor' === m( 'rank_math_schema_WebPage' )['metadata']['title'] );

$r = upd( 1, array( 'robots' => array(), 'breadcrumb_title' => '', 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => 0 ), 'open_graph' => array( 'image_id' => 0 ), 'pillar_content' => false, 'focus_keyword' => array() ) );
check( 'explicit clears remove the override', ! is_wp_error( $r ) && null === m( 'rank_math_robots' ) && null === m( 'rank_math_breadcrumb_title' ) && null === m( 'rank_math_primary_category' ) && null === m( 'rank_math_facebook_image' ) && null === m( 'rank_math_pillar_content' ) && null === m( 'rank_math_focus_keyword' ) && 'OG' === m( 'rank_math_facebook_title' ), $r );

$before = $GLOBALS['wps']['meta'];
foreach ( array(
	array( 'robots' => array( 'index', 'noindex' ) ), array( 'robots' => array( 'bogus' ) ), array( 'advanced_robots' => array( 'max-snippet' => -5 ) ), array( 'advanced_robots' => array( 'x' => 1 ) ),
	array( 'focus_keyword' => array( 'a,b' ) ), array( 'primary_term' => array( 'taxonomy' => 'category', 'term_id' => 99 ) ), array( 'primary_term' => array( 'taxonomy' => 'post_tag', 'term_id' => 5 ) ),
	array( 'open_graph' => array( 'image_id' => 21 ) ), array( 'open_graph' => array( 'image_id' => 999 ) ), array( 'schema' => array( 'type' => 'Recipe' ) ), array( 'schema' => array( 'type' => 'Article', 'jsonld' => '{}' ) ),
) as $bad ) {
	$r = upd( 1, $bad );
	check( 'invalid input is refused: ' . json_encode( $bad ), is_wp_error( $r ), $r );
}
check( 'refused input writes nothing', $before === $GLOBALS['wps']['meta'] );

/* Capabilities: every applicable one, for mixed patches too. */
foreach ( array( 'rank_math_onpage_general' => array( 'focus_keyword' => array( 'q' ) ), 'rank_math_onpage_advanced' => array( 'breadcrumb_title' => 'q' ), 'rank_math_onpage_social' => array( 'open_graph' => array( 'title' => 'q' ) ), 'rank_math_onpage_snippet' => array( 'schema' => array( 'type' => 'none' ) ) ) as $cap => $patch ) {
	$GLOBALS['wps']['denied'] = array( $cap );
	$other = 'rank_math_onpage_general' === $cap ? array( 'breadcrumb_title' => 'ok' ) : array( 'title' => 'ok' );
	$r = upd( 1, $patch + $other );
	check( "$cap is needed, also in a mixed patch", 'wpcmcp_seo_field_forbidden' === code( $r ) && $before === $GLOBALS['wps']['meta'], $r );
}
$GLOBALS['wps']['denied'] = array( 'rank_math_onpage_social' );
$seen = rm_arr( call( 'seo-content-get', array( 'post_id' => 1 ) ) );
$full = $seen['state_hash'];
check( 'unauthorized fields are omitted from reads', ! isset( $seen['overrides']['open_graph'] ) && isset( $seen['overrides']['schema'] ), $seen );
$GLOBALS['wps']['denied'] = array();
check( 'the version token does not depend on read permissions', $full === hash_of( 1 ) );
$GLOBALS['wps']['options']['rank_math_modules'] = array();
check( 'schema needs the rich-snippet module', 'wpcmcp_seo_module_inactive' === code( upd( 1, array( 'schema' => array( 'type' => 'none' ) ) ) ) );
$GLOBALS['wps']['options']['rank_math_modules'] = array( 'rich-snippet' );

$GLOBALS['dupes'][1]['rank_math_facebook_title'] = array( 'second' );
check( 'duplicate rows are refused', 'wpcmcp_seo_ambiguous_meta' === code( upd( 1, array( 'open_graph' => array( 'title' => 'n' ) ), str_repeat( 'a', 64 ) ) ) );
$GLOBALS['dupes'] = array();
$editor = array( '@type' => 'WebPage', 'metadata' => array( 'title' => 'second' ) );
$GLOBALS['dupes'][1]['rank_math_schema_WebPage'] = array( $editor );
$r = upd( 1, array( 'twitter' => array( 'card_type' => 'summary' ) ) );
check( 'two editor-made schemas of one type do not block other writes', ! is_wp_error( $r ), $r );
check( 'the small Twitter card uses the value of the Rank Math editor', 'summary_card' === m( 'rank_math_twitter_card_type' ) && 'summary' === ( rm_arr( $r )['overrides']['twitter']['card_type'] ?? '' ), $r );
$GLOBALS['dupes'][1]['rank_math_schema_WebPage'] = array( array( 'metadata' => array( 'wpcmcp' => '1' ) ) + $editor );
check( 'a duplicate row that this plugin owns is refused', 'wpcmcp_seo_ambiguous_meta' === code( upd( 1, array( 'title' => 'n' ), str_repeat( 'a', 64 ) ) ) );
$GLOBALS['dupes'] = array();
update_post_meta( 1, '_edit_lock', time() . ':9' );
check( 'a locked post is refused', 'wpcmcp_content_locked' === code( upd( 1, array( 'title' => 'x' ) ) ) );
delete_post_meta( 1, '_edit_lock' );

/* Manual restore: exact prior values or absence, with capability, provider and lock checks. */
fixture();
update_post_meta( 1, 'rank_math_breadcrumb_title', 'Old crumb' );
$r = upd( 1, array( 'breadcrumb_title' => 'New crumb', 'robots' => array( 'noindex' ), 'title' => 'T' ) );
$checkpoint = (int) rm_arr( $r )['checkpoint_id'];
$GLOBALS['wps']['denied'] = array( 'rank_math_onpage_advanced' );
$x = restore_cp( $checkpoint );
check( 'restore rechecks field capabilities', is_wp_error( $x ) && 'New crumb' === m( 'rank_math_breadcrumb_title' ), $x );
$GLOBALS['wps']['denied'] = array();
update_post_meta( 1, '_edit_lock', time() . ':9' );
check( 'restore rechecks the lock', is_wp_error( restore_cp( $checkpoint ) ) && 'New crumb' === m( 'rank_math_breadcrumb_title' ) );
delete_post_meta( 1, '_edit_lock' );
$x = restore_cp( $checkpoint );
check( 'restore returns prior values and absence', ! is_wp_error( $x ) && 'Old crumb' === m( 'rank_math_breadcrumb_title' ) && null === m( 'rank_math_robots' ) && null === m( 'rank_math_title' ), $x );
check( 'restore output hides raw values', false === strpos( json_encode( $x['before']['overrides'] ?? null ), 'New crumb' ), $x );
$old = WPCMCP_State_Checkpoint::create( 'content_seo', '1', 'seo-content-update', array( 'seo_plugin' => 'rank_math', 'title' => 'Legacy', 'description' => null, 'canonical' => null ) );
$x = restore_cp( $old );
check( 'a legacy checkpoint preserves new fields', ! is_wp_error( $x ) && 'Legacy' === m( 'rank_math_title' ) && 'Old crumb' === m( 'rank_math_breadcrumb_title' ), $x );
$other = WPCMCP_State_Checkpoint::create( 'content_seo', '1', 'seo-content-update', array( 'seo_plugin' => 'yoast', 'title' => 'Y', 'description' => null, 'canonical' => null ) );
check( 'a checkpoint of the other provider is refused', is_wp_error( restore_cp( $other ) ) && 'Legacy' === m( 'rank_math_title' ) );
$wrong = WPCMCP_State_Checkpoint::create( 'content_seo', '1', 'seo-content-update', array( 'seo_plugin' => 'rank_math', 'title' => 'W', 'description' => null, 'canonical' => null ) );
check( 'a wrong resource is refused', is_wp_error( call( 'checkpoint-restore', array( 'checkpoint_id' => $wrong, 'resource_type' => 'content_seo', 'resource_id' => '3', 'dry_run' => true ) ) ) );

/* A half write is compensated; a compensation that fails too is reported as such. */
fixture();
update_post_meta( 1, 'rank_math_title', 'Before' );
$GLOBALS['drop']['rank_math_breadcrumb_title'] = 1;
$r = upd( 1, array( 'title' => 'After', 'breadcrumb_title' => 'Lost' ) );
check( 'a half write is rolled back', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && 'Before' === m( 'rank_math_title' ) && null === m( 'rank_math_breadcrumb_title' ), $r );
// The new title is stored; the second field is lost and so is the write that would put the title back.
$GLOBALS['drop']      = array( 'rank_math_breadcrumb_title' => 1 );
$GLOBALS['drop_after'] = array( 'rank_math_title' => 1 );
$r = upd( 1, array( 'title' => 'After', 'breadcrumb_title' => 'Lost' ) );
check( 'a failed rollback is reported honestly', 'wpcmcp_write_failed' === code( $r ) && false === err( $r, 'rolled_back' ) && 'failed' === last_audit( 'status' ), $r );
$GLOBALS['drop'] = $GLOBALS['drop_after'] = array();

/* Page tools: same fields, page_seo checkpoint, legacy contract. */
fixture();
$s = WPCMCP_SEO_Abilities::get_meta( array( 'page_id' => 3 ) );
$r = WPCMCP_SEO_Abilities::update_meta( array( 'page_id' => 3, 'title' => 'P', 'robots' => array( 'noindex' ), 'confirm' => true, 'expected_modified_gmt' => $s['modified_gmt'], 'expected_seo_hash' => $s['seo_hash'] ) );
check( 'page tool writes new fields', ! is_wp_error( $r ) && array( 'title', 'robots' ) === $r['updated_fields'] && array( 'noindex' ) === m( 'rank_math_robots', 3 ), $r );
check( 'it makes a page_seo checkpoint', is_array( WPCMCP_State_Checkpoint::load( (int) $r['checkpoint_id'], 'page_seo', '3' ) ) );
check( 'the page hash includes the new override', WPCMCP_SEO_Abilities::get_meta( array( 'page_id' => 3 ) )['seo_hash'] === $r['seo_hash'] );
$x = restore_cp( (int) $r['checkpoint_id'] );
check( 'a page_seo checkpoint restores', ! is_wp_error( $x ) && null === m( 'rank_math_title', 3 ) && null === m( 'rank_math_robots', 3 ), $x );

/* FAQPage and Product builders. */
$faq     = array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => 'Is it <b>open</b>?', 'answer' => "Yes,\nevery day." ), array( 'question' => 'Cost?', 'answer' => 'Free.' ) ) );
$product = array( 'type' => 'Product', 'name' => 'Lamp', 'description' => 'A lamp.', 'sku' => 'L-1', 'brand' => 'Acme', 'price' => '19.90', 'currency' => 'USD', 'availability' => 'InStock', 'image_id' => 20 );

fixture();
$r    = upd( 1, array( 'schema' => $faq ) );
$node = m( 'rank_math_schema_FAQPage' );
check( 'faq: written through seo-content-update', ! is_wp_error( $r ) && true === $r['applied'], $r );
check( 'faq: native mainEntity shape', is_array( $node ) && 'FAQPage' === $node['@type'] && '1' === $node['metadata']['wpcmcp'] && array( '@type' => 'Question', 'name' => 'Is it open?', 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'Yes, every day.' ) ) === $node['mainEntity'][0] && 2 === count( $node['mainEntity'] ), $node );
check( 'faq: read back as input', array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => 'Is it open?', 'answer' => 'Yes, every day.' ), array( 'question' => 'Cost?', 'answer' => 'Free.' ) ) ) === ( $r['overrides']['schema'] ?? null ), $r );
$faq_checkpoint = (int) $r['checkpoint_id'];

$r    = upd( 1, array( 'schema' => $product ) );
$node = m( 'rank_math_schema_Product' );
check( 'product: replaces the owned FAQ entry', ! is_wp_error( $r ) && null === m( 'rank_math_schema_FAQPage' ), $r );
check( 'product: brand and offer', is_array( $node ) && 'Lamp' === $node['name'] && 'A lamp.' === $node['description'] && 'L-1' === $node['sku'] && array( '@type' => 'Brand', 'name' => 'Acme' ) === $node['brand'] && array( '@type' => 'Offer', 'price' => '19.90', 'priceCurrency' => 'USD', 'availability' => 'https://schema.org/InStock' ) === $node['offers'], $node );
// Rank Math's front end drops an image that is a plain string, so it must be an ImageObject.
check( 'product: image is an ImageObject with the attachment URL', array( '@type' => 'ImageObject', 'url' => wp_get_attachment_url( 20 ) ) === ( $node['image'] ?? null ), $node );
check( 'product: read back as input', $product == ( $r['overrides']['schema'] ?? null ), $r );
$x = restore_cp( (int) $r['checkpoint_id'] );
check( 'restore brings back the prior owned FAQ row', ! is_wp_error( $x ) && null === m( 'rank_math_schema_Product' ) && 'FAQPage' === ( m( 'rank_math_schema_FAQPage' )['@type'] ?? '' ), $x );
check( 'a stale FAQ hash is refused', 'wpcmcp_edit_conflict' === code( upd( 1, array( 'schema' => array( 'type' => 'none' ) ), $legacy ) ) );
$x = restore_cp( $faq_checkpoint );
check( 'the first checkpoint removes the entry', ! is_wp_error( $x ) && null === m( 'rank_math_schema_FAQPage' ), $x );
upd( 1, array( 'schema' => $product ) );
$r = upd( 1, array( 'schema' => array( 'type' => 'none' ) ) );
check( 'none removes the owned product', ! is_wp_error( $r ) && null === m( 'rank_math_schema_Product' ), $r );

$max = array( 'type' => 'FAQPage', 'questions' => array_fill( 0, 20, array( 'question' => str_repeat( 'q', 250 ), 'answer' => str_repeat( 'a', 1500 ) ) ) );
check( 'faq: the limits themselves are accepted', ! is_wp_error( upd( 1, array( 'schema' => $max ) ) ) );
foreach ( array( '0', '5', '1234.5' ) as $price ) {
	check( "product: price $price is accepted", ! is_wp_error( upd( 1, array( 'schema' => array( 'price' => $price ) + $product ) ) ) );
}
foreach ( array( 'OutOfStock', 'PreOrder', 'BackOrder', 'Discontinued' ) as $value ) {
	check( "product: availability $value", ! is_wp_error( upd( 1, array( 'schema' => array( 'availability' => $value ) + $product ) ) ) );
}

$pair   = array( 'question' => 'q', 'answer' => 'a' );
$bad    = array(
	array( 'type' => 'FAQPage' ), array( 'type' => 'FAQPage', 'questions' => array() ), array( 'type' => 'FAQPage', 'questions' => array_fill( 0, 21, $pair ) ),
	array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => 'q' ) ) ), array( 'type' => 'FAQPage', 'questions' => array( $pair + array( 'url' => 'x' ) ) ),
	array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => ' ', 'answer' => 'a' ) ) ), array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => 'q', 'answer' => '<i></i>' ) ) ),
	array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => str_repeat( 'q', 251 ), 'answer' => 'a' ) ) ), array( 'type' => 'FAQPage', 'questions' => array( array( 'question' => 'q', 'answer' => str_repeat( 'a', 1501 ) ) ) ),
	array( 'type' => 'FAQPage', 'questions' => array( $pair ), 'name' => 'n' ), array( 'type' => 'Article', 'questions' => array( $pair ) ),
	array( 'price' => '-1' ) + $product, array( 'price' => '1.999' ) + $product, array( 'price' => '1,5' ) + $product, array( 'price' => '' ) + $product, array( 'price' => str_repeat( '9', 13 ) ) + $product, array( 'price' => 5 ) + $product,
	array( 'currency' => 'usd' ) + $product, array( 'currency' => 'ZZZ' ) + $product, array( 'availability' => 'Soon' ) + $product,
	array( 'image_id' => 0 ) + $product, array( 'image_id' => 21 ) + $product, array( 'image_id' => 999 ) + $product,
	array( 'name' => str_repeat( 'n', 201 ) ) + $product, array( 'sku' => str_repeat( 's', 101 ) ) + $product, array( 'brand' => str_repeat( 'b', 201 ) ) + $product, array( 'sku' => '' ) + $product,
	$product + array( 'headline' => 'h' ),
);
foreach ( array_keys( $product ) as $required ) {
	if ( 'type' !== $required ) { $bad[] = array_diff_key( $product, array( $required => 1 ) ); }
}
fixture();
foreach ( $bad as $i => $schema ) {
	$r = upd( 1, array( 'schema' => $schema ) );
	check( "schema input $i is refused", is_wp_error( $r ), $schema );
}
check( 'refused schema input writes nothing', empty( $GLOBALS['wps']['meta'][1] ) );
$GLOBALS['wps']['denied'] = array( 'read_post:20' );
check( 'an unreadable product image is refused', 'wpcmcp_seo_invalid_image' === code( upd( 1, array( 'schema' => $product ) ) ) );
$GLOBALS['wps']['denied'] = array( 'rank_math_onpage_snippet' );
check( 'the builders need the snippet capability', 'wpcmcp_seo_field_forbidden' === code( upd( 1, array( 'schema' => $faq ) ) ) );
$GLOBALS['wps']['denied'] = array();
$GLOBALS['wps']['options']['rank_math_modules'] = array();
check( 'the builders need rich-snippet', 'wpcmcp_seo_module_inactive' === code( upd( 1, array( 'schema' => $product ) ) ) );

/* Editor-made entries and native duplicates. */
fixture();
$rows = array( array( '@type' => 'FAQPage', 'metadata' => array( 'title' => 'first' ) ) );
$GLOBALS['wps']['meta'][1]['rank_math_schema_FAQPage'] = $rows[0];
$GLOBALS['dupes'][1]['rank_math_schema_FAQPage']       = array( array( '@type' => 'FAQPage', 'metadata' => array( 'title' => 'second' ) ) );
check( 'editor FAQ rows are not overwritten', 'wpcmcp_seo_schema_conflict' === code( upd( 1, array( 'schema' => $faq ) ) ) );
$r = upd( 1, array( 'schema' => $product ) );
check( 'another owned type is written beside duplicate editor rows', ! is_wp_error( $r ), $r );
$x = restore_cp( (int) rm_arr( $r )['checkpoint_id'] );
check( 'restore keeps the editor rows', ! is_wp_error( $x ) && $rows[0] === m( 'rank_math_schema_FAQPage' ) && null === m( 'rank_math_schema_Product' ), $x );
fixture();
$GLOBALS['wps']['posts'][1]->post_content = '<!-- wp:rank-math/faq-block {"questions":[]} --><div></div><!-- /wp:rank-math/faq-block -->';
check( 'a Rank Math FAQ block on the page is not doubled', 'wpcmcp_seo_schema_conflict' === code( upd( 1, array( 'schema' => $faq ) ) ) );
check( 'the block does not block a Product', ! is_wp_error( upd( 1, array( 'schema' => $product ) ) ) );
foreach ( array( 'WooCommerceProduct', 'EDDProduct' ) as $type ) {
	fixture();
	update_post_meta( 1, "rank_math_schema_$type", array( '@type' => $type ) );
	check( "a saved $type entry is not doubled by a Product", 'wpcmcp_seo_schema_conflict' === code( upd( 1, array( 'schema' => $product ) ) ) );
}

/* A half write of nested data rolls back to the prior owned row. */
fixture();
upd( 1, array( 'schema' => $faq ) );
$prior = m( 'rank_math_schema_FAQPage' );
$GLOBALS['drop']['rank_math_schema_Product'] = 1;
$r = upd( 1, array( 'schema' => $product ) );
check( 'a failed product write restores the FAQ row', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && $prior === m( 'rank_math_schema_FAQPage' ) && null === m( 'rank_math_schema_Product' ), $r );
$GLOBALS['drop'] = array();

/* The page tool takes the same builders. */
foreach ( array( 'FAQPage' => $faq, 'Product' => $product ) as $type => $schema ) {
	fixture();
	$s = WPCMCP_SEO_Abilities::get_meta( array( 'page_id' => 3 ) );
	$r = WPCMCP_SEO_Abilities::update_meta( array( 'page_id' => 3, 'schema' => $schema, 'confirm' => true, 'expected_modified_gmt' => $s['modified_gmt'], 'expected_seo_hash' => $s['seo_hash'] ) );
	check( "page tool writes $type", ! is_wp_error( $r ) && array( 'schema' ) === $r['updated_fields'] && $type === ( m( "rank_math_schema_$type", 3 )['@type'] ?? '' ) && $type === ( $r['overrides']['schema']['type'] ?? '' ), $r );
	$x = restore_cp( (int) rm_arr( $r )['checkpoint_id'] );
	check( "page checkpoint removes $type", ! is_wp_error( $x ) && null === m( "rank_math_schema_$type", 3 ), $x );
}
finish();
