<?php
/**
 * V130-T3: WPML String Translation (wpml-strings-search, wpml-string-translate).
 * Runs against local in-memory WordPress + WPML String Translation stubs.
 */
require __DIR__ . '/../lib/harness.php';

register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'label' => 'Pages' ) );
register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Posts' ) );

load_foundation();
foreach ( array( 'checkpoint-info', 'guardrails', 'rollback', 'wpml-strings' ) as $slug ) {
	need( "modules/$slug/module.php" );
	$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
	check( "module $slug loads", true === $r, $r );
}
WPCMCP_Module_Registry::boot();
WPCMCP_Module_Registry::register_abilities();

$manifest_file = dirname( __DIR__ ) . '/manifest/wpml-strings.txt';
$manifest_want = preg_split( '/\s+/', trim( file_get_contents( $manifest_file ) ), -1, PREG_SPLIT_NO_EMPTY );
$manifest_have = array_column( WPCMCP_WPML_Strings::abilities(), 'name' );
sort( $manifest_want );
sort( $manifest_have );
check( 'tests/manifest/wpml-strings.txt lists exactly wpml-strings abilities', $manifest_want === $manifest_have, $manifest_have );

/* Ensure elevated capabilities are NOT granted to the service role allowlist. */
check( 'manage_options is not in service cap allowlist', ! in_array( 'manage_options', WPCMCP_Module_Registry::SERVICE_CAP_ALLOWLIST, true ) );
check( 'wpml_manage_string_translation is not in service cap allowlist', ! in_array( 'wpml_manage_string_translation', WPCMCP_Module_Registry::SERVICE_CAP_ALLOWLIST, true ) );

