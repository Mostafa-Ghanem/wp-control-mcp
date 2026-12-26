<?php

defined( 'ABSPATH' ) || exit;

/*
 * File backup and retention. Archives plugins, themes, mu-plugins, uploads and wp-config.php into the protected backup
 * folder that backup-create (module "backup") made. Each job runs in steps of at most 15 seconds, one archive per unit.
 * This module never restores, never returns file contents, and never follows a link.
 */
final class WPCMCP_Backup_Files {
	const CAPABILITY     = 'wpcmcp_manage_backups';
	const CRON_HOOK      = 'wpcmcp_backup_files_continue';
	const OPT_INDEX      = 'wpcmcp_files_index';
	const OPT_JOB_PREFIX = 'wpcmcp_files_job_';
	/* The option where backup-create (module "backup") keeps the name of its protected folder in uploads. */
	const OPT_FOLDER     = 'wpcmcp_backup_folder';
	const FORMAT_VERSION = '1.0';
	const MAX_STEP_SEC   = 15;
	/* Larger files are reported and never archived, so no file is cut short. */
	const MAX_FILE_BYTES = 2147483648;
	const UNIT_FILES     = 200;
	const UNIT_BYTES     = 268435456;
	/* Skipped and changed items returned by one call. The manifest has all of them. */
	const MAX_REPORTED   = 200;
	const MAX_DEPTH      = 64;
	const PARTS          = array( 'plugins', 'themes', 'mu-plugins', 'uploads', 'config' );
	const CACHE_DIRS     = array( 'cache', 'caches' );
	/* Reasons that make a backup incomplete. The others (symlinks, cache folders, the backup folder) are skipped on purpose. */
	const FAILURE_REASONS = array( 'too_large', 'unreadable', 'unsafe_name', 'changed_while_reading', 'vanished' );

	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_continue' ), 10, 1 );
	}

	public static function abilities() {
		return array(
			array(
				'name'          => 'backup-files-create',
				'label'         => 'Create File Backup',
				'description'   => 'Archive plugins, themes, mu-plugins, uploads and wp-config.php into the protected backup folder, in steps of up to 15 seconds. Requires confirm=true and wpcmcp_manage_backups. Pass id to continue a running backup. Links, cache folders and the backup folder are skipped and listed. Never accepts a path and never returns file contents.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create' ),
				'keywords'      => array( 'backup', 'files', 'plugins', 'themes', 'uploads', 'archive', 'zip' ),
				'destructive'   => false,
				'idempotent'    => false,
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'confirm'     => array( 'type' => 'boolean', 'description' => 'Set to true to start or continue the backup.' ),
						'dry_run'     => array( 'type' => 'boolean', 'description' => 'Count the files and bytes that would be archived, and check free space. Writes nothing.' ),
						'id'          => array( 'type' => 'string', 'maxLength' => 32, 'description' => 'A running file backup to continue.' ),
						'parts'       => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string', 'enum' => self::PARTS ),
							'minItems'    => 1,
							'maxItems'    => 5,
							'description' => 'Parts to archive. Default: all five.',
						),
						'max_seconds' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_STEP_SEC, 'description' => 'Maximum seconds for this step (1-15).' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'               => array( 'type' => 'string' ),
						'status'           => array( 'type' => 'string' ),
						'dry_run'          => array( 'type' => 'boolean' ),
						'parts'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'engine'           => array( 'type' => 'string' ),
						'storage_type'     => array( 'type' => 'string' ),
						'created_at'       => array( 'type' => 'string' ),
						'updated_at'       => array( 'type' => 'string' ),
						'verified_at'      => array( 'type' => 'string' ),
						'warnings'         => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'parts_total'      => array( 'type' => 'integer' ),
						'parts_done'       => array( 'type' => 'integer' ),
						'units_done'       => array( 'type' => 'integer' ),
						'files_total'      => array( 'type' => 'integer' ),
						'bytes_total'      => array( 'type' => 'integer' ),
						'skipped_total'    => array( 'type' => 'integer' ),
						'changed_total'    => array( 'type' => 'integer' ),
						'too_large_total'  => array( 'type' => 'integer' ),
						'complete'         => array( 'type' => 'boolean' ),
						'estimated_bytes'  => array( 'type' => 'integer' ),
						'required_bytes'   => array( 'type' => 'integer' ),
						'free_bytes'       => array( 'type' => array( 'integer', 'null' ) ),
						'skipped'          => self::item_list_schema(),
						'changed'          => self::item_list_schema(),
						'error'            => array( 'type' => 'string' ),
						'audit_request_id' => array( 'type' => 'string' ),
					),
					'required'             => array( 'id', 'status', 'dry_run', 'parts', 'engine', 'files_total', 'bytes_total', 'skipped_total', 'changed_total', 'too_large_total', 'complete', 'skipped', 'changed', 'error', 'audit_request_id' ),
					'additionalProperties' => false,
				),
			),
			array(
				'name'          => 'backup-prune',
				'label'         => 'Prune File Backups',
				'description'   => 'Delete old file backups from backup-files-create. Keeps the newest "keep" finished backups and always the newest verified one. Never deletes a running backup, and never touches database backups. Requires confirm=true and expected_state_hash from dry_run.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'prune' ),
				'keywords'      => array( 'backup', 'retention', 'prune', 'delete', 'keep' ),
				'destructive'   => true,
				'idempotent'    => false,
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'keep' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'How many of the newest finished backups to keep (default 5). The newest verified backup is kept too.' ),
					)
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'keep'               => array( 'type' => 'integer' ),
						'dry_run'            => array( 'type' => 'boolean' ),
						'applied'            => array( 'type' => 'boolean' ),
						'state_hash'         => array( 'type' => 'string' ),
						'kept'               => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'deleted'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'protected_verified' => array( 'type' => 'string' ),
						'checkpoint_id'      => array( 'type' => 'integer' ),
						'audit_request_id'   => array( 'type' => 'string' ),
					),
					'required'             => array( 'keep', 'dry_run', 'applied', 'state_hash', 'kept', 'deleted', 'protected_verified' ),
					'additionalProperties' => false,
				),
			),
		);
	}

	private static function item_list_schema() {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'properties'           => array(
					'path'   => array( 'type' => 'string' ),
					'reason' => array( 'type' => 'string' ),
				),
				'required'             => array( 'path', 'reason' ),
				'additionalProperties' => false,
			),
		);
	}

	/* ---------- Abilities ---------- */

	public static function create( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to manage backups.', array( 'status' => 403 ) );
		}
		$input       = is_array( $input ) ? $input : array();
		$dry         = isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
		$max_seconds = isset( $input['max_seconds'] ) ? max( 1, min( self::MAX_STEP_SEC, (int) $input['max_seconds'] ) ) : self::MAX_STEP_SEC;
		if ( ! $dry && ( ! array_key_exists( 'confirm', $input ) || true !== $input['confirm'] ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', 'Set confirm to true to create or continue a file backup.', array( 'status' => 400 ) );
		}

		if ( isset( $input['id'] ) && '' !== $input['id'] ) {
			return self::resume( $input, $dry, $max_seconds );
		}

		$parts = self::requested_parts( $input );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$engine = self::choose_engine();
		if ( is_wp_error( $engine ) ) {
			return $engine;
		}
		$root = self::resolve_root( false );
		if ( is_wp_error( $root ) ) {
			return $root;
		}

		if ( $dry ) {
			return self::dry_run( $parts, $engine, $root, $max_seconds );
		}
		$root = self::resolve_root( true );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$exposure = self::check_http_exposure( $root );
		if ( is_wp_error( $exposure ) ) {
			return $exposure;
		}

		$id  = bin2hex( random_bytes( 12 ) );
		$now = gmdate( 'c' );
		$job = array(
			'id'               => $id,
			'status'           => 'queued',
			'created_at'       => $now,
			'updated_at'       => $now,
			'verified_at'      => '',
			'engine'           => $engine,
			'storage_type'     => $root['type'],
			'warnings'         => $root['warnings'],
			'parts'            => $parts,
			'part_index'       => 0,
			'cursor'           => array(),
			'units'            => 0,
			'files_total'      => 0,
			'bytes_total'      => 0,
			'skipped_total'    => 0,
			'changed_total'    => 0,
			'too_large_total'  => 0,
			'complete'         => false,
			'step_skipped'     => array(),
			'step_changed'     => array(),
			'manifest_sha256'  => '',
			'error'            => '',
		);
		$dir = self::job_dir( $root['dir'], $id );
		if ( ! wp_mkdir_p( $dir ) || ! self::job_dir_is_safe( $dir, $root['dir'] ) ) {
			return self::fail_job( $job, 'wpcmcp_files_write_failed', 'Could not create the backup folder.', '' );
		}
		@chmod( $dir, 0700 );
		self::save_job( $job );
		$audit_id = self::audit( 'backup-files-create', 'create', $id, array(), array( 'status' => 'queued', 'parts' => $parts ), 'success', '' );

		$step = self::run_step( $id, $max_seconds );
		if ( is_wp_error( $step ) ) {
			return $step;
		}
		return self::format_job( self::load_job( $id ), $audit_id );
	}

	/* A running backup is continued. Its parts are the ones it was started with. */
	private static function resume( $input, $dry, $max_seconds ) {
		if ( $dry ) {
			return new WP_Error( 'wpcmcp_files_dry_run_with_id', 'A dry run does not continue a backup. Leave out id.', array( 'status' => 400 ) );
		}
		$id = self::validate_id( $input['id'] );
		if ( '' === $id ) {
			return new WP_Error( 'wpcmcp_files_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
		}
		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_files_not_found', 'The file backup was not found.', array( 'status' => 404 ) );
		}
		if ( ! in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
			return new WP_Error( 'wpcmcp_files_not_resumable', 'Only a file backup that is still running can be continued.', array( 'status' => 409 ) );
		}
		if ( isset( $input['parts'] ) && array_values( (array) $input['parts'] ) !== $job['parts'] ) {
			return new WP_Error( 'wpcmcp_files_parts_changed', 'A running backup keeps the parts it was started with. Leave out parts.', array( 'status' => 400 ) );
		}
		$root = self::resolve_root( false );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$step = self::run_step( $id, $max_seconds );
		if ( is_wp_error( $step ) ) {
			return $step;
		}
		return self::format_job( self::load_job( $id ), '' );
	}

	/* Accepts the parts in any order and returns them in the order of PARTS. */
	private static function requested_parts( $input ) {
		if ( ! isset( $input['parts'] ) ) {
			return self::PARTS;
		}
		if ( ! is_array( $input['parts'] ) || array() === $input['parts'] ) {
			return new WP_Error( 'wpcmcp_files_no_parts', 'Choose at least one part.', array( 'status' => 400 ) );
		}
		foreach ( $input['parts'] as $part ) {
			if ( ! is_string( $part ) || ! in_array( $part, self::PARTS, true ) ) {
				return new WP_Error( 'wpcmcp_files_invalid_part', 'Unknown part. Use plugins, themes, mu-plugins, uploads or config.', array( 'status' => 400 ) );
			}
		}
		return array_values( array_filter( self::PARTS, static function ( $part ) use ( $input ) { return in_array( $part, $input['parts'], true ); } ) );
	}

	private static function dry_run( $parts, $engine, $root, $max_seconds ) {
		$started = microtime( true );
		$files   = 0;
		$bytes   = 0;
		$skipped = 0;
		$large   = 0;
		$partial = false;
		$warnings = $root['warnings'];
		foreach ( $parts as $part ) {
			$listed = self::list_part( $part, $root['dir'] );
			foreach ( $listed['entries'] as $entry ) {
				if ( 'file' === $entry['type'] ) {
					$size = self::real_size( $entry['real'] );
					if ( false === $size ) {
						++$skipped;
					} elseif ( self::checked_size( $size, $entry['real'] ) > self::MAX_FILE_BYTES ) {
						++$large;
					} else {
						++$files;
						$bytes += $size;
					}
				} elseif ( 'skip' === $entry['type'] ) {
					++$skipped;
				}
			}
			$warnings = array_merge( $warnings, $listed['warnings'] );
			if ( microtime( true ) - $started >= $max_seconds ) {
				$partial    = true;
				$warnings[] = 'The estimate stopped after ' . $max_seconds . ' seconds. The real backup counts more.';
				break;
			}
		}
		$required = 2 * $bytes;
		$free     = self::free_space( '' !== $root['dir'] ? $root['dir'] : WP_CONTENT_DIR );
		return array(
			'id'               => '',
			'status'           => 'dry_run',
			'dry_run'          => true,
			'parts'            => $parts,
			'engine'           => $engine,
			'storage_type'     => $root['type'],
			'created_at'       => gmdate( 'c' ),
			'updated_at'       => gmdate( 'c' ),
			'verified_at'      => '',
			'warnings'         => array_values( array_unique( $warnings ) ),
			'parts_total'      => count( $parts ),
			'parts_done'       => 0,
			'units_done'       => 0,
			'files_total'      => $files,
			'bytes_total'      => $bytes,
			'skipped_total'    => $skipped,
			'changed_total'    => 0,
			'too_large_total'  => $large,
			'complete'         => false === $partial && 0 === $large,
			'estimated_bytes'  => $bytes,
			'required_bytes'   => $required,
			'free_bytes'       => null === $free ? null : (int) $free,
			'skipped'          => array(),
			'changed'          => array(),
			'error'            => '',
			'audit_request_id' => '',
		);
	}

	public static function cron_continue( $id ) {
		$id = self::validate_id( $id );
		if ( '' === $id ) {
			return;
		}
		$job = self::load_job( $id );
		if ( ! $job || ! in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
			return;
		}
		self::run_step( $id, self::MAX_STEP_SEC );
	}

	/* Retention. Only finished backups count. Dry run returns the plan and its hash; confirm with that hash to apply it. */
	public static function prune( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to manage backups.', array( 'status' => 403 ) );
		}
		$input = is_array( $input ) ? $input : array();
		$keep  = isset( $input['keep'] ) ? max( 1, min( 50, (int) $input['keep'] ) ) : 5;
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'backup-prune',
				'operation'     => 'delete',
				'resource_type' => 'backup_files',
				'resource_id'   => 'retention',
				'input'         => $input,
				'read'          => static function () use ( $keep ) {
					return self::prune_plan( $keep );
				},
				'apply'         => static function ( $before ) {
					return self::prune_apply( $before );
				},
				'verify'        => static function ( $after, $before ) {
					return self::prune_verify( $before );
				},
				// A deleted backup cannot be brought back, so there is nothing to restore. The result says so.
				'restore'       => static function () {
					return null;
				},
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$plan = $result['before'];
		return array(
			'keep'               => $keep,
			'dry_run'            => (bool) $result['dry_run'],
			'applied'            => (bool) $result['applied'],
			'state_hash'         => (string) $result['state_hash'],
			'kept'               => array_values( $plan['kept'] ),
			'deleted'            => array_values( $plan['deleted'] ),
			'protected_verified' => (string) $plan['protected_verified'],
			'checkpoint_id'      => (int) $result['checkpoint_id'],
			'audit_request_id'   => (string) $result['audit_request_id'],
		);
	}

	private static function prune_plan( $keep ) {
		$finished = array();
		foreach ( array_reverse( self::load_index() ) as $id ) {
			$job = self::load_job( $id );
			if ( $job && in_array( $job['status'], array( 'verified', 'failed' ), true ) ) {
				$finished[] = array( 'id' => $id, 'status' => $job['status'] );
			}
		}
		$kept = array();
		foreach ( $finished as $position => $item ) {
			if ( $position < $keep ) {
				$kept[] = $item['id'];
			}
		}
		$protected = '';
		foreach ( $finished as $item ) {
			if ( 'verified' === $item['status'] ) {
				if ( ! in_array( $item['id'], $kept, true ) ) {
					$protected = $item['id'];
					$kept[]    = $item['id'];
				}
				break;
			}
		}
		$deleted = array();
		foreach ( $finished as $item ) {
			if ( ! in_array( $item['id'], $kept, true ) ) {
				$deleted[] = $item['id'];
			}
		}
		return array( 'keep' => $keep, 'kept' => $kept, 'deleted' => $deleted, 'protected_verified' => $protected );
	}

	private static function prune_apply( $before ) {
		if ( ! is_array( $before ) || ! isset( $before['deleted'], $before['kept'], $before['protected_verified'] ) ) {
			return new WP_Error( 'wpcmcp_files_plan_invalid', 'The retention plan is invalid.', array( 'status' => 500 ) );
		}
		$root = self::resolve_root( false );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		foreach ( $before['deleted'] as $id ) {
			// Checked again here: the plan decides, and this must never delete what the plan keeps.
			if ( in_array( $id, $before['kept'], true ) || $id === $before['protected_verified'] ) {
				continue;
			}
			$dir = self::job_dir( $root['dir'], $id );
			if ( is_dir( $dir ) && ! self::delete_folder( $dir, $root['dir'] ) ) {
				return new WP_Error( 'wpcmcp_files_delete_failed', 'A file backup folder could not be deleted. Its record was kept, so the next prune tries again.', array( 'status' => 500 ) );
			}
			delete_option( self::OPT_JOB_PREFIX . $id );
			self::remove_from_index( $id );
		}
		return true;
	}

	private static function prune_verify( $before ) {
		foreach ( $before['deleted'] as $id ) {
			$root = self::resolve_root( false );
			if ( ! is_wp_error( $root ) && is_dir( self::job_dir( $root['dir'], $id ) ) ) {
				return new WP_Error( 'wpcmcp_files_delete_incomplete', 'A deleted backup folder is still there.', array( 'status' => 500 ) );
			}
			if ( null !== self::load_job( $id ) ) {
				return new WP_Error( 'wpcmcp_files_delete_incomplete', 'A deleted backup record is still there.', array( 'status' => 500 ) );
			}
		}
		foreach ( $before['kept'] as $id ) {
			if ( null === self::load_job( $id ) ) {
				return new WP_Error( 'wpcmcp_files_kept_missing', 'A backup that should be kept is gone.', array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/* ---------- Public helpers ---------- */

	/**
	 * The name of a file inside an archive: the part, then the path relative to that part. Refuses any path that is absolute,
	 * has a parent reference, an empty or dot component, a backslash or a NUL byte.
	 *
	 * @param string $part     One of PARTS.
	 * @param string $relative Path relative to the part's folder, with "/" separators.
	 * @return string|WP_Error
	 */
	public static function entry_name( $part, $relative ) {
		if ( ! is_string( $part ) || ! in_array( $part, self::PARTS, true ) ) {
			return new WP_Error( 'wpcmcp_files_invalid_part', 'Unknown part.', array( 'status' => 400 ) );
		}
		$relative = (string) $relative;
		if ( '' === $relative || '/' === substr( $relative, 0, 1 ) || false !== strpos( $relative, '..' ) || false !== strpos( $relative, '\\' ) || false !== strpos( $relative, "\0" ) ) {
			return new WP_Error( 'wpcmcp_files_unsafe_path', 'The path is not a safe relative path.', array( 'status' => 400 ) );
		}
		foreach ( explode( '/', $relative ) as $component ) {
			if ( '' === $component || '.' === $component || '..' === $component ) {
				return new WP_Error( 'wpcmcp_files_unsafe_path', 'The path is not a safe relative path.', array( 'status' => 400 ) );
			}
		}
		return $part . '/' . $relative;
	}

	/**
	 * Checks a file backup against its manifest: the manifest hash in the job record, each archive's size and SHA-256, and
	 * the zip structure at both ends of each archive.
	 *
	 * @param string $id Backup ID.
	 * @return true|WP_Error
	 */
	public static function verify( $id ) {
		$id = self::validate_id( $id );
		if ( '' === $id ) {
			return new WP_Error( 'wpcmcp_files_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
		}
		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_files_not_found', 'The file backup was not found.', array( 'status' => 404 ) );
		}
		$root = self::resolve_root( false );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$dir = self::job_dir( $root['dir'], $id );
		if ( ! self::job_dir_is_safe( $dir, $root['dir'] ) ) {
			return new WP_Error( 'wpcmcp_files_backup_dir_unsafe', 'The file backup folder is not a safe directory.', array( 'status' => 500 ) );
		}
		return self::verify_dir( $dir, (string) $job['manifest_sha256'] );
	}

	/* ---------- Steps ---------- */

	/* Cron and the create call can run at the same time. Only one of them may write, and the lock goes away with its process. */
	private static function run_step( $id, $max_seconds ) {
		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_files_not_found', 'The file backup was not found.', array( 'status' => 404 ) );
		}
		$root = self::resolve_root( false );
		if ( is_wp_error( $root ) ) {
			return self::fail_job( $job, $root->get_error_code(), $root->get_error_message(), '' );
		}
		$dir = self::job_dir( $root['dir'], $id );
		if ( ! self::job_dir_is_safe( $dir, $root['dir'] ) ) {
			return self::fail_job( $job, 'wpcmcp_files_write_failed', 'The backup folder is missing.', '' );
		}
		// Planned before the work, so a step that is killed is continued by cron.
		self::schedule( $id, 60 );
		$lock = @fopen( $dir . DIRECTORY_SEPARATOR . 'files.lock', 'c' );
		if ( ! $lock ) {
			return self::fail_job( $job, 'wpcmcp_files_write_failed', 'Could not write in the backup folder.', '' );
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			return $job;
		}
		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::OPT_JOB_PREFIX . $id, 'options' );
			}
			$job = self::load_job( $id );
			if ( ! $job || ! in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
				self::schedule( $id, 0 );
				return $job ? $job : new WP_Error( 'wpcmcp_files_not_found', 'The file backup was not found.', array( 'status' => 404 ) );
			}
			return self::advance( $job, $root, $dir, $max_seconds );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/* One planned continuation per backup. 0 seconds removes it. */
	private static function schedule( $id, $seconds ) {
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
		if ( $seconds > 0 ) {
			wp_schedule_single_event( time() + $seconds, self::CRON_HOOK, array( $id ) );
		}
	}

	private static function advance( $job, $root, $dir, $max_seconds ) {
		$job['status']       = 'running';
		$job['updated_at']   = gmdate( 'c' );
		$job['step_skipped'] = array();
		$job['step_changed'] = array();
		self::save_job( $job );

		$started = microtime( true );
		$total   = count( $job['parts'] );
		while ( (int) $job['part_index'] < $total ) {
			$part   = (string) $job['parts'][ (int) $job['part_index'] ];
			$listed = self::list_part( $part, $root['dir'] );
			if ( ! empty( $listed['warnings'] ) ) {
				$job['warnings'] = array_values( array_unique( array_merge( (array) $job['warnings'], $listed['warnings'] ) ) );
			}
			$todo = self::entries_after( $listed['entries'], (array) $job['cursor'] );
			$next = 0;
			$n    = count( $todo );
			while ( $next < $n ) {
				$unit = self::take_unit( $todo, $next );
				$next = $unit['next'];
				$res  = self::write_unit( $job, $root, $dir, $part, $listed['base'], $unit );
				if ( is_wp_error( $res ) ) {
					return self::fail_job( $job, $res->get_error_code(), $res->get_error_message(), $dir );
				}
				$job             = $res;
				$job['cursor']   = null === $unit['last'] ? (array) $job['cursor'] : $unit['last']['parts'];
				$job['updated_at'] = gmdate( 'c' );
				self::save_job( $job );

				$more = $next < $n || (int) $job['part_index'] + 1 < $total;
				if ( $more && self::should_yield( $job, $max_seconds, $started ) ) {
					self::schedule( $job['id'], 5 );
					return self::load_job( $job['id'] );
				}
			}
			++$job['part_index'];
			$job['cursor']     = array();
			$job['updated_at'] = gmdate( 'c' );
			self::save_job( $job );
		}
		return self::finish_job( $job, $dir );
	}

	private static function should_yield( $job, $max_seconds, $started ) {
		$yield = ( microtime( true ) - $started ) >= $max_seconds;
		return (bool) apply_filters( 'wpcmcp_backup_files_should_yield', $yield, (int) $job['units'], (string) $job['id'] );
	}

	/*
	 * The next files of up to UNIT_FILES files or UNIT_BYTES bytes, from the entries after the cursor. Each file is looked at
	 * before it is read: its size and time are kept, to see later whether it changed while it was read.
	 */
	private static function take_unit( $todo, $start ) {
		$files   = array();
		$skipped = array();
		$bytes   = 0;
		$last    = null;
		$i       = $start;
		$n       = count( $todo );
		while ( $i < $n ) {
			$entry = $todo[ $i ];
			++$i;
			$last = $entry;
			if ( 'skip' === $entry['type'] ) {
				$skipped[] = array( 'path' => $entry['name'], 'reason' => $entry['reason'], 'parts' => $entry['parts'] );
				continue;
			}
			if ( 'dir' === $entry['type'] ) {
				continue;
			}
			$size = self::real_size( $entry['real'] );
			if ( false === $size ) {
				$skipped[] = array( 'path' => $entry['name'], 'reason' => 'unreadable', 'parts' => $entry['parts'] );
				continue;
			}
			if ( self::checked_size( $size, $entry['real'] ) > self::MAX_FILE_BYTES ) {
				$skipped[] = array( 'path' => $entry['name'], 'reason' => 'too_large', 'parts' => $entry['parts'] );
				continue;
			}
			$files[] = array(
				'name'  => $entry['name'],
				'real'  => $entry['real'],
				'size'  => $size,
				'mtime' => (int) @filemtime( $entry['real'] ),
				'parts' => $entry['parts'],
			);
			$bytes += $size;
			if ( count( $files ) >= self::UNIT_FILES || $bytes >= self::UNIT_BYTES ) {
				break;
			}
		}
		return array( 'files' => $files, 'skipped' => $skipped, 'next' => $i, 'last' => $last );
	}

	/*
	 * Writes one archive for the unit's files, checks which of them changed while they were read, writes the unit's record
	 * next to it, and returns the job with the totals of this unit.
	 */
	private static function write_unit( $job, $root, $dir, $part, $base, $unit ) {
		$index = (int) $job['units'];
		$tag   = sprintf( '%04d', $index + 1 );
		$files = $unit['files'];
		$skipped = $unit['skipped'];
		$changed = array();
		$file    = '';
		$sha     = '';
		$size    = 0;

		if ( ! empty( $files ) ) {
			$need = 2 * array_sum( array_column( $files, 'size' ) ) + 1048576;
			$free = self::free_space( $dir );
			if ( null === $free ) {
				return new WP_Error( 'wpcmcp_files_space_unknown', 'The free disk space could not be read, so the backup stopped.', array( 'status' => 507 ) );
			}
			if ( $free < $need ) {
				return new WP_Error( 'wpcmcp_files_insufficient_space', 'Not enough free disk space for the next archive, which needs twice its size.', array( 'status' => 507 ) );
			}
			$file = $part . '-' . $tag . '.zip';
			$path = $dir . DIRECTORY_SEPARATOR . $file;
			$res  = self::write_archive( $job['engine'], $path, $files, $base, $part );
			if ( is_wp_error( $res ) ) {
				// A file that vanished while the archive was written makes the archive fail. Such files are skipped and listed, once.
				$still = array();
				foreach ( $files as $f ) {
					if ( is_file( $f['real'] ) ) {
						$still[] = $f;
					} else {
						$skipped[] = array( 'path' => $f['name'], 'reason' => 'vanished', 'parts' => $f['parts'] );
					}
				}
				if ( empty( $still ) || count( $still ) === count( $files ) ) {
					return $res;
				}
				$files = $still;
				$res   = self::write_archive( $job['engine'], $path, $files, $base, $part );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			foreach ( $files as $f ) {
				clearstatcache( true, $f['real'] );
				$now_size  = @filesize( $f['real'] );
				$now_mtime = @filemtime( $f['real'] );
				$now_real  = realpath( $f['real'] );
				if ( false === $now_size || false === $now_mtime || false === $now_real || is_link( $f['real'] ) || self::cmp_path( self::norm( $now_real ) ) !== self::cmp_path( self::norm( $f['real'] ) ) ) {
					$changed[] = array( 'path' => $f['name'], 'reason' => 'vanished', 'parts' => $f['parts'] );
				} elseif ( $now_size !== $f['size'] || $now_mtime !== $f['mtime'] ) {
					$changed[] = array( 'path' => $f['name'], 'reason' => 'changed_while_reading', 'parts' => $f['parts'] );
				}
			}
			$sha  = (string) @hash_file( 'sha256', $path );
			$size = (int) @filesize( $path );
			if ( '' === $sha || $size < 1 ) {
				return new WP_Error( 'wpcmcp_files_write_failed', 'The archive could not be read back.', array( 'status' => 500 ) );
			}
		}

		$entries = array();
		$bytes   = 0;
		foreach ( $files as $f ) {
			$entries[] = array( 'name' => $f['name'], 'bytes' => $f['size'], 'mtime' => $f['mtime'] );
			$bytes    += $f['size'];
		}
		$unit_record = array(
			'unit'           => $index + 1,
			'part'           => $part,
			'archive'        => $file,
			'archive_sha256' => $sha,
			'archive_bytes'  => $size,
			'entries'        => $entries,
			'skipped'        => self::public_items( $skipped ),
			'changed'        => self::public_items( $changed ),
		);
		$json = wp_json_encode( $unit_record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || ! self::atomic_write( $dir . DIRECTORY_SEPARATOR . 'unit-' . $tag . '.json', $json ) ) {
			return new WP_Error( 'wpcmcp_files_write_failed', 'Could not write the record of a backup unit.', array( 'status' => 500 ) );
		}

		$job['units']           = $index + 1;
		$job['files_total']     = (int) $job['files_total'] + count( $entries );
		$job['bytes_total']     = (int) $job['bytes_total'] + $bytes;
		$job['skipped_total']   = (int) $job['skipped_total'] + count( $skipped );
		$job['changed_total']   = (int) $job['changed_total'] + count( $changed );
		foreach ( array_merge( $skipped, $changed ) as $item ) {
			if ( 'too_large' === $item['reason'] ) {
				$job['too_large_total'] = (int) $job['too_large_total'] + 1;
			}
		}
		$job['step_skipped'] = self::cap( array_merge( (array) $job['step_skipped'], self::public_items( $skipped ) ) );
		$job['step_changed'] = self::cap( array_merge( (array) $job['step_changed'], self::public_items( $changed ) ) );
		return $job;
	}

	private static function write_archive( $engine, $path, $files, $base, $part ) {
		if ( apply_filters( 'wpcmcp_backup_files_force_write_error', false, $path ) ) {
			return new WP_Error( 'wpcmcp_files_write_failed', 'Could not write the archive.', array( 'status' => 500 ) );
		}
		$tmp = $path . '.tmp';
		if ( is_file( $tmp ) ) {
			@unlink( $tmp );
		}
		$reals = array();
		foreach ( $files as $f ) {
			$reals[] = $f['real'];
		}
		// Tests use this to change a file after it was measured and before it is read.
		apply_filters( 'wpcmcp_backup_files_before_read', null, $reals );
		foreach ( $files as $f ) {
			clearstatcache( true, $f['real'] );
			$resolved = realpath( $f['real'] );
			$size     = self::real_size( $f['real'] );
			if ( is_link( $f['real'] ) || false === $resolved || ! is_file( $f['real'] ) || self::cmp_path( self::norm( $resolved ) ) !== self::cmp_path( self::norm( $f['real'] ) ) || ! self::path_within( self::norm( $resolved ), $base ) || false === $size || $size > self::MAX_FILE_BYTES ) {
				@unlink( $tmp );
				return new WP_Error( 'wpcmcp_files_source_changed', 'A source file changed before it could be archived.', array( 'status' => 500 ) );
			}
		}

		if ( 'zip' === $engine ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				return new WP_Error( 'wpcmcp_files_archive_failed', 'The zip archive could not be opened.', array( 'status' => 500 ) );
			}
			foreach ( $files as $f ) {
				if ( ! $zip->addFile( $f['real'], $f['name'] ) ) {
					$zip->close();
					@unlink( $tmp );
					return new WP_Error( 'wpcmcp_files_archive_failed', 'A file could not be added to the zip archive.', array( 'status' => 500 ) );
				}
			}
			// ZipArchive reads the files when it is closed, so a file that vanishes before this point makes close() fail.
			if ( ! $zip->close() ) {
				@unlink( $tmp );
				return new WP_Error( 'wpcmcp_files_archive_failed', 'The zip archive could not be written.', array( 'status' => 500 ) );
			}
		} else {
			if ( ! self::load_pclzip() ) {
				return new WP_Error( 'wpcmcp_files_no_archiver', 'WordPress PclZip is not available.', array( 'status' => 500 ) );
			}
			$pclzip = new PclZip( $tmp );
			$list   = $pclzip->create( $reals, PCLZIP_OPT_REMOVE_PATH, $base, PCLZIP_OPT_ADD_PATH, $part );
			if ( ! is_array( $list ) || count( $list ) !== count( $files ) ) {
				@unlink( $tmp );
				return new WP_Error( 'wpcmcp_files_archive_failed', 'The PclZip archive could not be written.', array( 'status' => 500 ) );
			}
			foreach ( $list as $header ) {
				if ( ! is_array( $header ) || ! isset( $header['status'] ) || 'ok' !== $header['status'] ) {
					@unlink( $tmp );
					return new WP_Error( 'wpcmcp_files_archive_failed', 'A file could not be added to the PclZip archive.', array( 'status' => 500 ) );
				}
			}
		}
		if ( ! is_file( $tmp ) ) {
			return new WP_Error( 'wpcmcp_files_archive_failed', 'The archive was not written.', array( 'status' => 500 ) );
		}
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return new WP_Error( 'wpcmcp_files_write_failed', 'Could not finish the archive.', array( 'status' => 500 ) );
		}
		return true;
	}

	/* Every unit has its own record. The manifest is made from the records, written, and read back. */
	private static function finish_job( $job, $dir ) {
		$archives = array();
		$skipped  = array();
		$changed  = array();
		$failed   = 0;
		for ( $n = 1; $n <= (int) $job['units']; $n++ ) {
			$record = self::read_unit_record( $dir, $n );
			if ( is_wp_error( $record ) ) {
				return self::fail_job( $job, $record->get_error_code(), $record->get_error_message(), $dir );
			}
			if ( '' !== $record['archive'] ) {
				$archives[] = array(
					'file'    => $record['archive'],
					'part'    => $record['part'],
					'sha256'  => $record['archive_sha256'],
					'bytes'   => (int) $record['archive_bytes'],
					'entries' => $record['entries'],
				);
			}
			foreach ( $record['skipped'] as $item ) {
				$skipped[] = $item;
				$failed   += in_array( $item['reason'], self::FAILURE_REASONS, true ) ? 1 : 0;
			}
			foreach ( $record['changed'] as $item ) {
				$changed[] = $item;
				++$failed;
			}
		}
		$now      = gmdate( 'c' );
		$manifest = array(
			'version'         => self::FORMAT_VERSION,
			'id'              => (string) $job['id'],
			'created_at'      => (string) $job['created_at'],
			'completed_at'    => $now,
			'wp_version'      => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			'php_version'     => PHP_VERSION,
			'engine'          => (string) $job['engine'],
			'parts'           => array_values( $job['parts'] ),
			'archives'        => $archives,
			'skipped'         => $skipped,
			'changed'         => $changed,
			'files_total'     => (int) $job['files_total'],
			'bytes_total'     => (int) $job['bytes_total'],
			'complete'        => 0 === $failed,
			'warnings'        => array_values( (array) $job['warnings'] ),
			'secrets'         => 'config/wp-config.php holds the database password and the salts. Treat this folder as a secret.',
		);
		$json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return self::fail_job( $job, 'wpcmcp_files_manifest_failed', 'Could not encode the manifest.', $dir );
		}
		if ( ! self::atomic_write( $dir . DIRECTORY_SEPARATOR . 'manifest.json', $json ) ) {
			return self::fail_job( $job, 'wpcmcp_files_write_failed', 'Could not write the manifest.', $dir );
		}
		$job['manifest_sha256'] = hash( 'sha256', $json );
		$job['complete']        = 0 === $failed;
		self::save_job( $job );
		$checked = self::verify_dir( $dir, $job['manifest_sha256'] );
		if ( is_wp_error( $checked ) ) {
			return self::fail_job( $job, $checked->get_error_code(), $checked->get_error_message(), $dir );
		}

		$now                = gmdate( 'c' );
		$job['status']      = 'verified';
		$job['verified_at'] = $now;
		$job['updated_at']  = $now;
		self::save_job( $job );
		self::schedule( $job['id'], 0 );
		self::audit( 'backup-files-create', 'verify', $job['id'], array(), array( 'status' => 'verified', 'files_total' => (int) $job['files_total'], 'bytes_total' => (int) $job['bytes_total'], 'complete' => $job['complete'], 'manifest_sha' => $job['manifest_sha256'] ), 'success', '' );
		return self::load_job( $job['id'] );
	}

	private static function fail_job( $job, $code, $message, $dir ) {
		if ( '' !== $dir && is_dir( $dir ) ) {
			$root = dirname( $dir );
			self::delete_folder( $dir, $root );
		}
		$job['status']     = 'failed';
		$job['error']      = sanitize_key( (string) $code );
		$job['updated_at'] = gmdate( 'c' );
		self::save_job( $job );
		self::schedule( $job['id'], 0 );
		self::audit( 'backup-files-create', 'fail', $job['id'], array(), array( 'status' => 'failed' ), 'failed', $job['error'] );
		return new WP_Error( $code, $message, array( 'status' => 500 ) );
	}

	/* ---------- Verification ---------- */

	private static function verify_dir( $dir, $expected_sha ) {
		$raw = is_file( $dir . DIRECTORY_SEPARATOR . 'manifest.json' ) ? @file_get_contents( $dir . DIRECTORY_SEPARATOR . 'manifest.json' ) : false;
		if ( false === $raw ) {
			return new WP_Error( 'wpcmcp_files_manifest_missing', 'The backup manifest is missing.', array( 'status' => 500 ) );
		}
		if ( '' === $expected_sha || ! hash_equals( $expected_sha, hash( 'sha256', $raw ) ) ) {
			return new WP_Error( 'wpcmcp_files_manifest_corrupt', 'The backup manifest does not match the job record.', array( 'status' => 500 ) );
		}
		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) || ! isset( $manifest['archives'] ) || ! is_array( $manifest['archives'] ) ) {
			return new WP_Error( 'wpcmcp_files_manifest_corrupt', 'The backup manifest is invalid.', array( 'status' => 500 ) );
		}
		foreach ( $manifest['archives'] as $archive ) {
			if ( ! is_array( $archive ) || ! isset( $archive['file'], $archive['sha256'], $archive['bytes'] ) || ! preg_match( '/\A[a-z-]+-\d{4}\.zip\z/', (string) $archive['file'] ) ) {
				return new WP_Error( 'wpcmcp_files_manifest_corrupt', 'An archive entry in the manifest is invalid.', array( 'status' => 500 ) );
			}
			$path = $dir . DIRECTORY_SEPARATOR . $archive['file'];
			clearstatcache( true, $path );
			if ( is_link( $path ) || ! is_file( $path ) ) {
				return new WP_Error( 'wpcmcp_files_archive_missing', 'An archive of the backup is missing.', array( 'status' => 500 ) );
			}
			if ( (int) @filesize( $path ) !== (int) $archive['bytes'] || ! hash_equals( (string) $archive['sha256'], (string) @hash_file( 'sha256', $path ) ) ) {
				return new WP_Error( 'wpcmcp_files_hash_mismatch', 'An archive of the backup failed integrity verification.', array( 'status' => 500 ) );
			}
			if ( ! self::zip_structure_ok( $path ) ) {
				return new WP_Error( 'wpcmcp_files_archive_corrupt', 'An archive of the backup is not a complete zip file.', array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/* A zip file starts with a local header and ends with an end-of-central-directory record within the last 64 KB. */
	private static function zip_structure_ok( $path ) {
		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		$head = fread( $handle, 4 );
		$size = filesize( $path );
		fseek( $handle, max( 0, $size - 65557 ) );
		$tail = (string) fread( $handle, 65557 );
		fclose( $handle );
		return "PK\x03\x04" === $head && false !== strrpos( $tail, "PK\x05\x06" );
	}

	private static function read_unit_record( $dir, $n ) {
		$path = $dir . DIRECTORY_SEPARATOR . 'unit-' . sprintf( '%04d', $n ) . '.json';
		$raw  = is_file( $path ) ? @file_get_contents( $path ) : false;
		$data = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $data ) || ! isset( $data['unit'] ) || (int) $data['unit'] !== $n ) {
			return new WP_Error( 'wpcmcp_files_unit_missing', 'A record of the backup is missing or invalid.', array( 'status' => 500 ) );
		}
		return array(
			'part'           => (string) ( $data['part'] ?? '' ),
			'archive'        => (string) ( $data['archive'] ?? '' ),
			'archive_sha256' => (string) ( $data['archive_sha256'] ?? '' ),
			'archive_bytes'  => (int) ( $data['archive_bytes'] ?? 0 ),
			'entries'        => is_array( $data['entries'] ?? null ) ? $data['entries'] : array(),
			'skipped'        => is_array( $data['skipped'] ?? null ) ? $data['skipped'] : array(),
			'changed'        => is_array( $data['changed'] ?? null ) ? $data['changed'] : array(),
		);
	}

	/* ---------- Walking the parts ---------- */

	/*
	 * The entries of one part, in the order of their path components. A cursor is the components of the last entry done,
	 * and the next step takes the entries after it in that same order. Links, cache folders and the backup folder are listed
	 * as skipped and not entered. Nothing is followed out of the part.
	 */
	private static function list_part( $part, $root_dir ) {
		$warnings = array();
		if ( 'config' === $part ) {
			$file = self::config_file();
			if ( '' === $file ) {
				return array( 'base' => '', 'entries' => array(), 'warnings' => array( 'wp-config.php was not found, so no config file was archived.' ) );
			}
			$name = basename( $file );
			if ( is_link( $file ) ) {
				return array( 'base' => '', 'entries' => array( self::skip_entry( 'config/' . $name, array( $name ), 'symlink' ) ), 'warnings' => array() );
			}
			$real = self::norm( (string) realpath( $file ) );
			if ( '' === $real || ! is_file( $real ) ) {
				return array( 'base' => '', 'entries' => array( self::skip_entry( 'config/' . $name, array( $name ), 'unreadable' ) ), 'warnings' => array() );
			}
			if ( self::cmp_path( $real ) !== self::cmp_path( $file ) ) {
				return array( 'base' => '', 'entries' => array( self::skip_entry( 'config/' . $name, array( $name ), 'symlink' ) ), 'warnings' => array() );
			}
			return array(
				'base'     => self::norm( dirname( $real ) ),
				'entries'  => array( array( 'type' => 'file', 'name' => 'config/' . $name, 'parts' => array( $name ), 'real' => $real ) ),
				'warnings' => array(),
			);
		}

		$base = self::part_folder( $part );
		if ( '' === $base || ! is_dir( $base ) ) {
			return array( 'base' => '', 'entries' => array(), 'warnings' => array( 'The ' . $part . ' folder was not found, so it was empty.' ) );
		}
		$base_real = self::norm( (string) realpath( $base ) );
		if ( '' === $base_real || self::cmp_path( $base_real ) !== self::cmp_path( $base ) ) {
			return array( 'base' => '', 'entries' => array( self::skip_entry( $part, array( $part ), 'symlink' ) ), 'warnings' => array() );
		}
		$root_real = '' !== $root_dir && is_dir( $root_dir ) ? self::norm( (string) realpath( $root_dir ) ) : '';
		$entries   = array();
		$visited   = array( self::cmp_path( $base_real ) => true );
		self::walk( $base_real, $base_real, array(), $part, $root_real, $visited, $entries, 0 );
		return array( 'base' => $base_real, 'entries' => $entries, 'warnings' => $warnings );
	}

	private static function walk( $dir, $base, $parts, $part, $root_real, &$visited, &$out, $depth ) {
		$names = @scandir( $dir );
		if ( ! is_array( $names ) ) {
			return;
		}
		sort( $names, SORT_STRING );
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child_parts = array_merge( $parts, array( $name ) );
			$rel         = implode( '/', $child_parts );
			$entry       = self::entry_name( $part, $rel );
			$logical     = $dir . '/' . $name;
			if ( is_wp_error( $entry ) || ! preg_match( '//u', $name ) ) {
				$out[] = self::skip_entry( $part . '/' . $rel, $child_parts, 'unsafe_name' );
				continue;
			}
			if ( is_link( $logical ) ) {
				$out[] = self::skip_entry( $entry, $child_parts, 'symlink' );
				continue;
			}
			$real = self::norm( (string) realpath( $logical ) );
			if ( '' === $real ) {
				$out[] = self::skip_entry( $entry, $child_parts, 'unreadable' );
				continue;
			}
			if ( ! self::path_within( $real, $base ) ) {
				$out[] = self::skip_entry( $entry, $child_parts, 'outside_site' );
				continue;
			}
			if ( self::cmp_path( $real ) !== self::cmp_path( $logical ) ) {
				// A junction or other link inside the part. It is not followed.
				$out[] = self::skip_entry( $entry, $child_parts, 'symlink' );
				continue;
			}
			if ( is_dir( $real ) ) {
				if ( '' !== $root_real && self::path_within( $real, $root_real ) ) {
					$out[] = self::skip_entry( $entry, $child_parts, 'backup_folder' );
					continue;
				}
				if ( in_array( strtolower( $name ), self::CACHE_DIRS, true ) ) {
					$out[] = self::skip_entry( $entry, $child_parts, 'cache' );
					continue;
				}
				$key = self::cmp_path( $real );
				if ( isset( $visited[ $key ] ) ) {
					$out[] = self::skip_entry( $entry, $child_parts, 'loop' );
					continue;
				}
				$out[] = array( 'type' => 'dir', 'name' => $entry, 'parts' => $child_parts, 'real' => $real );
				if ( $depth >= self::MAX_DEPTH ) {
					$out[] = self::skip_entry( $entry, $child_parts, 'too_deep' );
					continue;
				}
				$visited[ $key ] = true;
				self::walk( $real, $base, $child_parts, $part, $root_real, $visited, $out, $depth + 1 );
				continue;
			}
			if ( is_file( $real ) ) {
				$out[] = array( 'type' => 'file', 'name' => $entry, 'parts' => $child_parts, 'real' => $real );
				continue;
			}
			$out[] = self::skip_entry( $entry, $child_parts, 'not_regular' );
		}
	}

	private static function skip_entry( $name, $parts, $reason ) {
		return array( 'type' => 'skip', 'name' => (string) $name, 'parts' => $parts, 'reason' => $reason );
	}

	/* The entries after a cursor, compared part by part with strcmp(), which is the order the walk gives. */
	private static function entries_after( $entries, $cursor ) {
		if ( empty( $cursor ) ) {
			return $entries;
		}
		$after = array();
		foreach ( $entries as $entry ) {
			if ( self::compare_parts( $entry['parts'], $cursor ) > 0 ) {
				$after[] = $entry;
			}
		}
		return $after;
	}

	private static function compare_parts( $a, $b ) {
		$count = min( count( $a ), count( $b ) );
		for ( $i = 0; $i < $count; $i++ ) {
			$c = strcmp( (string) $a[ $i ], (string) $b[ $i ] );
			if ( 0 !== $c ) {
				return $c;
			}
		}
		return count( $a ) - count( $b );
	}

	private static function part_folder( $part ) {
		switch ( $part ) {
			case 'plugins':
				return defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/plugins' : '' );
			case 'themes':
				if ( function_exists( 'get_theme_root' ) ) {
					return (string) get_theme_root();
				}
				return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : '';
			case 'mu-plugins':
				return defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/mu-plugins' : '' );
			case 'uploads':
				if ( ! function_exists( 'wp_upload_dir' ) ) {
					return '';
				}
				$upload = wp_upload_dir();
				return empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ? (string) $upload['basedir'] : '';
		}
		return '';
	}

	/* wp-config.php as WordPress finds it: beside ABSPATH, or one level up when ABSPATH has no wp-settings.php. */
	private static function config_file() {
		$candidates = array( ABSPATH . 'wp-config.php' );
		if ( ! file_exists( ABSPATH . 'wp-settings.php' ) ) {
			$candidates[] = dirname( ABSPATH ) . '/wp-config.php';
		}
		foreach ( $candidates as $candidate ) {
			if ( is_file( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/* ---------- Storage ---------- */

	/*
	 * Where the archives go. WPCMCP_BACKUP_DIR (outside the web root), or the protected folder that backup-create made in
	 * uploads. A file backup never creates the uploads folder itself: that folder is made and checked by backup-create.
	 */
	private static function resolve_root( $require ) {
		if ( defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) && '' !== trim( WPCMCP_BACKUP_DIR ) ) {
			$dir = rtrim( trim( WPCMCP_BACKUP_DIR ), '/\\' );
			if ( ! preg_match( '#^(/|\\\\|[A-Za-z]:[/\\\\])#', $dir ) || self::in_web_root( $dir ) ) {
				return new WP_Error( 'wpcmcp_files_backup_dir_unsafe', 'WPCMCP_BACKUP_DIR must be an absolute path outside the web root.', array( 'status' => 500 ) );
			}
			return array( 'dir' => $dir, 'type' => 'external', 'url' => '', 'warnings' => array() );
		}
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return new WP_Error( 'wpcmcp_files_backup_folder_missing', 'The uploads folder is unavailable.', array( 'status' => 500 ) );
		}
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'wpcmcp_files_backup_folder_missing', 'The uploads folder is unavailable.', array( 'status' => 500 ) );
		}
		$folder = get_option( self::OPT_FOLDER, '' );
		if ( ! is_string( $folder ) || ! preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', $folder ) ) {
			if ( $require ) {
				return new WP_Error( 'wpcmcp_files_backup_folder_missing', 'No protected backup folder exists yet. Create a database backup first; it creates the folder.', array( 'status' => 409 ) );
			}
			return array( 'dir' => '', 'type' => 'uploads', 'url' => '', 'warnings' => array() );
		}
		$dir = rtrim( (string) $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder;
		if ( is_link( $dir ) ) {
			return new WP_Error( 'wpcmcp_files_backup_dir_unsafe', 'The protected backup folder must not be a symbolic link.', array( 'status' => 500 ) );
		}
		$upload_real = realpath( (string) $upload['basedir'] );
		$folder_real = realpath( $dir );
		$expected    = false === $upload_real ? '' : rtrim( self::norm( $upload_real ), '/' ) . '/' . $folder;
		if ( false !== $folder_real && ( false === $upload_real || self::cmp_path( self::norm( $folder_real ) ) !== self::cmp_path( self::norm( $expected ) ) ) ) {
			return new WP_Error( 'wpcmcp_files_backup_dir_unsafe', 'The protected backup folder must remain inside uploads and must not be a symbolic link.', array( 'status' => 500 ) );
		}
		if ( $require && ! is_dir( $dir ) ) {
			return new WP_Error( 'wpcmcp_files_backup_folder_missing', 'The protected backup folder is missing. Create a database backup first; it creates the folder.', array( 'status' => 409 ) );
		}
		$url = isset( $upload['baseurl'] ) ? rtrim( (string) $upload['baseurl'], '/' ) . '/' . $folder : '';
		return array(
			'dir'      => $dir,
			'type'     => 'uploads',
			'url'      => $url,
			'warnings' => array( 'Backup folder is inside uploads. On nginx, configure a server location deny rule because .htaccess is ignored.' ),
		);
	}

	/*
	 * Fetches a test file with the name and format of a real archive. Only a refusal (4xx) lets the backup start. If the
	 * file's content comes back, the folder is reachable, so its files are deleted, as backup-create does.
	 */
	private static function check_http_exposure( $root ) {
		if ( 'uploads' !== $root['type'] ) {
			return true;
		}
		$unchecked = new WP_Error( 'wpcmcp_files_http_unchecked', 'Could not confirm that backup files are blocked over HTTP, so no file backup was started. Set WPCMCP_BACKUP_DIR to a folder outside the web root, or block the backup folder in the web server.', array( 'status' => 500 ) );
		$name      = 't-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$token     = bin2hex( random_bytes( 16 ) );
		$path      = $root['dir'] . DIRECTORY_SEPARATOR . $name;
		if ( '' === $root['url'] || false === @file_put_contents( $path, "WPCMCP-PROBE $token\n", LOCK_EX ) ) {
			return $unchecked;
		}
		// Redirects are followed: http to https says nothing about the file. The probe holds no secret, so a local certificate is fine.
		$response = wp_remote_get(
			$root['url'] . '/' . $name,
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		@unlink( $path );
		if ( is_wp_error( $response ) ) {
			return $unchecked;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( false !== strpos( $body, $token ) ) {
			self::delete_contents( $root['dir'] );
			return new WP_Error( 'wpcmcp_files_http_exposed', 'Backup files are reachable over HTTP, so the files in the backup folder were deleted. Set WPCMCP_BACKUP_DIR to a folder outside the web root, or block the backup folder in the web server.', array( 'status' => 500 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 400 && $code < 500 ? true : $unchecked;
	}

	/* The archiver: ZipArchive when it is loaded, otherwise WordPress's PclZip. */
	private static function choose_engine() {
		$forced = (string) apply_filters( 'wpcmcp_backup_files_engine', '' );
		if ( ( '' === $forced || 'zip' === $forced ) && class_exists( 'ZipArchive' ) ) {
			return 'zip';
		}
		if ( ( '' === $forced || 'pclzip' === $forced ) && self::load_pclzip() ) {
			return 'pclzip';
		}
		return new WP_Error( 'wpcmcp_files_no_archiver', 'Neither the zip extension nor WordPress PclZip is available.', array( 'status' => 500 ) );
	}

	private static function load_pclzip() {
		if ( class_exists( 'PclZip' ) ) {
			return true;
		}
		$file = ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . 'wp-admin/includes/class-pclzip.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
		return class_exists( 'PclZip' );
	}

	private static function job_dir( $root_dir, $id ) {
		return $root_dir . DIRECTORY_SEPARATOR . 'files-' . $id;
	}

	/* Reject a link or junction in the per-job folder before writing to or deleting it. */
	private static function job_dir_is_safe( $dir, $root_dir ) {
		$real_root = realpath( $root_dir );
		$real_dir  = realpath( $dir );
		$expected  = false === $real_root ? '' : rtrim( self::norm( $real_root ), '/' ) . '/' . basename( $dir );
		return ! is_link( $dir ) && false !== $real_root && false !== $real_dir && is_dir( $real_dir ) && self::cmp_path( self::norm( $real_dir ) ) === self::cmp_path( self::norm( $expected ) );
	}

	/* Deletes a backup folder, but only one whose name and place are the ones this module makes. */
	private static function delete_folder( $dir, $root_dir ) {
		if ( ! preg_match( '/\Afiles-[a-f0-9]{16,32}\z/', basename( $dir ) ) || '' === $root_dir || ! self::path_within( self::norm( $dir ), self::norm( $root_dir ) ) ) {
			return false;
		}
		$real_root = realpath( $root_dir );
		$real_dir  = realpath( $dir );
		$expected  = false === $real_root ? '' : rtrim( self::norm( $real_root ), '/' ) . '/' . basename( $dir );
		if ( is_link( $dir ) || false === $real_root || false === $real_dir || ! is_dir( $real_dir ) || self::cmp_path( self::norm( $real_dir ) ) !== self::cmp_path( self::norm( $expected ) ) ) {
			return false;
		}
		self::delete_contents( $real_dir );
		@rmdir( $real_dir );
		clearstatcache();
		return ! is_dir( $real_dir );
	}

	private static function delete_contents( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$entries = @scandir( $dir );
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::delete_contents( $path );
				@rmdir( $path );
			} elseif ( ! @unlink( $path ) ) {
				@rmdir( $path );
			}
		}
	}

	private static function atomic_write( $path, $data ) {
		$tmp     = $path . '.tmp.' . bin2hex( random_bytes( 4 ) );
		$written = @file_put_contents( $tmp, $data, LOCK_EX );
		if ( false === $written || $written !== strlen( $data ) ) {
			@unlink( $tmp );
			return false;
		}
		@chmod( $tmp, 0600 );
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	private static function free_space( $dir ) {
		// A folder that does not exist yet is measured at its nearest existing parent.
		$existing = $dir;
		while ( '' !== $existing && ! is_dir( $existing ) && dirname( $existing ) !== $existing ) {
			$existing = dirname( $existing );
		}
		$free = function_exists( 'disk_free_space' ) && '' !== $existing ? @disk_free_space( $existing ) : null;
		if ( false === $free || null === $free || ! is_numeric( $free ) ) {
			return null;
		}
		return (int) $free;
	}

	/* The size used for the decisions: the real size, which the 2 GB rule may replace in tests only. */
	private static function real_size( $path ) {
		clearstatcache( true, $path );
		$size = @filesize( $path );
		return false === $size ? false : (int) $size;
	}

	private static function checked_size( $size, $path ) {
		return (int) apply_filters( 'wpcmcp_backup_files_size', (int) $size, $path );
	}

	/* ---------- Jobs and index ---------- */

	private static function save_job( $job ) {
		$id = (string) $job['id'];
		update_option( self::OPT_JOB_PREFIX . $id, $job, false );
		$index = self::load_index();
		if ( ! in_array( $id, $index, true ) ) {
			$index[] = $id;
			update_option( self::OPT_INDEX, $index, false );
		}
	}

	private static function load_job( $id ) {
		$job = get_option( self::OPT_JOB_PREFIX . $id, null );
		return is_array( $job ) && isset( $job['id'] ) ? $job : null;
	}

	private static function load_index() {
		$index = get_option( self::OPT_INDEX, array() );
		return is_array( $index ) ? array_values( $index ) : array();
	}

	private static function remove_from_index( $id ) {
		update_option( self::OPT_INDEX, array_values( array_diff( self::load_index(), array( $id ) ) ), false );
	}

	private static function validate_id( $id ) {
		if ( ! is_string( $id ) ) {
			return '';
		}
		return 1 === preg_match( '/\A[a-f0-9]{16,32}\z/', $id ) ? $id : '';
	}

	private static function format_job( $job, $audit_id ) {
		$job     = is_array( $job ) ? $job : array();
		$root_ok = isset( $job['storage_type'] ) ? $job['storage_type'] : '';
		return array(
			'id'               => (string) ( $job['id'] ?? '' ),
			'status'           => (string) ( $job['status'] ?? '' ),
			'dry_run'          => false,
			'parts'            => array_values( (array) ( $job['parts'] ?? array() ) ),
			'engine'           => (string) ( $job['engine'] ?? '' ),
			'storage_type'     => (string) $root_ok,
			'created_at'       => (string) ( $job['created_at'] ?? '' ),
			'updated_at'       => (string) ( $job['updated_at'] ?? '' ),
			'verified_at'      => (string) ( $job['verified_at'] ?? '' ),
			'warnings'         => array_values( (array) ( $job['warnings'] ?? array() ) ),
			'parts_total'      => count( (array) ( $job['parts'] ?? array() ) ),
			'parts_done'       => (int) ( $job['part_index'] ?? 0 ),
			'units_done'       => (int) ( $job['units'] ?? 0 ),
			'files_total'      => (int) ( $job['files_total'] ?? 0 ),
			'bytes_total'      => (int) ( $job['bytes_total'] ?? 0 ),
			'skipped_total'    => (int) ( $job['skipped_total'] ?? 0 ),
			'changed_total'    => (int) ( $job['changed_total'] ?? 0 ),
			'too_large_total'  => (int) ( $job['too_large_total'] ?? 0 ),
			'complete'         => (bool) ( $job['complete'] ?? false ),
			'estimated_bytes'  => 0,
			'required_bytes'   => 0,
			'free_bytes'       => null,
			'skipped'          => self::cap( (array) ( $job['step_skipped'] ?? array() ) ),
			'changed'          => self::cap( (array) ( $job['step_changed'] ?? array() ) ),
			'error'            => (string) ( $job['error'] ?? '' ),
			'audit_request_id' => (string) $audit_id,
		);
	}

	/* The part of an item that a client may see. The internal parts list is left out. */
	private static function public_items( $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$out[] = array( 'path' => (string) $item['path'], 'reason' => (string) $item['reason'] );
		}
		return $out;
	}

	private static function cap( $items ) {
		return array_slice( array_values( $items ), 0, self::MAX_REPORTED );
	}

	private static function audit( $ability, $op, $id, $before, $after, $status, $error ) {
		if ( class_exists( 'WPCMCP_Audit' ) ) {
			return WPCMCP_Audit::log( $ability, $op, 'backup_files', (string) $id, $before, $after, $status, (string) $error, 0 );
		}
		return '';
	}

	/* ---------- Paths ---------- */

	private static function norm( $path ) {
		return str_replace( '\\', '/', rtrim( (string) $path, '/\\' ) );
	}

	/* Comparable form of a path: "/" separators, and lower case on Windows. */
	private static function cmp_path( $path ) {
		$path = self::norm( $path );
		return '\\' === DIRECTORY_SEPARATOR ? strtolower( $path ) : $path;
	}

	/* True when $child is $parent or lies inside it. */
	private static function path_within( $child, $parent ) {
		$c = self::cmp_path( $child );
		$p = self::cmp_path( $parent );
		if ( '' === $p ) {
			return false;
		}
		return $c === $p || 0 === strpos( $c . '/', $p . '/' );
	}

	/* Whether a folder is in a place the web server serves. The path is checked as written and with its links followed. */
	private static function in_web_root( $dir ) {
		$roots  = array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) $_SERVER['DOCUMENT_ROOT'] : '' );
		$upload = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		if ( ! empty( $upload['basedir'] ) ) {
			$roots[] = $upload['basedir'];
		}
		foreach ( array_filter( $roots ) as $root ) {
			foreach ( self::path_forms( $root ) as $root_form ) {
				foreach ( self::path_forms( $dir ) as $form ) {
					if ( 0 === strpos( $form . '/', rtrim( $root_form, '/' ) . '/' ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/* The path as text without "." and "..", and the real path. The folder may not exist yet, so its nearest existing parent is resolved. */
	private static function path_forms( $path ) {
		$parts = array();
		foreach ( explode( '/', str_replace( '\\', '/', (string) $path ) ) as $i => $part ) {
			if ( '..' === $part ) {
				if ( count( $parts ) > 1 ) {
					array_pop( $parts );
				}
			} elseif ( 0 === $i || ( '' !== $part && '.' !== $part ) ) {
				$parts[] = $part;
			}
		}
		$text = implode( '/', $parts );
		$rest = '';
		$base = $text;
		while ( false === realpath( '' === $base ? '/' : $base ) && dirname( $base ) !== $base ) {
			$rest = '/' . basename( $base ) . $rest;
			$base = dirname( $base );
		}
		$forms = array( $text, rtrim( str_replace( '\\', '/', (string) realpath( '' === $base ? '/' : $base ) ), '/' ) . $rest );
		return '\\' === DIRECTORY_SEPARATOR ? array_map( 'strtolower', $forms ) : $forms;
	}
}
