<?php

defined( 'ABSPATH' ) || exit;

/**
 * Full database and selected file restore from a verified backup.
 *
 * RENAME TABLE is DDL and commits implicitly on MariaDB. The restore therefore writes a file journal before the swap,
 * keeps the old tables and folders through the health check, and exposes recover() for a process killed between steps.
 */
final class WPCMCP_Backup_Restore {
	const CAPABILITY = 'wpcmcp_manage_backups';
	const PARTS      = array( 'plugins', 'themes', 'mu-plugins', 'uploads', 'config' );
	const RESTORE_ID = '/\A[a-f0-9]{16,32}\z/';
	const MAX_ENTRY  = 2147483648;

	public static function abilities() {
		return array(
			array(
				'name'        => 'backup-restore',
				'label'       => 'Restore Backup',
				'description' => 'Restore every database table and the selected file parts from a verified backup. First makes and verifies a full backup of the current site. This replaces current data; everything written after the selected backup, including orders, form entries and comments, is lost. Requires confirm=true, the exact current site host in confirm_text, wpcmcp_manage_backups and manage_options. A restore may take several calls; repeat with the same backup_id and parts while status is protecting.',
				'mode'        => 'danger',
				'capability'  => self::CAPABILITY,
				'callback'    => array( __CLASS__, 'restore' ),
				'destructive' => true,
				'idempotent'  => false,
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'backup_id'   => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{16,32}$' ),
						'parts'       => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => self::PARTS ), 'minItems' => 1, 'maxItems' => 5 ),
						'confirm'     => array( 'type' => 'boolean' ),
						'confirm_text'=> array( 'type' => 'string', 'maxLength' => 253, 'description' => 'Must exactly match the host name of this site.' ),
					),
					'required'             => array( 'backup_id', 'confirm', 'confirm_text' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'status'               => array( 'type' => 'string' ),
						'backup_id'            => array( 'type' => 'string' ),
						'protection_backup_id' => array( 'type' => 'string' ),
						'tables_before'        => array( 'type' => 'integer' ),
						'tables_after'         => array( 'type' => 'integer' ),
						'row_counts_before'    => array( 'type' => 'object' ),
						'row_counts_after'     => array( 'type' => 'object' ),
						'recovery_command'     => array( 'type' => 'string' ),
						'data_loss_notice'     => array( 'type' => 'string' ),
					),
					'required'             => array( 'status', 'backup_id', 'protection_backup_id', 'tables_before', 'tables_after', 'row_counts_before', 'row_counts_after', 'recovery_command', 'data_loss_notice' ),
					'additionalProperties' => false,
				),
			),
		);
	}

	public static function restore( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to restore backups.', array( 'status' => 403 ) );
		}
		$input = is_array( $input ) ? $input : array();
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return new WP_Error( 'wpcmcp_confirmation_required', 'Set confirm to true to restore the site.', array( 'status' => 400 ) );
		}
		$id = isset( $input['backup_id'] ) && is_string( $input['backup_id'] ) ? $input['backup_id'] : '';
		if ( ! preg_match( self::RESTORE_ID, $id ) ) {
			return new WP_Error( 'wpcmcp_backup_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
		}
		$host = self::site_host();
		if ( '' === $host || ! isset( $input['confirm_text'] ) || ! is_string( $input['confirm_text'] ) || ! hash_equals( $host, $input['confirm_text'] ) ) {
			return new WP_Error( 'wpcmcp_restore_host_mismatch', 'confirm_text must exactly match this site host name.', array( 'status' => 400 ) );
		}
		$parts = self::requested_parts( $input );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$wpdb = self::wpdb();
		if ( ! $wpdb || ! isset( $wpdb->prefix ) || ! preg_match( '/\A[A-Za-z0-9_$-]+\z/', (string) $wpdb->prefix ) ) {
			return new WP_Error( 'wpcmcp_restore_db_unavailable', 'The database connection is unavailable.', array( 'status' => 500 ) );
		}
		$root = self::storage_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$dir = $root . DIRECTORY_SEPARATOR . $id;
		if ( ! self::safe_directory( $dir, $root ) ) {
			return new WP_Error( 'wpcmcp_backup_missing', 'The backup directory is missing or unsafe.', array( 'status' => 404 ) );
		}
		$verified = WPCMCP_Backup::verify( $id );
		if ( is_wp_error( $verified ) ) {
			return new WP_Error( 'wpcmcp_restore_backup_invalid', 'The database backup failed verification.', array( 'status' => 409 ) );
		}
		$manifest = self::read_manifest( $dir );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		if ( empty( $manifest['table_prefix'] ) || ! hash_equals( (string) $wpdb->prefix, (string) $manifest['table_prefix'] ) ) {
			return new WP_Error( 'wpcmcp_restore_prefix_mismatch', 'The backup table prefix does not match this site.', array( 'status' => 409 ) );
		}
		$files = null;
		if ( class_exists( 'WPCMCP_Backup_Files' ) ) {
			$files_result = WPCMCP_Backup_Files::verify( $id );
			if ( ! is_wp_error( $files_result ) ) {
				$files = self::read_files_manifest( $dir, $manifest );
				if ( is_wp_error( $files ) ) {
					return $files;
				}
			}
		}
		if ( null === $files || ! self::selected_parts_exist( $files, $parts ) ) {
			return new WP_Error( 'wpcmcp_restore_files_invalid', 'The selected file parts are missing or failed verification.', array( 'status' => 409 ) );
		}
		$work_root = self::work_root();
		if ( is_wp_error( $work_root ) ) { return $work_root; }
		$state_path = $work_root . DIRECTORY_SEPARATOR . '.restore-' . $id . '.json';
		$lock       = @fopen( $state_path . '.lock', 'c' );
		if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) { fclose( $lock ); }
			return new WP_Error( 'wpcmcp_restore_busy', 'A restore for this backup is already running.', array( 'status' => 409 ) );
		}
		try {
			$state = self::read_state( $state_path );
			if ( is_wp_error( $state ) ) { return $state; }
			if ( $state && ( $state['backup_id'] !== $id || $state['parts'] !== $parts ) ) {
				return new WP_Error( 'wpcmcp_restore_state_mismatch', 'A different restore is already recorded for this backup.', array( 'status' => 409 ) );
			}
			if ( ! $state ) {
				$state = array( 'version' => 1, 'backup_id' => $id, 'parts' => $parts, 'phase' => 'protecting', 'protection_backup_id' => '', 'manifest_sha256' => (string) @hash_file( 'sha256', $dir . DIRECTORY_SEPARATOR . 'manifest.json' ), 'created_at' => gmdate( 'c' ) );
				if ( ! self::write_state( $state_path, $state ) ) {
					return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record restore progress safely.', array( 'status' => 500 ) );
				}
			}
			if ( 'protecting' === $state['phase'] ) {
				$protected = self::advance_protection_backup( $state, $state_path );
				if ( is_wp_error( $protected ) ) { return $protected; }
				if ( ! $protected ) {
					return self::response( 'protecting', $id, $state, 0, 0, array(), array() );
				}
				$state['phase'] = 'ready';
				if ( ! self::write_state( $state_path, $state ) ) {
					return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record verified restore protection backup.', array( 'status' => 500 ) );
				}
			}
			if ( 'ready' !== $state['phase'] ) {
				return new WP_Error( 'wpcmcp_restore_recovery_needed', 'A previous restore stopped during its swap. Run the documented recovery command before retrying.', array( 'status' => 409 ) );
			}
		if ( is_file( ABSPATH . '.maintenance' ) ) {
			return new WP_Error( 'wpcmcp_restore_maintenance_active', 'The site is already in maintenance mode; resolve that first.', array( 'status' => 409 ) );
		}
		$result = self::perform_restore_guarded( $id, $dir, $root, $manifest, $files, $parts, $state, $state_path );
			if ( ! is_wp_error( $result ) ) {
				@unlink( $state_path );
			}
			return $result;
		} finally {
			@flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/** Repair interrupted table and file swaps. Invoke with: wp eval 'WPCMCP_Backup_Restore::recover();' */
	public static function recover() {
		$root = self::work_root();
		if ( is_wp_error( $root ) ) { return $root; }
		$journals = glob( $root . DIRECTORY_SEPARATOR . '.restore-*.json' );
		$done = array();
		foreach ( is_array( $journals ) ? $journals : array() as $path ) {
			$lock = @fopen( $path . '.lock', 'c' );
			if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) {
				if ( $lock ) { fclose( $lock ); }
				return new WP_Error( 'wpcmcp_restore_busy', 'A restore is still using its recovery journal.', array( 'status' => 409 ) );
			}
			try {
				$state = self::read_state( $path );
				if ( is_wp_error( $state ) ) { return $state; }
				if ( ! $state || empty( $state['swap_map'] ) ) { @unlink( $path ); continue; }
				if ( ! self::valid_journal( $state, $root ) ) { return new WP_Error( 'wpcmcp_restore_journal_unsafe', 'The restore journal contains unsafe paths or table names; maintenance mode remains enabled.', array( 'status' => 500 ) ); }
				if ( 'healthy' === $state['phase'] ) {
					if ( ! self::finish_healthy_restore( $state ) ) { return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restored site passed its health check but cleanup did not finish. Keep maintenance mode enabled and run the documented recovery command again.', array( 'status' => 500 ) ); }
				} else {
					$rolled = self::rollback( $state, $path );
					if ( is_wp_error( $rolled ) ) { return $rolled; }
				}
				@unlink( $path );
				$done[] = $state['backup_id'];
			} finally {
				@flock( $lock, LOCK_UN );
				fclose( $lock );
			}
		}
		return $done;
	}

	private static function advance_protection_backup( &$state, $path ) {
		if ( '' === $state['protection_backup_id'] ) {
			$created = WPCMCP_Backup::create( array( 'confirm' => true, 'max_seconds' => 15 ) );
			if ( is_wp_error( $created ) || empty( $created['id'] ) ) {
				return new WP_Error( 'wpcmcp_restore_protection_failed', 'The full safety backup of the current site could not be started.', array( 'status' => 500 ) );
			}
			$state['protection_backup_id'] = (string) $created['id'];
			if ( ! self::write_state( $path, $state ) ) {
				return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record the current-site safety backup.', array( 'status' => 500 ) );
			}
		}
		$sid = $state['protection_backup_id'];
		$dbj = get_option( 'wpcmcp_backup_job_' . $sid, null );
		if ( ! is_array( $dbj ) || empty( $dbj['status'] ) ) {
			return new WP_Error( 'wpcmcp_restore_protection_failed', 'The current-site database safety backup is unavailable.', array( 'status' => 500 ) );
		}
		if ( 'verified' !== $dbj['status'] ) {
			if ( 'failed' === $dbj['status'] ) { return new WP_Error( 'wpcmcp_restore_protection_failed', 'The current-site database safety backup failed.', array( 'status' => 500 ) ); }
			WPCMCP_Backup::cron_continue( $sid );
			$dbj = get_option( 'wpcmcp_backup_job_' . $sid, null );
			if ( ! is_array( $dbj ) || 'verified' !== $dbj['status'] ) { return false; }
		}
		if ( is_wp_error( WPCMCP_Backup::verify( $sid ) ) ) { return new WP_Error( 'wpcmcp_restore_protection_incomplete', 'The current-site database safety backup failed verification.', array( 'status' => 500 ) ); }
		$fj = get_option( 'wpcmcp_files_job_' . $sid, null );
		if ( ! is_array( $fj ) || ! isset( $fj['status'] ) || ! in_array( $fj['status'], array( 'verified', 'running', 'queued' ), true ) ) {
			$fr = WPCMCP_Backup_Files::create( array( 'id' => $sid, 'confirm' => true, 'parts' => self::PARTS ) );
		} else {
			$fr = WPCMCP_Backup_Files::create( array( 'id' => $sid, 'confirm' => true ) );
		}
		if ( is_wp_error( $fr ) ) { return new WP_Error( 'wpcmcp_restore_protection_failed', 'The full file safety backup of the current site failed.', array( 'status' => 500 ) ); }
		$fj = get_option( 'wpcmcp_files_job_' . $sid, null );
		if ( ! is_array( $fj ) || 'verified' !== ( $fj['status'] ?? '' ) ) { return false; }
		if ( empty( $fj['complete'] ) || is_wp_error( WPCMCP_Backup::verify( $sid ) ) || is_wp_error( WPCMCP_Backup_Files::verify( $sid ) ) ) {
			return new WP_Error( 'wpcmcp_restore_protection_incomplete', 'The current-site file safety backup is incomplete.', array( 'status' => 500 ) );
		}
		return true;
	}

	private static function perform_restore( $id, $dir, $root, $manifest, $files, $parts, &$state, $state_path ) {
		$wpdb = self::wpdb();
		$before = self::counts_for_prefix( (string) $wpdb->prefix );
		if ( is_wp_error( $before ) ) { return $before; }
		$nonce = bin2hex( random_bytes( 6 ) );
		$map = self::table_map( $manifest['tables'], (string) $wpdb->prefix, $nonce );
		if ( is_wp_error( $map ) ) { return $map; }
		$work_root = self::work_root();
		if ( is_wp_error( $work_root ) ) { return $work_root; }
		$stage_root = $work_root . DIRECTORY_SEPARATOR . '.restore-stage-' . $nonce;
		if ( ! @mkdir( $stage_root, 0700 ) ) { return new WP_Error( 'wpcmcp_restore_stage_failed', 'Could not create a private restore staging folder.', array( 'status' => 500 ) ); }
		$state['phase'] = 'importing'; $state['swap_map'] = $map; $state['stage_root'] = $stage_root;
		if ( ! self::write_state( $state_path, $state ) ) { self::remove_tree( $stage_root ); return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record temporary table names before import.', array( 'status' => 500 ) ); }
		$imported = self::import_tables( $dir, $manifest['tables'], $map, $stage_root );
		if ( is_wp_error( $imported ) ) { self::remove_tree( $stage_root ); self::reset_safe_state( $state, $state_path ); return $imported; }
		$compat = self::check_site_identity( $wpdb, $manifest, $map );
		if ( is_wp_error( $compat ) ) { self::remove_new_tables( $map ); self::remove_tree( $stage_root ); self::reset_safe_state( $state, $state_path ); return $compat; }
		$staged_files = self::stage_files( $dir, $root, $files, $parts, $nonce, $state, $state_path );
		if ( is_wp_error( $staged_files ) ) { self::remove_new_tables( $map ); self::remove_tree( $stage_root ); self::reset_safe_state( $state, $state_path ); return $staged_files; }
		$state['files_done'] = array();
		$state['phase']     = 'swap_started';
		$state['swap_map']  = $map;
		$state['files_map'] = $staged_files;
		$state['stage_root']= $stage_root;
		$state['row_counts_before'] = $before;
		$state['row_counts_target'] = $imported['counts'];
		if ( ! self::write_state( $state_path, $state ) ) {
			self::remove_tree( $stage_root ); self::remove_staged_files( $staged_files );
			return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record the restore swap before changing the site.', array( 'status' => 500 ) );
		}
		if ( ! self::maintenance( true ) ) {
			self::remove_tree( $stage_root ); self::remove_staged_files( $staged_files ); @unlink( $state_path );
			return new WP_Error( 'wpcmcp_restore_maintenance_failed', 'Maintenance mode could not be enabled, so no live tables or folders were changed.', array( 'status' => 500 ) );
		}
		$swapped = self::swap_tables( $map, true );
		if ( ! $swapped ) {
			$rollback = self::rollback( $state, $state_path );
			if ( is_wp_error( $rollback ) ) { return $rollback; }
			@unlink( $state_path );
			return new WP_Error( 'wpcmcp_restore_swap_failed', 'The database table swap failed; the live tables were not replaced.', array( 'status' => 500 ) );
		}
		$state['phase'] = 'tables_swapped';
		self::write_state( $state_path, $state );
		$cache_ok = ! function_exists( 'wp_cache_flush' ) || true === wp_cache_flush();
		$files_swapped = self::swap_files( $staged_files, $root, $state, $state_path );
		if ( is_wp_error( $files_swapped ) ) {
			$rollback = self::rollback( $state, $state_path );
			if ( ! is_wp_error( $rollback ) ) { @unlink( $state_path ); }
			return new WP_Error( 'wpcmcp_restore_swap_failed', 'A file swap failed and the restore was rolled back.', array( 'status' => 500 ) );
		}
		$copied = self::copy_audit_and_checkpoints( $map );
		$after  = self::counts_for_names( array_keys( $manifest['tables'] ) );
		$healthy = $cache_ok && true === $copied && ! is_wp_error( $after ) && self::counts_match( $state['row_counts_target'], $after, (string) $wpdb->prefix ) && self::site_health( $manifest, $wpdb );
		if ( ! $healthy ) {
			$rollback = self::rollback( $state, $state_path );
			if ( is_wp_error( $rollback ) ) { return $rollback; }
			@unlink( $state_path );
			return new WP_Error( 'wpcmcp_restore_health_failed', 'The restored site failed its health check and the previous tables and folders were restored.', array( 'status' => 500 ) );
		}
		$state['phase'] = 'healthy';
		if ( ! self::write_state( $state_path, $state ) ) {
			$rollback = self::rollback( $state, $state_path );
			if ( is_wp_error( $rollback ) ) { return $rollback; }
			@unlink( $state_path );
			return new WP_Error( 'wpcmcp_restore_journal_failed', 'The successful restore could not be recorded safely, so the previous site was restored.', array( 'status' => 500 ) );
		}
		if ( class_exists( 'WPCMCP_Audit' ) ) { WPCMCP_Audit::log( 'backup-restore', 'restore', 'backup', $id, $state['row_counts_before'], $after, 'success', '', 0 ); }
		if ( ! self::drop_old_tables( $map ) || ! self::cleanup_old_files( $staged_files ) ) {
			return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restored site passed its health check but cleanup did not finish. Keep maintenance mode enabled and run the documented recovery command.', array( 'status' => 500 ) );
		}
		self::remove_tree( $stage_root );
		if ( ! self::maintenance( false ) ) { return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restored site passed its health check but maintenance mode could not be removed. Run the documented recovery command.', array( 'status' => 500 ) ); }
		return self::response( 'restored', $id, $state, count( $before ), count( $manifest['tables'] ), $before, $after );
	}

	private static function perform_restore_guarded( $id, $dir, $root, $manifest, $files, $parts, &$state, $state_path ) {
		$lock = @fopen( $root . DIRECTORY_SEPARATOR . 'backup.lock', 'c' );
		if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) { if ( $lock ) { fclose( $lock ); } return new WP_Error( 'wpcmcp_restore_busy', 'Another backup operation is using the backup folder.', array( 'status' => 409 ) ); }
		try {
			$raw_hash = (string) @hash_file( 'sha256', $dir . DIRECTORY_SEPARATOR . 'manifest.json' );
			if ( '' === $raw_hash || ! hash_equals( (string) $state['manifest_sha256'], $raw_hash ) || is_wp_error( WPCMCP_Backup::verify( $id ) ) || is_wp_error( WPCMCP_Backup_Files::verify( $id ) ) ) {
				return new WP_Error( 'wpcmcp_restore_backup_changed', 'The backup changed or failed verification before the restore; no live tables or folders were changed.', array( 'status' => 409 ) );
			}
			$again = self::read_manifest( $dir );
			if ( is_wp_error( $again ) || ! hash_equals( $raw_hash, (string) @hash_file( 'sha256', $dir . DIRECTORY_SEPARATOR . 'manifest.json' ) ) ) {
				return new WP_Error( 'wpcmcp_restore_backup_changed', 'The backup manifest changed before restore; no live tables or folders were changed.', array( 'status' => 409 ) );
			}
			return self::perform_restore( $id, $dir, $root, $again, $files, $parts, $state, $state_path );
		} finally { @flock( $lock, LOCK_UN ); fclose( $lock ); }
	}

	private static function import_tables( $dir, $tables, $map, $stage_root ) {
		$wpdb = self::wpdb();
		$ordered = $tables;
		uasort( $ordered, static function ( $a, $b ) { return ( 'view' === ( $a['type'] ?? '' ) ? 1 : 0 ) - ( 'view' === ( $b['type'] ?? '' ) ? 1 : 0 ); } );
		foreach ( $ordered as $name => $meta ) {
			$ddl = isset( $meta['create_sql'] ) ? trim( (string) $meta['create_sql'] ) : '';
			if ( '' === $ddl || ! preg_match( '/\ACREATE\s+(?:(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*[^ ]+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW|TABLE)\b/i', $ddl ) ) {
				self::drop_temporary( $map );
				return new WP_Error( 'wpcmcp_restore_manifest_invalid', 'A table definition in the backup is invalid.', array( 'status' => 500 ) );
			}
			$rewritten = self::rewrite_identifiers( $ddl, $map );
			if ( false === $wpdb->query( $rewritten ) ) {
				self::drop_temporary( $map );
				return new WP_Error( 'wpcmcp_restore_import_failed', 'A table could not be prepared for restore; live tables were not changed.', array( 'status' => 500 ) );
			}
		}
		$counts = array();
		foreach ( $tables as $name => $meta ) {
			if ( ! isset( $meta['file'], $meta['rows'] ) || ! preg_match( '/\At-[a-f0-9]{16}\.sql\.gz\z/', (string) $meta['file'] ) ) {
				self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_manifest_invalid', 'A table archive reference is invalid.', array( 'status' => 500 ) );
			}
			$path = $dir . DIRECTORY_SEPARATOR . $meta['file'];
			$gz = @gzopen( $path, 'rb' );
			if ( ! $gz ) { self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_import_failed', 'A verified table archive could not be opened.', array( 'status' => 500 ) ); }
			$inserts = 0;
			while ( false !== ( $line = gzgets( $gz ) ) ) {
				if ( 0 === strpos( $line, 'INSERT INTO ' ) ) {
					if ( ! preg_match( '/\AINSERT INTO `((?:``|[^`])+)`\s+\(/', $line, $m ) || str_replace( '``', '`', $m[1] ) !== $name || ! preg_match( '/;\s*\r?\n?\z/', $line ) ) {
						gzclose( $gz ); self::drop_temporary( $map );
						return new WP_Error( 'wpcmcp_restore_sql_invalid', 'A row statement in the backup is invalid.', array( 'status' => 500 ) );
					}
					$line = preg_replace( '/\AINSERT INTO `(?:``|[^`])+`/', 'INSERT INTO ' . self::quote( $map[ $name ]['temp'] ), $line, 1 );
					if ( false === $wpdb->query( rtrim( $line ) ) ) {
						gzclose( $gz ); self::drop_temporary( $map );
						return new WP_Error( 'wpcmcp_restore_import_failed', 'A table import failed; live tables were not changed and temporary tables were removed.', array( 'status' => 500 ) );
					}
					++$inserts;
				} elseif ( false !== strpos( $line, 'WPCMCP_ROWS:' ) ) {
					// Footer only; WPCMCP_Backup::verify() has already checked its count and file hash.
				} elseif ( 0 === strpos( $line, '-- ' ) || '' === trim( $line ) || 0 === strpos( $line, 'SET ' ) || 0 === strpos( $line, 'CREATE ' ) ) {
					continue;
				} else {
					gzclose( $gz ); self::drop_temporary( $map );
					return new WP_Error( 'wpcmcp_restore_sql_invalid', 'A table archive contains an unsupported statement.', array( 'status' => 500 ) );
				}
			}
			gzclose( $gz );
			if ( $inserts !== (int) $meta['rows'] ) { self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_count_mismatch', 'A table row count did not match the verified manifest.', array( 'status' => 500 ) ); }
			$count = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::quote( $map[ $name ]['temp'] ) );
			if ( ! is_numeric( $count ) || (int) $count !== (int) $meta['rows'] ) { self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_count_mismatch', 'An imported table count did not match the verified manifest.', array( 'status' => 500 ) ); }
			$counts[ $name ] = (int) $count;
		}
		return array( 'counts' => $counts );
	}

	private static function table_map( $tables, $prefix, $nonce ) {
		$map = array();
		foreach ( $tables as $name => $meta ) {
			$name = (string) $name;
			if ( 0 !== strpos( $name, $prefix ) || ! preg_match( '/\A[A-Za-z0-9_$-]+\z/', $name ) || strlen( $name ) > 64 ) {
				return new WP_Error( 'wpcmcp_restore_manifest_invalid', 'A table name in the backup is invalid.', array( 'status' => 500 ) );
			}
			$token = substr( hash( 'sha256', $name ), 0, 20 );
			$map[ $name ] = array( 'live' => $name, 'temp' => 'wpcmcp_n_' . $nonce . '_' . $token, 'old' => 'wpcmcp_o_' . $nonce . '_' . $token, 'type' => 'view' === ( $meta['type'] ?? '' ) ? 'view' : 'table', 'had_live' => false );
		}
		$live = self::table_names( $prefix );
		if ( is_wp_error( $live ) ) { return $live; }
		$types = self::table_types( $prefix );
		foreach ( $live as $name ) {
			if ( ! isset( $map[ $name ] ) ) { $token = substr( hash( 'sha256', $name ), 0, 20 ); $map[ $name ] = array( 'live' => $name, 'temp' => '', 'old' => 'wpcmcp_o_' . $nonce . '_' . $token, 'type' => isset( $types[ $name ] ) ? $types[ $name ] : 'table', 'had_live' => true ); }
			else { $map[ $name ]['had_live'] = true; }
		}
		return $map;
	}

	private static function swap_tables( $map, $forward ) {
		$ops = array();
		foreach ( $map as $entry ) {
			if ( $forward ) {
				if ( ! empty( $entry['had_live'] ) ) { $ops[] = self::quote( $entry['live'] ) . ' TO ' . self::quote( $entry['old'] ); }
				if ( '' !== $entry['temp'] ) { $ops[] = self::quote( $entry['temp'] ) . ' TO ' . self::quote( $entry['live'] ); }
			} else {
				$has_old = self::table_exists( $entry['old'] );
				$has_live = self::table_exists( $entry['live'] );
				$has_temp = '' !== $entry['temp'] && self::table_exists( $entry['temp'] );
				if ( ! empty( $entry['had_live'] ) && $has_old ) {
					if ( '' !== $entry['temp'] && $has_live && ! $has_temp ) { $ops[] = self::quote( $entry['live'] ) . ' TO ' . self::quote( $entry['temp'] ); }
					elseif ( $has_live && $has_temp ) { return false; }
					$ops[] = self::quote( $entry['old'] ) . ' TO ' . self::quote( $entry['live'] );
				} elseif ( empty( $entry['had_live'] ) && '' !== $entry['temp'] && ! $has_temp && $has_live ) {
					$ops[] = self::quote( $entry['live'] ) . ' TO ' . self::quote( $entry['temp'] );
				}
			}
		}
		return empty( $ops ) || false !== self::wpdb()->query( 'RENAME TABLE ' . implode( ', ', $ops ) );
	}

	private static function rollback( &$state, $path ) {
		$failed = false;
		if ( ! empty( $state['swap_map'] ) ) {
			if ( ! self::swap_tables( $state['swap_map'], false ) ) { $failed = true; }
		}
		if ( ! empty( $state['files_map'] ) ) {
			if ( ! self::rollback_files( $state['files_map'] ) ) { $failed = true; }
			self::remove_staged_files( $state['files_map'] );
		}
		if ( $failed ) {
			$state['phase'] = 'recovery_needed'; self::write_state( $path, $state );
			return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restore could not finish rollback. Keep maintenance mode enabled and run the documented recovery command.', array( 'status' => 500 ) );
		}
		if ( function_exists( 'wp_cache_flush' ) ) { wp_cache_flush(); }
		self::remove_new_tables( $state['swap_map'] );
		self::remove_tree( $state['stage_root'] ?? '' );
		if ( ! self::maintenance( false ) ) {
			$state['phase'] = 'recovery_needed'; self::write_state( $path, $state );
			return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The previous site was restored but maintenance mode could not be removed. Run the documented recovery command.', array( 'status' => 500 ) );
		}
		return true;
	}

	private static function finish_healthy_restore( $state ) {
		if ( ! self::drop_old_tables( $state['swap_map'] ) || ! self::cleanup_old_files( $state['files_map'] ?? array() ) ) { return false; }
		self::remove_tree( $state['stage_root'] ?? '' );
		return self::maintenance( false );
	}

	private static function valid_journal( $state, $work_root ) {
		if ( ! isset( $state['backup_id'] ) || ! preg_match( self::RESTORE_ID, (string) $state['backup_id'] ) || ! isset( $state['stage_root'] ) || ! self::path_within( (string) $state['stage_root'], $work_root ) ) { return false; }
		$wpdb = self::wpdb(); if ( ! $wpdb || empty( $state['swap_map'] ) || ! is_array( $state['swap_map'] ) ) { return false; }
		foreach ( $state['swap_map'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['live'] ) || empty( $entry['old'] ) || ! isset( $entry['temp'], $entry['type'], $entry['had_live'] ) || ! is_bool( $entry['had_live'] ) || 0 !== strpos( (string) $entry['live'], (string) $wpdb->prefix ) || ! preg_match( '/\A[A-Za-z0-9_$-]+\z/', (string) $entry['live'] ) || ! preg_match( '/\Awpcmcp_o_[a-f0-9]{12}_[a-f0-9]{20}\z/', (string) $entry['old'] ) || ( '' !== (string) $entry['temp'] && ! preg_match( '/\Awpcmcp_n_[a-f0-9]{12}_[a-f0-9]{20}\z/', (string) $entry['temp'] ) ) || ( (string) $entry['live'] === (string) $entry['old'] ) || ( '' !== (string) $entry['temp'] && ( (string) $entry['live'] === (string) $entry['temp'] || (string) $entry['old'] === (string) $entry['temp'] ) ) || ! in_array( $entry['type'], array( 'table', 'view' ), true ) ) { return false; }
		}
		if ( isset( $state['files_map'] ) ) {
			if ( ! is_array( $state['files_map'] ) ) { return false; }
			foreach ( $state['files_map'] as $part => $entry ) {
				$target = self::part_target( $part );
				if ( is_wp_error( $target ) || ! is_array( $entry ) || ! isset( $entry['target'], $entry['stage'], $entry['old'], $entry['was_present'] ) || ! is_bool( $entry['was_present'] ) || self::path_cmp( (string) $entry['target'] ) !== self::path_cmp( $target ) || self::path_cmp( dirname( (string) $entry['stage'] ) ) !== self::path_cmp( dirname( $target ) ) || self::path_cmp( dirname( (string) $entry['old'] ) ) !== self::path_cmp( dirname( $target ) ) || 0 !== strpos( basename( (string) $entry['stage'] ), '.wpcmcp-stage-' ) || 0 !== strpos( basename( (string) $entry['old'] ), '.wpcmcp-old-' ) || self::path_cmp( (string) $entry['stage'] ) === self::path_cmp( (string) $entry['old'] ) ) { return false; }
				if ( isset( $entry['preserve_root'] ) && self::path_cmp( (string) $entry['preserve_root'] ) !== self::path_cmp( self::expected_storage_root() ) ) { return false; }
				if ( isset( $entry['preserve_root'] ) ) {
					if ( 'uploads' !== $part || ! isset( $entry['preserve_name'] ) || ! self::safe_child_name( $entry['preserve_name'] ) || basename( self::path_cmp( (string) $entry['preserve_root'] ) ) !== $entry['preserve_name'] ) { return false; }
				}
				if ( isset( $entry['old_names'] ) || isset( $entry['new_names'] ) ) {
					if ( ! isset( $entry['old_names'], $entry['new_names'] ) || ! self::valid_child_names( $entry['old_names'] ) || ! self::valid_child_names( $entry['new_names'] ) || ( isset( $entry['preserve_name'] ) && in_array( $entry['preserve_name'], $entry['old_names'], true ) ) ) { return false; }
				}
			}
		}
		return true;
	}

	private static function table_exists( $name ) { $wpdb = self::wpdb(); $found = $wpdb->get_var( 'SHOW TABLES LIKE ' . $wpdb->prepare( '%s', $wpdb->esc_like( $name ) ) ); return (string) $found === (string) $name; }

	private static function remove_new_tables( $map ) { $groups = array( 'table' => array(), 'view' => array() ); foreach ( (array) $map as $entry ) { if ( ! empty( $entry['temp'] ) ) { $groups[ 'view' === ( $entry['type'] ?? '' ) ? 'view' : 'table' ][] = $entry['temp']; } } self::drop_groups( $groups ); }
	private static function drop_temporary( $map ) { self::remove_new_tables( $map ); }
	private static function drop_old_tables( $map ) { $groups = array( 'table' => array(), 'view' => array() ); foreach ( $map as $entry ) { $groups[ 'view' === ( $entry['type'] ?? '' ) ? 'view' : 'table' ][] = $entry['old']; } return self::drop_groups( $groups ); }
	private static function drop_groups( $groups ) { foreach ( array( 'table', 'view' ) as $type ) { if ( empty( $groups[ $type ] ) ) { continue; } $sql = 'DROP ' . ( 'view' === $type ? 'VIEW' : 'TABLE' ) . ' IF EXISTS ' . implode( ', ', array_map( array( __CLASS__, 'quote' ), $groups[ $type ] ) ); if ( false === self::wpdb()->query( $sql ) ) { return false; } } return true; }

	private static function check_site_identity( $wpdb, $manifest, $map ) {
		$options = (string) $wpdb->prefix . 'options';
		if ( ! isset( $map[ $options ] ) ) { return new WP_Error( 'wpcmcp_restore_identity_missing', 'The backup does not contain the site options table.', array( 'status' => 409 ) ); }
		$home = $wpdb->get_var( 'SELECT option_value FROM ' . self::quote( $map[ $options ]['temp'] ) . " WHERE option_name='home' LIMIT 1" );
		$site = $wpdb->get_var( 'SELECT option_value FROM ' . self::quote( $map[ $options ]['temp'] ) . " WHERE option_name='siteurl' LIMIT 1" );
		if ( ! is_string( $home ) || ! is_string( $site ) || ! self::same_site_url( $home, home_url( '/' ) ) || ! self::same_site_url( $site, site_url( '/' ) ) ) {
			return new WP_Error( 'wpcmcp_restore_site_mismatch', 'The backup home and site URLs do not match this site.', array( 'status' => 409 ) );
		}
		return true;
	}

	private static function site_health( $manifest, $wpdb ) {
		if ( ! $wpdb->get_var( 'SELECT 1' ) ) { return false; }
		$prefix = (string) $wpdb->prefix . 'options';
		$home = $wpdb->get_var( 'SELECT option_value FROM ' . self::quote( $prefix ) . " WHERE option_name='home' LIMIT 1" );
		$site = $wpdb->get_var( 'SELECT option_value FROM ' . self::quote( $prefix ) . " WHERE option_name='siteurl' LIMIT 1" );
		return is_string( $home ) && is_string( $site ) && self::same_site_url( $home, home_url( '/' ) ) && self::same_site_url( $site, site_url( '/' ) );
	}

	private static function copy_audit_and_checkpoints( $map ) {
		$wpdb = self::wpdb();
		$posts = $wpdb->prefix . 'posts'; $meta = $wpdb->prefix . 'postmeta';
		if ( ! isset( $map[ $posts ], $map[ $meta ] ) ) { return true; }
		$old_posts = $wpdb->get_results( 'SELECT * FROM ' . self::quote( $map[ $posts ]['old'] ) . " WHERE post_type IN ('wpcmcp_audit','wpcmcp_state_cp')", 'ARRAY_A' );
		if ( ! is_array( $old_posts ) ) { return false; }
		foreach ( $old_posts as $row ) {
			$old_id = (int) $row['ID']; unset( $row['ID'] );
			$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM ' . self::quote( $map[ $posts ]['live'] ) . ' WHERE post_type=%s AND post_content=%s AND post_date_gmt=%s LIMIT 1', $row['post_type'], $row['post_content'], $row['post_date_gmt'] ) );
			$new_id = $existing ? (int) $existing : 0;
			if ( ! $new_id ) {
				if ( false === $wpdb->insert( $map[ $posts ]['live'], $row ) ) { return false; }
				$new_id = (int) $wpdb->insert_id;
			}
			if ( 'wpcmcp_state_cp' !== $row['post_type'] || $existing ) { continue; }
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM ' . self::quote( $map[ $meta ]['old'] ) . ' WHERE post_id=%d', $old_id ), 'ARRAY_A' );
			if ( ! is_array( $rows ) ) { return false; }
			foreach ( $rows as $meta_row ) { if ( false === $wpdb->insert( $map[ $meta ]['live'], array( 'post_id' => $new_id, 'meta_key' => $meta_row['meta_key'], 'meta_value' => $meta_row['meta_value'] ) ) ) { return false; } }
		}
		return true;
	}

	private static function stage_files( $backup_dir, $root, $files, $parts, $nonce, &$state, $state_path ) {
		$staged = array(); $records = array();
		foreach ( $files['records'] as $record ) {
			$path = $backup_dir . DIRECTORY_SEPARATOR . $record['file'];
			$raw = @file_get_contents( $path ); $unit = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( ! is_array( $unit ) || ! isset( $unit['part'], $unit['archive'], $unit['entries'] ) || ! in_array( $unit['part'], $parts, true ) ) { continue; }
			$records[] = $unit;
		}
		foreach ( $parts as $part ) {
			$target = self::part_target( $part );
			if ( is_wp_error( $target ) || is_link( $target ) ) { self::remove_staged_files( $staged ); return is_wp_error( $target ) ? $target : new WP_Error( 'wpcmcp_restore_path_unsafe', 'A selected file part is a link and cannot be safely restored.', array( 'status' => 409 ) ); }
			$parent = realpath( dirname( $target ) );
			if ( false === $parent || ! is_dir( $parent ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_path_unsafe', 'A selected file part parent folder is unavailable.', array( 'status' => 500 ) ); }
			$stage = $parent . DIRECTORY_SEPARATOR . '.wpcmcp-stage-' . $nonce . '-' . $part;
			$old   = $parent . DIRECTORY_SEPARATOR . '.wpcmcp-old-' . $nonce . '-' . $part;
			if ( file_exists( $stage ) || file_exists( $old ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_stage_failed', 'A private file staging folder could not be created.', array( 'status' => 500 ) ); }
			$staged[ $part ] = array( 'target' => $target, 'stage' => $stage, 'old' => $old, 'was_present' => file_exists( $target ) );
			$state['files_map'] = $staged;
			if ( ! self::write_state( $state_path, $state ) || ! @mkdir( $stage, 0700 ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_stage_failed', 'A private file staging folder could not be created.', array( 'status' => 500 ) ); }
		}
		foreach ( $files['archives'] as $archive ) {
			if ( ! in_array( $archive['part'], $parts, true ) ) { continue; }
			$archive_path = $backup_dir . DIRECTORY_SEPARATOR . $archive['file'];
			$expected = array();
			foreach ( $records as $unit ) { if ( $unit['archive'] === $archive['file'] ) { foreach ( $unit['entries'] as $e ) { if ( isset( $expected[ $e['name'] ] ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'A unit record contains duplicate paths.', array( 'status' => 400 ) ); } $expected[ $e['name'] ] = (int) $e['bytes']; } } }
			$members = self::zip_members( $archive_path );
			if ( is_wp_error( $members ) || ! self::same_string_set( array_keys( $members ), array_keys( $expected ) ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'An archive contains an unsafe or unexpected entry.', array( 'status' => 400 ) ); }
			foreach ( array_keys( $members ) as $member ) {
				if ( (int) $members[ $member ] !== (int) $expected[ $member ] ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'An archive member size did not match its unit record.', array( 'status' => 400 ) ); }
				if ( ! self::safe_member( $member, $archive['part'] ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'An archive contains an unsafe path.', array( 'status' => 400 ) ); }
			}
			if ( ! function_exists( 'WP_Filesystem' ) || ! function_exists( 'unzip_file' ) ) {
				$admin_file = ABSPATH . 'wp-admin/includes/file.php'; if ( is_file( $admin_file ) ) { require_once $admin_file; }
			}
			if ( ! function_exists( 'WP_Filesystem' ) || ! function_exists( 'unzip_file' ) || ! WP_Filesystem() ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_filesystem_unavailable', 'WordPress could not initialize its filesystem for extraction.', array( 'status' => 500 ) ); }
			$part_stage = $staged[ $archive['part'] ]['stage'];
			$unzip = unzip_file( $archive_path, $part_stage );
			if ( is_wp_error( $unzip ) || true !== $unzip ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'A verified archive could not be extracted safely.', array( 'status' => 500 ) ); }
		}
		foreach ( $parts as $part ) {
			$rooted = $staged[ $part ]['stage'] . DIRECTORY_SEPARATOR . $part;
			if ( is_dir( $rooted ) ) {
				$normalized = $staged[ $part ]['stage'] . '.content';
				if ( file_exists( $normalized ) || ! @rename( $rooted, $normalized ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'An archive part folder could not be staged safely.', array( 'status' => 500 ) ); }
				self::remove_tree( $staged[ $part ]['stage'] );
				if ( ! @rename( $normalized, $staged[ $part ]['stage'] ) ) { self::remove_tree( $normalized ); self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'An archive part folder could not be normalized.', array( 'status' => 500 ) ); }
			}
		}
		if ( isset( $staged['config'] ) ) {
			$config_stage = $staged['config']['stage'] . DIRECTORY_SEPARATOR . 'wp-config.php';
			$config_file = dirname( $staged['config']['target'] ) . DIRECTORY_SEPARATOR . '.wpcmcp-stage-' . $nonce . '-config.php';
			if ( ! is_file( $config_stage ) || ! @rename( $config_stage, $config_file ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'The staged configuration file is missing or could not be secured.', array( 'status' => 500 ) ); }
			self::remove_tree( $staged['config']['stage'] );
			$staged['config']['stage'] = $config_file;
		}
		if ( isset( $staged['uploads'] ) && self::path_within( $root, $staged['uploads']['target'] ) && self::path_cmp( $root ) !== self::path_cmp( $staged['uploads']['target'] ) ) {
			$staged['uploads']['preserve_root'] = $root;
			$staged['uploads']['preserve_name'] = basename( $root );
		}
		foreach ( $records as $unit ) {
			foreach ( $unit['entries'] as $entry ) {
				if ( ! isset( $entry['name'], $entry['bytes'] ) || ! self::safe_member( $entry['name'], $unit['part'] ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'A unit record contains an unsafe path.', array( 'status' => 500 ) ); }
				$file = 'config' === $unit['part'] ? $staged['config']['stage'] : $staged[ $unit['part'] ]['stage'] . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, substr( $entry['name'], strlen( $unit['part'] ) + 1 ) );
				if ( ! is_file( $file ) || (int) @filesize( $file ) !== (int) $entry['bytes'] ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'An extracted file did not match its verified entry size.', array( 'status' => 500 ) ); }
			}
		}
		return $staged;
	}

	private static function swap_files( $maps, $root, &$state, $path ) {
		foreach ( $maps as $part => $m ) {
			$state['moving_part'] = $part; if ( ! self::write_state( $path, $state ) ) { return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not update the file restore journal.', array( 'status' => 500 ) ); }
			if ( isset( $m['preserve_root'] ) ) {
				$maps[ $part ]['old_names'] = self::directory_children( $m['target'], $m['preserve_name'] );
				$maps[ $part ]['new_names'] = self::directory_children( $m['stage'], '' );
				$state['files_map'] = $maps;
				if ( ! self::write_state( $path, $state ) || ! self::swap_upload_children( $maps[ $part ] ) ) { return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'The uploads folder could not be swapped safely.', array( 'status' => 500 ) ); }
				$state['files_done'][] = $part;
				if ( ! self::write_state( $path, $state ) ) { return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record a completed uploads swap.', array( 'status' => 500 ) ); }
				continue;
			}
			if ( $m['was_present'] && ! @rename( $m['target'], $m['old'] ) ) { return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'A live file folder could not be moved to its rollback location.', array( 'status' => 500 ) ); }
			if ( ! @rename( $m['stage'], $m['target'] ) ) {
				if ( $m['was_present'] ) { @rename( $m['old'], $m['target'] ); }
				return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'A staged file folder could not replace the live folder.', array( 'status' => 500 ) );
			}
			$state['files_done'][] = $part; if ( ! self::write_state( $path, $state ) ) { return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record a completed file swap.', array( 'status' => 500 ) ); }
		}
		return true;
	}

	private static function rollback_files( $maps ) {
		$ok = true;
		foreach ( array_reverse( (array) $maps, true ) as $m ) {
			if ( isset( $m['preserve_root'] ) ) {
				$old_names = isset( $m['old_names'] ) && is_array( $m['old_names'] ) ? $m['old_names'] : array();
				$new_names = isset( $m['new_names'] ) && is_array( $m['new_names'] ) ? $m['new_names'] : array();
				foreach ( $new_names as $name ) { $target_item = $m['target'] . DIRECTORY_SEPARATOR . $name; if ( ! in_array( $name, $old_names, true ) && ( file_exists( $target_item ) || is_link( $target_item ) ) ) { self::remove_tree( $target_item ); if ( file_exists( $target_item ) || is_link( $target_item ) ) { $ok = false; } } }
				foreach ( $old_names as $name ) {
					$old_item = $m['old'] . DIRECTORY_SEPARATOR . $name; $target_item = $m['target'] . DIRECTORY_SEPARATOR . $name;
					if ( file_exists( $old_item ) || is_link( $old_item ) ) {
						if ( file_exists( $target_item ) || is_link( $target_item ) ) { self::remove_tree( $target_item ); }
						if ( file_exists( $target_item ) || is_link( $target_item ) || ! @rename( $old_item, $target_item ) ) { $ok = false; }
					} elseif ( ! file_exists( $target_item ) && ! is_link( $target_item ) ) { $ok = false; }
				}
				if ( empty( $m['was_present'] ) && is_dir( $m['target'] ) && ! @rmdir( $m['target'] ) && is_dir( $m['target'] ) ) { $ok = false; }
				self::remove_tree( $m['old'] );
				if ( file_exists( $m['old'] ) || is_link( $m['old'] ) ) { $ok = false; }
				continue;
			}
			if ( file_exists( $m['old'] ) || is_link( $m['old'] ) ) {
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) { self::remove_tree( $m['target'] ); }
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) || ! @rename( $m['old'], $m['target'] ) ) { $ok = false; }
			} elseif ( empty( $m['was_present'] ) && ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) ) {
				self::remove_tree( $m['target'] );
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) { $ok = false; }
			} elseif ( ! empty( $m['was_present'] ) && ! file_exists( $m['target'] ) && ! is_link( $m['target'] ) ) { $ok = false; }
		}
		return $ok;
	}

	private static function cleanup_old_files( $maps ) { $ok = true; foreach ( (array) $maps as $m ) { foreach ( array( $m['old'], $m['stage'] ) as $path ) { if ( file_exists( $path ) || is_link( $path ) ) { self::remove_tree( $path ); } if ( file_exists( $path ) || is_link( $path ) ) { $ok = false; } } } return $ok; }
	private static function directory_children( $dir, $skip ) { $out = array(); foreach ( @scandir( $dir ) ?: array() as $name ) { if ( '.' !== $name && '..' !== $name && $name !== $skip ) { $out[] = $name; } } return $out; }
	private static function swap_upload_children( $m ) {
		if ( ! is_dir( $m['target'] ) && ! @mkdir( $m['target'], 0755, true ) ) { return false; }
		if ( ! is_dir( $m['old'] ) && ! @mkdir( $m['old'], 0700 ) ) { return false; }
		foreach ( $m['old_names'] as $name ) { if ( ! @rename( $m['target'] . DIRECTORY_SEPARATOR . $name, $m['old'] . DIRECTORY_SEPARATOR . $name ) ) { return false; } }
		foreach ( $m['new_names'] as $name ) { if ( ! @rename( $m['stage'] . DIRECTORY_SEPARATOR . $name, $m['target'] . DIRECTORY_SEPARATOR . $name ) ) { return false; } }
		return true;
	}
	private static function remove_staged_files( $maps ) { foreach ( (array) $maps as $m ) { if ( file_exists( $m['stage'] ) ) { self::remove_tree( $m['stage'] ); } } }

	private static function zip_members( $path ) {
		$h = @fopen( $path, 'rb' ); if ( ! $h ) { return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive could not be opened.', array( 'status' => 500 ) ); }
		$size = @filesize( $path ); if ( ! is_int( $size ) || $size < 22 ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive is too short.', array( 'status' => 500 ) ); }
		fseek( $h, max( 0, $size - 65557 ) ); $tail = (string) fread( $h, min( $size, 65557 ) ); $end = strrpos( $tail, "PK\x05\x06" );
		if ( false === $end || strlen( $tail ) < $end + 22 ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive end record is missing.', array( 'status' => 500 ) ); }
		$eocd = unpack( 'vdisk/vcddisk/vdiskentries/ventries/Vcdsize/Vcdoffset/vcomment', substr( $tail, $end + 4, 18 ) );
		if ( ! $eocd || (int) $eocd['entries'] > 2000 || 0xffffffff === (int) $eocd['cdoffset'] ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive directory size is unsupported.', array( 'status' => 500 ) ); }
		fseek( $h, (int) $eocd['cdoffset'] ); $members = array();
		for ( $i = 0; $i < (int) $eocd['entries']; $i++ ) {
			$head = fread( $h, 46 ); if ( false === $head || 46 !== strlen( $head ) || "PK\x01\x02" !== substr( $head, 0, 4 ) ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive directory is malformed.', array( 'status' => 500 ) ); }
			$u = unpack( 'vname/vextra/vcomment/vdisk/vinternal/Vexternal', substr( $head, 28, 14 ) ); $name = fread( $h, (int) $u['name'] );
			if ( false === $name || strlen( $name ) !== (int) $u['name'] ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'Archive member name is truncated.', array( 'status' => 500 ) ); }
			$mode = (int) ( (int) $u['external'] >> 16 );
			if ( 0120000 === ( $mode & 0170000 ) || substr( $name, -1 ) === '/' ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'Links and folder entries are not restored.', array( 'status' => 400 ) ); }
			$usize = unpack( 'V', substr( $head, 24, 4 ) );
			if ( ! $usize || (int) $usize[1] > self::MAX_ENTRY ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'An archive member exceeds the supported size.', array( 'status' => 400 ) ); }
			fseek( $h, (int) $u['extra'] + (int) $u['comment'], SEEK_CUR );
			if ( isset( $members[ $name ] ) ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'The archive contains duplicate member names.', array( 'status' => 400 ) ); }
			$members[ $name ] = (int) $usize[1];
		}
		fclose( $h ); return $members;
	}

	private static function safe_member( $name, $part ) {
		if ( ! is_string( $name ) || '' === $name || false !== strpos( $name, "\0" ) || false !== strpos( $name, '\\' ) || false !== strpos( $name, ':' ) || '/' === substr( $name, 0, 1 ) || 0 !== strpos( $name, $part . '/' ) ) { return false; }
		foreach ( explode( '/', $name ) as $chunk ) { if ( '' === $chunk || '.' === $chunk || '..' === $chunk ) { return false; } }
		return true;
	}

	private static function safe_child_name( $name ) { return is_string( $name ) && '' !== $name && '.' !== $name && '..' !== $name && false === strpos( $name, "\0" ) && false === strpos( $name, '/' ) && false === strpos( $name, '\\' ) && false === strpos( $name, ':' ) && basename( $name ) === $name; }
	private static function valid_child_names( $names ) { if ( ! is_array( $names ) ) { return false; } $seen = array(); foreach ( $names as $name ) { if ( ! self::safe_child_name( $name ) || isset( $seen[ $name ] ) ) { return false; } $seen[ $name ] = true; } return true; }

	private static function selected_parts_exist( $files, $parts ) { foreach ( $parts as $part ) { $found = false; foreach ( $files['archives'] as $a ) { if ( $part === $a['part'] ) { $found = true; break; } } if ( ! $found && in_array( $part, $files['parts'], true ) ) { continue; } if ( ! $found && ! in_array( $part, $files['parts'], true ) ) { return false; } } return true; }
	private static function same_string_set( $a, $b ) { sort( $a ); sort( $b ); return $a === $b; }

	private static function read_files_manifest( $dir, $manifest ) {
		if ( empty( $manifest['files']['archives'] ) || ! isset( $manifest['files']['records'] ) || empty( $manifest['files']['complete'] ) ) { return new WP_Error( 'wpcmcp_restore_files_invalid', 'The backup does not contain a complete verified file backup.', array( 'status' => 409 ) ); }
		return $manifest['files'];
	}

	private static function read_manifest( $dir ) {
		$path = $dir . DIRECTORY_SEPARATOR . 'manifest.json'; $raw = is_file( $path ) && ! is_link( $path ) ? @file_get_contents( $path ) : false;
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || empty( $data['tables'] ) || ! is_array( $data['tables'] ) ) { return new WP_Error( 'wpcmcp_restore_manifest_invalid', 'The backup manifest is invalid.', array( 'status' => 500 ) ); }
		return $data;
	}

	private static function read_state( $path ) { $raw = is_file( $path ) && ! is_link( $path ) ? @file_get_contents( $path ) : false; if ( false === $raw ) { return null; } $v = json_decode( $raw, true ); return is_array( $v ) && isset( $v['phase'], $v['backup_id'], $v['parts'] ) ? $v : new WP_Error( 'wpcmcp_restore_journal_corrupt', 'The restore journal is invalid; use recovery before restoring again.', array( 'status' => 500 ) ); }
	private static function reset_safe_state( &$state, $path ) { $state['phase'] = 'ready'; foreach ( array( 'swap_map', 'files_map', 'stage_root', 'moving_part', 'files_done', 'row_counts_before', 'row_counts_target' ) as $key ) { unset( $state[ $key ] ); } self::write_state( $path, $state ); }
	private static function write_state( $path, $state ) { $json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES ); if ( ! is_string( $json ) ) { return false; } $tmp = $path . '.tmp.' . bin2hex( random_bytes( 4 ) ); if ( false === @file_put_contents( $tmp, $json, LOCK_EX ) || ! @chmod( $tmp, 0600 ) || ! @rename( $tmp, $path ) ) { @unlink( $tmp ); return false; } return true; }

	private static function table_names( $prefix ) { $wpdb = self::wpdb(); $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), 'ARRAY_A' ); if ( ! is_array( $rows ) ) { return new WP_Error( 'wpcmcp_restore_table_list_failed', 'The current site tables could not be listed.', array( 'status' => 500 ) ); } $out = array(); foreach ( $rows as $row ) { if ( isset( $row['Name'] ) && 0 === strpos( (string) $row['Name'], $prefix ) ) { $out[] = (string) $row['Name']; } } return $out; }
	private static function table_types( $prefix ) { $wpdb = self::wpdb(); $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), 'ARRAY_A' ); $out = array(); foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( isset( $row['Name'] ) && 0 === strpos( (string) $row['Name'], $prefix ) ) { $out[ $row['Name'] ] = isset( $row['Comment'] ) && 'VIEW' === strtoupper( (string) $row['Comment'] ) ? 'view' : 'table'; } } return $out; }
	private static function counts_for_prefix( $prefix ) { $names = self::table_names( $prefix ); return is_wp_error( $names ) ? $names : self::counts_for_names( $names ); }
	private static function counts_for_names( $names ) { $out = array(); foreach ( $names as $name ) { $n = self::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . self::quote( $name ) ); if ( ! is_numeric( $n ) ) { return new WP_Error( 'wpcmcp_restore_count_failed', 'A table row count could not be read.', array( 'status' => 500 ) ); } $out[ $name ] = (int) $n; } ksort( $out ); return $out; }
	private static function counts_match( $a, $b, $prefix ) { foreach ( $a as $name => $count ) { if ( ! isset( $b[ $name ] ) ) { return false; } $merged = in_array( $name, array( $prefix . 'posts', $prefix . 'postmeta' ), true ); if ( $merged ? (int) $b[ $name ] < (int) $count : (int) $b[ $name ] !== (int) $count ) { return false; } } return true; }
	private static function rewrite_identifiers( $sql, $map ) { uasort( $map, static function ( $a, $b ) { return strlen( $b['live'] ) - strlen( $a['live'] ); } ); foreach ( $map as $entry ) { $sql = str_replace( self::quote( $entry['live'] ), self::quote( $entry['temp'] ), $sql ); } return $sql; }
	private static function quote( $name ) { if ( ! is_string( $name ) && ! is_numeric( $name ) ) { return '`invalid`'; } $name = (string) $name; if ( '' === $name || strlen( $name ) > 64 || false !== strpos( $name, "\0" ) || ! preg_match( '/\A[A-Za-z0-9_$-]+\z/', $name ) ) { return '`invalid`'; } return '`' . $name . '`'; }
	private static function requested_parts( $input ) { if ( ! isset( $input['parts'] ) ) { return self::PARTS; } if ( ! is_array( $input['parts'] ) || ! $input['parts'] ) { return new WP_Error( 'wpcmcp_restore_parts_invalid', 'Choose at least one file part to restore.', array( 'status' => 400 ) ); } foreach ( $input['parts'] as $p ) { if ( ! is_string( $p ) || ! in_array( $p, self::PARTS, true ) ) { return new WP_Error( 'wpcmcp_restore_parts_invalid', 'A selected file part is invalid.', array( 'status' => 400 ) ); } } return array_values( array_filter( self::PARTS, static function ( $p ) use ( $input ) { return in_array( $p, $input['parts'], true ); } ) ); }
	private static function same_site_url( $a, $b ) { $pa = wp_parse_url( $a ); $pb = wp_parse_url( $b ); if ( ! is_array( $pa ) || ! is_array( $pb ) || ! isset( $pa['scheme'], $pa['host'], $pb['scheme'], $pb['host'] ) ) { return false; } return strtolower( $pa['scheme'] ) === strtolower( $pb['scheme'] ) && strtolower( $pa['host'] ) === strtolower( $pb['host'] ) && (int) ( $pa['port'] ?? 0 ) === (int) ( $pb['port'] ?? 0 ) && rtrim( (string) ( $pa['path'] ?? '' ), '/' ) === rtrim( (string) ( $pb['path'] ?? '' ), '/' ) && empty( $pa['user'] ) && empty( $pa['pass'] ) && empty( $pb['user'] ) && empty( $pb['pass'] ); }
	private static function site_host() { $parts = wp_parse_url( home_url( '/' ) ); return is_array( $parts ) && isset( $parts['host'] ) ? (string) $parts['host'] : ''; }
	private static function part_target( $part ) { if ( 'plugins' === $part ) { return defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins'; } if ( 'themes' === $part ) { return function_exists( 'get_theme_root' ) ? get_theme_root() : WP_CONTENT_DIR . '/themes'; } if ( 'mu-plugins' === $part ) { return defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins'; } if ( 'uploads' === $part ) { $u = wp_upload_dir(); return ! empty( $u['basedir'] ) ? $u['basedir'] : new WP_Error( 'wpcmcp_restore_path_unsafe', 'The uploads folder is unavailable.', array( 'status' => 500 ) ); } if ( 'config' === $part ) { $config = ABSPATH . 'wp-config.php'; return is_file( $config ) ? $config : dirname( ABSPATH ) . '/wp-config.php'; } return new WP_Error( 'wpcmcp_restore_path_unsafe', 'Unknown file part.', array( 'status' => 400 ) ); }

	private static function storage_root() {
		if ( defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) && '' !== trim( WPCMCP_BACKUP_DIR ) ) { $root = rtrim( trim( WPCMCP_BACKUP_DIR ), '/\\' ); if ( ! self::absolute_path( $root ) || self::inside_site( $root ) || ( realpath( $root ) && self::inside_site( realpath( $root ) ) ) ) { return new WP_Error( 'wpcmcp_restore_storage_unsafe', 'Backup storage must be an absolute folder outside the web root.', array( 'status' => 500 ) ); } }
		else { $u = wp_upload_dir(); $folder = get_option( 'wpcmcp_backup_folder', '' ); if ( empty( $u['basedir'] ) || ! preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', (string) $folder ) ) { return new WP_Error( 'wpcmcp_restore_storage_missing', 'The protected backup folder is unavailable.', array( 'status' => 500 ) ); } $root = rtrim( $u['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder; }
		return is_dir( $root ) && ! is_link( $root ) ? $root : new WP_Error( 'wpcmcp_restore_storage_missing', 'The protected backup folder is unavailable.', array( 'status' => 500 ) );
	}
	private static function expected_storage_root() { if ( defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) && '' !== trim( WPCMCP_BACKUP_DIR ) ) { return rtrim( trim( WPCMCP_BACKUP_DIR ), '/\\' ); } $u = wp_upload_dir(); $folder = get_option( 'wpcmcp_backup_folder', '' ); return ! empty( $u['basedir'] ) && preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', (string) $folder ) ? rtrim( $u['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder : ''; }
	private static function work_root() {
		$base = function_exists( 'sys_get_temp_dir' ) ? sys_get_temp_dir() : '';
		if ( '' === $base || ! self::absolute_path( $base ) || self::inside_site( $base ) ) { return new WP_Error( 'wpcmcp_restore_work_dir_unsafe', 'A private restore journal folder outside the site is unavailable.', array( 'status' => 500 ) ); }
		$path = rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-restore-' . substr( hash( 'sha256', (string) ABSPATH ), 0, 20 );
		if ( ! is_dir( $path ) && ! @mkdir( $path, 0700 ) ) { return new WP_Error( 'wpcmcp_restore_work_dir_unavailable', 'A private restore journal folder could not be created.', array( 'status' => 500 ) ); }
		$real = realpath( $path );
		if ( is_link( $path ) || ! is_dir( $path ) || false === $real || self::inside_site( $real ) ) { return new WP_Error( 'wpcmcp_restore_work_dir_unsafe', 'The private restore journal folder is unsafe.', array( 'status' => 500 ) ); }
		@chmod( $path, 0700 ); return $path;
	}
	private static function path_within( $child, $parent ) { $c = self::path_cmp( $child ); $p = self::path_cmp( $parent ); return '' !== $p && ( $c === $p || 0 === strpos( $c . '/', $p . '/' ) ); }
	private static function safe_directory( $dir, $root ) { $rr = realpath( $root ); $rd = realpath( $dir ); return ! is_link( $dir ) && false !== $rr && false !== $rd && is_dir( $rd ) && self::path_cmp( dirname( $rd ) ) === self::path_cmp( $rr ); }
	private static function path_cmp( $p ) { $p = str_replace( '\\', '/', rtrim( (string) $p, '/\\' ) ); return '\\' === DIRECTORY_SEPARATOR ? strtolower( $p ) : $p; }
	private static function absolute_path( $p ) { return 1 === preg_match( '#\A(?:/|\\\\|[A-Za-z]:[/\\\\])#', (string) $p ); }
	private static function inside_site( $p ) { $roots = array( ABSPATH, WP_CONTENT_DIR ); if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && '' !== (string) $_SERVER['DOCUMENT_ROOT'] ) { $roots[] = (string) $_SERVER['DOCUMENT_ROOT']; } $upload = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array(); if ( ! empty( $upload['basedir'] ) ) { $roots[] = $upload['basedir']; } foreach ( $roots as $root ) { foreach ( array( $root, realpath( $root ) ) as $form ) { if ( false !== $form && '' !== $form && 0 === strpos( self::path_cmp( $p ) . '/', self::path_cmp( $form ) . '/' ) ) { return true; } } } return false; }
	private static function maintenance( $on ) { $file = ABSPATH . '.maintenance'; if ( $on ) { if ( file_exists( $file ) || false === ( $handle = @fopen( $file, 'x' ) ) ) { return false; } $ok = false !== @fwrite( $handle, '<?php $upgrading = ' . time() . ';' ); fclose( $handle ); @chmod( $file, 0600 ); if ( ! $ok ) { @unlink( $file ); return false; } return is_file( $file ); } if ( is_file( $file ) ) { return @unlink( $file ); } return true; }
	private static function remove_tree( $path ) { if ( ! is_string( $path ) || '' === $path ) { return; } if ( is_dir( $path ) && ! is_link( $path ) ) { foreach ( @scandir( $path ) ?: array() as $n ) { if ( '.' !== $n && '..' !== $n ) { self::remove_tree( $path . DIRECTORY_SEPARATOR . $n ); } } @rmdir( $path ); } else { @unlink( $path ); } }
	private static function response( $status, $id, $state, $before_count, $after_count, $before, $after ) { return array( 'status' => $status, 'backup_id' => $id, 'protection_backup_id' => (string) ( $state['protection_backup_id'] ?? '' ), 'tables_before' => (int) $before_count, 'tables_after' => (int) $after_count, 'row_counts_before' => (object) $before, 'row_counts_after' => (object) $after, 'recovery_command' => "wp eval 'WPCMCP_Backup_Restore::recover();'", 'data_loss_notice' => 'Everything written after the selected backup, including orders, form entries and comments, is lost.' ); }
	private static function wpdb() { return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null; }
}
