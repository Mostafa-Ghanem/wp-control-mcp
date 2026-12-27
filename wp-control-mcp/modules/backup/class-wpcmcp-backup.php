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
	/* Rows per query, and the size a chunk should have. Rows with large text start with fewer rows, so they fit in memory. */
	const DEFAULT_CHUNK   = 500;
	const LARGE_ROW_CHUNK = 50;
	const CHUNK_BYTES     = 4194304;
	/* The Google access token (WPCMCP_Google_Auth::TOKEN_KEY_PREFIX) is a transient. It must not end up in a dump. */
	const OMITTED_OPTIONS = array( '_transient_wpcmcp_gtok_', '_transient_timeout_wpcmcp_gtok_' );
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
		if ( is_wp_error( $table_statuses ) ) {
			return $table_statuses;
		}
		$tables = array_keys( $table_statuses );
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
		$warnings = $storage['warnings'];
		if ( 'utf8mb4' !== self::connection_charset( $wpdb ) ) {
			$warnings[] = 'The database connection does not use utf8mb4, so characters outside its character set, such as emoji, are read as question marks. Set DB_CHARSET to utf8mb4.';
		}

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
				'is_view'         => ! empty( $table_statuses[ $tname ]['is_view'] ),
				'chunk'           => 0,
				'part_bytes'      => 0,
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
			$job['error']      = null === $free ? 'wpcmcp_backup_space_unknown' : 'wpcmcp_backup_insufficient_space';
			$job['updated_at'] = gmdate( 'c' );
			self::save_job( $job );
			self::audit( 'backup-create', 'create', $id, array(), array( 'status' => 'failed' ), 'failed', $job['error'] );
			return new WP_Error(
				$job['error'],
				null === $free ? 'The free disk space could not be read, so no backup was started.' : 'Insufficient free disk space to create a backup safely (requires at least twice the estimated database size).',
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
			self::run_step( $id, self::MAX_STEP_SEC );
			$job = self::load_job( $id );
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
		$found = self::read_manifest( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		foreach ( $found['tables'] as $table_name => $meta ) {
			$checked = self::check_table_file( $found['dir'] . DIRECTORY_SEPARATOR . $meta['file'], (string) $table_name, $meta );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		return true;
	}

	/* The manifest of a backup, after checking that it is the one that was written and that every file is there in full size. */
	private static function read_manifest( $id ) {
		$id = self::validate_id( $id );
		if ( '' === $id ) {
			return new WP_Error( 'wpcmcp_backup_invalid_id', 'The backup ID is invalid.', array( 'status' => 400 ) );
		}
		$storage = self::resolve_storage_dir( false );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$real_dir = realpath( $storage['dir'] . DIRECTORY_SEPARATOR . $id );
		if ( ! $real_dir || ! is_dir( $real_dir ) ) {
			return new WP_Error( 'wpcmcp_backup_missing', 'The backup directory is missing.', array( 'status' => 404 ) );
		}
		$raw = is_file( $real_dir . DIRECTORY_SEPARATOR . 'manifest.json' ) ? @file_get_contents( $real_dir . DIRECTORY_SEPARATOR . 'manifest.json' ) : false;
		if ( false === $raw ) {
			return new WP_Error( 'wpcmcp_backup_manifest_missing', 'The backup manifest is missing.', array( 'status' => 500 ) );
		}
		$job      = self::load_job( $id );
		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) || empty( $manifest['tables'] ) || ! is_array( $manifest['tables'] ) || ( $job && ! hash_equals( (string) $job['manifest_sha256'], hash( 'sha256', $raw ) ) ) ) {
			return new WP_Error( 'wpcmcp_backup_manifest_corrupt', 'The backup manifest is invalid.', array( 'status' => 500 ) );
		}
		clearstatcache();
		foreach ( $manifest['tables'] as $meta ) {
			if ( ! is_array( $meta ) || empty( $meta['file'] ) || empty( $meta['sha256'] ) || ! isset( $meta['rows'], $meta['bytes'] ) ) {
				return new WP_Error( 'wpcmcp_backup_manifest_corrupt', 'A table entry in the backup manifest is invalid.', array( 'status' => 500 ) );
			}
			if ( ! preg_match( '/\At-[a-f0-9]{16}\.sql\.gz\z/', (string) $meta['file'] ) ) {
				return new WP_Error( 'wpcmcp_backup_file_invalid', 'A backup file reference is invalid.', array( 'status' => 500 ) );
			}
			$path = $real_dir . DIRECTORY_SEPARATOR . $meta['file'];
			if ( is_link( $path ) || ! is_file( $path ) ) {
				return new WP_Error( 'wpcmcp_backup_file_missing', 'A backup table file is missing.', array( 'status' => 500 ) );
			}
			if ( filesize( $path ) !== (int) $meta['bytes'] ) {
				return new WP_Error( 'wpcmcp_backup_hash_mismatch', 'A backup file failed integrity verification.', array( 'status' => 500 ) );
			}
		}
		return array( 'dir' => $real_dir, 'tables' => $manifest['tables'] );
	}

	/*
	 * Reads one file back: its hash, and the rows that are really in it. Line breaks inside values are escaped, so each row
	 * is one line. The file is read line by line, so its size does not matter for memory.
	 */
	private static function check_table_file( $path, $table_name, $meta ) {
		$hash = @hash_file( 'sha256', $path );
		if ( ! is_string( $hash ) || ! hash_equals( (string) $meta['sha256'], $hash ) ) {
			return new WP_Error( 'wpcmcp_backup_hash_mismatch', 'A backup file failed integrity verification.', array( 'status' => 500 ) );
		}
		$handle = @gzopen( $path, 'rb' );
		if ( ! $handle ) {
			return new WP_Error( 'wpcmcp_backup_file_unreadable', 'A backup file could not be read back.', array( 'status' => 500 ) );
		}
		$insert = 'INSERT INTO ' . self::quote_ident( $table_name ) . ' (';
		$rows   = 0;
		$last   = '';
		while ( false !== ( $line = gzgets( $handle ) ) ) {
			if ( 0 === strncmp( $line, $insert, strlen( $insert ) ) ) {
				++$rows;
			}
			$last = $line;
		}
		gzclose( $handle );
		if ( ! preg_match( '/\A-- WPCMCP_ROWS:(\d+)\n\z/', $last, $m ) ) {
			return new WP_Error( 'wpcmcp_backup_count_missing', 'A backup file is missing its row count footer.', array( 'status' => 500 ) );
		}
		if ( (int) $m[1] !== (int) $meta['rows'] || $rows !== (int) $meta['rows'] ) {
			return new WP_Error( 'wpcmcp_backup_count_mismatch', 'A backup file row count does not match the manifest.', array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Return the most recent verified backup summary within $max_age seconds, or null. A backup whose files are gone or
	 * have another size is passed over. The full check of every hash is verify().
	 *
	 * @param int $max_age Maximum age in seconds (0 for no age limit).
	 * @return array|null
	 */
	public static function latest_verified( $max_age = 3600 ) {
		$max_age = (int) $max_age;
		$now     = time();
		foreach ( array_reverse( self::load_index() ) as $id ) {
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
			if ( ! is_wp_error( self::read_manifest( $id ) ) ) {
				return self::format_summary( $job );
			}
		}
		return null;
	}

	/* Cron and backup-status can run at the same time. Only one of them may write, and the lock goes away with its process. */
	private static function run_step( $id, $max_seconds ) {
		$job = self::load_job( $id );
		if ( ! $job ) {
			return new WP_Error( 'wpcmcp_backup_not_found', 'The backup was not found.', array( 'status' => 404 ) );
		}
		$storage = self::resolve_storage_dir( true );
		if ( is_wp_error( $storage ) ) {
			return self::fail_job( $job, $storage->get_error_code(), $storage->get_error_message(), '' );
		}
		// Planned before the work, so a step that is killed is continued by cron.
		self::schedule( $id, 60 );
		$lock = @fopen( $storage['dir'] . DIRECTORY_SEPARATOR . 'backup.lock', 'c' );
		if ( ! $lock ) {
			return self::fail_job( $job, 'wpcmcp_backup_write_failed', 'Could not write in the backup directory.', '' );
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			return $job;
		}
		try {
			// The other process may have moved on after this request first read the job.
			wp_cache_delete( self::OPT_JOB_PREFIX . $id, 'options' );
			$job = self::load_job( $id );
			if ( ! $job || ! in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
				self::schedule( $id, 0 );
				return $job;
			}
			return self::advance( $job, $storage['dir'] . DIRECTORY_SEPARATOR . $id, $max_seconds );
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

	private static function advance( $job, $backup_dir, $max_seconds ) {
		$wpdb = self::wpdb();
		if ( ! $wpdb ) {
			return self::fail_job( $job, 'wpcmcp_backup_db_unavailable', 'The database connection is unavailable.', $backup_dir );
		}
		if ( ! is_dir( $backup_dir ) && ! wp_mkdir_p( $backup_dir ) ) {
			return self::fail_job( $job, 'wpcmcp_backup_dir_unavailable', 'Could not create the backup directory.', $backup_dir );
		}
		// Other accounts on a shared server must not read the dump.
		@chmod( $backup_dir, 0700 );

		$job['status']     = 'running';
		$job['updated_at'] = gmdate( 'c' );
		self::save_job( $job );

		$started = microtime( true );
		$total   = count( $job['tables'] );

		while ( $job['current_index'] < $total ) {
			$idx   = (int) $job['current_index'];
			$table = &$job['tables'][ $idx ];

			if ( 'dumped' === $table['status'] ) {
				$res = self::check_table_file( $backup_dir . DIRECTORY_SEPARATOR . $table['file'], (string) $table['name'], $table );
				if ( true === $res ) {
					$table['status'] = 'done';
				}
			} else {
				$res = self::dump_table_step( $wpdb, $backup_dir, $table, $started, $max_seconds );
			}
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
				$yield = ( microtime( true ) - $started ) >= $max_seconds;
				$yield = (bool) apply_filters( 'wpcmcp_backup_should_yield', $yield, (int) $job['tables_done'], $total, $job['id'] );
				if ( $yield ) {
					self::schedule( $job['id'], 5 );
					return $job;
				}
			}
		}

		// Every file was read back after it was written. The manifest comes last, and is read back too.
		$json = wp_json_encode( self::build_manifest( $wpdb, $job ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return self::fail_job( $job, 'wpcmcp_backup_manifest_failed', 'Could not encode backup manifest.', $backup_dir );
		}
		if ( ! self::atomic_write( $backup_dir . DIRECTORY_SEPARATOR . 'manifest.json', $json ) ) {
			return self::fail_job( $job, 'wpcmcp_backup_write_failed', 'Could not write backup manifest.', $backup_dir );
		}
		$job['manifest_sha256'] = hash( 'sha256', $json );
		self::save_job( $job );
		$found = self::read_manifest( $job['id'] );
		if ( is_wp_error( $found ) ) {
			return self::fail_job( $job, $found->get_error_code(), $found->get_error_message(), $backup_dir );
		}

		$now                = gmdate( 'c' );
		$job['status']      = 'verified';
		$job['verified_at'] = $now;
		$job['updated_at']  = $now;
		self::save_job( $job );
		self::schedule( $job['id'], 0 );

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

	/* $wpdb returns an empty list when a query fails, which looks like the end of a table. Every read is checked with this. */
	private static function db_failed( $wpdb ) {
		return isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
	}

	private static function read_error( $message ) {
		return new WP_Error( 'wpcmcp_backup_read_failed', $message, array( 'status' => 500 ) );
	}

	/* The columns of a table: the ones to dump, all types by name, the generated ones, and the primary key. */
	private static function inspect_columns( $wpdb, $safe_name ) {
		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$safe_name}", 'ARRAY_A' );
		if ( self::db_failed( $wpdb ) || ! is_array( $columns ) || ! $columns ) {
			return self::read_error( 'Could not inspect table columns.' );
		}
		$out = array( 'names' => array(), 'types' => array(), 'generated' => array(), 'pk' => array() );
		foreach ( $columns as $col ) {
			$field                  = (string) $col['Field'];
			$out['types'][ $field ] = strtolower( (string) $col['Type'] );
			// Not the word GENERATED alone: MySQL 8 says DEFAULT_GENERATED for a normal column with an expression as default.
			if ( preg_match( '/\b(VIRTUAL|STORED|PERSISTENT)\b/i', isset( $col['Extra'] ) ? (string) $col['Extra'] : '' ) ) {
				$out['generated'][] = $field;
			} else {
				$out['names'][] = $field;
			}
			if ( 'PRI' === strtoupper( isset( $col['Key'] ) ? (string) $col['Key'] : '' ) ) {
				$out['pk'][] = $field;
			}
		}
		return $out;
	}

	private static function dump_table_step( $wpdb, $backup_dir, &$table, $started, $max_seconds ) {
		$name      = (string) $table['name'];
		$safe_name = self::quote_ident( $name );
		$gz_path   = $backup_dir . DIRECTORY_SEPARATOR . $table['file'];
		$part_path = $gz_path . '.part';
		$cols      = self::inspect_columns( $wpdb, $safe_name );
		if ( is_wp_error( $cols ) ) {
			return $cols;
		}
		$omit = self::omitted_rows_where( $wpdb, $cols );

		if ( 'pending' === $table['status'] ) {
			$create_row = $wpdb->get_row( "SHOW CREATE TABLE {$safe_name}", 'ARRAY_A' );
			$create_key = $table['is_view'] ? 'Create View' : 'Create Table';
			if ( self::db_failed( $wpdb ) || ! is_array( $create_row ) || empty( $create_row[ $create_key ] ) ) {
				return self::read_error( 'Could not read the table structure.' );
			}
			$table['create_sql']     = (string) $create_row[ $create_key ];
			$table['generated_cols'] = $cols['generated'];
			$table['chunk']          = preg_match( '/(text|blob|json)/', implode( ' ', $cols['types'] ) ) ? self::LARGE_ROW_CHUNK : self::DEFAULT_CHUNK;
			$table['start_count']    = $table['is_view'] ? 0 : self::count_rows( $wpdb, $safe_name, $omit );
			if ( null === $table['start_count'] ) {
				return self::read_error( 'Could not count the rows of a table.' );
			}
			// Without these, a restore turns ID 0 into a new ID, refuses zero dates, and fails on foreign keys.
			$header = "-- WPCMCP_TABLE:{$name}\n"
				. 'SET NAMES ' . self::connection_charset( $wpdb ) . ";\n"
				. "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n"
				. "SET SESSION foreign_key_checks = 0;\n"
				. $table['create_sql'] . ";\n";
			$table['status'] = 'running';
			if ( ! self::write_part( $part_path, $header, $table, false ) ) {
				return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write backup table header.', array( 'status' => 500 ) );
			}
		} elseif ( ! self::cut_part( $part_path, (int) $table['part_bytes'] ) ) {
			return new WP_Error( 'wpcmcp_backup_part_damaged', 'A partial backup file is missing or too short to continue.', array( 'status' => 500 ) );
		}

		$insert_head = 'INSERT INTO ' . $safe_name . ' (' . implode( ', ', array_map( array( __CLASS__, 'quote_ident' ), $cols['names'] ) ) . ') VALUES ';

		while ( ! $table['is_view'] ) {
			$limit = max( 1, (int) $table['chunk'] );
			$rows  = $wpdb->get_results( self::build_chunk_query( $wpdb, $safe_name, $cols, $table, $omit, $limit ), 'ARRAY_A' );
			if ( self::db_failed( $wpdb ) || ! is_array( $rows ) ) {
				return self::read_error( 'Could not read the rows of a table.' );
			}
			if ( ! $rows ) {
				break;
			}

			$sql = '';
			foreach ( $rows as $row ) {
				$values = array();
				foreach ( $cols['names'] as $field ) {
					if ( ! array_key_exists( $field, $row ) ) {
						return self::read_error( 'A table changed its columns during the backup.' );
					}
					$values[] = self::encode_value( $row[ $field ], $cols['types'][ $field ] );
				}
				$sql .= $insert_head . '(' . implode( ', ', $values ) . ");\n";
			}
			if ( ! self::write_part( $part_path, $sql, $table, true ) ) {
				return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not write backup data chunk.', array( 'status' => 500 ) );
			}

			$count            = count( $rows );
			$table['rows']   += $count;
			$table['offset'] += $count;
			$table['last_pk'] = array();
			foreach ( $cols['pk'] as $field ) {
				$table['last_pk'][] = bin2hex( (string) $row[ $field ] ); // Hex: an option cannot hold binary bytes.
			}
			$table['chunk'] = (int) max( 1, min( self::DEFAULT_CHUNK, $limit * 4, floor( self::CHUNK_BYTES * $count / strlen( $sql ) ) ) );

			if ( $count < $limit ) {
				break;
			}
			if ( ( microtime( true ) - $started ) >= $max_seconds ) {
				return true;
			}
		}

		if ( ! $table['is_view'] ) {
			$end_count = self::count_rows( $wpdb, $safe_name, $omit );
			if ( null === $end_count ) {
				return self::read_error( 'Could not count the rows of a table.' );
			}
			if ( $end_count !== (int) $table['start_count'] || (int) $table['rows'] !== (int) $table['start_count'] ) {
				$table['writes_detected'] = true;
			}
		}

		if ( ! self::write_part( $part_path, '-- WPCMCP_ROWS:' . (int) $table['rows'] . "\n", $table, true ) || ! @rename( $part_path, $gz_path ) ) {
			return new WP_Error( 'wpcmcp_backup_write_failed', 'Could not finish a backup table file.', array( 'status' => 500 ) );
		}
		$table['bytes']  = (int) $table['part_bytes'];
		$table['sha256'] = (string) @hash_file( 'sha256', $gz_path );
		$table['status'] = 'dumped';
		return true;
	}

	private static function count_rows( $wpdb, $safe_name, $omit ) {
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$safe_name}" . ( '' !== $omit ? " WHERE {$omit}" : '' ) );
		return self::db_failed( $wpdb ) || ! is_numeric( $count ) ? null : (int) $count;
	}

	/* The condition that leaves the Google access token out of an options table (every site of a network has one). '' for other tables. */
	private static function omitted_rows_where( $wpdb, $cols ) {
		if ( ! isset( $cols['types']['option_name'], $cols['types']['option_value'] ) ) {
			return '';
		}
		$parts = array();
		foreach ( self::OMITTED_OPTIONS as $prefix ) {
			$parts[] = $wpdb->prepare( '`option_name` NOT LIKE %s', $wpdb->esc_like( $prefix ) . '%' );
		}
		return '(' . implode( ' AND ', $parts ) . ')';
	}

	private static function connection_charset( $wpdb ) {
		$charset = isset( $wpdb->charset ) ? strtolower( (string) $wpdb->charset ) : '';
		return preg_match( '/\A[a-z0-9_]+\z/', $charset ) ? $charset : 'utf8mb4';
	}

	/*
	 * The next rows after the last one, in the order of the primary key. Rows that are added or deleted meanwhile do not
	 * shift this position. A table without a usable key is read with OFFSET, in a fixed order.
	 */
	private static function build_chunk_query( $wpdb, $safe_name, $cols, $table, $omit, $limit ) {
		$quote  = array( __CLASS__, 'quote_ident' );
		$where  = '' !== $omit ? array( $omit ) : array();
		$keyset = (bool) $cols['pk'];
		foreach ( $cols['pk'] as $field ) {
			// ENUM, SET and FLOAT keys sort in one way and compare with a literal in another.
			$keyset = $keyset && preg_match( '/^((tiny|small|medium|big)?int|integer|decimal|(var)?char|(var)?binary|date|datetime|timestamp)\b/', $cols['types'][ $field ] );
		}
		$order = $cols['pk'];
		if ( ! $order ) {
			foreach ( $cols['names'] as $field ) {
				if ( ! self::is_geometry( $cols['types'][ $field ] ) ) {
					$order[] = $field;
				}
			}
		}
		if ( $keyset && ! empty( $table['last_pk'] ) ) {
			$any   = array();
			$equal = array();
			foreach ( $cols['pk'] as $i => $field ) {
				$literal = self::key_literal( $wpdb, (string) hex2bin( $table['last_pk'][ $i ] ), $cols['types'][ $field ] );
				$any[]   = '(' . implode( ' AND ', array_merge( $equal, array( self::quote_ident( $field ) . ' > ' . $literal ) ) ) . ')';
				$equal[] = self::quote_ident( $field ) . ' = ' . $literal;
			}
			$where[] = '(' . implode( ' OR ', $any ) . ')';
		}
		// Named columns: SELECT * leaves out invisible columns.
		$select = array_values( array_unique( array_merge( $cols['names'], $cols['pk'] ) ) );
		return 'SELECT ' . implode( ', ', array_map( $quote, $select ) ) . " FROM {$safe_name}"
			. ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' )
			. ( $order ? ' ORDER BY ' . implode( ', ', array_map( $quote, $order ) ) : '' )
			. ' LIMIT ' . (int) $limit
			. ( $keyset ? '' : ' OFFSET ' . (int) $table['offset'] );
	}

	private static function key_literal( $wpdb, $value, $type ) {
		if ( preg_match( '/int/', $type ) && preg_match( '/\A-?\d+\z/', $value ) ) {
			return $value; // Not a PHP integer: BIGINT UNSIGNED does not fit in one.
		}
		if ( '' !== $value && ( preg_match( '/^(var)?binary\b/', $type ) || 1 !== @preg_match( '//u', $value ) ) ) {
			return '0x' . bin2hex( $value );
		}
		return $wpdb->prepare( '%s', $value );
	}

	private static function is_geometry( $type ) {
		return 1 === preg_match( '/^(geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection|geomcollection)\b/', $type );
	}

	private static function encode_value( $value, $type ) {
		if ( null === $value ) {
			return 'NULL';
		}
		$str = (string) $value;
		if ( '' === $str ) {
			return "''";
		}
		// PHP gives a BIT column as a decimal number.
		if ( preg_match( '/^bit\b/', $type ) && preg_match( '/\A\d+\z/', $str ) ) {
			return $str;
		}
		if ( preg_match( '/^(bit|binary|varbinary|tinyblob|blob|mediumblob|longblob)\b/', $type ) || self::is_geometry( $type ) || 1 !== @preg_match( '//u', $str ) ) {
			return '0x' . bin2hex( $str );
		}
		return "'" . strtr(
			$str,
			array(
				'\\'   => '\\\\',
				"'"    => "\\'",
				"\r"   => '\\r',
				"\n"   => '\\n',
				"\0"   => '\\0',
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/*
	 * Adds one compressed piece to the partial file and counts its bytes. A gzip file may consist of several such pieces, so
	 * the table never has to fit in memory. gunzip and gzopen() read them as one file. gzdecode() reads only the first.
	 */
	private static function write_part( $path, $sql, &$table, $append ) {
		if ( apply_filters( 'wpcmcp_backup_force_write_error', false, $path ) ) {
			return false;
		}
		$data = gzencode( $sql, 6 );
		if ( false === $data || ( ! $append && ( false === @file_put_contents( $path, '' ) || ! self::make_private( $path ) ) ) ) {
			return false;
		}
		if ( @file_put_contents( $path, $data, FILE_APPEND ) !== strlen( $data ) ) {
			return false;
		}
		$table['part_bytes'] += strlen( $data );
		$table['raw_bytes']  += strlen( $sql );
		return true;
	}

	/* A step that was killed can have written more than the saved job knows. Those rows are read again, so they are cut off here. */
	private static function cut_part( $path, $bytes ) {
		clearstatcache();
		if ( ! is_file( $path ) || filesize( $path ) < $bytes ) {
			return false;
		}
		$handle = @fopen( $path, 'r+b' );
		$done   = $handle && ftruncate( $handle, $bytes );
		if ( $handle ) {
			fclose( $handle );
		}
		return $done;
	}

	private static function make_private( $path ) {
		return @chmod( $path, 0600 );
	}

	private static function atomic_write( $path, $data ) {
		if ( apply_filters( 'wpcmcp_backup_force_write_error', false, $path ) ) {
			return false;
		}
		$tmp     = $path . '.tmp.' . bin2hex( random_bytes( 4 ) );
		$written = @file_put_contents( $tmp, $data, LOCK_EX );
		if ( false === $written || $written !== strlen( $data ) || ! self::make_private( $tmp ) ) {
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
			if ( ! preg_match( '#^(/|\\\\|[A-Za-z]:[/\\\\])#', $dir ) || self::in_web_root( $dir ) ) {
				return new WP_Error( 'wpcmcp_backup_dir_unsafe', 'WPCMCP_BACKUP_DIR must be an absolute path outside the web root.', array( 'status' => 500 ) );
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
			update_option( self::OPT_FOLDER, $folder, false );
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

	/*
	 * Fetches a test file with the name and format of a real backup file. Only a refusal (4xx) lets the backup start. The
	 * earlier backups are deleted only when the content of the test file came back, not because of some other answer.
	 */
	private static function check_http_exposure( $storage ) {
		if ( 'uploads' !== $storage['type'] ) {
			return true;
		}
		$unchecked = new WP_Error( 'wpcmcp_backup_http_unchecked', 'Could not confirm that backup files are blocked over HTTP, so no backup was started. Set WPCMCP_BACKUP_DIR to a folder outside the web root, or block the backup folder in the web server.', array( 'status' => 500 ) );
		$name      = 't-' . bin2hex( random_bytes( 8 ) ) . '.sql.gz';
		$token     = bin2hex( random_bytes( 16 ) );
		$path      = $storage['dir'] . DIRECTORY_SEPARATOR . $name;
		if ( '' === $storage['url'] || false === @file_put_contents( $path, gzencode( $token ), LOCK_EX ) ) {
			return $unchecked;
		}
		// Redirects are followed: http to https says nothing about the file. The test file holds no secret, so a local certificate is fine.
		$response = wp_remote_get(
			$storage['url'] . '/' . $name,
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
		if ( false !== strpos( $body . (string) @gzdecode( $body ), $token ) ) {
			self::delete_dir_contents( $storage['dir'] );
			return new WP_Error(
				'wpcmcp_backup_http_exposed',
				'Backup files are reachable over HTTP, so the files in the backup folder were deleted. Set WPCMCP_BACKUP_DIR to a folder outside the web root, or block the backup folder in the web server.',
				array( 'status' => 500 )
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 400 && $code < 500 ? true : $unchecked;
	}

	private static function get_prefix_table_statuses( $wpdb ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), 'ARRAY_A' );
		$out  = array();
		if ( ! self::db_failed( $wpdb ) && is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$name = isset( $row['Name'] ) ? (string) $row['Name'] : '';
				if ( '' === $name || 0 !== strpos( $name, (string) $wpdb->prefix ) ) {
					continue;
				}
				$out[ $name ] = array(
					'engine'       => isset( $row['Engine'] ) ? (string) $row['Engine'] : '',
					'data_length'  => isset( $row['Data_length'] ) ? (int) $row['Data_length'] : 0,
					'index_length' => isset( $row['Index_length'] ) ? (int) $row['Index_length'] : 0,
					'is_view'      => isset( $row['Comment'] ) && 'VIEW' === strtoupper( (string) $row['Comment'] ),
				);
			}
		}
		// An empty list must not become an empty backup that passes every check.
		return $out ? $out : self::read_error( 'The tables of this site could not be listed.' );
	}

	private static function build_manifest( $wpdb, $job ) {
		$tables = array();
		foreach ( $job['tables'] as $t ) {
			$tables[ $t['name'] ] = array(
				'type'              => $t['is_view'] ? 'view' : 'table',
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
			'connection_charset'  => self::connection_charset( $wpdb ),
			'omitted_options'     => self::OMITTED_OPTIONS,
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
		self::schedule( $job['id'], 0 );
		self::audit( 'backup-create', 'fail', $job['id'], array(), array( 'status' => 'failed' ), 'failed', $job['error'] );
		return new WP_Error( $code, $message, array( 'status' => 500 ) );
	}

	private static function get_free_space( $dir ) {
		// A dry run does not make the folder, so the nearest existing one is asked. Some hosts disable the function.
		$existing = $dir;
		while ( ! is_dir( $existing ) && dirname( $existing ) !== $existing ) {
			$existing = dirname( $existing );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $existing ) : null;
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
			if ( is_dir( $path ) && ! is_link( $path ) ) {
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
		update_option( self::OPT_JOB_PREFIX . $id, $job, false );
		$index = self::load_index();
		if ( ! in_array( $id, $index, true ) ) {
			$index[] = $id;
			if ( count( $index ) > self::MAX_JOBS_KEPT ) {
				$index = array_slice( $index, -self::MAX_JOBS_KEPT );
			}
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

	/* Whether a folder is in a place the web server serves. The path is checked as written and with its links followed. */
	private static function in_web_root( $dir ) {
		$roots  = array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) $_SERVER['DOCUMENT_ROOT'] : '' );
		$upload = wp_upload_dir( null, false );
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
