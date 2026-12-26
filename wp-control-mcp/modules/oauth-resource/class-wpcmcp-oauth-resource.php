<?php

defined( 'ABSPATH' ) || exit;

/** OAuth resource metadata and bearer-token validation for the two MCP endpoints. */
final class WPCMCP_OAuth_Resource {
	const TOKEN_OPTION_PREFIX = 'wpcmcp_oauth_token_';
	const TOKEN_TTL            = 3600;
	const PREFIX               = 'grenada-wp-control/';

	private static $active_token = null;
	private static $active_user_id = 0;
	private static $invalid_bearer = false;

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'parse_request', array( __CLASS__, 'maybe_serve_metadata' ), 0, 1 );
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 50, 1 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 100, 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_pre_dispatch' ), 10, 3 );
		add_filter( 'wp_ability_permission_result', array( __CLASS__, 'ability_permission_result' ), 10, 4 );
		add_filter( 'user_has_cap', array( __CLASS__, 'user_has_cap' ), 99, 4 );
		return true;
	}

	/** Return the URL of one of the two protected MCP endpoints. */
	public static function endpoint_url( $endpoint ) {
		if ( ! in_array( $endpoint, array( 'mcp', 'meta' ), true ) ) {
			return '';
		}
		$path = 'wp-control-mcp/' . $endpoint;
		return function_exists( 'rest_url' ) ? rest_url( $path ) : home_url( '/wp-json/' . $path );
	}

	public static function metadata_url() {
		return home_url( '/.well-known/oauth-protected-resource' );
	}

	/**
	 * Root-level RFC 9728 metadata. Tokens still bind to an exact endpoint URL;
	 * resource_endpoints documents both supported audiences for clients.
	 */
	public static function metadata_document() {
		$api_resource = function_exists( 'rest_url' ) ? rest_url( 'wp-control-mcp/' ) : home_url( '/wp-json/wp-control-mcp/' );
		return array(
			'resource'                 => $api_resource,
			'authorization_servers'    => array( home_url( '/' ) ),
			'resource_endpoints'       => array( self::endpoint_url( 'mcp' ), self::endpoint_url( 'meta' ) ),
			'scopes_supported'         => array( 'read', 'write', 'danger' ),
			'bearer_methods_supported' => array( 'header' ),
		);
	}

	/** Serve the root-level metadata without requiring rewrite-rule flushing. */
	public static function maybe_serve_metadata( $wp ) {
		$request_uri = self::server_value( 'REQUEST_URI' );
		$request_path = '' !== $request_uri ? parse_url( $request_uri, PHP_URL_PATH ) : '';
		$metadata_path = parse_url( self::metadata_url(), PHP_URL_PATH );
		if ( ! is_string( $request_path ) || ! is_string( $metadata_path ) || self::normalize_path( $request_path ) !== self::normalize_path( $metadata_path ) ) {
			return;
		}

		$method = self::server_value( 'REQUEST_METHOD' );
		$method = '' !== $method ? strtoupper( $method ) : 'GET';
		if ( 'GET' !== $method ) {
			if ( function_exists( 'status_header' ) ) { status_header( 405 ); }
			header( 'Allow: GET' );
			header( 'Content-Type: application/json; charset=UTF-8' );
			echo wp_json_encode( array( 'error' => 'method_not_allowed' ) );
			exit;
		}

		if ( function_exists( 'status_header' ) ) { status_header( 200 ); }
		if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
		header( 'Content-Type: application/json; charset=UTF-8' );
		echo wp_json_encode( self::metadata_document(), JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Create a one-hour opaque token. The database stores only its SHA-256 hash.
	 * A null scope defaults to read; danger is never implied.
	 *
	 * @return array|WP_Error
	 */
	public static function issue_token( $user_id, $client_id, $scopes, $resource ) {
		if ( ! is_int( $user_id ) && ( ! is_string( $user_id ) || 1 !== preg_match( '/\A[0-9]+\z/', $user_id ) ) ) {
			return self::error( 'wpcmcp_oauth_user_invalid', __( 'The OAuth user is unavailable.', 'wp-control-mcp' ), 400 );
		}
		$user_id = (int) $user_id;
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		if ( 0 === $user_id || ! is_object( $user ) ) {
			return self::error( 'wpcmcp_oauth_user_invalid', __( 'The OAuth user is unavailable.', 'wp-control-mcp' ), 400 );
		}
		if ( ! is_string( $client_id ) || '' === trim( $client_id ) || strlen( $client_id ) > 255 || preg_match( '/[\x00-\x1F\x7F]/', $client_id ) ) {
			return self::error( 'wpcmcp_oauth_client_invalid', __( 'The OAuth client is invalid.', 'wp-control-mcp' ), 400 );
		}

		$scopes = self::normalize_scopes( $scopes );
		$resources = self::normalize_resources( $resource );
		if ( is_wp_error( $scopes ) ) { return $scopes; }
		if ( is_wp_error( $resources ) ) { return $resources; }

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			try {
				$token = bin2hex( random_bytes( 32 ) );
			} catch ( Throwable $e ) {
				return self::error( 'wpcmcp_oauth_random_failed', __( 'A secure access token could not be created.', 'wp-control-mcp' ), 500 );
			}

			$record = array(
				'user_id'    => $user_id,
				'client_id'  => $client_id,
				'scope'      => $scopes,
				'resource'   => 1 === count( $resources ) ? $resources[0] : $resources,
				'expires_at' => time() + self::TOKEN_TTL,
			);
			if ( add_option( self::token_option_name( $token ), $record, '', false ) ) {
				return array(
					'access_token' => $token,
					'token_type'   => 'Bearer',
					'expires_in'   => self::TOKEN_TTL,
					'scope'        => $scopes,
					'resource'     => $record['resource'],
				);
			}
		}

		return self::error( 'wpcmcp_oauth_store_failed', __( 'The access token could not be stored.', 'wp-control-mcp' ), 500 );
	}

	/** Revocation is idempotent so callers cannot use it to discover stored tokens. */
	public static function revoke_token( $token ) {
		if ( ! self::valid_token_format( $token ) ) {
			return false;
		}
		delete_option( self::token_option_name( $token ) );
		return true;
	}

	/** Resolve the current user only when a Bearer token targets /mcp or /meta. */
	public static function determine_current_user( $user_id ) {
		self::$active_token = null;
		self::$active_user_id = 0;
		self::$invalid_bearer = false;

		$endpoint = self::endpoint_from_server_request();
		$authorization = self::authorization_header();
		if ( '' === $endpoint || ! $authorization['bearer'] ) {
			return $user_id;
		}

		if ( ! self::valid_token_format( $authorization['token'] ) ) {
			self::$invalid_bearer = true;
			return false;
		}

		$record = get_option( self::token_option_name( $authorization['token'] ), false );
		if ( ! self::valid_record( $record ) || $record['expires_at'] <= time() || ! self::resource_matches( $record['resource'], self::endpoint_url( $endpoint ) ) ) {
			self::$invalid_bearer = true;
			return false;
		}

		$user = function_exists( 'get_userdata' ) ? get_userdata( (int) $record['user_id'] ) : false;
		if ( ! is_object( $user ) || ! isset( $user->ID ) || (int) $user->ID !== (int) $record['user_id'] ) {
			self::$invalid_bearer = true;
			return false;
		}

		self::$active_token = $record;
		self::$active_user_id = (int) $record['user_id'];
		return self::$active_user_id;
	}

	/** Return one generic 401 challenge for absent, expired, revoked, unknown or wrong-resource tokens. */
	public static function rest_authentication_errors( $result ) {
		if ( '' === self::endpoint_from_server_request() || ( ! self::$invalid_bearer && null !== self::$active_token ) ) {
			return $result;
		}
		if ( ! self::$invalid_bearer && function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			return $result;
		}

		return new WP_Error(
			'wpcmcp_oauth_unauthorized',
			__( 'Authentication is required for this MCP endpoint.', 'wp-control-mcp' ),
			array(
				'status'  => 401,
				'headers' => array( 'WWW-Authenticate' => self::unauthorized_challenge() ),
			)
		);
	}

	/**
	 * Enforce scopes before the MCP Adapter dispatches its JSON-RPC tool call.
	 * This path works on WordPress 6.9 and 7.0, where the Abilities API has no
	 * wp_ability_permission_result filter yet.
	 */
	public static function rest_pre_dispatch( $result, $server, $request ) {
		if ( null !== $result || null === self::$active_token || ! is_object( $request ) || ! is_callable( array( $request, 'get_route' ) ) ) {
			return $result;
		}
		$endpoint = self::endpoint_from_rest_route( $request->get_route() );
		if ( '' === $endpoint || ! self::resource_matches( self::$active_token['resource'], self::endpoint_url( $endpoint ) ) ) {
			return $result;
		}

		foreach ( self::requested_ability_names( $endpoint, $request ) as $ability_name ) {
			$mode = self::mode_for_ability( $ability_name );
			if ( null !== $mode && 'meta' !== $mode && ! self::scope_allows( self::$active_token['scope'], $mode ) ) {
				return self::insufficient_scope_response( $mode, $request );
			}
		}

		return $result;
	}

	/** Add a structured scope error where WordPress 7.1+ supports it. */
	public static function ability_permission_result( $permission, $ability_name, $input = null, $ability = null ) {
		if ( true !== $permission || null === self::$active_token ) {
			return $permission;
		}
		$mode = self::mode_for_ability( $ability_name );
		if ( null === $mode ) {
			return $permission;
		}
		if ( 'meta' === $mode || self::scope_allows( self::$active_token['scope'], $mode ) ) {
			return $permission;
		}
		return self::insufficient_scope_error( $mode );
	}

	/** Fallback denial for permission checks on WordPress 6.9 and 7.0. */
	public static function user_has_cap( $allcaps, $caps, $args, $user ) {
		if ( null === self::$active_token || ! is_array( $allcaps ) ) {
			return $allcaps;
		}
		$ability_name = self::ability_from_backtrace();
		if ( null === $ability_name ) {
			return $allcaps;
		}
		$mode = self::mode_for_ability( $ability_name );
		if ( null === $mode || 'meta' === $mode || self::scope_allows( self::$active_token['scope'], $mode ) ) {
			return $allcaps;
		}
		foreach ( (array) $caps as $capability ) {
			$allcaps[ $capability ] = false;
		}
		return $allcaps;
	}

	private static function normalize_scopes( $scopes ) {
		if ( null === $scopes ) {
			return array( 'read' );
		}
		if ( is_string( $scopes ) ) {
			$scopes = '' === trim( $scopes ) ? array() : preg_split( '/\s+/', trim( $scopes ) );
		}
		if ( ! is_array( $scopes ) || ! $scopes ) {
			return self::error( 'wpcmcp_oauth_scope_invalid', __( 'The requested OAuth scope is invalid.', 'wp-control-mcp' ), 400 );
		}
		$normalized = array();
		foreach ( $scopes as $scope ) {
			if ( ! is_string( $scope ) || ! in_array( $scope, array( 'read', 'write', 'danger' ), true ) ) {
				return self::error( 'wpcmcp_oauth_scope_invalid', __( 'The requested OAuth scope is invalid.', 'wp-control-mcp' ), 400 );
			}
			if ( ! in_array( $scope, $normalized, true ) ) {
				$normalized[] = $scope;
			}
		}
		$ordered = array();
		foreach ( array( 'read', 'write', 'danger' ) as $scope ) {
			if ( in_array( $scope, $normalized, true ) ) { $ordered[] = $scope; }
		}
		return $ordered;
	}

	private static function normalize_resources( $resource ) {
		if ( is_string( $resource ) ) {
			$resource = array( $resource );
		}
		if ( ! is_array( $resource ) || ! $resource || count( $resource ) > 2 ) {
			return self::error( 'wpcmcp_oauth_resource_invalid', __( 'The requested OAuth resource is invalid.', 'wp-control-mcp' ), 400 );
		}
		$allowed = array( self::endpoint_url( 'mcp' ), self::endpoint_url( 'meta' ) );
		$normalized = array();
		foreach ( $resource as $url ) {
			if ( ! is_string( $url ) || ! in_array( $url, $allowed, true ) || in_array( $url, $normalized, true ) ) {
				return self::error( 'wpcmcp_oauth_resource_invalid', __( 'The requested OAuth resource is invalid.', 'wp-control-mcp' ), 400 );
			}
			$normalized[] = $url;
		}
		return $normalized;
	}

	private static function valid_record( $record ) {
		return is_array( $record ) && isset( $record['user_id'], $record['client_id'], $record['scope'], $record['resource'], $record['expires_at'] )
			&& is_int( $record['user_id'] ) && $record['user_id'] > 0
			&& is_string( $record['client_id'] ) && '' !== $record['client_id']
			&& is_array( $record['scope'] ) && self::valid_stored_scopes( $record['scope'] )
			&& self::valid_stored_resources( $record['resource'] )
			&& is_int( $record['expires_at'] );
	}

	private static function valid_stored_scopes( $scopes ) {
		if ( ! $scopes ) { return false; }
		foreach ( $scopes as $scope ) {
			if ( ! is_string( $scope ) || ! in_array( $scope, array( 'read', 'write', 'danger' ), true ) ) { return false; }
		}
		return count( array_unique( $scopes ) ) === count( $scopes );
	}

	private static function valid_stored_resources( $resource ) {
		$resources = is_array( $resource ) ? $resource : array( $resource );
		$allowed = array( self::endpoint_url( 'mcp' ), self::endpoint_url( 'meta' ) );
		if ( ! $resources || count( $resources ) > 2 ) { return false; }
		foreach ( $resources as $url ) {
			if ( ! is_string( $url ) || ! in_array( $url, $allowed, true ) ) { return false; }
		}
		return count( array_unique( $resources ) ) === count( $resources );
	}

	private static function valid_token_format( $token ) {
		return is_string( $token ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/i', $token );
	}

	private static function token_option_name( $token ) {
		return self::TOKEN_OPTION_PREFIX . hash( 'sha256', $token );
	}

	private static function resource_matches( $stored_resource, $current_resource ) {
		$resources = is_array( $stored_resource ) ? $stored_resource : array( $stored_resource );
		return in_array( $current_resource, $resources, true );
	}

	private static function authorization_header() {
		$values = array();
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			$value = self::server_value( $key );
			if ( '' !== trim( $value ) ) {
				$values[] = trim( $value );
			}
		}
		if ( ! $values && function_exists( 'getallheaders' ) ) {
			$headers = getallheaders();
			if ( is_array( $headers ) ) {
				foreach ( $headers as $name => $value ) {
					if ( is_string( $name ) && 0 === strcasecmp( $name, 'Authorization' ) && is_string( $value ) ) { $values[] = trim( function_exists( 'wp_unslash' ) ? wp_unslash( $value ) : $value ); }
				}
			}
		}
		if ( ! $values || 1 !== preg_match( '/\ABearer(?:\s|$)/i', $values[0] ) ) {
			return array( 'bearer' => false, 'token' => null );
		}
		if ( 1 !== preg_match( '/\ABearer[\t ]+([a-f0-9]{64})\z/i', $values[0], $match ) ) {
			return array( 'bearer' => true, 'token' => null );
		}
		return array( 'bearer' => true, 'token' => $match[1] );
	}

	private static function endpoint_from_server_request() {
		$route = self::rest_route_from_server();
		$endpoint = self::endpoint_from_rest_route( $route );
		if ( '' !== $endpoint ) {
			return $endpoint;
		}
		$request_uri = self::server_value( 'REQUEST_URI' );
		$request_path = '' !== $request_uri ? parse_url( $request_uri, PHP_URL_PATH ) : '';
		if ( ! is_string( $request_path ) ) { return ''; }
		foreach ( array( 'mcp', 'meta' ) as $name ) {
			$endpoint_path = parse_url( self::endpoint_url( $name ), PHP_URL_PATH );
			if ( is_string( $endpoint_path ) && self::normalize_path( $request_path ) === self::normalize_path( $endpoint_path ) ) {
				return $name;
			}
		}
		return '';
	}

	private static function rest_route_from_server() {
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			return function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['rest_route'] ) : $_GET['rest_route'];
		}
		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			return $GLOBALS['wp']->query_vars['rest_route'];
		}
		return '';
	}

	private static function endpoint_from_rest_route( $route ) {
		if ( ! is_string( $route ) ) { return ''; }
		$route = self::normalize_path( $route );
		if ( 0 === strpos( $route, 'wp-json/' ) ) {
			$route = substr( $route, strlen( 'wp-json/' ) );
		}
		if ( 'wp-control-mcp/mcp' === $route ) { return 'mcp'; }
		if ( 'wp-control-mcp/meta' === $route ) { return 'meta'; }
		return '';
	}

	private static function normalize_path( $path ) {
		return trim( (string) $path, '/' );
	}

	private static function server_value( $key ) {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) { return ''; }
		return function_exists( 'wp_unslash' ) ? wp_unslash( $_SERVER[ $key ] ) : $_SERVER[ $key ];
	}

	private static function requested_ability_names( $endpoint, $request ) {
		if ( ! is_callable( array( $request, 'get_json_params' ) ) ) { return array(); }
		try {
			$body = $request->get_json_params();
		} catch ( Throwable $e ) {
			return array();
		}
		if ( ! is_array( $body ) ) { return array(); }
		$messages = isset( $body['method'] ) ? array( $body ) : $body;
		$names = array();
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) || 'tools/call' !== ( $message['method'] ?? '' ) || ! isset( $message['params'] ) || ! is_array( $message['params'] ) ) { continue; }
			$params = $message['params'];
			$tool_name = isset( $params['name'] ) && is_string( $params['name'] ) ? self::normalize_tool_name( $params['name'] ) : '';
			$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			if ( 'meta' === $endpoint && self::PREFIX . 'tools-execute' === $tool_name ) {
				$calls = isset( $arguments['calls'] ) && is_array( $arguments['calls'] ) ? $arguments['calls'] : array();
				foreach ( $calls as $call ) {
					if ( is_array( $call ) && isset( $call['name'] ) && is_string( $call['name'] ) ) { $names[] = self::normalize_tool_name( $call['name'] ); }
				}
			} elseif ( '' !== $tool_name ) {
				$names[] = $tool_name;
			}
		}
		return $names;
	}

	private static function normalize_tool_name( $name ) {
		if ( 0 === strpos( $name, self::PREFIX ) || false !== strpos( $name, '/' ) ) { return $name; }
		$mcp_prefix = 'grenada-wp-control-';
		if ( 0 === strpos( $name, $mcp_prefix ) ) {
			return self::PREFIX . substr( $name, strlen( $mcp_prefix ) );
		}
		return self::PREFIX . $name;
	}

	private static function mode_for_ability( $ability_name ) {
		if ( ! is_string( $ability_name ) || '' === $ability_name ) { return null; }
		if ( class_exists( 'WPCMCP_Module_Registry' ) ) {
			$definitions = WPCMCP_Module_Registry::definitions();
			if ( isset( $definitions[ $ability_name ] ) && isset( $definitions[ $ability_name ]['mode'] ) ) {
				return $definitions[ $ability_name ]['mode'];
			}
		}
		if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name ) ) {
			$ability = wp_get_ability( $ability_name );
			$meta = is_object( $ability ) && is_callable( array( $ability, 'get_meta' ) ) ? $ability->get_meta() : array();
			if ( isset( $meta['wpcmcp']['mode'] ) && in_array( $meta['wpcmcp']['mode'], array( 'read', 'write', 'danger', 'meta' ), true ) ) {
				return $meta['wpcmcp']['mode'];
			}
			if ( 0 === strpos( $ability_name, self::PREFIX ) && isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ) {
				if ( ! empty( $meta['annotations']['readonly'] ) ) { return 'read'; }
				return ! empty( $meta['annotations']['destructive'] ) ? 'danger' : 'write';
			}
		}
		try {
			$resolved = apply_filters( 'wpcmcp_meta_resolve_tool', null, $ability_name );
			if ( is_array( $resolved ) && isset( $resolved['profile']['mode'] ) && in_array( $resolved['profile']['mode'], array( 'read', 'write', 'danger' ), true ) ) {
				return $resolved['profile']['mode'];
			}
		} catch ( Throwable $e ) {
			return null;
		}
		return null;
	}

	private static function scope_allows( $scopes, $mode ) {
		$required = array(
			'read'   => array( 'read', 'write', 'danger' ),
			'write'  => array( 'write', 'danger' ),
			'danger' => array( 'danger' ),
		);
		if ( ! isset( $required[ $mode ] ) || ! is_array( $scopes ) ) { return false; }
		return (bool) array_intersect( $required[ $mode ], $scopes );
	}

	private static function ability_from_backtrace() {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT, 16 ) as $frame ) {
			if ( isset( $frame['class'], $frame['function'], $frame['object'] ) && 'WP_Ability' === $frame['class'] && 'check_permissions' === $frame['function'] && is_object( $frame['object'] ) && is_callable( array( $frame['object'], 'get_name' ) ) ) {
				return $frame['object']->get_name();
			}
		}
		return null;
	}

	private static function unauthorized_challenge() {
		return 'Bearer resource_metadata="' . self::metadata_url() . '"';
	}

	private static function insufficient_scope_header( $mode ) {
		return 'Bearer error="insufficient_scope", scope="' . $mode . '", resource_metadata="' . self::metadata_url() . '"';
	}

	private static function insufficient_scope_error( $mode ) {
		return new WP_Error(
			'insufficient_scope',
			__( 'The access token does not have the required scope.', 'wp-control-mcp' ),
			array(
				'status'  => 403,
				'headers' => array( 'WWW-Authenticate' => self::insufficient_scope_header( $mode ) ),
			)
		);
	}

	private static function insufficient_scope_response( $mode, $request ) {
		$id = null;
		if ( is_object( $request ) && is_callable( array( $request, 'get_json_params' ) ) ) {
			try {
				$request_body = $request->get_json_params();
				if ( is_array( $request_body ) && ( is_string( $request_body['id'] ?? null ) || is_int( $request_body['id'] ?? null ) ) ) { $id = $request_body['id']; }
			} catch ( Throwable $e ) {
				$id = null;
			}
		}
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => -32003,
				'message' => __( 'The access token does not have the required scope.', 'wp-control-mcp' ),
				'data'    => array( 'error' => 'insufficient_scope', 'scope' => $mode ),
			),
		);
		$headers = array( 'WWW-Authenticate' => self::insufficient_scope_header( $mode ) );
		if ( class_exists( 'WP_REST_Response' ) ) {
			return new WP_REST_Response( $body, 403, $headers );
		}
		$error = self::insufficient_scope_error( $mode );
		return $error;
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
