<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Abilities {
	const CATEGORY = 'grenada-wp-control';

	public static function tool_names() {
		return array(
			'grenada-wp-control/wordpress-get-site-info',
			'grenada-wp-control/wordpress-list-pages',
			'grenada-wp-control/wordpress-get-page',
			'grenada-wp-control/wordpress-get-site-health',
		);
	}

	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Grenada WP Control', 'wp-control-mcp' ),
				'description' => __( 'Read-only WordPress site, page, and health abilities exposed through MCP.', 'wp-control-mcp' ),
			)
		);
	}

	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		self::register( 'grenada-wp-control/wordpress-get-site-info', 'Get WordPress Site Info', 'Return safe site identity and runtime version information.', self::empty_input_schema(), self::site_info_output_schema(), array( __CLASS__, 'get_site_info' ) );
		self::register( 'grenada-wp-control/wordpress-list-pages', 'List WordPress Pages', 'List pages the authenticated service user is allowed to edit, with pagination and optional search/status filters.', self::list_pages_input_schema(), self::list_pages_output_schema(), array( __CLASS__, 'list_pages' ) );
		self::register( 'grenada-wp-control/wordpress-get-page', 'Get WordPress Page', 'Return raw editable data for one WordPress page after a per-page capability check.', self::get_page_input_schema(), self::page_output_schema(), array( __CLASS__, 'get_page' ) );
		self::register( 'grenada-wp-control/wordpress-get-site-health', 'Get WordPress Site Health', 'Return safe MCP readiness and WordPress runtime diagnostics without changing the site.', self::empty_input_schema(), self::site_health_output_schema(), array( __CLASS__, 'get_site_health' ) );
	}

	private static function register( $name, $label, $description, $input_schema, $output_schema, $callback ) {
		wp_register_ability(
			$name,
			array(
				'label'               => __( $label, 'wp-control-mcp' ),
				'description'         => __( $description, 'wp-control-mcp' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $input_schema,
				'output_schema'       => $output_schema,
				'execute_callback'    => $callback,
				'permission_callback' => static function () { return current_user_can( 'edit_pages' ); },
				'meta'                => array(
					'public'      => true,
					'mcp'         => array( 'public' => true ),
					'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
				),
			)
		);
	}

	public static function get_site_info() {
		return array(
			'site_name'         => (string) get_bloginfo( 'name' ),
			'site_description'  => (string) get_bloginfo( 'description' ),
			'site_url'          => (string) site_url( '/' ),
			'home_url'          => (string) home_url( '/' ),
			'wordpress_version' => (string) get_bloginfo( 'version' ),
			'php_version'       => (string) PHP_VERSION,
			'language'          => (string) get_locale(),
			'timezone'          => (string) wp_timezone_string(),
			'is_multisite'      => is_multisite(),
			'https'             => is_ssl(),
			'show_on_front'     => (string) get_option( 'show_on_front', 'posts' ),
			'front_page_id'     => (int) get_option( 'page_on_front', 0 ),
		);
	}

	public static function list_pages( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page = isset( $input['per_page'] ) ? max( 1, min( 100, absint( $input['per_page'] ) ) ) : 20;
		$search   = isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '';
		$status   = isset( $input['status'] ) ? sanitize_key( $input['status'] ) : 'any';
		$orderby  = isset( $input['orderby'] ) ? sanitize_key( $input['orderby'] ) : 'modified';
		$order    = isset( $input['order'] ) ? strtoupper( sanitize_key( $input['order'] ) ) : 'DESC';
		if ( ! in_array( $status, array( 'any', 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) { $status = 'any'; }
		if ( ! in_array( $orderby, array( 'modified', 'date', 'title', 'id' ), true ) ) { $orderby = 'modified'; }
		if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) { $order = 'DESC'; }

		$query = new WP_Query(
			array(
				'post_type' => 'page', 'post_status' => $status, 'posts_per_page' => $per_page,
				'paged' => $page, 's' => $search, 'orderby' => $orderby, 'order' => $order,
				'perm' => 'editable', 'ignore_sticky_posts' => true, 'no_found_rows' => false,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) { $items[] = self::page_summary( $post ); }
		}
		return array( 'items' => $items, 'total' => (int) $query->found_posts, 'total_pages' => (int) $query->max_num_pages, 'page' => $page, 'per_page' => $per_page );
	}

	public static function get_page( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$page_id = isset( $input['page_id'] ) ? absint( $input['page_id'] ) : 0;
		$post    = $page_id ? get_post( $page_id ) : null;
		if ( ! $post || 'page' !== $post->post_type ) { return new WP_Error( 'wpcmcp_page_not_found', __( 'Page not found.', 'wp-control-mcp' ), array( 'status' => 404 ) ); }
		if ( ! current_user_can( 'edit_post', $page_id ) ) { return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this page.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		return array(
			'id' => (int) $post->ID, 'title' => (string) $post->post_title, 'content' => (string) $post->post_content,
			'excerpt' => (string) $post->post_excerpt, 'status' => (string) $post->post_status, 'slug' => (string) $post->post_name,
			'modified_gmt' => (string) $post->post_modified_gmt, 'date_gmt' => (string) $post->post_date_gmt,
			'permalink' => (string) get_permalink( $post ), 'parent_id' => (int) $post->post_parent, 'author_id' => (int) $post->post_author,
			'template' => (string) get_page_template_slug( $post ), 'featured_media_id' => (int) get_post_thumbnail_id( $post ),
			'elementor_enabled' => metadata_exists( 'post', $post->ID, '_elementor_data' ),
		);
	}

	public static function get_site_health() {
		global $wpdb;
		$mcp_adapter_loaded = class_exists( '\\WP\\MCP\\Core\\McpAdapter' );
		$http_transport = class_exists( '\\WP\\MCP\\Transport\\HttpTransport' );
		$abilities_api = function_exists( 'wp_register_ability' );
		$https = is_ssl();
		return array(
			'status' => ( $mcp_adapter_loaded && $http_transport && $abilities_api && $https ) ? 'ready' : 'degraded',
			'plugin_version' => WPCMCP_VERSION, 'wordpress_version' => (string) get_bloginfo( 'version' ), 'php_version' => (string) PHP_VERSION,
			'database_version' => (string) $wpdb->db_version(), 'https' => $https, 'rest_url' => (string) rest_url(),
			'mcp_endpoint' => (string) rest_url( 'wp-control-mcp/mcp' ), 'abilities_api_available' => $abilities_api,
			'mcp_adapter_loaded' => $mcp_adapter_loaded, 'mcp_adapter_version' => self::plugin_version_by_directory( 'mcp-adapter' ),
			'http_transport_available' => $http_transport, 'elementor_active' => defined( 'ELEMENTOR_VERSION' ),
			'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '',
			'elementor_pro_active' => defined( 'ELEMENTOR_PRO_VERSION' ), 'elementor_pro_version' => defined( 'ELEMENTOR_PRO_VERSION' ) ? (string) ELEMENTOR_PRO_VERSION : '',
			'wp_debug' => defined( 'WP_DEBUG' ) && WP_DEBUG, 'wp_debug_display' => defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY,
			'environment_type' => function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production',
			'memory_limit' => (string) ini_get( 'memory_limit' ), 'max_execution_time' => (string) ini_get( 'max_execution_time' ),
			'permalink_structure' => (string) get_option( 'permalink_structure', '' ), 'external_object_cache' => wp_using_ext_object_cache(),
			'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}

	private static function page_summary( $post ) {
		return array( 'id' => (int) $post->ID, 'title' => (string) $post->post_title, 'status' => (string) $post->post_status, 'slug' => (string) $post->post_name, 'modified_gmt' => (string) $post->post_modified_gmt, 'permalink' => (string) get_permalink( $post ), 'parent_id' => (int) $post->post_parent, 'elementor_enabled' => metadata_exists( 'post', $post->ID, '_elementor_data' ) );
	}

	private static function plugin_version_by_directory( $directory ) {
		if ( ! function_exists( 'get_plugins' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
		foreach ( get_plugins() as $plugin_file => $data ) {
			if ( 0 === strpos( $plugin_file, trailingslashit( $directory ) ) ) { return isset( $data['Version'] ) ? (string) $data['Version'] : ''; }
		}
		return '';
	}

	private static function empty_input_schema() { return array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ); }
	private static function get_page_input_schema() { return array( 'type' => 'object', 'properties' => array( 'page_id' => array( 'type' => 'integer', 'minimum' => 1 ) ), 'required' => array( 'page_id' ), 'additionalProperties' => false ); }
	private static function list_pages_input_schema() { return array( 'type' => 'object', 'properties' => array( 'page' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ), 'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ), 'search' => array( 'type' => 'string', 'default' => '' ), 'status' => array( 'type' => 'string', 'enum' => array( 'any', 'publish', 'draft', 'pending', 'private', 'future' ), 'default' => 'any' ), 'orderby' => array( 'type' => 'string', 'enum' => array( 'modified', 'date', 'title', 'id' ), 'default' => 'modified' ), 'order' => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ), 'default' => 'desc' ) ), 'additionalProperties' => false ); }
	private static function site_info_output_schema() { return array( 'type' => 'object', 'properties' => array( 'site_name' => array( 'type' => 'string' ), 'site_description' => array( 'type' => 'string' ), 'site_url' => array( 'type' => 'string' ), 'home_url' => array( 'type' => 'string' ), 'wordpress_version' => array( 'type' => 'string' ), 'php_version' => array( 'type' => 'string' ), 'language' => array( 'type' => 'string' ), 'timezone' => array( 'type' => 'string' ), 'is_multisite' => array( 'type' => 'boolean' ), 'https' => array( 'type' => 'boolean' ), 'show_on_front' => array( 'type' => 'string' ), 'front_page_id' => array( 'type' => 'integer' ) ), 'required' => array( 'site_name','site_description','site_url','home_url','wordpress_version','php_version','language','timezone','is_multisite','https','show_on_front','front_page_id' ), 'additionalProperties' => false ); }
	private static function page_summary_schema() { return array( 'type' => 'object', 'properties' => array( 'id'=>array('type'=>'integer'),'title'=>array('type'=>'string'),'status'=>array('type'=>'string'),'slug'=>array('type'=>'string'),'modified_gmt'=>array('type'=>'string'),'permalink'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer'),'elementor_enabled'=>array('type'=>'boolean') ), 'required' => array('id','title','status','slug','modified_gmt','permalink','parent_id','elementor_enabled'), 'additionalProperties'=>false ); }
	private static function list_pages_output_schema() { return array( 'type'=>'object','properties'=>array('items'=>array('type'=>'array','items'=>self::page_summary_schema()),'total'=>array('type'=>'integer'),'total_pages'=>array('type'=>'integer'),'page'=>array('type'=>'integer'),'per_page'=>array('type'=>'integer')),'required'=>array('items','total','total_pages','page','per_page'),'additionalProperties'=>false ); }
	private static function page_output_schema() { return array( 'type'=>'object','properties'=>array('id'=>array('type'=>'integer'),'title'=>array('type'=>'string'),'content'=>array('type'=>'string'),'excerpt'=>array('type'=>'string'),'status'=>array('type'=>'string'),'slug'=>array('type'=>'string'),'modified_gmt'=>array('type'=>'string'),'date_gmt'=>array('type'=>'string'),'permalink'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer'),'author_id'=>array('type'=>'integer'),'template'=>array('type'=>'string'),'featured_media_id'=>array('type'=>'integer'),'elementor_enabled'=>array('type'=>'boolean')),'required'=>array('id','title','content','excerpt','status','slug','modified_gmt','date_gmt','permalink','parent_id','author_id','template','featured_media_id','elementor_enabled'),'additionalProperties'=>false ); }
	private static function site_health_output_schema() {
		$string_fields = array('status','plugin_version','wordpress_version','php_version','database_version','rest_url','mcp_endpoint','mcp_adapter_version','elementor_version','elementor_pro_version','environment_type','memory_limit','max_execution_time','permalink_structure');
		$boolean_fields = array('https','abilities_api_available','mcp_adapter_loaded','http_transport_available','elementor_active','elementor_pro_active','wp_debug','wp_debug_display','external_object_cache','wp_cron_disabled');
		$properties = array(); foreach ( $string_fields as $field ) { $properties[$field] = array('type'=>'string'); } foreach ( $boolean_fields as $field ) { $properties[$field] = array('type'=>'boolean'); }
		return array('type'=>'object','properties'=>$properties,'required'=>array_merge($string_fields,$boolean_fields),'additionalProperties'=>false);
	}
}
