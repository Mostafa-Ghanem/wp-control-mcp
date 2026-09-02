<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Diagnostic_Support {
	const AUTOLOAD_WARNING_BYTES = 800000;
	const LARGE_OPTION_BYTES = 100000;

	public static function empty_input_schema() {
		return array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false );
	}

	private static function object_schema( $properties, $required ) {
		return array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false );
	}

	public static function performance_audit_schema() {
		return self::object_schema(
			array(
				'autoloaded_options_count' => array( 'type' => 'integer' ),
				'autoloaded_options_bytes' => array( 'type' => 'integer' ),
				'autoload_warning_threshold_bytes' => array( 'type' => 'integer' ),
				'autoload_status' => array( 'type' => 'string' ),
				'cron_event_count' => array( 'type' => 'integer' ),
				'cron_overdue_count' => array( 'type' => 'integer' ),
				'wp_cron_disabled' => array( 'type' => 'boolean' ),
				'external_object_cache' => array( 'type' => 'boolean' ),
				'wp_cache_enabled' => array( 'type' => 'boolean' ),
				'active_plugin_count' => array( 'type' => 'integer' ),
				'memory_limit' => array( 'type' => 'string' ),
				'max_execution_time' => array( 'type' => 'string' ),
				'signals' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
			array( 'autoloaded_options_count','autoloaded_options_bytes','autoload_warning_threshold_bytes','autoload_status','cron_event_count','cron_overdue_count','wp_cron_disabled','external_object_cache','wp_cache_enabled','active_plugin_count','memory_limit','max_execution_time','signals' )
		);
	}

	public static function autoload_schema() {
		$item = self::object_schema( array( 'name' => array( 'type' => 'string' ), 'bytes' => array( 'type' => 'integer' ) ), array( 'name','bytes' ) );
		return self::object_schema(
			array(
				'total_count' => array( 'type' => 'integer' ),
				'total_bytes' => array( 'type' => 'integer' ),
				'warning_threshold_bytes' => array( 'type' => 'integer' ),
				'status' => array( 'type' => 'string' ),
				'large_option_threshold_bytes' => array( 'type' => 'integer' ),
				'large_option_count' => array( 'type' => 'integer' ),
				'top_options' => array( 'type' => 'array', 'items' => $item ),
			),
			array( 'total_count','total_bytes','warning_threshold_bytes','status','large_option_threshold_bytes','large_option_count','top_options' )
		);
	}

	public static function cron_schema() {
		return self::object_schema(
			array(
				'event_count' => array( 'type' => 'integer' ),
				'hook_count' => array( 'type' => 'integer' ),
				'overdue_count' => array( 'type' => 'integer' ),
				'next_timestamp' => array( 'type' => 'integer' ),
				'wp_cron_disabled' => array( 'type' => 'boolean' ),
				'alternate_wp_cron' => array( 'type' => 'boolean' ),
			),
			array( 'event_count','hook_count','overdue_count','next_timestamp','wp_cron_disabled','alternate_wp_cron' )
		);
	}

	public static function object_cache_schema() {
		return self::object_schema(
			array(
				'external_object_cache' => array( 'type' => 'boolean' ),
				'wp_cache_enabled' => array( 'type' => 'boolean' ),
				'cache_dropin_present' => array( 'type' => 'boolean' ),
				'supports_flush_group' => array( 'type' => 'boolean' ),
				'supports_flush_runtime' => array( 'type' => 'boolean' ),
			),
			array( 'external_object_cache','wp_cache_enabled','cache_dropin_present','supports_flush_group','supports_flush_runtime' )
		);
	}

	public static function debug_status_schema() {
		return self::object_schema(
			array(
				'wp_debug' => array( 'type' => 'boolean' ),
				'wp_debug_log' => array( 'type' => 'boolean' ),
				'wp_debug_display' => array( 'type' => 'boolean' ),
				'script_debug' => array( 'type' => 'boolean' ),
				'savequeries' => array( 'type' => 'boolean' ),
				'php_display_errors' => array( 'type' => 'boolean' ),
				'php_error_log_configured' => array( 'type' => 'boolean' ),
				'wp_debug_log_readable' => array( 'type' => 'boolean' ),
				'environment_type' => array( 'type' => 'string' ),
			),
			array( 'wp_debug','wp_debug_log','wp_debug_display','script_debug','savequeries','php_display_errors','php_error_log_configured','wp_debug_log_readable','environment_type' )
		);
	}

	public static function security_audit_schema() {
		return self::object_schema(
			array(
				'https' => array( 'type' => 'boolean' ),
				'wp_debug_display' => array( 'type' => 'boolean' ),
				'php_display_errors' => array( 'type' => 'boolean' ),
				'disallow_file_edit' => array( 'type' => 'boolean' ),
				'disallow_file_mods' => array( 'type' => 'boolean' ),
				'xmlrpc_enabled' => array( 'type' => 'boolean' ),
				'application_passwords_available' => array( 'type' => 'boolean' ),
				'administrator_count' => array( 'type' => 'integer' ),
				'default_admin_login_present' => array( 'type' => 'boolean' ),
				'wp_config_world_writable' => array( 'type' => 'boolean' ),
				'signals' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
			array( 'https','wp_debug_display','php_display_errors','disallow_file_edit','disallow_file_mods','xmlrpc_enabled','application_passwords_available','administrator_count','default_admin_login_present','wp_config_world_writable','signals' )
		);
	}

	public static function debug_exposure_schema() {
		return self::object_schema(
			array(
				'environment_type' => array( 'type' => 'string' ),
				'wp_debug' => array( 'type' => 'boolean' ),
				'wp_debug_display' => array( 'type' => 'boolean' ),
				'php_display_errors' => array( 'type' => 'boolean' ),
				'script_debug' => array( 'type' => 'boolean' ),
				'exposure_detected' => array( 'type' => 'boolean' ),
			),
			array( 'environment_type','wp_debug','wp_debug_display','php_display_errors','script_debug','exposure_detected' )
		);
	}

	public static function file_permissions_schema() {
		return self::object_schema(
			array(
				'wp_root_mode' => array( 'type' => 'string' ),
				'wp_content_mode' => array( 'type' => 'string' ),
				'wp_config_found' => array( 'type' => 'boolean' ),
				'wp_config_mode' => array( 'type' => 'string' ),
				'wp_root_world_writable' => array( 'type' => 'boolean' ),
				'wp_content_world_writable' => array( 'type' => 'boolean' ),
				'wp_config_world_writable' => array( 'type' => 'boolean' ),
			),
			array( 'wp_root_mode','wp_content_mode','wp_config_found','wp_config_mode','wp_root_world_writable','wp_content_world_writable','wp_config_world_writable' )
		);
	}

	private static function ini_bool( $name ) {
		$value = strtolower( trim( (string) ini_get( $name ) ) );
		return in_array( $value, array( '1','on','yes','true' ), true );
	}

	private static function autoload_snapshot() {
		$all = wp_load_alloptions();
		$items = array();
		$total = 0;
		$large = 0;
		foreach ( $all as $name => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) { $value = maybe_serialize( $value ); }
			$bytes = strlen( (string) $value );
			$total += $bytes;
			if ( $bytes >= self::LARGE_OPTION_BYTES ) { $large++; }
			$items[] = array( 'name' => substr( (string) $name, 0, 190 ), 'bytes' => (int) $bytes );
		}
		usort( $items, static function( $a, $b ) { return $b['bytes'] <=> $a['bytes']; } );
		$limit = (int) apply_filters( 'site_status_autoloaded_options_size_limit', self::AUTOLOAD_WARNING_BYTES );
		return array(
			'total_count' => count( $all ),
			'total_bytes' => (int) $total,
			'warning_threshold_bytes' => $limit,
			'status' => $total >= $limit ? 'critical' : 'good',
			'large_option_threshold_bytes' => self::LARGE_OPTION_BYTES,
			'large_option_count' => (int) $large,
			'top_options' => array_slice( $items, 0, 20 ),
		);
	}

	private static function cron_snapshot() {
		$cron = get_option( 'cron', array() );
		if ( ! is_array( $cron ) ) { $cron = array(); }
		unset( $cron['version'] );
		$event_count = 0; $overdue = 0; $hooks = array(); $next = 0; $now = time();
		foreach ( $cron as $timestamp => $hook_map ) {
			$ts = (int) $timestamp;
			if ( ! is_array( $hook_map ) ) { continue; }
			if ( 0 === $next || $ts < $next ) { $next = $ts; }
			foreach ( $hook_map as $hook => $events ) {
				$hooks[ (string) $hook ] = true;
				if ( ! is_array( $events ) ) { continue; }
				foreach ( $events as $event ) { $event_count++; if ( $ts < $now ) { $overdue++; } }
			}
		}
		return array(
			'event_count' => (int) $event_count,
			'hook_count' => count( $hooks ),
			'overdue_count' => (int) $overdue,
			'next_timestamp' => (int) $next,
			'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
		);
	}

	private static function object_cache_snapshot() {
		return array(
			'external_object_cache' => (bool) wp_using_ext_object_cache(),
			'wp_cache_enabled' => defined( 'WP_CACHE' ) && WP_CACHE,
			'cache_dropin_present' => file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
			'supports_flush_group' => function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ),
			'supports_flush_runtime' => function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ),
		);
	}

	private static function debug_snapshot() {
		$debug_log = defined( 'WP_DEBUG_LOG' ) && (bool) WP_DEBUG_LOG;
		$debug_log_file = WP_CONTENT_DIR . '/debug.log';
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) { $debug_log_file = WP_DEBUG_LOG; }
		return array(
			'wp_debug' => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_debug_log' => $debug_log,
			'wp_debug_display' => defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY,
			'script_debug' => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
			'savequeries' => defined( 'SAVEQUERIES' ) && SAVEQUERIES,
			'php_display_errors' => self::ini_bool( 'display_errors' ),
			'php_error_log_configured' => '' !== trim( (string) ini_get( 'error_log' ) ),
			'wp_debug_log_readable' => $debug_log && is_readable( $debug_log_file ),
			'environment_type' => function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production',
		);
	}

	private static function locate_wp_config() {
		$candidates = array( ABSPATH . 'wp-config.php', dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php' );
		foreach ( $candidates as $candidate ) { if ( is_file( $candidate ) ) { return $candidate; } }
		return '';
	}

	private static function mode( $path ) {
		$perms = @fileperms( $path );
		return false === $perms ? '' : substr( sprintf( '%o', $perms ), -4 );
	}

	private static function world_writable( $path ) {
		$perms = @fileperms( $path );
		return false !== $perms && (bool) ( $perms & 0x0002 );
	}

	public static function performance_run_audit() {
		$autoload = self::autoload_snapshot(); $cron = self::cron_snapshot(); $cache = self::object_cache_snapshot();
		$active_plugins = get_option( 'active_plugins', array() ); if ( ! is_array( $active_plugins ) ) { $active_plugins = array(); }
		$signals = array();
		if ( 'critical' === $autoload['status'] ) { $signals[] = 'autoloaded_options_over_site_health_threshold'; }
		if ( $cron['overdue_count'] > 0 ) { $signals[] = 'overdue_cron_events_present'; }
		if ( $cron['wp_cron_disabled'] ) { $signals[] = 'wp_cron_disabled'; }
		if ( ! $cache['external_object_cache'] ) { $signals[] = 'no_external_object_cache'; }
		return array(
			'autoloaded_options_count' => $autoload['total_count'], 'autoloaded_options_bytes' => $autoload['total_bytes'],
			'autoload_warning_threshold_bytes' => $autoload['warning_threshold_bytes'], 'autoload_status' => $autoload['status'],
			'cron_event_count' => $cron['event_count'], 'cron_overdue_count' => $cron['overdue_count'], 'wp_cron_disabled' => $cron['wp_cron_disabled'],
			'external_object_cache' => $cache['external_object_cache'], 'wp_cache_enabled' => $cache['wp_cache_enabled'],
			'active_plugin_count' => count( $active_plugins ), 'memory_limit' => (string) ini_get( 'memory_limit' ),
			'max_execution_time' => (string) ini_get( 'max_execution_time' ), 'signals' => $signals,
		);
	}

	public static function performance_check_autoloaded_options() { return self::autoload_snapshot(); }
	public static function performance_check_cron() { return self::cron_snapshot(); }
	public static function performance_check_object_cache() { return self::object_cache_snapshot(); }
	public static function debug_get_wp_debug_status() { return self::debug_snapshot(); }

	public static function security_check_debug_exposure() {
		$d = self::debug_snapshot();
		$exposure = 'production' === $d['environment_type'] && ( ( $d['wp_debug'] && $d['wp_debug_display'] ) || $d['php_display_errors'] );
		return array( 'environment_type'=>$d['environment_type'], 'wp_debug'=>$d['wp_debug'], 'wp_debug_display'=>$d['wp_debug_display'], 'php_display_errors'=>$d['php_display_errors'], 'script_debug'=>$d['script_debug'], 'exposure_detected'=>$exposure );
	}

	public static function security_check_file_permissions() {
		$config = self::locate_wp_config();
		return array(
			'wp_root_mode' => self::mode( ABSPATH ), 'wp_content_mode' => self::mode( WP_CONTENT_DIR ), 'wp_config_found' => '' !== $config,
			'wp_config_mode' => '' !== $config ? self::mode( $config ) : '', 'wp_root_world_writable' => self::world_writable( ABSPATH ),
			'wp_content_world_writable' => self::world_writable( WP_CONTENT_DIR ), 'wp_config_world_writable' => '' !== $config && self::world_writable( $config ),
		);
	}

	public static function security_run_audit() {
		$d = self::debug_snapshot(); $p = self::security_check_file_permissions();
		$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) );
		$signals = array();
		if ( ! is_ssl() ) { $signals[] = 'https_not_detected'; }
		if ( 'production' === $d['environment_type'] && $d['wp_debug'] && $d['wp_debug_display'] ) { $signals[] = 'wp_debug_display_enabled_in_production'; }
		if ( 'production' === $d['environment_type'] && $d['php_display_errors'] ) { $signals[] = 'php_display_errors_enabled_in_production'; }
		if ( username_exists( 'admin' ) ) { $signals[] = 'default_admin_login_present'; }
		if ( $p['wp_config_world_writable'] ) { $signals[] = 'wp_config_world_writable'; }
		return array(
			'https' => is_ssl(), 'wp_debug_display' => $d['wp_debug_display'], 'php_display_errors' => $d['php_display_errors'],
			'disallow_file_edit' => defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT, 'disallow_file_mods' => defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS,
			'xmlrpc_enabled' => (bool) apply_filters( 'xmlrpc_enabled', true ),
			'application_passwords_available' => function_exists( 'wp_is_application_passwords_available' ) ? (bool) wp_is_application_passwords_available() : false,
			'administrator_count' => count( $admins ), 'default_admin_login_present' => (bool) username_exists( 'admin' ),
			'wp_config_world_writable' => $p['wp_config_world_writable'], 'signals' => $signals,
		);
	}
}
