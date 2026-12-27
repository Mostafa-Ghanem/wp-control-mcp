<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Module_Registry {
	const PREFIX = 'grenada-wp-control/';
	/* The only module that may use mode "meta". */
	const META_MODULE = 'meta-tools';
	const SERVICE_CAP_ALLOWLIST = array(
		'edit_posts',
		'edit_others_posts',
		'edit_published_posts',
		'edit_private_posts',
		'read_private_posts',
		'publish_posts',
		'delete_posts',
		'delete_others_posts',
		'delete_published_posts',
		'delete_private_posts',
		'wpcmcp_manage_menus',
		'wpcmcp_view_audit',
		'wpcmcp_view_insights',
	);

	/* The old /mcp endpoint is frozen. These names are the fallback when the legacy class is not loaded yet. */
	const LEGACY_NAMES = array(
		'debug-get-wp-debug-status',
		'elementor-clear-cache',
		'elementor-get-page-structure',
		'elementor-get-site-settings',
		'elementor-get-widget-tree',
		'elementor-regenerate-css',
		'elementor-update-widget',
		'media-list-missing-alt',
		'media-update-alt',
		'performance-check-autoloaded-options',
		'performance-check-cron',
		'performance-check-object-cache',
		'performance-run-audit',
		'plugin-activate',
		'plugin-create-managed',
		'plugin-deactivate',
		'plugin-get-info',
		'plugin-list',
		'plugin-run-tests',
		'plugin-update-managed-file',
		'redirect-create',
		'redirect-list',
		'security-check-debug-exposure',
		'security-check-file-permissions',
		'security-restrict-user-enumeration',
		'security-run-audit',
		'seo-get-meta',
		'seo-update-meta',
		'theme-check-template-errors',
		'theme-create-child-theme',
		'theme-get-active',
		'theme-get-managed-file',
		'theme-list',
		'theme-update-managed-file',
		'wordpress-create-page',
		'wordpress-get-page',
		'wordpress-get-site-health',
		'wordpress-get-site-info',
		'wordpress-list-pages',
		'wordpress-publish-page',
		'wordpress-restore-page',
		'wordpress-trash-page',
		'wordpress-update-page',
	);

	private static $modules = array();
	private static $definitions = array();
	private static $definition_modules = array();
	private static $errors = array();
	private static $registered = array();
	private static $booted = false;

	public static function load_all( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		// Not glob(): it finds nothing when the site path contains "[".
		$names = scandir( $dir );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			$path = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . $name;
			if ( '.' !== $name[0] && is_dir( $path ) ) {
				self::load_module( $path );
			}
		}
		return true;
	}

	public static function load_module( $dir ) {
		$slug = basename( rtrim( (string) $dir, '/\\' ) );
		unset( self::$errors[ $slug ] );
		if ( ! preg_match( '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug ) ) {
			return self::reject( $slug, 'wpcmcp_module_invalid', 'The module configuration is invalid.' );
		}
		if ( isset( self::$modules[ $slug ] ) ) {
			return self::reject( $slug, 'wpcmcp_module_duplicate', 'A module with this name is already loaded.' );
		}
		$module_dir = realpath( $dir );
		$manifest   = $module_dir ? $module_dir . DIRECTORY_SEPARATOR . 'module.php' : '';
		if ( ! $module_dir || ! is_file( $manifest ) ) {
			return self::reject( $slug, 'wpcmcp_module_missing', 'The module configuration is missing.' );
		}

		try {
			$config = include $manifest;
		} catch ( Throwable $e ) {
			return self::reject( $slug, 'wpcmcp_module_threw', 'The module configuration could not be loaded.' );
		}
		if ( ! is_array( $config ) || ! isset( $config['slug'], $config['files'], $config['abilities'] ) || $slug !== $config['slug'] || ! is_array( $config['files'] ) ) {
			return self::reject( $slug, 'wpcmcp_module_invalid', 'The module configuration is invalid.' );
		}

		foreach ( $config['files'] as $file ) {
			if ( ! is_string( $file ) || '' === $file || false !== strpos( $file, "\0" ) || preg_match( '#(^[/\\\\]|^[A-Za-z]:|(?:^|[/\\\\])\.\.(?:[/\\\\]|$))#', $file ) ) {
				return self::reject( $slug, 'wpcmcp_module_file_invalid', 'A module file path is invalid.' );
			}
			$path = realpath( $module_dir . DIRECTORY_SEPARATOR . str_replace( array( '/', '\\' ), DIRECTORY_SEPARATOR, $file ) );
			if ( ! $path || ! is_file( $path ) || '.php' !== strtolower( substr( $path, -4 ) ) || ! self::inside_directory( $path, $module_dir ) ) {
				return self::reject( $slug, 'wpcmcp_module_file_missing', 'A module file could not be loaded.' );
			}
			try {
				require_once $path;
			} catch ( Throwable $e ) {
				return self::reject( $slug, 'wpcmcp_module_threw', 'A module file could not be loaded.' );
			}
		}

		// Callbacks usually name a class from the module's own files, so they can only be checked after loading them.
		if ( ! is_callable( $config['abilities'] ) ) {
			return self::reject( $slug, 'wpcmcp_module_invalid', 'The module abilities callback is invalid.' );
		}
		if ( isset( $config['service_caps'] ) && ! is_array( $config['service_caps'] ) ) {
			return self::reject( $slug, 'wpcmcp_module_capability_invalid', 'The module capabilities are invalid.' );
		}
		$service_caps = isset( $config['service_caps'] ) ? array_values( $config['service_caps'] ) : array();
		foreach ( $service_caps as $capability ) {
			if ( ! is_string( $capability ) || ! in_array( $capability, self::SERVICE_CAP_ALLOWLIST, true ) ) {
				return self::reject( $slug, 'wpcmcp_module_capability_invalid', 'The module requests a capability outside the allowlist.' );
			}
		}
		if ( isset( $config['boot'] ) && ! is_callable( $config['boot'] ) ) {
			return self::reject( $slug, 'wpcmcp_module_boot_invalid', 'The module boot callback is invalid.' );
		}

		try {
			$definitions = call_user_func( $config['abilities'] );
		} catch ( Throwable $e ) {
			return self::reject( $slug, 'wpcmcp_module_threw', 'The module abilities could not be loaded.' );
		}
		if ( ! is_array( $definitions ) ) {
			return self::reject( $slug, 'wpcmcp_module_invalid', 'The module abilities are invalid.' );
		}

		$validated = array();
		$names     = array();
		$legacy    = self::legacy_names();
		foreach ( $definitions as $definition ) {
			$error = self::validate_definition( $definition, $slug );
			if ( null !== $error ) {
				return self::reject( $slug, 'wpcmcp_module_ability_invalid', $error );
			}
			$name = self::PREFIX . $definition['name'];
			if ( isset( $names[ $name ] ) || isset( self::$definitions[ $name ] ) || in_array( $name, $legacy, true ) ) {
				return self::reject( $slug, 'wpcmcp_module_ability_duplicate', 'The module contains a duplicate ability name.' );
			}
			$names[ $name ]     = true;
			$validated[ $name ] = $definition;
		}

		self::$modules[ $slug ] = array(
			'definitions'  => $validated,
			'service_caps' => $service_caps,
			'boot'         => isset( $config['boot'] ) ? $config['boot'] : null,
		);
		foreach ( $validated as $name => $definition ) {
			self::$definitions[ $name ]         = $definition;
			self::$definition_modules[ $name ] = $slug;
		}
		return true;
	}

	public static function register_abilities() {
		foreach ( self::$modules as $slug => $module ) {
			foreach ( $module['definitions'] as $name => $definition ) {
				if ( isset( self::$registered[ $name ] ) ) {
					continue;
				}
				if ( ! function_exists( 'wp_register_ability' ) || ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) ) {
					self::remove_module( $slug );
					self::reject( $slug, 'wpcmcp_module_ability_duplicate', 'The module ability could not be registered.' );
					continue 2;
				}
			}

			foreach ( $module['definitions'] as $name => $definition ) {
				if ( isset( self::$registered[ $name ] ) ) {
					continue;
				}
				$mode = $definition['mode'];
				// Meta-tools can run danger abilities, so they are hidden from REST and other MCP servers as well.
				$public = in_array( $mode, array( 'read', 'write' ), true );
				$meta   = array(
					'public'       => $public,
					'show_in_rest' => $public,
					'mcp'          => array( 'public' => $public ),
					'annotations'  => array(
						'readonly'    => 'read' === $mode,
						'destructive' => 'danger' === $mode || ( isset( $definition['destructive'] ) && true === $definition['destructive'] ),
						'idempotent'  => isset( $definition['idempotent'] ) ? (bool) $definition['idempotent'] : 'read' === $mode,
					),
					'wpcmcp'       => array(
						'mode'     => $mode,
						'keywords' => isset( $definition['keywords'] ) ? $definition['keywords'] : array(),
					),
				);
				$capability = $definition['capability'];
				$ability    = wp_register_ability(
					$name,
					array(
						'label'               => $definition['label'],
						'description'         => $definition['description'],
						'category'            => 'grenada-wp-control',
						'input_schema'        => $definition['input_schema'],
						'output_schema'       => $definition['output_schema'],
						'execute_callback'    => $definition['callback'],
						'permission_callback' => static function ( $input = null ) use ( $capability ) { return current_user_can( $capability ); },
						'meta'                => $meta,
					)
				);
				if ( ! $ability ) {
					self::remove_module( $slug );
					self::reject( $slug, 'wpcmcp_module_ability_invalid', 'The module ability could not be registered.' );
					continue 2;
				}
				self::$registered[ $name ] = true;
			}
		}
	}

	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		foreach ( self::$modules as $slug => $module ) {
			if ( ! is_callable( $module['boot'] ) ) {
				continue;
			}
			try {
				$result = call_user_func( $module['boot'] );
				if ( is_wp_error( $result ) ) {
					self::remove_module( $slug );
					self::reject( $slug, 'wpcmcp_module_boot_failed', 'The module could not start.' );
				}
			} catch ( Throwable $e ) {
				self::remove_module( $slug );
				self::reject( $slug, 'wpcmcp_module_threw', 'The module could not start.' );
			}
		}
	}

	public static function definitions() {
		return self::$definitions;
	}

	public static function errors() {
		return self::$errors;
	}

	public static function service_caps() {
		$caps = array();
		foreach ( self::$modules as $module ) {
			foreach ( $module['service_caps'] as $capability ) {
				if ( ! in_array( $capability, $caps, true ) ) {
					$caps[] = $capability;
				}
			}
		}
		return $caps;
	}

	public static function reset() {
		self::$modules            = array();
		self::$definitions        = array();
		self::$definition_modules = array();
		self::$errors             = array();
		self::$registered         = array();
		self::$booted             = false;
	}

	private static function validate_definition( $definition, $slug ) {
		if ( ! is_array( $definition ) ) {
			return 'A module ability is invalid.';
		}
		foreach ( array( 'name', 'label', 'description', 'mode', 'capability', 'callback', 'input_schema', 'output_schema' ) as $key ) {
			if ( ! array_key_exists( $key, $definition ) ) {
				return 'A module ability is missing a required field.';
			}
		}
		if ( ! is_string( $definition['name'] ) || ! preg_match( '/\A[a-z0-9]+(?:-[a-z0-9]+)+\z/', $definition['name'] ) ) {
			return 'An ability name is invalid.';
		}
		if ( ! is_string( $definition['label'] ) || '' === trim( $definition['label'] ) || ! is_string( $definition['description'] ) || '' === trim( $definition['description'] ) ) {
			return 'An ability label or description is invalid.';
		}
		$modes = self::META_MODULE === $slug ? array( 'read', 'write', 'danger', 'meta' ) : array( 'read', 'write', 'danger' );
		if ( ! in_array( $definition['mode'], $modes, true ) ) {
			return 'An ability mode is invalid.';
		}
		if ( ! is_string( $definition['capability'] ) || '' === trim( $definition['capability'] ) || ! preg_match( '/\A[a-zA-Z0-9_]+\z/', $definition['capability'] ) ) {
			return 'An ability capability is invalid.';
		}
		if ( ! is_callable( $definition['callback'] ) ) {
			return 'An ability callback is invalid.';
		}
		if ( ! is_array( $definition['input_schema'] ) || ! is_array( $definition['output_schema'] ) ) {
			return 'An ability schema is invalid.';
		}
		if ( in_array( $definition['mode'], array( 'write', 'danger' ), true ) ) {
			$properties = isset( $definition['input_schema']['properties'] ) && is_array( $definition['input_schema']['properties'] ) ? $definition['input_schema']['properties'] : array();
			if ( ! isset( $properties['confirm'] ) || ! is_array( $properties['confirm'] ) || ! isset( $properties['confirm']['type'] ) || 'boolean' !== $properties['confirm']['type'] ) {
				return 'A write ability must include boolean confirm in its input schema.';
			}
		}
		foreach ( array( 'destructive', 'idempotent' ) as $flag ) {
			if ( isset( $definition[ $flag ] ) && ! is_bool( $definition[ $flag ] ) ) {
				return 'An ability annotation is invalid.';
			}
		}
		if ( isset( $definition['keywords'] ) && ! is_array( $definition['keywords'] ) ) {
			return 'Ability keywords are invalid.';
		}
		foreach ( isset( $definition['keywords'] ) ? $definition['keywords'] : array() as $keyword ) {
			if ( ! is_string( $keyword ) ) {
				return 'Ability keywords are invalid.';
			}
		}
		return null;
	}

	private static function legacy_names() {
		if ( class_exists( 'WPCMCP_Abilities' ) && is_callable( array( 'WPCMCP_Abilities', 'tool_names' ) ) ) {
			try {
				$names = WPCMCP_Abilities::tool_names();
				if ( is_array( $names ) ) {
					return $names;
				}
			} catch ( Throwable $e ) {
				// Use the frozen fallback list if the legacy names cannot be resolved yet.
			}
		}
		return array_map( static function ( $name ) { return self::PREFIX . $name; }, self::LEGACY_NAMES );
	}

	private static function inside_directory( $path, $dir ) {
		$path_prefix = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR;
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			return 0 === strpos( strtolower( $path ), strtolower( $path_prefix ) );
		}
		return 0 === strpos( $path, $path_prefix );
	}

	/* Messages are not translated: modules load before the text domain may be used. */
	private static function reject( $slug, $code, $message ) {
		$error                  = new WP_Error( $code, $message );
		self::$errors[ $slug ] = $error;
		return $error;
	}

	private static function remove_module( $slug ) {
		unset( self::$modules[ $slug ] );
		foreach ( self::$definition_modules as $name => $module_slug ) {
			if ( $slug === $module_slug ) {
				if ( isset( self::$registered[ $name ] ) && function_exists( 'wp_unregister_ability' ) ) {
					wp_unregister_ability( $name );
				}
				unset( self::$registered[ $name ] );
				unset( self::$definition_modules[ $name ], self::$definitions[ $name ] );
			}
		}
	}
}
