<?php

defined( 'ABSPATH' ) || exit;

/**
 * Full database and selected file restore from a verified backup.
 *
 * RENAME TABLE is DDL and commits implicitly on MariaDB. The restore therefore writes a file journal before the swap,
 * keeps the old tables and folders through the health check, and exposes recover() for a process killed between steps.
 * The journal and a recovery script that needs no loaded plugin are in the protected backup folder, which no restore moves.
 */
final class WPCMCP_Backup_Restore {
	const CAPABILITY = 'wpcmcp_manage_backups';
	const PARTS      = array( 'plugins', 'themes', 'mu-plugins', 'uploads', 'config' );
	const RESTORE_ID = '/\A[a-f0-9]{16,32}\z/';
	const MAX_ENTRY  = 2147483648;
	const JOURNAL    = '/\A\.restore-[a-f0-9]{16,32}\.json\z/';
	/* Seconds. The safety backup must be the present state, so an old one or one that nobody continued is made again. */
	const PROTECTION_MAX_AGE = 900;
	const PROTECTION_IDLE    = 1800;
	/* The audit log and every kind of checkpoint (the same list as in module "audit-read"). */
	const CARRIED_TYPES   = array( 'wpcmcp_audit', 'wpcmcp_state_cp', 'wpcmcp_content_cp', 'wpcmcp_code_cp', 'wpcmcp_checkpoint', 'wpcmcp_seo_ckpt', 'wpcmcp_redir_cp' );
	/* What this site knows about its backups. Without it the safety backup could not be found or verified after the restore. */
	const CARRIED_OPTIONS = array( 'wpcmcp_backup_', 'wpcmcp_files_job_' );
	/* Removed from the restored database: a token that was revoked after the backup would work again. */
	const DROPPED_OPTIONS = array( 'wpcmcp_oauth_token_', 'wpcmcp_oauth_code_', 'wpcmcp_oauth_refresh_', 'wpcmcp_oauth_family_', 'wpcmcp_oauth_families' );

