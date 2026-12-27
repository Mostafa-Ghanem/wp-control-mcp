<?php
/**
 * Acceptance checks for Z02: release 1.1.0 metadata, docs, manifests and full Phase 9 uninstall cleanup.
 */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role ) {
		unset( $GLOBALS['wps_roles'][ $role ] );
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		return array( 'basedir' => $GLOBALS['z02_uploads'] );
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $transient ) {
		$GLOBALS['z02_deleted_transients'][] = $transient;
		unset(
			$GLOBALS['wps']['options'][ '_transient_' . $transient ],
			$GLOBALS['wps']['options'][ '_transient_timeout_' . $transient ]
		);
		return true;
	}
}
if ( ! function_exists( 'delete_metadata' ) ) {
	function delete_metadata( $meta_type, $object_id, $meta_key, $meta_value = '', $delete_all = false ) {
		$GLOBALS['z02_deleted_metadata'][] = array(
			'meta_type'  => $meta_type,
			'object_id'  => $object_id,
			'meta_key'   => $meta_key,
			'meta_value' => $meta_value,
			'delete_all' => $delete_all,
		);
		if ( $delete_all && 'post' === $meta_type ) {
			foreach ( array_keys( $GLOBALS['wps']['meta'] ) as $pid ) {
				unset( $GLOBALS['wps']['meta'][ $pid ][ $meta_key ] );
			}
		}
		if ( $delete_all && 'user' === $meta_type ) {
			foreach ( array_keys( $GLOBALS['z02_user_meta'] ) as $uid ) {
				unset( $GLOBALS['z02_user_meta'][ $uid ][ $meta_key ] );
			}
		}
		return true;
	}
}

/* A user with capabilities granted directly (e.g. by AD3). */
final class Z02_User {
	public $caps;
	public function __construct( $caps ) {
		$this->caps = $caps;
	}
	public function remove_cap( $cap ) {
		unset( $this->caps[ $cap ] );
	}
}

function get_users( $args = array() ) {
	return $GLOBALS['z02_users'];
}
function wp_unschedule_hook( $hook ) {
	$GLOBALS['z02_unscheduled'][] = $hook;
	return 1;
}
function wp_roles() {
	return (object) array(
		'roles' => array_map(
			static function ( $r ) {
				return array( 'capabilities' => $r->capabilities );
			},
			$GLOBALS['wps_roles']
		),
	);
}
function is_multisite() {
	return false;
}

final class Z02_Test_DB {
	public $options = 'wp_options';
	public function get_blog_prefix() {
		return 'wp_';
	}
	public function esc_like( $value ) {
		return addcslashes( $value, '_%\\' );
	}
	public function prepare( $query, $value ) {
		return array( $query, $value );
	}
	public function get_col( $prepared ) {
		$prefix = str_replace( '\\', '', rtrim( $prepared[1], '%' ) );
		return array_values(
			array_filter(
				array_keys( $GLOBALS['wps']['options'] ),
				static function ( $name ) use ( $prefix ) {
					return 0 === strpos( $name, $prefix );
				}
			)
		);
	}
}

/**
 * Returns manifest slugs that are neither 'legacy' nor backed by an existing module directory.
 *
 * @param string $manifest_dir Directory containing *.txt manifests.
 * @param string $modules_dir  Directory containing module subdirectories.
 * @return array<int, string>
 */
function z02_orphan_manifests( $manifest_dir, $modules_dir ) {
	$orphans = array();
	foreach ( (array) glob( rtrim( $manifest_dir, '/\\' ) . '/*.txt' ) as $manifest ) {
		$slug = basename( $manifest, '.txt' );
		if ( 'legacy' === $slug ) {
			continue;
		}
		if ( ! is_dir( rtrim( $modules_dir, '/\\' ) . '/' . $slug ) ) {
			$orphans[] = $slug;
		}
	}
	sort( $orphans );
	return $orphans;
}

$root = dirname( __DIR__, 2 );

/* ---- 1. Version consistency across all release files (1.1.0) ---- */
$main       = str_replace( "\r", '', (string) file_get_contents( WPT_PLUGIN . '/wp-control-mcp.php' ) );
$readme_txt = str_replace( "\r", '', (string) file_get_contents( WPT_PLUGIN . '/readme.txt' ) );
$readme_md  = str_replace( "\r", '', (string) file_get_contents( $root . '/README.md' ) );
$legacy_sh  = str_replace( "\r", '', (string) file_get_contents( $root . '/tests/verify.d/00-legacy.sh' ) );

preg_match( '/^ \* Version: (\S+)$/m', $main, $header );
preg_match( "/define\('WPCMCP_VERSION','([^']+)'\)/", $main, $constant );
preg_match( '/^Stable tag: (\S+)$/m', $readme_txt, $stable );

