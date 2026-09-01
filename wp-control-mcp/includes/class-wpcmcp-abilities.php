<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Abilities {
	const CATEGORY = 'grenada-wp-control';

	public static function tool_names() {
		return array(
			'grenada-wp-control/wordpress-get-site-info','grenada-wp-control/wordpress-list-pages','grenada-wp-control/wordpress-get-page','grenada-wp-control/wordpress-get-site-health',
			'grenada-wp-control/wordpress-create-page','grenada-wp-control/wordpress-update-page','grenada-wp-control/wordpress-publish-page',
			'grenada-wp-control/elementor-get-page-structure','grenada-wp-control/elementor-get-widget-tree','grenada-wp-control/elementor-get-site-settings',
			'grenada-wp-control/elementor-update-widget','grenada-wp-control/elementor-regenerate-css','grenada-wp-control/elementor-clear-cache',
		);
	}

	public static function register_category() {
		if(!function_exists('wp_register_ability_category')){return;}
		wp_register_ability_category(self::CATEGORY,array('label'=>__('Grenada WP Control','wp-control-mcp'),'description'=>__('Safe WordPress site, page, health, controlled page-write, and guarded Elementor abilities exposed through MCP.','wp-control-mcp')));
	}

	public static function register_abilities() {
		if(!function_exists('wp_register_ability')){return;}
		self::register('grenada-wp-control/wordpress-get-site-info','Get WordPress Site Info','Return safe site identity and runtime version information.',WPCMCP_Read_Abilities::empty_input_schema(),WPCMCP_Read_Abilities::site_info_output_schema(),array('WPCMCP_Read_Abilities','get_site_info'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/wordpress-list-pages','List WordPress Pages','List pages the authenticated service user is allowed to edit, with pagination and optional filters.',WPCMCP_Read_Abilities::list_pages_input_schema(),WPCMCP_Read_Abilities::list_pages_output_schema(),array('WPCMCP_Read_Abilities','list_pages'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/wordpress-get-page','Get WordPress Page','Return raw editable data for one WordPress page after a per-page capability check.',WPCMCP_Read_Abilities::get_page_input_schema(),WPCMCP_Page_Support::page_output_schema(),array('WPCMCP_Read_Abilities','get_page'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/wordpress-get-site-health','Get WordPress Site Health','Return safe MCP readiness and WordPress runtime diagnostics without changing the site.',WPCMCP_Read_Abilities::empty_input_schema(),WPCMCP_Read_Abilities::site_health_output_schema(),array('WPCMCP_Read_Abilities','get_site_health'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/wordpress-create-page','Create WordPress Draft Page','Create a new WordPress page as draft only. Publishing is intentionally separated.',WPCMCP_Write_Abilities::create_page_input_schema(),WPCMCP_Page_Support::write_output_schema(),array('WPCMCP_Write_Abilities','create_page'),array('readonly'=>false,'destructive'=>false,'idempotent'=>false));
		self::register('grenada-wp-control/wordpress-update-page','Update WordPress Page','Update editable page fields without changing publication status. Published pages require explicit live confirmation.',WPCMCP_Write_Abilities::update_page_input_schema(),WPCMCP_Page_Support::write_output_schema(),array('WPCMCP_Write_Abilities','update_page'),array('readonly'=>false,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/wordpress-publish-page','Publish WordPress Page','Publish one existing page only with explicit confirmation, publish permission, and a fresh modified timestamp.',WPCMCP_Write_Abilities::publish_page_input_schema(),WPCMCP_Page_Support::write_output_schema(),array('WPCMCP_Write_Abilities','publish_page'),array('readonly'=>false,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-get-page-structure','Get Elementor Page Structure','Return a normalized, redacted Elementor element tree for an editable page without changing content.',WPCMCP_Elementor_Support::page_input_schema(),WPCMCP_Elementor_Support::page_structure_output_schema(),array('WPCMCP_Elementor_Read_Abilities','get_page_structure'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-get-widget-tree','Get Elementor Widget Tree','Return a flattened, redacted widget and atomic-element tree with parent, depth, path, responsive settings, and global references.',WPCMCP_Elementor_Support::page_input_schema(),WPCMCP_Elementor_Support::widget_tree_output_schema(),array('WPCMCP_Elementor_Read_Abilities','get_widget_tree'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-get-site-settings','Get Elementor Site Settings','Return redacted settings from the active Elementor Kit, including responsive keys and global references.',WPCMCP_Read_Abilities::empty_input_schema(),WPCMCP_Elementor_Support::site_settings_output_schema(),array('WPCMCP_Elementor_Read_Abilities','get_site_settings'),array('readonly'=>true,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-update-widget','Update Elementor Widget','Patch settings on one exact Elementor widget. Requires fresh version data, guarded live confirmation, checkpoint, verification, CSS regeneration, audit, and automatic rollback on failure.',WPCMCP_Elementor_Write_Abilities::update_widget_input_schema(),WPCMCP_Elementor_Write_Abilities::update_widget_output_schema(),array('WPCMCP_Elementor_Write_Abilities','update_widget'),array('readonly'=>false,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-regenerate-css','Regenerate Elementor Page CSS','Regenerate Elementor CSS for one editable Elementor page only.',WPCMCP_Elementor_Support::page_input_schema(),WPCMCP_Elementor_Write_Abilities::maintenance_output_schema(),array('WPCMCP_Elementor_Write_Abilities','regenerate_css'),array('readonly'=>false,'destructive'=>false,'idempotent'=>true));
		self::register('grenada-wp-control/elementor-clear-cache','Clear Elementor Page Cache','Clear safe page-scoped Elementor generated CSS and element cache for one editable Elementor page.',WPCMCP_Elementor_Support::page_input_schema(),WPCMCP_Elementor_Write_Abilities::maintenance_output_schema(),array('WPCMCP_Elementor_Write_Abilities','clear_cache'),array('readonly'=>false,'destructive'=>false,'idempotent'=>true));
	}

	private static function register($name,$label,$description,$input_schema,$output_schema,$callback,$annotations){
		wp_register_ability($name,array('label'=>__($label,'wp-control-mcp'),'description'=>__($description,'wp-control-mcp'),'category'=>self::CATEGORY,'input_schema'=>$input_schema,'output_schema'=>$output_schema,'execute_callback'=>$callback,'permission_callback'=>static function(){return current_user_can('edit_pages');},'meta'=>array('public'=>true,'mcp'=>array('public'=>true),'annotations'=>$annotations)));
	}
}
