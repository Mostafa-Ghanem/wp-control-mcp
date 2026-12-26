<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Redirect_Support {
	const CHECKPOINT_POST_TYPE = 'wpcmcp_redir_cp';
	const REST_ROUTE           = '/redirection/v1/redirect';
	const MAX_SCAN_PAGES       = 25;
	const SCAN_PER_PAGE        = 200;
	const MAX_GRAPH_HOPS       = 100;
	const ALLOWED_CODES        = array( 301, 302, 303, 307, 308 );
	const ALLOWED_STATUSES     = array( 'enabled', 'disabled' );
	const ALLOWED_QUERY_FLAGS  = array( 'exact', 'ignore', 'pass', 'exactorder' );

	public static function register_post_type() {
		register_post_type(
			self::CHECKPOINT_POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP Redirect Checkpoints', 'wp-control-mcp' ) ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function list_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 25 ),
				'status'    => array( 'type' => 'string', 'enum' => self::ALLOWED_STATUSES ),
				'url'       => array( 'type' => 'string', 'maxLength' => 2000 ),
				'target'    => array( 'type' => 'string', 'maxLength' => 2000 ),
				'group_id'  => array( 'type' => 'integer', 'minimum' => 1 ),
				'orderby'   => array( 'type' => 'string', 'enum' => array( 'source', 'last_count', 'last_access', 'position', 'id' ) ),
				'direction' => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
			),
			'additionalProperties' => false,
		);
	}

	public static function redirect_item_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer' ),
				'url'         => array( 'type' => 'string' ),
				'target_url'  => array( 'type' => 'string' ),
				'title'       => array( 'type' => 'string' ),
				'status'      => array( 'type' => 'string' ),
				'match_type'  => array( 'type' => 'string' ),
				'action_type' => array( 'type' => 'string' ),
				'action_code' => array( 'type' => 'integer' ),
				'group_id'    => array( 'type' => 'integer' ),
				'position'    => array( 'type' => 'integer' ),
				'regex'       => array( 'type' => 'boolean' ),
				'hits'        => array( 'type' => 'integer' ),
				'last_access' => array( 'type' => 'string' ),
			),
			'required'             => array( 'id', 'url', 'target_url', 'status', 'action_code', 'group_id', 'regex' ),
			'additionalProperties' => false,
		);
	}

	public static function list_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'items'      => array( 'type' => 'array', 'items' => self::redirect_item_schema() ),
				'total'      => array( 'type' => 'integer' ),
				'page'       => array( 'type' => 'integer' ),
				'per_page'   => array( 'type' => 'integer' ),
				'state_hash' => array( 'type' => 'string' ),
			),
			'required'             => array( 'items', 'total', 'page', 'per_page', 'state_hash' ),
			'additionalProperties' => false,
		);
	}

	public static function create_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'url'                 => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ),
				'target_url'          => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ),
				'title'               => array( 'type' => 'string', 'maxLength' => 255, 'default' => '' ),
				'status'              => array( 'type' => 'string', 'enum' => self::ALLOWED_STATUSES, 'default' => 'enabled' ),
				'action_code'         => array( 'type' => 'integer', 'enum' => self::ALLOWED_CODES, 'default' => 301 ),
				'group_id'            => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'position'            => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
				'flag_regex'          => array( 'type' => 'boolean', 'default' => false ),
				'flag_trailing'       => array( 'type' => 'boolean', 'default' => true ),
				'flag_case'           => array( 'type' => 'boolean', 'default' => false ),
				'flag_query'          => array( 'type' => 'string', 'enum' => self::ALLOWED_QUERY_FLAGS, 'default' => 'exact' ),
				'confirm'             => array( 'type' => 'boolean', 'default' => false ),
				'dry_run'             => array( 'type' => 'boolean', 'default' => false ),
				'expected_state_hash' => array( 'type' => 'string' ),
			),
			'required'             => array( 'url', 'target_url' ),
			'additionalProperties' => false,
		);
	}

	public static function create_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'verification'     => array( 'type' => 'string' ),
				'redirect'         => self::redirect_item_schema(),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
			),
			'required'             => array( 'applied', 'verification', 'redirect', 'state_hash', 'checkpoint_id', 'audit_request_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Verify that the Redirection plugin REST route is registered.
	 */
	public static function ensure_redirection_available() {
		if ( ! function_exists( 'rest_get_server' ) || ! function_exists( 'rest_do_request' ) || ! class_exists( 'WP_REST_Request' ) ) {
			return new WP_Error( 'wpcmcp_redirection_unavailable', __( 'WordPress REST API runtime is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$server = rest_get_server();
		$routes = $server ? $server->get_routes() : array();
		if ( ! is_array( $routes ) || ! isset( $routes[ self::REST_ROUTE ] ) ) {
			return new WP_Error(
				'wpcmcp_redirection_unavailable',
				__( 'The Redirection plugin REST route (/redirection/v1/redirect) is not registered. Ensure the Redirection plugin is installed and active.', 'wp-control-mcp' ),
				array( 'status' => 503 )
			);
		}
		return true;
	}

	/**
	 * Execute an internal REST request against Redirection without HTTP loopback.
	 */
	public static function rest_request( $method, $query_params = array(), $body_params = array() ) {
		$request = new WP_REST_Request( $method, self::REST_ROUTE );
		if ( ! empty( $query_params ) ) {
			$request->set_query_params( $query_params );
		}
		if ( ! empty( $body_params ) ) {
			$request->set_body_params( $body_params );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body_params ) );
		}

		$response = rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_status' ) || ! method_exists( $response, 'get_data' ) ) {
			return new WP_Error( 'wpcmcp_redirection_bad_response', __( 'Unexpected response from Redirection REST API.', 'wp-control-mcp' ), array( 'status' => 502 ) );
		}

		$status = (int) $response->get_status();
		$data   = $response->get_data();

		if ( $status >= 400 ) {
			$code    = is_array( $data ) && ! empty( $data['code'] ) ? sanitize_key( (string) $data['code'] ) : 'wpcmcp_redirection_api_error';
			$message = is_array( $data ) && ! empty( $data['message'] ) ? sanitize_text_field( (string) $data['message'] ) : __( 'Redirection REST API returned an error.', 'wp-control-mcp' );
			return new WP_Error( $code, $message, array( 'status' => $status ) );
		}

		return $data;
	}

	/**
	 * Fetch all redirects across pages (bounded by MAX_SCAN_PAGES) for duplicate/loop checks.
	 */
	public static function fetch_all_redirects() {
		$all   = array();
		$total = null;

		for ( $page = 1; $page <= self::MAX_SCAN_PAGES; $page++ ) {
			$data = self::rest_request(
				'GET',
				array(
					'page'     => $page,
					'per_page' => self::SCAN_PER_PAGE,
				)
			);
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! is_array( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
				return new WP_Error(
					'wpcmcp_redirection_unexpected_schema',
					__( 'Redirection REST API response did not contain an items array (its API is documented as unstable).', 'wp-control-mcp' ),
					array( 'status' => 502 )
				);
			}

			foreach ( $data['items'] as $raw_item ) {
				if ( is_array( $raw_item ) ) {
					$all[] = $raw_item;
				}
			}

			if ( isset( $data['total'] ) ) {
				$total = (int) $data['total'];
				if ( count( $all ) >= $total ) {
					break;
				}
			}

			if ( count( $data['items'] ) < self::SCAN_PER_PAGE ) {
				break;
			}
		}

		if ( null !== $total && count( $all ) < $total ) {
			return new WP_Error(
				'wpcmcp_redirection_scan_limit',
				__( 'Too many redirects to safely verify duplicates and loops within scan limit.', 'wp-control-mcp' ),
				array( 'status' => 422, 'scanned' => count( $all ), 'total' => $total )
			);
		}

		return $all;
	}

	/**
	 * Compute a deterministic SHA-256 state hash of the current redirect list.
	 */
	public static function compute_state_hash( $raw_items ) {
		$normalized = array();
		foreach ( $raw_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$clean        = self::normalize_item( $item );
			$normalized[] = array(
				'id'          => $clean['id'],
				'url'         => $clean['url'],
				'target_url'  => $clean['target_url'],
				'status'      => $clean['status'],
				'action_code' => $clean['action_code'],
				'group_id'    => $clean['group_id'],
				'regex'       => $clean['regex'],
			);
		}
		usort(
			$normalized,
			static function ( $a, $b ) {
				return $a['id'] <=> $b['id'];
			}
		);
		return hash( 'sha256', wp_json_encode( $normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Convert a raw Redirection REST API item into a clean, schema-conforming array.
	 */
	public static function normalize_item( $raw ) {
		$target = '';
		if ( isset( $raw['action_data'] ) && is_array( $raw['action_data'] ) && isset( $raw['action_data']['url'] ) ) {
			$target = (string) $raw['action_data']['url'];
		} elseif ( isset( $raw['action_data'] ) && is_string( $raw['action_data'] ) ) {
			$target = $raw['action_data'];
		}

		$regex = ! empty( $raw['regex'] );
		if ( ! $regex && isset( $raw['match_data']['source']['flag_regex'] ) ) {
			$regex = (bool) $raw['match_data']['source']['flag_regex'];
		}

		return array(
			'id'          => isset( $raw['id'] ) ? absint( $raw['id'] ) : 0,
			'url'         => isset( $raw['url'] ) ? (string) $raw['url'] : '',
			'target_url'  => $target,
			'title'       => isset( $raw['title'] ) ? (string) $raw['title'] : '',
			'status'      => isset( $raw['status'] ) ? (string) $raw['status'] : 'enabled',
			'match_type'  => isset( $raw['match_type'] ) ? (string) $raw['match_type'] : 'url',
			'action_type' => isset( $raw['action_type'] ) ? (string) $raw['action_type'] : 'url',
			'action_code' => isset( $raw['action_code'] ) ? (int) $raw['action_code'] : 301,
			'group_id'    => isset( $raw['group_id'] ) ? absint( $raw['group_id'] ) : 1,
			'position'    => isset( $raw['position'] ) ? (int) $raw['position'] : 0,
			'regex'       => $regex,
			'hits'        => isset( $raw['hits'] ) ? absint( $raw['hits'] ) : 0,
			'last_access' => isset( $raw['last_access'] ) ? (string) $raw['last_access'] : '-',
		);
	}

	/**
	 * Reject strings with control characters (CR/LF/NUL).
	 */
	private static function has_control_chars( $value ) {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', (string) $value );
	}

	/**
	 * Validate a source URL for a new redirect rule.
	 */
	public static function validate_source_url( $url, $is_regex ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_source', __( 'Source URL is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( strlen( $url ) > 2000 || self::has_control_chars( $url ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_source', __( 'Source URL contains invalid characters or exceeds maximum length.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( ! $is_regex ) {
			if ( 0 !== strpos( $url, '/' ) || 0 === strpos( $url, '//' ) ) {
				return new WP_Error(
					'wpcmcp_redirect_invalid_source',
					__( 'Non-regex source URL must be a relative path starting with a single slash (e.g. /old-page).', 'wp-control-mcp' ),
					array( 'status' => 400 )
				);
			}
		}
		return $url;
	}

	/**
	 * Validate a target URL for a new redirect rule.
	 */
	public static function validate_target_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_target', __( 'Target URL is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( strlen( $url ) > 2000 || self::has_control_chars( $url ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_target', __( 'Target URL contains invalid characters or exceeds maximum length.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		// Relative path on this site (reject protocol-relative URLs like //evil.com).
		if ( 0 === strpos( $url, '/' ) ) {
			if ( 0 === strpos( $url, '//' ) ) {
				return new WP_Error( 'wpcmcp_redirect_invalid_target', __( 'Protocol-relative target URLs are not allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			return $url;
		}

		// Absolute URL: allow http and https only.
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
			return new WP_Error(
				'wpcmcp_redirect_invalid_target',
				__( 'Target URL must be a relative path starting with / or a valid http/https URL.', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}
		return $url;
	}

	/**
	 * Normalize a URL into a canonical relative key for duplicate/loop comparison.
	 * Returns null if the URL points to an external host (cannot form an internal loop).
	 */
	public static function normalize_local_key( $url, $flag_trailing = true, $flag_case = false, $flag_query = 'exact' ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return null;
		}

		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$parsed    = wp_parse_url( $url );
		if ( ! is_array( $parsed ) ) {
			return null;
		}

		if ( isset( $parsed['host'] ) && '' !== (string) $parsed['host'] ) {
			if ( ! is_string( $site_host ) || strtolower( $parsed['host'] ) !== strtolower( $site_host ) ) {
				return null;
			}
		}

		$path = isset( $parsed['path'] ) ? (string) $parsed['path'] : '/';
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		if ( $flag_trailing && '/' !== $path ) {
			$path = rtrim( $path, '/' );
			if ( '' === $path ) {
				$path = '/';
			}
		}
		if ( ! $flag_case ) {
			$path = strtolower( $path );
		}

		$query = '';
		if ( 'ignore' !== $flag_query && isset( $parsed['query'] ) && '' !== (string) $parsed['query'] ) {
			$query = (string) $parsed['query'];
			if ( ! $flag_case ) {
				$query = strtolower( $query );
			}
		}

		return '' !== $query ? $path . '?' . $query : $path;
	}

	/**
	 * Check whether the proposed redirect duplicates any existing rule.
	 */
	public static function find_duplicate( $source_url, $is_regex, $flag_trailing, $flag_case, $flag_query, $existing_items ) {
		$proposed_key = $is_regex
			? trim( (string) $source_url )
			: self::normalize_local_key( $source_url, $flag_trailing, $flag_case, $flag_query );

		foreach ( $existing_items as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$item          = self::normalize_item( $raw );
			$item_regex    = $item['regex'];
			$item_trailing = isset( $raw['match_data']['source']['flag_trailing'] ) ? (bool) $raw['match_data']['source']['flag_trailing'] : true;
			$item_case     = isset( $raw['match_data']['source']['flag_case'] ) ? (bool) $raw['match_data']['source']['flag_case'] : false;
			$item_query    = isset( $raw['match_data']['source']['flag_query'] ) ? (string) $raw['match_data']['source']['flag_query'] : 'exact';

			if ( $is_regex || $item_regex ) {
				if ( $is_regex === $item_regex && trim( $item['url'] ) === trim( (string) $source_url ) ) {
					return $item;
				}
				continue;
			}

			// Compare using the stricter normalization so /old and /old/ are caught as duplicates.
			$existing_key = self::normalize_local_key( $item['url'], $flag_trailing || $item_trailing, $flag_case && $item_case, 'ignore' === $flag_query || 'ignore' === $item_query ? 'ignore' : 'exact' );
			$compare_key  = self::normalize_local_key( $source_url, $flag_trailing || $item_trailing, $flag_case && $item_case, 'ignore' === $flag_query || 'ignore' === $item_query ? 'ignore' : 'exact' );

			if ( null !== $compare_key && null !== $existing_key && $compare_key === $existing_key ) {
				return $item;
			}
			if ( null !== $proposed_key && null !== $existing_key && $proposed_key === $existing_key ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Detect direct self-redirects and indirect cycles through existing enabled redirects.
	 * Returns array of path nodes forming the loop if detected, or null when safe.
	 */
	public static function find_loop( $source_url, $target_url, $is_regex, $flag_trailing, $flag_case, $flag_query, $existing_items ) {
		if ( $is_regex ) {
			if ( trim( (string) $source_url ) === trim( (string) $target_url ) ) {
				return array( trim( (string) $source_url ), trim( (string) $target_url ) );
			}
			return null;
		}

		$source_key = self::normalize_local_key( $source_url, $flag_trailing, $flag_case, $flag_query );
		$target_key = self::normalize_local_key( $target_url, $flag_trailing, $flag_case, $flag_query );

		if ( null === $source_key || null === $target_key ) {
			return null;
		}

		if ( $source_key === $target_key ) {
			return array( $source_key, $target_key );
		}

		// Build adjacency map from enabled, non-regex URL redirects.
		$graph = array();
		foreach ( $existing_items as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$item = self::normalize_item( $raw );
			if ( 'enabled' !== $item['status'] || $item['regex'] || 'url' !== $item['action_type'] ) {
				continue;
			}
			$from = self::normalize_local_key( $item['url'], true, false, 'exact' );
			$to   = self::normalize_local_key( $item['target_url'], true, false, 'exact' );
			if ( null !== $from && null !== $to && ! isset( $graph[ $from ] ) ) {
				$graph[ $from ] = $to;
			}
		}

		$canonical_source = self::normalize_local_key( $source_url, true, false, 'exact' );
		$current          = self::normalize_local_key( $target_url, true, false, 'exact' );
		$chain            = array( $canonical_source, $current );
		$visited          = array( $canonical_source => true );

		for ( $hops = 0; $hops < self::MAX_GRAPH_HOPS; $hops++ ) {
			if ( ! isset( $graph[ $current ] ) ) {
				return null;
			}
			$next    = $graph[ $current ];
			$chain[] = $next;
			if ( isset( $visited[ $next ] ) ) {
				return $chain;
			}
			$visited[ $current ] = true;
			$current             = $next;
		}

		return $chain;
	}

	/**
	 * Create a private checkpoint recording the pre-create redirect list hash and proposed rule.
	 */
	public static function create_checkpoint( $state_hash, $existing_count, $payload ) {
		$checkpoint_id = wp_insert_post(
			array(
				'post_type'   => self::CHECKPOINT_POST_TYPE,
				'post_status' => 'private',
				'post_title'  => sprintf( 'Redirect checkpoint %s', gmdate( 'Y-m-d H:i:s' ) ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$snapshot = array(
			'version'        => 1,
			'created_at'     => gmdate( 'c' ),
			'ability_name'   => 'redirect-create',
			'state_hash'     => (string) $state_hash,
			'existing_count' => (int) $existing_count,
			'proposed_url'   => isset( $payload['url'] ) ? (string) $payload['url'] : '',
			'target_url'     => isset( $payload['action_data']['url'] ) ? (string) $payload['action_data']['url'] : '',
		);
		update_post_meta( $checkpoint_id, '_wpcmcp_snapshot', wp_slash( wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		return (int) $checkpoint_id;
	}
}