/* 1. WPML inactive -> 409 wpcmcp_wpml_inactive. */
$r = call( 'wpml-strings-search', array() );
check( 'search fails when WPML is inactive', 'wpcmcp_wpml_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );
$r = call( 'wpml-string-translate', array( 'string_id' => 1, 'language' => 'ar', 'value' => 'مرحبا', 'dry_run' => true ) );
check( 'translate fails when WPML is inactive', 'wpcmcp_wpml_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );

/* 2. WPML active, String Translation inactive -> 409 wpcmcp_wpml_st_inactive. */
define( 'ICL_SITEPRESS_VERSION', '4.8.0' );
$r = call( 'wpml-strings-search', array() );
check( 'search fails when String Translation is inactive', 'wpcmcp_wpml_st_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );
$r = call( 'wpml-string-translate', array( 'string_id' => 1, 'language' => 'ar', 'value' => 'مرحبا', 'dry_run' => true ) );
check( 'translate fails when String Translation is inactive', 'wpcmcp_wpml_st_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );

/* 3. Unsupported version check. */
check( 'adapter rejects unsupported ST version 2.9.0', is_wp_error( WPCMCP_WPML_Strings_Adapter::check_version( '2.9.0' ) ) );
check( 'adapter rejects invalid ST version string', is_wp_error( WPCMCP_WPML_Strings_Adapter::check_version( 'dev-trunk' ) ) );
check( 'adapter accepts supported ST version 3.3.0', true === WPCMCP_WPML_Strings_Adapter::check_version( '3.3.0' ) );

define( 'WPML_ST_VERSION', '3.3.0' );
if ( ! defined( 'ICL_TM_COMPLETE' ) ) { define( 'ICL_TM_COMPLETE', 10 ); }

/* Local WPML String Translation stub store + read-only wpdb stub. */
$GLOBALS['t3_st'] = array(
	'strings'             => array(),
	'translations'        => array(),
	'next_tr_id'          => 500,
	'write_calls'         => 0,
	'delete_calls'        => 0,
	'ignore_write'        => false,
	'enable_delete_hook'  => true,
	'native_auth_allowed' => true,
);

function t3_st_add_string( $id, $domain, $context, $name, $language, $value ) {
	$GLOBALS['t3_st']['strings'][ (int) $id ] = array(
		'id'              => (int) $id,
		'language'        => (string) $language,
		'context'         => (string) $domain,
		'gettext_context' => (string) $context,
		'name'            => (string) $name,
		'value'           => (string) $value,
		'status'          => 0,
	);
}

function t3_st_set_translation_raw( $string_id, $language, $value, $status = 10 ) {
	$key = (int) $string_id . ':' . (string) $language;
	$id  = isset( $GLOBALS['t3_st']['translations'][ $key ] ) ? $GLOBALS['t3_st']['translations'][ $key ]['id'] : ++$GLOBALS['t3_st']['next_tr_id'];
	$GLOBALS['t3_st']['translations'][ $key ] = array(
		'id'        => $id,
		'string_id' => (int) $string_id,
		'language'  => (string) $language,
		'value'     => (string) $value,
		'status'    => (int) $status,
	);
	return $id;
}

/* Native WPML active languages stub. */
add_filter(
	'wpml_active_languages',
	static function () {
		return array(
			'en' => array( 'language_code' => 'en', 'native_name' => 'English' ),
			'ar' => array( 'language_code' => 'ar', 'native_name' => 'العربية' ),
			'fr' => array( 'language_code' => 'fr', 'native_name' => 'Français' ),
		);
	}
);
add_filter(
	'wpml_st_user_can_manage_string_translation',
	static function ( $allowed ) {
		return $allowed && ! empty( $GLOBALS['t3_st']['native_auth_allowed'] );
	}
);

/* Prepared read-only wpdb stub scoped to icl_strings and icl_string_translations. */
final class T3_WPML_ST_DB {
	public $prefix = 'wp_';
	public $last_sql = '';
	public $like_escaped = array();

	public function esc_like( $text ) {
		$escaped = addcslashes( (string) $text, '_%\\' );
		$this->like_escaped[] = $escaped;
		return $escaped;
	}

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return array( 'sql' => $query, 'args' => $args );
	}

	public function get_var( $prepared ) {
		$sql  = is_array( $prepared ) ? $prepared['sql'] : (string) $prepared;
		$args = is_array( $prepared ) ? $prepared['args'] : array();
		if ( false !== stripos( $sql, 'SHOW TABLES LIKE' ) ) {
			$table = isset( $args[0] ) ? (string) $args[0] : '';
			return in_array( $table, array( 'wp_icl_strings', 'wp_icl_string_translations' ), true ) ? $table : null;
		}
		return null;
	}

	public function get_row( $prepared, $output = OBJECT ) {
		$rows = $this->get_results( $prepared, $output );
		return $rows ? $rows[0] : null;
	}

	public function get_results( $prepared, $output = OBJECT ) {
		$sql  = is_array( $prepared ) ? $prepared['sql'] : (string) $prepared;
		$args = is_array( $prepared ) ? $prepared['args'] : array();
		$this->last_sql = $sql;

		/* Lookup single translation by string_id + language. */
		if ( false !== stripos( $sql, 'FROM wp_icl_string_translations' ) && false === stripos( $sql, 'FROM wp_icl_strings' ) ) {
			$sid  = isset( $args[0] ) ? (int) $args[0] : 0;
			$lang = isset( $args[1] ) ? (string) $args[1] : '';
			$key  = $sid . ':' . $lang;
			if ( ! isset( $GLOBALS['t3_st']['translations'][ $key ] ) ) {
				return array();
			}
			$row = $GLOBALS['t3_st']['translations'][ $key ];
			return array( ARRAY_A === $output ? $row : (object) $row );
		}

		/* Lookup single string by id. */
		if ( false !== stripos( $sql, 'FROM wp_icl_strings' ) && false !== stripos( $sql, 'WHERE id = %d' ) ) {
			$sid = isset( $args[0] ) ? (int) $args[0] : 0;
			if ( ! isset( $GLOBALS['t3_st']['strings'][ $sid ] ) ) {
				return array();
			}
			$row = $GLOBALS['t3_st']['strings'][ $sid ];
			return array( ARRAY_A === $output ? $row : (object) $row );
		}

		/* Search query on wp_icl_strings with optional LEFT JOIN wp_icl_string_translations. */
		$rows = array_values( $GLOBALS['t3_st']['strings'] );
		usort( $rows, static function ( $a, $b ) { return $a['id'] - $b['id']; } );

		$idx = 0;
		$join_lang = null;
		if ( false !== stripos( $sql, 'LEFT JOIN wp_icl_string_translations' ) ) {
			$join_lang = isset( $args[ $idx ] ) ? (string) $args[ $idx ] : null;
			$idx++;
		}
		if ( false !== stripos( $sql, 's.id > %d' ) ) {
			$after_id = (int) $args[ $idx++ ];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $after_id ) { return $r['id'] > $after_id; } ) );
		}
		if ( false !== stripos( $sql, 's.context = %s' ) ) {
			$domain = (string) $args[ $idx++ ];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $domain ) { return $r['context'] === $domain; } ) );
		}
		if ( false !== stripos( $sql, 's.gettext_context = %s' ) ) {
			$ctx = (string) $args[ $idx++ ];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $ctx ) { return $r['gettext_context'] === $ctx; } ) );
		}
		if ( false !== stripos( $sql, 's.name = %s' ) ) {
			$name = (string) $args[ $idx++ ];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $name ) { return $r['name'] === $name; } ) );
		}
		if ( false !== stripos( $sql, 's.language = %s' ) ) {
			$slang = (string) $args[ $idx++ ];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $slang ) { return $r['language'] === $slang; } ) );
		}
		if ( false !== stripos( $sql, 's.value LIKE %s' ) ) {
			$pattern = (string) $args[ $idx++ ];
			$regex   = self::like_to_regex( $pattern );
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $regex ) { return 1 === preg_match( $regex, $r['value'] ); } ) );
		}
		$limit = isset( $args[ $idx ] ) ? (int) $args[ $idx ] : 21;
		$rows  = array_slice( $rows, 0, $limit );

		$out = array();
		foreach ( $rows as $r ) {
			if ( null !== $join_lang ) {
				$key = $r['id'] . ':' . $join_lang;
				$tr  = isset( $GLOBALS['t3_st']['translations'][ $key ] ) ? $GLOBALS['t3_st']['translations'][ $key ] : null;
				$r['translation_id']     = $tr ? $tr['id'] : null;
				$r['translation_value']  = $tr ? $tr['value'] : null;
				$r['translation_status'] = $tr ? $tr['status'] : null;
			}
			$out[] = ARRAY_A === $output ? $r : (object) $r;
		}
		return $out;
	}

	private static function like_to_regex( $pattern ) {
		$regex = '';
		$len   = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $pattern[ $i ];
			if ( '\\' === $ch && $i + 1 < $len ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $ch ) {
				$regex .= '.*';
			} elseif ( '_' === $ch ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $ch, '/' );
			}
		}
		return '/\A' . $regex . '\z/siu';
	}
}

