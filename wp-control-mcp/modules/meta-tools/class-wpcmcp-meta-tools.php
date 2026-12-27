<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Meta_Tools {
	const PREFIX = 'grenada-wp-control/';
	const TOOL_NAMES = array(
		'grenada-wp-control/tools-search',
		'grenada-wp-control/tools-get-schemas',
		'grenada-wp-control/tools-execute',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'tools-search',
				'label'         => 'Search Grenada WP Control Tools',
				'description'   => 'Start here. Find the Grenada WP Control abilities available to the current user. Then call tools-get-schemas with the returned names, followed by tools-execute. An empty query lists every available ability by name.',
				'mode'          => 'meta',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'tools_search' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'query' => array( 'type' => 'string', 'default' => '', 'description' => 'Words to find in a tool name, label, keywords, or description. Leave empty to list all available tools.' ),
						'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 8, 'description' => 'Maximum number of items to return.' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'total' => array( 'type' => 'integer' ),
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'name'             => array( 'type' => 'string' ),
									'label'            => array( 'type' => 'string' ),
									'description'      => array( 'type' => 'string' ),
									'mode'             => array( 'type' => 'string', 'enum' => array( 'read', 'write', 'danger' ) ),
									'requires_confirm' => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'name', 'label', 'description', 'mode', 'requires_confirm' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'total', 'items' ),
					'additionalProperties' => false,
				),
			),
			array(
				'name'          => 'tools-get-schemas',
				'label'         => 'Get Grenada WP Control Tool Schemas',
				'description'   => 'After tools-search, call this with one or more returned names to get their full input and output schemas. Then call tools-execute with schema-compliant arguments. Names the current user cannot access are returned in not_found.',
				'mode'          => 'meta',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'tools_get_schemas' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'names' => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => 20,
							'description' => 'Full ability names returned by tools-search.',
							'items'       => array( 'type' => 'string', 'minLength' => 1 ),
						),
					),
					'required'             => array( 'names' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'name'          => array( 'type' => 'string' ),
									'mode'          => array( 'type' => 'string', 'enum' => array( 'read', 'write', 'danger' ) ),
									'input_schema'  => array( 'type' => 'object' ),
									'output_schema' => array( 'type' => 'object' ),
								),
								'required'             => array( 'name', 'mode', 'input_schema', 'output_schema' ),
								'additionalProperties' => false,
							),
						),
						'not_found' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					'required'             => array( 'items', 'not_found' ),
					'additionalProperties' => false,
				),
			),
			array(
				'name'          => 'tools-execute',
				'label'         => 'Execute Grenada WP Control Tools',
				'description'   => 'Use this after tools-search and tools-get-schemas. Calls run one after another; a batch is not a transaction, so successful earlier writes are not rolled back if a later call fails. Each ability enforces its own permissions and confirmation rules. A danger tool must be the only call in its batch.',
				'mode'          => 'meta',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'tools_execute' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'calls' => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => 20,
							'description' => 'Ordered ability calls. Each call has the full name and its own schema-compliant arguments.',
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'name'      => array( 'type' => 'string', 'minLength' => 1 ),
									'arguments' => array( 'type' => 'object', 'description' => 'Arguments for this ability, matching its input schema. A grenada-wp-control ability takes its confirm field here.' ),
									'confirm'   => array( 'type' => 'boolean', 'description' => 'Only for write and danger abilities of other plugins: set to true to run the call. It has no effect on grenada-wp-control abilities.' ),
								),
								'required'             => array( 'name', 'arguments' ),
								'additionalProperties' => false,
							),
						),
						'stop_on_error' => array( 'type' => 'boolean', 'default' => true, 'description' => 'Skip remaining calls after the first execution error.' ),
					),
					'required'             => array( 'calls' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::execute_output_schema(),
				'destructive'   => true, // It can run danger tools.
			),
		);
	}

	public static function boot() {
		add_action( 'mcp_adapter_init', array( __CLASS__, 'register_mcp_server' ) );
	}

	public static function register_mcp_server( $adapter ) {
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) || ! class_exists( '\\WP\\MCP\\Transport\\HttpTransport' ) ) {
			return;
		}

		$adapter->create_server(
			'grenada-wp-control-meta',
			'wp-control-mcp',
			'meta',
			'Grenada WP Control Meta Tools',
			'Start with grenada-wp-control/site-context-get. Find available Grenada WP Control abilities, inspect their schemas, and execute them in order. A batch is not a transaction.',
			WPCMCP_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			self::TOOL_NAMES,
			array(),
			array(),
			static function () {
				if ( ! is_user_logged_in() ) {
					return new WP_Error( 'wpcmcp_not_authenticated', __( 'WordPress authentication is required.', 'wp-control-mcp' ), array( 'status' => 401 ) );
				}
				if ( ! current_user_can( 'edit_pages' ) ) {
					return new WP_Error( 'wpcmcp_insufficient_permissions', __( 'The MCP service user must be allowed to edit pages.', 'wp-control-mcp' ), array( 'status' => 403 ) );
				}
				return true;
			}
		);
	}

	public static function tools_search( $input = array() ) {
		$input = self::as_array( $input );
		$query = isset( $input['query'] ) && is_string( $input['query'] ) ? trim( $input['query'] ) : '';
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 8;
		$limit = max( 1, min( 20, $limit ) );
		$tokens = self::query_tokens( $query );
		if ( '' !== $query && ! $tokens ) {
			return array( 'total' => 0, 'items' => array() );
		}
		$matches = array();

		foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $ability ) {
			$name = is_object( $ability ) ? $ability->get_name() : '';
			$tool = self::resolve_tool( $name );
			if ( null === $tool || ! self::is_visible_tool( $tool ) ) {
				continue;
			}
			$ability = $tool['ability'];

			$rank = self::match_rank( $ability, $tokens );
			if ( null === $rank ) {
				continue;
			}
			$matches[] = array(
				'rank' => $rank,
				'item' => array(
					'name'             => $name,
					'label'            => $ability->get_label(),
					'description'      => $ability->get_description(),
					'mode'             => $tool['mode'],
					'requires_confirm' => self::requires_confirm( $tool ),
				),
			);
		}

		usort( $matches, static function ( $left, $right ) {
			if ( $left['rank'] !== $right['rank'] ) {
				return $left['rank'] <=> $right['rank'];
			}
			return strcmp( $left['item']['name'], $right['item']['name'] );
		} );

		$items = array_map( static function ( $match ) { return $match['item']; }, $matches );
		return array( 'total' => count( $items ), 'items' => array_slice( $items, 0, $limit ) );
	}

	public static function tools_get_schemas( $input = array() ) {
		$input = self::as_array( $input );
		$items = array();
		$not_found = array();

		foreach ( isset( $input['names'] ) && is_array( $input['names'] ) ? $input['names'] : array() as $name ) {
			$tool = is_string( $name ) ? self::resolve_tool( $name ) : null;
			if ( null === $tool || ! self::is_visible_tool( $tool ) ) {
				$not_found[] = $name;
				continue;
			}
			$ability = $tool['ability'];
			$input_schema = $ability->get_input_schema();
			if ( ! empty( $tool['external'] ) ) {
				$input_schema = WPCMCP_External_Bridge::extend_input_schema( $ability, $tool['profile'] );
				if ( is_wp_error( $input_schema ) ) {
					$not_found[] = $name;
					continue;
				}
			}

			$items[] = array(
				'name'          => $name,
				'mode'          => $tool['mode'],
				'input_schema'  => self::json_schema( $input_schema ),
				'output_schema' => self::json_schema( $ability->get_output_schema() ),
			);
		}

		return array( 'items' => $items, 'not_found' => $not_found );
	}

	public static function tools_execute( $input = array() ) {
		$input = self::as_array( $input );
		$calls = isset( $input['calls'] ) && is_array( $input['calls'] ) ? $input['calls'] : array();
		$prepared = array();
		$preflight_errors = array();
		$batch_has_danger = count( $calls ) > 1;

		// Resolve every name and batch restriction before calling any ability.
		foreach ( $calls as $index => $call ) {
			$call = self::as_array( $call );
			$name = isset( $call['name'] ) && is_string( $call['name'] ) ? $call['name'] : '';
			$tool = self::resolve_tool( $name );
			if ( null === $tool ) {
				$preflight_errors[ $index ] = self::error_value( 'wpcmcp_tool_not_found', 'The requested tool was not found.', null );
			} else {
				if ( 'meta' === $tool['mode'] ) {
					$preflight_errors[ $index ] = self::error_value( 'wpcmcp_tool_not_found', 'The requested tool was not found.', null );
				} elseif ( $batch_has_danger && 'danger' === $tool['mode'] ) {
					$error_data = ! empty( $tool['external'] ) && array_key_exists( 'reversible', $tool['profile'] )
						? array( 'reversible' => (bool) $tool['profile']['reversible'] )
						: null;
					$preflight_errors[ $index ] = self::error_value( 'wpcmcp_danger_call_must_be_alone', 'A danger tool must be called by itself.', $error_data );
				}
			}
			$prepared[ $index ] = array(
				'name'      => $name,
				'arguments' => isset( $call['arguments'] ) ? self::as_array( $call['arguments'] ) : array(),
				'confirm'   => isset( $call['confirm'] ) ? $call['confirm'] : null,
				'tool'      => $tool,
			);
		}

		if ( $preflight_errors ) {
			$results = array();
			foreach ( $prepared as $index => $call ) {
				if ( isset( $preflight_errors[ $index ] ) ) {
					$results[] = array( 'name' => $call['name'], 'status' => 'error', 'error' => $preflight_errors[ $index ] );
				} else {
					$results[] = array( 'name' => $call['name'], 'status' => 'skipped' );
				}
			}
			return self::execution_summary( $results, 0 );
		}

		$results = array();
		$executed = 0;
		// REST schemas also accept "true" and 1 as booleans. Only a clear false may continue after an error.
		$stop_on_error = ! isset( $input['stop_on_error'] ) || ! in_array( is_string( $input['stop_on_error'] ) ? strtolower( $input['stop_on_error'] ) : $input['stop_on_error'], array( false, 0, '0', 'false' ), true );
		$stopped = false;
		foreach ( $prepared as $call ) {
			if ( $stopped ) {
				$results[] = array( 'name' => $call['name'], 'status' => 'skipped' );
				continue;
			}

			$executed++;
			try {
				// An ability without an input schema accepts only null.
				$ability   = $call['tool']['ability'];
				$arguments = array() === $call['arguments'] && ! $ability->get_input_schema() ? null : $call['arguments'];
				$result    = ! empty( $call['tool']['external'] )
					? WPCMCP_External_Bridge::execute( $call['tool'], $arguments, $call['confirm'] )
					: $ability->execute( $arguments );
			} catch ( Throwable $e ) {
				$result = self::exception_error();
			}
			// WordPress 7.0 and later catch the exception themselves and put its text in the error message.
			if ( is_wp_error( $result ) && 'ability_callback_exception' === $result->get_error_code() ) {
				$result = self::exception_error();
			}

			if ( is_wp_error( $result ) ) {
				$code = (string) $result->get_error_code();
				$error_data = $result->get_error_data();
				if ( ! empty( $call['tool']['external'] ) && array_key_exists( 'reversible', $call['tool']['profile'] ) ) {
					if ( ! is_array( $error_data ) ) {
						$error_data = null === $error_data ? array() : array( 'details' => $error_data );
					}
					$error_data['reversible'] = (bool) $call['tool']['profile']['reversible'];
				}
				if ( 'ability_invalid_permissions' === $code ) {
					self::audit_denied_call( $call['name'] );
				}
				$results[] = array(
					'name'   => $call['name'],
					'status' => 'error',
					'error'  => self::error_value( $code, $result->get_error_message(), $error_data ),
				);
				if ( $stop_on_error ) {
					$stopped = true;
				}
				continue;
			}

			$results[] = array( 'name' => $call['name'], 'status' => 'ok', 'data' => $result );
		}

		return self::execution_summary( $results, $executed );
	}

	private static function execute_output_schema() {
		$json_value = array( 'type' => array( 'object', 'array', 'string', 'number', 'integer', 'boolean', 'null' ) );
		return array(
			'type'       => 'object',
			'properties' => array(
				'results' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'name'   => array( 'type' => 'string' ),
							'status' => array( 'type' => 'string', 'enum' => array( 'ok', 'error', 'skipped' ) ),
							'data'   => $json_value,
							'error'  => array(
								'type'                 => 'object',
								'properties'           => array( 'code' => array( 'type' => 'string' ), 'message' => array( 'type' => 'string' ), 'data' => $json_value ),
								'required'             => array( 'code', 'message', 'data' ),
								'additionalProperties' => false,
							),
						),
						'required'             => array( 'name', 'status' ),
						'additionalProperties' => false,
					),
				),
				'executed' => array( 'type' => 'integer' ),
				'failed'   => array( 'type' => 'integer' ),
				'skipped'  => array( 'type' => 'integer' ),
			),
			'required'             => array( 'results', 'executed', 'failed', 'skipped' ),
			'additionalProperties' => false,
		);
	}

	private static function execution_summary( $results, $executed ) {
		$failed = 0;
		$skipped = 0;
		foreach ( $results as $result ) {
			if ( 'error' === $result['status'] ) {
				$failed++;
			} elseif ( 'skipped' === $result['status'] ) {
				$skipped++;
			}
		}
		return array( 'results' => $results, 'executed' => $executed, 'failed' => $failed, 'skipped' => $skipped );
	}

	private static function error_value( $code, $message, $data ) {
		return array( 'code' => (string) $code, 'message' => (string) $message, 'data' => $data );
	}

	private static function exception_error() {
		return new WP_Error( 'wpcmcp_tool_exception', 'The ability raised an exception.', array( 'status' => 500 ) );
	}

	/* PHP writes an empty array as [], but a JSON Schema and its "properties" must be objects. */
	private static function json_schema( $schema ) {
		if ( ! is_array( $schema ) ) {
			return $schema;
		}
		foreach ( $schema as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( 'properties' === $key || 'patternProperties' === $key ) {
				$schema[ $key ] = $value ? array_map( array( __CLASS__, 'json_schema' ), $value ) : new stdClass();
			} elseif ( 'items' === $key || 'additionalProperties' === $key ) {
				$schema[ $key ] = self::json_schema( $value );
			} elseif ( 'anyOf' === $key || 'oneOf' === $key ) {
				$schema[ $key ] = array_map( array( __CLASS__, 'json_schema' ), $value );
			}
		}
		return $schema ? $schema : new stdClass();
	}

	private static function audit_denied_call( $name ) {
		if ( ! class_exists( 'WPCMCP_Audit' ) ) {
			return;
		}
		try {
			WPCMCP_Audit::log( $name, 'execute', 'ability', $name, null, null, 'denied', 'ability_invalid_permissions' );
		} catch ( Throwable $e ) {
			// Do not expose internal audit failures to the MCP client.
		}
	}

	private static function resolve_tool( $name ) {
		if ( ! is_string( $name ) || '' === $name ) {
			return null;
		}

		$resolved = null;
		try {
			$resolved = apply_filters( 'wpcmcp_meta_resolve_tool', null, $name );
		} catch ( Throwable $e ) {
			$resolved = null;
		}

		if ( class_exists( 'WPCMCP_External_Bridge' ) && ! self::is_first_party_name( $name ) && is_array( $resolved ) && isset( $resolved['ability'], $resolved['profile'] ) && is_object( $resolved['ability'] ) && is_array( $resolved['profile'] ) ) {
			$mode = isset( $resolved['profile']['mode'] ) ? $resolved['profile']['mode'] : '';
			if ( in_array( $mode, array( 'read', 'write', 'danger' ), true ) && is_callable( array( $resolved['ability'], 'get_name' ) ) && $name === $resolved['ability']->get_name() ) {
				return array(
					'ability'  => $resolved['ability'],
					'profile'  => $resolved['profile'],
					'mode'     => $mode,
					'external' => true,
				);
			}
		}

		if ( ! self::is_first_party_name( $name ) || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			return null;
		}
		$ability = wp_get_ability( $name );
		return is_object( $ability ) ? array(
			'ability'  => $ability,
			'profile'  => array(),
			'mode'     => self::mode_for( $ability ),
			'external' => false,
		) : null;
	}

	private static function is_visible_tool( $tool ) {
		if ( ! is_array( $tool ) || ! isset( $tool['ability'], $tool['mode'] ) || ! is_object( $tool['ability'] ) || 'meta' === $tool['mode'] ) {
			return false;
		}
		if ( ! empty( $tool['external'] ) && is_wp_error( WPCMCP_External_Bridge::extend_input_schema( $tool['ability'], $tool['profile'] ) ) ) {
			return false;
		}
		// Some permissions depend on an object ID, so there is no answer before the call. Execution still checks them.
		if ( ! empty( $tool['external'] ) && isset( $tool['profile']['permission_needs_input'] ) && true === $tool['profile']['permission_needs_input'] ) {
			return true;
		}
		try {
			$ability = $tool['ability'];
			// The permission callback of another plugin may need the schema default instead of null.
			$input = ! empty( $tool['external'] ) && is_callable( array( $ability, 'normalize_input' ) ) ? $ability->normalize_input( null ) : null;
			return ! is_wp_error( $input ) && true === $ability->check_permissions( $input );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	private static function is_first_party_name( $name ) {
		return is_string( $name ) && 0 === strpos( $name, self::PREFIX ) && ! in_array( $name, self::TOOL_NAMES, true );
	}

	private static function mode_for( $ability ) {
		$meta = is_object( $ability ) && is_callable( array( $ability, 'get_meta' ) ) ? $ability->get_meta() : array();
		if ( is_array( $meta ) && isset( $meta['wpcmcp']['mode'] ) && in_array( $meta['wpcmcp']['mode'], array( 'read', 'write', 'danger', 'meta' ), true ) ) {
			return $meta['wpcmcp']['mode'];
		}
		$readonly = is_array( $meta ) && isset( $meta['annotations']['readonly'] ) && true === $meta['annotations']['readonly'];
		return $readonly ? 'read' : 'write';
	}

	private static function requires_confirm( $tool ) {
		if ( ! empty( $tool['external'] ) ) {
			return in_array( $tool['mode'], array( 'write', 'danger' ), true );
		}
		$ability = $tool['ability'];
		$schema = is_callable( array( $ability, 'get_input_schema' ) ) ? $ability->get_input_schema() : array();
		$properties = is_array( $schema ) && isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		foreach ( $properties as $name => $property ) {
			if ( is_string( $name ) && preg_match( '/\\Aconfirm(?:_|\\z)/', $name ) ) {
				return true;
			}
		}
		return false;
	}

	private static function match_rank( $ability, $tokens ) {
		if ( ! $tokens ) {
			return 0;
		}
		$meta = $ability->get_meta();
		$keywords = isset( $meta['wpcmcp']['keywords'] ) && is_array( $meta['wpcmcp']['keywords'] ) ? $meta['wpcmcp']['keywords'] : array();
		$keyword_text = implode( ' ', array_filter( $keywords, 'is_string' ) );
		$fields = array( $ability->get_name(), $ability->get_label(), $keyword_text, $ability->get_description() );
		$fields = array_map( array( __CLASS__, 'lower' ), $fields );
		$worst  = 0;
		// Every word must match somewhere. The weakest match decides the rank.
		foreach ( $tokens as $token ) {
			$found = null;
			foreach ( $fields as $rank => $text ) {
				if ( false !== strpos( $text, $token ) ) {
					$found = $rank;
					break;
				}
			}
			if ( null === $found ) {
				return null;
			}
			$worst = max( $worst, $found );
		}
		return $worst;
	}

	private static function query_tokens( $query ) {
		$tokens = preg_split( '/[^\p{L}\p{M}\p{N}]+/u', self::lower( $query ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $tokens ) ? array_values( array_unique( $tokens ) ) : array();
	}

	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}

	private static function as_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		return is_object( $value ) ? get_object_vars( $value ) : array();
	}
}
