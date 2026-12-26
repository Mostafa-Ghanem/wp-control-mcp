<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Backup {
	const CAPABILITY      = 'wpcmcp_manage_backups';
	const CRON_HOOK       = 'wpcmcp_backup_continue';
	const OPT_FOLDER      = 'wpcmcp_backup_folder';
	const OPT_INDEX       = 'wpcmcp_backup_index';
	const OPT_JOB_PREFIX  = 'wpcmcp_backup_job_';
	const FORMAT_VERSION  = '1.0';
	const MAX_STEP_SEC    = 15;
	const DEFAULT_CHUNK   = 500;
	const MAX_JOBS_KEPT   = 50;

	public static function boot() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_continue' ), 10, 1 );
	}

	public static function abilities() {
		return array(
			array(
				'name'          => 'backup-create',
				'label'         => 'Create Database Backup',
				'description'   => 'Start a full, chunked database backup of all tables with the WordPress table prefix. Requires confirm=true and wpcmcp_manage_backups capability. Never accepts a path from input and never returns backup file contents.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create' ),
				'keywords'      => array( 'backup', 'database', 'dump', 'export', 'snapshot' ),
				'destructive'   => false,
				'idempotent'    => false,
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'confirm'     => array( 'type' => 'boolean', 'description' => 'Set to true to start the backup.' ),
						'dry_run'     => array( 'type' => 'boolean', 'description' => 'Estimate database size and check free space without writing backup files.' ),
						'max_seconds' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_STEP_SEC, 'description' => 'Maximum seconds for this step (1-15).' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                  => array( 'type' => 'string' ),
						'status'              => array( 'type' => 'string' ),
						'dry_run'             => array( 'type' => 'boolean' ),
						'created_at'          => array( 'type' => 'string' ),
						'updated_at'          => array( 'type' => 'string' ),
						'verified_at'         => array( 'type' => 'string' ),
						'storage_type'        => array( 'type' => 'string' ),
						'warnings'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'tables_total'        => array( 'type' => 'integer' ),
						'tables_done'         => array( 'type' => 'integer' ),
						'total_rows'          => array( 'type' => 'integer' ),
						'total_bytes'         => array( 'type' => 'integer' ),
						'estimated_bytes'     => array( 'type' => 'integer' ),
						'free_bytes'          => array( 'type' => array( 'integer', 'null' ) ),
						'required_bytes'      => array( 'type' => 'integer' ),
						'consistent_snapshot' => array( 'type' => 'boolean' ),
						'consistency_warning' => array( 'type' => 'string' ),
						'error'               => array( 'type' => 'string' ),
						'audit_request_id'    => array( 'type' => 'string' ),
					),
					'required'             => array( 'id', 'status', 'dry_run', 'tables_total', 'tables_done', 'consistent_snapshot', 'consistency_warning' ),
					'additionalProperties' => false,
				),
			),
			array(
				'name'          => 'backup-status',
				'label'         => 'Backup Status',
				'description'   => 'Get the status of a database backup job. If the backup is queued or running, advances it by up to 15 seconds. Never returns file paths or contents.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'status' ),
				'keywords'      => array( 'backup', 'status', 'progress', 'verify' ),
				'destructive'   => false,
				'idempotent'    => false,
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array( 'type' => 'string', 'description' => 'Backup ID (hex). Defaults to the most recent backup.' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                  => array( 'type' => 'string' ),
						'status'              => array( 'type' => 'string' ),
						'created_at'          => array( 'type' => 'string' ),
						'updated_at'          => array( 'type' => 'string' ),
						'verified_at'         => array( 'type' => 'string' ),
						'storage_type'        => array( 'type' => 'string' ),
						'warnings'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'tables_total'        => array( 'type' => 'integer' ),
						'tables_done'         => array( 'type' => 'integer' ),
						'current_table'       => array( 'type' => 'string' ),
						'total_rows'          => array( 'type' => 'integer' ),
						'total_bytes'         => array( 'type' => 'integer' ),
						'consistent_snapshot' => array( 'type' => 'boolean' ),
						'consistency_warning' => array( 'type' => 'string' ),
						'error'               => array( 'type' => 'string' ),
						'manifest_sha256'     => array( 'type' => 'string' ),
						'tables'              => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'name'            => array( 'type' => 'string' ),
									'rows'            => array( 'type' => 'integer' ),
									'bytes'           => array( 'type' => 'integer' ),
									'sha256'          => array( 'type' => 'string' ),
									'status'          => array( 'type' => 'string' ),
									'engine'          => array( 'type' => 'string' ),
									'transactional'   => array( 'type' => 'boolean' ),
									'writes_detected' => array( 'type' => 'boolean' ),
								),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'id', 'status', 'tables_total', 'tables_done', 'consistent_snapshot', 'consistency_warning', 'tables' ),
					'additionalProperties' => false,
				),
			),
			array(
				'name'          => 'backup-list',
				'label'         => 'List Database Backups',
				'description'   => 'List recent database backup jobs with status and summary counts. Never returns file paths, URLs, or contents.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_backups' ),
				'keywords'      => array( 'backup', 'list', 'history' ),
				'destructive'   => false,
				'idempotent'    => true,
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Maximum number of backups to return.' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'backups' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'                  => array( 'type' => 'string' ),
									'status'              => array( 'type' => 'string' ),
									'created_at'          => array( 'type' => 'string' ),
									'verified_at'         => array( 'type' => 'string' ),
									'tables_total'        => array( 'type' => 'integer' ),
									'tables_done'         => array( 'type' => 'integer' ),
									'total_rows'          => array( 'type' => 'integer' ),
									'total_bytes'         => array( 'type' => 'integer' ),
									'consistent_snapshot' => array( 'type' => 'boolean' ),
									'storage_type'        => array( 'type' => 'string' ),
									'error'               => array( 'type' => 'string' ),
								),
								'additionalProperties' => false,
							),
						),
						'total'   => array( 'type' => 'integer' ),
					),
					'required'             => array( 'backups', 'total' ),
					'additionalProperties' => false,
				),
			),
		);
	}

	public static function create( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to manage backups.', array( 'status' => 403 ) );
		}
		$input = is_array( $input ) ? $input : array();
		$dry   = isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
		if ( ! $dry && ( ! array_key_exists( 'confirm', $input ) || true !== $input['confirm'] ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', 'Set confirm to true to create a backup.', array( 'status' => 400 ) );
		}

		$max_seconds = isset( $input['max_seconds'] ) ? (int) $input['max_seconds'] : self::MAX_STEP_SEC;
		$max_seconds = max( 1, min( self::MAX_STEP_SEC, $max_seconds ) );

		$wpdb = self::wpdb();
		if ( ! $wpdb ) {
			return new WP_Error( 'wpcmcp_backup_db_unavailable', 'The database connection is unavailable.', array( 'status' => 500 ) );
		}

		$storage = self::resolve_storage_dir( ! $dry );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}

		$table_statuses = self::get_prefix_table_statuses( $wpdb );
		$tables         = array_keys( $table_statuses );
		sort( $tables );

		$estimated = 0;
		foreach ( $table_statuses as $meta ) {
			$estimated += (int) $meta['data_length'] + (int) $meta['index_length'];
		}
		if ( $estimated < 1 ) {
			$estimated = 1024;
		}
		$required = $estimated * 2;

		$free = self::get_free_space( $storage['dir'] );

		if ( $dry ) {
			return array(
				'id'                  => '',
				'status'              => 'dry_run',
				'dry_run'             => true,
				'created_at'          => gmdate( 'c' ),
				'updated_at'          => gmdate( 'c' ),
				'verified_at'         => '',
				'storage_type'        => $storage['type'],
				'warnings'            => $storage['warnings'],
				'tables_total'        => count( $tables ),
				'tables_done'         => 0,
				'total_rows'          => 0,
				'total_bytes'         => 0,
				'estimated_bytes'     => $estimated,
				'free_bytes'          => null === $free ? null : (int) $free,
				'required_bytes'      => $required,
				'consistent_snapshot' => false,
				'consistency_warning' => self::consistency_warning_text( false ),
				'error'               => '',
				'audit_request_id'    => '',
			);
		}

		// Verify HTTP blocking before writing any database data.
		$probe = self::check_http_exposure( $storage );
		if ( is_wp_error( $probe ) ) {
			return $probe;
		}
		$warnings = array_merge( $storage['warnings'], $probe['warnings'] );

		$id  = bin2hex( random_bytes( 12 ) );
		$now = gmdate( 'c' );

		$table_states = array();
		foreach ( $tables as $tname ) {
			$engine         = isset( $table_statuses[ $tname ]['engine'] ) ? (string) $table_statuses[ $tname ]['engine'] : '';
			$transactional  = 'innodb' === strtolower( $engine );
			$table_states[] = array(
				'name'            => $tname,
				'file'            => self::table_filename( $tname ),
				'engine'          => $engine,
				'transactional'   => $transactional,
				'status'          => 'pending',
				'rows'            => 0,
				'bytes'           => 0,
				'raw_bytes'       => 0,
				'sha256'          => '',
				'writes_detected' => false,
				'start_count'     => null,
				'pk_col'          => '',
				'pk_is_int'       => false,
				'pk_cols'         => array(),
				'last_pk'         => null,
				'offset'          => 0,
				'generated_cols'  => array(),
				'create_sql'      => '',
			);
		}

		$job = array(
			'id'                  => $id,
			'status'              => 'queued',
			'created_at'          => $now,
			'updated_at'          => $now,
			'verified_at'         => '',
			'storage_type'        => $storage['type'],
			'warnings'            => $warnings,
			'table_prefix'        => (string) $wpdb->prefix,
			'tables'              => $table_states,
			'current_index'       => 0,
			'tables_done'         => 0,
			'total_rows'          => 0,
			'total_bytes'         => 0,
			'estimated_bytes'     => $estimated,
			'free_bytes'          => null === $free ? null : (int) $free,
			'required_bytes'      => $required,
			'consistent_snapshot' => false,
			'consistency_warning' => self::consistency_warning_text( false ),
			'writes_detected'     => false,
			'manifest_sha256'     => '',
			'error'               => '',
		);

		if ( null === $free || $free < $required ) {
			$job['status']     = 'failed';
			$job['error']      = 'wpcmcp_backup_insufficient_space';
			$job['updated_at'] = gmdate( 'c' );
			self::save_job( $job );
			self::audit( 'backup-create', 'create', $id, array(), array( 'status' => 'failed' ), 'failed', $job['error'] );
			return new WP_Error(
				'wpcmcp_backup_insufficient_space',
				'Insufficient free disk space to create a backup safely (requires at least twice the estimated database size).',
				array( 'status' => 507 )
			);
		}

		self::save_job( $job );
		$audit_id = self::audit( 'backup-create', 'create', $id, array(), array( 'status' => 'queued', 'tables_total' => count( $tables ) ), 'success', '' );

		$step = self::run_step( $id, $max_seconds );
		if ( is_wp_error( $step ) ) {
			return $step;
		}

		$job = self::load_job( $id );
		return array(
			'id'                  => $job['id'],
			'status'              => $job['status'],
			'dry_run'             => false,
			'created_at'          => $job['created_at'],
			'updated_at'          => $job['updated_at'],
			'verified_at'         => $job['verified_at'],
			'storage_type'        => $job['storage_type'],
			'warnings'            => $job['warnings'],
			'tables_total'        => count( $job['tables'] ),
			'tables_done'         => (int) $job['tables_done'],
			'total_rows'          => (int) $job['total_rows'],
			'total_bytes'         => (int) $job['total_bytes'],
			'estimated_bytes'     => (int) $job['estimated_bytes'],
			'free_bytes'          => $job['free_bytes'],
			'required_bytes'      => (int) $job['required_bytes'],
			'consistent_snapshot' => (bool) $job['consistent_snapshot'],
			'consistency_warning' => (string) $job['consistency_warning'],
			'error'               => (string) $job['error'],
			'audit_request_id'    => $audit_id,
		);
	}

	public static function status( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to view backups.', array( 'status' => 403 ) );
		}
		$input = is_array( $input ) ? $input : array();
		if ( isset( $input['id'] ) && '' !== $input['id'] ) {
			$id = self::validate_id( $input['id'] );
			if ( '' === $id ) {
				return new WP_Error( 'wpcmcp_backup_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
			}
		} else {
			$index = self::load_index();
			$id    = ! empty( $index ) ? end( $index ) : '';
			if ( '' === $id ) {
				return new WP_Error( 'wpcmcp_backup_not_found', 'No backup was found.', array( 'status' => 404 ) );
			}
		}

		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_backup_not_found', 'The backup was not found.', array( 'status' => 404 ) );
		}

		if ( in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
			$step = self::run_step( $id, self::MAX_STEP_SEC );
			if ( is_wp_error( $step ) ) {
				$job = self::load_job( $id );
			} else {
				$job = self::load_job( $id );
			}
		}

		return self::format_status( $job );
	}

	public static function list_backups( $input ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'wpcmcp_forbidden', 'You do not have permission to list backups.', array( 'status' => 403 ) );
		}
		$input = is_array( $input ) ? $input : array();
		$limit = isset( $input['limit'] ) ? max( 1, min( 50, (int) $input['limit'] ) ) : 20;

		$index = array_reverse( self::load_index() );
		$total = count( $index );
		$items = array();
		foreach ( array_slice( $index, 0, $limit ) as $id ) {
			$job = self::load_job( $id );
			if ( ! $job ) {
				continue;
			}
			$items[] = self::format_summary( $job );
		}

		return array(
			'backups' => $items,
			'total'   => $total,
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

	/**
	 * Verify every file hash and row count in a backup against manifest.json.
	 *
	 * @param string $id Backup ID.
	 * @return true|WP_Error
	 */
	public static function verify( $id ) {
		$id = self::validate_id( $id );
		if ( '' === $id ) {
			return new WP_Error( 'wpcmcp_backup_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
		}

		$storage = self::resolve_storage_dir( false );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$backup_dir = $storage['dir'] . DIRECTORY_SEPARATOR . $id;
		if ( ! is_dir( $backup_dir ) ) {
			return new WP_Error( 'wpcmcp_backup_missing', 'The backup directory is missing.', array( 'status' => 404 ) );
		}

		$manifest_path = $backup_dir . DIRECTORY_SEPARATOR . 'manifest.json';
		if ( ! is_file( $manifest_path ) ) {
			return new WP_Error( 'wpcmcp_backup_manifest_missing', 'The backup manifest is missing.', array( 'status' => 500 ) );
		}
		$raw_manifest = @file_get_contents( $manifest_path );
		if ( false === $raw_manifest || '' === $raw_manifest ) {
			return new WP_Error( 'wpcmcp_backup_manifest_corrupt', 'The backup manifest could not be read.', array( 'status' => 500 ) );
		}
		$manifest = json_decode( $raw_manifest, true );
		if ( ! is_array( $manifest ) || ! isset( $manifest['tables'] ) || ! is_array( $manifest['tables'] ) ) {
			return new WP_Error( 'wpcmcp_backup_manifest_corrupt', 'The backup manifest is invalid.', array( 'status' => 500 ) );
		}

		$real_dir = realpath( $backup_dir );
		if ( ! $real_dir ) {
			return new WP_Error( 'wpcmcp_backup_missing', 'The backup directory is missing.', array( 'status' => 404 ) );
		}

		foreach ( $manifest['tables'] as $table_name => $meta ) {
			if ( ! is_array( $meta ) || empty( $meta['file'] ) || empty( $meta['sha256'] ) || ! isset( $meta['rows'] ) ) {
				return new WP_Error( 'wpcmcp_backup_manifest_corrupt', 'A table entry in the backup manifest is invalid.', array( 'status' => 500 ) );
			}
			$file_name = basename( (string) $meta['file'] );
			if ( $file_name !== (string) $meta['file'] || ! preg_match( '/\At-[a-f0-9]{16}\.sql\.gz\z/', $file_name ) ) {
				return new WP_Error( 'wpcmcp_backup_file_invalid', 'A backup file reference is invalid.', array( 'status' => 500 ) );
			}
			$file_path = realpath( $real_dir . DIRECTORY_SEPARATOR . $file_name );
			if ( ! $file_path || ! is_file( $file_path ) || ! self::inside_dir( $file_path, $real_dir ) ) {
				return new WP_Error( 'wpcmcp_backup_file_missing', 'A backup table file is missing.', array( 'status' => 500 ) );
			}

			$actual_hash = @hash_file( 'sha256', $file_path );
			if ( ! is_string( $actual_hash ) || ! hash_equals( strtolower( (string) $meta['sha256'] ), strtolower( $actual_hash ) ) ) {
				return new WP_Error( 'wpcmcp_backup_hash_mismatch', 'A backup file failed integrity verification.', array( 'status' => 500 ) );
			}

			$gz = @file_get_contents( $file_path );
			if ( false === $gz ) {
				return new WP_Error( 'wpcmcp_backup_file_unreadable', 'A backup file could not be read back.', array( 'status' => 500 ) );
			}
			$sql = @gzdecode( $gz );
			if ( false === $sql ) {
				return new WP_Error( 'wpcmcp_backup_file_corrupt', 'A backup file could not be decompressed.', array( 'status' => 500 ) );
			}

			if ( ! preg_match( '/-- WPCMCP_ROWS:(\d+)\s*\z/', $sql, $m ) ) {
				return new WP_Error( 'wpcmcp_backup_count_missing', 'A backup file is missing its row count footer.', array( 'status' => 500 ) );
			}
			if ( (int) $m[1] !== (int) $meta['rows'] ) {
				return new WP_Error( 'wpcmcp_backup_count_mismatch', 'A backup file row count does not match the manifest.', array( 'status' => 500 ) );
			}
		}

		return true;
	}

	/**
	 * Return the most recent verified backup summary within $max_age seconds, or null.
	 *
	 * @param int $max_age Maximum age in seconds (0 for no age limit).
	 * @return array|null
	 */
	public static function latest_verified( $max_age = 3600 ) {
		$max_age = (int) $max_age;
		$index   = array_reverse( self::load_index() );
		$now     = time();
		foreach ( $index as $id ) {
			$job = self::load_job( $id );
			if ( ! $job || 'verified' !== $job['status'] || empty( $job['verified_at'] ) ) {
				continue;
			}
			if ( $max_age > 0 ) {
				$ts = strtotime( $job['verified_at'] );
				if ( false === $ts || ( $now - $ts ) > $max_age ) {
					continue;
				}
			}
			return self::format_summary( $job );
		}
		return null;
	}

	private static function run_step( $id, $max_seconds ) {
		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_backup_not_found', 'The backup was not found.', array( 'status' => 404 ) );
		}

		$wpdb = self::wpdb();
		if ( ! $wpdb ) {
			return self::fail_job( $job, 'wpcmcp_backup_db_unavailable', 'The database connection is unavailable.', '' );
		}

		$storage = self::resolve_storage_dir( true );
		if ( is_wp_error( $storage ) ) {
			return self::fail_job( $job, $storage->get_error_code(), $storage->get_error_message(), '' );
		}

		$backup_dir = $storage['dir'] . DIRECTORY_SEPARATOR . $job['id'];
		if ( ! is_dir( $backup_dir ) && ! wp_mkdir_p( $backup_dir ) ) {
			return self::fail_job( $job, 'wpcmcp_backup_dir_unavailable', 'Could not create the backup directory.', $backup_dir );
		}

		$job['status']     = 'running';
		$job['updated_at'] = gmdate( 'c' );
		self::save_job( $job );

		$started = microtime( true );
		$total   = count( $job['tables'] );

		while ( $job['current_index'] < $total ) {
			$idx   = (int) $job['current_index'];
			$table = &$job['tables'][ $idx ];

			$res = self::dump_table_step( $wpdb, $backup_dir, $table, $started, $max_seconds );
			if ( is_wp_error( $res ) ) {
				unset( $table );
				return self::fail_job( $job, $res->get_error_code(), $res->get_error_message(), $backup_dir );
			}

			if ( ! empty( $table['writes_detected'] ) ) {
				$job['writes_detected']     = true;
				$job['consistency_warning'] = self::consistency_warning_text( true );
			}

			if ( 'done' === $table['status'] ) {
				$job['tables_done']   = (int) $job['tables_done'] + 1;
				$job['total_rows']    = (int) $job['total_rows'] + (int) $table['rows'];
				$job['total_bytes']   = (int) $job['total_bytes'] + (int) $table['bytes'];
				$job['current_index'] = $idx + 1;
			}
			unset( $table );

			$job['updated_at'] = gmdate( 'c' );
			self::save_job( $job );

			if ( $job['current_index'] < $total ) {
				$elapsed = microtime( true ) - $started;
				$yield   = ( $elapsed >= $max_seconds );
				$yield   = (bool) apply_filters( 'wpcmcp_backup_should_yield', $yield, (int) $job['tables_done'], $total, $job['id'] );
				if ( $yield ) {
					if ( function_exists( 'wp_schedule_single_event' ) ) {
						wp_schedule_single_event( time() + 5, self::CRON_HOOK, array( $job['id'] ) );
					}
					return $job;
				}
			}
		}

		// All tables dumped: write manifest.json and verify every file by reading it back.
		$manifest = self::build_manifest( $wpdb, $job );
		$json     = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			return self::fail_job( $job, 'wpcmcp_backup_manifest_failed', 'Could not encode backup manifest.', $backup_dir );
		}
		$manifest_path = $backup_dir . DIRECTORY_SEPARATOR . 'manifest.json';
		if ( ! self::atomic_write( $manifest_path, $json ) ) {
			return self::fail_job( $job, 'wpcmcp_backup_write_failed', 'Could not write backup manifest.', $backup_dir );
		}

		$job['manifest_sha256'] = hash( 'sha256', $json );
		$verify                 = self::verify( $job['id'] );
		if ( is_wp_error( $verify ) ) {
			return self::fail_job( $job, $verify->get_error_code(), $verify->get_error_message(), $backup_dir );
		}

		$now                = gmdate( 'c' );
		$job['status']      = 'verified';
		$job['verified_at'] = $now;
		$job['updated_at']  = $now;
		self::save_job( $job );

		self::audit(
			'backup-create',
			'verify',
			$job['id'],
			array(),
			array(
				'status'       => 'verified',
				'tables_done'  => (int) $job['tables_done'],
				'total_rows'   => (int) $job['total_rows'],
				'total_bytes'  => (int) $job['total_bytes'],
				'manifest_sha' => $job['manifest_sha256'],
			),
			'success',
			''
		);

		return $job;
	}

	private static function dump_table_step( $wpdb, $backup_dir, &$table, $started, $max_seconds ) {
		$name      = (string) $table['name'];
		$safe_name = self::quote_ident( $name );
		$part_path = $backup_dir . DIRECTORY_SEPARATOR . $table['file'] . '.part';
		$gz_path   = $backup_dir . DIRECTORY_SEPARATOR . $table['file'];

		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$safe_name}", 'ARRAY_A' );
		if ( ! is_array( $columns ) ) {
			return new WP_Error( 'wpcmcp_backup_read_failed', 'Could not inspect table columns.', array( 'status' => 500 ) );
		}

		$col_names      = array();
		$col_map        = array();
		$generated_cols = array();
		$pk_cols        = array();

		foreach ( $columns as $col ) {
			$field = isset( $col['Field'] ) ? (string) $col['Field'] : '';
			$extra = isset( $col['Extra'] ) ? (string) $col['Extra'] : '';
			$key   = isset( $col['Key'] ) ? (string) $col['Key'] : '';
			if ( '' === $field ) {
				continue;
			}
			if ( '' !== $extra && ( false !== stripos( $extra, 'GENERATED' ) || false !== stripos( $extra, 'VIRTUAL' ) || false !== stripos( $extra, 'STORED' ) ) ) {
				$generated_cols[] = $field;
			} else {
				$col_names[]      = $field;
				$col_map[ $field ] = $col;
			}
			if ( 'PRI' === strtoupper( $key ) ) {
				$pk_cols[] = $col;
			}
		}

		if ( 'pending' === $table['status'] ) {
			$create_row = $wpdb->get_row( "SHOW CREATE TABLE {$safe_name}", 'ARRAY_A' );
			$create_sql = is_array( $create_row ) && isset( $create_row['Create Table'] ) ? (string) $create_row['Create Table'] : '';

			$table['create_sql']     = $create_sql;
			$table['generated_cols'] = $generated_cols;
			$table['start_count']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$safe_name}" );
			$table['pk_cols']        = array_map(
				static function ( $c ) {
					return (string) $c['Field'];
				},
				$pk_cols
			);
			if ( 1 === count( $pk_cols ) ) {
				$table['pk_col']    = (string) $pk_cols[0]['Field'];
				$type               = isset( $pk_cols[0]['Type'] ) ? strtolower( (string) $pk_cols[0]['Type'] ) : '';
				$table['pk_is_int'] = ( 1 === preg_match( '/^(tiny|small|medium|big)?int\b/', $type ) );
			}
			$table['status'] = 'running';

			$header = "-- WPCMCP_TABLE:{$name}\n";
			if ( '' !== $create_sql ) {
				$header .= $create_sql . ";\n";
			}
			if ( ! self::write_chunk( $part_path, $header, false ) ) {
				return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write backup table header.', array( 'status' => 500 ) );
			}
		}

		$quoted_cols = array_map( array( __CLASS__, 'quote_ident' ), $col_names );
		$insert_head = 'INSERT INTO ' . $safe_name . ' (' . implode( ', ', $quoted_cols ) . ') VALUES ';

		while ( true ) {
			$query = self::build_chunk_query( $wpdb, $safe_name, $table, self::DEFAULT_CHUNK );
			$rows  = $wpdb->get_results( $query, 'ARRAY_A' );
			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}

			$sql_chunk = '';
			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $col_names as $field ) {
					$val      = array_key_exists( $field, $row ) ? $row[ $field ] : null;
					$values[] = self::encode_value( $val, $col_map[ $field ] );
				}
				$sql_chunk .= $insert_head . '(' . implode( ', ', $values ) . ");\n";
				$table['rows']++;

				if ( '' !== $table['pk_col'] && array_key_exists( $table['pk_col'], $row ) ) {
					$table['last_pk'] = $row[ $table['pk_col'] ];
				} else {
					$table['offset'] = (int) $table['offset'] + 1;
				}
			}

			if ( ! self::write_chunk( $part_path, $sql_chunk, true ) ) {
				return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write backup data chunk.', array( 'status' => 500 ) );
			}

			if ( count( $rows ) < self::DEFAULT_CHUNK ) {
				break;
			}
			if ( ( microtime( true ) - $started ) >= $max_seconds ) {
				return true;
			}
		}

		$end_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$safe_name}" );
		if ( null !== $table['start_count'] && ( $end_count !== (int) $table['start_count'] || (int) $table['rows'] !== (int) $table['start_count'] ) ) {
			$table['writes_detected'] = true;
		}

		$footer = "-- WPCMCP_ROWS:" . (int) $table['rows'] . "\n";
		if ( ! self::write_chunk( $part_path, $footer, true ) ) {
			return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write backup table footer.', array( 'status' => 500 ) );
		}

		$raw_sql = @file_get_contents( $part_path );
		if ( false === $raw_sql ) {
			return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not read temporary backup file for compression.', array( 'status' => 500 ) );
		}
		$gz_data = @gzencode( $raw_sql, 6 );
		if ( false === $gz_data ) {
			return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not compress backup table file.', array( 'status' => 500 ) );
		}
		if ( ! self::atomic_write( $gz_path, $gz_data ) ) {
			return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write compressed backup file.', array( 'status' => 500 ) );
		}

		@unlink( $part_path );

		$table['raw_bytes'] = strlen( $raw_sql );
		$table['bytes']     = strlen( $gz_data );
		$table['sha256']    = hash( 'sha256', $gz_data );
		$table['status']    = 'done';

		return true;
	}

	private static function build_chunk_query( $wpdb, $safe_name, $table, $limit ) {
		$limit = max( 1, (int) $limit );
		if ( '' !== $table['pk_col'] ) {
			$pk = self::quote_ident( $table['pk_col'] );
			if ( null !== $table['last_pk'] ) {
				if ( $table['pk_is_int'] ) {
					return $wpdb->prepare(
						"SELECT * FROM {$safe_name} WHERE {$pk} > %d ORDER BY {$pk} ASC LIMIT %d",
						(int) $table['last_pk'],
						$limit
					);
				}
				return $wpdb->prepare(
					"SELECT * FROM {$safe_name} WHERE {$pk} > %s ORDER BY {$pk} ASC LIMIT %d",
					(string) $table['last_pk'],
					$limit
				);
			}
			return $wpdb->prepare(
				"SELECT * FROM {$safe_name} ORDER BY {$pk} ASC LIMIT %d",
				$limit
			);
		}
		return $wpdb->prepare(
			"SELECT * FROM {$safe_name} LIMIT %d OFFSET %d",
			$limit,
			(int) $table['offset']
		);
	}

	private static function encode_value( $value, $col ) {
		if ( null === $value ) {
			return 'NULL';
		}
		$str = (string) $value;
		if ( '' === $str ) {
			return "''";
		}

		$type      = isset( $col['Type'] ) ? strtolower( (string) $col['Type'] ) : '';
		$is_binary = ( 1 === preg_match( '/\b(binary|varbinary|tinyblob|blob|mediumblob|longblob|bit|geometry|point)\b/', $type ) );
		$has_nul   = ( false !== strpos( $str, "\0" ) );
		$valid_utf = ( 1 === @preg_match( '//u', $str ) );

		if ( $is_binary || $has_nul || ! $valid_utf ) {
			return '0x' . bin2hex( $str );
		}

		$escaped = strtr(
			$str,
			array(
				'\\'   => '\\\\',
				"'"    => "\\'",
				"\r"   => '\\r',
				"\n"   => '\\n',
				"\t"   => '\\t',
				"\0"   => '\\0',
				"\x1a" => '\\Z',
			)
		);
		return "'" . $escaped . "'";
	}

	private static function write_chunk( $path, $data, $append ) {
		if ( apply_filters( 'wpcmcp_backup_force_write_error', false, $path ) ) {
			return false;
		}
		$flags   = $append ? ( FILE_APPEND | LOCK_EX ) : LOCK_EX;
		$written = @file_put_contents( $path, $data, $flags );
		return ( false !== $written && $written === strlen( $data ) );
	}

	private static function atomic_write( $path, $data ) {
		if ( apply_filters( 'wpcmcp_backup_force_write_error', false, $path ) ) {
			return false;
		}
		$tmp     = $path . '.tmp.' . bin2hex( random_bytes( 4 ) );
		$written = @file_put_contents( $tmp, $data, LOCK_EX );
		if ( false === $written || $written !== strlen( $data ) ) {
			@unlink( $tmp );
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	private static function resolve_storage_dir( $create ) {
		$warnings = array();
		if ( defined( 'WPCMCP_BACKUP_DIR' ) && is_string( WPCMCP_BACKUP_DIR ) && '' !== trim( WPCMCP_BACKUP_DIR ) ) {
			$dir = rtrim( trim( WPCMCP_BACKUP_DIR ), '/\\' );
			if ( defined( 'ABSPATH' ) && self::inside_dir( $dir, rtrim( ABSPATH, '/\\' ) ) ) {
				return new WP_Error( 'wpcmcp_backup_dir_unsafe', 'WPCMCP_BACKUP_DIR must be outside the web root.', array( 'status' => 500 ) );
			}
			if ( $create && ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return new WP_Error( 'wpcmcp_backup_dir_unavailable', 'The configured backup directory could not be created.', array( 'status' => 500 ) );
			}
			return array(
				'dir'      => $dir,
				'url'      => '',
				'type'     => 'external',
				'warnings' => $warnings,
			);
		}

		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return new WP_Error( 'wpcmcp_backup_dir_unavailable', 'The uploads directory is unavailable.', array( 'status' => 500 ) );
		}
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return new WP_Error( 'wpcmcp_backup_dir_unavailable', 'The uploads directory is unavailable.', array( 'status' => 500 ) );
		}

		$folder = get_option( self::OPT_FOLDER, '' );
		if ( ! is_string( $folder ) || ! preg_match( '/\Awpcmcp-backups-[a-f0-9]{32}\z/', $folder ) ) {
			$folder = 'wpcmcp-backups-' . bin2hex( random_bytes( 16 ) );
			update_option( self::OPT_FOLDER, $folder );
		}

		$dir = rtrim( (string) $upload['basedir'], '/\\' ) . DIRECTORY_SEPARATOR . $folder;
		$url = isset( $upload['baseurl'] ) ? rtrim( (string) $upload['baseurl'], '/' ) . '/' . $folder : '';

		if ( $create ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return new WP_Error( 'wpcmcp_backup_dir_unavailable', 'Could not create the backup folder inside uploads.', array( 'status' => 500 ) );
			}
			@chmod( $dir, 0700 );
			self::write_deny_rules( $dir );
		}

		$warnings[] = 'Backup folder is inside uploads. On nginx, configure a server location deny rule because .htaccess is ignored.';

		return array(
			'dir'      => $dir,
			'url'      => $url,
			'type'     => 'uploads',
			'warnings' => $warnings,
		);
	}

	private static function write_deny_rules( $dir ) {
		$htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! is_file( $htaccess ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
			@file_put_contents( $htaccess, $rules, LOCK_EX );
		}
		$index = $dir . DIRECTORY_SEPARATOR . 'index.php';
		if ( ! is_file( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n", LOCK_EX );
		}
		$web_config = $dir . DIRECTORY_SEPARATOR . 'web.config';
		if ( ! is_file( $web_config ) ) {
			$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
			@file_put_contents( $web_config, $xml, LOCK_EX );
		}
	}

	private static function check_http_exposure( $storage ) {
		$warnings = array();
		if ( 'uploads' !== $storage['type'] || '' === $storage['url'] || ! function_exists( 'wp_remote_get' ) ) {
			return array( 'warnings' => $warnings );
		}

		$probe_name  = 'probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$probe_token = bin2hex( random_bytes( 16 ) );
		$probe_path  = $storage['dir'] . DIRECTORY_SEPARATOR . $probe_name;
		$probe_url   = $storage['url'] . '/' . $probe_name;

		if ( false === @file_put_contents( $probe_path, $probe_token, LOCK_EX ) ) {
			$warnings[] = 'Could not write HTTP exposure probe file.';
			return array( 'warnings' => $warnings );
		}

		$response = wp_remote_get(
			$probe_url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);
		@unlink( $probe_path );

		if ( is_wp_error( $response ) ) {
			$warnings[] = 'Could not verify HTTP blocking automatically.';
			return array( 'warnings' => $warnings );
		}

		$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		$body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '';

		if ( 200 === $code || ( '' !== $probe_token && false !== strpos( $body, $probe_token ) ) ) {
			self::delete_dir_contents( $storage['dir'] );
			return new WP_Error(
				'wpcmcp_backup_http_exposed',
				'Backup files appear reachable over HTTP and have been deleted. Configure WPCMCP_BACKUP_DIR outside the web root or block access in your web server.',
				array( 'status' => 500 )
			);
		}

		return array( 'warnings' => $warnings );
	}

	private static function get_prefix_table_statuses( $wpdb ) {
		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$sql  = $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $like );
		$rows = $wpdb->get_results( $sql, 'ARRAY_A' );
		$out  = array();
		if ( is_array( $rows ) && ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				$name = isset( $row['Name'] ) ? (string) $row['Name'] : '';
				if ( '' === $name || 0 !== strpos( $name, (string) $wpdb->prefix ) ) {
					continue;
				}
				$out[ $name ] = array(
					'engine'       => isset( $row['Engine'] ) ? (string) $row['Engine'] : '',
					'data_length'  => isset( $row['Data_length'] ) ? (int) $row['Data_length'] : 0,
					'index_length' => isset( $row['Index_length'] ) ? (int) $row['Index_length'] : 0,
				);
			}
			return $out;
		}

		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		foreach ( is_array( $tables ) ? $tables : array() as $name ) {
			$name = (string) $name;
			if ( 0 !== strpos( $name, (string) $wpdb->prefix ) ) {
				continue;
			}
			$out[ $name ] = array(
				'engine'       => '',
				'data_length'  => 0,
				'index_length' => 0,
			);
		}
		return $out;
	}

	private static function build_manifest( $wpdb, $job ) {
		$tables = array();
		foreach ( $job['tables'] as $t ) {
			$tables[ $t['name'] ] = array(
				'file'              => $t['file'],
				'sha256'            => $t['sha256'],
				'bytes'             => (int) $t['bytes'],
				'raw_bytes'         => (int) $t['raw_bytes'],
				'rows'              => (int) $t['rows'],
				'engine'            => (string) $t['engine'],
				'transactional'     => (bool) $t['transactional'],
				'writes_detected'   => (bool) $t['writes_detected'],
				'generated_columns' => array_values( (array) $t['generated_cols'] ),
				'create_sql'        => (string) $t['create_sql'],
			);
		}

		return array(
			'version'             => self::FORMAT_VERSION,
			'id'                  => $job['id'],
			'created_at'          => $job['created_at'],
			'completed_at'        => gmdate( 'c' ),
			'wp_version'          => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			'php_version'         => PHP_VERSION,
			'mysql_version'       => method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '',
			'table_prefix'        => (string) $job['table_prefix'],
			'consistent_snapshot' => false,
			'consistency_warning' => (string) $job['consistency_warning'],
			'tables'              => $tables,
		);
	}

	private static function fail_job( $job, $code, $message, $backup_dir ) {
		if ( '' !== $backup_dir && is_dir( $backup_dir ) ) {
			self::delete_dir( $backup_dir );
		}
		$job['status']     = 'failed';
		$job['error']      = sanitize_key( (string) $code );
		$job['updated_at'] = gmdate( 'c' );
		self::save_job( $job );
		self::audit( 'backup-create', 'fail', $job['id'], array(), array( 'status' => 'failed' ), 'failed', $job['error'] );
		return new WP_Error( $code, $message, array( 'status' => 500 ) );
	}

	private static function get_free_space( $dir ) {
		$free = @disk_free_space( $dir );
		$free = apply_filters( 'wpcmcp_backup_free_space', $free, $dir );
		if ( false === $free || null === $free || ! is_numeric( $free ) ) {
			return null;
		}
		return (int) $free;
	}

	private static function delete_dir_contents( $dir ) {
		if ( ! is_dir( $dir ) ) {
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
			if ( is_dir( $path ) ) {
				self::delete_dir( $path );
			} else {
				@unlink( $path );
			}
		}
	}

	private static function delete_dir( $dir ) {
		self::delete_dir_contents( $dir );
		@rmdir( $dir );
	}

	private static function consistency_warning_text( $writes_detected ) {
		if ( $writes_detected ) {
			return 'Backup is not a single moment snapshot. Rows were written while the dump ran, and non-transactional tables cannot provide a consistent point-in-time view.';
		}
		return 'Backup is not a single moment snapshot across tables without a transaction or across multi-step dumps.';
	}

	private static function format_status( $job ) {
		$tables = array();
		$current = '';
		foreach ( $job['tables'] as $t ) {
			if ( '' === $current && 'done' !== $t['status'] ) {
				$current = (string) $t['name'];
			}
			$tables[] = array(
				'name'            => (string) $t['name'],
				'rows'            => (int) $t['rows'],
				'bytes'           => (int) $t['bytes'],
				'sha256'          => (string) $t['sha256'],
				'status'          => (string) $t['status'],
				'engine'          => (string) $t['engine'],
				'transactional'   => (bool) $t['transactional'],
				'writes_detected' => (bool) $t['writes_detected'],
			);
		}
		return array(
			'id'                  => (string) $job['id'],
			'status'              => (string) $job['status'],
			'created_at'          => (string) $job['created_at'],
			'updated_at'          => (string) $job['updated_at'],
			'verified_at'         => (string) $job['verified_at'],
			'storage_type'        => (string) $job['storage_type'],
			'warnings'            => array_values( (array) $job['warnings'] ),
			'tables_total'        => count( $job['tables'] ),
			'tables_done'         => (int) $job['tables_done'],
			'current_table'       => $current,
			'total_rows'          => (int) $job['total_rows'],
			'total_bytes'         => (int) $job['total_bytes'],
			'consistent_snapshot' => (bool) $job['consistent_snapshot'],
			'consistency_warning' => (string) $job['consistency_warning'],
			'error'               => (string) $job['error'],
			'manifest_sha256'     => (string) $job['manifest_sha256'],
			'tables'              => $tables,
		);
	}

	private static function format_summary( $job ) {
		return array(
			'id'                  => (string) $job['id'],
			'status'              => (string) $job['status'],
			'created_at'          => (string) $job['created_at'],
			'verified_at'         => (string) $job['verified_at'],
			'tables_total'        => count( $job['tables'] ),
			'tables_done'         => (int) $job['tables_done'],
			'total_rows'          => (int) $job['total_rows'],
			'total_bytes'         => (int) $job['total_bytes'],
			'consistent_snapshot' => (bool) $job['consistent_snapshot'],
			'storage_type'        => (string) $job['storage_type'],
			'error'               => (string) $job['error'],
		);
	}

	private static function save_job( $job ) {
		$id = $job['id'];
		update_option( self::OPT_JOB_PREFIX . $id, $job );
		$index = self::load_index();
		if ( ! in_array( $id, $index, true ) ) {
			$index[] = $id;
			if ( count( $index ) > self::MAX_JOBS_KEPT ) {
				$index = array_slice( $index, -self::MAX_JOBS_KEPT );
			}
			update_option( self::OPT_INDEX, $index );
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

	private static function validate_id( $id ) {
		if ( ! is_string( $id ) ) {
			return '';
		}
		return 1 === preg_match( '/\A[a-f0-9]{16,32}\z/', $id ) ? $id : '';
	}

	private static function table_filename( $table_name ) {
		return 't-' . substr( hash( 'sha256', (string) $table_name ), 0, 16 ) . '.sql.gz';
	}

	private static function quote_ident( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	private static function inside_dir( $path, $dir ) {
		$real_path = str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $path );
		$real_dir  = rtrim( str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $dir ), '/\\' ) . DIRECTORY_SEPARATOR;
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			return 0 === strpos( strtolower( $real_path ), strtolower( $real_dir ) );
		}
		return 0 === strpos( $real_path, $real_dir );
	}

	private static function wpdb() {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
	}

	private static function audit( $ability, $op, $id, $before, $after, $status, $error ) {
		if ( class_exists( 'WPCMCP_Audit' ) ) {
			return WPCMCP_Audit::log( $ability, $op, 'backup', (string) $id, $before, $after, $status, (string) $error, 0 );
		}
		return '';
	}
}