if ( ! defined( 'OBJECT' ) ) { define( 'OBJECT', 'OBJECT' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
$GLOBALS['wpdb'] = new T3_WPML_ST_DB();

/* Seed strings for search, filtering, LIKE escaping, and pagination tests. */
for ( $i = 1; $i <= 25; $i++ ) {
	t3_st_add_string( $i, 'theme-domain', $i <= 10 ? 'header' : 'footer', 'key_' . $i, 'en', 'Plain label ' . $i );
}
t3_st_add_string( 101, 'shop', 'cta', 'discount_100', 'en', 'Save 50% on item_1 now!' );
t3_st_add_string( 102, 'shop', 'cta', 'discount_other', 'en', 'Save 500 on itemX1 now!' );
t3_st_add_string( 103, 'shop', 'cta', 'french_source', 'fr', 'Bonjour %1$s' );
t3_st_set_translation_raw( 101, 'ar', 'وفر 50% الآن!', 10 );

/* 4. Missing native write API -> translate fails closed BEFORE writing. */
$r = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'جديد', 'dry_run' => true ) );
check( 'translate fails closed when native write API is missing', 'wpcmcp_wpml_st_write_unavailable' === code( $r ) && 409 === err( $r, 'status' ), $r );

/* Now provide native WPML String Translation write function at runtime. */
if ( ! function_exists( 'icl_add_string_translation' ) ) {
	function icl_add_string_translation( $string_id, $language, $value, $status = 10 ) {
		$GLOBALS['t3_st']['write_calls']++;
		if ( ! empty( $GLOBALS['t3_st']['ignore_write'] ) ) {
			return 0;
		}
		return t3_st_set_translation_raw( $string_id, $language, $value, $status );
	}
}

