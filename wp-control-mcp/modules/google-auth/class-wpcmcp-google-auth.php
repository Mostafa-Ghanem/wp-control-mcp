<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Google_Auth {
	const CAPABILITY           = 'wpcmcp_view_insights';
	const TOKEN_URL            = 'https://oauth2.googleapis.com/token';
	const JWT_GRANT_TYPE       = 'urn:ietf:params:oauth:grant-type:jwt-bearer';
	const TOKEN_TTL_BUFFER     = 300;
	const JWT_LIFETIME         = 3600;
	const HTTP_TIMEOUT         = 15;
	const LAST_ERROR_TRANSIENT = 'wpcmcp_google_last_error';
	const TOKEN_KEY_PREFIX     = 'wpcmcp_gtok_';

	const ALLOWED_HOSTS = array(
		'searchconsole.googleapis.com',
		'www.googleapis.com',
		'analyticsdata.googleapis.com',
		'oauth2.googleapis.com',
	);

	const ALLOWED_SCOPES = array(
		'https://www.googleapis.com/auth/webmasters.readonly',
		'https://www.googleapis.com/auth/analytics.readonly',
	);

	const ALLOWED_METHODS = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD' );

	/** @return array<int, array<string, mixed>> */
	public static function abilities() {
		return array(
			array(
				'name'          => 'google-connection-status',
				'label'         => 'Google Connection Status',
				'description'   => 'Reports whether a Google service-account key file is configured and valid, its email, allowed read-only scopes, and the last sanitized error.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'connection_status' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'configured'    => array( 'type' => 'boolean' ),
						'service_email' => array( 'type' => array( 'string', 'null' ) ),
						'scopes'        => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'last_error'    => array( 'type' => array( 'string', 'null' ) ),
					),
					'required'             => array( 'configured', 'service_email', 'scopes', 'last_error' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'google', 'search console', 'ga4', 'analytics', 'auth', 'status' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	/**
	 * Return connection readiness without exposing key paths, private keys, JWTs, or tokens.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function connection_status( $input = array() ) {
		$account    = self::load_service_account();
		$configured = ! is_wp_error( $account );
		$email      = $configured ? $account['client_email'] : null;
		$last_error = self::get_last_error();

		if ( ! $configured && null === $last_error ) {
			$last_error = $account->get_error_code() . ': ' . $account->get_error_message();
		}

		return array(
			'configured'    => $configured,
			'service_email' => $email,
			'scopes'        => self::ALLOWED_SCOPES,
			'last_error'    => $last_error,
		);
	}

	/**
	 * Send an authenticated request to an allowlisted Google API host using a read-only scope.
	 * Refreshes the cached token once on a 401 response and never loops.
	 *
	 * @param string            $method
	 * @param string            $url
	 * @param array|object|string|null $body
	 * @param string            $scope
	 * @return array<string, mixed>|WP_Error
	 */
	public static function request( $method, $url, $body = null, $scope = '' ) {
		$method = strtoupper( trim( (string) $method ) );
		if ( ! in_array( $method, self::ALLOWED_METHODS, true ) ) {
			return self::fail( 'wpcmcp_google_method_invalid', 'The HTTP method is not allowed.', 400 );
		}

		$valid_url = self::validate_url( $url );
		if ( is_wp_error( $valid_url ) ) {
			return $valid_url;
		}

		$normalized_scope = self::normalize_scope( $scope );
		if ( is_wp_error( $normalized_scope ) ) {
			return $normalized_scope;
		}

		$account = self::load_service_account();
		if ( is_wp_error( $account ) ) {
			return $account;
		}

		$token = self::get_access_token( $normalized_scope, false, $account );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = self::send_authorized_request( $method, $valid_url, $body, $token, $account );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			self::delete_cached_token( $account['client_email'], $normalized_scope );
			$token = self::get_access_token( $normalized_scope, true, $account );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			$response = self::send_authorized_request( $method, $valid_url, $body, $token, $account );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
		}

		$raw_body = (string) wp_remote_retrieve_body( $response );
		if ( $status < 200 || $status >= 400 ) {
			return self::google_error_from_response( $status, $raw_body, array( $token, $account['private_key'] ) );
		}

		self::clear_last_error();

		$decoded = null;
		if ( '' !== trim( $raw_body ) ) {
			$parsed = json_decode( $raw_body, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $parsed ) ) {
				$decoded = $parsed;
			}
		}

		return array(
			'status'  => $status,
			'headers' => wp_remote_retrieve_headers( $response ),
			'body'    => $raw_body,
			'json'    => $decoded,
		);
	}

	/**
	 * Fetch a cached or newly exchanged OAuth2 access token for a read-only scope.
	 *
	 * @param string                    $scope
	 * @param bool                      $force_refresh
	 * @param array<string, mixed>|null $account
	 * @return string|WP_Error
	 */
	public static function get_access_token( $scope, $force_refresh = false, $account = null ) {
		$normalized_scope = self::normalize_scope( $scope );
		if ( is_wp_error( $normalized_scope ) ) {
			return $normalized_scope;
		}

		if ( null === $account ) {
			$account = self::load_service_account();
			if ( is_wp_error( $account ) ) {
				return $account;
			}
		}

		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_sign' ) ) {
			return self::fail( 'wpcmcp_google_openssl_missing', 'The PHP OpenSSL extension is required for Google service-account signing.', 500 );
		}

		$now = time();
		if ( ! $force_refresh ) {
			$cached = self::get_cached_token( $account['client_email'], $normalized_scope, $now );
			if ( null !== $cached ) {
				return $cached;
			}
		}

		$jwt = self::build_jwt( $account, $normalized_scope, $now );
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}

		$post_body = http_build_query(
			array(
				'grant_type' => self::JWT_GRANT_TYPE,
				'assertion'  => $jwt,
			),
			'',
			'&'
		);

		$response = wp_remote_request(
			self::TOKEN_URL,
			array(
				'method'      => 'POST',
				'timeout'     => self::HTTP_TIMEOUT,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
				),
				'body'        => $post_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$message = self::redact_secrets( 'Google token request failed.', array( $jwt, $account['private_key'] ) );
			return self::fail( 'wpcmcp_google_token_request_failed', $message, 502 );
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) || empty( $decoded['access_token'] ) || ! is_string( $decoded['access_token'] ) ) {
			$secrets = array( $jwt, $account['private_key'] );
			if ( is_array( $decoded ) && isset( $decoded['access_token'] ) && is_string( $decoded['access_token'] ) ) {
				$secrets[] = $decoded['access_token'];
			}
			return self::google_error_from_response( $status > 0 ? $status : 502, $raw_body, $secrets );
		}

		$token      = $decoded['access_token'];
		$expires_in = isset( $decoded['expires_in'] ) && is_numeric( $decoded['expires_in'] ) ? (int) $decoded['expires_in'] : 3600;
		$ttl        = $expires_in - self::TOKEN_TTL_BUFFER;
		if ( $ttl > 0 ) {
			set_transient(
				self::token_transient_key( $account['client_email'], $normalized_scope ),
				array(
					'access_token' => $token,
					'expires_at'   => $now + $expires_in,
				),
				$ttl
			);
		}

		return $token;
	}

	/**
	 * Build and RS256-sign a Google OAuth2 service-account JWT assertion.
	 *
	 * @param array<string, mixed> $service_account
	 * @param string               $scope
	 * @param int|null             $now
	 * @return string|WP_Error
	 */
	public static function build_jwt( $service_account, $scope, $now = null ) {
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_sign' ) ) {
			return self::fail( 'wpcmcp_google_openssl_missing', 'The PHP OpenSSL extension is required for Google service-account signing.', 500 );
		}

		$normalized_scope = self::normalize_scope( $scope );
		if ( is_wp_error( $normalized_scope ) ) {
			return $normalized_scope;
		}

		if ( ! is_array( $service_account ) || empty( $service_account['client_email'] ) || empty( $service_account['private_key'] ) || ! is_string( $service_account['client_email'] ) || ! is_string( $service_account['private_key'] ) ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The service-account JSON is invalid.', 500 );
		}

		$iat    = null === $now ? time() : (int) $now;
		$header = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		$claims = array(
			'iss'   => $service_account['client_email'],
			'scope' => $normalized_scope,
			'aud'   => self::TOKEN_URL,
			'iat'   => $iat,
			'exp'   => $iat + self::JWT_LIFETIME,
		);

		$header_json = wp_json_encode( $header );
		$claims_json = wp_json_encode( $claims );
		if ( ! is_string( $header_json ) || ! is_string( $claims_json ) ) {
			return self::fail( 'wpcmcp_google_jwt_failed', 'Could not encode the Google auth assertion.', 500 );
		}

		$signing_input = self::base64url_encode( $header_json ) . '.' . self::base64url_encode( $claims_json );
		$key_resource  = openssl_pkey_get_private( $service_account['private_key'] );
		if ( false === $key_resource ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The service-account private key could not be loaded.', 500 );
		}

		$signature = '';
		$signed    = openssl_sign( $signing_input, $signature, $key_resource, OPENSSL_ALGO_SHA256 );
		if ( PHP_VERSION_ID < 80000 && is_resource( $key_resource ) ) {
			openssl_free_key( $key_resource );
		}

		if ( ! $signed ) {
			return self::fail( 'wpcmcp_google_jwt_failed', 'Could not sign the Google auth assertion.', 500 );
		}

		return $signing_input . '.' . self::base64url_encode( $signature );
	}

	/**
	 * Load and validate the service-account JSON referenced by WPCMCP_GOOGLE_KEY_FILE.
	 *
	 * @return array<string, string>|WP_Error
	 */
	public static function load_service_account() {
		if ( ! defined( 'WPCMCP_GOOGLE_KEY_FILE' ) || ! is_string( WPCMCP_GOOGLE_KEY_FILE ) || '' === trim( WPCMCP_GOOGLE_KEY_FILE ) ) {
			return new WP_Error( 'wpcmcp_google_not_configured', 'Google service-account key file constant is not configured.', array( 'status' => 503 ) );
		}

		$configured_path = WPCMCP_GOOGLE_KEY_FILE;
		if ( false !== strpos( $configured_path, "\0" ) ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The configured Google key path is invalid.', 500 );
		}

		$real_path = realpath( $configured_path );
		if ( false === $real_path || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
			return self::fail( 'wpcmcp_google_key_unreadable', 'The configured Google key file could not be read.', 500 );
		}

		if ( self::is_inside_web_root( $real_path ) ) {
			return self::fail( 'wpcmcp_google_key_in_webroot', 'The Google key file must be stored outside the web root.', 500 );
		}

		// POSIX mode bits are not meaningful on Windows filesystems.
		if ( DIRECTORY_SEPARATOR !== '\\' ) {
			$perms = @fileperms( $real_path );
			if ( false === $perms || 0 !== ( $perms & 0004 ) ) {
				return self::fail( 'wpcmcp_google_key_permissions', 'The Google key file must not be world-readable.', 500 );
			}
		}

		$raw = @file_get_contents( $real_path );
		if ( false === $raw || '' === trim( $raw ) ) {
			return self::fail( 'wpcmcp_google_key_unreadable', 'The configured Google key file could not be read.', 500 );
		}

		$data = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The Google key file is not valid JSON.', 500 );
		}

		if ( ! isset( $data['type'] ) || 'service_account' !== $data['type'] ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The Google key file is not a service-account JSON.', 500 );
		}

		if ( empty( $data['client_email'] ) || ! is_string( $data['client_email'] ) || false === strpos( $data['client_email'], '@' ) ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The service-account JSON is missing a valid client_email.', 500 );
		}

		if ( empty( $data['private_key'] ) || ! is_string( $data['private_key'] ) || ( false === strpos( $data['private_key'], '-----BEGIN PRIVATE KEY-----' ) && false === strpos( $data['private_key'], '-----BEGIN RSA PRIVATE KEY-----' ) ) ) {
			return self::fail( 'wpcmcp_google_key_invalid', 'The service-account JSON is missing a valid private_key.', 500 );
		}

		return array(
			'type'         => 'service_account',
			'client_email' => $data['client_email'],
			'private_key'  => $data['private_key'],
		);
	}

	/**
	 * Enforce HTTPS, no userinfo, default port, and exact allowlisted Google API hosts.
	 *
	 * @param string $url
	 * @return string|WP_Error
	 */
	public static function validate_url( $url ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'The Google API URL is invalid.', 400 );
		}

		// Reject backslashes and control characters before parse_url to prevent parser confusion.
		if ( preg_match( '/[\x00-\x1F\x7F\\\\]/', $url ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'The Google API URL is not allowed.', 400 );
		}

		$parts = parse_url( $url );
		if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'The Google API URL is invalid.', 400 );
		}

		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'Only HTTPS Google API URLs are allowed.', 400 );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'Credentials in Google API URLs are not allowed.', 400 );
		}

		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'Only port 443 is allowed for Google API URLs.', 400 );
		}

		$host = strtolower( $parts['host'] );
		if ( ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
			return self::fail( 'wpcmcp_google_host_not_allowed', 'The requested host is not in the Google API allowlist.', 400 );
		}

		return $url;
	}

	/**
	 * Ensure only allowlisted read-only OAuth scopes are used.
	 *
	 * @param string $scope
	 * @return string|WP_Error
	 */
	public static function normalize_scope( $scope ) {
		if ( ! is_string( $scope ) || '' === trim( $scope ) ) {
			return self::fail( 'wpcmcp_google_scope_not_allowed', 'A read-only Google OAuth scope is required.', 400 );
		}

		$parts = preg_split( '/\s+/', trim( $scope ), -1, PREG_SPLIT_NO_EMPTY );
		if ( empty( $parts ) ) {
			return self::fail( 'wpcmcp_google_scope_not_allowed', 'A read-only Google OAuth scope is required.', 400 );
		}

		$unique = array();
		foreach ( $parts as $item ) {
			if ( ! in_array( $item, self::ALLOWED_SCOPES, true ) ) {
				return self::fail( 'wpcmcp_google_scope_not_allowed', 'Only read-only Google OAuth scopes are allowed.', 400 );
			}
			$unique[ $item ] = true;
		}

		$list = array_keys( $unique );
		sort( $list );
		return implode( ' ', $list );
	}

	public static function clear_last_error() {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LAST_ERROR_TRANSIENT );
		}
	}

	/**
	 * @param string                     $method
	 * @param string                     $url
	 * @param array|object|string|null   $body
	 * @param string                     $token
	 * @param array<string, string>      $account
	 * @return array<string, mixed>|WP_Error
	 */
	private static function send_authorized_request( $method, $url, $body, $token, $account ) {
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json',
		);

		$args = array(
			'method'      => $method,
			'timeout'     => self::HTTP_TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		if ( null !== $body ) {
			if ( is_array( $body ) || is_object( $body ) ) {
				$args['body']                    = wp_json_encode( $body );
				$args['headers']['Content-Type'] = 'application/json';
			} else {
				$args['body'] = (string) $body;
			}
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$message = self::redact_secrets( 'Google API request failed.', array( $token, $account['private_key'] ) );
			return self::fail( 'wpcmcp_google_request_failed', $message, 502 );
		}

		return $response;
	}

	/**
	 * @param int               $status
	 * @param string            $raw_body
	 * @param array<int,string> $secrets
	 * @return WP_Error
	 */
	private static function google_error_from_response( $status, $raw_body, $secrets ) {
		$google_code = $status;
		$message     = 'Google API returned an error.';

		$decoded = json_decode( $raw_body, true );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			if ( isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
				if ( isset( $decoded['error']['code'] ) && ( is_int( $decoded['error']['code'] ) || is_string( $decoded['error']['code'] ) ) ) {
					$google_code = $decoded['error']['code'];
				}
				if ( isset( $decoded['error']['message'] ) && is_string( $decoded['error']['message'] ) && '' !== trim( $decoded['error']['message'] ) ) {
					$message = $decoded['error']['message'];
				}
			} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
				$google_code = $decoded['error'];
				if ( isset( $decoded['error_description'] ) && is_string( $decoded['error_description'] ) && '' !== trim( $decoded['error_description'] ) ) {
					$message = $decoded['error_description'];
				}
			}
		}

		$safe_message = self::redact_secrets( $message, $secrets );
		if ( strlen( $safe_message ) > 300 ) {
			$safe_message = substr( $safe_message, 0, 300 );
		}

		self::set_last_error( 'wpcmcp_google_api_error', $safe_message );

		return new WP_Error(
			'wpcmcp_google_api_error',
			$safe_message,
			array(
				'status'      => $status > 0 ? $status : 502,
				'google_code' => $google_code,
			)
		);
	}

	/**
	 * @param string            $text
	 * @param array<int,string> $secrets
	 * @return string
	 */
	private static function redact_secrets( $text, $secrets ) {
		$clean = (string) $text;
		foreach ( $secrets as $secret ) {
			if ( is_string( $secret ) && '' !== $secret ) {
				$clean = str_replace( $secret, '[redacted]', $clean );
			}
		}
		if ( defined( 'WPCMCP_GOOGLE_KEY_FILE' ) && is_string( WPCMCP_GOOGLE_KEY_FILE ) && '' !== WPCMCP_GOOGLE_KEY_FILE ) {
			$clean = str_replace( WPCMCP_GOOGLE_KEY_FILE, '[redacted]', $clean );
		}
		$clean = preg_replace( '/ya29\.[A-Za-z0-9._\-]+/', '[redacted]', $clean );
		$clean = preg_replace( '/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----/', '[redacted]', $clean );
		return is_string( $clean ) ? $clean : 'Google API error.';
	}

	private static function is_inside_web_root( $real_path ) {
		$roots = array();
		if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && '' !== ABSPATH ) {
			$roots[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = $_SERVER['DOCUMENT_ROOT'];
		}

		$norm_path = str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $real_path );
		foreach ( $roots as $root ) {
			$real_root = realpath( $root );
			if ( false === $real_root ) {
				continue;
			}
			$prefix = rtrim( str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $real_root ), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
			if ( DIRECTORY_SEPARATOR === '\\' ) {
				if ( 0 === strpos( strtolower( $norm_path ), strtolower( $prefix ) ) || strtolower( $norm_path ) === strtolower( rtrim( $prefix, DIRECTORY_SEPARATOR ) ) ) {
					return true;
				}
			} else {
				if ( 0 === strpos( $norm_path, $prefix ) || $norm_path === rtrim( $prefix, DIRECTORY_SEPARATOR ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function token_transient_key( $email, $scope ) {
		return self::TOKEN_KEY_PREFIX . substr( hash( 'sha256', $email . '|' . $scope ), 0, 24 );
	}

	private static function get_cached_token( $email, $scope, $now ) {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$cached = get_transient( self::token_transient_key( $email, $scope ) );
		if ( ! is_array( $cached ) || empty( $cached['access_token'] ) || ! is_string( $cached['access_token'] ) || ! isset( $cached['expires_at'] ) ) {
			return null;
		}
		if ( ( (int) $cached['expires_at'] - self::TOKEN_TTL_BUFFER ) <= $now ) {
			self::delete_cached_token( $email, $scope );
			return null;
		}
		return $cached['access_token'];
	}

	private static function delete_cached_token( $email, $scope ) {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::token_transient_key( $email, $scope ) );
		}
	}

	private static function get_last_error() {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$value = get_transient( self::LAST_ERROR_TRANSIENT );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	private static function set_last_error( $code, $message ) {
		if ( function_exists( 'set_transient' ) ) {
			$entry = self::redact_secrets( $code . ': ' . $message, array() );
			if ( strlen( $entry ) > 320 ) {
				$entry = substr( $entry, 0, 320 );
			}
			set_transient( self::LAST_ERROR_TRANSIENT, $entry, 86400 );
		}
	}

	private static function fail( $code, $message, $status ) {
		self::set_last_error( $code, $message );
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function base64url_encode( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
