<?php

defined( 'ABSPATH' ) || exit;

/** Same-site OAuth authorization server for MCP clients. */
final class WPCMCP_OAuth_Server {
	const CLIENTS_OPTION         = 'wpcmcp_oauth_clients';
	const CLIENT_CACHE_PREFIX    = 'wpcmcp_oauth_client_metadata_';
	const FAMILIES_OPTION        = 'wpcmcp_oauth_families';
	const DYNAMIC_OPTION         = 'wpcmcp_oauth_dynamic_registration';
	const CODE_PREFIX            = 'wpcmcp_oauth_code_';
	const CODE_USED_PREFIX       = 'wpcmcp_oauth_code_used_';
	const REFRESH_PREFIX         = 'wpcmcp_oauth_refresh_';
	const REFRESH_USED_PREFIX    = 'wpcmcp_oauth_refresh_used_';
	const FAMILY_PREFIX          = 'wpcmcp_oauth_family_';
	const FAMILY_LOCK_PREFIX     = 'wpcmcp_oauth_family_lock_';
	const FAMILY_REPLAY_PREFIX   = 'wpcmcp_oauth_family_replay_';
	const RATE_PREFIX            = 'wpcmcp_oauth_rate_';
	const RATE_LOCK_PREFIX       = 'wpcmcp_oauth_rate_lock_';
	const CODE_TTL               = 60;
	const REFRESH_TTL            = 2592000;
	const CLIENT_CACHE_TTL       = 300;
	const MAX_METADATA_BYTES     = 5120;
	const MAX_FAMILY_TOKENS      = 1000;
	const CLEANUP_HOOK           = 'wpcmcp_oauth_server_cleanup';
	const AUTH_ROUTE             = '/wp-control-mcp/v1/oauth/authorize';

	/** DNS resolver. Tests may replace it to exercise the HTTP boundary. */
	public static $lookup = 'dns_get_record';