/* 5. Missing native delete API -> adding new translation fails closed BEFORE writing, while updating existing succeeds. */
$before_writes = $GLOBALS['t3_st']['write_calls'];
$r = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'fr', 'value' => 'Économisez 50%', 'dry_run' => true ) );
check( 'adding new translation fails closed when native delete API is missing', 'wpcmcp_wpml_st_rollback_unavailable' === code( $r ) && 409 === err( $r, 'status' ) && $before_writes === $GLOBALS['t3_st']['write_calls'], $r );

$r_upd_dry = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'وفر 50% اليوم!', 'dry_run' => true ) );
check( 'updating existing translation succeeds in dry_run without delete API', ! is_wp_error( $r_upd_dry ) && true === ( $r_upd_dry['dry_run'] ?? false ), $r_upd_dry );

/* Register native delete hook for rollback to absent state. */
$delete_cb = static function ( $string_id, $language ) {
	$GLOBALS['t3_st']['delete_calls']++;
	unset( $GLOBALS['t3_st']['translations'][ (int) $string_id . ':' . (string) $language ] );
};
add_action( 'wpml_st_delete_string_translation', $delete_cb, 10, 2 );

/* 6. Capability & native authorization checks. */
$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'search denied without manage_options', 'ability_invalid_permissions' === code( call( 'wpml-strings-search', array() ) ) );
check( 'translate denied without manage_options', 'ability_invalid_permissions' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'x', 'dry_run' => true ) ) ) );

