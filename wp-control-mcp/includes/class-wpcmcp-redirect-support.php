<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Redirect_Support {
	const CHECKPOINT_POST_TYPE = 'wpcmcp_redir_cp';
	const REST_ROUTE           = '/redirection/v1/redirect';
	const DELETE_ROUTE         = '/redirection/v1/bulk/redirect/delete';
	const MIN_PER_PAGE         = 5;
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
			'query'    => isset( $source['flag_query'] ) ? (string) $source['flag_query'] : 'exact',
		);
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
		foreach ( array( &$source, &$local ) as &$side ) {
			if ( $rule['trailing'] && '/' !== $side['path'] ) {
				$side['path'] = preg_replace( '@/$@', '', $side['path'] );
			}
			if ( $rule['case'] ) {
				$side['path']  = self::lower( $side['path'] );
				$side['query'] = self::lower( $side['query'] );
			}
		}
		unset( $side );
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
	 * Returns the chain of URLs when it never ends, or null when it is safe.
	 */
	public static function find_loop( $source_url, $target_url, $is_regex, $flag_trailing, $flag_case, $flag_query, $existing_items ) {
		$rules = array(
			array( 'url' => $source_url, 'targets' => array( $target_url ), 'regex' => $is_regex, 'trailing' => $flag_trailing, 'case' => $flag_case, 'query' => $flag_query ),
		);
		foreach ( $existing_items as $raw ) {
			$rule = is_array( $raw ) ? self::to_rule( $raw ) : array( 'targets' => array() );
			if ( $rule['targets'] ) {
				$rules[] = $rule;
			}
		}

		// Captures are unknown until a request arrives, so try a word and a number.
		$starts = array( $target_url );
		if ( $is_regex && preg_match( '/\$\{?\d|\\\\\d/', $target_url ) ) {
			$starts = array();
			foreach ( array( 'sample', '1' ) as $sample ) {
				$starts[] = preg_replace( '/\$\{\d+\}|\$\d{1,2}|\\\\\d{1,2}/', $sample, $target_url );
			}
		}

		$safe = array();
		foreach ( $starts as $start ) {
			$chain = self::follow( $start, $rules, array(), $safe );
			if ( null !== $chain ) {
				array_unshift( $chain, $source_url );
				return $chain;
			}
		}
		return null;
	}

	private static function follow( $url, $rules, $path, &$safe ) {
		$local = self::split_local( $url );
		if ( null === $local ) {
			return null;
		}
		$node = self::local_string( $local );
		if ( isset( $safe[ $node ] ) ) {
			return null;
		}
		$looped        = isset( $path[ $node ] ) || count( $path ) >= self::MAX_GRAPH_HOPS;
		$path[ $node ] = true;
		if ( $looped ) {
			return array_merge( array_map( 'strval', array_keys( $path ) ), array( $node ) );
		}

		foreach ( $rules as $rule ) {
			if ( ! self::rule_matches( $rule, $local ) ) {
				continue;
			}
			foreach ( $rule['targets'] as $target ) {
				$next  = $rule['regex'] ? (string) @preg_replace( self::regex( $rule['url'], $rule['case'] ), $target, $node ) : $target;
				$chain = self::follow( $next, $rules, $path, $safe );
				if ( null !== $chain ) {
					return $chain;
				}
			}
		}
		$safe[ $node ] = true;
		return null;
	}

	/** Does the stored rule say exactly what was requested? */
	public static function matches_payload( $raw, $payload ) {
		$item = self::normalize_item( $raw );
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
