<?php
/**
 * Remove Grenada WP Control settings and private records on uninstall, on every site of a network.
 * Backup archives are retained unless WPCMCP_DELETE_BACKUPS_ON_UNINSTALL is true.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/* Deletes a file or folder. Never follows a link. */
$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		return wp_delete_file( $path );
	}
	if ( ! is_dir( $path ) ) {
		return true;
	}
	$entries = @scandir( $path );
	if ( ! is_array( $entries ) ) {
		return false;
	}
	$ok = true;
	foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
		$ok = $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ) && $ok;
	}
	return @rmdir( $path ) && $ok;
};

/* Names of the options of this site that start with a prefix. */
$option_names = static function ( $prefix ) {
	global $wpdb;
	return array_filter( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ), 'is_string' );
};

/* Backup IDs that this site made. Another site can use the same WPCMCP_BACKUP_DIR. */
$backup_ids = static function () use ( $option_names ) {
	$ids = (array) get_option( 'wpcmcp_backup_index', array() );
	foreach ( array( 'wpcmcp_backup_job_', 'wpcmcp_files_job_' ) as $prefix ) {
		foreach ( $option_names( $prefix ) as $name ) {
			$ids[] = substr( $name, strlen( $prefix ) );
		}
	}
	return array_unique( array_filter( $ids, static function ( $id ) { return is_string( $id ) && 1 === preg_match( '/\A[a-f0-9]{16,32}\z/', $id ); } ) );
};

/* A restore that was killed during its swap. Its journal and recovery script are the only way back. */
$restore_unfinished = static function ( $root, $ids ) {
	foreach ( $ids as $id ) {
		$raw = @file_get_contents( $root . DIRECTORY_SEPARATOR . '.restore-' . $id . '.json' );
		if ( false !== $raw ) {
			$state = json_decode( $raw, true );
			if ( ! is_array( $state ) || ! empty( $state['swap_map'] ) ) {
				return true;
			}
		}
	}
	return false;
};

/* WPCMCP_BACKUP_DIR when it is a real folder outside the site, null when there is none, false when it is not safe to delete in. */
$external_root = static function () {
	$configured = defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) ? rtrim( trim( WPCMCP_BACKUP_DIR ), '/\\' ) : '';
	if ( '' === $configured || ( ! file_exists( $configured ) && ! is_link( $configured ) ) ) {
		return null;
	}
	$root = realpath( $configured );
	if ( ! preg_match( '#\A(?:/|\\\\|[A-Za-z]:[/\\\\])#', $configured ) || is_link( $configured ) || false === $root || ! is_dir( $root ) ) {
		return false;
	}
	foreach ( array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) $_SERVER['DOCUMENT_ROOT'] : '' ) as $base ) {
		$base = '' !== $base ? realpath( $base ) : false;
		if ( false !== $base && 0 === stripos( str_replace( '\\', '/', $root ) . '/', rtrim( str_replace( '\\', '/', $base ), '/' ) . '/' ) ) {
			return false;
		}
	}
	return $root;
};