$GLOBALS['wps']['denied'] = array( 'wpml_manage_string_translation' );
$r = call( 'wpml-strings-search', array() );
check( 'search denied without wpml_manage_string_translation', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$r = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'x', 'dry_run' => true ) );
check( 'translate denied without wpml_manage_string_translation', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$GLOBALS['wps']['denied'] = array();

$GLOBALS['t3_st']['native_auth_allowed'] = false;
$r = call( 'wpml-strings-search', array() );
check( 'search denied when native ST authorization fails', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$r = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'x', 'dry_run' => true ) );
check( 'translate denied when native ST authorization fails', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$GLOBALS['t3_st']['native_auth_allowed'] = true;

/* 7. Search: default pagination (20), cursor continuation, max 50, escaped LIKE, combined filters. */
$p1 = call( 'wpml-strings-search', array() );
check( 'default search returns 20 items in stable ID order with next_cursor', ! is_wp_error( $p1 ) && 20 === count( $p1['items'] ?? array() ) && 1 === $p1['items'][0]['string_id'] && 20 === $p1['items'][19]['string_id'] && true === ( $p1['has_more'] ?? false ) && is_string( $p1['next_cursor'] ?? null ), $p1 );

$p2 = call( 'wpml-strings-search', array( 'cursor' => $p1['next_cursor'] ) );
check( 'continuation cursor returns remaining 8 items with has_more false', ! is_wp_error( $p2 ) && 8 === count( $p2['items'] ?? array() ) && 21 === $p2['items'][0]['string_id'] && 103 === $p2['items'][7]['string_id'] && false === ( $p2['has_more'] ?? true ) && array_key_exists( 'next_cursor', $p2 ) && null === $p2['next_cursor'], $p2 );

check( 'per_page > 50 rejected', 'ability_invalid_input' === code( call( 'wpml-strings-search', array( 'per_page' => 51 ) ) ) );
check( 'invalid cursor rejected', 'wpcmcp_wpml_string_cursor_invalid' === code( call( 'wpml-strings-search', array( 'cursor' => 'not-a-cursor' ) ) ) );
check( 'unknown input property rejected (closed schema)', 'ability_invalid_input' === code( call( 'wpml-strings-search', array( 'extra' => 1 ) ) ) );

/* Escaped LIKE + combined filters + target_language projection. */
$like = call( 'wpml-strings-search', array( 'domain' => 'shop', 'context' => 'cta', 'source_language' => 'en', 'text' => '50% on item_1', 'target_language' => 'ar' ) );
check( 'escaped LIKE matches literal % and _ only, not wildcards', ! is_wp_error( $like ) && 1 === count( $like['items'] ?? array() ) && 101 === $like['items'][0]['string_id'], $like );
$item101 = $like['items'][0];
check( 'target_language projection includes value, status, value_hash, and state_hash', true === ( $item101['translation']['exists'] ?? false ) && 'وفر 50% الآن!' === ( $item101['translation']['value'] ?? '' ) && 10 === ( $item101['translation']['status'] ?? 0 ) && ! empty( $item101['translation']['value_hash'] ) && ! empty( $item101['state_hash'] ), $item101 );

/* 8. Translate validation: unknown string, unknown language, same language, unsafe markup, preserved whitespace/placeholders. */
check( 'unknown string_id returns 404', 'wpcmcp_wpml_string_not_found' === code( call( 'wpml-string-translate', array( 'string_id' => 9999, 'language' => 'ar', 'value' => 'x', 'dry_run' => true ) ) ) );
check( 'unknown language returns 400', 'wpcmcp_wpml_language_unknown' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'zz', 'value' => 'x', 'dry_run' => true ) ) ) );
check( 'target equal to source language returns 409', 'wpcmcp_wpml_same_language' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'en', 'value' => 'x', 'dry_run' => true ) ) ) );
check( 'unsafe HTML/script markup rejected', 'wpcmcp_wpml_string_value_invalid' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => '<script>alert(1)</script>', 'dry_run' => true ) ) ) );
check( 'HTML tag rejected', 'wpcmcp_wpml_string_value_invalid' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => '<b>bold</b>', 'dry_run' => true ) ) ) );
check( 'NUL byte rejected', 'wpcmcp_wpml_string_value_invalid' === code( call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => "bad\0text", 'dry_run' => true ) ) ) );

/* 9. Add new translation (absent -> present) with punctuation, whitespace, placeholders, confirm & stale hash checks. */
$fancy = "  Économisez 50% sur %1\$s & {{item}} (1 < 2)!  \n";
$dry_add = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'fr', 'value' => $fancy, 'dry_run' => true ) );
check( 'dry_run add returns state_hash and exists=false', ! is_wp_error( $dry_add ) && true === $dry_add['dry_run'] && false === $dry_add['applied'] && false === $dry_add['before']['exists'] && ! empty( $dry_add['state_hash'] ), $dry_add );
check( 'response redacts raw translation value in public before/after', ! array_key_exists( 'value', $dry_add['before'] ) && ! array_key_exists( 'value', $dry_add['after'] ), $dry_add );

$stale = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'fr', 'value' => $fancy, 'confirm' => true, 'expected_state_hash' => 'deadbeef' ) );
check( 'stale hash rejected with 409 wpcmcp_edit_conflict', 'wpcmcp_edit_conflict' === code( $stale ) && 409 === err( $stale, 'status' ), $stale );

$applied_add = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'fr', 'value' => $fancy, 'confirm' => true, 'expected_state_hash' => $dry_add['state_hash'] ) );
check( 'add translation applies and preserves exact whitespace/placeholders/punctuation', ! is_wp_error( $applied_add ) && true === $applied_add['applied'] && false === $applied_add['no_op'] && $applied_add['checkpoint_id'] > 0 && $fancy === ( $GLOBALS['t3_st']['translations']['101:fr']['value'] ?? '' ), $applied_add );
check( 'audit entry records hashed values and checkpoint_id', 'success' === last_audit( 'status' ) && 'wpml_string_translation' === last_audit( 'resource_type' ) && '101:fr' === last_audit( 'resource_id' ) && (int) $applied_add['checkpoint_id'] === (int) last_audit( 'checkpoint_id' ) && ! empty( last_audit( 'after_hash' ) ), last_audit( 'status' ) );