check( 'plugin header version is 1.1.0', isset( $header[1] ) && '1.1.0' === $header[1], $header );
check( 'WPCMCP_VERSION constant is 1.1.0', isset( $constant[1] ) && '1.1.0' === $constant[1], $constant );
check( 'readme.txt Stable tag is 1.1.0', isset( $stable[1] ) && '1.1.0' === $stable[1], $stable );
check( 'readme.txt has 1.1.0 changelog section', false !== strpos( $readme_txt, '= 1.1.0 =' ) );
check( 'README.md announces Release 1.1.0', false !== strpos( $readme_md, 'Release 1.1.0' ) );
check( '00-legacy.sh checks version 1.1.0', false !== strpos( $legacy_sh, 'grep -q "1.1.0" "$PLUGIN/wp-control-mcp.php"' ) );

/* ---- 2. Manifests match modules; a manifest without a module is caught ---- */
$real_orphans = z02_orphan_manifests( dirname( __DIR__ ) . '/manifest', WPT_PLUGIN . '/modules' );
check( 'every repository manifest belongs to legacy or an existing module', array() === $real_orphans, $real_orphans );

$tmp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-z02-manifests-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp_dir . '/manifest', 0700, true );
mkdir( $tmp_dir . '/modules/real-mod', 0700, true );
file_put_contents( $tmp_dir . '/manifest/legacy.txt', "wordpress-get-site-info\n" );
file_put_contents( $tmp_dir . '/manifest/real-mod.txt', "real-ability\n" );
file_put_contents( $tmp_dir . '/manifest/ghost-mod.txt', "ghost-ability\n" );
$fake_orphans = z02_orphan_manifests( $tmp_dir . '/manifest', $tmp_dir . '/modules' );
check( 'a manifest without a module fails the manifest check', array( 'ghost-mod' ) === $fake_orphans, $fake_orphans );

/* ---- 3. Release docs completeness ---- */
check( 'README has no Phase 9 (in progress) section', false === strpos( $readme_md, 'Phase 9 (in progress)' ) );
check( 'README has no Not built yet text', false === strpos( $readme_md, 'Not built yet' ) );
check( 'README lists WPCMCP_GUARDRAILS in constants table', false !== strpos( $readme_md, '| `WPCMCP_GUARDRAILS`' ) );

$stale_docs = array();
foreach ( (array) glob( $root . '/docs/abilities/*.md' ) as $doc ) {
	if ( false !== strpos( (string) file_get_contents( $doc ), 'Not built yet' ) ) {
		$stale_docs[] = basename( $doc );
	}
}
check( 'no ability doc says Not built yet', array() === $stale_docs, $stale_docs );

$security_md = (string) file_get_contents( $root . '/docs/SECURITY.md' );
check( 'SECURITY.md documents guardrails and limits', false !== strpos( $security_md, 'WPCMCP_GUARDRAILS' ) && false !== strpos( $security_md, 'wpcmcp_guardrails' ) );
check( 'SECURITY.md documents managed-code switch', false !== strpos( $security_md, 'managed_code' ) );
check( 'SECURITY.md documents media-upload route', false !== strpos( $security_md, '/media-upload' ) || false !== strpos( $security_md, 'media-upload' ) );
check( 'SECURITY.md documents capability page', false !== strpos( $security_md, 'MCP Capabilities' ) );
check( 'SECURITY.md notes kit changes need edit_theme_options / administrator', false !== strpos( $security_md, 'edit_theme_options' ) && false !== strpos( $security_md, 'elementor-update-kit' ) );

$project_map = (string) file_get_contents( $root . '/docs/project-map.md' );
foreach ( array( 'wpcmcp_guardrail_targets', 'wpcmcp_guard_write_allowed', 'wpcmcp_active_guardrails' ) as $filter ) {
	check( 'project-map.md documents filter ' . $filter, false !== strpos( $project_map, $filter ) );
}
check( 'project-map.md documents restorer public key', false !== strpos( $project_map, '`public`' ) );
check( 'project-map.md documents profile resource and targets keys', false !== strpos( $project_map, '`resource`' ) && false !== strpos( $project_map, '`targets`' ) );

$playbook_path = $root . '/docs/playbook-elementor.md';
$playbook      = is_file( $playbook_path ) ? (string) file_get_contents( $playbook_path ) : '';
check( 'docs/playbook-elementor.md exists', '' !== $playbook );
foreach ( array( 'site-context-get', 'elementor-widget-schema', 'elementor-page-create', 'media-upload', 'elementor-edit', 'elementor-preview-check', 'cache-purge' ) as $tool ) {
	check( 'playbook-elementor.md names ' . $tool, false !== strpos( $playbook, $tool ) );
}
check( 'README or playbook records measured sizes for site-context-get and elementor-edit', false !== strpos( $readme_md . "\n" . $playbook, 'bytes' ) && false !== strpos( $readme_md . "\n" . $playbook, 'site-context-get' ) && false !== strpos( $readme_md . "\n" . $playbook, 'elementor-edit' ) );

