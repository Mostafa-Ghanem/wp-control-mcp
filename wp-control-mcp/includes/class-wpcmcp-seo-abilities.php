<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-wpcmcp-rank-math-onpage.php';

/**
 * Per-page SEO title, meta description and canonical URL for Rank Math or Yoast SEO.
 *
 * Values are the raw stored overrides (template variables are not expanded); an empty
 * string means "no override, the SEO plugin default applies".
 */
final class WPCMCP_SEO_Abilities {
	const CHECKPOINT_POST_TYPE = 'wpcmcp_seo_ckpt';
	const RETAIN_PER_PAGE      = 10;

	const META_KEYS = array(
		'yoast'     => array( 'title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'canonical' => '_yoast_wpseo_canonical' ),
		'rank_math' => array( 'title' => 'rank_math_title', 'description' => 'rank_math_description', 'canonical' => 'rank_math_canonical_url' ),
	);

	const MAX_LENGTHS = array( 'title' => 500, 'description' => 1000, 'canonical' => 2000 );

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ), 8 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	public static function tool_names() {
		return array( 'grenada-wp-control/seo-get-meta', 'grenada-wp-control/seo-update-meta' );
	}

	public static function register_post_type() {
		register_post_type(
			self::CHECKPOINT_POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP SEO Checkpoints', 'wp-control-mcp' ) ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title' ),
				'capability_type'     => 'wpcmcp_record',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) { return; }
		self::register( 'grenada-wp-control/seo-get-meta', __( 'Get Page SEO Meta', 'wp-control-mcp' ), __( 'Return the stored SEO title, meta description and canonical URL of one page from Rank Math or Yoast SEO.', 'wp-control-mcp' ), self::get_input_schema(), self::get_output_schema(), 'get_meta', array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) );
		self::register( 'grenada-wp-control/seo-update-meta', __( 'Update Page SEO Meta', 'wp-control-mcp' ), __( 'Update the SEO title, meta description or canonical URL of one page. Requires confirm=true plus expected_modified_gmt and expected_seo_hash from seo-get-meta; checkpoints, verifies, rolls back on failure and audits.', 'wp-control-mcp' ), self::update_input_schema(), self::update_output_schema(), 'update_meta', array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ) );
	}

	private static function register( $name, $label, $description, $input_schema, $output_schema, $method, $annotations ) {
		wp_register_ability(
			$name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => WPCMCP_Abilities::CATEGORY,
				'input_schema'        => $input_schema,
				'output_schema'       => $output_schema,
				'execute_callback'    => array( __CLASS__, $method ),
				'permission_callback' => static function () { return current_user_can( 'edit_pages' ); },
				'meta'                => array( 'public' => true, 'mcp' => array( 'public' => true ), 'annotations' => $annotations ),
			)
		);
	}

	/** @return string|WP_Error 'yoast' or 'rank_math'. */
	public static function detect_plugin() {
		$yoast     = defined( 'WPSEO_VERSION' );
		$rank_math = defined( 'RANK_MATH_VERSION' );
		if ( $yoast && $rank_math ) {
			return new WP_Error( 'wpcmcp_seo_plugin_conflict', __( 'Both Yoast SEO and Rank Math are active. Deactivate one of them before using the SEO abilities.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		if ( $yoast ) { return 'yoast'; }
		if ( $rank_math ) { return 'rank_math'; }
		return new WP_Error( 'wpcmcp_seo_plugin_inactive', __( 'No supported SEO plugin is active. Activate Rank Math or Yoast SEO.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}

	public static function get_meta( $input = array() ) {
		$plugin = self::detect_plugin();
		if ( is_wp_error( $plugin ) ) { return $plugin; }
		$page = WPCMCP_Page_Support::load_editable_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		return self::describe( $page, $plugin );
	}

	public static function update_meta( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return new WP_Error( 'wpcmcp_confirmation_required', __( 'Updating SEO metadata requires confirm=true.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( empty( $input['expected_modified_gmt'] ) || empty( $input['expected_seo_hash'] ) ) {
			return new WP_Error( 'wpcmcp_seo_version_required', __( 'expected_modified_gmt and expected_seo_hash from a fresh seo-get-meta call are required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$plugin = self::detect_plugin();
		if ( is_wp_error( $plugin ) ) { return $plugin; }
		$page = WPCMCP_Page_Support::load_editable_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$conflict = WPCMCP_Page_Support::check_modified_conflict( $page, $input );
		if ( is_wp_error( $conflict ) ) { return $conflict; }

		// SEO meta writes do not move post_modified_gmt, so the values themselves are versioned too.
		$rows = WPCMCP_Rank_Math_Onpage::check_rows( $page, $plugin );
		if ( is_wp_error( $rows ) ) { return $rows; }
		$before = self::snapshot( $page->ID, $plugin );
		$extra  = self::extra( $page, $plugin );
		$hash   = self::hash( $plugin, $before, $extra );
		if ( $hash !== (string) $input['expected_seo_hash'] ) {
			return new WP_Error( 'wpcmcp_seo_edit_conflict', __( 'The SEO metadata changed since it was read. Call seo-get-meta again before writing.', 'wp-control-mcp' ), array( 'status' => 409, 'current_seo_hash' => $hash ) );
		}

		$changes = self::prepare_changes( $page->ID, $plugin, $input, $before );
		if ( is_wp_error( $changes ) ) { return $changes; }
		$plan = WPCMCP_Rank_Math_Onpage::plan( $page, $plugin, $input );
		if ( is_wp_error( $plan ) ) { return $plan; }
		$locked = WPCMCP_Page_Support::lock_conflict( $page->ID );
		if ( is_wp_error( $locked ) ) { return $locked; }

		if ( ! $changes && ! $plan['writes'] ) {
			$before_audit = self::audit_state( $plugin, $before, $extra );
			$audit_id     = WPCMCP_Audit::log( 'seo-update-meta', 'update', 'page_seo', $page->ID, $before_audit, $before_audit, 'success' );
			return self::result( $page, $plugin, array(), 0, $audit_id );
		}

		// The legacy tokens were just checked against this state. The guard works with its own hash of the same state.
		$post_id  = (int) $page->ID;
		$state    = WPCMCP_Rank_Math_Onpage::state( $page, $plugin );
		$load     = static function () use ( $post_id ) { return WPCMCP_Page_Support::load_editable_page( array( 'page_id' => $post_id ) ); };
		$result   = WPCMCP_Rank_Math_Onpage::write(
			array(
				'ability'       => 'seo-update-meta',
				'resource_type' => 'page_seo',
				'post_id'       => $post_id,
				'plugin'        => $plugin,
				'input'         => array( 'confirm' => true, 'expected_state_hash' => WPCMCP_Guard::state_hash( $state ) ),
				'load'          => $load,
				'legacy'        => $changes,
				'extra'         => $plan['writes'],
			)
		);
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( 'wpcmcp_write_failed' !== $result->get_error_code() ) { return $result; }
			$restored = ! empty( $data['rolled_back'] );
			$cause    = 'wpcmcp_callback_exception' === $data['cause'] ? 'wpcmcp_seo_write_failed' : $data['cause'];
			$message  = $restored
				? __( 'The SEO metadata could not be saved as requested; the previous values were restored.', 'wp-control-mcp' )
				: __( 'The SEO metadata could not be saved and automatic rollback failed. Check the page manually.', 'wp-control-mcp' );
			return new WP_Error( $cause, $message, array( 'status' => 500, 'rolled_back' => $restored, 'checkpoint_id' => $data['checkpoint_id'] ) );
		}
		$updated = array_merge( array_keys( $changes ), array_values( array_unique( $plan['fields'] ) ) );
		return self::result( $page, $plugin, $updated, $result['checkpoint_id'], $result['audit_request_id'] );
	}

	/**
	 * Validate every supplied field before anything is written.
	 *
	 * @return array|WP_Error Field => value exactly as it should be stored ('' deletes the override).
	 */
	private static function prepare_changes( $page_id, $plugin, $input, $before ) {
		$changes  = array();
		$supplied = (bool) WPCMCP_Rank_Math_Onpage::supplied( $input );
		foreach ( self::MAX_LENGTHS as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) { continue; }
			$supplied = true;
			if ( ! is_string( $input[ $field ] ) || strlen( $input[ $field ] ) > $max * 4 || self::length( $input[ $field ] ) > $max ) {
				return new WP_Error( 'wpcmcp_seo_invalid_value', sprintf( __( 'The %1$s must be a string of at most %2$d characters.', 'wp-control-mcp' ), $field, $max ), array( 'status' => 400 ) );
			}
			$allowed = self::check_field_capability( $plugin, $field );
			if ( is_wp_error( $allowed ) ) { return $allowed; }

			$value = trim( $input[ $field ] );
			if ( '' !== $value ) {
				if ( 'canonical' === $field ) {
					$parts = wp_parse_url( $value );
					if ( preg_match( '/\s/', $value ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || esc_url_raw( $value ) !== $value ) {
						return new WP_Error( 'wpcmcp_seo_invalid_canonical', __( 'The canonical URL must be a valid absolute http(s) URL.', 'wp-control-mcp' ), array( 'status' => 400 ) );
					}
				} else {
					// Not sanitize_text_field(): it strips "%da" etc. and would corrupt %date% / %%category%% variables.
					$value = trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( wp_check_invalid_utf8( $value ) ) ) );
					if ( '' === $value ) {
						return new WP_Error( 'wpcmcp_seo_invalid_value', sprintf( __( 'The %s contains no usable text.', 'wp-control-mcp' ), $field ), array( 'status' => 400 ) );
					}
				}
				// Same sanitizer update_post_meta() will run, including the SEO plugin's own.
				$value = (string) sanitize_meta( self::META_KEYS[ $plugin ][ $field ], $value, 'post', 'page' );
				if ( '' === $value ) {
					return new WP_Error( 'wpcmcp_seo_value_rejected', sprintf( __( 'The SEO plugin rejected the %s value.', 'wp-control-mcp' ), $field ), array( 'status' => 400 ) );
				}
			}
			if ( $value !== (string) $before[ $field ] ) { $changes[ $field ] = $value; }
		}
		if ( ! $supplied ) {
			return new WP_Error( 'wpcmcp_no_changes', __( 'Supply at least one of title, description or canonical.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return $changes;
	}

	/** Mirror the SEO plugin's own per-field permission rules. */
	public static function check_field_capability( $plugin, $field ) {
		if ( 'rank_math' === $plugin ) {
			$capability = 'canonical' === $field ? 'rank_math_onpage_advanced' : 'rank_math_onpage_general';
			if ( current_user_can( $capability ) ) { return true; }
		} else {
			if ( 'canonical' !== $field ) { return true; }
			$capability = 'wpseo_edit_advanced_metadata';
			$restricted = ! class_exists( 'WPSEO_Options' ) || WPSEO_Options::get( 'disableadvanced_meta', true );
			if ( ! $restricted || current_user_can( $capability ) || current_user_can( 'wpseo_manage_options' ) ) { return true; }
		}
		return new WP_Error( 'wpcmcp_seo_field_forbidden', sprintf( __( 'Updating the %1$s requires the %2$s capability for the MCP service user.', 'wp-control-mcp' ), $field, $capability ), array( 'status' => 403 ) );
	}

	/** Field => stored string, or null when the meta row does not exist. */
	private static function snapshot( $page_id, $plugin ) {
		$values = array();
		foreach ( self::META_KEYS[ $plugin ] as $field => $key ) {
			$values[ $field ] = metadata_exists( 'post', $page_id, $key ) ? (string) get_post_meta( $page_id, $key, true ) : null;
		}
		return $values;
	}

	/*
	 * Writer of the historical wpcmcp_seo_ckpt records. New writes use page_seo state checkpoints; this is kept as the
	 * reference for the format that audit-read and checkpoint-info still read.
	 */
	private static function create_checkpoint( $page, $plugin, $before ) {
		$checkpoint_id = wp_insert_post(
			array(
				'post_type'   => self::CHECKPOINT_POST_TYPE,
				'post_status' => 'private',
				'post_title'  => sprintf( 'SEO checkpoint %d %s', (int) $page->ID, gmdate( 'Y-m-d H:i:s' ) ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $checkpoint_id ) ) { return $checkpoint_id; }

		$payload = wp_json_encode(
			array( 'version' => 1, 'page_id' => (int) $page->ID, 'created_at' => gmdate( 'c' ), 'seo_plugin' => $plugin, 'values' => $before ),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		update_post_meta( $checkpoint_id, '_wpcmcp_page_id', (int) $page->ID );
		update_post_meta( $checkpoint_id, '_wpcmcp_snapshot', wp_slash( $payload ) );
		if ( get_post_meta( $checkpoint_id, '_wpcmcp_snapshot', true ) !== $payload ) {
			return new WP_Error( 'wpcmcp_seo_checkpoint_failed', __( 'The SEO checkpoint could not be stored; nothing was changed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$ids = get_posts(
			array(
				'post_type'      => self::CHECKPOINT_POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_key'       => '_wpcmcp_page_id',
				'meta_value'     => (int) $page->ID,
			)
		);
		foreach ( array_slice( $ids, self::RETAIN_PER_PAGE ) as $old_id ) { wp_delete_post( $old_id, true ); }

		return (int) $checkpoint_id;
	}

	private static function describe( $page, $plugin ) {
		$values = self::snapshot( $page->ID, $plugin );
		$extra  = self::extra( $page, $plugin );
		$out    = array(
			'page_id'      => (int) $page->ID,
			'seo_plugin'   => $plugin,
			'title'        => (string) $values['title'],
			'description'  => (string) $values['description'],
			'canonical'    => (string) $values['canonical'],
			'modified_gmt' => (string) $page->post_modified_gmt,
			'seo_hash'     => self::hash( $plugin, $values, $extra ),
		);
		$overrides = $extra ? WPCMCP_Rank_Math_Onpage::overrides( $plugin, $extra ) : array();
		if ( $overrides ) { $out['overrides'] = $overrides; }
		return $out;
	}

	private static function result( $page, $plugin, $updated, $checkpoint_id, $audit_id ) {
		return array_merge(
			self::describe( $page, $plugin ),
			array( 'updated_fields' => $updated, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $audit_id )
		);
	}

	/* The stored new overrides. Empty when there are none, which keeps the legacy hash. */
	private static function extra( $page, $plugin ) {
		return WPCMCP_Rank_Math_Onpage::snapshot( $page, $plugin );
	}

	private static function hash( $plugin, $values, $extra = array() ) {
		return hash( 'sha256', wp_json_encode( self::audit_state( $plugin, $values, $extra ) ) );
	}

	private static function audit_state( $plugin, $values, $extra = array() ) {
		$state = array( 'seo_plugin' => $plugin, 'title' => (string) $values['title'], 'description' => (string) $values['description'], 'canonical' => (string) $values['canonical'] );
		if ( $extra ) {
			ksort( $extra );
			$state['extra'] = $extra;
		}
		return $state;
	}

	private static function length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	public static function get_input_schema() {
		return array( 'type' => 'object', 'properties' => array( 'page_id' => array( 'type' => 'integer', 'minimum' => 1 ) ), 'required' => array( 'page_id' ), 'additionalProperties' => false );
	}

	public static function update_input_schema() {
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'page_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
				'title'                 => array( 'type' => 'string', 'maxLength' => self::MAX_LENGTHS['title'] ),
				'description'           => array( 'type' => 'string', 'maxLength' => self::MAX_LENGTHS['description'] ),
				'canonical'             => array( 'type' => 'string', 'maxLength' => self::MAX_LENGTHS['canonical'] ),
				'confirm'               => array( 'type' => 'boolean' ),
				'expected_modified_gmt' => array( 'type' => 'string', 'minLength' => 1 ),
				'expected_seo_hash'     => array( 'type' => 'string', 'minLength' => 64, 'maxLength' => 64 ),
			),
			'required'             => array( 'page_id', 'confirm', 'expected_modified_gmt', 'expected_seo_hash' ),
			'additionalProperties' => false,
		);
		$schema['properties'] += WPCMCP_Rank_Math_Onpage::input_properties();
		return $schema;
	}

	public static function get_output_schema() {
		$properties = array(
			'page_id'      => array( 'type' => 'integer' ),
			'seo_plugin'   => array( 'type' => 'string', 'enum' => array( 'yoast', 'rank_math' ) ),
			'title'        => array( 'type' => 'string' ),
			'description'  => array( 'type' => 'string' ),
			'canonical'    => array( 'type' => 'string' ),
			'modified_gmt' => array( 'type' => 'string' ),
			'seo_hash'     => array( 'type' => 'string' ),
		);
		$required = array_keys( $properties );
		// Only present when a new override is configured.
		$properties['overrides'] = array( 'type' => 'object', 'additionalProperties' => true );
		return array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false );
	}

	public static function update_output_schema() {
		$schema = self::get_output_schema();
		$schema['properties']['updated_fields']   = array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
		$schema['properties']['checkpoint_id']    = array( 'type' => 'integer' );
		$schema['properties']['audit_request_id'] = array( 'type' => 'string' );
		$schema['required']                       = array_merge( $schema['required'], array( 'updated_fields', 'checkpoint_id', 'audit_request_id' ) );
		return $schema;
	}
}
