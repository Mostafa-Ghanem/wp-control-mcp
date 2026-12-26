<?php
/**
 * Remove Grenada WP Control settings and private records on uninstall.
 * Backup archives are retained unless WPCMCP_DELETE_BACKUPS_ON_UNINSTALL is true.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$delete_backups = defined( 'WPCMCP_DELETE_BACKUPS_ON_UNINSTALL' ) && true === WPCMCP_DELETE_BACKUPS_ON_UNINSTALL;
$backups_removed = $delete_backups;

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		return @unlink( $path );
	}
	if ( ! is_dir( $path ) ) {
		return true;
	}
	$entries = @scandir( $path );
	if ( ! is_array( $entries ) ) {
		return false;
	}
	$ok = true;
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		if ( ! $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ) ) {
			$ok = false;
		}
	}
	return @rmdir( $path ) && $ok;
};

if ( $delete_backups ) {
	$configured_dir = defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) ? trim( WPCMCP_BACKUP_DIR ) : '';
	if ( '' !== $configured_dir ) {
		$normalized_dir = str_replace( '\\', '/', $configured_dir );
		$is_absolute    = 0 === strpos( $normalized_dir, '/' ) || 1 === preg_match( '/\A[A-Za-z]:\//', $normalized_dir );
		$root        = $is_absolute ? realpath( $configured_dir ) : false;
		$inside      = static function ( $path, $base ) {
			if ( ! is_string( $path ) || ! is_string( $base ) || '' === $path || '' === $base ) {
				return false;
			}
			$path = rtrim( str_replace( '\\', '/', $path ), '/' );
			$base = rtrim( str_replace( '\\', '/', $base ), '/' );
			return 0 === stripos( $path . '/', $base . '/' );
		};
		$site_root    = realpath( ABSPATH );
		$content_root = defined( 'WP_CONTENT_DIR' ) ? realpath( WP_CONTENT_DIR ) : false;
		$document     = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
		if ( false === $root ) {
			if ( file_exists( $configured_dir ) || is_link( $configured_dir ) ) {
				$backups_removed = false;
			}
		} elseif ( ! is_dir( $root ) || is_link( $configured_dir ) || $inside( $root, $site_root ) || $inside( $root, $content_root ) || $inside( $root, $document ) ) {
			$backups_removed = false;
		} else {
			$entries = @scandir( $root );
			if ( ! is_array( $entries ) ) {
				$backups_removed = false;
			} else {
				foreach ( $entries as $entry ) {
					if ( preg_match( '/\A[a-f0-9]{32}\z/', $entry ) && ( is_dir( $root . DIRECTORY_SEPARATOR . $entry ) || is_link( $root . DIRECTORY_SEPARATOR . $entry ) ) ) {
						if ( ! $remove_tree( $root . DIRECTORY_SEPARATOR . $entry ) ) {
							$backups_removed = false;
						}
					}
					if ( in_array( $entry, array( 'backup.lock', 'restore-recovery.php', 'restore-recovery-class.php' ), true ) || preg_match( '/\A\.restore-[a-f0-9]{16,32}\.json\z/', $entry ) ) {
						$path = $root . DIRECTORY_SEPARATOR . $entry;
						if ( is_file( $path ) || is_link( $path ) ) {
							if ( ! @unlink( $path ) ) {
								$backups_removed = false;
							}
						}
					}
				}
			}
		}
	} else {
		$upload = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : array();
		$folder = get_option( 'wpcmcp_backup_folder', '' );
		if ( '' !== $folder ) {
			if ( ! is_string( $folder ) || ! preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', $folder ) || empty( $upload['basedir'] ) || ! is_dir( $upload['basedir'] ) ) {
				$backups_removed = false;
			} elseif ( ! $remove_tree( rtrim( $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder ) ) {
				$backups_removed = false;
			}
		}
	}
}

// These private posts contain audit metadata and the checkpoints used by restore tools.
$private_post_types = array(
	'wpcmcp_audit',
	'wpcmcp_state_cp',
	'wpcmcp_content_cp',
	'wpcmcp_code_cp',
	'wpcmcp_checkpoint',
	'wpcmcp_seo_ckpt',
	'wpcmcp_redir_cp',
);
$private_posts = get_posts(
	array(
		'post_type'      => $private_post_types,
		'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private', 'inherit', 'trash', 'auto-draft' ),
		'numberposts'    => -1,
		'fields'         => 'ids',
		'suppress_filters' => true,
	)
);
foreach ( (array) $private_posts as $post_id ) {
	wp_delete_post( (int) $post_id, true );
}

if ( function_exists( 'remove_role' ) ) {
	remove_role( 'grenada_mcp_service' );
}

// Plugin options use the wpcmcp_ prefix; token and API cache transients use the same prefix.
global $wpdb;
if ( isset( $wpdb->options ) && method_exists( $wpdb, 'esc_like' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_col' ) ) {
	$option_prefixes = array( 'wpcmcp_', '_transient_wpcmcp_', '_transient_timeout_wpcmcp_' );
	foreach ( $option_prefixes as $prefix ) {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		foreach ( (array) $names as $option_name ) {
			if ( ! is_string( $option_name ) ) {
				continue;
			}
			$is_backup = 0 === strpos( $option_name, 'wpcmcp_backup_' ) || 0 === strpos( $option_name, 'wpcmcp_files_job_' );
			if ( $is_backup && ! $backups_removed ) {
				continue;
			}
			if ( 0 === strpos( $option_name, '_transient_wpcmcp_' ) && function_exists( 'delete_transient' ) ) {
				delete_transient( substr( $option_name, strlen( '_transient_' ) ) );
			} else {
				delete_option( $option_name );
			}
		}
	}
}