/* 10. Identical write -> successful no-op without calling native writer. */
$writes_before_noop = $GLOBALS['t3_st']['write_calls'];
$noop = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'fr', 'value' => $fancy, 'confirm' => true, 'expected_state_hash' => $applied_add['state_hash'] ) );
check( 'identical write is a successful no-op', ! is_wp_error( $noop ) && true === $noop['applied'] && true === $noop['no_op'] && $writes_before_noop === $GLOBALS['t3_st']['write_calls'], $noop );

/* 11. Update existing translation -> then manual checkpoint-restore back to prior value & status. */
$dry_upd = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'ترجمة محدثة', 'status' => 2, 'dry_run' => true ) );
$applied_upd = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'ترجمة محدثة', 'status' => 2, 'confirm' => true, 'expected_state_hash' => $dry_upd['state_hash'] ) );
check( 'update changes value and status', ! is_wp_error( $applied_upd ) && true === $applied_upd['applied'] && 'ترجمة محدثة' === $GLOBALS['t3_st']['translations']['101:ar']['value'] && 2 === $GLOBALS['t3_st']['translations']['101:ar']['status'], $applied_upd );

/* Manual rollback of update via checkpoint-restore. */
$rb_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_upd['checkpoint_id'], 'dry_run' => true ) );
check( 'checkpoint-restore dry_run succeeds with redacted public view', ! is_wp_error( $rb_dry ) && true === $rb_dry['dry_run'] && ! array_key_exists( 'value', $rb_dry['before'] ), $rb_dry );

/* Recheck capabilities on manual restore. */
$GLOBALS['wps']['denied'] = array( 'wpml_manage_string_translation' );
$rb_denied = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_upd['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_dry['state_hash'] ) );
check( 'checkpoint-restore rechecks wpml_manage_string_translation', 'wpcmcp_forbidden' === code( $rb_denied ) && 403 === err( $rb_denied, 'status' ), $rb_denied );
$GLOBALS['wps']['denied'] = array();

$rb_upd = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_upd['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_dry['state_hash'] ) );
check( 'checkpoint-restore restores prior value and status', ! is_wp_error( $rb_upd ) && true === $rb_upd['applied'] && 'وفر 50% الآن!' === $GLOBALS['t3_st']['translations']['101:ar']['value'] && 10 === $GLOBALS['t3_st']['translations']['101:ar']['status'], $rb_upd );

/* Manual rollback of add -> deletes added translation back to absent state. */
$rb_add_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_add['checkpoint_id'], 'dry_run' => true ) );
$rb_add = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_add['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_add_dry['state_hash'] ) );
check( 'checkpoint-restore of added translation deletes it back to absent', ! is_wp_error( $rb_add ) && true === $rb_add['applied'] && ! isset( $GLOBALS['t3_st']['translations']['101:fr'] ), $rb_add );

/* 12. Automatic rollback when verification fails (writer no-ops). */
$dry_fail = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'لن يكتب', 'dry_run' => true ) );
$GLOBALS['t3_st']['ignore_write'] = true;
$failed = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'لن يكتب', 'confirm' => true, 'expected_state_hash' => $dry_fail['state_hash'] ) );
$GLOBALS['t3_st']['ignore_write'] = false;
check( 'failed write reports rollback and preserves prior translation', 'wpcmcp_write_failed' === code( $failed ) && true === err( $failed, 'rolled_back' ) && 'وفر 50% الآن!' === $GLOBALS['t3_st']['translations']['101:ar']['value'], $failed );

