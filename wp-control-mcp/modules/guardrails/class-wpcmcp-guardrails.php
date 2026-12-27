<?php
/**
 * GR1: the owner's rules that refuse writes. Task: docs/tasks/GR1.md, limits: docs/abilities/guardrails.md.
 *
 * Layer 1 wraps the execute_callback of every registered ability. Layer 2 answers the filter in WPCMCP_Guard::run_write().
 * Everything here fails closed: what cannot be decided is refused. No ability creates, changes or removes a rule.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Guardrails {
	const OPTION = 'wpcmcp_guardrails';
	const PREFIX = 'grenada-wp-control/';
	const TYPES  = array( 'ability', 'post', 'front_page', 'post_type', 'area' );
	const AREAS  = array( 'kit', 'templates', 'menus', 'redirects', 'plugins', 'seo' );
	/* Rule types that need to know what a write touches. */
	const SCOPED = array( 'post', 'front_page', 'post_type', 'area' );

	/* Refused for everyone while any rule exists: they can change anything. code-query-sql only when it writes. */
	const BLOCKED = array(
		'grenada-wp-control/code-run-php',
		'grenada-wp-control/code-run-sql',
		'grenada-wp-control/code-run-wpcli',
		'grenada-wp-control/code-query-sql',
		'grenada-wp-control/backup-restore',
		'grenada-wp-control/plugin-create-managed',
		'grenada-wp-control/plugin-update-managed-file',
		'grenada-wp-control/plugin-activate',
	);

	/* Refused for the service role while managed_code is "block". */
	const MANAGED = array(
		'grenada-wp-control/plugin-create-managed',
		'grenada-wp-control/plugin-update-managed-file',
		'grenada-wp-control/plugin-activate',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'guardrail-list',
				'label'         => 'List Guardrails',
				'description'   => 'List the rules of the site owner that refuse writes, the managed-code switch, and what the rules do not cover. Read only: rules cannot be changed by any ability.',
				'mode'          => 'read',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'guardrail_list' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'rules'        => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'     => array( 'type' => 'string' ),
									'type'   => array( 'type' => 'string', 'enum' => self::TYPES ),
									'value'  => array( 'type' => array( 'string', 'integer', 'null' ) ),
									'note'   => array( 'type' => 'string' ),
									'locked' => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'id', 'type', 'value', 'note', 'locked' ),
								'additionalProperties' => false,
							),
						),
						'managed_code' => array( 'type' => 'string', 'enum' => array( 'allow', 'block' ) ),
						'corrupt'      => array( 'type' => 'boolean' ),
						'limits'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					'required'             => array( 'rules', 'managed_code', 'corrupt', 'limits' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'guardrail', 'rules', 'protected', 'locked' ),
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		remove_filter( 'wp_register_ability_args', array( __CLASS__, 'filter_ability_args' ), PHP_INT_MAX );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'filter_ability_args' ), PHP_INT_MAX, 2 );
		add_filter( 'wpcmcp_guard_write_allowed', array( __CLASS__, 'check_write' ), PHP_INT_MAX, 2 );
		add_filter( 'wpcmcp_meta_resolve_tool', array( __CLASS__, 'filter_bridged_tool' ), PHP_INT_MAX, 2 );
		add_filter( 'wpcmcp_active_guardrails', array( __CLASS__, 'active_guardrails' ) );
	}

	/* ---- Public API (GR2, AD1). ---- */

	/** The rules in force, constant rules first with locked true. WP_Error when the settings are corrupt. */
	public static function rules() {
		$config = self::config();
		return $config['corrupt'] ? self::corrupt_error() : $config['rules'];
	}

	public static function managed_code_blocked() {
		$config = self::config();
		return $config['corrupt'] || 'block' === $config['managed_code'];
	}

	/**
	 * Replace the stored rules. Constant rules stay whatever is passed. No ability calls this.
	 *
	 * @return true|WP_Error Nothing is stored unless everything is valid.
	 */
	public static function save( $rules, $managed_code ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::audit( 'guardrails-save', 'update', self::OPTION, 'denied', 'wpcmcp_forbidden' );
			return new WP_Error( 'wpcmcp_forbidden', __( 'Only an administrator can change guardrails.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $managed_code, array( 'allow', 'block' ), true ) || ! self::is_list( $rules ) ) {
			return self::invalid_rules();
		}
		$constant = self::constant_config();
		$locked   = array();
		foreach ( null === $constant || false === $constant ? array() : $constant['rules'] as $rule ) {
			$locked[ $rule['id'] ] = true;
		}
		$clean = array();
		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && isset( $rule['id'] ) && is_string( $rule['id'] ) && isset( $locked[ $rule['id'] ] ) ) {
				continue;
			}
			if ( is_array( $rule ) && ( ! isset( $rule['id'] ) || '' === $rule['id'] ) ) {
				$rule['id'] = 'rule-' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 12 );
			}
			$rule = self::normalize_rule( $rule );
			if ( null === $rule || isset( $clean[ $rule['id'] ] ) ) {
				return self::invalid_rules();
			}
			$clean[ $rule['id'] ] = $rule;
		}

		$stored = array( 'version' => 1, 'rules' => array_values( $clean ), 'managed_code' => $managed_code );
		$before = get_option( self::OPTION, null );
		update_option( self::OPTION, $stored );
		if ( get_option( self::OPTION, null ) !== $stored ) {
			return new WP_Error( 'wpcmcp_guardrails_save_failed', __( 'The guardrails could not be stored.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		self::audit( 'guardrails-save', 'update', self::OPTION, 'success', '', $before, $stored );
		return true;
	}

	public static function guardrail_list( $input = array() ) {
		$config = self::config();
		return array(
			'rules'        => $config['corrupt'] ? array() : $config['rules'],
			'managed_code' => $config['corrupt'] ? 'block' : $config['managed_code'],
			'corrupt'      => $config['corrupt'],
			'limits'       => array(
				__( 'The rules cover the tools of this plugin and abilities that other plugins register with the Abilities API.', 'wp-control-mcp' ),
				__( 'They do not cover wp-admin, the core REST API (/wp/v2), WP-CLI, the own code of other plugins, or a direct database change.', 'wp-control-mcp' ),
				__( 'Reading is never refused. An ability rule does not stop a read ability.', 'wp-control-mcp' ),
				__( 'A post rule protects the post and its WPML translations. It does not protect what a page displays from elsewhere, such as templates, menus, the kit or theme files; use area rules for those.', 'wp-control-mcp' ),
			),
		);
	}

	public static function active_guardrails( $list ) {
		$list   = is_array( $list ) ? $list : array();
		$config = self::config();
		if ( $config['corrupt'] ) {
			$list[] = __( 'Guardrail settings are corrupt: every write is refused.', 'wp-control-mcp' );
			return $list;
		}
		foreach ( $config['rules'] as $rule ) {
			$list[] = array( 'type' => $rule['type'], 'value' => $rule['value'], 'note' => $rule['note'] );
		}
		if ( 'block' === $config['managed_code'] ) {
			$list[] = __( 'Managed code is blocked for the service user.', 'wp-control-mcp' );
		}
		return $list;
	}

	/** Name => resolver, with the entries that other modules add. */
	public static function targets() {
		return WPCMCP_Guardrail_Targets::all();
	}

	public static function blocked_tools() {
		return self::BLOCKED;
	}

	/* ---- Layer 1. ---- */

	public static function filter_ability_args( $args, $name = '' ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$name = (string) $name;
		$meta = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();

		if ( isset( $args['execute_callback'] ) && is_callable( $args['execute_callback'] ) ) {
			$execute                  = $args['execute_callback'];
			$args['execute_callback'] = static function () use ( $execute, $name, $meta ) {
				$arguments = func_get_args();
				$allowed   = self::check( $name, $arguments ? $arguments[0] : null, $meta );
				return true === $allowed ? call_user_func_array( $execute, $arguments ) : $allowed;
			};
		}

		// A custom class may not use execute_callback at all.
		if ( ! empty( $args['ability_class'] ) && isset( $args['permission_callback'] ) && is_callable( $args['permission_callback'] ) ) {
			$permission                  = $args['permission_callback'];
			$args['permission_callback'] = static function () use ( $permission, $name, $meta ) {
				$arguments = func_get_args();
				$permitted = call_user_func_array( $permission, $arguments );
				// A refused permission is answered first, so that it reveals no rule.
				return true === $permitted ? self::check( $name, $arguments ? $arguments[0] : null, $meta ) : $permitted;
			};
		}

		return $args;
	}

	/**
	 * The external bridge turns a refusal of execute() into its own write error. Its pre_execute step runs before any
	 * state is read or saved and returns our error unchanged.
	 */
	public static function filter_bridged_tool( $tool, $name = '' ) {
		if ( ! is_array( $tool ) || ! isset( $tool['profile'] ) || ! is_array( $tool['profile'] ) || ! isset( $tool['profile']['mode'] ) || 'read' === $tool['profile']['mode'] ) {
			return $tool;
		}
		$original                       = isset( $tool['profile']['pre_execute'] ) ? $tool['profile']['pre_execute'] : null;
		$tool['profile']['pre_execute'] = static function ( $arguments, $prepared ) use ( $original, $name ) {
			$allowed = self::check( (string) $name, $prepared, array() );
			if ( true !== $allowed ) {
				return $allowed;
			}
			return $original ? call_user_func( $original, $arguments, $prepared ) : true;
		};
		return $tool;
	}

	/** Whether a rule can refuse this ability. The admin page offers exactly these, so there is one decision only. */
	public static function is_write( $name, $meta = array() ) {
		return self::PREFIX . 'code-query-sql' === $name || ! in_array( self::mode( $name, $meta ), array( 'read', 'meta' ), true );
	}

	/** @return true|WP_Error */
	private static function check( $name, $input, $meta ) {
		try {
			$input     = is_object( $input ) ? get_object_vars( $input ) : ( is_array( $input ) ? $input : array() );
			if ( ! self::is_write( $name, $meta ) || ( self::PREFIX . 'code-query-sql' === $name && ! self::sql_writes( $input ) ) ) {
				return true;
			}
			return self::enforce(
				$name,
				static function () use ( $name, $input ) {
					return WPCMCP_Guardrail_Targets::resolve( $name, $input );
				}
			);
		} catch ( Throwable $e ) {
			return self::refuse( $name, 'wpcmcp_guardrail_unresolved', null );
		}
	}

	/* ---- Layer 2. ---- */

	public static function check_write( $allowed, $spec = array() ) {
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$name = '';
		try {
			$spec = is_array( $spec ) ? $spec : array();
			$name = isset( $spec['ability'] ) ? (string) $spec['ability'] : '';
			$name = false === strpos( $name, '/' ) ? self::PREFIX . $name : $name;
			$type = isset( $spec['resource_type'] ) ? (string) $spec['resource_type'] : '';
			$id   = isset( $spec['resource_id'] ) ? (string) $spec['resource_id'] : '';
			$result = self::enforce(
				$name,
				static function () use ( $type, $id ) {
					return WPCMCP_Guardrail_Targets::resource( $type, $id );
				}
			);
			return true === $result ? $allowed : $result;
		} catch ( Throwable $e ) {
			return self::refuse( $name, 'wpcmcp_guardrail_unresolved', null );
		}
	}

	/* ---- The decision. ---- */

	private static function enforce( $name, $targets ) {
		$config = self::config();
		if ( $config['corrupt'] ) {
			self::audit( $name, 'execute', 'corrupt', 'denied', 'wpcmcp_guardrails_corrupt' );
			return self::corrupt_error();
		}
		if ( 'block' === $config['managed_code'] && in_array( $name, self::MANAGED, true ) && self::is_service_user() ) {
			return self::refuse( $name, 'wpcmcp_guardrail_blocked', array( 'id' => 'managed_code', 'note' => '' ) );
		}
		$rules = $config['rules'];
		if ( ! $rules ) {
			return true;
		}
		if ( in_array( $name, self::BLOCKED, true ) ) {
			return self::refuse( $name, 'wpcmcp_guardrail_blocked', $rules[0] );
		}
		$scoped = array();
		foreach ( $rules as $rule ) {
			if ( 'ability' === $rule['type'] && $rule['value'] === $name ) {
				return self::refuse( $name, 'wpcmcp_guardrail_blocked', $rule );
			}
			if ( in_array( $rule['type'], self::SCOPED, true ) ) {
				$scoped[] = $rule;
			}
		}
		if ( ! $scoped ) {
			return true;
		}

		try {
			$found = call_user_func( $targets );
			$found = null === $found ? null : WPCMCP_Guardrail_Targets::expand( $found );
			$hit   = null === $found ? null : self::match( $scoped, $found );
		} catch ( Throwable $e ) {
			$found = null;
		}
		if ( null === $found ) {
			return self::refuse( $name, 'wpcmcp_guardrail_unresolved', $scoped[0] );
		}
		return null === $hit ? true : self::refuse( $name, 'wpcmcp_guardrail_blocked', $hit );
	}

	/** The first rule that one of the targets matches, or null. */
	private static function match( $rules, $found ) {
		foreach ( $rules as $rule ) {
			if ( 'post_type' === $rule['type'] && in_array( $rule['value'], $found['types'], true ) ) {
				return $rule;
			}
			if ( 'area' === $rule['type'] && in_array( $rule['value'], $found['areas'], true ) ) {
				return $rule;
			}
			// A site-wide write reaches every post type, every post and the front page.
			if ( ! empty( $found['site'] ) && in_array( $rule['type'], array( 'post', 'front_page', 'post_type' ), true ) ) {
				return $rule;
			}
			if ( 'post' === $rule['type'] || 'front_page' === $rule['type'] ) {
				// Read at every call, so that the rule follows the front page setting.
				$protected = 'post' === $rule['type'] ? (int) $rule['value'] : absint( get_option( 'page_on_front', 0 ) );
				foreach ( $protected ? $found['posts'] : array() as $post_id ) {
					if ( $post_id === $protected || self::same_translation_group( $post_id, $protected ) ) {
						return $rule;
					}
				}
			}
		}
		return null;
	}

	/* Without WPML the filters return null and no two posts share a group. */
	private static function same_translation_group( $a, $b ) {
		$group = static function ( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return '';
			}
			$type = (string) apply_filters( 'wpml_element_type', $post->post_type );
			$trid = absint( apply_filters( 'wpml_element_trid', null, $post_id, $type ) );
			return $trid ? $type . ':' . $trid : '';
		};
		$first = $group( $a );
		return '' !== $first && $group( $b ) === $first;
	}

	/* Our abilities say what they are. Another plugin's readonly annotation is never trusted. */
	private static function mode( $name, $meta ) {
		$definitions = WPCMCP_Module_Registry::definitions();
		if ( isset( $definitions[ $name ]['mode'] ) ) {
			return $definitions[ $name ]['mode'];
		}
		if ( class_exists( 'WPCMCP_Abilities' ) && in_array( $name, WPCMCP_Abilities::tool_names(), true ) ) {
			return isset( $meta['annotations']['readonly'] ) && true === $meta['annotations']['readonly'] ? 'read' : 'write';
		}
		$profiled = self::profile_mode( $name );
		if ( null !== $profiled ) {
			return $profiled;
		}
		return preg_match( '#\Acore/(?:get-[a-z0-9-]+|[a-z0-9-]+-query)\z#', $name ) ? 'read' : 'write';
	}

	/* The bridge profile files, enabled or not. "read" only when every file that lists the name says so. */
	private static function profile_mode( $name ) {
		static $modes = null;
		if ( null === $modes ) {
			$modes = array();
			$dir   = dirname( __DIR__ ) . '/external-bridge/profiles';
			foreach ( is_dir( $dir ) ? scandir( $dir ) : array() as $file ) {
				if ( '.php' !== substr( $file, -4 ) ) {
					continue;
				}
				foreach ( (array) include $dir . '/' . $file as $ability => $profile ) {
					$mode = isset( $profile['mode'] ) && 'read' === $profile['mode'] ? 'read' : 'write';
					if ( ! isset( $modes[ $ability ] ) || 'write' === $mode ) {
						$modes[ $ability ] = $mode;
					}
				}
			}
		}
		return isset( $modes[ $name ] ) ? $modes[ $name ] : null;
	}

	/* Anything that is not plainly one reading statement counts as a write. */
	private static function sql_writes( $input ) {
		if ( ! isset( $input['sql'] ) || ! is_string( $input['sql'] ) ) {
			return true;
		}
		$sql = preg_replace( '/\'(?:\\\\.|\'\'|[^\'\\\\])*+\'|"(?:\\\\.|""|[^"\\\\])*+"|`(?:``|[^`])*+`/s', ' ? ', $input['sql'] );
		if ( ! is_string( $sql ) || preg_match( '/\/\*|--|#|[\'"`]/', $sql ) ) {
			return true;
		}
		$sql = trim( $sql, " \t\r\n;(" );
		if ( false !== strpos( $sql, ';' ) || ! preg_match( '/\A(select|show|describe|desc|explain|with)\b/i', $sql, $first ) ) {
			return true;
		}
		if ( in_array( strtolower( $first[1] ), array( 'show', 'describe', 'desc' ), true ) ) {
			return false;
		}
		return 0 !== preg_match( '/\b(?:(?:insert|replace)\b(?!\s*\()|(?:update|delete|drop|alter|create|truncate|rename|grant|revoke|call|load|outfile|dumpfile|into)\b)/i', $sql );
	}

	private static function is_service_user() {
		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return true;
		}
		$user = wp_get_current_user();
		return ! is_object( $user ) || in_array( WPCMCP_Roles::ROLE, (array) $user->roles, true );
	}

	/* ---- Sources. ---- */

	private static function config() {
		$corrupt = array( 'corrupt' => true, 'rules' => array(), 'managed_code' => 'block' );
		$option  = self::option_config();
		$fixed   = self::constant_config();
		if ( false === $option || false === $fixed ) {
			return $corrupt;
		}
		$rules   = null === $fixed ? array() : $fixed['rules'];
		$managed = null === $fixed ? 'allow' : $fixed['managed_code'];
		if ( null !== $option ) {
			$rules   = array_merge( $rules, $option['rules'] );
			$managed = 'block' === $option['managed_code'] ? 'block' : $managed;
		}
		return array( 'corrupt' => false, 'rules' => $rules, 'managed_code' => $managed );
	}

	/** null when there is none, false when it is corrupt. */
	private static function option_config() {
		$missing = "\0missing";
		$value   = get_option( self::OPTION, $missing );
		if ( $missing === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ! isset( $value['version'], $value['rules'], $value['managed_code'] ) || 1 !== $value['version'] ) {
			return false;
		}
		return self::parse( $value['rules'], $value['managed_code'], false, '' );
	}

	/** The wp-config.php constant: a list of rules, or an object with rules and managed_code, as an array or JSON. */
	private static function constant_config() {
		if ( ! defined( 'WPCMCP_GUARDRAILS' ) ) {
			return null;
		}
		$value = constant( 'WPCMCP_GUARDRAILS' );
		$value = is_string( $value ) ? json_decode( $value, true ) : $value;
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( self::is_list( $value ) ) {
			return self::parse( $value, 'allow', true, 'constant-' );
		}
		if ( array_diff( array_keys( $value ), array( 'version', 'rules', 'managed_code' ) ) || ( isset( $value['version'] ) && 1 !== $value['version'] ) ) {
			return false;
		}
		return self::parse( isset( $value['rules'] ) ? $value['rules'] : array(), isset( $value['managed_code'] ) ? $value['managed_code'] : 'allow', true, 'constant-' );
	}

	/* $id_prefix names constant rules that have no id. A stored rule without one is corrupt. */
	private static function parse( $rules, $managed_code, $locked, $id_prefix ) {
		if ( ! self::is_list( $rules ) || ! in_array( $managed_code, array( 'allow', 'block' ), true ) ) {
			return false;
		}
		$clean = array();
		foreach ( $rules as $index => $rule ) {
			if ( '' !== $id_prefix && is_array( $rule ) && ! isset( $rule['id'] ) ) {
				$rule['id'] = $id_prefix . ( $index + 1 );
			}
			$rule = self::normalize_rule( $rule );
			if ( null === $rule ) {
				return false;
			}
			$rule['locked'] = $locked;
			$clean[]        = $rule;
		}
		return array( 'rules' => $clean, 'managed_code' => $managed_code );
	}

	/** The rule with locked false, or null when anything about it is wrong. */
	private static function normalize_rule( $rule ) {
		if ( ! is_array( $rule ) || array_diff( array_keys( $rule ), array( 'id', 'type', 'value', 'note', 'locked' ) ) ) {
			return null;
		}
		$id    = isset( $rule['id'] ) ? $rule['id'] : null;
		$type  = isset( $rule['type'] ) ? $rule['type'] : null;
		$value = isset( $rule['value'] ) ? $rule['value'] : null;
		$note  = isset( $rule['note'] ) ? $rule['note'] : '';
		if ( ! is_string( $id ) || 'managed_code' === $id || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id ) || ! in_array( $type, self::TYPES, true ) || ! is_string( $note ) || strlen( $note ) > 2000 ) {
			return null;
		}
		switch ( $type ) {
			case 'front_page':
				if ( ! in_array( $value, array( null, '', 0 ), true ) ) {
					return null;
				}
				$value = null;
				break;
			case 'post':
				if ( ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) || (int) $value < 1 ) {
					return null;
				}
				$value = (int) $value;
				break;
			case 'post_type':
				if ( ! is_string( $value ) || ! preg_match( '/\A[a-z0-9_-]{1,20}\z/', $value ) ) {
					return null;
				}
				break;
			case 'area':
				if ( ! in_array( $value, self::AREAS, true ) ) {
					return null;
				}
				break;
			case 'ability':
				$value = is_string( $value ) && false === strpos( $value, '/' ) ? self::PREFIX . $value : $value;
				if ( ! is_string( $value ) || ! preg_match( '#\A[a-z0-9-]+(?:/[a-z0-9-]+)+\z#', $value ) ) {
					return null;
				}
				break;
		}
		return array( 'id' => $id, 'type' => $type, 'value' => $value, 'note' => sanitize_text_field( $note ), 'locked' => false );
	}

	private static function is_list( $value ) {
		return is_array( $value ) && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}

	/* ---- Errors and audit. ---- */

	private static function refuse( $name, $code, $rule ) {
		$rule_id = $rule ? $rule['id'] : '';
		self::audit( $name, 'execute', $rule_id, 'denied', $code );
		$message = 'wpcmcp_guardrail_unresolved' === $code
			? __( 'A guardrail of the site owner is active and what this write would change could not be determined, so it was refused.', 'wp-control-mcp' )
			: __( 'A guardrail of the site owner refuses this write. Only an administrator can change the rule in wp-admin.', 'wp-control-mcp' );
		return new WP_Error( $code, $message, array( 'status' => 403, 'rule_id' => $rule_id, 'note' => $rule ? $rule['note'] : '' ) );
	}

	private static function corrupt_error() {
		return new WP_Error( 'wpcmcp_guardrails_corrupt', __( 'The guardrail settings are corrupt. Every write is refused until an administrator repairs them.', 'wp-control-mcp' ), array( 'status' => 403 ) );
	}

	private static function invalid_rules() {
		return new WP_Error( 'wpcmcp_guardrails_invalid', __( 'The guardrail rules are not valid. Nothing was stored.', 'wp-control-mcp' ), array( 'status' => 400 ) );
	}

	/* resource_id is the rule ID, so the log shows which rule refused. */
	private static function audit( $ability, $operation, $resource_id, $status, $error, $before = null, $after = null ) {
		try {
			WPCMCP_Audit::log( $ability, $operation, 'guardrails-save' === $ability ? 'guardrails' : 'guardrail', $resource_id, $before, $after, $status, $error );
		} catch ( Throwable $e ) {
			return; // A broken audit log must not turn a refusal into a write.
		}
	}
}
