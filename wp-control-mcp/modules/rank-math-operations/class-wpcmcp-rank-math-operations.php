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
		'sitemap'          => 'rank_math_sitemap',
		'local-seo'        => 'rank_math_titles',
		'redirections'     => 'rank_math_redirections',
		'rich-snippet'     => 'rank_math_general',
		'404-monitor'      => 'rank_math_404_monitor',
		'image-seo'        => 'rank_math_general',
		'llms-txt'         => 'rank_math_general',
		'instant-indexing' => 'rank_math_general',
		'woocommerce'      => 'rank_math_general',
		'acf'              => 'rank_math_general',
	);
	const SCAN_PER_PAGE      = 100;
	const SCAN_PAGES         = 10;
	const MAX_PATH           = 180;
	const INDEXNOW_MAX_ITEMS = 20;
	const INDEXNOW_MAX_URL   = 2048;
	const DB_CLASS           = '\\RankMath\\Redirections\\DB';
	const INDEXNOW_API_CLASS = '\\RankMath\\Instant_Indexing\\Api';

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
			self::indexnow_ability(),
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

	private static function indexnow_ability() {
		return array(
			'name'          => 'rank-math-indexnow-submit',
			'label'         => 'Submit URLs to IndexNow',
			'description'   => 'Submit 1 to 20 published canonical site URLs (by urls or post_ids) to Rank Math Instant Indexing (IndexNow). Non-idempotent and not reversible; run dry_run first, then pass confirm=true.',
			'mode'          => 'write',
			'capability'    => 'manage_options',
			'callback'      => array( __CLASS__, 'indexnow_submit' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'properties'           => array(
					'urls'     => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => self::INDEXNOW_MAX_ITEMS,
						'items'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::INDEXNOW_MAX_URL ),
						'description' => '1 to 20 canonical absolute HTTP(S) URLs on this site. Mutually exclusive with post_ids.',
					),
					'post_ids' => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => self::INDEXNOW_MAX_ITEMS,
						'items'       => array( 'type' => 'integer', 'minimum' => 1 ),
						'description' => '1 to 20 published public post IDs. Mutually exclusive with urls.',
					),
					'dry_run'  => array( 'type' => 'boolean', 'description' => 'Validate and resolve canonical URLs without network calls or key generation. Wins over confirm.' ),
					'confirm'  => array( 'type' => 'boolean', 'description' => 'Set to true to submit the validated URLs to IndexNow.' ),
				),
				'required'             => array(),
				'additionalProperties' => false,
			),
			'output_schema' => array(
				'type'                 => 'object',
				'properties'           => array(
					'dry_run'         => array( 'type' => 'boolean' ),
					'urls'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'submitted_count' => array( 'type' => 'integer', 'minimum' => 0 ),
					'response_code'   => array( 'type' => 'integer' ),
				),
				'required'             => array( 'dry_run', 'urls', 'submitted_count' ),
				'additionalProperties' => false,
			),
			'keywords'      => array( 'seo', 'rank math', 'indexnow', 'instant indexing', 'indexing', 'submit' ),
			'idempotent'    => false,
			'destructive'   => false,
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
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
		add_filter( 'wpcmcp_guardrail_resource_targets', array( __CLASS__, 'guardrail_resource_targets' ), 10, 3 );
	}

	public static function guardrail_targets( $map ) {
		$map = is_array( $map ) ? $map : array();
		$map['grenada-wp-control/rank-math-module-set']    = static function ( $input ) {
			return self::module_guardrail_targets( is_array( $input ) && isset( $input['module'] ) ? (string) $input['module'] : '' );
		};
		$map['grenada-wp-control/rank-math-indexnow-submit'] = array( __CLASS__, 'indexnow_guardrail_targets' );
		return $map;
	}

	public static function guardrail_resource_targets( $targets, $type, $id ) {
		if ( 'rank_math_module' === $type && isset( self::MODULES[ (string) $id ] ) ) {
			return self::module_guardrail_targets( (string) $id );
		}
		return $targets;
	}

	private static function module_guardrail_targets( $slug ) {
		if ( ! isset( self::MODULES[ $slug ] ) ) {
			return null;
		}
		$areas = 'redirections' === $slug ? array( 'seo', 'redirects' ) : array( 'seo' );
		return array( 'areas' => $areas, 'site' => true );
	}

	public static function indexnow_guardrail_targets( $input ) {
		$posts = array();
		if ( is_array( $input ) && isset( $input['post_ids'] ) && is_array( $input['post_ids'] ) ) {
			foreach ( $input['post_ids'] as $id ) {
				if ( is_int( $id ) && $id > 0 ) {
					$posts[] = $id;
				}
			}
		} elseif ( is_array( $input ) && isset( $input['urls'] ) && is_array( $input['urls'] ) ) {
			foreach ( $input['urls'] as $url ) {
				if ( is_string( $url ) && '' !== $url ) {
					$post_id = self::resolve_url_post_id( $url );
					if ( $post_id > 0 ) {
						$posts[] = $post_id;
					}
				}
			}
		}
		return array( 'posts' => array_values( array_unique( $posts ) ), 'areas' => array( 'seo' ) );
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
		if ( in_array( $slug, array( 'sitemap', 'llms-txt' ), true ) ) {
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

	/* ---- IndexNow. ---- */

	public static function indexnow_submit( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$allowed = self::allow( self::MODULES['instant-indexing'] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( WPCMCP_Rank_Math_Onpage::setup_pending() ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'Rank Math setup must be completed before submitting to IndexNow.', 'wp-control-mcp' ) );
		}
		if ( ! self::is_active( 'instant-indexing' ) || ! class_exists( self::INDEXNOW_API_CLASS ) || ! is_callable( array( self::INDEXNOW_API_CLASS, 'get' ) ) || ! method_exists( self::INDEXNOW_API_CLASS, 'submit' ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'The Rank Math Instant Indexing module or API is not available.', 'wp-control-mcp' ) );
		}
		if ( isset( $input['dry_run'] ) && ! is_bool( $input['dry_run'] ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'dry_run must be a JSON boolean.', 'wp-control-mcp' ), 400 );
		}
		if ( isset( $input['confirm'] ) && ! is_bool( $input['confirm'] ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'confirm must be a JSON boolean.', 'wp-control-mcp' ), 400 );
		}

		$dry = isset( $input['dry_run'] ) && true === $input['dry_run'];
		if ( ! $dry && ( ! array_key_exists( 'confirm', $input ) || true !== $input['confirm'] ) ) {
			return self::error( 'wpcmcp_confirmation_required', __( 'Set confirm to true to submit URLs to IndexNow.', 'wp-control-mcp' ), 400 );
		}

		$urls = self::resolve_indexnow_urls( $input );
		if ( is_wp_error( $urls ) ) {
			return $urls;
		}

		if ( $dry ) {
			return array(
				'dry_run'         => true,
				'urls'            => $urls,
				'submitted_count' => 0,
			);
		}

		$api = call_user_func( array( self::INDEXNOW_API_CLASS, 'get' ) );
		if ( ! is_object( $api ) || ! is_callable( array( $api, 'submit' ) ) ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'The Rank Math Instant Indexing API is not callable.', 'wp-control-mcp' ) );
		}

		$submitted = false;
		try {
			// Rank Math makes the key when the module loads. In the request that switched the module on there is none yet.
			if ( is_callable( array( $api, 'get_key' ) ) && ! $api->get_key() ) {
				return self::error( 'wpcmcp_rank_math_unavailable', __( 'Rank Math has no IndexNow key yet. It makes one on the next request after the module is switched on; try again.', 'wp-control-mcp' ) );
			}
			$submitted = true === $api->submit( $urls, true );
		} catch ( Throwable $error ) {
			$submitted = false;
		}

		$response_code = 0;
		if ( is_callable( array( $api, 'get_response_code' ) ) ) {
			$response_code = (int) $api->get_response_code();
		} elseif ( isset( $api->last_response_header_code ) ) {
			$response_code = (int) $api->last_response_header_code;
		}

		$count       = count( $urls );
		$resource_id = sprintf( 'count:%d status:%d', $count, $response_code );
		$summary     = array( 'count' => $count, 'response_code' => $response_code );

		if ( ! $submitted ) {
			WPCMCP_Audit::log( 'rank-math-indexnow-submit', 'submit', 'rank_math_indexnow', $resource_id, null, $summary, 'failed', 'wpcmcp_indexnow_submit_failed', 0 );
			$error_data = array( 'status' => 502 );
			if ( $response_code > 0 ) {
				$error_data['response_code'] = $response_code;
			}
			return new WP_Error( 'wpcmcp_indexnow_submit_failed', __( 'IndexNow submission failed. Check Rank Math Instant Indexing settings and history in wp-admin.', 'wp-control-mcp' ), $error_data );
		}

		WPCMCP_Audit::log( 'rank-math-indexnow-submit', 'submit', 'rank_math_indexnow', $resource_id, null, $summary, 'success', '', 0 );
		return array(
			'dry_run'         => false,
			'urls'            => $urls,
			'submitted_count' => $count,
			'response_code'   => $response_code,
		);
	}

	private static function resolve_indexnow_urls( $input ) {
		$has_urls = array_key_exists( 'urls', $input );
		$has_ids  = array_key_exists( 'post_ids', $input );
		if ( $has_urls === $has_ids ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Supply exactly one of urls or post_ids.', 'wp-control-mcp' ), 400 );
		}

		$home = self::parse_origin( home_url( '/' ) );
		if ( null === $home ) {
			return self::error( 'wpcmcp_rank_math_unavailable', __( 'Site home URL could not be validated.', 'wp-control-mcp' ) );
		}

		$resolved = array();
		if ( $has_ids ) {
			$ids = $input['post_ids'];
			if ( ! is_array( $ids ) || count( $ids ) < 1 || count( $ids ) > self::INDEXNOW_MAX_ITEMS || array_keys( $ids ) !== range( 0, count( $ids ) - 1 ) ) {
				return self::error( 'wpcmcp_rank_math_invalid_value', __( 'post_ids must contain 1 to 20 positive integers.', 'wp-control-mcp' ), 400 );
			}
			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 1 ) {
					return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Each post_id must be a positive integer.', 'wp-control-mcp' ), 400 );
				}
				$canonical = self::canonical_url_for_post( get_post( $id ), $home );
				if ( is_wp_error( $canonical ) ) {
					return $canonical;
				}
				$resolved[] = $canonical;
			}
		} else {
			$raw_urls = $input['urls'];
			if ( ! is_array( $raw_urls ) || count( $raw_urls ) < 1 || count( $raw_urls ) > self::INDEXNOW_MAX_ITEMS || array_keys( $raw_urls ) !== range( 0, count( $raw_urls ) - 1 ) ) {
				return self::error( 'wpcmcp_rank_math_invalid_value', __( 'urls must contain 1 to 20 absolute site URLs.', 'wp-control-mcp' ), 400 );
			}
			foreach ( $raw_urls as $url ) {
				$canonical = self::canonical_url_for_input( $url, $home );
				if ( is_wp_error( $canonical ) ) {
					return $canonical;
				}
				$resolved[] = $canonical;
			}
		}

		return array_values( array_unique( $resolved ) );
	}

	private static function parse_origin( $url ) {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > self::INDEXNOW_MAX_URL || false !== strpos( $url, '#' ) || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return null;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}
		$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		if ( false !== strpos( $url, '?' ) && '' === $query ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		return array(
			'scheme' => $scheme,
			'host'   => strtolower( (string) $parts['host'] ),
			'port'   => $port,
			'path'   => isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/',
			'query'  => $query,
		);
	}

	private static function same_origin( $parts, $home ) {
		return is_array( $parts ) && $parts['scheme'] === $home['scheme'] && $parts['host'] === $home['host'] && $parts['port'] === $home['port'];
	}

	private static function is_eligible_indexnow_post( $post ) {
		if ( ! is_object( $post ) || empty( $post->ID ) || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			return false;
		}
		$type = get_post_type_object( (string) $post->post_type );
		if ( ! is_object( $type ) || empty( $type->public ) ) {
			return false;
		}
		if ( function_exists( 'is_post_type_viewable' ) ) {
			return is_post_type_viewable( $type );
		}
		return ! isset( $type->publicly_queryable ) || false !== $type->publicly_queryable || 'page' === $post->post_type;
	}

	private static function canonical_url_for_post( $post, $home ) {
		if ( ! self::is_eligible_indexnow_post( $post ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Every target must be a published, public, non-password-protected post.', 'wp-control-mcp' ), 400 );
		}
		$permalink = get_permalink( $post );
		$parts     = is_string( $permalink ) ? self::parse_origin( $permalink ) : null;
		if ( ! self::same_origin( $parts, $home ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'A resolved permalink does not match the site origin.', 'wp-control-mcp' ), 400 );
		}
		return $permalink;
	}

	private static function resolve_url_post_id( $url ) {
		$post_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $url ) ) : 0;
		if ( $post_id > 0 ) {
			return $post_id;
		}
		$parts = self::parse_origin( $url );
		if ( null !== $parts && '/' === $parts['path'] && preg_match( '/\A(?:p|page_id)=([1-9][0-9]*)\z/', $parts['query'], $match ) ) {
			return (int) $match[1];
		}
		$front_id = absint( get_option( 'page_on_front', 0 ) );
		if ( $front_id > 0 && null !== $parts ) {
			$front_url   = get_permalink( $front_id );
			$front_parts = is_string( $front_url ) ? self::parse_origin( $front_url ) : null;
			if ( null !== $front_parts && $parts['path'] === $front_parts['path'] && $parts['query'] === $front_parts['query'] ) {
				return $front_id;
			}
		}
		return 0;
	}

	private static function canonical_url_for_input( $url, $home ) {
		$input_parts = self::parse_origin( $url );
		if ( ! self::same_origin( $input_parts, $home ) ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Every URL must be a valid canonical same-origin HTTP(S) URL without userinfo or fragments.', 'wp-control-mcp' ), 400 );
		}
		$post_id = self::resolve_url_post_id( $url );
		if ( $post_id < 1 ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Every URL must resolve to a published public post on this site.', 'wp-control-mcp' ), 400 );
		}
		$canonical = self::canonical_url_for_post( get_post( $post_id ), $home );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}
		$canon_parts = self::parse_origin( $canonical );
		if ( null === $canon_parts || $input_parts['path'] !== $canon_parts['path'] || $input_parts['query'] !== $canon_parts['query'] ) {
			return self::error( 'wpcmcp_rank_math_invalid_value', __( 'Every URL must exactly match the canonical permalink without path or query variations.', 'wp-control-mcp' ), 400 );
		}
		return $canonical;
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
