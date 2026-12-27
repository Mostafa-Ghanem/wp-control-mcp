<?php
/**
 * V03: Checkpoint metadata contract. Describes every checkpoint post type and attaches optional
 * checkpoint metadata to ability results and write errors that carry checkpoint_id.
 * Task: docs/tasks/V03.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Checkpoint_Info {
	const PREFIX = 'grenada-wp-control/';

	/* Content state keys required by WPCMCP_Rollback for a restorable content checkpoint. */
	const CONTENT_STATE_KEYS = array( 'id', 'post_type', 'title', 'content', 'excerpt', 'slug', 'status', 'date_gmt', 'parent_id', 'template', 'featured_media_id', 'terms' );

	public static function abilities() {
		return array();
	}

	public static function boot() {
		remove_filter( 'wp_register_ability_args', array( __CLASS__, 'filter_ability_args' ), 20 );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'filter_ability_args' ), 20, 2 );
	}

	public static function filter_ability_args( $args, $name ) {
		if ( ! is_string( $name ) || 0 !== strpos( $name, self::PREFIX ) || ! is_array( $args ) ) {
			return $args;
		}
		if ( ! isset( $args['output_schema'] ) || ! is_array( $args['output_schema'] ) ) {
			return $args;
		}
		if ( ! isset( $args['output_schema']['properties'] ) || ! is_array( $args['output_schema']['properties'] ) || ! array_key_exists( 'checkpoint_id', $args['output_schema']['properties'] ) ) {
			return $args;
		}
		if ( ! isset( $args['execute_callback'] ) || ! is_callable( $args['execute_callback'] ) ) {
			return $args;
		}

		// Optional output field only: never add to required, so dry runs (checkpoint_id 0) and /mcp contracts stay intact.
		$args['output_schema']['properties']['checkpoint'] = self::checkpoint_schema();

		$original                 = $args['execute_callback'];
		$args['execute_callback'] = static function () use ( $original ) {
			$result = call_user_func_array( $original, func_get_args() );
			return self::attach_checkpoint( $result );
		};

		return $args;
	}

	/**
	 * Describe any checkpoint post by ID across all six checkpoint post types.
	 * Never returns saved content, code, elements, SEO values, or redirect URLs.
	 *
	 * @param int $checkpoint_id Checkpoint post ID.
	 * @return array{id:int,resource_type:?string,resource_id:?string,restorable:bool}
	 */
	public static function describe( $checkpoint_id ) {
		$id      = absint( $checkpoint_id );
		$default = array(
			'id'            => $id,
			'resource_type' => null,
			'resource_id'   => null,
			'restorable'    => false,
		);
		if ( $id <= 0 ) {
			return $default;
		}
		$post = get_post( $id );
		if ( ! $post || 'private' !== $post->post_status ) {
			return $default;
		}

		switch ( (string) $post->post_type ) {
			case 'wpcmcp_state_cp':
				$payload = self::decode_object( get_post_meta( $id, '_wpcmcp_state', true ), array( 'created_at', 'resource_type', 'resource_id', 'ability' ) );
				if ( null === $payload || ! isset( $payload['state'] ) || ! is_array( $payload['state'] ) ) {
					return $default;
				}
				$resource_type = self::text( $payload, 'resource_type' );
				$resource_id   = self::text( $payload, 'resource_id' );
				if ( '' === $resource_type || '' === $resource_id ) {
					return $default;
				}
				$restorable = self::state_payload_restorable( $resource_type, $resource_id, $payload['state'] ) && self::has_complete_restorer( $resource_type );
				return array(
					'id'            => $id,
					'resource_type' => $resource_type,
					'resource_id'   => $resource_id,
					'restorable'    => $restorable,
				);

			case 'wpcmcp_content_cp':
				$stored_type = self::meta_text( $id, '_wpcmcp_content_resource_type' );
				$stored_id   = (int) get_post_meta( $id, '_wpcmcp_content_resource_id', true );
				$payload     = self::decode_object( get_post_meta( $id, '_wpcmcp_content_snapshot', true ), array( 'created_at', 'resource_type', 'resource_id', 'ability_name' ) );
				if ( null === $stored_type || $stored_id <= 0 || null === $payload || empty( $payload['state'] ) || ! is_array( $payload['state'] ) ) {
					return $default;
				}
				if ( (string) $payload['resource_type'] !== $stored_type || absint( $payload['resource_id'] ) !== $stored_id ) {
					return $default;
				}
				$valid_state = in_array( $stored_type, array( 'page', 'media' ), true ) && ( 'page' !== $stored_type || ! empty( $payload['state']['status'] ) );
				return array(
					'id'            => $id,
					'resource_type' => $stored_type,
					'resource_id'   => (string) $stored_id,
					'restorable'    => $valid_state && self::has_complete_restorer( $stored_type ),
				);

			case 'wpcmcp_checkpoint':
				$stored_id = (int) get_post_meta( $id, '_wpcmcp_page_id', true );
				$payload   = self::decode_object( get_post_meta( $id, '_wpcmcp_snapshot', true ), array( 'created_at', 'page_id', 'ability_name' ) );
				if ( $stored_id <= 0 || null === $payload || ! isset( $payload['elements'] ) || ! is_array( $payload['elements'] ) ) {
					return $default;
				}
				if ( absint( $payload['page_id'] ) !== $stored_id ) {
					return $default;
				}
				return array(
					'id'            => $id,
					'resource_type' => 'elementor',
					'resource_id'   => (string) $stored_id,
					'restorable'    => self::has_complete_restorer( 'elementor' ),
				);

			case 'wpcmcp_code_cp':
				$resource_type = self::meta_text( $id, '_wpcmcp_resource_type' );
				$resource_id   = self::meta_text( $id, '_wpcmcp_resource_id' );
				$sha256        = self::meta_text( $id, '_wpcmcp_sha256' );
				if ( null === $resource_type || null === $resource_id || null === $sha256 ) {
					return $default;
				}
				return array(
					'id'            => $id,
					'resource_type' => $resource_type,
					'resource_id'   => $resource_id,
					'restorable'    => false,
				);

			case 'wpcmcp_seo_ckpt':
				$payload = self::decode_object( get_post_meta( $id, '_wpcmcp_snapshot', true ), array( 'created_at', 'page_id' ) );
				if ( null === $payload || ! isset( $payload['values'] ) || ! is_array( $payload['values'] ) ) {
					return $default;
				}
				return array(
					'id'            => $id,
					'resource_type' => 'seo',
					'resource_id'   => self::text( $payload, 'page_id' ),
					'restorable'    => false,
				);

			case 'wpcmcp_redir_cp':
				$payload = self::decode_object( get_post_meta( $id, '_wpcmcp_snapshot', true ), array( 'created_at', 'ability_name' ) );
				if ( null === $payload || ! isset( $payload['proposed_url'] ) ) {
					return $default;
				}
				return array(
					'id'            => $id,
					'resource_type' => 'redirect',
					'resource_id'   => null,
					'restorable'    => false,
				);
		}

		return $default;
	}

	private static function attach_checkpoint( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['checkpoint_id'] ) && is_numeric( $data['checkpoint_id'] ) && (int) $data['checkpoint_id'] > 0 ) {
				$data['checkpoint'] = self::describe( (int) $data['checkpoint_id'] );
				if ( method_exists( $result, 'add_data' ) ) {
					$result->add_data( $data );
					return $result;
				}
				return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
			}
			return $result;
		}
		if ( is_array( $result ) && isset( $result['checkpoint_id'] ) && is_numeric( $result['checkpoint_id'] ) && (int) $result['checkpoint_id'] > 0 ) {
			$result['checkpoint'] = self::describe( (int) $result['checkpoint_id'] );
		}
		return $result;
	}

	private static function checkpoint_schema() {
		return array(
			'type'                 => 'object',
			'description'          => 'Metadata describing how to undo this write with checkpoint-restore.',
			'properties'           => array(
				'id'            => array( 'type' => 'integer' ),
				'resource_type' => array( 'type' => array( 'string', 'null' ) ),
				'resource_id'   => array( 'type' => array( 'string', 'null' ) ),
				'restorable'    => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'id', 'resource_type', 'resource_id', 'restorable' ),
			'additionalProperties' => false,
		);
	}

	private static function has_complete_restorer( $resource_type ) {
		if ( ! is_string( $resource_type ) || '' === $resource_type || 'external' === $resource_type ) {
			return false;
		}
		try {
			$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
		} catch ( Throwable $error ) {
			return false; // The write is already done. A broken restorer of another module must not hide its result.
		}
		if ( ! is_array( $restorers ) || ! isset( $restorers[ $resource_type ] ) || ! is_array( $restorers[ $resource_type ] ) ) {
			return false;
		}
		foreach ( array( 'read', 'restore', 'same' ) as $key ) {
			if ( ! isset( $restorers[ $resource_type ][ $key ] ) || ! is_callable( $restorers[ $resource_type ][ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function state_payload_restorable( $resource_type, $resource_id, $state ) {
		if ( 'external' === $resource_type ) {
			return false;
		}
		$known = in_array( $resource_type, array( 'content', 'menu', 'page', 'media', 'elementor' ), true );
		if ( $known && 1 !== preg_match( '/\A[1-9][0-9]*\z/', (string) $resource_id ) ) {
			return false;
		}
		if ( 'content' === $resource_type ) {
			$content = isset( $state['content_state'] ) && is_array( $state['content_state'] ) ? $state['content_state'] : $state;
			foreach ( self::CONTENT_STATE_KEYS as $key ) {
				if ( ! is_array( $content ) || ! isset( $content[ $key ] ) ) {
					return false;
				}
			}
			return is_array( $content['terms'] ) && '' !== $content['status'] && (int) $content['id'] === absint( $resource_id );
		}
		if ( 'menu' === $resource_type ) {
			return isset( $state['menu'], $state['items'] ) && is_array( $state['menu'] ) && is_array( $state['items'] ) && isset( $state['menu']['id'] ) && (int) $state['menu']['id'] === absint( $resource_id );
		}
		if ( 'page' === $resource_type ) {
			return ! empty( $state['status'] );
		}
		return true;
	}

	private static function decode_object( $raw, $required ) {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) || array() === $data || isset( $data[0] ) ) {
			return null;
		}
		foreach ( $required as $key ) {
			if ( null === self::text( $data, $key ) ) {
				return null;
			}
		}
		return $data;
	}

	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : null;
	}

	private static function meta_text( $post_id, $key ) {
		$value = get_post_meta( $post_id, $key, true );
		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
