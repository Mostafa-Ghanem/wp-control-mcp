<?php

defined( 'ABSPATH' ) || exit;

/** OAuth resource metadata and bearer-token validation for the two MCP endpoints. */
final class WPCMCP_OAuth_Resource {
	const TOKEN_OPTION_PREFIX = 'wpcmcp_oauth_token_';
	const TOKEN_TTL            = 3600;
	const PREFIX               = 'grenada-wp-control/';
	const METADATA_PATH        = '/.well-known/oauth-protected-resource';
	/* Older abilities without a mode. They are annotated as normal writes, but they put PHP code live. */
	const CODE_ABILITIES       = array( 'grenada-wp-control/plugin-activate', 'grenada-wp-control/plugin-update-managed-file' );

	private static $active_token = null;
	private static $invalid_bearer = false;

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'parse_request', array( __CLASS__, 'maybe_serve_metadata' ), 0, 1 );
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 50, 1 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 100, 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_pre_dispatch' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_post_dispatch' ), 10, 1 );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'limit_ability' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_ability_permission_result', array( __CLASS__, 'ability_permission_result' ), PHP_INT_MAX, 2 );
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

	/**
	 * RFC 9728 section 3 puts the well-known path between the host and the path of the resource. The home path of
	 * a site in a subdirectory is already part of the resource path. Without an endpoint: the root document.
	 */
	public static function metadata_url( $endpoint = '' ) {
		$origin = preg_replace( '#\A([^:/]+://[^/]+).*\z#s', '$1', home_url( '/' ) );
		return $origin . self::METADATA_PATH . ( '' === $endpoint ? '' : (string) parse_url( self::endpoint_url( $endpoint ), PHP_URL_PATH ) );
	}

	/**
	 * "resource" is one exact endpoint URL: clients send it back as the audience of the token they ask for,
	 * and tokens are only issued for an endpoint. resource_endpoints is our own addition.
	 */
	public static function metadata_document( $endpoint = 'mcp' ) {
		return array(
			'resource'                 => self::endpoint_url( $endpoint ),
			'authorization_servers'    => array( home_url( '/' ) ),
			'resource_endpoints'       => array( self::endpoint_url( 'mcp' ), self::endpoint_url( 'meta' ) ),
			'scopes_supported'         => array( 'read', 'write', 'danger' ),
			'bearer_methods_supported' => array( 'header' ),
		);
	}

	/** Serve the metadata without requiring rewrite-rule flushing. */
	public static function maybe_serve_metadata( $wp ) {
		$path     = parse_url( self::server_value( 'REQUEST_URI' ), PHP_URL_PATH );
		$path     = is_string( $path ) ? self::normalize_path( $path ) : '';
		$endpoint = '';
		foreach ( array( self::metadata_url() => 'mcp', self::metadata_url( 'mcp' ) => 'mcp', self::metadata_url( 'meta' ) => 'meta' ) as $url => $name ) {
			if ( $path === self::normalize_path( parse_url( $url, PHP_URL_PATH ) ) ) { $endpoint = $name; }
		}
		if ( '' === $endpoint ) {
			return;
		}

		$method = self::server_value( 'REQUEST_METHOD' );
		$method = '' !== $method ? strtoupper( $method ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			if ( function_exists( 'status_header' ) ) { status_header( 405 ); }
			header( 'Allow: GET, HEAD' );
			header( 'Content-Type: application/json; charset=UTF-8' );
			echo wp_json_encode( array( 'error' => 'method_not_allowed' ) );
			exit;
		}

		if ( function_exists( 'status_header' ) ) { status_header( 200 ); }
		if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
		header( 'Content-Type: application/json; charset=UTF-8' );
		echo wp_json_encode( self::metadata_document( $endpoint ), JSON_UNESCAPED_SLASHES );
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

	/** Remove expired, non-autoloaded bearer-token options in bounded batches. */
	public static function cleanup_expired_tokens( $limit = 500 ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) || ! is_callable( array( $wpdb, 'get_col' ) ) || ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'esc_like' ) ) ) {
			return 0;
		}
		$limit = max( 1, min( 1000, (int) $limit ) );
		$pattern = $wpdb->esc_like( self::TOKEN_OPTION_PREFIX ) . '%';
		$deleted = 0;
		$last    = '';
		// Go on behind the tokens that are still valid, for at most 20 batches.
		for ( $batch = 0; $batch < 20; $batch++ ) {
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name ASC LIMIT %d", $pattern, $last, $limit ) );
			$names = is_array( $names ) ? $names : array();
			foreach ( $names as $name ) {
				$last = (string) $name;
				if ( 0 !== strpos( $last, self::TOKEN_OPTION_PREFIX ) ) { continue; }
				$record = get_option( $last, false );
				if ( is_array( $record ) && isset( $record['expires_at'] ) && is_int( $record['expires_at'] ) && $record['expires_at'] <= time() ) {
					delete_option( $last );
					$deleted++;
				}
			}
			if ( count( $names ) < $limit ) { break; }
		}
		return $deleted;
	}

	/**
	 * Resolve the current user only when a Bearer token targets /mcp or /meta.
	 * Before WordPress serves the REST request the route is not final, so nobody is signed in;
	 * WP_REST_Server::serve_request() then asks again, as it does for Application Passwords.
	 */
	public static function determine_current_user( $user_id ) {
		self::$active_token = null;
		self::$invalid_bearer = false;

		$endpoint = self::current_endpoint();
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
		return (int) $record['user_id'];
	}

	/** Return one generic 401 challenge for absent, expired, revoked, unknown or wrong-resource tokens. */
	public static function rest_authentication_errors( $result ) {
		if ( '' === self::current_endpoint() || ( ! self::$invalid_bearer && null !== self::$active_token ) ) {
			return $result;
		}
		if ( ! self::$invalid_bearer && ( is_wp_error( $result ) || ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) ) ) {
			return $result;
		}

		return new WP_Error(
			'wpcmcp_oauth_unauthorized',
			__( 'Authentication is required for this MCP endpoint.', 'wp-control-mcp' ),
			array( 'status' => 401 )
		);
	}

	/** Name the metadata in every 401 of our endpoints. WordPress does not send headers that are in the data of a WP_Error. */
	public static function rest_post_dispatch( $response ) {
		$endpoint = self::current_endpoint();
		if ( '' !== $endpoint && is_object( $response ) && is_callable( array( $response, 'get_status' ) ) && is_callable( array( $response, 'header' ) ) && 401 === (int) $response->get_status() ) {
			$response->header( 'WWW-Authenticate', 'Bearer ' . ( self::$invalid_bearer ? 'error="invalid_token", ' : '' ) . 'resource_metadata="' . self::metadata_url( $endpoint ) . '"' );
		}
		return $response;
	}

	/**
	 * Enforce scopes before the MCP Adapter dispatches its JSON-RPC tool call.
	 * This gives the HTTP 403; limit_ability() is the check that no call can go around.
	 */
	public static function rest_pre_dispatch( $result, $server, $request ) {
		if ( null !== $result || null === self::$active_token || ! is_object( $request ) || ! is_callable( array( $request, 'get_route' ) ) ) {
			return $result;
		}
		$endpoint = self::endpoint_from_rest_route( $request->get_route() );
		if ( '' === $endpoint || ! self::resource_matches( self::$active_token['resource'], self::endpoint_url( $endpoint ) ) ) {
			return $result;
		}

		foreach ( self::requested_ability_names( $request ) as $ability_name ) {
			$mode = self::mode_for_ability( $ability_name );
			if ( null !== $mode && 'meta' !== $mode && ! self::scope_allows( self::$active_token['scope'], $mode ) ) {
				return self::insufficient_scope_response( $mode, $request, $endpoint );
			}
		}

		return $result;
	}

	/** Put the scope check in front of the permission callback of every ability, also of other plugins. */
	public static function limit_ability( $args, $name ) {
		if ( ! is_array( $args ) || ! isset( $args['permission_callback'] ) || ! is_callable( $args['permission_callback'] ) ) {
			return $args;
		}
		$callback = $args['permission_callback'];
		$args['permission_callback'] = static function ( ...$input ) use ( $callback, $name ) {
			$allowed = WPCMCP_OAuth_Resource::ability_permission_result( true, $name );
			return true === $allowed ? call_user_func_array( $callback, $input ) : $allowed;
		};
		return $args;
	}

	/** WordPress 7.1 and later also call this directly, for abilities without a permission callback. */
	public static function ability_permission_result( $permission, $ability_name ) {
		if ( true !== $permission || null === self::$active_token ) {
			return $permission;
		}
		$mode = self::mode_for_ability( $ability_name );
		$mode = null === $mode ? 'danger' : $mode;
		return 'meta' === $mode || self::scope_allows( self::$active_token['scope'], $mode ) ? $permission : new WP_Error(
			'insufficient_scope',
			__( 'The access token does not have the required scope.', 'wp-control-mcp' ),
			array( 'status' => 403, 'scope' => $mode )
		);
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

	/**
	 * The endpoint WordPress is about to run, or ''. Only the parsed route counts: a posted rest_route
	 * replaces the one in the URL, so the URL can name /mcp while another route runs.
	 */
	private static function current_endpoint() {
		if ( ! function_exists( 'wp_is_serving_rest_request' ) || ! wp_is_serving_rest_request() ) {
			return '';
		}
		return self::endpoint_from_rest_route( $GLOBALS['wp']->query_vars['rest_route'] ?? null );
	}

	private static function endpoint_from_rest_route( $route ) {
		$routes = array( '/wp-control-mcp/mcp' => 'mcp', '/wp-control-mcp/meta' => 'meta' );
		$route  = is_string( $route ) ? rtrim( $route, '/' ) : '';
		return isset( $routes[ $route ] ) ? $routes[ $route ] : '';
	}

	private static function normalize_path( $path ) {
		return trim( (string) $path, '/' );
	}

	private static function server_value( $key ) {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) { return ''; }
		return function_exists( 'wp_unslash' ) ? wp_unslash( $_SERVER[ $key ] ) : $_SERVER[ $key ];
	}

	/** The MCP Adapter reads the raw body whatever the content type is; get_json_params() would miss a call sent as text. */
	private static function request_body( $request ) {
		$body = is_callable( array( $request, 'get_body' ) ) ? json_decode( (string) $request->get_body(), true ) : null;
		return is_array( $body ) ? $body : array();
	}

	private static function requested_ability_names( $request ) {
		$body = self::request_body( $request );
		$messages = isset( $body['method'] ) ? array( $body ) : $body;
		$names = array();
		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) || 'tools/call' !== ( $message['method'] ?? '' ) || ! isset( $message['params'] ) || ! is_array( $message['params'] ) ) { continue; }
			$params = $message['params'];
			$tool_name = isset( $params['name'] ) && is_string( $params['name'] ) ? self::normalize_tool_name( $params['name'] ) : '';
			$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
			if ( self::PREFIX . 'tools-execute' === $tool_name ) {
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

	/** Null only for a name that is not registered. An ability whose mode is not known needs danger. */
	private static function mode_for_ability( $ability_name ) {
		if ( ! is_string( $ability_name ) || '' === $ability_name ) { return null; }
		if ( class_exists( 'WPCMCP_Module_Registry' ) ) {
			$definitions = WPCMCP_Module_Registry::definitions();
			if ( isset( $definitions[ $ability_name ] ) && isset( $definitions[ $ability_name ]['mode'] ) ) {
				return $definitions[ $ability_name ]['mode'];
			}
		}
		$registered = function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name );
		// Only our own abilities may state their mode; for other plugins the bridge profile decides.
		if ( $registered && 0 === strpos( $ability_name, self::PREFIX ) ) {
			$ability = wp_get_ability( $ability_name );
			$meta = is_object( $ability ) && is_callable( array( $ability, 'get_meta' ) ) ? $ability->get_meta() : array();
			if ( isset( $meta['wpcmcp']['mode'] ) && in_array( $meta['wpcmcp']['mode'], array( 'read', 'write', 'danger', 'meta' ), true ) ) {
				return $meta['wpcmcp']['mode'];
			}
			if ( in_array( $ability_name, self::CODE_ABILITIES, true ) ) { return 'danger'; }
			if ( isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ) {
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
			return $registered ? 'danger' : null;
		}
		return $registered ? 'danger' : null;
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

	private static function insufficient_scope_response( $mode, $request, $endpoint ) {
		$id = self::request_body( $request )['id'] ?? null;
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => is_string( $id ) || is_int( $id ) ? $id : null,
				'error'   => array(
					'code'    => -32003,
					'message' => __( 'The access token does not have the required scope.', 'wp-control-mcp' ),
					'data'    => array( 'error' => 'insufficient_scope', 'scope' => $mode ),
				),
			),
			403,
			array( 'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="' . $mode . '", resource_metadata="' . self::metadata_url( $endpoint ) . '"' )
		);
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