/* 12b. A stored value that the tool would not accept from a client still comes back exactly on a manual restore. */
foreach ( array( 'markup' => '<b>غامق</b> <a href="/x">x</a>', 'empty' => '', 'long' => str_repeat( 'ab ', 2000 ) ) as $label => $stored ) {
	t3_st_set_translation_raw( 102, 'ar', $stored, 3 );
	$dry = call( 'wpml-string-translate', array( 'string_id' => 102, 'language' => 'ar', 'value' => 'نص', 'dry_run' => true ) );
	$upd = call( 'wpml-string-translate', array( 'string_id' => 102, 'language' => 'ar', 'value' => 'نص', 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd['checkpoint_id'], 'dry_run' => true ) );
	$rb  = call( 'checkpoint-restore', array( 'checkpoint_id' => $upd['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( "manual restore returns a stored $label value exactly", ! is_wp_error( $rb ) && $stored === $GLOBALS['t3_st']['translations']['102:ar']['value'] && 3 === $GLOBALS['t3_st']['translations']['102:ar']['status'], $rb );
}

/* A NULL value (a string sent to a translator) cannot be written back through the native API, so it is refused first. */
$GLOBALS['t3_st']['translations']['102:ar']['value'] = null;
$writes = $GLOBALS['t3_st']['write_calls'];
$r = call( 'wpml-string-translate', array( 'string_id' => 102, 'language' => 'ar', 'value' => 'نص', 'dry_run' => true ) );
check( 'a translation row without a value is refused before writing', 'wpcmcp_wpml_st_rollback_unavailable' === code( $r ) && $writes === $GLOBALS['t3_st']['write_calls'], $r );

/* The schema counts characters, so the callback must too: Arabic takes two bytes per letter. Called directly, as the schema stub counts bytes. */
$r = WPCMCP_WPML_Strings::translate_string( array( 'string_id' => 101, 'language' => 'ar', 'value' => str_repeat( 'ع', 4096 ), 'dry_run' => true ) );
check( 'a value of 4096 Arabic letters is accepted', ! is_wp_error( $r ), $r );
$r = WPCMCP_WPML_Strings::translate_string( array( 'string_id' => 101, 'language' => 'ar', 'value' => str_repeat( 'ع', 4097 ), 'dry_run' => true ) );
check( 'the callback refuses 4097 letters', 'wpcmcp_wpml_string_value_invalid' === code( $r ), $r );
$r = WPCMCP_WPML_Strings::search_strings( array( 'text' => str_repeat( 'ع', 200 ) ) );
check( 'a filter of 200 Arabic letters is accepted', ! is_wp_error( $r ), $r );
$r = WPCMCP_WPML_Strings::search_strings( array( 'text' => str_repeat( 'ع', 201 ) ) );
check( 'the callback refuses a filter of 201 letters', 'wpcmcp_wpml_string_input_invalid' === code( $r ), $r );

/* 13. Guardrails: strings are site-wide; front_page/post/post_type rules block both apply and manual restore; malformed resource ID fails closed. */
check( 'malformed resource ID fails closed in guardrail_resource_targets', null === WPCMCP_Guardrail_Targets::resource( 'wpml_string_translation', 'bad-id' ) );
wps_post( 55, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Front' ) );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', 55 );
$saved_rules = WPCMCP_Guardrails::save( array( array( 'type' => 'front_page', 'value' => null, 'note' => 'Lock front page' ) ), 'allow' );
check( 'front_page guardrail saved', true === $saved_rules, $saved_rules );

$blocked_apply = call( 'wpml-string-translate', array( 'string_id' => 101, 'language' => 'ar', 'value' => 'محجوب', 'dry_run' => true ) );
check( 'front_page guardrail blocks wpml-string-translate (site-wide)', 'wpcmcp_guardrail_blocked' === code( $blocked_apply ), $blocked_apply );

$blocked_rb = call( 'checkpoint-restore', array( 'checkpoint_id' => $applied_upd['checkpoint_id'], 'dry_run' => true ) );
check( 'front_page guardrail blocks checkpoint-restore of wpml_string_translation', 'wpcmcp_guardrail_blocked' === code( $blocked_rb ), $blocked_rb );

WPCMCP_Guardrails::save( array(), 'allow' );

finish();
