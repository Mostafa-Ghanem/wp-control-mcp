<?php

defined( 'ABSPATH' ) || exit;

/*
 * SEO title, meta description and canonical URL for every item that WPCMCP_Content_Read serves (posts, pages,
 * products, custom post types). Writes go through WPCMCP_Guard. The page tools in WPCMCP_SEO_Abilities are unchanged.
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
				'description'   => 'Updates the SEO title, meta description or canonical URL of one content item. Give at least one field; an empty string deletes that override. Requires confirm=true and expected_state_hash from seo-content-get. dry_run=true returns the current state and hash without writing. Each write makes a state checkpoint, verifies the stored values, rolls back on failure, and writes an audit entry.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'update_meta' ),
				'input_schema'  => self::update_input_schema(),
				'output_schema' => self::update_output_schema(),
				'keywords'      => array( 'seo', 'meta title', 'meta description', 'canonical', 'yoast', 'rank math', 'product', 'custom post type' ),
				'idempotent'    => true,
			),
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

		$post_id = (int) $post->ID;
		$result  = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'seo-content-update',
				'operation'     => 'update',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => (string) $post_id,
				'input'         => $input,
				'read'          => static function () use ( $post_id, $plugin ) { return self::read_state( $post_id, $plugin ); },
				'apply'         => static function ( $before ) use ( $post_id, $plugin, $values ) { return self::apply( $post_id, $plugin, $values, $before ); },
				'verify'        => static function ( $after ) use ( $values ) { return self::verify( $after, $values ); },
				'restore'       => static function ( $before ) use ( $post_id, $plugin, $values ) { return self::restore( $post_id, $plugin, array_keys( $values ), $before ); },
				'same'          => static function ( $now, $before ) { return self::same( $now, $before ); },
			)
		);
		if ( is_wp_error( $result ) ) { return $result; }

		$updated = array();
		foreach ( array_keys( WPCMCP_SEO_Abilities::MAX_LENGTHS ) as $field ) {
			if ( (string) $result['before'][ $field ] !== (string) $result['after'][ $field ] ) { $updated[] = $field; }
		}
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

	/* Read callback for the guard: the same checks as load_content(), so an item whose access changed during the write is refused. */
	private static function read_state( $post_id, $plugin ) {
		$post = self::load_content( array( 'post_id' => $post_id ) );
		if ( is_wp_error( $post ) ) { return $post; }
		return self::state( $post, $plugin );
	}

	/* The guard's state: the plugin and the three values. A missing row is null, so a restore can delete it again. */
	private static function state( $post, $plugin ) {
		$state = array( 'seo_plugin' => $plugin );
		foreach ( WPCMCP_SEO_Abilities::META_KEYS[ $plugin ] as $field => $key ) {
			$state[ $field ] = metadata_exists( 'post', $post->ID, $key ) ? (string) get_post_meta( $post->ID, $key, true ) : null;
		}
		return $state;
	}

	private static function describe( $post, $plugin, $state, $hash ) {
		return array(
			'post_id'     => (int) $post->ID,
			'post_type'   => (string) $post->post_type,
			'seo_plugin'  => $plugin,
			'title'       => (string) $state['title'],
			'description' => (string) $state['description'],
			'canonical'   => (string) $state['canonical'],
			'state_hash'  => (string) $hash,
		);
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
		if ( ! $values ) {
			return new WP_Error( 'wpcmcp_no_changes', __( 'Supply at least one of title, description or canonical.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return $values;
	}

	/* Writes only the fields whose stored value differs from the state read before the guard's checkpoint. */
	private static function apply( $post_id, $plugin, $values, $before ) {
		foreach ( $values as $field => $value ) {
			if ( (string) $before[ $field ] === $value ) { continue; }
			self::write( $post_id, WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], '' === $value ? null : $value );
		}
		return true;
	}

	/* Every supplied field must read back as the value that was stored. A missing row reads as '' and matches a delete. */
	private static function verify( $after, $values ) {
		foreach ( $values as $field => $value ) {
			if ( (string) $after[ $field ] !== $value ) {
				return new WP_Error( 'wpcmcp_seo_verification_failed', __( 'The SEO metadata was not stored as requested.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/* Puts back the fields the write touched, as they were before it. null deletes the row, so a key that did not exist is removed again. */
	private static function restore( $post_id, $plugin, $fields, $before ) {
		foreach ( $fields as $field ) {
			self::write( $post_id, WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], $before[ $field ] );
		}
		return true;
	}

	/* An empty row and a missing row both mean "no override", and Yoast deletes a row that would become empty. */
	private static function same( $now, $before ) {
		foreach ( array_keys( WPCMCP_SEO_Abilities::MAX_LENGTHS ) as $field ) {
			if ( '' === $before[ $field ] && null === $now[ $field ] ) { $now[ $field ] = ''; }
		}
		return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before );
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

	private static function write( $post_id, $key, $value ) {
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}
		update_post_meta( $post_id, $key, wp_slash( $value ) );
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
			array(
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
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	public static function update_output_schema() {
		$schema = self::get_output_schema();
		$schema['properties']['applied']          = array( 'type' => 'boolean' );
		$schema['properties']['dry_run']          = array( 'type' => 'boolean' );
		$schema['properties']['updated_fields']   = array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array_keys( WPCMCP_SEO_Abilities::MAX_LENGTHS ) ) );
		$schema['properties']['checkpoint_id']    = array( 'type' => 'integer' );
		$schema['properties']['audit_request_id'] = array( 'type' => 'string' );
		$schema['required']                       = array_keys( $schema['properties'] );
		return $schema;
	}
}
