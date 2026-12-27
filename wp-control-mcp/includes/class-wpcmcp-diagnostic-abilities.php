<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Diagnostic_Abilities {
	public static function performance_run_audit( $input = array() ) { return WPCMCP_Diagnostic_Support::performance_run_audit(); }
	public static function performance_check_autoloaded_options( $input = array() ) { return WPCMCP_Diagnostic_Support::performance_check_autoloaded_options(); }
	public static function performance_check_cron( $input = array() ) { return WPCMCP_Diagnostic_Support::performance_check_cron(); }
	public static function performance_check_object_cache( $input = array() ) { return WPCMCP_Diagnostic_Support::performance_check_object_cache(); }
	public static function debug_get_wp_debug_status( $input = array() ) { return WPCMCP_Diagnostic_Support::debug_get_wp_debug_status(); }
	public static function security_run_audit( $input = array() ) { return WPCMCP_Diagnostic_Support::security_run_audit(); }
	public static function security_check_debug_exposure( $input = array() ) { return WPCMCP_Diagnostic_Support::security_check_debug_exposure(); }
	public static function security_check_file_permissions( $input = array() ) { return WPCMCP_Diagnostic_Support::security_check_file_permissions(); }
}