	/** cURL options for the client metadata request in flight. */
	private static $curl_options = null;

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'parse_request', array( __CLASS__, 'maybe_serve_request' ), 0, 1 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup_expired' ) );
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + 3600, 'hourly', self::CLEANUP_HOOK );
		}
		return true;
	}

	public static function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		$public = array( 'permission_callback' => '__return_true' );
		register_rest_route( 'wp-control-mcp/v1', '/oauth/token', array_merge( $public, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_token' ) ) ) );
		register_rest_route( 'wp-control-mcp/v1', '/oauth/revoke', array_merge( $public, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_revoke' ) ) ) );
		register_rest_route( 'wp-control-mcp/v1', '/oauth/register', array_merge( $public, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_register' ) ) ) );
	}

	/** RFC 8414 metadata. The issuer matches the resource metadata authorization server. */
	public static function metadata_document() {
		$document = array(
			'issuer'                                    => home_url( '/' ),
			'authorization_endpoint'                   => self::authorization_endpoint(),
			'token_endpoint'                           => self::token_endpoint(),
			'revocation_endpoint'                      => self::revocation_endpoint(),
			'response_types_supported'                 => array( 'code' ),
			'grant_types_supported'                    => array( 'authorization_code', 'refresh_token' ),
			'token_endpoint_auth_methods_supported'    => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'code_challenge_methods_supported'         => array( 'S256' ),
			'scopes_supported'                         => array( 'read', 'write', 'danger' ),
			'client_id_metadata_document_supported'    => true,
		);
		if ( self::dynamic_registration_enabled() ) {
			$document['registration_endpoint'] = self::registration_endpoint();
		}
		return $document;
	}

	public static function authorization_endpoint() {
		return function_exists( 'rest_url' ) ? rest_url( ltrim( self::AUTH_ROUTE, '/' ) ) : home_url( self::AUTH_ROUTE );
	}

	public static function token_endpoint() {
		return function_exists( 'rest_url' ) ? rest_url( 'wp-control-mcp/v1/oauth/token' ) : home_url( '/wp-json/wp-control-mcp/v1/oauth/token' );
	}

	public static function revocation_endpoint() {
		return function_exists( 'rest_url' ) ? rest_url( 'wp-control-mcp/v1/oauth/revoke' ) : home_url( '/wp-json/wp-control-mcp/v1/oauth/revoke' );
	}

	public static function registration_endpoint() {
		return function_exists( 'rest_url' ) ? rest_url( 'wp-control-mcp/v1/oauth/register' ) : home_url( '/wp-json/wp-control-mcp/v1/oauth/register' );
	}

	/** Authorization Server Metadata path per RFC 8414, including a home URL subdirectory. */
	public static function metadata_url() {
		$issuer = parse_url( home_url( '/' ) );
		if ( ! is_array( $issuer ) || empty( $issuer['scheme'] ) || empty( $issuer['host'] ) ) {
			return home_url( '/.well-known/oauth-authorization-server' );
		}
		$authority = strtolower( $issuer['scheme'] ) . '://' . $issuer['host'];
		if ( isset( $issuer['port'] ) ) {
			$authority .= ':' . (int) $issuer['port'];
		}
		$issuer_path = isset( $issuer['path'] ) ? rtrim( $issuer['path'], '/' ) : '';
		return $authority . '/.well-known/oauth-authorization-server' . $issuer_path;
	}

	/** Serve metadata and the browser consent page without rewrite-rule flushes. */
	public static function maybe_serve_request( $wp ) {
		$path = parse_url( self::server_value( 'REQUEST_URI' ), PHP_URL_PATH );
		$path = is_string( $path ) ? rtrim( $path, '/' ) : '';
		if ( $path === rtrim( (string) parse_url( self::metadata_url(), PHP_URL_PATH ), '/' ) ) {
			$method = strtoupper( self::server_value( 'REQUEST_METHOD' ) ?: 'GET' );
			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
				self::send_json( array( 'error' => 'method_not_allowed' ), 405, array( 'Allow' => 'GET, HEAD' ) );
			}
			self::send_json( self::metadata_document(), 200 );
		}
		$authorize_path = rtrim( (string) parse_url( self::authorization_endpoint(), PHP_URL_PATH ), '/' );
		if ( $path !== $authorize_path ) {
			return;
		}
		self::serve_authorize();
	}

	/** Validate the browser request before a client redirect can be used. */
	public static function validate_authorization_request( $input ) {
		$input = self::params( $input );
		if ( 'code' !== ( $input['response_type'] ?? '' ) ) {
			return self::error( 'wpcmcp_oauth_unsupported_response_type', __( 'This authorization server supports the authorization code response only.', 'wp-control-mcp' ), 400 );
		}
		$client_id = self::plain_string( $input['client_id'] ?? null, 255 );
		if ( null === $client_id ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
		}
		$client = self::resolve_client( $client_id );
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$redirect_uri = self::plain_string( $input['redirect_uri'] ?? null, 2048 );
		if ( null === $redirect_uri || ! self::client_allows_redirect( $client, $redirect_uri ) ) {
			return self::error( 'wpcmcp_oauth_invalid_redirect', __( 'The requested redirect address is not registered for this client.', 'wp-control-mcp' ), 400 );
		}
		$challenge = self::plain_string( $input['code_challenge'] ?? null, 128 );
		$method    = self::plain_string( $input['code_challenge_method'] ?? null, 16 );
		if ( null === $challenge || 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/', $challenge ) || 'S256' !== $method ) {
			return self::error( 'wpcmcp_oauth_pkce_required', __( 'Authorization requires PKCE with the S256 method.', 'wp-control-mcp' ), 400 );
		}
		$scopes = self::normalize_scopes( $input['scope'] ?? null );
		if ( is_wp_error( $scopes ) || ! self::scopes_allowed_by_client( $client, $scopes ) ) {
			return self::error( 'wpcmcp_oauth_invalid_scope', __( 'The requested scope is not available for this client.', 'wp-control-mcp' ), 400 );
		}
		$resources = self::normalize_resources( $input['resource'] ?? null );
		if ( is_wp_error( $resources ) ) {
			return $resources;
		}
		$state = null;
		if ( array_key_exists( 'state', $input ) ) {
			$state = self::opaque_string( $input['state'], 512 );
			if ( null === $state ) {
				return self::error( 'wpcmcp_oauth_invalid_request', __( 'The authorization request is invalid.', 'wp-control-mcp' ), 400 );
			}
		}
		return array(
			'client'                 => $client,
			'client_id'              => $client_id,
			'redirect_uri'           => $redirect_uri,
			'scopes'                 => $scopes,
			'resources'              => $resources,
			'state'                  => $state,
			'code_challenge'         => $challenge,
			'code_challenge_method'  => 'S256',
		);
	}

	/** Complete a consent POST. The nonce is bound to this client, redirect, scope and resource set. */
	public static function complete_consent( $input, $user_id = null ) {
		$input = self::params( $input );
		$valid = self::validate_authorization_request( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$nonce = self::plain_string( $input['_wpnonce'] ?? null, 128 );
		$action = self::consent_nonce_action( $valid );
		if ( null === $nonce || ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, $action ) ) {
			return self::error( 'wpcmcp_oauth_consent_nonce_invalid', __( 'This consent request has expired. Start the sign-in again.', 'wp-control-mcp' ), 403 );
		}
		$user_id = null === $user_id && function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : (int) $user_id;
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
		if ( $user_id < 1 || ! is_object( $user ) || ! isset( $user->ID ) || (int) $user->ID !== $user_id ) {
			return self::error( 'wpcmcp_oauth_login_required', __( 'Sign in to WordPress before approving this connection.', 'wp-control-mcp' ), 401 );
		}
		if ( 'approve' !== ( $input['decision'] ?? '' ) ) {
			return array( 'redirect' => self::append_query( $valid['redirect_uri'], array( 'error' => 'access_denied', 'state' => $valid['state'] ) ) );
		}
		return self::issue_authorization_code( $valid, $user_id );
	}

	/** RFC 6749 token endpoint. Only authorization_code and refresh_token are accepted. */
	public static function token( $request ) {
		$input = self::params( $request );
		$ip = self::client_ip();
		if ( self::failed_token_limit_reached( $ip ) ) {
			return self::error( 'slow_down', __( 'Too many unsuccessful token requests. Try again later.', 'wp-control-mcp' ), 429 );
		}
		$result = self::process_token_request( $input );
		if ( is_wp_error( $result ) ) {
			self::record_failed_token_request( $ip );
		}
		return $result;
	}

	public static function rest_token( $request ) {
		return self::rest_result( self::token( $request ) );
	}

	/** RFC 7009: unknown tokens are an idempotent success. */
	public static function revoke( $request ) {
		$input = self::params( $request );
		$token = self::plain_string( $input['token'] ?? null, 128 );
		if ( null === $token ) {
			return array();
		}
		$client_id = self::plain_string( $input['client_id'] ?? null, 255 );
		if ( array_key_exists( 'client_id', $input ) && null === $client_id ) {
			return array();
		}
		if ( 1 === preg_match( '/\A[a-f0-9]{64}\z/i', $token ) ) {
			$access = get_option( WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . hash( 'sha256', $token ), false );
			if ( is_array( $access ) && ( null === $client_id || $client_id === ( $access['client_id'] ?? '' ) ) ) {
				WPCMCP_OAuth_Resource::revoke_token( $token );
			}
		}
		$refresh_hash = hash( 'sha256', $token );
		$refresh = get_option( self::REFRESH_PREFIX . $refresh_hash, false );
		if ( is_array( $refresh ) && ( null === $client_id || $client_id === ( $refresh['client_id'] ?? '' ) ) && ! empty( $refresh['family_id'] ) ) {
			self::revoke_family( $refresh['family_id'] );
		}
		return array();
	}

	public static function rest_revoke( $request ) {
		return self::rest_result( self::revoke( $request ) );
	}

	/** Optional RFC 7591 endpoint. It is disabled until an administrator enables it. */
	public static function register_dynamic_client( $request ) {
		if ( ! self::dynamic_registration_enabled() ) {
			return self::error( 'wpcmcp_oauth_registration_disabled', __( 'Dynamic client registration is disabled.', 'wp-control-mcp' ), 404 );
		}
		$input = self::params( $request );
		$client = self::normalize_client_metadata( $input, '', true );
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		try {
			$client_id = 'wpcmcp-' . bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_oauth_random_failed', __( 'The OAuth client could not be registered.', 'wp-control-mcp' ), 500 );
		}
		$client['client_id'] = $client_id;
		$clients = self::registered_clients();
		$clients[ $client_id ] = $client;
		update_option( self::CLIENTS_OPTION, $clients, false );
		return array(
			'client_id'                   => $client_id,
			'client_id_issued_at'         => time(),
			'client_name'                 => $client['client_name'],
			'redirect_uris'               => $client['redirect_uris'],
			'grant_types'                 => $client['grant_types'],
			'response_types'              => array( 'code' ),
			'token_endpoint_auth_method'  => 'none',
			'scope'                       => implode( ' ', $client['scopes'] ),
		);
	}

	public static function rest_register( $request ) {
		return self::rest_result( self::register_dynamic_client( $request ) );
	}

	/** Resolve an admin-registered client or fetch its HTTPS Client ID Metadata Document. */
	public static function resolve_client( $client_id ) {
		if ( ! is_string( $client_id ) || '' === trim( $client_id ) || strlen( $client_id ) > 255 || preg_match( '/[\x00-\x1F\x7F]/', $client_id ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
		}
		$clients = self::registered_clients();
		if ( isset( $clients[ $client_id ] ) && is_array( $clients[ $client_id ] ) ) {
			$client = $clients[ $client_id ];
			if ( ! isset( $client['client_id'] ) || $client_id !== $client['client_id'] || ! self::valid_redirect_list( $client['redirect_uris'] ?? null ) ) {
				return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
			}
			$client['client_name'] = self::display_name( $client['client_name'] ?? '', $client_id, $client['redirect_uris'] );
			$client['scopes'] = self::stored_scopes( $client['scopes'] ?? array( 'read' ) );
			$client['grant_types'] = self::stored_grant_types( $client['grant_types'] ?? array( 'authorization_code', 'refresh_token' ) );
			return $client;
		}
		if ( 0 !== strpos( strtolower( $client_id ), 'https://' ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
		}
		$cache_key = self::CLIENT_CACHE_PREFIX . hash( 'sha256', $client_id );
		$cached = self::get_option( $cache_key, false );
		if ( is_array( $cached ) && isset( $cached['metadata'], $cached['expires_at'] ) && (int) $cached['expires_at'] > time() ) {
			return self::normalize_client_metadata( $cached['metadata'], $client_id );
		}
		$metadata = self::fetch_client_metadata( $client_id );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		$client = self::normalize_client_metadata( $metadata, $client_id );
		if ( ! is_wp_error( $client ) ) {
			$cache = array( 'metadata' => $metadata, 'expires_at' => time() + self::CLIENT_CACHE_TTL );
			if ( false === self::get_option( $cache_key, false ) ) { add_option( $cache_key, $cache, '', false ); }
			else { update_option( $cache_key, $cache, false ); }
		}
		return $client;
	}

	/** Page callback for administrator-managed clients and connection grants. */
	public static function register_admin_page() {
		if ( function_exists( 'add_options_page' ) ) {
			add_options_page( __( 'OAuth Clients and Connections', 'wp-control-mcp' ), __( 'OAuth Clients', 'wp-control-mcp' ), 'manage_options', 'wpcmcp-oauth', array( __CLASS__, 'render_admin_page' ) );
		}
	}

	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage OAuth clients.', 'wp-control-mcp' ), '', array( 'response' => 403 ) );
		}
		$message = '';
		if ( 'POST' === strtoupper( self::server_value( 'REQUEST_METHOD' ) ) && isset( $_POST['wpcmcp_oauth_action'] ) ) {
			$action = self::plain_string( self::posted_value( 'wpcmcp_oauth_action' ), 40 );
			$nonce  = self::plain_string( self::posted_value( '_wpnonce' ), 128 );
			if ( null === $nonce || ! wp_verify_nonce( $nonce, 'wpcmcp_oauth_admin' ) ) {
				$message = __( 'The management request expired. Reload this page and try again.', 'wp-control-mcp' );
			} elseif ( 'save_client' === $action ) {
				$result = self::save_admin_client( self::posted_value( 'client_id' ), self::posted_value( 'client_name' ), self::posted_value( 'redirect_uris' ), self::posted_value( 'scopes' ) );
				$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'Client registration saved.', 'wp-control-mcp' );
			} elseif ( 'toggle_dynamic' === $action ) {
				update_option( self::DYNAMIC_OPTION, '1' === self::posted_value( 'enabled' ) ? '1' : '0', false );
				$message = __( 'Dynamic registration setting saved.', 'wp-control-mcp' );
			} elseif ( 'revoke_family' === $action ) {
				self::revoke_family( self::posted_value( 'family_id' ) );
				$message = __( 'The connection was revoked.', 'wp-control-mcp' );
			}
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'OAuth clients and connections', 'wp-control-mcp' ) . '</h1>';
		if ( '' !== $message ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
		}
		echo '<h2>' . esc_html__( 'Register a client', 'wp-control-mcp' ) . '</h2>';
		echo '<form method="post">';
		echo '<input type="hidden" name="wpcmcp_oauth_action" value="save_client" />';
		wp_nonce_field( 'wpcmcp_oauth_admin' );
		echo '<p><label>' . esc_html__( 'Client ID', 'wp-control-mcp' ) . '<br /><input class="regular-text" name="client_id" required maxlength="255" /></label></p>';
		echo '<p><label>' . esc_html__( 'Client name', 'wp-control-mcp' ) . '<br /><input class="regular-text" name="client_name" required maxlength="120" /></label></p>';
		echo '<p><label>' . esc_html__( 'Redirect URIs (one per line)', 'wp-control-mcp' ) . '<br /><textarea class="large-text" name="redirect_uris" rows="5" required></textarea></label></p>';
		echo '<p>' . esc_html__( 'Allowed scopes', 'wp-control-mcp' ) . ': ';
		foreach ( array( 'read', 'write', 'danger' ) as $scope ) {
			echo '<label><input type="checkbox" name="scopes[]" value="' . esc_attr( $scope ) . '"' . ( 'danger' === $scope ? '' : ' checked="checked"' ) . ' /> ' . esc_html( $scope ) . '</label> ';
		}
		echo '</p><p><button class="button button-primary">' . esc_html__( 'Save client', 'wp-control-mcp' ) . '</button></p></form>';

		echo '<h2>' . esc_html__( 'Registered clients', 'wp-control-mcp' ) . '</h2><ul>';
		foreach ( self::registered_clients() as $client ) {
			if ( ! is_array( $client ) ) { continue; }
			echo '<li><strong>' . esc_html( self::display_name( $client['client_name'] ?? '', $client['client_id'] ?? '', $client['redirect_uris'] ?? array() ) ) . '</strong> — <code>' . esc_html( $client['client_id'] ?? '' ) . '</code></li>';
		}
		echo '</ul>';

		echo '<h2>' . esc_html__( 'Dynamic registration', 'wp-control-mcp' ) . '</h2><form method="post">';
		echo '<input type="hidden" name="wpcmcp_oauth_action" value="toggle_dynamic" />';
		wp_nonce_field( 'wpcmcp_oauth_admin' );
		echo '<label><input type="checkbox" name="enabled" value="1"' . ( self::dynamic_registration_enabled() ? ' checked="checked"' : '' ) . ' /> ' . esc_html__( 'Enable the optional RFC 7591 registration endpoint', 'wp-control-mcp' ) . '</label> <button class="button">' . esc_html__( 'Save setting', 'wp-control-mcp' ) . '</button></form>';

		echo '<h2>' . esc_html__( 'Connections', 'wp-control-mcp' ) . '</h2>';
		$ids = get_option( self::FAMILIES_OPTION, array() );
		$ids = is_array( $ids ) ? array_values( array_unique( $ids ) ) : array();
		$has_connection = false;
		foreach ( $ids as $family_id ) {
			$family = self::get_family( $family_id );
			if ( ! is_array( $family ) || empty( $family['active'] ) ) { continue; }
			$has_connection = true;
			echo '<section><p><strong>' . esc_html( $family['client_name'] ?? $family['client_id'] ) . '</strong> — ' . esc_html( implode( ' ', $family['scopes'] ?? array() ) ) . '</p>';
			echo '<p>' . esc_html__( 'WordPress user ID:', 'wp-control-mcp' ) . ' ' . esc_html( (string) ( $family['user_id'] ?? '' ) ) . '</p>';
			echo '<form method="post"><input type="hidden" name="wpcmcp_oauth_action" value="revoke_family" /><input type="hidden" name="family_id" value="' . esc_attr( $family_id ) . '" />';
			wp_nonce_field( 'wpcmcp_oauth_admin' );
			echo '<button class="button">' . esc_html__( 'Revoke connection', 'wp-control-mcp' ) . '</button></form></section>';
		}
		if ( ! $has_connection ) {
			echo '<p>' . esc_html__( 'There are no active OAuth connections.', 'wp-control-mcp' ) . '</p>';
		}
		echo '</div>';
	}

	/** Store one administrator-registered public client after strict URI and scope validation. */
	public static function save_admin_client( $client_id, $client_name, $redirect_uris, $scopes ) {
		$client_id = self::plain_string( $client_id, 255 );
		$client_name = self::trimmed_text( $client_name, 120 );
		if ( null === $client_id || null === $client_name || '' === $client_name ) {
			return self::error( 'wpcmcp_oauth_client_invalid', __( 'The client information is invalid.', 'wp-control-mcp' ), 400 );
		}
		if ( is_string( $redirect_uris ) ) {
			$redirect_uris = preg_split( '/\r\n|\r|\n/', $redirect_uris );
		}
		if ( ! is_array( $redirect_uris ) ) {
			return self::error( 'wpcmcp_oauth_redirect_invalid', __( 'At least one valid redirect URI is required.', 'wp-control-mcp' ), 400 );
		}
		$redirect_uris = array_values( array_unique( array_map( 'trim', $redirect_uris ) ) );
		if ( ! self::valid_redirect_list( $redirect_uris ) ) {
			return self::error( 'wpcmcp_oauth_redirect_invalid', __( 'At least one valid redirect URI is required.', 'wp-control-mcp' ), 400 );
		}
		$normalized_scopes = self::normalize_scopes( $scopes );
		if ( is_wp_error( $normalized_scopes ) ) {
			return $normalized_scopes;
		}
		$clients = self::registered_clients();
		$clients[ $client_id ] = array(
			'client_id'     => $client_id,
			'client_name'   => $client_name,
			'redirect_uris' => $redirect_uris,
			'scopes'        => $normalized_scopes,
			'grant_types'   => array( 'authorization_code', 'refresh_token' ),
			'source'        => 'administrator',
		);
		update_option( self::CLIENTS_OPTION, $clients, false );
		return true;
	}

	/** Delete expired authorization-server records and ask O01 to remove expired bearer-token options. */
	public static function cleanup_expired() {
		$now = time();
		self::delete_expired_options( self::CODE_PREFIX, $now );
		self::delete_expired_options( self::CODE_USED_PREFIX, $now );
		self::delete_expired_options( self::REFRESH_PREFIX, $now );
		self::delete_expired_options( self::REFRESH_USED_PREFIX, $now );
		self::delete_expired_options( self::FAMILY_PREFIX, $now );
		self::delete_expired_options( self::FAMILY_REPLAY_PREFIX, $now );
		self::delete_expired_options( self::RATE_PREFIX, $now );
		self::delete_expired_options( self::CLIENT_CACHE_PREFIX, $now );
		self::cleanup_family_index( $now );
		if ( class_exists( 'WPCMCP_OAuth_Resource' ) && is_callable( array( 'WPCMCP_OAuth_Resource', 'cleanup_expired_tokens' ) ) ) {
			WPCMCP_OAuth_Resource::cleanup_expired_tokens();
		}
	}

	/** The metadata document discovery URL is rejected before HTTP when it is private or cannot be pinned. */
	public static function fetch_client_metadata( $client_id ) {
		if ( ! self::valid_client_id_url( $client_id ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client metadata address is invalid.', 'wp-control-mcp' ), 400 );
		}
		$address = '';
		if ( 'safe' !== self::safe_metadata_address( $client_id, $address ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client metadata address could not be fetched safely.', 'wp-control-mcp' ), 400 );
		}
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return self::error( 'wpcmcp_oauth_client_unavailable', __( 'Client metadata is temporarily unavailable.', 'wp-control-mcp' ), 503 );
		}
		self::set_curl_pin( $client_id, $address );
		if ( function_exists( 'add_action' ) ) {
			add_action( 'http_api_curl', array( __CLASS__, 'pin_connection' ), PHP_INT_MAX, 1 );
		}
		try {
			$response = wp_remote_get(
				$client_id,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_METADATA_BYTES,
					'reject_unsafe_urls'  => true,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
		} catch ( Throwable $e ) {
			$response = new WP_Error( 'http_request_failed', 'request failed' );
		} finally {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'http_api_curl', array( __CLASS__, 'pin_connection' ), PHP_INT_MAX );
			}
			self::$curl_options = null;
		}
		if ( is_wp_error( $response ) ) {
			return self::error( 'wpcmcp_oauth_client_unavailable', __( 'Client metadata is temporarily unavailable.', 'wp-control-mcp' ), 503 );
		}
		$status = is_callable( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : (int) ( $response['response']['code'] ?? 0 );
		$body   = is_callable( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : (string) ( $response['body'] ?? '' );
		$type   = self::response_content_type( $response );
		if ( 200 !== $status || '' === $body || strlen( $body ) > self::MAX_METADATA_BYTES || ! self::json_content_type( $type ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client metadata document is invalid.', 'wp-control-mcp' ), 400 );
		}
		$metadata = json_decode( $body, true, 32 );
		if ( ! is_array( $metadata ) || json_last_error() !== JSON_ERROR_NONE || ( $metadata['client_id'] ?? null ) !== $client_id ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client metadata document is invalid.', 'wp-control-mcp' ), 400 );
		}
		return $metadata;
	}

	/** Public callback sets the cURL peer to the address validated before the HTTP request. */
	public static function pin_connection( $handle ) {
		if ( null !== self::$curl_options && function_exists( 'curl_setopt_array' ) ) {
			curl_setopt_array( $handle, self::$curl_options );
		}
	}

	private static function issue_authorization_code( $valid, $user_id ) {
		try {
			$code = bin2hex( random_bytes( 32 ) );
			$family_id = bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_oauth_random_failed', __( 'A secure authorization code could not be created.', 'wp-control-mcp' ), 500 );
		}
		$family = array(
			'family_id'      => $family_id,
			'active'         => true,
			'user_id'        => (int) $user_id,
			'client_id'      => $valid['client_id'],
			'client_name'    => $valid['client']['client_name'],
			'scopes'         => $valid['scopes'],
			'grant_types'    => $valid['client']['grant_types'],
			'resources'      => $valid['resources'],
			'created_at'     => time(),
			'expires_at'     => time() + self::CODE_TTL,
			'access_hashes'  => array(),
			'refresh_hashes' => array(),
		);
		if ( ! add_option( self::family_option_name( $family_id ), $family, '', false ) ) {
			return self::error( 'wpcmcp_oauth_store_failed', __( 'The OAuth connection could not be stored.', 'wp-control-mcp' ), 500 );
		}
		self::add_family_index( $family_id );
		$record = array(
			'client_id'      => $valid['client_id'],
			'client_name'    => $valid['client']['client_name'],
			'redirect_uri'   => $valid['redirect_uri'],
			'user_id'        => (int) $user_id,
			'scopes'         => $valid['scopes'],
			'grant_types'    => $valid['client']['grant_types'],
			'resources'      => $valid['resources'],
			'code_challenge' => $valid['code_challenge'],
			'family_id'      => $family_id,
			'expires_at'     => time() + self::CODE_TTL,
		);
		if ( ! add_option( self::code_option_name( $code ), $record, '', false ) ) {
			self::revoke_family( $family_id );
			return self::error( 'wpcmcp_oauth_store_failed', __( 'The authorization code could not be stored.', 'wp-control-mcp' ), 500 );
		}
		$params = array( 'code' => $code );
		if ( null !== $valid['state'] ) {
			$params['state'] = $valid['state'];
		}
		return array( 'redirect' => self::append_query( $valid['redirect_uri'], $params ) );
	}

	private static function process_token_request( $input ) {
		$grant_type = self::plain_string( $input['grant_type'] ?? null, 40 );
		if ( 'authorization_code' === $grant_type ) {
			return self::exchange_code( $input );
		}
		if ( 'refresh_token' === $grant_type ) {
			return self::exchange_refresh_token( $input );
		}
		return self::error( 'unsupported_grant_type', __( 'This grant type is not supported.', 'wp-control-mcp' ), 400 );
	}

	private static function exchange_code( $input ) {
		$code = self::plain_string( $input['code'] ?? null, 128 );
		$client_id = self::plain_string( $input['client_id'] ?? null, 255 );
		$verifier = self::plain_string( $input['code_verifier'] ?? null, 128 );
		if ( null === $code || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $code ) || null === $client_id || null === $verifier || 1 !== preg_match( '/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier ) ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$record = get_option( self::code_option_name( $code ), false );
		if ( ! self::valid_code_record( $record ) || $record['client_id'] !== $client_id ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$used_key = self::CODE_USED_PREFIX . hash( 'sha256', $code );
		if ( self::get_option( $used_key, false ) ) {
			self::revoke_family( $record['family_id'] );
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		if ( $record['expires_at'] <= time() ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$requested_redirect = self::plain_string( $input['redirect_uri'] ?? null, 2048 );
		if ( null === $requested_redirect || $requested_redirect !== $record['redirect_uri'] ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$resources = self::normalize_resources( $input['resource'] ?? null );
		if ( is_wp_error( $resources ) || $resources !== $record['resources'] ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$expected = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		if ( ! hash_equals( $record['code_challenge'], $expected ) ) {
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$family_id = $record['family_id'];
		if ( ! self::acquire_family_lock( $family_id ) ) {
			self::mark_family_replay( $family_id );
			return self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		try {
			if ( self::get_option( $used_key, false ) ) {
				self::revoke_family_locked( $family_id );
				$result = self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
			} elseif ( ! add_option( $used_key, array( 'expires_at' => $record['expires_at'], 'family_id' => $family_id ), '', false ) ) {
				self::revoke_family_locked( $family_id );
				$result = self::error( 'invalid_grant', __( 'The authorization grant is invalid or expired.', 'wp-control-mcp' ), 400 );
			} else {
				$result = self::issue_family_tokens( $family_id, $record['user_id'], $record['client_id'], $record['client_name'], $record['scopes'], $record['resources'], in_array( 'refresh_token', $record['grant_types'], true ) );
				if ( is_wp_error( $result ) ) {
					self::revoke_family_locked( $family_id );
				} else {
					$family = self::get_family( $family_id );
					if ( is_array( $family ) && isset( $family['expires_at'] ) ) {
						$record['expires_at'] = $family['expires_at'];
						$record['used'] = true;
						update_option( self::code_option_name( $code ), $record, false );
						update_option( $used_key, array( 'expires_at' => $family['expires_at'], 'family_id' => $family_id ), false );
					}
				}
			}
		} finally {
			self::release_family_lock( $family_id );
		}
		return self::finish_family_operation( $family_id, $result );
	}

	private static function exchange_refresh_token( $input ) {
		$refresh_token = self::plain_string( $input['refresh_token'] ?? null, 128 );
		$client_id = self::plain_string( $input['client_id'] ?? null, 255 );
		if ( null === $refresh_token || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $refresh_token ) || null === $client_id ) {
			return self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$refresh_hash = hash( 'sha256', $refresh_token );
		$record = get_option( self::REFRESH_PREFIX . $refresh_hash, false );
		if ( ! is_array( $record ) || empty( $record['family_id'] ) || ( $record['client_id'] ?? '' ) !== $client_id || (int) ( $record['expires_at'] ?? 0 ) <= time() ) {
			return self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		$family_id = $record['family_id'];
		if ( ! self::acquire_family_lock( $family_id ) ) {
			self::mark_family_replay( $family_id );
			return self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
		}
		try {
			$family = self::get_family( $family_id );
			$used_key = self::REFRESH_USED_PREFIX . $refresh_hash;
			if ( ! is_array( $family ) || empty( $family['active'] ) || $family['expires_at'] <= time() || self::get_option( $used_key, false ) ) {
				self::revoke_family_locked( $family_id );
				$result = self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
			} else {
				$resources = self::normalize_resources( $input['resource'] ?? null );
				$scopes = self::normalize_refresh_scopes( $input['scope'] ?? null, $family['scopes'] );
				if ( is_wp_error( $resources ) || $resources !== $family['resources'] || is_wp_error( $scopes ) ) {
					$result = self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
				} elseif ( ! add_option( $used_key, array( 'expires_at' => $record['expires_at'] ), '', false ) ) {
					self::revoke_family_locked( $family_id );
					$result = self::error( 'invalid_grant', __( 'The refresh grant is invalid or expired.', 'wp-control-mcp' ), 400 );
				} else {
				$result = self::issue_family_tokens( $family_id, $family['user_id'], $family['client_id'], $family['client_name'], $scopes, $resources );
				$record['used'] = true;
				update_option( self::REFRESH_PREFIX . $refresh_hash, $record, false );
				if ( is_wp_error( $result ) ) {
					self::revoke_family_locked( $family_id );
				}
			}
		}
		} finally {
			self::release_family_lock( $family_id );
		}
		return self::finish_family_operation( $family_id, $result );
	}

	private static function issue_family_tokens( $family_id, $user_id, $client_id, $client_name, $scopes, $resources, $issue_refresh = true ) {
		$family = self::get_family( $family_id );
		if ( ! is_array( $family ) || empty( $family['active'] ) ) {
			return self::error( 'invalid_grant', __( 'The OAuth connection is no longer active.', 'wp-control-mcp' ), 400 );
		}
		$resource = 1 === count( $resources ) ? $resources[0] : $resources;
		$access = WPCMCP_OAuth_Resource::issue_token( (int) $user_id, $client_id, $scopes, $resource );
		if ( is_wp_error( $access ) || ! is_array( $access ) || empty( $access['access_token'] ) ) {
			return self::error( 'wpcmcp_oauth_token_issue_failed', __( 'An access token could not be issued.', 'wp-control-mcp' ), 500 );
		}
		$refresh_token = null;
		if ( $issue_refresh ) {
			try {
				$refresh_token = bin2hex( random_bytes( 32 ) );
			} catch ( Throwable $e ) {
				WPCMCP_OAuth_Resource::revoke_token( $access['access_token'] );
				return self::error( 'wpcmcp_oauth_random_failed', __( 'A secure refresh token could not be created.', 'wp-control-mcp' ), 500 );
			}
		}
		$access_hash = hash( 'sha256', $access['access_token'] );
		$refresh_hash = $issue_refresh ? hash( 'sha256', $refresh_token ) : '';
		$now = time();
		$family_expiry = $issue_refresh ? $now + self::REFRESH_TTL : $now + (int) ( $access['expires_in'] ?? WPCMCP_OAuth_Resource::TOKEN_TTL );
		if ( $issue_refresh ) {
			$refresh_record = array( 'family_id' => $family_id, 'client_id' => $client_id, 'expires_at' => $family_expiry, 'used' => false );
			if ( ! add_option( self::REFRESH_PREFIX . $refresh_hash, $refresh_record, '', false ) ) {
				WPCMCP_OAuth_Resource::revoke_token( $access['access_token'] );
				return self::error( 'wpcmcp_oauth_store_failed', __( 'The refresh token could not be stored.', 'wp-control-mcp' ), 500 );
			}
		}
		$access_hashes = isset( $family['access_hashes'] ) && is_array( $family['access_hashes'] ) ? $family['access_hashes'] : array();
		foreach ( $access_hashes as $hash => $expires_at ) {
			if ( (int) $expires_at <= $now ) { unset( $access_hashes[ $hash ] ); }
		}
		$refresh_hashes = isset( $family['refresh_hashes'] ) && is_array( $family['refresh_hashes'] ) ? $family['refresh_hashes'] : array();
		if ( count( $access_hashes ) >= self::MAX_FAMILY_TOKENS || ( $issue_refresh && count( $refresh_hashes ) >= self::MAX_FAMILY_TOKENS ) ) {
			if ( $issue_refresh ) { delete_option( self::REFRESH_PREFIX . $refresh_hash ); }
			WPCMCP_OAuth_Resource::revoke_token( $access['access_token'] );
			return self::error( 'wpcmcp_oauth_family_limit', __( 'This OAuth connection has too many token rotations and must be authorized again.', 'wp-control-mcp' ), 400 );
		}
		$access_hashes[ $access_hash ] = $now + (int) ( $access['expires_in'] ?? WPCMCP_OAuth_Resource::TOKEN_TTL );
		if ( $issue_refresh ) {
			$refresh_hashes[] = $refresh_hash;
			foreach ( $refresh_hashes as $previous_hash ) {
				$previous_key = self::REFRESH_PREFIX . $previous_hash;
				$previous_record = get_option( $previous_key, false );
				if ( is_array( $previous_record ) ) {
					$previous_record['expires_at'] = $family_expiry;
					update_option( $previous_key, $previous_record, false );
				}
			}
		}
		$family['access_hashes'] = $access_hashes;
		$family['refresh_hashes'] = $refresh_hashes;
		$family['expires_at'] = $family_expiry;
		$family['scopes'] = $scopes;
		$family['resources'] = $resources;
		$family['client_name'] = $client_name;
		update_option( self::family_option_name( $family_id ), $family, false );
		$response = array(
			'access_token'  => $access['access_token'],
			'token_type'    => 'Bearer',
			'expires_in'    => (int) $access['expires_in'],
			'scope'         => implode( ' ', $scopes ),
			'resource'      => $resource,
		);
		if ( $issue_refresh ) { $response['refresh_token'] = $refresh_token; }
		return $response;
	}

	private static function finish_family_operation( $family_id, $result ) {
		if ( self::get_option( self::FAMILY_REPLAY_PREFIX . $family_id, false ) ) {
			self::revoke_family( $family_id );
			return self::error( 'invalid_grant', __( 'The authorization grant has been revoked.', 'wp-control-mcp' ), 400 );
		}
		$family = self::get_family( $family_id );
		if ( ! is_array( $family ) || empty( $family['active'] ) ) {
			return self::error( 'invalid_grant', __( 'The authorization grant has been revoked.', 'wp-control-mcp' ), 400 );
		}
		return $result;
	}

	/** Revoke every unexpired access token and refresh token in one family. */
	public static function revoke_family( $family_id ) {
		if ( ! self::valid_family_id( $family_id ) ) {
			return false;
		}
		if ( ! self::acquire_family_lock( $family_id ) ) {
			self::mark_family_replay( $family_id );
			return false;
		}
		try {
			self::revoke_family_locked( $family_id );
		} finally {
			self::release_family_lock( $family_id );
		}
		delete_option( self::FAMILY_REPLAY_PREFIX . $family_id );
		return true;
	}

	private static function revoke_family_locked( $family_id ) {
		$family = self::get_family( $family_id );
		if ( ! is_array( $family ) ) {
			return false;
		}
		foreach ( isset( $family['access_hashes'] ) && is_array( $family['access_hashes'] ) ? $family['access_hashes'] : array() as $hash => $expires_at ) {
			if ( 1 === preg_match( '/\A[a-f0-9]{64}\z/', (string) $hash ) ) {
				delete_option( WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . $hash );
			}
		}
		foreach ( isset( $family['refresh_hashes'] ) && is_array( $family['refresh_hashes'] ) ? $family['refresh_hashes'] : array() as $hash ) {
			if ( 1 === preg_match( '/\A[a-f0-9]{64}\z/', (string) $hash ) ) {
				$key = self::REFRESH_PREFIX . $hash;
				$record = get_option( $key, false );
				if ( is_array( $record ) ) {
					$record['used'] = true;
					update_option( $key, $record, false );
				}
			}
		}
		$family['active'] = false;
		$family['revoked_at'] = time();
		$family['access_hashes'] = array();
		update_option( self::family_option_name( $family_id ), $family, false );
		delete_option( self::FAMILY_REPLAY_PREFIX . $family_id );
		return true;
	}

	private static function acquire_family_lock( $family_id ) {
		$key = self::FAMILY_LOCK_PREFIX . $family_id;
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		$created = (int) get_option( $key, 0 );
		if ( $created > 0 && time() - $created > 60 ) {
			delete_option( $key );
			return (bool) add_option( $key, time(), '', false );
		}
		return false;
	}

	private static function release_family_lock( $family_id ) {
		delete_option( self::FAMILY_LOCK_PREFIX . $family_id );
	}

	private static function mark_family_replay( $family_id ) {
		if ( self::valid_family_id( $family_id ) ) {
			add_option( self::FAMILY_REPLAY_PREFIX . $family_id, array( 'expires_at' => time() + 60 ), '', false );
		}
	}

	private static function get_family( $family_id ) {
		return self::valid_family_id( $family_id ) ? get_option( self::family_option_name( $family_id ), false ) : false;
	}

	private static function add_family_index( $family_id ) {
		$ids = get_option( self::FAMILIES_OPTION, array() );
		$ids = is_array( $ids ) ? array_values( array_filter( $ids, array( __CLASS__, 'valid_family_id' ) ) ) : array();
		if ( ! in_array( $family_id, $ids, true ) ) {
			$ids[] = $family_id;
		}
		update_option( self::FAMILIES_OPTION, $ids, false );
	}

	private static function valid_code_record( $record ) {
		return is_array( $record ) && isset( $record['client_id'], $record['redirect_uri'], $record['user_id'], $record['scopes'], $record['grant_types'], $record['resources'], $record['code_challenge'], $record['family_id'], $record['expires_at'] )
			&& is_string( $record['client_id'] ) && is_string( $record['redirect_uri'] ) && is_int( $record['user_id'] ) && $record['user_id'] > 0
			&& is_array( $record['scopes'] ) && is_array( $record['grant_types'] ) && is_array( $record['resources'] ) && is_string( $record['code_challenge'] )
			&& self::valid_family_id( $record['family_id'] ) && is_int( $record['expires_at'] );
	}

	private static function valid_family_id( $family_id ) {
		return is_string( $family_id ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/', $family_id );
	}

	private static function code_option_name( $code ) {
		return self::CODE_PREFIX . hash( 'sha256', $code );
	}

	private static function family_option_name( $family_id ) {
		return self::FAMILY_PREFIX . $family_id;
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

	private static function stored_scopes( $scopes ) {
		$normalized = self::normalize_scopes( $scopes );
		return is_wp_error( $normalized ) ? array( 'read' ) : $normalized;
	}

	private static function stored_grant_types( $grant_types ) {
		if ( ! is_array( $grant_types ) || ! in_array( 'authorization_code', $grant_types, true ) ) {
			return array( 'authorization_code', 'refresh_token' );
		}
		return array_values( array_unique( array_intersect( $grant_types, array( 'authorization_code', 'refresh_token' ) ) ) );
	}

	private static function normalize_refresh_scopes( $requested, $granted ) {
		if ( null === $requested || '' === $requested ) {
			return $granted;
		}
		$scopes = self::normalize_scopes( $requested );
		if ( is_wp_error( $scopes ) ) {
			return $scopes;
		}
		foreach ( $scopes as $scope ) {
			if ( ! in_array( $scope, $granted, true ) ) {
				return self::error( 'wpcmcp_oauth_scope_invalid', __( 'The requested OAuth scope is invalid.', 'wp-control-mcp' ), 400 );
			}
		}
		return $scopes;
	}

	private static function scopes_allowed_by_client( $client, $scopes ) {
		$allowed = isset( $client['scopes'] ) && is_array( $client['scopes'] ) ? $client['scopes'] : array( 'read' );
		foreach ( $scopes as $scope ) {
			if ( ! in_array( $scope, $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function normalize_resources( $resource ) {
		if ( is_string( $resource ) ) {
			$resource = array( $resource );
		}
		if ( ! is_array( $resource ) || ! $resource || count( $resource ) > 2 ) {
			return self::error( 'wpcmcp_oauth_resource_invalid', __( 'A valid protected resource is required.', 'wp-control-mcp' ), 400 );
		}
		$allowed = array( WPCMCP_OAuth_Resource::endpoint_url( 'mcp' ), WPCMCP_OAuth_Resource::endpoint_url( 'meta' ) );
		$selected = array();
		foreach ( $resource as $url ) {
			if ( ! is_string( $url ) || ! in_array( $url, $allowed, true ) || in_array( $url, $selected, true ) ) {
				return self::error( 'wpcmcp_oauth_resource_invalid', __( 'A valid protected resource is required.', 'wp-control-mcp' ), 400 );
			}
			$selected[] = $url;
		}
		$ordered = array();
		foreach ( $allowed as $url ) {
			if ( in_array( $url, $selected, true ) ) { $ordered[] = $url; }
		}
		return $ordered;
	}

	private static function normalize_client_metadata( $metadata, $expected_client_id, $require_explicit_none = false ) {
		if ( ! is_array( $metadata ) || ( '' !== $expected_client_id && ( $metadata['client_id'] ?? null ) !== $expected_client_id ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
		}
		$name = self::trimmed_text( $metadata['client_name'] ?? null, 120 );
		$redirects = $metadata['redirect_uris'] ?? null;
		if ( null === $name || '' === $name || ! self::valid_redirect_list( $redirects ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The OAuth client could not be validated.', 'wp-control-mcp' ), 400 );
		}
		if ( array_key_exists( 'client_secret', $metadata ) || array_key_exists( 'client_secret_expires_at', $metadata ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'Public clients cannot use a shared client secret.', 'wp-control-mcp' ), 400 );
		}
		$auth_method = $metadata['token_endpoint_auth_method'] ?? ( $require_explicit_none ? '' : 'none' );
		if ( 'none' !== $auth_method ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'This authorization server supports public clients only.', 'wp-control-mcp' ), 400 );
		}
		if ( isset( $metadata['token_endpoint_auth_methods_supported'] ) ) {
			if ( ! is_array( $metadata['token_endpoint_auth_methods_supported'] ) || array( 'none' ) !== array_values( $metadata['token_endpoint_auth_methods_supported'] ) ) {
				return self::error( 'wpcmcp_oauth_invalid_client', __( 'This authorization server supports public clients only.', 'wp-control-mcp' ), 400 );
			}
		}
		$response_types = $metadata['response_types'] ?? array( 'code' );
		if ( ! is_array( $response_types ) || ! in_array( 'code', $response_types, true ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client does not support the authorization code response.', 'wp-control-mcp' ), 400 );
		}
		$grant_types = $metadata['grant_types'] ?? array( 'authorization_code', 'refresh_token' );
		if ( ! is_array( $grant_types ) || ! in_array( 'authorization_code', $grant_types, true ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client does not support the authorization code grant.', 'wp-control-mcp' ), 400 );
		}
		$normalized_grants = array();
		foreach ( $grant_types as $grant_type ) {
			if ( ! is_string( $grant_type ) || ! in_array( $grant_type, array( 'authorization_code', 'refresh_token' ), true ) ) {
				return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client requests an unsupported grant type.', 'wp-control-mcp' ), 400 );
			}
			if ( ! in_array( $grant_type, $normalized_grants, true ) ) { $normalized_grants[] = $grant_type; }
		}
		$scope_value = $metadata['scope'] ?? null;
		$scopes = self::normalize_scopes( $scope_value );
		if ( is_wp_error( $scopes ) ) {
			return self::error( 'wpcmcp_oauth_invalid_client', __( 'The client scope metadata is invalid.', 'wp-control-mcp' ), 400 );
		}
		$client_id = '' !== $expected_client_id ? $expected_client_id : ( self::plain_string( $metadata['client_id'] ?? null, 255 ) ?: '' );
		return array(
			'client_id'     => $client_id,
			'client_name'   => $name,
			'redirect_uris' => array_values( $redirects ),
			'scopes'        => $scopes,
			'grant_types'   => $normalized_grants,
			'source'        => '' !== $expected_client_id ? 'metadata-document' : 'dynamic',
		);
	}

	private static function valid_redirect_list( $redirects ) {
		if ( ! is_array( $redirects ) || ! $redirects || count( $redirects ) > 50 ) {
			return false;
		}
		$seen = array();
		foreach ( $redirects as $redirect ) {
			if ( ! is_string( $redirect ) || ! self::valid_redirect_uri( $redirect ) || in_array( $redirect, $seen, true ) ) {
				return false;
			}
			$seen[] = $redirect;
		}
		return true;
	}

	private static function valid_redirect_uri( $uri ) {
		if ( ! is_string( $uri ) || preg_match( '/[\x00-\x20\x7F]/', $uri ) ) {
			return false;
		}
		$parts = parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( 'https' === $scheme ) {
			if ( isset( $parts['port'] ) && ( (int) $parts['port'] < 1 || (int) $parts['port'] > 65535 ) ) { return false; }
			return ! ( 'localhost' === $host || filter_var( $host, FILTER_VALIDATE_IP ) && ! self::is_public_ip( $host ) );
		}
		return 'http' === $scheme && self::is_loopback_host( $host ) && ( ! isset( $parts['port'] ) || ( (int) $parts['port'] > 0 && (int) $parts['port'] <= 65535 ) );
	}

	private static function client_allows_redirect( $client, $redirect_uri ) {
		foreach ( $client['redirect_uris'] as $registered ) {
			if ( $registered === $redirect_uri || self::loopback_redirects_differ_only_by_port( $registered, $redirect_uri ) ) {
				return true;
			}
		}
		return false;
	}

	private static function loopback_redirects_differ_only_by_port( $registered, $requested ) {
		$a = parse_url( $registered );
		$b = parse_url( $requested );
		if ( ! is_array( $a ) || ! is_array( $b ) || isset( $a['user'] ) || isset( $a['pass'] ) || isset( $a['fragment'] ) || isset( $b['user'] ) || isset( $b['pass'] ) || isset( $b['fragment'] ) ) {
			return false;
		}
		$host_a = strtolower( trim( $a['host'] ?? '', '[]' ) );
		$host_b = strtolower( trim( $b['host'] ?? '', '[]' ) );
		return 'http' === ( $a['scheme'] ?? '' ) && 'http' === ( $b['scheme'] ?? '' )
			&& self::is_loopback_host( $host_a ) && $host_a === $host_b
			&& ( $a['path'] ?? '' ) === ( $b['path'] ?? '' )
			&& ( $a['query'] ?? '' ) === ( $b['query'] ?? '' )
			&& ( ! isset( $b['port'] ) || ( (int) $b['port'] > 0 && (int) $b['port'] <= 65535 ) );
	}

	private static function is_loopback_host( $host ) {
		return in_array( strtolower( trim( (string) $host, '[]' ) ), array( '127.0.0.1', '::1' ), true );
	}

	private static function valid_client_id_url( $url ) {
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || empty( $parts['path'] ) || '/' === $parts['path'] || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		foreach ( explode( '/', rawurldecode( $parts['path'] ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) { return false; }
		}
		return true;
	}

	private static function display_name( $name, $client_id, $redirects ) {
		$name = self::trimmed_text( $name, 120 );
		if ( null !== $name && '' !== $name ) {
			return $name;
		}
		$host = self::client_host( $client_id, $redirects );
		return '' !== $host ? $host : __( 'OAuth client', 'wp-control-mcp' );
	}

	private static function client_host( $client_id, $redirects = array() ) {
		$parts = parse_url( (string) $client_id );
		if ( is_array( $parts ) && isset( $parts['host'] ) ) {
			return strtolower( $parts['host'] );
		}
		if ( is_array( $redirects ) && isset( $redirects[0] ) ) {
			$parts = parse_url( (string) $redirects[0] );
			if ( is_array( $parts ) && isset( $parts['host'] ) ) {
				return strtolower( trim( $parts['host'], '[]' ) );
			}
		}
		return '';
	}

	private static function registered_clients() {
		$clients = get_option( self::CLIENTS_OPTION, array() );
		return is_array( $clients ) ? $clients : array();
	}

	private static function dynamic_registration_enabled() {
		return '1' === (string) get_option( self::DYNAMIC_OPTION, '0' );
	}

	private static function safe_metadata_address( $url, &$address ) {
		$address = '';
		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) || ! function_exists( 'wp_http_validate_url' ) ) {
			return 'unsafe';
		}
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return 'unsafe';
		}
		if ( class_exists( 'WP_HTTP_Proxy' ) ) {
			$proxy = new WP_HTTP_Proxy();
			if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
				return 'unsafe';
			}
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$address = $host;
			return self::is_public_ip( $host ) && false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe';
		}
		if ( 1 !== preg_match( '/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/', $host ) ) {
			return 'unsafe';
		}
		$ips = self::resolve_host_ips( $host );
		if ( ! $ips ) {
			return 'dns';
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return 'unsafe';
			}
		}
		$address = $ips[0];
		return false !== wp_http_validate_url( $url ) ? 'safe' : 'unsafe';
	}

	private static function resolve_host_ips( $host ) {
		$ips = array();
		if ( is_callable( self::$lookup ) ) {
			$types = array();
			if ( defined( 'DNS_A' ) ) { $types[ constant( 'DNS_A' ) ] = 'ip'; }
			if ( defined( 'DNS_AAAA' ) ) { $types[ constant( 'DNS_AAAA' ) ] = 'ipv6'; }
			if ( ! $types ) { $types[ 1 ] = 'ip'; }
			foreach ( $types as $type => $field ) {
				$records = @call_user_func( self::$lookup, $host, $type );
				foreach ( is_array( $records ) ? $records : array() as $record ) {
					if ( ! empty( $record[ $field ] ) ) { $ips[] = $record[ $field ]; }
				}
			}
		}
		if ( ! $ips && function_exists( 'gethostbynamel' ) ) {
			$ips = (array) gethostbynamel( $host );
		}
		return array_values( array_unique( array_filter( $ips, 'is_string' ) ) );
	}

	private static function set_curl_pin( $url, $ip ) {
		$parts = parse_url( $url );
		$host = strtolower( trim( $parts['host'], '[]' ) );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		$options = array( CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false );
		if ( $ip !== $host ) {
			$pin = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[' . $ip . ']' : $ip;
			$options[ CURLOPT_RESOLVE ] = array( $host . ':' . $port . ':' . $pin );
		}
		self::$curl_options = $options;
	}

	private static function is_public_ip( $ip ) {
		if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( 4 === strlen( $packed ) ) {
			$b = array_values( unpack( 'C4', $packed ) );
			$a = $b[0];
			$c = $b[1];
			$d = $b[2];
			if (
				0 === $a || 10 === $a || 127 === $a || 224 <= $a ||
				( 100 === $a && 64 <= $c && 127 >= $c ) ||
				( 169 === $a && 254 === $c ) ||
				'168.63.129.16' === inet_ntop( $packed ) ||
				( 172 === $a && 16 <= $c && 31 >= $c ) ||
				( 192 === $a && 168 === $c ) ||
				( 192 === $a && 0 === $c && ( 0 === $d || 2 === $d ) ) ||
				( 192 === $a && 88 === $c && 99 === $d ) ||
				( 198 === $a && 18 <= $c && 19 >= $c ) ||
				( 198 === $a && 51 === $c && 100 === $d ) ||
				( 203 === $a && 0 === $c && 113 === $d ) || 255 === $a
			) {
				return false;
			}
			return true;
		}
		if ( 16 === strlen( $packed ) && substr( $packed, 0, 10 ) === str_repeat( "\0", 10 ) && "\xff\xff" === substr( $packed, 10, 2 ) ) {
			return self::is_public_ip( inet_ntop( substr( $packed, 12, 4 ) ) );
		}
		$b = array_values( unpack( 'C4', $packed ) );
		if ( 0x20 !== ( $b[0] & 0xe0 ) ) {
			return false;
		}
		return ! (
			( 0x20 === $b[0] && 0x01 === $b[1] && ( $b[2] < 2 || ( 0x0d === $b[2] && 0xb8 === $b[3] ) ) ) ||
			( 0x20 === $b[0] && 0x02 === $b[1] ) ||
			( 0x3f === $b[0] && 0xff === $b[1] && $b[2] < 0x10 )
		);
	}

	private static function response_content_type( $response ) {
		$headers = $response['headers'] ?? null;
		if ( is_array( $headers ) ) {
			foreach ( $headers as $name => $value ) {
				if ( 'content-type' === strtolower( (string) $name ) ) { return is_string( $value ) ? $value : ''; }
			}
		}
		if ( is_object( $headers ) && is_callable( array( $headers, 'getAll' ) ) ) {
			$all = $headers->getAll();
			foreach ( is_array( $all ) ? $all : array() as $name => $value ) {
				if ( 'content-type' === strtolower( (string) $name ) ) { return is_string( $value ) ? $value : ''; }
			}
		}
		return '';
	}

	private static function json_content_type( $type ) {
		$type = strtolower( trim( explode( ';', (string) $type, 2 )[0] ) );
		return 'application/json' === $type || ( 0 === strpos( $type, 'application/' ) && 0 === substr_compare( $type, '+json', -5 ) );
	}

	private static function consent_nonce_action( $valid ) {
		$identity = array( $valid['client_id'], $valid['redirect_uri'], $valid['scopes'], $valid['resources'], $valid['state'], $valid['code_challenge'] );
		return 'wpcmcp_oauth_consent_' . hash( 'sha256', serialize( $identity ) );
	}

	private static function serve_authorize() {
		$method = strtoupper( self::server_value( 'REQUEST_METHOD' ) ?: 'GET' );
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			self::render_error_page( __( 'This authorization method is not supported.', 'wp-control-mcp' ), 405 );
		}
		$params = 'POST' === $method ? self::posted_params() : self::get_params();
		$valid = self::validate_authorization_request( $params );
		if ( is_wp_error( $valid ) ) {
			self::render_error_page( $valid->get_error_message(), self::error_status( $valid ) );
		}
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			$target = self::authorization_endpoint();
			$raw_query = (string) parse_url( self::server_value( 'REQUEST_URI' ), PHP_URL_QUERY );
			if ( '' !== $raw_query ) { $target .= '?' . $raw_query; }
			$login = function_exists( 'wp_login_url' ) ? wp_login_url( $target ) : home_url( '/wp-login.php?redirect_to=' . rawurlencode( $target ) );
			if ( function_exists( 'wp_safe_redirect' ) ) { wp_safe_redirect( $login ); }
			exit;
		}
		if ( 'POST' === $method ) {
			$result = self::complete_consent( $params, function_exists( 'get_current_user_id' ) ? get_current_user_id() : null );
			if ( is_wp_error( $result ) ) {
				self::render_error_page( $result->get_error_message(), self::error_status( $result ) );
			}
			if ( function_exists( 'wp_redirect' ) ) { wp_redirect( $result['redirect'], 303, 'WP Control MCP OAuth' ); }
			exit;
		}
		self::render_consent_page( $valid );
	}

	private static function render_consent_page( $valid ) {
		self::consent_headers();
		$client = $valid['client'];
		$host = self::client_host( $valid['client_id'], $client['redirect_uris'] );
		$status = function_exists( 'status_header' ) ? status_header( 200 ) : null;
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html__( 'Authorize connection', 'wp-control-mcp' ) . '</title></head><body>';
		echo '<main><h1>' . esc_html__( 'Authorize connection', 'wp-control-mcp' ) . '</h1>';
		echo '<p>' . esc_html( $client['client_name'] ) . '</p>';
		if ( '' !== $host ) { echo '<p>' . esc_html__( 'Client host:', 'wp-control-mcp' ) . ' <strong>' . esc_html( $host ) . '</strong></p>'; }
		echo '<p>' . esc_html__( 'This application requests access to:', 'wp-control-mcp' ) . '</p><ul>';
		foreach ( $valid['scopes'] as $scope ) {
			$label = array( 'read' => __( 'Read MCP tools', 'wp-control-mcp' ), 'write' => __( 'Run write tools', 'wp-control-mcp' ), 'danger' => __( 'Run dangerous tools', 'wp-control-mcp' ) );
			echo '<li>' . esc_html( $label[ $scope ] ) . '</li>';
		}
		echo '</ul><form method="post" action="' . esc_url( self::authorization_endpoint() ) . '">';
		$hidden = array(
			'response_type'         => 'code',
			'client_id'             => $valid['client_id'],
			'redirect_uri'          => $valid['redirect_uri'],
			'scope'                 => implode( ' ', $valid['scopes'] ),
			'code_challenge'        => $valid['code_challenge'],
			'code_challenge_method' => 'S256',
		);
		if ( null !== $valid['state'] ) { $hidden['state'] = $valid['state']; }
		foreach ( $valid['resources'] as $resource ) { $hidden['resource[]'] = $resource; }
		foreach ( $hidden as $name => $value ) {
			$values = 'resource[]' === $name && count( $valid['resources'] ) > 1 ? $valid['resources'] : array( $value );
			foreach ( $values as $hidden_value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $hidden_value ) . '" />';
			}
		}
		$nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::consent_nonce_action( $valid ) ) : '';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '" />';
		echo '<button type="submit" name="decision" value="approve">' . esc_html__( 'Approve', 'wp-control-mcp' ) . '</button> ';
		echo '<button type="submit" name="decision" value="deny">' . esc_html__( 'Deny', 'wp-control-mcp' ) . '</button></form></main></body></html>';
	}

	private static function render_error_page( $message, $status ) {
		self::consent_headers();
		if ( function_exists( 'status_header' ) ) { status_header( $status ); }
		echo '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html__( 'OAuth request error', 'wp-control-mcp' ) . '</title></head><body><main><h1>' . esc_html__( 'OAuth request error', 'wp-control-mcp' ) . '</h1><p>' . esc_html( $message ) . '</p></main></body></html>';
		exit;
	}

	private static function consent_headers() {
		if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	private static function send_json( $data, $status, $headers = array() ) {
		if ( function_exists( 'status_header' ) ) { status_header( $status ); }
		if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
		header( 'Content-Type: application/json; charset=UTF-8' );
		foreach ( $headers as $name => $value ) { header( $name . ': ' . $value ); }
		if ( 'HEAD' !== strtoupper( self::server_value( 'REQUEST_METHOD' ) ) ) { echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES ); }
		exit;
	}

	private static function rest_result( $result ) {
		if ( ! class_exists( 'WP_REST_Response' ) ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			$status = self::error_status( $result );
			$code = $result->get_error_code();
			$oauth_error = $code;
			if ( 0 === strpos( $code, 'wpcmcp_oauth_invalid_client' ) ) { $oauth_error = 'invalid_client'; }
			elseif ( false !== strpos( $code, 'scope' ) ) { $oauth_error = 'invalid_scope'; }
			elseif ( false !== strpos( $code, 'resource' ) ) { $oauth_error = 'invalid_target'; }
			elseif ( 0 === strpos( $code, 'wpcmcp_oauth_' ) ) { $oauth_error = 500 <= $status ? 'server_error' : 'invalid_request'; }
			return new WP_REST_Response(
				array( 'error' => $oauth_error, 'error_description' => $result->get_error_message() ),
				$status,
				array( 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' )
			);
		}
		return new WP_REST_Response( $result, 200, array( 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' ) );
	}

	private static function params( $request ) {
		if ( is_array( $request ) ) { return $request; }
		if ( is_object( $request ) && is_callable( array( $request, 'get_params' ) ) ) {
			$params = $request->get_params();
			$params = is_array( $params ) ? $params : array();
			$content_type = is_callable( array( $request, 'get_header' ) ) ? (string) $request->get_header( 'content-type' ) : '';
			$raw_body = is_callable( array( $request, 'get_body' ) ) ? (string) $request->get_body() : '';
			if ( 0 === stripos( $content_type, 'application/x-www-form-urlencoded' ) ) {
				$resources = self::encoded_parameter_values( $raw_body, 'resource' );
				if ( $resources ) { $params['resource'] = $resources; }
			}
			return $params;
		}
		if ( is_object( $request ) && is_callable( array( $request, 'get_body_params' ) ) ) {
			$params = $request->get_body_params();
			return is_array( $params ) ? $params : array();
		}
		return array();
	}

	private static function plain_string( $value, $max_length ) {
		if ( ! is_string( $value ) ) { return null; }
		if ( '' === $value || strlen( $value ) > $max_length || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) { return null; }
		return $value;
	}

	private static function trimmed_text( $value, $max_length ) {
		if ( ! is_string( $value ) ) { return null; }
		return self::plain_string( trim( $value ), $max_length );
	}

	private static function opaque_string( $value, $max_length ) {
		if ( ! is_string( $value ) || strlen( $value ) > $max_length || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) { return null; }
		return $value;
	}

	private static function append_query( $uri, $params ) {
		$encoded = http_build_query( array_filter( $params, static function ( $value ) { return null !== $value; } ), '', '&', PHP_QUERY_RFC3986 );
		if ( '' === $encoded ) { return $uri; }
		return $uri . ( false === strpos( $uri, '?' ) ? '?' : '&' ) . $encoded;
	}

	private static function get_params() {
		$input = isset( $_GET ) && is_array( $_GET ) ? $_GET : array();
		$input = function_exists( 'wp_unslash' ) ? wp_unslash( $input ) : $input;
		$resources = self::encoded_parameter_values( self::server_value( 'QUERY_STRING' ), 'resource' );
		if ( $resources ) { $input['resource'] = $resources; }
		return $input;
	}

	private static function posted_params() {
		$input = isset( $_POST ) && is_array( $_POST ) ? $_POST : array();
		return function_exists( 'wp_unslash' ) ? wp_unslash( $input ) : $input;
	}

	private static function encoded_parameter_values( $encoded, $name ) {
		$values = array();
		foreach ( explode( '&', (string) $encoded ) as $pair ) {
			if ( '' === $pair ) { continue; }
			$parts = explode( '=', $pair, 2 );
			$key = urldecode( $parts[0] );
			if ( $name === $key || $name . '[]' === $key ) {
				$values[] = isset( $parts[1] ) ? urldecode( $parts[1] ) : '';
			}
		}
		return $values;
	}

	private static function posted_value( $key ) {
		return isset( $_POST[ $key ] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_POST[ $key ] ) : $_POST[ $key ] ) : null;
	}

	private static function server_value( $key ) {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) { return ''; }
		return function_exists( 'wp_unslash' ) ? wp_unslash( $_SERVER[ $key ] ) : $_SERVER[ $key ];
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	private static function error_status( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
	}

	private static function get_option( $name, $default = false ) {
		return function_exists( 'get_option' ) ? get_option( $name, $default ) : $default;
	}

	private static function failed_token_limit_reached( $ip ) {
		$bucket = intdiv( time(), 60 );
		$record = self::get_option( self::rate_option_name( $ip, $bucket ), array() );
		return is_array( $record ) && (int) ( $record['count'] ?? 0 ) >= 20;
	}

	private static function record_failed_token_request( $ip ) {
		$bucket = intdiv( time(), 60 );
		$key = self::rate_option_name( $ip, $bucket );
		$lock = self::RATE_LOCK_PREFIX . hash( 'sha256', $ip ) . '_' . $bucket;
		if ( ! self::acquire_short_lock( $lock ) ) {
			update_option( $key, array( 'count' => 20, 'expires_at' => ( $bucket + 1 ) * 60 ), false );
			return;
		}
		try {
			$record = self::get_option( $key, array() );
			$count = is_array( $record ) ? (int) ( $record['count'] ?? 0 ) : 0;
			$record = array( 'count' => min( 20, $count + 1 ), 'expires_at' => ( $bucket + 1 ) * 60 );
			if ( false === self::get_option( $key, false ) ) {
				add_option( $key, $record, '', false );
			} else {
				update_option( $key, $record, false );
			}
		} finally {
			delete_option( $lock );
		}
	}

	private static function acquire_short_lock( $key ) {
		if ( add_option( $key, time(), '', false ) ) {
			return true;
		}
		$created = (int) self::get_option( $key, 0 );
		if ( $created > 0 && time() - $created > 15 ) {
			delete_option( $key );
			return (bool) add_option( $key, time(), '', false );
		}
		return false;
	}

	private static function rate_option_name( $ip, $bucket ) {
		return self::RATE_PREFIX . hash( 'sha256', (string) $ip ) . '_' . (int) $bucket;
	}

	private static function client_ip() {
		$ip = self::server_value( 'REMOTE_ADDR' );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	private static function delete_expired_options( $prefix, $now ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->options ) || ! is_callable( array( $wpdb, 'get_col' ) ) || ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'esc_like' ) ) ) {
			return 0;
		}
		$table = $wpdb->options;
		$pattern = $wpdb->esc_like( $prefix ) . '%';
		$sql = $wpdb->prepare( "SELECT option_name FROM {$table} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $pattern, 500 );
		$names = $wpdb->get_col( $sql );
		$deleted = 0;
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( ! is_string( $name ) || 0 !== strpos( $name, $prefix ) ) { continue; }
			$record = self::get_option( $name, false );
			if ( is_array( $record ) && isset( $record['expires_at'] ) && is_numeric( $record['expires_at'] ) && (int) $record['expires_at'] <= $now ) {
				delete_option( $name );
				$deleted++;
			}
		}
		return $deleted;
	}

	private static function cleanup_family_index( $now ) {
		$ids = self::get_option( self::FAMILIES_OPTION, array() );
		$kept = array();
		foreach ( is_array( $ids ) ? $ids : array() as $family_id ) {
			$family = self::get_family( $family_id );
			if ( is_array( $family ) && ! empty( $family['active'] ) && isset( $family['expires_at'] ) && (int) $family['expires_at'] > $now ) {
				$kept[] = $family_id;
			}
		}
		if ( $kept !== $ids ) {
			update_option( self::FAMILIES_OPTION, $kept, false );
		}
	}

}
