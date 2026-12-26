<?php
/** T01: read Elementor Pro Theme Builder site parts and their active conditions. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Theme_Builder {
	const CAPABILITY = 'edit_posts';
	const TEMPLATE_TYPES = array( 'header', 'footer', 'single', 'archive' );

	public static function abilities() {
		return array(
			array(
				'name'          => 'site-part-list',
				'label'         => 'List Theme Builder Site Parts',
				'description'   => 'Lists Elementor Pro header, footer, single and archive templates with their type, status and display conditions. When Elementor can resolve the current request, each item says whether it wins for its type. Identical published conditions are reported as conflicts.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_site_parts' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'url' => array( 'type' => 'string', 'description' => 'Optional URL. Winner status is reported only when this matches the current WordPress request, which Elementor can evaluate.' ),
					),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => self::list_output_schema(),
				'keywords'      => array( 'elementor', 'theme', 'template', 'header', 'footer', 'archive', 'conditions' ),
				'idempotent'    => true,
			),
		);
	}

	public static function list_site_parts( $input = array() ) {
		$manager = self::conditions_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}

		try {
			$posts = get_posts(
				array(
					'post_type'      => 'elementor_library',
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_theme_builder_unavailable', 'Elementor Pro templates could not be read.', 500 );
		}
		if ( ! is_array( $posts ) ) {
			return self::error( 'wpcmcp_theme_builder_unavailable', 'Elementor Pro templates could not be read.', 500 );
		}

		$input          = is_array( $input ) ? $input : array();
		$requested_url  = isset( $input['url'] ) && is_string( $input['url'] ) && '' !== trim( $input['url'] ) ? trim( $input['url'] ) : '';
		$url_is_current = '' === $requested_url || self::same_url( $requested_url, self::current_url() );
		$winner_ids     = $url_is_current ? self::winner_ids( $manager ) : array();
		$items          = array();

		foreach ( $posts as $post ) {
			if ( ! is_object( $post ) || ! isset( $post->ID ) ) {
				continue;
			}
			$id = (int) $post->ID;
			if ( $id < 1 || 'trash' === (string) ( $post->post_status ?? '' ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}

			$type = get_post_meta( $id, '_elementor_template_type', true );
			if ( ! is_string( $type ) || ! in_array( $type, self::TEMPLATE_TYPES, true ) ) {
				continue;
			}
			$conditions = get_post_meta( $id, '_elementor_conditions', true );
			if ( ! is_array( $conditions ) ) {
				$conditions = array();
			}

			$winner = null;
			if ( $url_is_current && array_key_exists( $type, $winner_ids ) && is_array( $winner_ids[ $type ] ) ) {
				$winner = in_array( $id, $winner_ids[ $type ], true );
			}

			$items[] = array(
				'id'         => $id,
				'title'      => (string) ( $post->post_title ?? '' ),
				'type'       => $type,
				'status'     => (string) ( $post->post_status ?? '' ),
				'conditions' => $conditions,
				'winner'     => $winner,
			);
		}

		return array(
			'items'      => $items,
			'warnings'   => self::condition_conflicts( $items ),
			'winner_url' => '' !== $requested_url ? $requested_url : self::current_url(),
		);
	}

	private static function conditions_manager() {
		$class = 'ElementorPro\\Modules\\ThemeBuilder\\Module';
		if ( ! class_exists( $class ) || ! is_callable( array( $class, 'instance' ) ) ) {
			return self::error( 'wpcmcp_elementor_pro_inactive', 'Elementor Pro Theme Builder is not available.', 400 );
		}

		try {
			$module = call_user_func( array( $class, 'instance' ) );
			if ( ! is_object( $module ) || ! is_callable( array( $module, 'get_conditions_manager' ) ) ) {
				return self::error( 'wpcmcp_elementor_pro_inactive', 'Elementor Pro Theme Builder is not available.', 400 );
			}
			return $module->get_conditions_manager();
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_elementor_pro_inactive', 'Elementor Pro Theme Builder is not available.', 400 );
		}
	}

	private static function winner_ids( $manager ) {
		if ( ! is_object( $manager ) || ! is_callable( array( $manager, 'get_documents_for_location' ) ) ) {
			return array();
		}
		$winners = array();
		foreach ( self::TEMPLATE_TYPES as $type ) {
			try {
				$documents = $manager->get_documents_for_location( $type );
			} catch ( Throwable $e ) {
				$winners[ $type ] = null;
				continue;
			}
			$winners[ $type ] = self::ids_from_documents( $documents );
		}
		return $winners;
	}

	private static function ids_from_documents( $documents ) {
		if ( is_wp_error( $documents ) || false === $documents || null === $documents ) {
			return null;
		}
		if ( is_object( $documents ) && isset( $documents->posts ) && is_array( $documents->posts ) ) {
			$documents = $documents->posts;
		} elseif ( is_object( $documents ) && isset( $documents->ID ) ) {
			$documents = array( $documents );
		}
		if ( ! is_array( $documents ) ) {
			return null;
		}

		$ids = array();
		foreach ( $documents as $document ) {
			if ( is_int( $document ) || ( is_string( $document ) && ctype_digit( $document ) ) ) {
				$id = (int) $document;
			} elseif ( is_object( $document ) && isset( $document->ID ) ) {
				$id = (int) $document->ID;
			} elseif ( is_array( $document ) && isset( $document['ID'] ) ) {
				$id = (int) $document['ID'];
			} else {
				continue;
			}
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private static function condition_conflicts( $items ) {
		$groups = array();
		foreach ( $items as $item ) {
			if ( 'publish' !== $item['status'] || empty( $item['conditions'] ) ) {
				continue;
			}
			$signature = serialize( self::canonicalize( $item['conditions'] ) );
			$key       = $item['type'] . ':' . hash( 'sha256', $signature );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'type' => $item['type'], 'template_ids' => array() );
			}
			$groups[ $key ]['template_ids'][] = $item['id'];
		}

		$warnings = array();
		foreach ( $groups as $group ) {
			if ( count( $group['template_ids'] ) < 2 ) {
				continue;
			}
			$warnings[] = array(
				'type'         => 'same_conditions',
				'template_type'=> $group['type'],
				'template_ids' => $group['template_ids'],
				'message'      => 'Multiple published templates of this type have the same display conditions.',
			);
		}
		return $warnings;
	}

	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$keys    = array_keys( $value );
		$is_list = array() === $keys || $keys === range( 0, count( $keys ) - 1 );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}
		return $value;
	}

	private static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? trim( (string) $_SERVER['HTTP_HOST'] ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( '' === $host || '' === $uri || false !== strpos( $host, "\n" ) || false !== strpos( $host, "\r" ) ) {
			return null;
		}
		$https = isset( $_SERVER['HTTPS'] ) && '' !== $_SERVER['HTTPS'] && 'off' !== strtolower( (string) $_SERVER['HTTPS'] );
		return ( $https ? 'https://' : 'http://' ) . $host . $uri;
	}

	private static function same_url( $requested, $current ) {
		if ( ! is_string( $current ) || '' === $current ) {
			return false;
		}
		return rtrim( $requested, '/' ) === rtrim( $current, '/' );
	}

	private static function list_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'items' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'         => array( 'type' => 'integer' ),
							'title'      => array( 'type' => 'string' ),
							'type'       => array( 'type' => 'string' ),
							'status'     => array( 'type' => 'string' ),
							'conditions' => array( 'type' => 'array' ),
							'winner'     => array( 'type' => array( 'boolean', 'null' ) ),
						),
						'required'             => array( 'id', 'title', 'type', 'status', 'conditions', 'winner' ),
						'additionalProperties' => false,
					),
				),
				'warnings' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'type'          => array( 'type' => 'string' ),
							'template_type' => array( 'type' => 'string' ),
							'template_ids'  => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
							'message'       => array( 'type' => 'string' ),
						),
						'required'             => array( 'type', 'template_type', 'template_ids', 'message' ),
						'additionalProperties' => false,
					),
				),
				'winner_url' => array( 'type' => array( 'string', 'null' ) ),
			),
			'required'             => array( 'items', 'warnings', 'winner_url' ),
			'additionalProperties' => false,
		);
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => $status ) );
	}
}
