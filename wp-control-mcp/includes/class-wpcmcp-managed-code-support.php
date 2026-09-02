<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Managed_Code_Support {
	const MAX_CONTENT = 200000;
	const MANAGED_THEME_PREFIX = 'grenada-managed-';
	const ALLOWED_THEME_FILES = array( 'style.css', 'theme.json' );

	public static function plugin_update_input_schema() { return array( 'type'=>'object','required'=>array('plugin_file','content','expected_sha256'),'properties'=>array(
		'plugin_file'=>array('type'=>'string','minLength'=>3,'maxLength'=>240), 'content'=>array('type'=>'string','maxLength'=>self::MAX_CONTENT),
		'expected_sha256'=>array('type'=>'string','pattern'=>'^[a-f0-9]{64}$'), 'dry_run'=>array('type'=>'boolean','default'=>true), 'confirm'=>array('type'=>'boolean','default'=>false),
	),'additionalProperties'=>false ); }
	public static function child_theme_input_schema() { return array( 'type'=>'object','required'=>array('slug','name','parent'),'properties'=>array(
		'slug'=>array('type'=>'string','minLength'=>2,'maxLength'=>60,'pattern'=>'^[a-z0-9-]+$'), 'name'=>array('type'=>'string','minLength'=>1,'maxLength'=>120),
		'parent'=>array('type'=>'string','minLength'=>1,'maxLength'=>120,'pattern'=>'^[a-zA-Z0-9._-]+$'), 'dry_run'=>array('type'=>'boolean','default'=>true), 'confirm'=>array('type'=>'boolean','default'=>false),
	),'additionalProperties'=>false ); }
	public static function theme_file_input_schema() { return array( 'type'=>'object','required'=>array('stylesheet','file'),'properties'=>array(
		'stylesheet'=>array('type'=>'string','minLength'=>3,'maxLength'=>120), 'file'=>array('type'=>'string','enum'=>self::ALLOWED_THEME_FILES),
	),'additionalProperties'=>false ); }
	public static function theme_update_input_schema() { return array( 'type'=>'object','required'=>array('stylesheet','file','content','expected_sha256'),'properties'=>array(
		'stylesheet'=>array('type'=>'string','minLength'=>3,'maxLength'=>120), 'file'=>array('type'=>'string','enum'=>self::ALLOWED_THEME_FILES),
		'content'=>array('type'=>'string','maxLength'=>self::MAX_CONTENT), 'expected_sha256'=>array('type'=>'string','pattern'=>'^[a-f0-9]{64}$'),
		'dry_run'=>array('type'=>'boolean','default'=>true), 'confirm'=>array('type'=>'boolean','default'=>false), 'confirm_live'=>array('type'=>'boolean','default'=>false),
	),'additionalProperties'=>false ); }
	public static function theme_ref_input_schema() { return array( 'type'=>'object','required'=>array('stylesheet'),'properties'=>array('stylesheet'=>array('type'=>'string','minLength'=>3,'maxLength'=>120)),'additionalProperties'=>false ); }
	public static function result_schema() { return array( 'type'=>'object' ); }

	public static function sha256( $content ) { return hash( 'sha256', (string) $content ); }
	public static function validate_content( $content ) {
		if ( ! is_string( $content ) || strlen( $content ) > self::MAX_CONTENT || false !== strpos( $content, "\0" ) ) {
			return new WP_Error( 'wpcmcp_managed_content_invalid', __( 'Managed file content is invalid or too large.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return true;
	}
	public static function atomic_write( $path, $root, $content ) {
		$fs = WPCMCP_Plugin_Theme_Support::filesystem(); if ( is_wp_error( $fs ) ) { return $fs; }
		$path = wp_normalize_path( $path ); $root = trailingslashit( wp_normalize_path( $root ) );
		if ( 0 !== strpos( $path, $root ) || ! $fs->exists( dirname( $path ) ) ) { return new WP_Error( 'wpcmcp_managed_path_invalid', __( 'Managed file path is outside the allowed root.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		$tmp = dirname( $path ) . '/.wpcmcp-' . wp_generate_uuid4() . '.tmp';
		if ( ! $fs->put_contents( $tmp, $content, FS_CHMOD_FILE ) || ! $fs->move( $tmp, $path, true ) ) { if ( $fs->exists( $tmp ) ) { $fs->delete( $tmp ); } return new WP_Error( 'wpcmcp_managed_atomic_write_failed', __( 'Managed atomic write failed.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		return true;
	}
	public static function managed_plugin_path( $plugin_file ) {
		$file = WPCMCP_Plugin_Theme_Support::ensure_managed_plugin( $plugin_file ); if ( is_wp_error( $file ) ) { return $file; }
		$path = wp_normalize_path( WP_PLUGIN_DIR . '/' . $file ); $root = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( 0 !== strpos( $path, $root ) ) { return new WP_Error( 'wpcmcp_managed_path_invalid', __( 'Managed plugin path is invalid.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		return array( 'plugin_file'=>$file, 'path'=>$path, 'root'=>WP_PLUGIN_DIR );
	}
	public static function normalize_managed_stylesheet( $stylesheet ) {
		$stylesheet = sanitize_key( (string) $stylesheet );
		if ( ! preg_match( '/^grenada-managed-[a-z0-9-]{2,60}$/', $stylesheet ) ) { return new WP_Error( 'wpcmcp_theme_not_managed', __( 'This operation is limited to Grenada managed child themes.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		return $stylesheet;
	}
	public static function managed_theme_context( $stylesheet ) {
		$stylesheet = self::normalize_managed_stylesheet( $stylesheet ); if ( is_wp_error( $stylesheet ) ) { return $stylesheet; }
		$theme = wp_get_theme( $stylesheet ); if ( ! $theme->exists() ) { return new WP_Error( 'wpcmcp_theme_missing', __( 'Managed theme not found.', 'wp-control-mcp' ), array( 'status' => 404 ) ); }
		$root = wp_normalize_path( get_theme_root( $stylesheet ) ); $dir = wp_normalize_path( $root . '/' . $stylesheet );
		if ( 0 !== strpos( $dir, trailingslashit( $root ) ) ) { return new WP_Error( 'wpcmcp_managed_path_invalid', __( 'Managed theme path is invalid.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		return array( 'stylesheet'=>$stylesheet, 'theme'=>$theme, 'root'=>$root, 'dir'=>$dir );
	}
	public static function theme_file_context( $stylesheet, $file ) {
		if ( ! in_array( $file, self::ALLOWED_THEME_FILES, true ) ) { return new WP_Error( 'wpcmcp_theme_file_not_allowed', __( 'Only style.css and theme.json are writable in this phase.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		$ctx = self::managed_theme_context( $stylesheet ); if ( is_wp_error( $ctx ) ) { return $ctx; }
		$ctx['file'] = $file; $ctx['path'] = $ctx['dir'] . '/' . $file; return $ctx;
	}
	public static function validate_theme_content( $file, $content, $parent = '' ) {
		$valid = self::validate_content( $content ); if ( is_wp_error( $valid ) ) { return $valid; }
		if ( 'theme.json' === $file ) { $decoded = json_decode( $content, true ); if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) { return new WP_Error( 'wpcmcp_theme_json_invalid', __( 'theme.json must contain valid JSON object data.', 'wp-control-mcp' ), array( 'status' => 400 ) ); } return true; }
		if ( false !== strpos( $content, '<?' ) ) { return new WP_Error( 'wpcmcp_theme_css_php_blocked', __( 'PHP tags are not allowed in managed CSS.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		if ( ! preg_match( '/^[ \t]*Theme Name:[ \t]*\S.+$/mi', $content ) ) { return new WP_Error( 'wpcmcp_theme_header_missing', __( 'Managed child theme style.css must keep a Theme Name header.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		if ( '' !== $parent && ! preg_match( '/^[ \t]*Template:[ \t]*' . preg_quote( $parent, '/' ) . '[ \t]*$/mi', $content ) ) { return new WP_Error( 'wpcmcp_theme_parent_header_invalid', __( 'Managed child theme style.css must keep its current Template parent.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		return true;
	}
	public static function build_child_style( $name, $parent ) {
		$name = str_replace( array("\r","\n",'*/'), ' ', sanitize_text_field( $name ) ); $parent = sanitize_key( $parent );
		return "/*\nTheme Name: {$name}\nTemplate: {$parent}\nVersion: 0.1.0\nAuthor: Grenada Studio\n*/\n";
	}
	public static function collect_php_paths( $entries, $prefix = '' ) {
		$paths = array(); if ( ! is_array( $entries ) ) { return $paths; }
		foreach ( $entries as $name => $entry ) { if ( ! is_array( $entry ) ) { continue; } $rel = ltrim( $prefix . '/' . $name, '/' ); if ( 'f' === ( $entry['type'] ?? '' ) && preg_match( '/\.php$/i', $name ) ) { $paths[] = $rel; } if ( 'd' === ( $entry['type'] ?? '' ) && ! empty( $entry['files'] ) ) { $paths = array_merge( $paths, self::collect_php_paths( $entry['files'], $rel ) ); } }
		return array_slice( $paths, 0, 100 );
	}
}
