<?php

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/includes/class-wpcmcp-rank-math-onpage.php';

/*
 * Rank Math module switches, its own redirections (not the Redirection plugin of redirect-manage) and its 404 monitor.
 * Native classes are used for every change. Writes go through WPCMCP_Guard under a per-resource lock.
 */
final class WPCMCP_Rank_Math_Operations {
	/* slug => the Rank Math capability asked for on top of manage_options. */
	const MODULES = array(
		'sitemap'      => 'rank_math_sitemap',
		'local-seo'    => 'rank_math_titles',
		'redirections' => 'rank_math_redirections',
		'rich-snippet' => 'rank_math_general',
		'404-monitor'  => 'rank_math_404_monitor',
		'image-seo'    => 'rank_math_general',
	);
	const SCAN_PER_PAGE = 100;
	const SCAN_PAGES    = 10;
	const MAX_PATH      = 180;
	const DB_CLASS      = '\\RankMath\\Redirections\\DB';

	/* ---- Registration. ---- */

	/* Called while the module loads, so no WordPress function here. */
	public static function abilities() {
		$id     = array( 'type' => 'integer', 'minimum' => 1 );
		$path   = array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PATH );
		$code   = array( 'type' => 'integer', 'enum' => array( 301, 302 ) );
		$status = array( 'type' => 'string', 'enum' => array( 'active', 'inactive' ) );
		$page   = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200 );
		$size   = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 );

		return array(
			self::read_ability( 'rank-math-modules-list', 'List Rank Math Modules', 'List the manageable Rank Math modules with availability, active state and writability.', 'modules_list', array(), array( 'modules' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ) ) ),
			self::write_ability( 'rank-math-module-set', 'Switch a Rank Math Module', 'Activate or deactivate one Rank Math module. Run dry_run first and pass its state_hash. Activation can create tables; deactivation and restore never drop them.', 'module_set', array( 'module' => array( 'type' => 'string', 'enum' => array_keys( self::MODULES ) ), 'active' => array( 'type' => 'boolean' ) ), array( 'module', 'active' ), array( 'module' => array( 'type' => 'string' ), 'active' => array( 'type' => 'boolean' ) ), true ),
			self::read_ability( 'rank-math-redirections-list', 'List Rank Math Redirections', 'List redirections stored by Rank Math. These are separate from the Redirection plugin that redirect-list reads.', 'redirections_list', array( 'page' => $page, 'per_page' => $size, 'status' => array( 'type' => 'string', 'enum' => array( 'any', 'active', 'inactive', 'trashed' ) ) ), self::list_output() ),
			self::write_ability( 'rank-math-redirection-create', 'Create a Rank Math Redirection', 'Create an exact same-site redirection in Rank Math. source and destination are site paths such as /old-page. Run dry_run first.', 'redirection_create', array( 'source' => $path, 'destination' => $path, 'code' => $code, 'status' => $status ), array( 'source', 'destination' ), self::redirect_output(), false ),
			self::write_ability( 'rank-math-redirection-update', 'Update a Rank Math Redirection', 'Change the destination, code or status of one exact Rank Math redirection. Run dry_run first.', 'redirection_update', array( 'id' => $id, 'destination' => $path, 'code' => $code, 'status' => $status ), array( 'id' ), self::redirect_output(), true ),
			self::write_ability( 'rank-math-redirection-delete', 'Trash a Rank Math Redirection', 'Move one Rank Math redirection to its trash, where checkpoint-restore can bring it back until Rank Math empties the trash. Run dry_run first.', 'redirection_delete', array( 'id' => $id ), array( 'id' ), self::redirect_output(), true ),
			self::read_ability( 'rank-math-404-list', 'List Rank Math 404 Hits', 'List paths that returned 404, with hit count and last-seen time only. No referrers, user agents, IP addresses or query strings.', 'log_list', array( 'page' => $page, 'per_page' => $size ), array( 'items' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ), 'page' => array( 'type' => 'integer' ), 'per_page' => array( 'type' => 'integer' ), 'total' => array( 'type' => 'integer' ), 'has_more' => array( 'type' => 'boolean' ) ) ),
		);
	}

	private static function read_ability( $name, $label, $description, $method, $input, $output ) {
		$output['setup_pending'] = self::pending_schema();
		return array(
			'name'          => $name,
			'label'         => $label,
			'description'   => $description,
			'mode'          => 'read',
			'capability'    => 'manage_options',
			'callback'      => array( __CLASS__, $method ),
			'input_schema'  => array( 'type' => 'object', 'properties' => $input, 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => $output, 'required' => array_keys( $output ), 'additionalProperties' => false ),
			'keywords'      => array( 'seo', 'rank math', 'redirect', '404', 'module' ),
			'idempotent'    => true,
		);
	}

	private static function pending_schema() {
		return array( 'type' => 'boolean', 'description' => 'True: Rank Math still waits for its setup (connect or skip in wp-admin). Changes are stored, but no Rank Math feature runs on the site.' );
	}

	private static function write_ability( $name, $label, $description, $method, $input, $required, $output, $idempotent ) {
		$output += array(
			'applied'          => array( 'type' => 'boolean' ),
			'dry_run'          => array( 'type' => 'boolean' ),
			'state_hash'       => array( 'type' => 'string' ),
			'checkpoint_id'    => array( 'type' => 'integer' ),
			'audit_request_id' => array( 'type' => 'string' ),
			'setup_pending'    => self::pending_schema(),
		);
		return array(
			'name'          => $name,
			'label'         => $label,
			'description'   => $description,
			'mode'          => 'write',
			'capability'    => 'manage_options',
			'callback'      => array( __CLASS__, $method ),
			'input_schema'  => WPCMCP_Guard::write_schema( $input, $required ),
			'output_schema' => array( 'type' => 'object', 'properties' => $output, 'required' => array_keys( $output ), 'additionalProperties' => false ),
			'keywords'      => array( 'seo', 'rank math', 'redirect', 'module' ),
			'idempotent'    => $idempotent,
		);
	}

	private static function list_output() {
		return array(
			'redirections' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
			'page'         => array( 'type' => 'integer' ),
			'per_page'     => array( 'type' => 'integer' ),
			'total'        => array( 'type' => 'integer' ),
		);
	}

	private static function redirect_output() {
		return array( 'redirection' => array( 'type' => array( 'object', 'null' ), 'additionalProperties' => true ) );
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'restorers' ) );
	}

	/* ---- Shared checks. ---- */

	private static function error( $code, $message, $status = 409 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function allow( $capability ) {
		$plugin = WPCMCP_SEO_Abilities::detect_plugin();
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		if ( 'rank_math' !== $plugin ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'Rank Math is not active.', 'wp-control-mcp' ) );
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( $capability ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'The MCP service user lacks the capability for this Rank Math feature.', 'wp-control-mcp' ), 403 );
		}
		return true;
	}

	private static function available( $slug ) {
		return WPCMCP_Rank_Math_Onpage::module_available( $slug );
	}

	private static function is_active( $slug ) {
		return self::available( $slug ) && WPCMCP_Rank_Math_Onpage::module_active( $slug );
	}

	private static function feature( $slug, $class ) {
		$allowed = self::allow( self::MODULES[ $slug ] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$table = '404-monitor' === $slug ? 'rank_math_404_logs' : 'rank_math_redirections';
		if ( ! self::is_active( $slug ) || ! class_exists( $class ) || ! self::table_exists( $table ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'The Rank Math module for this feature is not available or not active.', 'wp-control-mcp' ) );
		}
		return true;
	}

	/* The native queries return empty results for a missing table, which would pass every duplicate check. */
	private static function table_exists( $name ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}
		$table = $wpdb->prefix . $name;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/* Runs one guarded write under a lock, and returns the guard's result. */
	private static function guarded( $resource, $dry_input, $spec ) {
		$lock = WPCMCP_Rank_Math_Onpage::lock( $resource, ! empty( $dry_input['dry_run'] ) );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			return WPCMCP_Guard::run_write( $spec + array( 'input' => $dry_input ) );
		} finally {
			WPCMCP_Rank_Math_Onpage::unlock( $lock );
		}
	}

	private static function meta_of( $result ) {
		return array(
			'applied'          => (bool) $result['applied'],
			'dry_run'          => (bool) $result['dry_run'],
			'state_hash'       => (string) $result['state_hash'],
			'checkpoint_id'    => (int) $result['checkpoint_id'],
			'audit_request_id' => (string) $result['audit_request_id'],
			'setup_pending'    => WPCMCP_Rank_Math_Onpage::setup_pending(),
		);
	}

	/* ---- Modules. ---- */

	public static function modules_list( $input = array() ) {
		$allowed = self::allow( 'manage_options' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$modules = array();
		foreach ( self::MODULES as $slug => $capability ) {
			$available = self::available( $slug );
			$modules[] = array(
				'slug'      => $slug,
				'available' => $available,
				'active'    => self::is_active( $slug ),
				'writable'  => $available && current_user_can( $capability ),
			);
		}
		return array( 'modules' => $modules, 'setup_pending' => WPCMCP_Rank_Math_Onpage::setup_pending() );
	}

	private static function module_state( $slug ) {
		$stored = array_values( (array) get_option( 'rank_math_modules', array() ) );
		$others = array_values( array_diff( $stored, array( $slug ) ) );
		sort( $others );
		return array( 'module' => $slug, 'active' => in_array( $slug, $stored, true ), 'others' => $others );
	}

	private static function check_module( $slug ) {
		if ( ! isset( self::MODULES[ $slug ] ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'This module cannot be changed.', 'wp-control-mcp' ), 400 );
		}
		$allowed = self::allow( self::MODULES[ $slug ] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! self::available( $slug ) || ! class_exists( '\\RankMath\\Helper' ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'This module is not available in the installed Rank Math.', 'wp-control-mcp' ) );
		}
		return true;
	}

	/* Rank Math's own lifecycle, as its /saveModule route runs it. It may create tables; it never drops them. */
	private static function switch_module( $slug, $active ) {
		$state = $active ? 'on' : 'off';
		\RankMath\Helper::update_modules( array( $slug => $state ) );
		if ( 'sitemap' === $slug ) {
			delete_option( 'rewrite_rules' );
		}
		do_action( 'rank_math/module_changed', $slug, $state );
		return true;
	}

	public static function module_set( $input = array() ) {
		$slug   = isset( $input['module'] ) ? (string) $input['module'] : '';
		// REST accepts "true" and 1 for a boolean; reading those as false would switch the module off.
		if ( ! isset( $input['active'] ) || ! is_bool( $input['active'] ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'active must be a JSON boolean.', 'wp-control-mcp' ), 400 );
		}
		$active = $input['active'];
		$check  = self::check_module( $slug );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$written = null;
		$read    = static function () use ( $slug ) { return self::module_state( $slug ); };
		$result  = self::guarded(
			'rank_math_modules',
			$input,
			array(
				'ability'       => 'rank-math-module-set',
				'operation'     => 'update',
				'resource_type' => 'rank_math_module',
				'resource_id'   => $slug,
				'read'          => $read,
				'apply'         => static function () use ( $slug, $active, &$written ) {
					$done    = self::switch_module( $slug, $active );
					$written = self::module_state( $slug );
					return $done;
				},
				'verify'        => static function ( $after, $before ) use ( $active ) {
					return $after['active'] === $active && $after['others'] === $before['others'];
				},
				'restore'       => static function ( $before ) use ( $slug, $read, &$written ) {
					$now = $read();
					// A value that changed again after our own write is left alone.
					if ( ( null === $written || $now['active'] === $written['active'] ) && $now['active'] !== $before['active'] ) {
						self::switch_module( $slug, $before['active'] );
					}
					return true;
				},
				'same'          => static function ( $now, $before ) { return $now['active'] === $before['active']; },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array( 'module' => $slug, 'active' => (bool) $result['after']['active'] ) + self::meta_of( $result );
	}

	/* ---- Redirection records. ---- */

	/** A stored row as the match state: hits and timestamps change on their own and are not part of it. */
	public static function record( $row ) {
		$row     = (array) $row;
		$sources = isset( $row['sources'] ) ? $row['sources'] : array();
		if ( is_string( $sources ) ) {
			$sources = @unserialize( $sources, array( 'allowed_classes' => false ) ); // phpcs:ignore
		}
		$clean = array();
		foreach ( is_array( $sources ) ? $sources : array() as $source ) {
			$clean[] = array(
				'pattern'    => isset( $source['pattern'] ) ? (string) $source['pattern'] : '',
				'comparison' => isset( $source['comparison'] ) ? (string) $source['comparison'] : '',
				'ignore'     => isset( $source['ignore'] ) ? (string) $source['ignore'] : '',
			);
		}
		return array(
			'id'          => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'sources'     => $clean,
			'url_to'      => isset( $row['url_to'] ) ? (string) $row['url_to'] : '',
			'header_code' => isset( $row['header_code'] ) ? (int) $row['header_code'] : 0,
			'status'      => isset( $row['status'] ) ? (string) $row['status'] : '',
		);
	}

	public static function record_by_id( $id ) {
		if ( ! class_exists( self::DB_CLASS ) ) {
			return null;
		}
		$row = call_user_func( array( self::DB_CLASS, 'get_redirection_by_id' ), (int) $id, 'all' );
		return $row ? self::record( $row ) : null;
	}

	/** All records that are not in the trash, or WP_Error when they cannot be scanned completely. */
	private static function all_records() {
		$all = array();
		for ( $page = 1; $page <= self::SCAN_PAGES; $page++ ) {
			$data = call_user_func( array( self::DB_CLASS, 'get_redirections' ), array( 'limit' => self::SCAN_PER_PAGE, 'paged' => $page, 'status' => 'any' ) );
			if ( ! is_array( $data ) || ! isset( $data['redirections'], $data['count'] ) ) {
				return self::error( 'wpcmcp_rank_math_unavailable', __( 'Rank Math redirections could not be read.', 'wp-control-mcp' ) );
			}
			if ( (int) $data['count'] > self::SCAN_PER_PAGE * self::SCAN_PAGES ) {
				return self::error( 'wpcmcp_rank_math_redirect_scan_limit', __( 'There are too many redirections to check safely. Use Rank Math in wp-admin.', 'wp-control-mcp' ) );
			}
			foreach ( (array) $data['redirections'] as $row ) {
				$record = self::record( $row );
				if ( 'trashed' !== $record['status'] ) {
					$all[] = $record;
				}
			}
			if ( $page * self::SCAN_PER_PAGE >= (int) $data['count'] ) {
				break;
			}
		}
		return $all;
	}

	/* The first exact record whose source is this path, or null. */
	public static function record_by_source( $path ) {
		if ( ! class_exists( self::DB_CLASS ) ) {
			return null;
		}
		$all = self::all_records();
		foreach ( is_wp_error( $all ) ? array() : $all as $record ) {
			foreach ( $record['sources'] as $source ) {
				if ( 'exact' === $source['comparison'] && self::key( $source['pattern'] ) === self::key( $path ) ) {
					return $record;
				}
			}
		}
		return null;
	}

	private static function key( $path ) {
		return strtolower( trim( rawurldecode( (string) $path ), '/' ) );
	}

	/** The site path of a stored destination, or '' when it leaves the site. */
	public static function path_of( $url ) {
		$home = rtrim( home_url( '/' ), '/' );
		$url  = (string) $url;
		if ( 0 === stripos( $url, $home . '/' ) || 0 === strcasecmp( $url, $home ) ) {
			$url = substr( $url, strlen( $home ) );
		}
		return preg_match( '#\A[a-z][a-z0-9+.-]*:|\A//#i', $url ) ? '' : '/' . ltrim( $url, '/' );
	}

	/* A clean site path without slashes at the ends, or WP_Error. '' is the front page. */
	private static function clean_path( $value ) {
		$invalid = self::error( 'wpcmcp_rank_math_redirect_invalid', __( 'Use an exact site path such as /old-page, without query, fragment or dot segments.', 'wp-control-mcp' ), 400 );
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_PATH || '/' !== substr( $value, 0, 1 ) || '//' === substr( $value, 0, 2 ) || preg_match( '/[\x00-\x20\x7f?#\\\\]/', $value ) ) {
			return $invalid;
		}
		$decoded = rawurldecode( $value );
		if ( preg_match( '#(?:\A|/)\.\.?(?:/|\z)|//|[\x00-\x1f?\#\\\\]#', $decoded ) ) {
			return $invalid;
		}
		return trim( $value, '/' );
	}

	private static function protected_path( $path ) {
		$path  = strtolower( rawurldecode( $path ) );
		$first = (string) strtok( $path, '/' );
		return 0 === strpos( $first, 'wp-' ) || in_array( $first, array( 'xmlrpc.php', 'index.php', '.well-known', 'oauth' ), true ) || false !== strpos( $path, 'mcp' );
	}

	private static function protected_error() {
		return self::error( 'wpcmcp_rank_math_redirect_protected', __( 'This path is protected and cannot be redirected.', 'wp-control-mcp' ), 400 );
	}

	/* Input destination (path or same-origin URL) as a path without end slashes, or WP_Error. */
	private static function clean_destination( $value ) {
		if ( is_string( $value ) && preg_match( '#\Ahttps?://#i', $value ) ) {
			$value = self::path_of( $value );
		}
		$path = self::clean_path( $value );
		if ( ! is_wp_error( $path ) && '' !== $path && self::protected_path( $path ) ) {
			return self::protected_error();
		}
		return $path;
	}

	private static function matches( $source, $path ) {
		// Rank Math cuts end slashes from these patterns, strips slashes from a regex, and compares the decoded path.
		$pattern = 'regex' === $source['comparison'] ? $source['pattern'] : rtrim( $source['pattern'], '/' );
		$needle  = self::key( $pattern );
		$path    = urldecode( $path );
		foreach ( array( $path, '/' . $path, $path . '/' ) as $subject ) {
			switch ( $source['comparison'] ) {
				case 'exact':
					$hit = self::key( $subject ) === $needle;
					break;
				case 'contains':
					$hit = '' === $pattern || false !== stripos( $subject, $pattern );
					break;
				case 'start':
					$hit = 0 === stripos( $subject, $pattern );
					break;
				case 'end':
					$hit = '' === $pattern || 0 === strcasecmp( substr( $subject, -strlen( $pattern ) ), $pattern );
					break;
				default:
					// A pattern that fails to run counts as a match: overlap cannot be ruled out.
					$hit = false;
					foreach ( array( $pattern, stripslashes( $pattern ) ) as $regex ) {
						$hit = $hit || 0 !== @preg_match( '#' . str_replace( '#', '\#', $regex ) . '#i', $subject ); // phpcs:ignore
					}
			}
			if ( $hit ) {
				return true;
			}
		}
		return false;
	}

	/* Refuse duplicates, ambiguous wildcard matches and cycles for the route source -> destination. */
	private static function check_route( $source, $destination, $own_id ) {
		if ( self::key( $source ) === self::key( $destination ) ) {
			return self::error( 'wpcmcp_rank_math_redirect_cycle', __( 'The redirection would loop.', 'wp-control-mcp' ) );
		}
		$all = self::all_records();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$next = array();
		foreach ( $all as $record ) {
			if ( $record['id'] === $own_id ) {
				continue;
			}
			foreach ( $record['sources'] as $stored ) {
				if ( 'exact' === $stored['comparison'] ) {
					if ( self::key( $stored['pattern'] ) === self::key( $source ) ) {
						return self::error( 'wpcmcp_rank_math_redirect_duplicate', __( 'A redirection for this source already exists.', 'wp-control-mcp' ) );
					}
					if ( 'active' === $record['status'] ) {
						$next[ self::key( $stored['pattern'] ) ] = self::key( self::path_of( $record['url_to'] ) );
					}
				} elseif ( 'active' === $record['status'] && ( self::matches( $stored, $source ) || self::matches( $stored, $destination ) ) ) {
					return self::error( 'wpcmcp_rank_math_redirect_ambiguous', __( 'A pattern redirection already matches this path.', 'wp-control-mcp' ) );
				}
			}
		}
		$at = self::key( $destination );
		for ( $i = 0; $i <= count( $next ) && isset( $next[ $at ] ); $i++ ) {
			$at = $next[ $at ];
			if ( $at === self::key( $source ) ) {
				return self::error( 'wpcmcp_rank_math_redirect_cycle', __( 'The redirection would create a loop.', 'wp-control-mcp' ) );
			}
		}
		return true;
	}

	/* Rank Math writes are refused when the Redirection plugin is active and could route the same path. */
	private static function check_other_provider( $source, $destination ) {
		$overlap = self::error( 'wpcmcp_rank_math_redirect_overlap', __( 'The Redirection plugin is active and overlapping routing could not be ruled out.', 'wp-control-mcp' ) );
		$loaded  = class_exists( 'WPCMCP_Redirect_Support' );
		$present = defined( 'REDIRECTION_VERSION' ) || ( $loaded && true === WPCMCP_Redirect_Support::ensure_redirection_available() );
		if ( ! $present ) {
			return true;
		}
		if ( ! $loaded || true !== WPCMCP_Redirect_Support::ensure_redirection_available() ) {
			return $overlap;
		}
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $all ) ) {
			return $overlap;
		}
		foreach ( $all as $raw ) {
			$item = WPCMCP_Redirect_Support::normalize_item( $raw );
			// A destination it routes onward could lead back to the source.
			if ( $item['regex'] || in_array( self::key( (string) parse_url( $item['url'], PHP_URL_PATH ) ), array( self::key( $source ), self::key( $destination ) ), true ) ) {
				return $overlap;
			}
		}
		return true;
	}

	/* Native model save: creates, or updates the given ID. Returns the ID or WP_Error. */
	private static function save( $record ) {
		$sources = $record['sources'];
		foreach ( $sources as $i => $source ) {
			if ( 'exact' === $source['comparison'] ) {
				// Without the slash Rank Math decodes the pattern again.
				$sources[ $i ]['pattern'] = '/' . ltrim( $source['pattern'], '/' );
			}
		}
		$data = array(
			'sources'     => $sources,
			'url_to'      => $record['url_to'],
			'header_code' => (string) $record['header_code'],
			'status'      => $record['status'],
		);
		if ( ! empty( $record['id'] ) ) {
			$data['id'] = (int) $record['id'];
		}
		$id = \RankMath\Redirections\Redirection::from( $data )->save();
		if ( ! $id ) {
			return self::error( 'wpcmcp_rank_math_redirect_save_failed', __( 'Rank Math did not save the redirection.', 'wp-control-mcp' ), 500 );
		}
		self::purge( $id );
		return (int) $id;
	}

	private static function trash( $id ) {
		call_user_func( array( self::DB_CLASS, 'change_status' ), array( (int) $id ), 'trashed' );
		self::purge( $id );
	}

	private static function purge( $id ) {
		if ( is_callable( array( '\\RankMath\\Redirections\\Cache', 'purge' ) ) ) {
			\RankMath\Redirections\Cache::purge( (int) $id );
		}
	}

	private static function view( $record ) {
		if ( ! $record ) {
			return null;
		}
		$source = isset( $record['sources'][0] ) ? $record['sources'][0] : array( 'pattern' => '', 'comparison' => '' );
		$to     = self::path_of( $record['url_to'] );
		return array(
			'id'          => $record['id'],
			'source'      => 'exact' === $source['comparison'] ? '/' . trim( $source['pattern'], '/' ) : $source['pattern'],
			'comparison'  => $source['comparison'],
			'destination' => '' !== $to ? $to : (string) strtok( $record['url_to'], '?#' ),
			'code'        => $record['header_code'],
			'status'      => $record['status'],
		);
	}

	public static function redirections_list( $input = array() ) {
		$check = self::feature( 'redirections', self::DB_CLASS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$page = isset( $input['page'] ) ? (int) $input['page'] : 1;
		$size = isset( $input['per_page'] ) ? (int) $input['per_page'] : 20;
		$data = call_user_func( array( self::DB_CLASS, 'get_redirections' ), array( 'limit' => $size, 'paged' => $page, 'status' => isset( $input['status'] ) ? $input['status'] : 'any' ) );
		if ( ! is_array( $data ) || ! isset( $data['redirections'] ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'Rank Math redirections could not be read.', 'wp-control-mcp' ) );
		}
		$items = array();
		foreach ( (array) $data['redirections'] as $row ) {
			$items[] = self::view( self::record( $row ) ) + array( 'hits' => isset( $row['hits'] ) ? (int) $row['hits'] : 0 );
		}
		return array( 'redirections' => $items, 'page' => $page, 'per_page' => $size, 'total' => isset( $data['count'] ) ? (int) $data['count'] : count( $items ), 'setup_pending' => WPCMCP_Rank_Math_Onpage::setup_pending() );
	}

	/* ---- Redirection writes. ---- */

	public static function redirection_create( $input = array() ) {
		$check = self::feature( 'redirections', self::DB_CLASS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$source = self::clean_path( isset( $input['source'] ) ? $input['source'] : null );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		// Rank Math compares with the decoded request path.
		$source = urldecode( $source );
		if ( trim( wp_strip_all_tags( $source, true ) ) !== $source || preg_match( '/[<>]/', $source ) || ! preg_match( '//u', $source ) ) {
			return self::error( 'wpcmcp_rank_math_redirect_invalid', __( 'Rank Math cannot store this source path exactly.', 'wp-control-mcp' ), 400 );
		}
		if ( '' === $source || self::protected_path( $source ) ) {
			return self::protected_error();
		}
		$destination = self::clean_destination( isset( $input['destination'] ) ? $input['destination'] : null );
		if ( is_wp_error( $destination ) ) {
			return $destination;
		}
		foreach ( array( self::check_route( $source, $destination, 0 ), self::check_other_provider( $source, $destination ) ) as $problem ) {
			if ( is_wp_error( $problem ) ) {
				return $problem;
			}
		}
		$intent  = array(
			'url_to'      => home_url( '/' . $destination ),
			'header_code' => isset( $input['code'] ) ? (int) $input['code'] : 301,
			'status'      => isset( $input['status'] ) ? (string) $input['status'] : 'active',
		);
		$created = 0;
		$written = null;
		// The intent is part of the state, so that a later restore knows which record this write made.
		$read    = static function () use ( $source, $intent, &$created ) {
			$record = $created ? self::record_by_id( $created ) : self::record_by_source( $source );
			return array( 'kind' => 'create', 'source' => $source, 'intent' => $intent, 'record' => $record && 'trashed' !== $record['status'] ? $record : null );
		};
		$result  = self::guarded(
			'rank_math_redirections',
			$input,
			array(
				'ability'       => 'rank-math-redirection-create',
				'operation'     => 'create',
				'resource_type' => 'rank_math_redirection',
				'resource_id'   => 'new:/' . $source,
				'read'          => $read,
				'apply'         => static function () use ( $source, $intent, $read, &$created, &$written ) {
					$saved = self::save( $intent + array( 'sources' => array( array( 'pattern' => $source, 'comparison' => 'exact', 'ignore' => '' ) ) ) );
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
					$created = $saved;
					$written = $read();
					return true;
				},
				'verify'        => static function ( $after ) use ( $source, $intent ) {
					$record = $after['record'];
					return $record && $record['url_to'] === $intent['url_to'] && $record['header_code'] === $intent['header_code'] && $record['status'] === $intent['status']
						&& 1 === count( $record['sources'] ) && $record['sources'][0]['pattern'] === $source;
				},
				'restore'       => static function () use ( $read, &$created, &$written ) {
					if ( $created && ( null === $written || $read() === $written ) ) {
						self::trash( $created );
					}
					return true;
				},
				'same'          => static function ( $now, $before ) { return $now['record'] === $before['record']; },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array( 'redirection' => self::view( $result['after']['record'] ) ) + self::meta_of( $result );
	}

	public static function redirection_update( $input = array() ) {
		$changes = array();
		if ( isset( $input['destination'] ) ) {
			$destination = self::clean_destination( $input['destination'] );
			if ( is_wp_error( $destination ) ) {
				return $destination;
			}
			$changes['url_to'] = home_url( '/' . $destination );
		}
		if ( isset( $input['code'] ) ) {
			$changes['header_code'] = (int) $input['code'];
		}
		if ( isset( $input['status'] ) ) {
			$changes['status'] = (string) $input['status'];
		}
		if ( ! $changes ) {
			return self::error( 'wpcmcp_no_changes', __( 'Supply destination, code or status.', 'wp-control-mcp' ), 400 );
		}
		return self::change( 'rank-math-redirection-update', 'update', $input, $changes );
	}

	public static function redirection_delete( $input = array() ) {
		return self::change( 'rank-math-redirection-delete', 'delete', $input, array( 'status' => 'trashed' ) );
	}

	private static function change( $ability, $operation, $input, $changes ) {
		$check = self::feature( 'redirections', self::DB_CLASS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$id     = isset( $input['id'] ) ? (int) $input['id'] : 0;
		$record = self::record_by_id( $id );
		if ( ! $record || 'trashed' === $record['status'] ) {
			return self::error( 'wpcmcp_rank_math_redirect_not_found', __( 'Redirection not found.', 'wp-control-mcp' ), 404 );
		}
		if ( 1 !== count( $record['sources'] ) || 'exact' !== $record['sources'][0]['comparison'] ) {
			return self::error( 'wpcmcp_rank_math_redirect_unsupported', __( 'Only redirections with one exact source can be changed.', 'wp-control-mcp' ) );
		}
		$source = trim( $record['sources'][0]['pattern'], '/' );
		if ( '' === $source || self::protected_path( $source ) ) {
			return self::protected_error();
		}
		if ( 'delete' !== $operation ) {
			$next = array_merge( $record, $changes );
			$to   = trim( self::path_of( $next['url_to'] ), '/' );
			foreach ( array( self::check_route( $source, $to, $id ), self::check_other_provider( $source, $to ) ) as $problem ) {
				if ( is_wp_error( $problem ) ) {
					return $problem;
				}
			}
		}
		$written = null;
		$read    = static function () use ( $id, $changes ) {
			return array( 'kind' => 'change', 'intent' => $changes, 'record' => self::record_by_id( $id ) );
		};
		$result  = self::guarded(
			'rank_math_redirections',
			$input,
			array(
				'ability'       => $ability,
				'operation'     => $operation,
				'resource_type' => 'rank_math_redirection',
				'resource_id'   => (string) $id,
				'read'          => $read,
				'apply'         => static function ( $before ) use ( $id, $operation, $changes, $read, &$written ) {
					if ( 'delete' === $operation ) {
						self::trash( $id );
					} else {
						$saved = self::save( array_merge( $before['record'], $changes ) );
						if ( is_wp_error( $saved ) ) {
							return $saved;
						}
					}
					$written = $read();
					return true;
				},
				'verify'        => static function ( $after, $before ) use ( $changes ) {
					return $after['record'] === array_merge( $before['record'], $changes );
				},
				'restore'       => static function ( $before ) use ( $read, &$written ) {
					$now = $read();
					if ( $now['record'] !== $before['record'] && ( null === $written || $now === $written ) ) {
						self::save( $before['record'] );
					}
					return true;
				},
				'same'          => static function ( $now, $before ) { return $now['record'] === $before['record']; },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array( 'redirection' => self::view( $result['after']['record'] ) ) + self::meta_of( $result );
	}

	/* ---- 404 monitor. ---- */

	public static function log_list( $input = array() ) {
		$check = self::feature( '404-monitor', '\\RankMath\\Monitor\\DB' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$page = isset( $input['page'] ) ? (int) $input['page'] : 1;
		$size = isset( $input['per_page'] ) ? (int) $input['per_page'] : 20;
		$data = \RankMath\Monitor\DB::get_logs( array( 'limit' => $size, 'paged' => $page, 'orderby' => 'accessed', 'order' => 'DESC' ) );
		if ( ! is_array( $data ) || ! isset( $data['logs'] ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'The 404 log could not be read.', 'wp-control-mcp' ) );
		}
		$items = array();
		foreach ( array_slice( (array) $data['logs'], 0, $size ) as $row ) {
			$row  = (array) $row;
			$uri  = preg_split( '/[?#]/', isset( $row['uri'] ) ? (string) $row['uri'] : '' );
			$path = preg_replace( '#\A[a-z][a-z0-9+.-]*://[^/]*#i', '', (string) $uri[0] );
			// Addresses typed into a path are masked too.
			$path    = preg_replace( '/[^\/]+(?:@|%40)[^\/]+/i', '[redacted]', '/' . ltrim( $path, '/' ) );
			$items[] = array(
				'path'      => substr( $path, 0, 300 ),
				'hits'      => isset( $row['times_accessed'] ) ? (int) $row['times_accessed'] : 1,
				'last_seen' => isset( $row['accessed'] ) ? (string) $row['accessed'] : '',
			);
		}
		$total = isset( $data['count'] ) ? (int) $data['count'] : count( $items );
		return array( 'items' => $items, 'page' => $page, 'per_page' => $size, 'total' => $total, 'has_more' => $page * $size < $total, 'setup_pending' => WPCMCP_Rank_Math_Onpage::setup_pending() );
	}

	/* ---- Manual restore. ---- */

	public static function restorers( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();

		$restorers['rank_math_module'] = array(
			'read'    => static function ( $slug ) {
				$check = self::check_module( (string) $slug );
				return is_wp_error( $check ) ? $check : self::module_state( (string) $slug );
			},
			'restore' => static function ( $slug, $target ) {
				$check = self::check_module( (string) $slug );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				if ( ! isset( $target['module'], $target['active'] ) || $target['module'] !== (string) $slug ) {
					return self::error( 'wpcmcp_checkpoint_not_restorable', __( 'This checkpoint does not fit this module.', 'wp-control-mcp' ) );
				}
				if ( self::module_state( (string) $slug )['active'] !== $target['active'] ) {
					self::switch_module( (string) $slug, (bool) $target['active'] );
				}
				return true;
			},
			'same'    => static function ( $now, $before ) { return $now['active'] === $before['active']; },
			'public'  => static function ( $state ) { return array( 'module' => $state['module'], 'active' => $state['active'] ); },
		);

		$restorers['rank_math_redirection'] = array(
			'read'    => static function ( $id ) {
				$check = self::feature( 'redirections', self::DB_CLASS );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$id = (string) $id;
				if ( 0 === strpos( $id, 'new:/' ) ) {
					$source = substr( $id, 5 );
					return array( 'kind' => 'create', 'source' => $source, 'record' => self::record_by_source( $source ) );
				}
				return array( 'kind' => 'change', 'record' => self::record_by_id( (int) $id ) );
			},
			'restore' => static function ( $id, $target ) {
				return self::restore_record( (string) $id, $target );
			},
			'same'    => static function ( $now, $before ) { return $now['record'] === $before['record']; },
			'verify'  => static function ( $after, $target ) {
				// A restored create is in the trash, which the read by source does not return.
				return $after['record'] === $target['record'];
			},
			'public'  => static function ( $state ) { return array( 'redirection' => self::view( $state['record'] ) ); },
		);
		return $restorers;
	}

	private static function restore_record( $id, $target ) {
		$check = self::feature( 'redirections', self::DB_CLASS );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$creating = 0 === strpos( $id, 'new:/' );
		$record   = isset( $target['record'] ) ? $target['record'] : null;
		$intent   = isset( $target['intent'] ) ? $target['intent'] : null;
		$replaced = self::error( 'wpcmcp_rank_math_redirect_replaced', __( 'The redirection was changed by someone else since this checkpoint. It is left as it is.', 'wp-control-mcp' ) );

		if ( ! $record ) {
			$current = $creating ? self::record_by_source( substr( $id, 5 ) ) : self::record_by_id( (int) $id );
			if ( ! $current ) {
				return true;
			}
			// Only the record that the checkpointed write made may be removed.
			if ( ! $intent || array_intersect_key( $current, $intent ) != $intent ) { // phpcs:ignore -- order of keys does not matter.
				return $replaced;
			}
			$allowed = self::check_endpoints( array( $current ) );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			self::trash( $current['id'] );
			return true;
		}

		$current = self::record_by_id( $record['id'] );
		if ( ! $current ) {
			return self::error( 'wpcmcp_rank_math_redirect_expired', __( 'Rank Math has removed this redirection from its trash, so it cannot be restored.', 'wp-control-mcp' ), 410 );
		}
		if ( $current === $record ) {
			return true;
		}
		if ( $intent && $current !== array_merge( $record, $intent ) ) {
			return $replaced;
		}
		$allowed = self::check_endpoints( array( $current, $record ) );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$saved = self::save( $record );
		return is_wp_error( $saved ) ? $saved : true;
	}

	/* The guardrails of both ends of every given record, the one to restore included. */
	private static function check_endpoints( $records ) {
		foreach ( $records as $record ) {
			$paths = array( self::path_of( $record['url_to'] ) );
			foreach ( $record['sources'] as $source ) {
				$paths[] = '/' . trim( $source['pattern'], '/' );
			}
			foreach ( $paths as $path ) {
				$allowed = apply_filters( 'wpcmcp_guard_write_allowed', true, array( 'ability' => 'checkpoint-restore', 'resource_type' => 'rank_math_redirect_path', 'resource_id' => $path ) );
				if ( is_wp_error( $allowed ) ) {
					return $allowed;
				}
			}
		}
		return true;
	}
}