	public static function abilities() {
		return array(
			array(
				'name'        => 'backup-restore',
				'label'       => 'Restore Backup',
				'description' => 'Restore every database table and the selected file parts from a verified backup. First makes and verifies a full backup of the current site. This replaces current data; everything written after the selected backup, including orders, form entries and comments, is lost. Requires confirm=true, the exact current site host in confirm_text, wpcmcp_manage_backups and manage_options. A restore may take several calls; repeat with the same backup_id and parts while status is protecting. If the connection breaks, look for backup-restore in the audit log before calling again. All OAuth clients must connect again afterwards.',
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
						'http_check'           => array( 'type' => 'string', 'description' => 'passed, or unavailable when the site could not load its own front page; then look at the site yourself.' ),
						'cleanup_pending'      => array( 'type' => 'boolean', 'description' => 'The site is restored, but previous tables or folders are still there. Run recovery_command.' ),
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
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return new WP_Error( 'wpcmcp_restore_multisite', 'A network of sites shares its files and user tables, so one site of it cannot be restored here.', array( 'status' => 409 ) );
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
		$live = self::table_names( (string) $wpdb->prefix );
		if ( is_wp_error( $live ) ) { return $live; }
		if ( self::has_other_site( array_merge( $live, array_map( 'strval', array_keys( $manifest['tables'] ) ) ), (string) $wpdb->prefix ) ) {
			return new WP_Error( 'wpcmcp_restore_shared_prefix', 'Another site has its tables under a prefix that starts with the prefix of this site. A restore would replace that site too.', array( 'status' => 409 ) );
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
		$state_path = $root . DIRECTORY_SEPARATOR . '.restore-' . $id . '.json';
		$lock       = @fopen( $state_path . '.lock', 'c' );
		if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) { fclose( $lock ); }
			return new WP_Error( 'wpcmcp_restore_busy', 'A restore for this backup is already running.', array( 'status' => 409 ) );
		}
		try {
			$state = self::read_state( $state_path );
			if ( is_wp_error( $state ) ) { return $state; }
			if ( ( $state && ! in_array( $state['phase'], array( 'protecting', 'ready' ), true ) ) || self::other_unfinished( $root, $state_path ) ) {
				return new WP_Error( 'wpcmcp_restore_recovery_needed', 'A previous restore did not finish. Run the documented recovery command before retrying.', array( 'status' => 409 ) );
			}
			if ( ! $state ) {
				$state = array( 'version' => 2, 'backup_id' => $id, 'phase' => 'protecting', 'protection_backup_id' => '', 'manifest_sha256' => (string) @hash_file( 'sha256', $dir . DIRECTORY_SEPARATOR . 'manifest.json' ), 'created_at' => gmdate( 'c' ) );
			} elseif ( 'ready' === $state['phase'] ? ! self::protection_is_present( $state ) : time() - (int) ( $state['touched_at'] ?? 0 ) > self::PROTECTION_IDLE ) {
				$state['phase']                = 'protecting';
				$state['protection_backup_id'] = '';
			}
			// Nothing has been changed yet, and the safety backup always has all parts, so other parts may be chosen.
			$state['parts']      = $parts;
			$state['touched_at'] = time();
			if ( ! self::write_state( $state_path, $state ) ) {
				return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record restore progress safely.', array( 'status' => 500 ) );
			}
			if ( 'protecting' === $state['phase'] ) {
				$protected = self::advance_protection_backup( $state, $state_path );
				if ( is_wp_error( $protected ) ) {
					// Otherwise every later call would meet the same broken backup.
					$state['protection_backup_id'] = '';
					self::write_state( $state_path, $state );
					return $protected;
				}
				if ( ! $protected ) {
					return self::response( 'protecting', $id, $state, 0, 0, array(), array() );
				}
				$state['phase']        = 'ready';
				$state['protected_at'] = time();
				if ( ! self::write_state( $state_path, $state ) ) {
					return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record verified restore protection backup.', array( 'status' => 500 ) );
				}
			}
			if ( is_file( ABSPATH . '.maintenance' ) ) {
				return new WP_Error( 'wpcmcp_restore_maintenance_active', 'The site is already in maintenance mode; resolve that first.', array( 'status' => 409 ) );
			}
			$result = self::perform_restore_guarded( $id, $dir, $root, $manifest, $files, $parts, $state, $state_path );
			if ( ! is_wp_error( $result ) && empty( $result['cleanup_pending'] ) ) {
				@unlink( $state_path );
			}
			if ( ! is_file( $state_path ) || in_array( $state['phase'], array( 'protecting', 'ready' ), true ) ) {
				self::remove_recovery_script( $root );
			}
			if ( is_wp_error( $result ) && 'wpcmcp_restore_recovery_needed' !== $result->get_error_code() && class_exists( 'WPCMCP_Audit' ) ) {
				$undone = in_array( $result->get_error_code(), array( 'wpcmcp_restore_health_failed', 'wpcmcp_restore_swap_failed' ), true );
				WPCMCP_Audit::log( 'backup-restore', 'restore', 'backup', $id, null, null, $undone ? 'rolled_back' : 'failed', $result->get_error_code(), 0 );
			}
			return $result;
		} finally {
			@flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * Repair an interrupted restore. restore-recovery.php in the backup folder calls it with that folder, because a killed
	 * restore can leave the plugins folder moved away or another version of this plugin in place.
	 *
	 * @param string $root Backup folder. Empty for the one of this site.
	 * @return array|WP_Error IDs of the backups whose restore was undone or finished.
	 */
	public static function recover( $root = '' ) {
		$root = '' === $root ? self::storage_root() : $root;
		if ( is_wp_error( $root ) ) { return $root; }
		$done = array();
		foreach ( self::journals( $root ) as $path ) {
			$lock = @fopen( $path . '.lock', 'c' );
			if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) {
				if ( $lock ) { fclose( $lock ); }
				return new WP_Error( 'wpcmcp_restore_busy', 'A restore is still using its recovery journal.', array( 'status' => 409 ) );
			}
			try {
				$state = self::read_state( $path );
				if ( is_wp_error( $state ) ) { return $state; }
				if ( ! $state || empty( $state['swap_map'] ) ) { @unlink( $path ); continue; }
				if ( ! self::valid_journal( $state ) ) { return new WP_Error( 'wpcmcp_restore_journal_unsafe', 'The restore journal contains unsafe paths or table names, so nothing was changed.', array( 'status' => 500 ) ); }
				if ( 'healthy' === $state['phase'] ) {
					if ( ! self::finish_healthy_restore( $state ) ) { return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The site is restored, but the previous tables or folders could not all be removed. Check the file permissions and run the recovery command again.', array( 'status' => 500 ) ); }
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
		self::remove_recovery_script( $root );
		return $done;
	}

	/* scandir(), not glob(): glob finds nothing when the path contains "[". */
	private static function journals( $root ) {
		$out = array();
		foreach ( @scandir( $root ) ?: array() as $name ) {
			if ( preg_match( self::JOURNAL, $name ) ) { $out[] = $root . DIRECTORY_SEPARATOR . $name; }
		}
		return $out;
	}

	private static function other_unfinished( $root, $own ) {
		foreach ( self::journals( $root ) as $path ) {
			$state = $path === $own ? null : self::read_state( $path );
			if ( is_wp_error( $state ) || ( $state && ! in_array( $state['phase'], array( 'protecting', 'ready' ), true ) ) ) { return true; }
		}
		return false;
	}

	private static function write_recovery_script( $root ) {
		$class  = $root . DIRECTORY_SEPARATOR . 'restore-recovery-class.php';
		$script = "<?php\n// Finishes or undoes an interrupted restore. Run it with: wp eval-file <this file> --skip-plugins --skip-themes\n"
			. "if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) { exit; }\n"
			. "if ( ! class_exists( 'WPCMCP_Backup_Restore', false ) ) { require " . var_export( $class, true ) . "; }\n"
			. '$wpcmcp_result = WPCMCP_Backup_Restore::recover( ' . var_export( $root, true ) . " );\n"
			. "if ( is_wp_error( \$wpcmcp_result ) ) { echo 'Error: ' . \$wpcmcp_result->get_error_message() . \"\\n\"; exit( 1 ); }\n"
			. "echo \$wpcmcp_result ? 'Done: the interrupted restore of backup ' . implode( ', ', \$wpcmcp_result ) . \" was undone or finished.\\n\" : \"No unfinished restore was found.\\n\";\n";
		$own    = @file_get_contents( __FILE__ );
		foreach ( array( $class => $own, $root . DIRECTORY_SEPARATOR . 'restore-recovery.php' => $script ) as $path => $code ) {
			if ( ! is_string( $code ) || is_link( $path ) || strlen( $code ) !== @file_put_contents( $path, $code, LOCK_EX ) ) { return false; }
			@chmod( $path, 0600 );
		}
		return true;
	}

	private static function remove_recovery_script( $root ) {
		@unlink( $root . DIRECTORY_SEPARATOR . 'restore-recovery.php' );
		@unlink( $root . DIRECTORY_SEPARATOR . 'restore-recovery-class.php' );
	}

	private static function protection_is_present( $state ) {
		$id = (string) $state['protection_backup_id'];
		return '' !== $id && abs( time() - (int) ( $state['protected_at'] ?? 0 ) ) <= self::PROTECTION_MAX_AGE && ! is_wp_error( WPCMCP_Backup::verify( $id ) ) && ! is_wp_error( WPCMCP_Backup_Files::verify( $id ) );
	}

	/* wp_shop_options, wp_shop_posts and wp_shop_postmeta beside wp_options are another site (or a site of a network). */
	private static function has_other_site( $names, $prefix ) {
		$names = array_flip( $names );
		foreach ( array_keys( $names ) as $name ) {
			if ( preg_match( '/\A' . preg_quote( $prefix, '/' ) . '(.+)options\z/', (string) $name, $m ) && isset( $names[ $prefix . $m[1] . 'posts' ], $names[ $prefix . $m[1] . 'postmeta' ] ) ) { return true; }
		}
		return false;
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
		$fj     = get_option( 'wpcmcp_files_job_' . $sid, null );
		$status = is_array( $fj ) && isset( $fj['status'] ) ? $fj['status'] : '';
		// Cron can have finished it since the last call, and then create() refuses.
		$fr = true;
		if ( 'verified' !== $status ) {
			$start = in_array( $status, array( 'running', 'queued' ), true ) ? array() : array( 'parts' => self::PARTS );
			$fr    = WPCMCP_Backup_Files::create( array( 'id' => $sid, 'confirm' => true ) + $start );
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
		if ( ! self::write_recovery_script( $root ) ) { return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not write the recovery script, so nothing was changed.', array( 'status' => 500 ) ); }
		$state['phase'] = 'importing'; $state['swap_map'] = $map;
		if ( ! self::write_state( $state_path, $state ) ) { self::reset_safe_state( $state, $state_path ); return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record temporary table names before import.', array( 'status' => 500 ) ); }

		// Up to the swap, a failure only has to remove what was made beside the live site.
		$staged_files = array();
		$abandon      = static function ( $error ) use ( $map, &$staged_files, &$state, $state_path ) {
			self::remove_new_tables( $map );
			self::remove_staged_files( is_array( $staged_files ) ? $staged_files : array() );
			self::reset_safe_state( $state, $state_path );
			return $error;
		};
		$imported = self::import_tables( $dir, $manifest, $map );
		if ( is_wp_error( $imported ) ) { return $abandon( $imported ); }
		$identity = self::check_site_identity( $wpdb, $map );
		if ( is_wp_error( $identity ) ) { return $abandon( $identity ); }
		$staged_files = self::stage_files( $dir, $files, $parts, $nonce, $state, $state_path );
		if ( is_wp_error( $staged_files ) ) { return $abandon( $staged_files ); }
		$state['phase']             = 'swap_started';
		$state['files_map']         = $staged_files;
		$state['row_counts_before'] = $before;
		if ( ! self::write_state( $state_path, $state ) ) {
			return $abandon( new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not record the restore swap before changing the site.', array( 'status' => 500 ) ) );
		}
		$token = bin2hex( random_bytes( 16 ) );
		if ( ! self::maintenance_on( $token ) ) {
			return $abandon( new WP_Error( 'wpcmcp_restore_maintenance_failed', 'Maintenance mode could not be enabled, so no live tables or folders were changed.', array( 'status' => 500 ) ) );
		}
		$undo = static function ( $code, $message ) use ( &$state, $state_path ) {
			$rollback = self::rollback( $state, $state_path );
			if ( is_wp_error( $rollback ) ) { return $rollback; }
			@unlink( $state_path );
			return new WP_Error( $code, $message, array( 'status' => 500 ) );
		};
		// The default wait for a table that another request holds is a day.
		$wpdb->query( 'SET SESSION lock_wait_timeout = 30' );
		if ( ! self::swap_tables( $map, true ) ) {
			return $undo( 'wpcmcp_restore_swap_failed', 'The database table swap failed; the live tables were not replaced.' );
		}
		$state['phase'] = 'tables_swapped';
		self::write_state( $state_path, $state );
		$cache_ok = self::flush_caches();
		if ( is_wp_error( self::swap_files( $staged_files, $state, $state_path ) ) ) {
			return $undo( 'wpcmcp_restore_swap_failed', 'A file swap failed and the restore was rolled back.' );
		}
		$after   = self::counts_for_names( array_keys( $manifest['tables'] ) );
		$healthy = $cache_ok && ! is_wp_error( $after ) && self::counts_match( $imported['counts'], $after, (string) $wpdb->prefix ) && self::carry_forward( $map ) && self::flush_caches() && self::site_health( $wpdb, $identity );
		$http    = $healthy ? self::http_check( $token ) : 'failed';
		if ( 'failed' === $http ) {
			return $undo( 'wpcmcp_restore_health_failed', 'The restored site failed its health check and the previous tables and folders were restored.' );
		}
		$state['phase'] = 'healthy';
		if ( ! self::write_state( $state_path, $state ) ) {
			return $undo( 'wpcmcp_restore_swap_failed', 'The successful restore could not be recorded safely, so the previous site was restored.' );
		}
		if ( class_exists( 'WPCMCP_Audit' ) ) { WPCMCP_Audit::log( 'backup-restore', 'restore', 'backup', $id, $before, $after, 'success', '', 0 ); }
		// The site is good now. It goes online before the slow removal of the previous tables and folders.
		$cleaned = self::finish_healthy_restore( $state );
		if ( is_file( ABSPATH . '.maintenance' ) && self::maintenance_is_own() ) { return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restored site passed its health check but maintenance mode could not be removed. Run the documented recovery command.', array( 'status' => 500 ) ); }
		return self::response( 'restored', $id, $state, count( $before ), count( $manifest['tables'] ), $before, $after, $http, ! $cleaned );
	}

	/* Object cache and compiled PHP: both can still hold the other version of the site. */
	private static function flush_caches() {
		if ( function_exists( 'opcache_reset' ) ) { @opcache_reset(); }
		return ! function_exists( 'wp_cache_flush' ) || true === wp_cache_flush();
	}

	/*
	 * Loads the front page of the restored site past maintenance mode. Only the answer 500 is a crash of WordPress. No answer,
	 * a login or a maintenance page of a proxy says nothing about the restore.
	 */
	private static function http_check( $token ) {
		if ( ! function_exists( 'wp_remote_get' ) ) { return 'unavailable'; }
		$response = wp_remote_get( home_url( '/' ) . '?wpcmcp_restore_check=' . time(), array( 'timeout' => 20, 'redirection' => 3, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'headers' => array( 'X-WPCMCP-Restore' => $token ) ) );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return 500 === $code ? 'failed' : ( $code >= 200 && $code < 400 ? 'passed' : 'unavailable' );
	}


	private static function perform_restore_guarded( $id, $dir, $root, $manifest, $files, $parts, &$state, $state_path ) {
		$lock = @fopen( $root . DIRECTORY_SEPARATOR . 'backup.lock', 'c' );
		if ( ! $lock || ! @flock( $lock, LOCK_EX | LOCK_NB ) ) { if ( $lock ) { fclose( $lock ); } return new WP_Error( 'wpcmcp_restore_busy', 'Another backup operation is using the backup folder.', array( 'status' => 409 ) ); }
		try {
			// A client that gives up, or the usual time limit, must not end the process between two steps.
			if ( function_exists( 'ignore_user_abort' ) ) { @ignore_user_abort( true ); }
			if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 0 ); }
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

	private static function import_tables( $dir, $manifest, $map ) {
		$wpdb    = self::wpdb();
		$mode    = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$charset = isset( $manifest['connection_charset'] ) ? (string) $manifest['connection_charset'] : '';
		// The dump is written for these settings: ID 0 stays 0, zero dates are accepted, and tables come in any order.
		$ready = false !== $wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" ) && false !== $wpdb->query( 'SET SESSION foreign_key_checks = 0' )
			&& ( ! preg_match( '/\A[a-z0-9]+\z/', $charset ) || false !== $wpdb->query( 'SET NAMES ' . $charset ) );
		try {
			return $ready ? self::import_into( $dir, $manifest['tables'], $map ) : new WP_Error( 'wpcmcp_restore_import_failed', 'The database connection could not be prepared for the import.', array( 'status' => 500 ) );
		} finally {
			$wpdb->query( 'SET SESSION foreign_key_checks = 1' );
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', is_string( $mode ) ? $mode : '' ) );
			if ( method_exists( $wpdb, 'set_charset' ) && isset( $wpdb->dbh ) ) { $wpdb->set_charset( $wpdb->dbh ); }
		}
	}

	private static function import_into( $dir, $tables, $map ) {
		$wpdb = self::wpdb();
		$ordered = $tables;
		uasort( $ordered, static function ( $a, $b ) { return ( 'view' === ( $a['type'] ?? '' ) ? 1 : 0 ) - ( 'view' === ( $b['type'] ?? '' ) ? 1 : 0 ); } );
		foreach ( $ordered as $name => $meta ) {
			$ddl = isset( $meta['create_sql'] ) ? trim( (string) $meta['create_sql'] ) : '';
			if ( '' === $ddl || ! preg_match( '/\ACREATE\s+(?:(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*[^ ]+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW|TABLE)\b/i', $ddl ) ) {
				self::drop_temporary( $map );
				return new WP_Error( 'wpcmcp_restore_manifest_invalid', 'A table definition in the backup is invalid.', array( 'status' => 500 ) );
			}
			$rewritten = self::rewrite_definition( $ddl, $map );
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
			$wpdb->query( 'START TRANSACTION' ); // One commit per table; one per row takes minutes.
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
			if ( false === $wpdb->query( 'COMMIT' ) ) { self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_import_failed', 'A table import failed; live tables were not changed and temporary tables were removed.', array( 'status' => 500 ) ); }
			if ( $inserts !== (int) $meta['rows'] ) { self::drop_temporary( $map ); return new WP_Error( 'wpcmcp_restore_count_mismatch', 'A table row count did not match the verified manifest.', array( 'status' => 500 ) ); }
			if ( 'view' === $map[ $name ]['type'] ) { continue; } // It has no rows of its own.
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
		// Before the swap a table with a live name is the site's own, also when it is new.
		if ( ! in_array( $state['phase'], array( 'importing', 'rolled_back' ), true ) && ! self::swap_tables( $state['swap_map'], false ) ) { $failed = true; }
		if ( ! empty( $state['files_map'] ) && ! self::rollback_files( $state['files_map'] ) ) { $failed = true; }
		if ( $failed ) {
			$state['phase'] = 'recovery_needed'; self::write_state( $path, $state );
			return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The restore could not finish rollback. Keep maintenance mode enabled and run the documented recovery command.', array( 'status' => 500 ) );
		}
		self::remove_staged_files( $state['files_map'] ?? array() );
		$state['phase'] = 'rolled_back';
		unset( $state['files_map'] );
		self::write_state( $path, $state );
		self::flush_caches();
		self::remove_new_tables( $state['swap_map'] );
		if ( ! self::maintenance_off() ) {
			return new WP_Error( 'wpcmcp_restore_recovery_needed', 'The previous site was restored but maintenance mode could not be removed. Run the documented recovery command.', array( 'status' => 500 ) );
		}
		return true;
	}


	private static function finish_healthy_restore( $state ) {
		if ( ! self::maintenance_off() ) { return false; }
		$tables = self::drop_old_tables( $state['swap_map'] );
		return self::cleanup_old_files( $state['files_map'] ?? array() ) && $tables;
	}


	private static function valid_journal( $state ) {
		if ( ! isset( $state['backup_id'] ) || ! preg_match( self::RESTORE_ID, (string) $state['backup_id'] ) ) { return false; }
		$wpdb = self::wpdb(); if ( ! $wpdb || empty( $state['swap_map'] ) || ! is_array( $state['swap_map'] ) ) { return false; }
		foreach ( $state['swap_map'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['live'] ) || empty( $entry['old'] ) || ! isset( $entry['temp'], $entry['type'], $entry['had_live'] ) || ! is_bool( $entry['had_live'] ) || 0 !== strpos( (string) $entry['live'], (string) $wpdb->prefix ) || ! preg_match( '/\A[A-Za-z0-9_$-]+\z/', (string) $entry['live'] ) || ! preg_match( '/\Awpcmcp_o_[a-f0-9]{12}_[a-f0-9]{20}\z/', (string) $entry['old'] ) || ( '' !== (string) $entry['temp'] && ! preg_match( '/\Awpcmcp_n_[a-f0-9]{12}_[a-f0-9]{20}\z/', (string) $entry['temp'] ) ) || ( (string) $entry['live'] === (string) $entry['old'] ) || ( '' !== (string) $entry['temp'] && ( (string) $entry['live'] === (string) $entry['temp'] || (string) $entry['old'] === (string) $entry['temp'] ) ) || ! in_array( $entry['type'], array( 'table', 'view' ), true ) ) { return false; }
		}
		if ( isset( $state['files_map'] ) ) {
			if ( ! is_array( $state['files_map'] ) ) { return false; }
			foreach ( $state['files_map'] as $part => $entry ) {
				// Not compared with part_target(): the swapped database can name another uploads folder.
				if ( ! in_array( $part, self::PARTS, true ) || ! is_array( $entry ) || ! isset( $entry['target'], $entry['stage'], $entry['old'], $entry['was_present'] ) || ! is_bool( $entry['was_present'] ) || ! self::absolute_path( $entry['target'] ) ) { return false; }
				foreach ( array( 'stage' => '.wpcmcp-stage-', 'old' => '.wpcmcp-old-' ) as $key => $start ) {
					if ( ! is_string( $entry[ $key ] ) || self::path_cmp( dirname( $entry[ $key ] ) ) !== self::path_cmp( dirname( (string) $entry['target'] ) ) || ! preg_match( '/\A' . preg_quote( $start, '/' ) . '[a-f0-9]{12}-' . $part . '(?:\.php)?\z/', basename( $entry[ $key ] ) ) ) { return false; }
				}
				if ( isset( $entry['preserve'] ) && ( 'uploads' !== $part || ! self::valid_child_names( $entry['preserve'] ) ) ) { return false; }
				if ( isset( $entry['old_names'] ) || isset( $entry['new_names'] ) ) {
					if ( ! isset( $entry['old_names'], $entry['new_names'] ) || ! self::valid_child_names( $entry['old_names'] ) || ! self::valid_child_names( $entry['new_names'] ) || array_intersect( $entry['preserve'] ?? array(), $entry['old_names'] ) ) { return false; }
				}
			}
		}
		return true;
	}

	private static function table_exists( $name ) { $wpdb = self::wpdb(); $found = $wpdb->get_var( 'SHOW TABLES LIKE ' . $wpdb->prepare( '%s', $wpdb->esc_like( $name ) ) ); return (string) $found === (string) $name; }

	private static function remove_new_tables( $map ) { $groups = array( 'table' => array(), 'view' => array() ); foreach ( (array) $map as $entry ) { if ( ! empty( $entry['temp'] ) ) { $groups[ 'view' === ( $entry['type'] ?? '' ) ? 'view' : 'table' ][] = $entry['temp']; } } self::drop_groups( $groups ); }
	private static function drop_temporary( $map ) { self::remove_new_tables( $map ); }
	private static function drop_old_tables( $map ) { $groups = array( 'table' => array(), 'view' => array() ); foreach ( $map as $entry ) { $groups[ 'view' === ( $entry['type'] ?? '' ) ? 'view' : 'table' ][] = $entry['old']; } return self::drop_groups( $groups ); }
	private static function drop_groups( $groups ) { self::wpdb()->query( 'SET SESSION foreign_key_checks = 0' ); $ok = self::drop_each( $groups ); self::wpdb()->query( 'SET SESSION foreign_key_checks = 1' ); return $ok; }
	private static function drop_each( $groups ) { foreach ( array( 'table', 'view' ) as $type ) { if ( empty( $groups[ $type ] ) ) { continue; } $sql = 'DROP ' . ( 'view' === $type ? 'VIEW' : 'TABLE' ) . ' IF EXISTS ' . implode( ', ', array_map( array( __CLASS__, 'quote' ), $groups[ $type ] ) ); if ( false === self::wpdb()->query( $sql ) ) { return false; } } return true; }

	/* The home and siteurl of the backup, when they are the ones of this site: as WordPress uses them, or as the database has them behind WP_HOME and WP_SITEURL. */
	private static function check_site_identity( $wpdb, $map ) {
		$options = (string) $wpdb->prefix . 'options';
		if ( empty( $map[ $options ]['temp'] ) ) { return new WP_Error( 'wpcmcp_restore_identity_missing', 'The backup does not contain the site options table.', array( 'status' => 409 ) ); }
		$found = array();
		foreach ( array( 'home' => home_url( '/' ), 'siteurl' => site_url( '/' ) ) as $name => $used ) {
			$found[ $name ] = self::stored_url( $wpdb, $map[ $options ]['temp'], $name );
			if ( ! is_string( $found[ $name ] ) || ( ! self::same_site_url( $found[ $name ], $used ) && ! self::same_site_url( $found[ $name ], (string) self::stored_url( $wpdb, $options, $name ) ) ) ) {
				return new WP_Error( 'wpcmcp_restore_site_mismatch', 'The backup home and site URLs do not match this site.', array( 'status' => 409 ) );
			}
		}
		return $found;
	}

	private static function stored_url( $wpdb, $table, $name ) { return $wpdb->get_var( 'SELECT option_value FROM ' . self::quote( $table ) . " WHERE option_name='" . $name . "' LIMIT 1" ); }


	private static function site_health( $wpdb, $identity ) {
		if ( ! $wpdb->get_var( 'SELECT 1' ) ) { return false; }
		foreach ( $identity as $name => $value ) {
			if ( self::stored_url( $wpdb, (string) $wpdb->prefix . 'options', $name ) !== $value ) { return false; }
		}
		return true;
	}


	/* Brings the audit log, the checkpoints and the list of backups into the restored tables, and removes its access tokens. */
	private static function carry_forward( $map ) {
		$wpdb  = self::wpdb();
		$posts = $wpdb->prefix . 'posts'; $meta = $wpdb->prefix . 'postmeta'; $options = $wpdb->prefix . 'options';
		foreach ( array( $posts, $meta, $options ) as $name ) {
			if ( empty( $map[ $name ]['temp'] ) || empty( $map[ $name ]['had_live'] ) ) { return false; }
		}
		$wpdb->query( 'START TRANSACTION' );
		return self::carry_posts( $map[ $posts ], $map[ $meta ] ) && self::carry_options( $map[ $options ] ) && false !== $wpdb->query( 'COMMIT' );
	}

	/* The IDs stay the same, because the audit log names checkpoints by ID. A post of the backup that has such an ID already is the same one. */
	private static function carry_posts( $posts, $meta ) {
		$wpdb = self::wpdb();
		$last = 0;
		$in   = "'" . implode( "', '", self::CARRIED_TYPES ) . "'";
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::quote( $posts['old'] ) . ' WHERE post_type IN (' . $in . ') AND ID > %d ORDER BY ID ASC LIMIT 200', $last ), 'ARRAY_A' );
			if ( ! is_array( $rows ) || self::db_failed( $wpdb ) ) { return false; }
			if ( ! $rows ) { break; }
			$present = $wpdb->get_results( 'SELECT ID, post_type FROM ' . self::quote( $posts['live'] ) . ' WHERE ID IN (' . implode( ', ', array_map( 'intval', array_column( $rows, 'ID' ) ) ) . ')', 'ARRAY_A' );
			if ( ! is_array( $present ) || self::db_failed( $wpdb ) ) { return false; }
			$present = array_column( $present, 'post_type', 'ID' );
			foreach ( $rows as $row ) {
				$last = (int) $row['ID'];
				if ( isset( $present[ $last ] ) ) {
					if ( $present[ $last ] === $row['post_type'] ) { continue; }
					unset( $row['ID'] );
				}
				if ( false === $wpdb->insert( $posts['live'], $row ) ) { return false; }
				$new_id = isset( $row['ID'] ) ? $last : (int) $wpdb->insert_id;
				$values = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM ' . self::quote( $meta['old'] ) . ' WHERE post_id=%d', $last ), 'ARRAY_A' );
				if ( ! is_array( $values ) || self::db_failed( $wpdb ) ) { return false; }
				foreach ( $values as $value ) {
					if ( false === $wpdb->insert( $meta['live'], array( 'post_id' => $new_id, 'meta_key' => $value['meta_key'], 'meta_value' => $value['meta_value'] ) ) ) { return false; }
				}
			}
		} while ( true );
		return true;
	}

	private static function carry_options( $options ) {
		$wpdb = self::wpdb();
		$like = static function ( $prefixes ) use ( $wpdb ) {
			return implode( ' OR ', array_map( static function ( $p ) use ( $wpdb ) { return $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( $p ) . '%' ); }, $prefixes ) );
		};
		$rows = $wpdb->get_results( 'SELECT option_name, option_value, autoload FROM ' . self::quote( $options['old'] ) . ' WHERE ' . $like( self::CARRIED_OPTIONS ), 'ARRAY_A' );
		if ( ! is_array( $rows ) || self::db_failed( $wpdb ) || false === $wpdb->query( 'DELETE FROM ' . self::quote( $options['live'] ) . ' WHERE ' . $like( array_merge( self::CARRIED_OPTIONS, self::DROPPED_OPTIONS ) ) ) ) { return false; }
		foreach ( $rows as $row ) {
			if ( false === $wpdb->insert( $options['live'], $row ) ) { return false; }
		}
		return true;
	}

	/* $wpdb returns an empty list when a query fails. */
	private static function db_failed( $wpdb ) { return isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error; }


	private static function stage_files( $backup_dir, $files, $parts, $nonce, &$state, $state_path ) {
		$staged = array(); $records = array(); $checksums = array();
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
			$old   = $parent . DIRECTORY_SEPARATOR . '.wpcmcp-old-' . $nonce . '-' . $part . ( 'config' === $part ? '.php' : '' ); // Without .php the server would show the passwords in it.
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
				$checksums[ $member ] = $members[ $member ]['crc'];
				if ( $members[ $member ]['size'] !== (int) $expected[ $member ] ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'An archive member size did not match its unit record.', array( 'status' => 400 ) ); }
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
			$config_file = dirname( $staged['config']['stage'] ) . DIRECTORY_SEPARATOR . '.wpcmcp-stage-' . $nonce . '-config.php';
			if ( ! is_file( $config_stage ) || ! @rename( $config_stage, $config_file ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'The staged configuration file is missing or could not be secured.', array( 'status' => 500 ) ); }
			self::remove_tree( $staged['config']['stage'] );
			$staged['config']['stage'] = $config_file;
			$state['files_map']        = $staged;
			self::write_state( $state_path, $state );
			if ( ! $staged['config']['was_present'] || self::database_settings( $config_file ) !== self::database_settings( $staged['config']['target'] ) ) {
				self::remove_staged_files( $staged );
				return new WP_Error( 'wpcmcp_restore_config_mismatch', 'wp-config.php in the backup has other database settings than this site uses now, so the site would lose its database. Leave config out of parts.', array( 'status' => 409 ) );
			}
		}
		if ( isset( $staged['uploads'] ) ) {
			// A backup folder is never in an archive. The one in use, and older ones, stay where they are.
			$keep = array_values( preg_grep( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', @scandir( $staged['uploads']['target'] ) ?: array() ) );
			if ( $keep ) { $staged['uploads']['preserve'] = $keep; }
		}
		foreach ( $records as $unit ) {
			foreach ( $unit['entries'] as $entry ) {
				if ( ! isset( $entry['name'], $entry['bytes'] ) || ! self::safe_member( $entry['name'], $unit['part'] ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'A unit record contains an unsafe path.', array( 'status' => 500 ) ); }
				$file = 'config' === $unit['part'] ? $staged['config']['stage'] : $staged[ $unit['part'] ]['stage'] . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, substr( $entry['name'], strlen( $unit['part'] ) + 1 ) );
				if ( ! is_file( $file ) || (int) @filesize( $file ) !== (int) $entry['bytes'] || ! isset( $checksums[ $entry['name'] ] ) || @hash_file( 'crc32b', $file ) !== $checksums[ $entry['name'] ] ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'An extracted file did not match the size or checksum in its verified archive.', array( 'status' => 500 ) ); }
			}
			foreach ( isset( $unit['skipped'] ) && is_array( $unit['skipped'] ) ? $unit['skipped'] : array() as $item ) {
				if ( ! is_array( $item ) || 'symlink' !== ( $item['reason'] ?? '' ) || ! self::safe_member( $item['path'] ?? '', $unit['part'] ) || 'config' === $unit['part'] ) { continue; }
				$relative = DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, substr( $item['path'], strlen( $unit['part'] ) + 1 ) );
				$live     = $staged[ $unit['part'] ]['target'] . $relative;
				$link     = $staged[ $unit['part'] ]['stage'] . $relative;
				// The backup only lists a link. The one that is still there is made again, or a linked plugin would be gone.
				if ( is_link( $live ) && ! file_exists( $link ) && ! is_link( $link ) && is_dir( dirname( $link ) ) && ! @symlink( (string) readlink( $live ), $link ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_extract_failed', 'A link that the backup lists could not be made again.', array( 'status' => 500 ) ); }
			}
		}
		foreach ( $staged as $entry ) {
			// The staging folder is private (0700) and extracted files are readable for everyone (0644); the live site has the right mode.
			$mode = $entry['was_present'] ? @fileperms( $entry['target'] ) : 0755;
			if ( ! is_int( $mode ) || ! @chmod( $entry['stage'], $mode & 0777 ) ) { self::remove_staged_files( $staged ); return new WP_Error( 'wpcmcp_restore_stage_failed', 'The permissions of a restored part could not be set.', array( 'status' => 500 ) ); }
		}
		return $staged;
	}

	/* The database settings of a wp-config.php as they are written there, without comments. Only compared, never shown. */
	private static function database_settings( $path ) {
		$code = (string) @php_strip_whitespace( $path );
		$out  = array( '' === $code ? $path : '' ); // An unreadable file equals nothing.
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $name ) {
			$out[ $name ] = preg_match( '/\bdefine\s*\(\s*[\'"]' . $name . '[\'"]\s*,\s*(.+?)\s*\)\s*;/s', $code, $m ) ? $m[1] : '';
		}
		$out['prefix'] = preg_match( '/\$table_prefix\s*=\s*(.+?)\s*;/s', $code, $m ) ? $m[1] : '';
		return $out;
	}

	private static function swap_files( $maps, &$state, $path ) {
		foreach ( $maps as $part => $m ) {
			$state['moving_part'] = $part; if ( ! self::write_state( $path, $state ) ) { return new WP_Error( 'wpcmcp_restore_journal_failed', 'Could not update the file restore journal.', array( 'status' => 500 ) ); }
			if ( isset( $m['preserve'] ) ) {
				$old_names = self::directory_children( $m['target'], $m['preserve'] );
				$new_names = self::directory_children( $m['stage'], array() );
				if ( null === $old_names || null === $new_names || array_intersect( $new_names, $m['preserve'] ) ) { return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'The uploads folder could not be read.', array( 'status' => 500 ) ); }
				$maps[ $part ]['old_names'] = $old_names;
				$maps[ $part ]['new_names'] = $new_names;
				$state['files_map'] = $maps;
				if ( ! self::write_state( $path, $state ) || ! self::swap_upload_children( $maps[ $part ] ) ) { return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'The uploads folder could not be swapped safely.', array( 'status' => 500 ) ); }
				continue;
			}
			if ( 'config' === $part ) {
				// One rename over the old file: without wp-config.php not even WP-CLI could start the recovery.
				if ( ! @copy( $m['target'], $m['old'] ) || ! @chmod( $m['old'], 0600 ) || @hash_file( 'sha256', $m['old'] ) !== @hash_file( 'sha256', $m['target'] ) || ! @rename( $m['stage'], $m['target'] ) ) {
					return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'wp-config.php could not be replaced.', array( 'status' => 500 ) );
				}
				continue;
			}
			if ( $m['was_present'] && ! @rename( $m['target'], $m['old'] ) ) { return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'A live file folder could not be moved to its rollback location.', array( 'status' => 500 ) ); }
			if ( ! @rename( $m['stage'], $m['target'] ) ) {
				if ( $m['was_present'] ) { @rename( $m['old'], $m['target'] ); }
				return new WP_Error( 'wpcmcp_restore_file_swap_failed', 'A staged file folder could not replace the live folder.', array( 'status' => 500 ) );
			}
		}
		return true;
	}


	private static function rollback_files( $maps ) {
		$ok = true;
		foreach ( array_reverse( (array) $maps, true ) as $m ) {
			if ( isset( $m['preserve'] ) ) {
				$old_names = isset( $m['old_names'] ) && is_array( $m['old_names'] ) ? $m['old_names'] : array();
				$new_names = isset( $m['new_names'] ) && is_array( $m['new_names'] ) ? $m['new_names'] : array();
				foreach ( $new_names as $name ) { $target_item = $m['target'] . DIRECTORY_SEPARATOR . $name; $moved = ! file_exists( $m['stage'] . DIRECTORY_SEPARATOR . $name ) && ! is_link( $m['stage'] . DIRECTORY_SEPARATOR . $name ); if ( $moved && ! in_array( $name, $old_names, true ) && ( file_exists( $target_item ) || is_link( $target_item ) ) ) { self::remove_tree( $target_item ); if ( file_exists( $target_item ) || is_link( $target_item ) ) { $ok = false; } } }
				foreach ( $old_names as $name ) {
					$old_item = $m['old'] . DIRECTORY_SEPARATOR . $name; $target_item = $m['target'] . DIRECTORY_SEPARATOR . $name;
					if ( file_exists( $old_item ) || is_link( $old_item ) ) {
						if ( file_exists( $target_item ) || is_link( $target_item ) ) { self::remove_tree( $target_item ); }
						if ( file_exists( $target_item ) || is_link( $target_item ) || ! @rename( $old_item, $target_item ) ) { $ok = false; }
					} elseif ( ! file_exists( $target_item ) && ! is_link( $target_item ) ) { $ok = false; }
				}
				if ( empty( $m['was_present'] ) && is_dir( $m['target'] ) && ! @rmdir( $m['target'] ) && is_dir( $m['target'] ) ) { $ok = false; }
				// Only when it is empty. What could not be moved back is the only copy.
				if ( is_dir( $m['old'] ) && ! @rmdir( $m['old'] ) ) { $ok = false; }
				continue;
			}
			if ( file_exists( $m['old'] ) || is_link( $m['old'] ) ) {
				if ( is_file( $m['old'] ) ) {
					if ( ! @rename( $m['old'], $m['target'] ) ) { $ok = false; } // Replaces wp-config.php in one step.
					continue;
				}
				// Moving the restored folder away is quicker than deleting it, and cannot stop halfway.
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) { if ( file_exists( $m['stage'] ) || ! @rename( $m['target'], $m['stage'] ) ) { self::remove_tree( $m['target'] ); } }
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) || ! @rename( $m['old'], $m['target'] ) ) { $ok = false; }
			} elseif ( empty( $m['was_present'] ) && ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) ) {
				self::remove_tree( $m['target'] );
				if ( file_exists( $m['target'] ) || is_link( $m['target'] ) ) { $ok = false; }
			} elseif ( ! empty( $m['was_present'] ) && ! file_exists( $m['target'] ) && ! is_link( $m['target'] ) ) { $ok = false; }
		}
		return $ok;
	}

	private static function cleanup_old_files( $maps ) { $ok = true; foreach ( (array) $maps as $m ) { foreach ( array( $m['old'], $m['stage'] ) as $path ) { if ( file_exists( $path ) || is_link( $path ) ) { self::remove_tree( $path ); } if ( file_exists( $path ) || is_link( $path ) ) { $ok = false; } } } return $ok; }
	private static function directory_children( $dir, $skip ) { $names = @scandir( $dir ); return is_array( $names ) ? array_values( array_diff( $names, array( '.', '..' ), $skip ) ) : null; }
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
			$usize = unpack( 'V', substr( $head, 24, 4 ) ); $crc = unpack( 'V', substr( $head, 16, 4 ) );
			if ( ! $usize || (int) $usize[1] > self::MAX_ENTRY ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_invalid', 'An archive member exceeds the supported size.', array( 'status' => 400 ) ); }
			fseek( $h, (int) $u['extra'] + (int) $u['comment'], SEEK_CUR );
			if ( isset( $members[ $name ] ) ) { fclose( $h ); return new WP_Error( 'wpcmcp_restore_archive_unsafe', 'The archive contains duplicate member names.', array( 'status' => 400 ) ); }
			$members[ $name ] = array( 'size' => (int) $usize[1], 'crc' => sprintf( '%08x', $crc[1] ) );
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
	private static function reset_safe_state( &$state, $path ) { $state['phase'] = 'ready'; foreach ( array( 'swap_map', 'files_map', 'moving_part', 'row_counts_before' ) as $key ) { unset( $state[ $key ] ); } self::write_state( $path, $state ); }
	private static function write_state( $path, $state ) { $json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES ); if ( ! is_string( $json ) ) { return false; } $tmp = $path . '.tmp.' . bin2hex( random_bytes( 4 ) ); if ( false === @file_put_contents( $tmp, $json, LOCK_EX ) || ! @chmod( $tmp, 0600 ) || ! @rename( $tmp, $path ) ) { @unlink( $tmp ); return false; } return true; }

	private static function table_names( $prefix ) { $wpdb = self::wpdb(); $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), 'ARRAY_A' ); if ( ! is_array( $rows ) ) { return new WP_Error( 'wpcmcp_restore_table_list_failed', 'The current site tables could not be listed.', array( 'status' => 500 ) ); } $out = array(); foreach ( $rows as $row ) { if ( isset( $row['Name'] ) && 0 === strpos( (string) $row['Name'], $prefix ) ) { $out[] = (string) $row['Name']; } } return $out; }
	private static function table_types( $prefix ) { $wpdb = self::wpdb(); $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ), 'ARRAY_A' ); $out = array(); foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( isset( $row['Name'] ) && 0 === strpos( (string) $row['Name'], $prefix ) ) { $out[ $row['Name'] ] = isset( $row['Comment'] ) && 'VIEW' === strtoupper( (string) $row['Comment'] ) ? 'view' : 'table'; } } return $out; }
	private static function counts_for_prefix( $prefix ) { $names = self::table_names( $prefix ); return is_wp_error( $names ) ? $names : self::counts_for_names( $names ); }
	private static function counts_for_names( $names ) { $out = array(); foreach ( $names as $name ) { $n = self::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . self::quote( $name ) ); if ( ! is_numeric( $n ) ) { return new WP_Error( 'wpcmcp_restore_count_failed', 'A table row count could not be read.', array( 'status' => 500 ) ); } $out[ $name ] = (int) $n; } ksort( $out ); return $out; }
	/* A request that was already running can still write options, posts and their meta after the swap. */
	private static function counts_match( $a, $b, $prefix ) { foreach ( $a as $name => $count ) { if ( ! isset( $b[ $name ] ) ) { return false; } if ( $prefix . 'options' === $name ) { if ( $b[ $name ] < 1 ) { return false; } continue; } $written = in_array( $name, array( $prefix . 'posts', $prefix . 'postmeta' ), true ); if ( $written ? $b[ $name ] < $count : $b[ $name ] !== $count ) { return false; } } return true; }
	/*
	 * Points a definition at the temporary tables. RENAME TABLE later updates foreign keys, but not the text of a view, so a view
	 * keeps the real names. The name of a constraint is unique in the whole database and still used by the live table, so the server picks one.
	 */
	private static function rewrite_definition( $sql, $map ) {
		$sql = preg_replace( '/\bCONSTRAINT\s+`(?:``|[^`])+`\s+(?=(?:FOREIGN\s+KEY|CHECK)\b)/i', '', $sql );
		return preg_replace_callback(
			'/(\A\s*CREATE\s+TABLE\s+|\bREFERENCES\s+|\A\s*CREATE\s+[^`]*(?:`[^`]+`@`[^`]*`)?[^`]*\bVIEW\s+)`([^`]+)`/i',
			static function ( $m ) use ( $map ) { return $m[1] . ( empty( $map[ $m[2] ]['temp'] ) ? '`' . $m[2] . '`' : self::quote( $map[ $m[2] ]['temp'] ) ); },
			$sql
		);
	}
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

	private static function safe_directory( $dir, $root ) { $rr = realpath( $root ); $rd = realpath( $dir ); return ! is_link( $dir ) && false !== $rr && false !== $rd && is_dir( $rd ) && self::path_cmp( dirname( $rd ) ) === self::path_cmp( $rr ); }
	private static function path_cmp( $p ) { $p = str_replace( '\\', '/', rtrim( (string) $p, '/\\' ) ); return '\\' === DIRECTORY_SEPARATOR ? strtolower( $p ) : $p; }
	private static function absolute_path( $p ) { return 1 === preg_match( '#\A(?:/|\\\\|[A-Za-z]:[/\\\\])#', (string) $p ); }
	private static function inside_site( $p ) { $roots = array( ABSPATH, WP_CONTENT_DIR ); if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && '' !== (string) $_SERVER['DOCUMENT_ROOT'] ) { $roots[] = (string) $_SERVER['DOCUMENT_ROOT']; } $upload = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array(); if ( ! empty( $upload['basedir'] ) ) { $roots[] = $upload['basedir']; } foreach ( $roots as $root ) { foreach ( array( $root, realpath( $root ) ) as $form ) { if ( false !== $form && '' !== $form && 0 === strpos( self::path_cmp( $p ) . '/', self::path_cmp( $form ) . '/' ) ) { return true; } } } return false; }
	/*
	 * WordPress ignores a .maintenance file whose time is 10 minutes old. A killed restore must not come online half done, so the time
	 * is always now. Only the health check, which knows the token, gets through; the file has just the hash of it.
	 */
	private static function maintenance_on( $token ) {
		$file   = ABSPATH . '.maintenance';
		$handle = @fopen( $file, 'x' );
		if ( ! $handle ) { return false; }
		$code = '<?php /* wpcmcp-restore */ $upgrading = isset( $_SERVER[\'HTTP_X_WPCMCP_RESTORE\'] ) && is_string( $_SERVER[\'HTTP_X_WPCMCP_RESTORE\'] ) && hash_equals( \'' . hash( 'sha256', $token ) . '\', hash( \'sha256\', $_SERVER[\'HTTP_X_WPCMCP_RESTORE\'] ) ) ? 0 : time();';
		$ok   = strlen( $code ) === @fwrite( $handle, $code );
		fclose( $handle );
		if ( ! $ok ) { @unlink( $file ); return false; }
		if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( $file, true ); }
		return true;
	}
	private static function maintenance_is_own() { return false !== strpos( (string) @file_get_contents( ABSPATH . '.maintenance' ), 'wpcmcp-restore' ); }
	/* The file of a WordPress update stays. */
	private static function maintenance_off() { $file = ABSPATH . '.maintenance'; return ! is_file( $file ) || ! self::maintenance_is_own() || @unlink( $file ); }
	/* Never enters a link. is_link() does not know Windows junctions, so a folder that is really elsewhere counts as one. */
	private static function remove_tree( $path ) {
		if ( ! is_string( $path ) || '' === $path ) { return; }
		$real = is_dir( $path ) && ! is_link( $path ) ? realpath( $path ) : false;
		if ( false !== $real && self::path_cmp( $real ) === self::path_cmp( realpath( dirname( $path ) ) . DIRECTORY_SEPARATOR . basename( $path ) ) ) {
			foreach ( @scandir( $path ) ?: array() as $n ) { if ( '.' !== $n && '..' !== $n ) { self::remove_tree( $path . DIRECTORY_SEPARATOR . $n ); } }
			@rmdir( $path );
		} elseif ( ! @unlink( $path ) ) {
			@rmdir( $path );
		}
	}
	private static function response( $status, $id, $state, $before_count, $after_count, $before, $after, $http = '', $pending = false ) { return array( 'status' => $status, 'backup_id' => $id, 'protection_backup_id' => (string) ( $state['protection_backup_id'] ?? '' ), 'tables_before' => (int) $before_count, 'tables_after' => (int) $after_count, 'row_counts_before' => (object) $before, 'row_counts_after' => (object) $after, 'http_check' => $http, 'cleanup_pending' => $pending, 'recovery_command' => self::recovery_command(), 'data_loss_notice' => 'Everything written after the selected backup, including orders, form entries and comments, is lost.' ); }
	/* To be run in the WordPress folder. The name of the backup folder is a secret, so the shell looks it up. */
	private static function recovery_command() {
		$folder = '<WPCMCP_BACKUP_DIR>';
		if ( ! defined( 'WPCMCP_BACKUP_DIR' ) || ! is_string( WPCMCP_BACKUP_DIR ) || '' === trim( WPCMCP_BACKUP_DIR ) ) {
			$uploads = wp_upload_dir( null, false );
			$base    = str_replace( '\\', '/', (string) ( $uploads['basedir'] ?? '' ) );
			$site    = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
			$folder  = ( 0 === strpos( $base, $site ) ? substr( $base, strlen( $site ) ) : '<uploads folder>' ) . '/wpcmcp-backups-*';
		}
		return 'wp eval-file ' . $folder . '/restore-recovery.php --skip-plugins --skip-themes';
	}
	private static function wpdb() { return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null; }
}
