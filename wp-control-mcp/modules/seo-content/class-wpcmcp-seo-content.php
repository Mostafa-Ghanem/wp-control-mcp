<?php

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__, 2 ) . '/includes/class-wpcmcp-rank-math-onpage.php';
require_once __DIR__ . '/class-wpcmcp-rank-math-seo-audit.php';

/*
 * SEO title, meta description and canonical URL for every item that WPCMCP_Content_Read serves (posts, pages,
 * products, custom post types). Writes go through WPCMCP_Guard, with the field adapter in WPCMCP_Rank_Math_Onpage,
 * which the page tools in WPCMCP_SEO_Abilities share.
 */
final class WPCMCP_SEO_Content {
	/* The guard's resource type for these checkpoints and audit entries. It is not a post type. */
	const RESOURCE_TYPE = 'content_seo';

	/* Called while the module loads, so no WordPress function here. Labels are not translated for the same reason. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'seo-content-get',
				'label'         => 'Get Content SEO Meta',
				'description'   => 'Reads the SEO title, meta description and canonical URL of one post, page, product or custom post type item, from Rank Math or Yoast SEO. Returns state_hash, which seo-content-update needs as expected_state_hash. Use an ID from content-list. The page tool seo-get-meta still covers pages only.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'get_meta' ),
				'input_schema'  => self::get_input_schema(),
				'output_schema' => self::get_output_schema(),
				'keywords'      => array( 'seo', 'meta title', 'meta description', 'canonical', 'yoast', 'rank math', 'product', 'custom post type' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'seo-content-update',
				'label'         => 'Update Content SEO Meta',
				'description'   => 'Updates the SEO title, meta description, canonical URL or other on-page fields (robots, social, schema and more; Rank Math, robots only for Yoast) of one content item. Give at least one field; omitted fields are kept, and an empty value deletes that override. Requires confirm=true and expected_state_hash from seo-content-get. dry_run=true returns the current state and hash without writing. Each write makes a state checkpoint, verifies the stored values, rolls back on failure, and writes an audit entry.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'update_meta' ),
				'input_schema'  => self::update_input_schema(),
				'output_schema' => self::update_output_schema(),
				'keywords'      => array( 'seo', 'meta title', 'meta description', 'canonical', 'yoast', 'rank math', 'product', 'custom post type' ),
				'idempotent'    => true,
			),
			WPCMCP_Rank_Math_SEO_Audit::definition(),
		);
	}

	public static function get_meta( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$plugin = WPCMCP_SEO_Abilities::detect_plugin();
		if ( is_wp_error( $plugin ) ) { return $plugin; }
		$post = self::load_content( $input );
		if ( is_wp_error( $post ) ) { return $post; }
		$state = self::state( $post, $plugin );
		return self::describe( $post, $plugin, $state, WPCMCP_Guard::state_hash( $state ) );
	}

	public static function update_meta( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$plugin = WPCMCP_SEO_Abilities::detect_plugin();
		if ( is_wp_error( $plugin ) ) { return $plugin; }
		$post = self::load_content( $input );
		if ( is_wp_error( $post ) ) { return $post; }
		$values = self::prepare_values( $post, $plugin, $input );
		if ( is_wp_error( $values ) ) { return $values; }
		$plan = self::plan( $post, $plugin, $input );
		if ( is_wp_error( $plan ) ) { return $plan; }

		$post_id = (int) $post->ID;
		$load    = static function () use ( $post_id ) { return self::load_content( array( 'post_id' => $post_id ) ); };
		$result = WPCMCP_Rank_Math_Onpage::write(
			array(
				'ability'       => 'seo-content-update',
				'resource_type' => self::RESOURCE_TYPE,
				'post_id'       => $post_id,
				'plugin'        => $plugin,
				'input'         => $input,
				'load'          => $load,
				'legacy'        => $values,
				'extra'         => $plan['writes'],
			)
		);
		if ( is_wp_error( $result ) ) { return $result; }

		$updated = array();
		foreach ( array_keys( WPCMCP_SEO_Abilities::MAX_LENGTHS ) as $field ) {
			if ( (string) $result['before'][ $field ] !== (string) $result['after'][ $field ] ) { $updated[] = $field; }
		}
		if ( $result['applied'] ) { $updated = array_merge( $updated, array_values( array_unique( $plan['fields'] ) ) ); }
		return array_merge(
			self::describe( $post, $plugin, $result['after'], $result['state_hash'] ),
			array(
				'applied'          => (bool) $result['applied'],
				'dry_run'          => (bool) $result['dry_run'],
				'updated_fields'   => $updated,
				'checkpoint_id'    => (int) $result['checkpoint_id'],
				'audit_request_id' => (string) $result['audit_request_id'],
			)
		);
	}

	private static function plan( $post, $plugin, $input ) {
		$rows = WPCMCP_Rank_Math_Onpage::check_rows( $post, $plugin );
		if ( is_wp_error( $rows ) ) { return $rows; }
		return WPCMCP_Rank_Math_Onpage::plan( $post, $plugin, $input );
	}

	/* Restorers for both SEO tool families. */
	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'restorers' ) );
	}

	public static function restorers( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = WPCMCP_Rank_Math_Onpage::restorer( static function ( $id ) { return self::load_content( array( 'post_id' => $id ) ); } );
		$restorers['page_seo']            = WPCMCP_Rank_Math_Onpage::restorer( static function ( $id ) { return WPCMCP_Page_Support::load_editable_page( array( 'page_id' => $id ) ); } );
		return $restorers;
	}

	/* The item must be of a type WPCMCP_Content_Read serves, and this user must be able to edit it. A missing item and an unserved type get the same reply. */
	private static function load_content( $input ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! self::allowed( (string) $post->post_type ) ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! self::may_edit_type( get_post_type_object( (string) $post->post_type ) ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this content.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $post;
	}

	private static function state( $post, $plugin ) {
		return WPCMCP_Rank_Math_Onpage::state( $post, $plugin );
	}

	private static function describe( $post, $plugin, $state, $hash ) {
		$out = array(
			'post_id'     => (int) $post->ID,
			'post_type'   => (string) $post->post_type,
			'seo_plugin'  => $plugin,
			'title'       => (string) $state['title'],
			'description' => (string) $state['description'],
			'canonical'   => (string) $state['canonical'],
			'state_hash'  => (string) $hash,
		);
		$overrides = isset( $state['extra'] ) ? WPCMCP_Rank_Math_Onpage::overrides( $plugin, $state['extra'] ) : array();
		if ( $overrides ) { $out['overrides'] = $overrides; }
		return $out;
	}

	/**
	 * Validate every supplied field before the guard runs. Returns field => value to store, where '' means delete.
	 * Only supplied fields appear. The rules match seo-update-meta, except that the sanitizer gets this item's own post type.
	 */
	private static function prepare_values( $post, $plugin, $input ) {
		$values = array();
		foreach ( WPCMCP_SEO_Abilities::MAX_LENGTHS as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) { continue; }
			if ( ! is_string( $input[ $field ] ) || strlen( $input[ $field ] ) > $max * 4 || self::length( $input[ $field ] ) > $max ) {
				return new WP_Error( 'wpcmcp_seo_invalid_value', sprintf( __( 'The %1$s must be a string of at most %2$d characters.', 'wp-control-mcp' ), $field, $max ), array( 'status' => 400 ) );
			}
			$allowed = WPCMCP_SEO_Abilities::check_field_capability( $plugin, $field );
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
					$value = wp_strip_all_tags( wp_check_invalid_utf8( $value ) );
					if ( 'rank_math' === $plugin ) { $value = self::strip_encoded_tags( $value ); }
					$value = trim( preg_replace( '/[\r\n\t ]+/', ' ', $value ) );
					if ( '' === $value ) {
						return new WP_Error( 'wpcmcp_seo_invalid_value', sprintf( __( 'The %s contains no usable text.', 'wp-control-mcp' ), $field ), array( 'status' => 400 ) );
					}
				}
				// Runs the sanitize_meta() filters for the key, including the SEO plugin's, so a value can be rejected before the write. The object subtype is this item's post type; the page tool passes 'page'.
				$value = (string) sanitize_meta( WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], $value, 'post', (string) $post->post_type );
				if ( '' === $value ) {
					return new WP_Error( 'wpcmcp_seo_value_rejected', sprintf( __( 'The SEO plugin rejected the %s value.', 'wp-control-mcp' ), $field ), array( 'status' => 400 ) );
				}
			}
			$values[ $field ] = $value;
		}
		if ( ! $values && ! WPCMCP_Rank_Math_Onpage::supplied( $input ) ) {
			return new WP_Error( 'wpcmcp_no_changes', __( 'Supply at least one of title, description or canonical.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return $values;
	}

	/* Rank Math strips tags written as entities (&lt;img&gt;) in its own REST route. A direct meta write does not pass there. */
	private static function strip_encoded_tags( $value ) {
		$decoded = $value;
		for ( $i = 0; $i < 10; $i++ ) {
			$next = html_entity_decode( $decoded, ENT_QUOTES, 'UTF-8' );
			if ( $next === $decoded ) { break; }
			$decoded = $next;
		}
		return preg_match( '@<[a-z/!?]@i', $decoded ) ? wp_strip_all_tags( $decoded ) : $value;
	}

	/* WPCMCP_Content_Read decides which types are served. If that class did not load, nothing is served. */
	private static function allowed( $post_type ) {
		return class_exists( 'WPCMCP_Content_Read' ) && WPCMCP_Content_Read::allowed( $post_type );
	}

	/* The type's edit_posts capability, as WPCMCP_Content_Read checks it for each item. */
	private static function may_edit_type( $object ) {
		$cap = is_object( $object ) && isset( $object->cap->edit_posts ) ? (string) $object->cap->edit_posts : '';
		return '' !== $cap && current_user_can( $cap );
	}

	private static function length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	private static function post_id_schema() {
		return array( 'type' => 'integer', 'minimum' => 1, 'description' => 'An ID from content-list.' );
	}

	public static function get_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array( 'post_id' => self::post_id_schema() ),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}

	public static function update_input_schema() {
		return WPCMCP_Guard::write_schema(
			WPCMCP_Rank_Math_Onpage::input_properties() + array(
				'post_id'     => self::post_id_schema(),
				'title'       => array( 'type' => 'string', 'maxLength' => WPCMCP_SEO_Abilities::MAX_LENGTHS['title'], 'description' => 'New SEO title. An empty string deletes the override.' ),
				'description' => array( 'type' => 'string', 'maxLength' => WPCMCP_SEO_Abilities::MAX_LENGTHS['description'], 'description' => 'New meta description. An empty string deletes the override.' ),
				'canonical'   => array( 'type' => 'string', 'maxLength' => WPCMCP_SEO_Abilities::MAX_LENGTHS['canonical'], 'description' => 'New canonical URL, absolute http or https. An empty string deletes the override.' ),
			),
			array( 'post_id' )
		);
	}

	public static function get_output_schema() {
		$properties = array(
			'post_id'     => array( 'type' => 'integer' ),
			'post_type'   => array( 'type' => 'string' ),
			'seo_plugin'  => array( 'type' => 'string', 'enum' => array( 'yoast', 'rank_math' ) ),
			'title'       => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ),
			'canonical'   => array( 'type' => 'string' ),
			'state_hash'  => array( 'type' => 'string' ),
		);
		$required = array_keys( $properties );
		$properties['overrides'] = array( 'type' => 'object', 'additionalProperties' => true );
		return array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false );
	}

	public static function update_output_schema() {
		$schema = self::get_output_schema();
		$schema['properties']['applied']          = array( 'type' => 'boolean' );
		$schema['properties']['dry_run']          = array( 'type' => 'boolean' );
		$schema['properties']['updated_fields']   = array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
		$schema['properties']['checkpoint_id']    = array( 'type' => 'integer' );
		$schema['properties']['audit_request_id'] = array( 'type' => 'string' );
		$schema['required']                       = array_merge( $schema['required'], array( 'applied', 'dry_run', 'updated_fields', 'checkpoint_id', 'audit_request_id' ) );
		return $schema;
	}
}
