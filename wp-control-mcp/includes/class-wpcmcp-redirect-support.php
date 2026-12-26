<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Redirect_Support {
	const CHECKPOINT_POST_TYPE = 'wpcmcp_redir_cp';
	const REST_ROUTE           = '/redirection/v1/redirect';
	const DELETE_ROUTE         = '/redirection/v1/bulk/redirect/delete';
	const MIN_PER_PAGE         = 5;
	const ANY                  = "\x01"; // Stands for text only known at request time; rejected in input.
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
				'capability_type'     => 'wpcmcp_record',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function list_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'per_page'  => array( 'type' => 'integer', 'minimum' => self::MIN_PER_PAGE, 'maximum' => 200, 'default' => 25 ),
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
				'flag_trailing'       => array( 'type' => 'boolean', 'default' => true, 'description' => 'true ignores a trailing slash when matching the source.' ),
				'flag_case'           => array( 'type' => 'boolean', 'default' => false, 'description' => 'true ignores upper/lower case when matching the source.' ),
				'flag_query'          => array( 'type' => 'string', 'enum' => self::ALLOWED_QUERY_FLAGS, 'default' => 'exact' ),
				'confirm'             => array( 'type' => 'boolean', 'default' => false ),
				'dry_run'             => array( 'type' => 'boolean', 'default' => false ),
				'expected_state_hash' => array( 'type' => 'string', 'description' => 'state_hash from a fresh redirect-list or dry_run. Required unless dry_run=true.' ),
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
	public static function rest_request( $method, $query_params = array(), $body_params = array(), $route = self::REST_ROUTE ) {
		$request = new WP_REST_Request( $method, $route );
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

		// Redirection's page parameter is a 0-based offset.
		for ( $page = 0; $page < self::MAX_SCAN_PAGES; $page++ ) {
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
			$clean = self::normalize_item( $item );
			$rule  = self::to_rule( $item );
			$normalized[] = array(
				'id'          => $clean['id'],
				'url'         => $clean['url'],
				'target_url'  => $clean['target_url'],
				'status'      => $clean['status'],
				'action_code' => $clean['action_code'],
				'group_id'    => $clean['group_id'],
				'regex'       => $clean['regex'],
				'trailing'    => $rule['trailing'],
				'case'        => $rule['case'],
				'query'       => $rule['query'],
				'match_type'  => $clean['match_type'],
				'action_type' => $clean['action_type'],
				'position'    => $clean['position'],
				// Conditional match types keep their targets and conditions here.
				'action_data' => isset( $item['action_data'] ) ? $item['action_data'] : null,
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

		// Redirection returns a boolean `enabled`, not the `status` string it accepts on create.
		$status = isset( $raw['status'] ) ? (string) $raw['status'] : 'enabled';
		if ( isset( $raw['enabled'] ) ) {
			$status = $raw['enabled'] ? 'enabled' : 'disabled';
		}

		return array(
			'id'          => isset( $raw['id'] ) ? absint( $raw['id'] ) : 0,
			'url'         => isset( $raw['url'] ) ? (string) $raw['url'] : '',
			'target_url'  => $target,
			'title'       => isset( $raw['title'] ) ? (string) $raw['title'] : '',
			'status'      => $status,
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
		} elseif ( false === @preg_match( self::regex( $url, false ), '' ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_source', __( 'Source is not a valid regular expression.', 'wp-control-mcp' ), array( 'status' => 400 ) );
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

	/** Same pattern Redirection builds in its Regex class. */
	private static function regex( $pattern, $ignore_case ) {
		return '@' . str_replace( '@', '\\@', rawurldecode( $pattern ) ) . '@s' . ( $ignore_case ? 'i' : '' );
	}

	private static function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Split a URL into decoded path and raw query, or null when it points at another host.
	 * The www and non-www forms of the site host count as the same site.
	 */
	private static function split_local( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return null;
		}
		if ( preg_match( '@^https?://([^/?#]*)(.*)$@is', $url, $parts ) ) {
			$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
			$site = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
			if ( $host !== $site ) {
				return null;
			}
			$url = $parts[2];
		}
		$url   = preg_replace( '/#.*$/s', '', $url );
		$parts = explode( '?', $url, 2 );
		return array(
			'path'  => '/' . ltrim( urldecode( $parts[0] ), '/' ),
			'query' => isset( $parts[1] ) ? $parts[1] : '',
		);
	}

	private static function local_string( $local ) {
		return $local['path'] . ( '' !== $local['query'] ? '?' . $local['query'] : '' );
	}

	/** Reduce a raw Redirection item to what matching needs. */
	private static function to_rule( $raw ) {
		$item    = self::normalize_item( $raw );
		$source  = isset( $raw['match_data']['source'] ) && is_array( $raw['match_data']['source'] ) ? $raw['match_data']['source'] : array();
		$targets = array();
		// Conditional match types (login, referrer, ...) keep their targets under other keys.
		if ( isset( $raw['action_data'] ) && is_array( $raw['action_data'] ) ) {
			foreach ( array( 'url', 'url_from', 'url_notfrom', 'logged_in', 'logged_out' ) as $key ) {
				if ( ! empty( $raw['action_data'][ $key ] ) && is_string( $raw['action_data'][ $key ] ) ) {
					$targets[] = $raw['action_data'][ $key ];
				}
			}
		} elseif ( '' !== $item['target_url'] ) {
			$targets[] = $item['target_url'];
		}
		return array(
			'url'      => $item['url'],
			'targets'  => 'enabled' === $item['status'] && 'url' === $item['action_type'] ? $targets : array(),
			'regex'    => $item['regex'],
			'trailing' => isset( $source['flag_trailing'] ) ? (bool) $source['flag_trailing'] : true,
			'case'     => ! empty( $source['flag_case'] ),
			// Redirection always matches regex rules exactly.
			'query'    => isset( $source['flag_query'] ) && ! $item['regex'] ? (string) $source['flag_query'] : 'exact',
		);
	}

	/** Apply the rule's "ignore" flags to one side of a comparison. */
	private static function fold( $local, $rule ) {
		if ( $rule['trailing'] && '/' !== $local['path'] ) {
			$local['path'] = preg_replace( '@/$@', '', $local['path'] );
		}
		if ( $rule['case'] ) {
			$local['path']  = self::lower( $local['path'] );
			$local['query'] = self::lower( $local['query'] );
		}
		return $local;
	}

	/**
	 * Would this rule fire for the given local URL? Mirrors Redirection's own matching:
	 * flag_case=true and flag_trailing=true mean "ignore", and ignore/pass allow extra parameters.
	 */
	private static function rule_matches( $rule, $local ) {
		if ( $rule['regex'] ) {
			return 1 === @preg_match( self::regex( $rule['url'], $rule['case'] ), self::local_string( $local ) );
		}
		$source = self::split_local( $rule['url'] );
		if ( null === $source ) {
			return false;
		}
		$source = self::fold( $source, $rule );
		$local  = self::fold( $local, $rule );
		if ( $source['path'] !== $local['path'] ) {
			return false;
		}

		parse_str( $source['query'], $wanted );
		parse_str( $local['query'], $given );
		foreach ( $wanted as $key => $value ) {
			if ( ! array_key_exists( $key, $given ) || $given[ $key ] !== $value ) {
				return false;
			}
		}
		return in_array( $rule['query'], array( 'ignore', 'pass' ), true ) || count( $wanted ) === count( $given );
	}

	/**
	 * Check whether the proposed redirect duplicates any existing rule, enabled or not.
	 * Deliberately broader than live matching: case and trailing slashes never make a source distinct.
	 */
	public static function find_duplicate( $source_url, $is_regex, $flag_query, $existing_items ) {
		$loose    = array( 'regex' => false, 'trailing' => true, 'case' => true );
		$proposed = $loose + array( 'url' => $source_url, 'query' => $flag_query );

		foreach ( $existing_items as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$item = self::normalize_item( $raw );
			if ( $is_regex || $item['regex'] ) {
				if ( $is_regex === $item['regex'] && rawurldecode( trim( $item['url'] ) ) === rawurldecode( trim( (string) $source_url ) ) ) {
					return $item;
				}
				continue;
			}

			$new_local = self::split_local( $source_url );
			$old_local = self::split_local( $item['url'] );
			if ( null === $new_local || null === $old_local ) {
				continue;
			}
			if ( self::rule_matches( $loose + self::to_rule( $raw ), $new_local ) || self::rule_matches( $proposed, $old_local ) ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Follow the proposed target through every enabled rule, the proposed one included.
	 *
	 * A URL is followed exactly while it is fully known. Captured text and passed-through query
	 * parameters are only known at request time, so those URLs are tracked as "could be anything"
	 * and a way back to the proposed rule is refused unless it can be ruled out.
	 *
	 * Returns the chain of URLs that may never end, or null when it is safe.
	 */
	public static function find_loop( $source_url, $target_url, $is_regex, $flag_trailing, $flag_case, $flag_query, $existing_items ) {
		$proposed = array( 'url' => $source_url, 'targets' => array( $target_url ), 'regex' => $is_regex, 'trailing' => $flag_trailing, 'case' => $flag_case, 'query' => $is_regex ? 'exact' : $flag_query );
		$rules    = array( $proposed );
		foreach ( $existing_items as $raw ) {
			$rule = is_array( $raw ) ? self::to_rule( $raw ) : array( 'targets' => array() );
			if ( $rule['targets'] ) {
				$rules[] = $rule;
			}
		}
		$index = array( 'regex' => array(), 'plain' => array() );
		foreach ( $rules as $rule ) {
			$local = $rule['regex'] ? null : self::split_local( $rule['url'] );
			if ( $rule['regex'] ) {
				$index['regex'][] = $rule;
			} elseif ( null !== $local ) {
				$index['plain'][ self::path_key( $local['path'] ) ][] = $rule;
			}
		}

		$request = $is_regex ? array( 'path' => '/' . self::ANY, 'query' => '' ) : self::split_local( $source_url );
		if ( null === $request ) {
			return null;
		}
		$request['open'] = ! $is_regex && 'pass' === $flag_query;

		$queue = array();
		foreach ( self::outputs( $proposed, $request ) as $node ) {
			$queue[] = array( $node, array( $source_url, self::describe_node( $node ) ), true );
		}
		$safe = array();
		$seen = array();
		while ( $queue ) {
			list( $node, $chain, $direct ) = array_shift( $queue );
			if ( ! self::is_unknown( $node ) ) {
				$loop = self::follow( $node, $index, array(), $safe );
				if ( null !== $loop ) {
					return array_merge( array_slice( $chain, 0, -1 ), $loop );
				}
				continue;
			}
			$key = self::describe_node( $node ) . ( $direct ? ' direct' : '' );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			// A rule that only feeds itself and shortens the URL every time must end.
			if ( self::could_match( $proposed, $node ) && ! ( $direct && $is_regex && self::always_shortens( $source_url, $target_url ) ) ) {
				$chain[] = $source_url;
				return $chain;
			}
			foreach ( array_slice( $rules, 1 ) as $rule ) {
				if ( ! self::could_match( $rule, $node ) ) {
					continue;
				}
				foreach ( self::outputs( $rule, $node ) as $next ) {
					$queue[] = array( $next, array_merge( $chain, array( self::describe_node( $next ) ) ), false );
				}
			}
		}
		return null;
	}

	/** Exact walk from a fully known URL. */
	private static function follow( $node, $index, $path, &$safe ) {
		$name = self::local_string( $node );
		if ( isset( $safe[ $name ] ) ) {
			return null;
		}
		$looped        = isset( $path[ $name ] ) || count( $path ) >= self::MAX_GRAPH_HOPS;
		$path[ $name ] = true;
		if ( $looped ) {
			return array_merge( array_map( 'strval', array_keys( $path ) ), array( $name ) );
		}

		$key   = self::path_key( $node['path'] );
		$rules = array_merge( isset( $index['plain'][ $key ] ) ? $index['plain'][ $key ] : array(), $index['regex'] );
		foreach ( $rules as $rule ) {
			if ( ! self::rule_matches( $rule, $node ) ) {
				continue;
			}
			foreach ( self::outputs( $rule, $node ) as $next ) {
				$chain = self::follow( $next, $index, $path, $safe );
				if ( null !== $chain ) {
					return $chain;
				}
			}
		}
		$safe[ $name ] = true;
		return null;
	}

	/** Broadest form of a path, so every rule that could match it shares the key. */
	private static function path_key( $path ) {
		return self::lower( '/' === $path ? $path : preg_replace( '@/$@', '', $path ) );
	}

	private static function has_any( $value ) {
		return false !== strpos( $value, self::ANY );
	}

	private static function is_unknown( $node ) {
		return $node['open'] || self::has_any( self::local_string( $node ) );
	}

	private static function describe_node( $node ) {
		return str_replace( self::ANY, '*', self::local_string( $node ) ) . ( $node['open'] ? ' (+ query)' : '' );
	}

	/** Local URLs this rule can send the given URL to. External targets are dropped. */
	private static function outputs( $rule, $node ) {
		$unknown = self::is_unknown( $node );
		$nodes   = array();
		foreach ( $rule['targets'] as $target ) {
			if ( $rule['regex'] && ! $unknown ) {
				$target = (string) @preg_replace( self::regex( $rule['url'], $rule['case'] ), $target, self::local_string( $node ) );
			} elseif ( $rule['regex'] ) {
				$shape  = self::regex_shape( $rule['url'] );
				$target = preg_replace( '/\$\{\d+\}|\$\d{1,2}|\\\\\d{1,2}/', self::ANY, $target );
				// Text around a partial match is kept, exactly like preg_replace().
				$target = ( $shape['anchored'] || '/' !== substr( $target, 0, 1 ) ? '' : self::ANY ) . $target . ( $shape['closed'] ? '' : self::ANY );
			}

			// A captured host could turn out to be this site.
			$next = preg_match( '@^https?://[^/?#]*' . self::ANY . '@i', $target ) ? array( 'path' => '/' . self::ANY, 'query' => '' ) : self::split_local( $target );
			if ( null === $next ) {
				continue;
			}
			$next['open'] = false;
			if ( 'pass' === $rule['query'] ) {
				if ( self::has_any( self::local_string( $node ) ) ) {
					$next['open'] = true;
				} else {
					// Parameters already in the target win over the visitor's.
					parse_str( $next['query'], $fixed );
					parse_str( $node['query'], $passed );
					$extra         = http_build_query( array_diff_key( $passed, $fixed ) );
					$next['query'] = implode( '&', array_filter( array( $next['query'], $extra ), 'strlen' ) );
					$next['open']  = $node['open'];
				}
			}
			$nodes[] = $next;
		}
		return $nodes;
	}

	/** Can this rule fire for some value of the unknown parts? Errs towards yes. */
	private static function could_match( $rule, $node ) {
		if ( $rule['regex'] ) {
			$shape = self::regex_shape( $rule['url'] );
			if ( ! $shape['anchored'] ) {
				return true;
			}
			$text = self::local_string( $node );
			if ( self::has_any( $text ) ) {
				$text = strstr( $text, self::ANY, true );
			} elseif ( self::rule_matches( $rule, $node ) ) {
				return true;
			} else {
				$text .= '' === $node['query'] ? '?' : '&';
			}
			$prefix = $shape['prefix'];
			if ( $rule['case'] ) {
				$text   = self::lower( $text );
				$prefix = self::lower( $prefix );
			}
			$length = min( strlen( $text ), strlen( $prefix ) );
			return substr( $text, 0, $length ) === substr( $prefix, 0, $length );
		}

		$source = self::split_local( $rule['url'] );
		if ( null === $source ) {
			return false;
		}
		$source = self::fold( $source, $rule );
		$local  = self::fold( $node, $rule );
		if ( self::has_any( $local['path'] ) ) {
			$known = strstr( $local['path'], self::ANY, true );
			return 0 === strpos( $source['path'] . ( $rule['trailing'] ? '/' : '' ), $known );
		}
		if ( $source['path'] !== $local['path'] ) {
			return false;
		}

		parse_str( $source['query'], $wanted );
		parse_str( $local['query'], $given );
		if ( self::has_any( implode( '', array_keys( $given ) ) ) ) {
			return true;
		}
		$open = $node['open'] || self::has_any( $local['query'] );
		foreach ( $wanted as $key => $value ) {
			if ( ! array_key_exists( $key, $given ) ) {
				if ( ! $open ) {
					return false;
				}
			} elseif ( $given[ $key ] !== $value && ! self::has_any( http_build_query( array( $given[ $key ] ) ) ) && ! self::has_any( urldecode( http_build_query( array( $given[ $key ] ) ) ) ) ) {
				return false;
			}
		}
		return in_array( $rule['query'], array( 'ignore', 'pass' ), true ) || array() === array_diff_key( $given, $wanted );
	}

	/**
	 * What can be said about every match of a pattern:
	 * anchored (starts at ^), closed (consumes to the end), prefix (literal text after ^),
	 * minimum (shortest text matched outside groups, or -1 when unclear).
	 */
	private static function regex_shape( $pattern ) {
		$pattern  = rawurldecode( $pattern );
		$length   = strlen( $pattern );
		$anchored = '' !== $pattern && '^' === $pattern[0];
		$closed   = 1 === preg_match( '/(?<!\\\\)(?:\\\\\\\\)*(?:\$|\.[*+]|\(\.[*+]\))$/', $pattern );
		$prefix   = '';
		$literal  = true;
		$minimum  = 0;
		$last     = 0; // What the previous token added to $minimum.

		for ( $i = $anchored ? 1 : 0; $i < $length; $i++ ) {
			$char = $pattern[ $i ];
			if ( '|' === $char ) {
				// Top-level alternatives: nothing holds for all of them.
				return array( 'anchored' => false, 'closed' => false, 'prefix' => '', 'minimum' => -1 );
			}
			if ( '$' === $char && $i === $length - 1 ) {
				break;
			}
			if ( false !== strpos( '?*{', $char ) ) {
				if ( $literal && '' !== $prefix ) {
					$prefix = substr( $prefix, 0, -1 );
				}
				$literal  = false;
				$minimum -= $minimum >= 0 ? $last : 0;
				$last     = 0;
				if ( '{' === $char ) {
					$end = strpos( $pattern, '}', $i );
					$i   = false === $end ? $length : $end;
				}
				continue;
			}
			if ( '+' === $char ) {
				$literal = false;
				$last    = 0;
				continue;
			}
			if ( '(' === $char ) {
				$literal = false;
				$last    = 0;
				$end     = self::group_end( $pattern, $i );
				$body    = substr( $pattern, $i + 1, $end - $i - 1 );
				// Nested captures and special groups make lengths hard to compare.
				if ( preg_match( '/(?<!\\\\)\(|^\?(?!:)/', $body ) ) {
					$minimum = -1;
				}
				$i = $end;
				continue;
			}

			$last = 1;
			if ( '[' === $char ) {
				$literal = false;
				$i       = self::class_end( $pattern, $i );
			} elseif ( '\\' === $char && $i + 1 < $length ) {
				$char = $pattern[ ++$i ];
				if ( ctype_alnum( $char ) ) {
					$literal = false;
					// Only these always consume one character.
					$last = false !== strpos( 'dwshvDWSHV', $char ) ? 1 : 0;
				}
			} elseif ( false !== strpos( '.^$', $char ) ) {
				$literal = false;
				$last    = '.' === $char ? 1 : 0;
			}
			if ( $literal ) {
				$prefix .= $char;
			}
			$minimum += $minimum >= 0 ? $last : 0;
		}
		return array( 'anchored' => $anchored, 'closed' => $closed, 'prefix' => $prefix, 'minimum' => $minimum );
	}

	private static function class_end( $pattern, $start ) {
		$length = strlen( $pattern );
		$i      = $start + 1;
		if ( $i < $length && '^' === $pattern[ $i ] ) {
			$i++;
		}
		// A leading ] is a literal.
		for ( $first = true; $i < $length; $i++, $first = false ) {
			if ( '\\' === $pattern[ $i ] ) {
				$i++;
			} elseif ( ']' === $pattern[ $i ] && ! $first ) {
				break;
			}
		}
		return $i;
	}

	private static function group_end( $pattern, $start ) {
		$length = strlen( $pattern );
		$depth  = 0;
		for ( $i = $start; $i < $length; $i++ ) {
			if ( '\\' === $pattern[ $i ] ) {
				$i++;
			} elseif ( '[' === $pattern[ $i ] ) {
				$i = self::class_end( $pattern, $i );
			} elseif ( '(' === $pattern[ $i ] ) {
				$depth++;
			} elseif ( ')' === $pattern[ $i ] && 0 === --$depth ) {
				break;
			}
		}
		return $i;
	}

	/** True when the target is always shorter than the URL it replaces, e.g. ^/(.*)\.html$ to /$1. */
	private static function always_shortens( $pattern, $target ) {
		$shape = self::regex_shape( $pattern );
		$local = self::split_local( $target );
		if ( ! $shape['anchored'] || ! $shape['closed'] || $shape['minimum'] < 0 || null === $local ) {
			return false;
		}
		$captures = '/\$\{(\d+)\}|\$(\d{1,2})|\\\\(\d{1,2})/';
		preg_match_all( $captures, $target, $found );
		$used = array();
		foreach ( array_keys( $found[0] ) as $i ) {
			$used[] = (int) ( $found[1][ $i ] . $found[2][ $i ] . $found[3][ $i ] );
		}
		// $0 is the whole URL, and a repeated capture can outgrow it.
		if ( in_array( 0, $used, true ) || count( $used ) !== count( array_unique( $used ) ) ) {
			return false;
		}
		return strlen( preg_replace( $captures, '', self::local_string( $local ) ) ) < $shape['minimum'];
	}

	/** Does the stored rule say exactly what was requested? */
	public static function matches_payload( $raw, $payload ) {
		$item   = self::normalize_item( $raw );
		$stored = isset( $raw['match_data']['source'] ) && is_array( $raw['match_data']['source'] ) ? $raw['match_data']['source'] : array();
		foreach ( $payload['match_data']['source'] as $flag => $value ) {
			if ( ! array_key_exists( $flag, $stored ) || $stored[ $flag ] !== $value ) {
				return false;
			}
		}
		return self::same_source( $item['url'], $payload['url'] )
			&& $item['target_url'] === $payload['action_data']['url']
			&& $item['status'] === $payload['status']
			&& 'url' === $item['match_type']
			&& 'url' === $item['action_type']
			&& $item['action_code'] === $payload['action_code']
			&& $item['group_id'] === $payload['group_id']
			&& $item['regex'] === $payload['match_data']['source']['flag_regex'];
	}

	/** Redirection stores sources URL-decoded. */
	private static function same_source( $stored, $requested ) {
		return $stored === $requested || $stored === rawurldecode( $requested );
	}

	/** Rules present now that were not in the pre-create scan. */
	public static function new_items( $before, $after, $source_url ) {
		$known = array();
		foreach ( $before as $raw ) {
			$known[ self::normalize_item( $raw )['id'] ] = true;
		}
		$new = array();
		foreach ( $after as $raw ) {
			$id = self::normalize_item( $raw )['id'];
			if ( $id > 0 && ! isset( $known[ $id ] ) ) {
				$new[] = $raw;
			}
		}
		if ( count( $new ) > 1 ) {
			// Someone else added a rule at the same time; only ours can carry this source.
			$new = array_values( array_filter( $new, static function ( $raw ) use ( $source_url ) { return self::same_source( (string) $raw['url'], $source_url ); } ) );
		}
		return $new;
	}

	/** Delete one rule by ID and confirm it is gone. */
	public static function delete_redirect( $id ) {
		$id = absint( $id );
		if ( ! $id || is_wp_error( self::rest_request( 'POST', array(), array( 'items' => array( $id ) ), self::DELETE_ROUTE ) ) ) {
			return false;
		}
		$items = self::fetch_all_redirects();
		if ( is_wp_error( $items ) ) {
			return false;
		}
		foreach ( $items as $raw ) {
			if ( self::normalize_item( $raw )['id'] === $id ) {
				return false;
			}
		}
		return true;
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
		$encoded = wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		update_post_meta( $checkpoint_id, '_wpcmcp_snapshot', wp_slash( $encoded ) );
		if ( get_post_meta( $checkpoint_id, '_wpcmcp_snapshot', true ) !== $encoded ) {
			return new WP_Error( 'wpcmcp_redirect_checkpoint_failed', __( 'The redirect checkpoint could not be stored; nothing was changed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return (int) $checkpoint_id;
	}
}