/* ---- 4. Uninstall cleans up tickets, guardrails, purge lock, cron, post/user meta, and AD3 capabilities ---- */
$uploads                  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-z02-uploads-' . bin2hex( random_bytes( 6 ) );
mkdir( $uploads, 0700, true );
$GLOBALS['z02_uploads']            = $uploads;
$GLOBALS['z02_deleted_transients'] = array();
$GLOBALS['z02_deleted_metadata']   = array();
$GLOBALS['z02_unscheduled']        = array();
$GLOBALS['z02_user_meta']          = array(
	1 => array(
		'_wpcmcp_guardrails_pw_tries' => array( '1700000000:abc' ),
		'_wpcmcp_capability_pw_tries' => array( '1700000001:def' ),
		'nickname'                    => 'admin',
	),
);
$GLOBALS['wps']['meta'] = array(
	901 => array(
		'_wpcmcp_source_sha256'    => str_repeat( 'a', 64 ),
		'_wp_attachment_image_alt' => 'Keep alt text',
	),
);
$GLOBALS['wps']['options'] = array(
	'wpcmcp_guardrails'                         => array( 'version' => 1, 'rules' => array(), 'managed_code' => 'block' ),
	'wpcmcp_mu_tickets'                         => array( 'wpcmcp_mu_ticket_abc' => time() + 600 ),
	'wpcmcp_mu_ticket_abc'                      => array( 'user_id' => 1, 'expires' => time() + 600 ),
	'_transient_wpcmcp_purge_all_lock'          => time(),
	'_transient_timeout_wpcmcp_purge_all_lock'  => time() + 300,
	'unrelated_option'                          => 'stay',
);
$GLOBALS['wpdb'] = new Z02_Test_DB();
add_role( 'grenada_mcp_service', 'Grenada MCP Service', array( 'edit_pages' => true ) );
$GLOBALS['z02_users'] = array(
	new Z02_User(
		array(
			'administrator'         => true,
			'wpcmcp_manage_backups' => true,
			'wpcmcp_view_audit'     => true,
		)
	),
);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', true );
}
require WPT_PLUGIN . '/uninstall.php';

check( 'uninstall removes media upload tickets and guardrails option', array( 'unrelated_option' ) === array_keys( $GLOBALS['wps']['options'] ), array_keys( $GLOBALS['wps']['options'] ) );
check( 'uninstall deletes purge-all lock transient', in_array( 'wpcmcp_purge_all_lock', $GLOBALS['z02_deleted_transients'], true ), $GLOBALS['z02_deleted_transients'] );
check( 'uninstall unschedules wpcmcp_media_upload_cleanup', in_array( 'wpcmcp_media_upload_cleanup', $GLOBALS['z02_unscheduled'], true ), $GLOBALS['z02_unscheduled'] );
check( 'uninstall removes _wpcmcp_source_sha256 post meta while keeping attachment alt', ! isset( $GLOBALS['wps']['meta'][901]['_wpcmcp_source_sha256'] ) && 'Keep alt text' === $GLOBALS['wps']['meta'][901]['_wp_attachment_image_alt'], $GLOBALS['wps']['meta'][901] );
check( 'uninstall removes _wpcmcp_guardrails_pw_tries user meta', ! isset( $GLOBALS['z02_user_meta'][1]['_wpcmcp_guardrails_pw_tries'] ), $GLOBALS['z02_user_meta'][1] );
check( 'uninstall removes _wpcmcp_capability_pw_tries user meta', ! isset( $GLOBALS['z02_user_meta'][1]['_wpcmcp_capability_pw_tries'] ), $GLOBALS['z02_user_meta'][1] );
check( 'uninstall keeps unrelated user meta', 'admin' === $GLOBALS['z02_user_meta'][1]['nickname'], $GLOBALS['z02_user_meta'][1] );
check( 'uninstall removes AD3-granted capabilities (wpcmcp_manage_backups, wpcmcp_view_audit)', array( 'administrator' => true ) === $GLOBALS['z02_users'][0]->caps, $GLOBALS['z02_users'][0]->caps );

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		@unlink( $path );
		return;
	}
	if ( is_dir( $path ) ) {
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$remove_tree( $path . DIRECTORY_SEPARATOR . $entry );
			}
		}
		@rmdir( $path );
	}
};
$remove_tree( $tmp_dir );
$remove_tree( $uploads );
finish();
