<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Page_Support {
	public static function load_editable_page( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$page_id = isset( $input['page_id'] ) ? absint( $input['page_id'] ) : 0;
		$post    = $page_id ? get_post( $page_id ) : null;
		if ( ! $post || 'page' !== $post->post_type ) {
			return new WP_Error( 'wpcmcp_page_not_found', __( 'Page not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $page_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this page.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $post;
	}

	public static function check_modified_conflict( $page, $input ) {
		if ( empty( $input['expected_modified_gmt'] ) ) { return true; }
		$expected = sanitize_text_field( $input['expected_modified_gmt'] );
		if ( $expected !== (string) $page->post_modified_gmt ) {
			return new WP_Error( 'wpcmcp_edit_conflict', __( 'The page changed since it was read. Fetch it again before writing.', 'wp-control-mcp' ), array( 'status' => 409, 'current_modified_gmt' => (string) $page->post_modified_gmt ) );
		}
		return true;
	}

	public static function lock_conflict( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) { return true; }
		$lock = get_post_meta( $post_id, '_edit_lock', true );
		if ( ! is_string( $lock ) || '' === $lock ) { return true; }
		$parts = explode( ':', $lock );
		if ( 2 !== count( $parts ) || 1 !== preg_match( '/\A[0-9]+\z/', $parts[0] ) || 1 !== preg_match( '/\A[0-9]+\z/', $parts[1] ) ) {
			return true;
		}
		$time = (int) $parts[0];
		$user = (int) $parts[1];
		if ( $time <= 0 || $user <= 0 ) { return true; }
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
		if ( $window <= 0 ) { return true; }
		$now = time();
		if ( $time <= $now - $window ) { return true; }
		$retry_after = max( 1, ( $time + $window ) - $now );
		return new WP_Error(
			'wpcmcp_content_locked',
			__( 'This content is currently being edited in WordPress. Wait until the editor closes and try again.', 'wp-control-mcp' ),
			array(
				'status'      => 409,
				'retry_after' => $retry_after,
			)
		);
	}

	public static function validate_parent( $parent_id, $page_id = 0 ) {
		if ( ! $parent_id ) { return true; }
		if ( $page_id && (int) $parent_id === (int) $page_id ) {
			return new WP_Error( 'wpcmcp_invalid_parent', __( 'A page cannot be its own parent.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$parent = get_post( $parent_id );
		if ( ! $parent || 'page' !== $parent->post_type ) {
			return new WP_Error( 'wpcmcp_parent_not_found', __( 'Parent page not found.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $parent_id ) ) {
			return new WP_Error( 'wpcmcp_parent_forbidden', __( 'You cannot use this parent page.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( $page_id && in_array( (int) $page_id, array_map( 'intval', get_post_ancestors( $parent_id ) ), true ) ) {
			return new WP_Error( 'wpcmcp_parent_cycle', __( 'The selected parent would create a page hierarchy cycle.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return true;
	}

	public static function validate_template( $template ) {
		$template = sanitize_text_field( (string) $template );
		if ( '' === $template || 'default' === $template ) { return true; }
		// File => name. The function of the same name in wp-admin returns name => file and is not loaded in REST requests.
		if ( ! array_key_exists( $template, wp_get_theme()->get_page_templates() ) ) {
			return new WP_Error( 'wpcmcp_invalid_template', __( 'The requested page template is not available on this site.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return true;
	}

	public static function set_template( $page_id, $template ) {
		$template = sanitize_text_field( (string) $template );
		if ( '' === $template || 'default' === $template ) { delete_post_meta( $page_id, '_wp_page_template' ); return; }
		update_post_meta( $page_id, '_wp_page_template', $template );
	}

	public static function audit_state( $post ) {
		if ( ! $post ) { return array(); }
		return array(
			'id' => (int) $post->ID,
			'title' => (string) $post->post_title,
			'status' => (string) $post->post_status,
			'slug' => (string) $post->post_name,
			'parent_id' => (int) $post->post_parent,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'content_hash' => hash( 'sha256', (string) $post->post_content ),
		);
	}

	public static function page_summary( $post ) {
		return array(
			'id' => (int) $post->ID,
			'title' => (string) $post->post_title,
			'status' => (string) $post->post_status,
			'slug' => (string) $post->post_name,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'permalink' => (string) get_permalink( $post ),
			'parent_id' => (int) $post->post_parent,
			'elementor_enabled' => metadata_exists( 'post', $post->ID, '_elementor_data' ),
		);
	}

	public static function page_details( $post ) {
		return array(
			'id' => (int) $post->ID,
			'title' => (string) $post->post_title,
			'content' => (string) $post->post_content,
			'excerpt' => (string) $post->post_excerpt,
			'status' => (string) $post->post_status,
			'slug' => (string) $post->post_name,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'date_gmt' => (string) $post->post_date_gmt,
			'permalink' => (string) get_permalink( $post ),
			'parent_id' => (int) $post->post_parent,
			'author_id' => (int) $post->post_author,
			'template' => (string) get_page_template_slug( $post ),
			'featured_media_id' => (int) get_post_thumbnail_id( $post ),
			'elementor_enabled' => metadata_exists( 'post', $post->ID, '_elementor_data' ),
		);
	}

	public static function plugin_version_by_directory( $directory ) {
		if ( ! function_exists( 'get_plugins' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
		foreach ( get_plugins() as $plugin_file => $data ) {
			if ( 0 === strpos( $plugin_file, trailingslashit( $directory ) ) ) { return isset( $data['Version'] ) ? (string) $data['Version'] : ''; }
		}
		return '';
	}

	public static function page_summary_schema() {
		return array( 'type'=>'object','properties'=>array( 'id'=>array('type'=>'integer'),'title'=>array('type'=>'string'),'status'=>array('type'=>'string'),'slug'=>array('type'=>'string'),'modified_gmt'=>array('type'=>'string'),'permalink'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer'),'elementor_enabled'=>array('type'=>'boolean') ), 'required'=>array('id','title','status','slug','modified_gmt','permalink','parent_id','elementor_enabled'), 'additionalProperties'=>false );
	}

	public static function page_output_schema() {
		return array( 'type'=>'object','properties'=>array( 'id'=>array('type'=>'integer'),'title'=>array('type'=>'string'),'content'=>array('type'=>'string'),'excerpt'=>array('type'=>'string'),'status'=>array('type'=>'string'),'slug'=>array('type'=>'string'),'modified_gmt'=>array('type'=>'string'),'date_gmt'=>array('type'=>'string'),'permalink'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer'),'author_id'=>array('type'=>'integer'),'template'=>array('type'=>'string'),'featured_media_id'=>array('type'=>'integer'),'elementor_enabled'=>array('type'=>'boolean') ), 'required'=>array('id','title','content','excerpt','status','slug','modified_gmt','date_gmt','permalink','parent_id','author_id','template','featured_media_id','elementor_enabled'), 'additionalProperties'=>false );
	}

	public static function write_output_schema() {
		return array( 'type'=>'object','properties'=>array( 'page'=>self::page_output_schema(), 'audit_request_id'=>array('type'=>'string') ), 'required'=>array('page','audit_request_id'),'additionalProperties'=>false );
	}
}
