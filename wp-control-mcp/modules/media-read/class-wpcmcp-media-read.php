<?php
defined( 'ABSPATH' ) || exit;

final class WPCMCP_Media_Read {
	public static function abilities() {
		return array(
			array(
				'name'          => 'media-list',
				'label'         => 'List Media',
				'description'   => 'List media attachments with bounded pagination and optional MIME type and title/content search filters. Each item includes its URL, MIME type and alt text, with dimensions and file size when WordPress has them.',
				'mode'          => 'read',
				'capability'    => 'upload_files',
				'callback'      => array( __CLASS__, 'list_media' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'media', 'attachment', 'image', 'file' ),
				'idempotent'    => true,
			),
		);
	}

	public static function list_media( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 100, max( 1, absint( $input['per_page'] ) ) ) : 50;
		$mime     = isset( $input['mime_type'] ) && is_string( $input['mime_type'] ) ? strtolower( substr( sanitize_text_field( $input['mime_type'] ), 0, 100 ) ) : '';
		$search   = isset( $input['search'] ) && is_string( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '';
		// Characters, not bytes: half an Arabic letter would make the query invalid.
		$search   = preg_match( '/\A.{0,200}/us', $search, $part ) ? $part[0] : '';
		$query    = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => $per_page + 1,
			'offset'                 => ( $page - 1 ) * $per_page,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => false,
		);
		if ( '' !== $mime ) { $query['post_mime_type'] = '/*' === substr( $mime, -2 ) ? substr( $mime, 0, -2 ) : $mime; }
		if ( '' !== $search ) { $query['s'] = $search; }

		try {
			$posts = get_posts( $query );
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_media_list_failed', __( 'Media attachments could not be listed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( ! is_array( $posts ) ) {
			return new WP_Error( 'wpcmcp_media_list_failed', __( 'Media attachments could not be listed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		// WordPress applies post_mime_type in the query. Keep this check for runtimes with a custom get_posts filter.
		if ( '' !== $mime ) {
			$posts = array_values(
				array_filter(
					$posts,
					static function ( $post ) use ( $mime ) {
						$actual = is_object( $post ) && isset( $post->ID ) ? strtolower( (string) get_post_mime_type( $post->ID ) ) : '';
						if ( ! is_object( $post ) || 'attachment' !== (string) $post->post_type ) { return false; }
						if ( $mime === $actual ) { return true; }
						$prefix = false !== strpos( $mime, '/' ) && '/*' === substr( $mime, -2 ) ? substr( $mime, 0, -2 ) : $mime;
						return ( false === strpos( $mime, '/' ) || '/*' === substr( $mime, -2 ) ) && 0 === strpos( $actual, $prefix . '/' );
					}
				)
			);
		}
		$has_more = count( $posts ) > $per_page;
		$items    = array();
		foreach ( array_slice( $posts, 0, $per_page ) as $post ) {
			if ( ! is_object( $post ) || ! isset( $post->ID ) || 'attachment' !== (string) $post->post_type ) { continue; }
			$item = array(
				'id'        => (int) $post->ID,
				'title'     => (string) $post->post_title,
				'url'       => (string) wp_get_attachment_url( $post->ID ),
				'mime_type' => (string) get_post_mime_type( $post->ID ),
				'alt_text'  => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			);
			$metadata = wp_get_attachment_metadata( $post->ID );
			if ( is_array( $metadata ) ) {
				if ( isset( $metadata['width'] ) && is_numeric( $metadata['width'] ) ) { $item['width'] = max( 0, (int) $metadata['width'] ); }
				if ( isset( $metadata['height'] ) && is_numeric( $metadata['height'] ) ) { $item['height'] = max( 0, (int) $metadata['height'] ); }
				if ( isset( $metadata['filesize'] ) && is_numeric( $metadata['filesize'] ) ) { $item['filesize'] = max( 0, (int) $metadata['filesize'] ); }
			}
			if ( ! isset( $item['filesize'] ) && function_exists( 'get_attached_file' ) ) {
				$file = get_attached_file( $post->ID );
				if ( is_string( $file ) && '' !== $file && is_file( $file ) ) {
					$size = filesize( $file );
					if ( false !== $size ) { $item['filesize'] = (int) $size; }
				}
			}
			$items[] = $item;
		}
		return array( 'items' => $items, 'page' => $page, 'per_page' => $per_page, 'has_more' => $has_more );
	}

	private static function input_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'mime_type' => array( 'type' => 'string', 'maxLength' => 100 ),
				'search'    => array( 'type' => 'string', 'maxLength' => 200 ),
				'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
			),
			'additionalProperties' => false,
		);
	}

	private static function output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'items'    => array( 'type' => 'array', 'items' => self::item_schema() ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			),
			'required' => array( 'items', 'page', 'per_page', 'has_more' ),
			'additionalProperties' => false,
		);
	}

	private static function item_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'id'        => array( 'type' => 'integer' ),
				'title'     => array( 'type' => 'string' ),
				'url'       => array( 'type' => 'string' ),
				'mime_type' => array( 'type' => 'string' ),
				'alt_text'  => array( 'type' => 'string' ),
				'width'     => array( 'type' => 'integer' ),
				'height'    => array( 'type' => 'integer' ),
				'filesize'  => array( 'type' => 'integer' ),
			),
			'required' => array( 'id', 'title', 'url', 'mime_type', 'alt_text' ),
			'additionalProperties' => false,
		);
	}
}