/* True when no backup of this site is left. */
$delete_backups = static function () use ( $remove_tree, $backup_ids, $restore_unfinished, $external_root ) {
	$ids    = $backup_ids();
	$folder = get_option( 'wpcmcp_backup_folder', '' );
	$inside = null;
	if ( '' !== $folder ) {
		$upload = wp_upload_dir( null, false );
		if ( ! is_string( $folder ) || ! preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', $folder ) || empty( $upload['basedir'] ) ) {
			return false;
		}
		$inside = rtrim( $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder;
	}
	$root = $external_root();
	if ( false === $root || ( null !== $root && $restore_unfinished( $root, $ids ) ) || ( null !== $inside && $restore_unfinished( $inside, $ids ) ) ) {
		return false;
	}
	// Backups made before WPCMCP_BACKUP_DIR was set are still in uploads.
	$ok = null === $inside || $remove_tree( $inside );
	if ( null !== $root ) {
		foreach ( $ids as $id ) {
			foreach ( array( $id, '.restore-' . $id . '.json', '.restore-' . $id . '.json.lock' ) as $name ) {
				$ok = $remove_tree( $root . DIRECTORY_SEPARATOR . $name ) && $ok;
			}
		}
		// These are shared by all sites that use the folder.
		if ( ! preg_grep( '/\A(?:[a-f0-9]{16,32}|\.restore-.+)\z/', (array) @scandir( $root ) ) ) {
			foreach ( array( 'backup.lock', 'restore-recovery.php', 'restore-recovery-class.php' ) as $name ) {
				$ok = $remove_tree( $root . DIRECTORY_SEPARATOR . $name ) && $ok;
			}
		}
	}
	return $ok;
};

$clean_site = static function () use ( $option_names, $delete_backups ) {
	global $wpdb;
	$backups_removed = defined( 'WPCMCP_DELETE_BACKUPS_ON_UNINSTALL' ) && true === WPCMCP_DELETE_BACKUPS_ON_UNINSTALL && $delete_backups();

	foreach ( array( 'wpcmcp_backup_continue', 'wpcmcp_backup_files_continue', 'wpcmcp_link_check_step', 'wpcmcp_oauth_server_cleanup', 'wpcmcp_media_upload_cleanup', 'puc_cron_check_updates-wp-control-mcp' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	// These private posts contain audit metadata and the checkpoints used by restore tools.
	$private_posts = get_posts(
		array(
			'post_type'        => array( 'wpcmcp_audit', 'wpcmcp_state_cp', 'wpcmcp_content_cp', 'wpcmcp_code_cp', 'wpcmcp_checkpoint', 'wpcmcp_seo_ckpt', 'wpcmcp_redir_cp' ),
			'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'inherit', 'trash', 'auto-draft' ),
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			'suppress_filters' => true,
		)
	);
	foreach ( (array) $private_posts as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}

	// Capabilities granted by hand, such as wpcmcp_execute_code. A later install must not find that lock already open.
	remove_role( 'grenada_mcp_service' );
	foreach ( wp_roles()->roles as $role_name => $details ) {
		foreach ( array_keys( (array) $details['capabilities'] ) as $capability ) {
			if ( 0 === strpos( (string) $capability, 'wpcmcp_' ) ) {
				get_role( $role_name )->remove_cap( $capability );
			}
		}
	}
	$users = get_users( array( 'meta_key' => $wpdb->get_blog_prefix() . 'capabilities', 'meta_value' => 'wpcmcp_', 'meta_compare' => 'LIKE' ) );
	foreach ( $users as $user ) {
		foreach ( array_keys( (array) $user->caps ) as $capability ) {
			if ( 0 === strpos( (string) $capability, 'wpcmcp_' ) ) {
				$user->remove_cap( $capability );
			}
		}
	}

	if ( function_exists( 'delete_metadata' ) ) {
		delete_metadata( 'post', 0, '_wpcmcp_source_sha256', '', true );
	}
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( 'wpcmcp_purge_all_lock' );
	}

	// Plugin options use the wpcmcp_ prefix; token and API cache transients use the same prefix.
	foreach ( array( 'wpcmcp_', '_transient_wpcmcp_', '_transient_timeout_wpcmcp_' ) as $prefix ) {
		foreach ( $option_names( $prefix ) as $option_name ) {
			$is_backup = 0 === strpos( $option_name, 'wpcmcp_backup_' ) || 0 === strpos( $option_name, 'wpcmcp_files_job_' );
			if ( $backups_removed || ! $is_backup ) {
				delete_option( $option_name );
			}
		}
	}
};

if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $wpcmcp_site_id ) {
		switch_to_blog( $wpcmcp_site_id );
		$clean_site();
		restore_current_blog();
	}
} else {
	$clean_site();
}

// Cached state of the bundled update checker.
if ( function_exists( 'delete_site_option' ) ) {
	delete_site_option( 'external_updates-wp-control-mcp' );
}

if ( function_exists( 'delete_metadata' ) ) {
	delete_metadata( 'user', 0, '_wpcmcp_guardrails_pw_tries', '', true );
	delete_metadata( 'user', 0, '_wpcmcp_capability_pw_tries', '', true );
}
