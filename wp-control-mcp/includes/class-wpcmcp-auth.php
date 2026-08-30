<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Auth {
	const OPTION_KEY = 'wpcmcp_api_token';

	public static function boot() {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 30 );
	}

	public static function generate_token( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! get_user_by( 'id', $user_id ) ) {
			return new WP_Error( 'wpcmcp_invalid_user', __( 'A valid WordPress user is required.', 'wp-control-mcp' ) );
		}

		$token = 'wpcmcp_' . self::base64url_encode( random_bytes( 48 ) );
		$data  = array(
			'hash'         => password_hash( $token, PASSWORD_DEFAULT ),
			'user_id'      => $user_id,
			'created_at'   => gmdate( 'c' ),
			'last_used_at' => null,
		);
		update_option( self::OPTION_KEY, $data, false );
		return $token;
	}

	public static function revoke_token() {
		delete_option( self::OPTION_KEY );
	}

	public static function token_info() {
		$data = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $data ) || empty( $data['hash'] ) || empty( $data['user_id'] ) ) {
			return array( 'configured' => false );
		}
		$user = get_user_by( 'id', absint( $data['user_id'] ) );
		return array(
			'configured'   => true,
			'user_id'      => absint( $data['user_id'] ),
			'user_login'   => $user ? $user->user_login : null,
			'created_at'   => isset( $data['created_at'] ) ? $data['created_at'] : null,
			'last_used_at' => isset( $data['last_used_at'] ) ? $data['last_used_at'] : null,
		);
	}

	public static function determine_current_user( $user_id ) {
		if ( $user_id || ! self::is_allowed_route() ) {
			return $user_id;
		}

		$token = self::request_token();
		if ( ! $token ) {
			return $user_id;
		}

		$data = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $data ) || empty( $data['hash'] ) || empty( $data['user_id'] ) ) {
			return $user_id;
		}

		if ( ! password_verify( $token, $data['hash'] ) ) {
			return $user_id;
		}

		$mapped_user_id = absint( $data['user_id'] );
		if ( ! get_user_by( 'id', $mapped_user_id ) ) {
			return $user_id;
		}

		self::maybe_touch_last_used( $data );
		return $mapped_user_id;
	}

	public static function rest_authentication_errors( $result ) {
		if ( ! empty( $result ) || ! self::is_allowed_route() ) {
			return $result;
		}

		$token = self::request_token();
		if ( ! $token ) {
			return $result;
		}

		if ( get_current_user_id() > 0 ) {
			return $result;
		}

		return new WP_Error(
			'wpcmcp_invalid_token',
			__( 'Invalid WP Control MCP API token.', 'wp-control-mcp' ),
			array( 'status' => 401 )
		);
	}

	private static function request_token() {
		$authorization = '';
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$authorization = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$authorization = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}

		if ( $authorization && 0 === stripos( $authorization, 'Bearer ' ) ) {
			return trim( substr( $authorization, 7 ) );
		}

		if ( isset( $_SERVER['HTTP_X_WP_CONTROL_KEY'] ) ) {
			return trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_CONTROL_KEY'] ) ) );
		}

		return '';
	}

	private static function is_allowed_route() {
		$rest_route = isset( $_GET['rest_route'] ) ? '/' . ltrim( (string) wp_unslash( $_GET['rest_route'] ), '/' ) : '';
		if ( self::is_wp_control_route( $rest_route ) ) {
			return true;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$path = '' !== $uri ? (string) wp_parse_url( $uri, PHP_URL_PATH ) : '';
		if ( '' === $path ) {
			return false;
		}

		$rest_prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
		$position    = strpos( $path, $rest_prefix );
		if ( false === $position ) {
			return false;
		}

		$route = '/' . ltrim( substr( $path, $position + strlen( $rest_prefix ) ), '/' );
		return self::is_wp_control_route( $route );
	}

	private static function is_wp_control_route( $route ) {
		$route = '/' . ltrim( (string) $route, '/' );
		return 0 === strpos( $route, '/wp-control-mcp/' ) || 0 === strpos( $route, '/wp-control/v1/' );
	}

	private static function maybe_touch_last_used( $data ) {
		$last = ! empty( $data['last_used_at'] ) ? strtotime( $data['last_used_at'] ) : 0;
		if ( $last && ( time() - $last ) < 300 ) {
			return;
		}
		$data['last_used_at'] = gmdate( 'c' );
		update_option( self::OPTION_KEY, $data, false );
	}

	private static function base64url_encode( $binary ) {
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' );
	}
}
