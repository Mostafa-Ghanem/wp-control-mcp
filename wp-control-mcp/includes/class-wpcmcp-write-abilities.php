<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Write_Abilities {
	public static function create_page( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$title = isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : '';
		if ( '' === trim( $title ) ) { return new WP_Error( 'wpcmcp_title_required', __( 'A non-empty page title is required.', 'wp-control-mcp' ), array( 'status'=>400 ) ); }
		$parent_id = isset( $input['parent_id'] ) ? absint( $input['parent_id'] ) : 0;
		$parent_ok = WPCMCP_Page_Support::validate_parent( $parent_id ); if ( is_wp_error( $parent_ok ) ) { return $parent_ok; }
		if ( isset( $input['template'] ) ) { $template_ok=WPCMCP_Page_Support::validate_template($input['template']); if(is_wp_error($template_ok)){return $template_ok;} }
		$postarr=array('post_type'=>'page','post_status'=>'draft','post_title'=>$title,'post_content'=>isset($input['content'])?wp_kses_post($input['content']):'','post_excerpt'=>isset($input['excerpt'])?sanitize_textarea_field($input['excerpt']):'','post_parent'=>$parent_id,'post_author'=>get_current_user_id());
		if(isset($input['slug'])&&''!==trim((string)$input['slug'])){$postarr['post_name']=sanitize_title($input['slug']);}
		$page_id=wp_insert_post($postarr,true);
		if(is_wp_error($page_id)){WPCMCP_Audit::log('wordpress-create-page','create','page',0,array(),array(),'failed',$page_id->get_error_message());return $page_id;}
		if(isset($input['template'])){WPCMCP_Page_Support::set_template($page_id,$input['template']);}
		$page=get_post($page_id);$request_id=WPCMCP_Audit::log('wordpress-create-page','create','page',$page_id,array(),WPCMCP_Page_Support::audit_state($page),'success');
		return array('page'=>WPCMCP_Page_Support::page_details($page),'audit_request_id'=>$request_id);
	}

	public static function update_page( $input = array() ) {
		$input=is_array($input)?$input:array();$page=WPCMCP_Page_Support::load_editable_page($input);if(is_wp_error($page)){return $page;}
		$conflict=WPCMCP_Page_Support::check_modified_conflict($page,$input);if(is_wp_error($conflict)){return $conflict;}
		if ( array_key_exists( 'content', $input ) && metadata_exists( 'post', $page->ID, '_elementor_data' ) ) {
			return new WP_Error( 'wpcmcp_use_elementor_tools', __( 'Use Elementor tools to change content built with Elementor.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		$lock = WPCMCP_Page_Support::lock_conflict( $page->ID );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if('publish'===$page->post_status){
			if(empty($input['confirm_live'])){return new WP_Error('wpcmcp_live_confirmation_required',__('Updating a published page requires confirm_live=true.','wp-control-mcp'),array('status'=>400));}
			if(empty($input['expected_modified_gmt'])){return new WP_Error('wpcmcp_live_version_required',__('Updating a published page requires expected_modified_gmt from a fresh read.','wp-control-mcp'),array('status'=>400));}
		}
		$before=WPCMCP_Page_Support::audit_state($page);$postarr=array('ID'=>$page->ID);$changed=false;
		if(array_key_exists('title',$input)){$postarr['post_title']=sanitize_text_field($input['title']);$changed=true;}
		if(array_key_exists('content',$input)){$postarr['post_content']=wp_kses_post($input['content']);$changed=true;}
		if(array_key_exists('excerpt',$input)){$postarr['post_excerpt']=sanitize_textarea_field($input['excerpt']);$changed=true;}
		if(array_key_exists('slug',$input)){$postarr['post_name']=sanitize_title($input['slug']);$changed=true;}
		if(array_key_exists('parent_id',$input)){$parent_id=absint($input['parent_id']);$parent_ok=WPCMCP_Page_Support::validate_parent($parent_id,$page->ID);if(is_wp_error($parent_ok)){return $parent_ok;}$postarr['post_parent']=$parent_id;$changed=true;}
		$template_changed=array_key_exists('template',$input);if($template_changed){$template_ok=WPCMCP_Page_Support::validate_template($input['template']);if(is_wp_error($template_ok)){return $template_ok;}}
		if(!$changed&&!$template_changed){return new WP_Error('wpcmcp_no_changes',__('No editable fields were supplied.','wp-control-mcp'),array('status'=>400));}
		if($changed){$result=wp_update_post($postarr,true);if(is_wp_error($result)){WPCMCP_Audit::log('wordpress-update-page','update','page',$page->ID,$before,array(),'failed',$result->get_error_message());return $result;}}
		if($template_changed){WPCMCP_Page_Support::set_template($page->ID,$input['template']);}
		$after_page=get_post($page->ID);$request_id=WPCMCP_Audit::log('wordpress-update-page','update','page',$page->ID,$before,WPCMCP_Page_Support::audit_state($after_page),'success');
		return array('page'=>WPCMCP_Page_Support::page_details($after_page),'audit_request_id'=>$request_id);
	}

	public static function publish_page( $input = array() ) {
		$input=is_array($input)?$input:array();
		if(empty($input['confirm'])){return new WP_Error('wpcmcp_confirmation_required',__('Publishing requires confirm=true.','wp-control-mcp'),array('status'=>400));}
		if(empty($input['expected_modified_gmt'])){return new WP_Error('wpcmcp_publish_version_required',__('Publishing requires expected_modified_gmt from a fresh page read.','wp-control-mcp'),array('status'=>400));}
		if(!current_user_can('publish_pages')){return new WP_Error('wpcmcp_publish_forbidden',__('The authenticated service user cannot publish pages.','wp-control-mcp'),array('status'=>403));}
		$page=WPCMCP_Page_Support::load_editable_page($input);if(is_wp_error($page)){return $page;}$conflict=WPCMCP_Page_Support::check_modified_conflict($page,$input);if(is_wp_error($conflict)){return $conflict;}
		$lock = WPCMCP_Page_Support::lock_conflict( $page->ID );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if('publish'===$page->post_status){$request_id=WPCMCP_Audit::log('wordpress-publish-page','publish','page',$page->ID,WPCMCP_Page_Support::audit_state($page),WPCMCP_Page_Support::audit_state($page),'success');return array('page'=>WPCMCP_Page_Support::page_details($page),'audit_request_id'=>$request_id);}
		if(!in_array($page->post_status,array('draft','pending','private'),true)){return new WP_Error('wpcmcp_invalid_publish_state',__('This page status cannot be published by this ability.','wp-control-mcp'),array('status'=>409));}
		$require_preflight = isset( $input['require_preflight'] ) && WPCMCP_Guard::flag( $input, 'require_preflight' );
		$preflight_options = array();
		foreach ( array( 'expected_template', 'expected_sidebar' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$preflight_options[ $key ] = $input[ $key ];
			}
		}
		if ( $require_preflight ) {
			if ( ! metadata_exists( 'post', $page->ID, '_elementor_data' ) ) {
				return new WP_Error( 'wpcmcp_preflight_not_elementor', __( 'Required Elementor preflight is only available for an Elementor page.', 'wp-control-mcp' ), array( 'status' => 409 ) );
			}
			if ( ! isset( $input['expected_elementor_hash'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', (string) $input['expected_elementor_hash'] ) ) {
				return new WP_Error( 'wpcmcp_elementor_hash_required', __( 'Strict publication of an Elementor page requires the elementor_hash from a fresh preview check.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			if ( ! class_exists( 'WPCMCP_Elementor_Document' ) || ! class_exists( 'WPCMCP_Elementor_Preflight' ) ) {
				return new WP_Error( 'wpcmcp_elementor_preflight_unavailable', __( 'Elementor preflight is unavailable, so the page was not published.', 'wp-control-mcp' ), array( 'status' => 503 ) );
			}
			$valid = WPCMCP_Elementor_Preflight::validate_options( $preflight_options );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$state = WPCMCP_Elementor_Document::state( $page->ID );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			$expected_elementor_hash = (string) $input['expected_elementor_hash'];
			if ( WPCMCP_Guard::state_hash( $state ) !== $expected_elementor_hash ) {
				return new WP_Error( 'wpcmcp_elementor_hash_conflict', __( 'The Elementor document changed after it was checked. Run elementor-preview-check again before publishing.', 'wp-control-mcp' ), array( 'status' => 409 ) );
			}
			$preflight = WPCMCP_Elementor_Preflight::check_candidate( $page, $state['elements'], $preflight_options, $state );
			if ( is_wp_error( $preflight ) ) {
				return $preflight;
			}
			if ( 'pass' !== $preflight['status'] ) {
				return WPCMCP_Elementor_Preflight::strict_error( $preflight );
			}
			// Rendering may take several seconds. Recheck page and Elementor versions, permission and lock before changing status.
			$page = WPCMCP_Page_Support::load_editable_page( $input );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			$conflict = WPCMCP_Page_Support::check_modified_conflict( $page, $input );
			if ( is_wp_error( $conflict ) ) {
				return $conflict;
			}
			$lock = WPCMCP_Page_Support::lock_conflict( $page->ID );
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
			if ( ! current_user_can( 'publish_pages' ) ) {
				return new WP_Error( 'wpcmcp_publish_forbidden', __( 'The authenticated service user cannot publish pages.', 'wp-control-mcp' ), array( 'status' => 403 ) );
			}
			$fresh_state = WPCMCP_Elementor_Document::state( $page->ID );
			if ( is_wp_error( $fresh_state ) ) {
				return $fresh_state;
			}
			if ( WPCMCP_Guard::state_hash( $fresh_state ) !== $expected_elementor_hash ) {
				return new WP_Error( 'wpcmcp_elementor_hash_conflict', __( 'The Elementor document changed during preflight. Run elementor-preview-check again before publishing.', 'wp-control-mcp' ), array( 'status' => 409 ) );
			}
		}
		$before = WPCMCP_Page_Support::audit_state( $page );
		try {
			$result = wp_update_post( array( 'ID' => $page->ID, 'post_status' => 'publish' ), true );
		} catch ( Throwable $error ) {
			// Transition hooks of other plugins run after the status is stored. Their messages can hold private details.
			$result = new WP_Error( 'wpcmcp_publish_failed', __( 'A plugin failed while the page was being published. Check actual_status before trying again.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if(is_wp_error($result)){$failed_page=get_post($page->ID);$failed_after=WPCMCP_Page_Support::audit_state($failed_page);$error_data=$result->get_error_data();$error_data=is_array($error_data)?$error_data:array();$error_data['actual_status']=$failed_page?(string)$failed_page->post_status:'';WPCMCP_Audit::log('wordpress-publish-page','publish','page',$page->ID,$before,$failed_after,'failed',$result->get_error_message());return new WP_Error($result->get_error_code(),$result->get_error_message(),$error_data);}
		$after_page=get_post($page->ID);$request_id=WPCMCP_Audit::log('wordpress-publish-page','publish','page',$page->ID,$before,WPCMCP_Page_Support::audit_state($after_page),'success');
		return array('page'=>WPCMCP_Page_Support::page_details($after_page),'audit_request_id'=>$request_id);
	}

	public static function create_page_input_schema(){return array('type'=>'object','properties'=>array('title'=>array('type'=>'string','minLength'=>1,'maxLength'=>500),'content'=>array('type'=>'string','default'=>''),'excerpt'=>array('type'=>'string','default'=>''),'slug'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer','minimum'=>0,'default'=>0),'template'=>array('type'=>'string','default'=>'default')),'required'=>array('title'),'additionalProperties'=>false);}
	public static function update_page_input_schema(){return array('type'=>'object','properties'=>array('page_id'=>array('type'=>'integer','minimum'=>1),'title'=>array('type'=>'string','maxLength'=>500),'content'=>array('type'=>'string'),'excerpt'=>array('type'=>'string'),'slug'=>array('type'=>'string'),'parent_id'=>array('type'=>'integer','minimum'=>0),'template'=>array('type'=>'string'),'confirm_live'=>array('type'=>'boolean','default'=>false),'expected_modified_gmt'=>array('type'=>'string')),'required'=>array('page_id'),'additionalProperties'=>false);}
	public static function publish_page_input_schema(){return array('type'=>'object','properties'=>array('page_id'=>array('type'=>'integer','minimum'=>1),'confirm'=>array('type'=>'boolean'),'expected_modified_gmt'=>array('type'=>'string'),'require_preflight'=>array('type'=>'boolean'),'expected_elementor_hash'=>array('type'=>'string','pattern'=>'^[a-f0-9]{64}$'),'expected_template'=>array('type'=>'string','enum'=>array('default','elementor_theme','elementor_header_footer','elementor_canvas')),'expected_sidebar'=>array('type'=>'string','enum'=>array('default','no-sidebar','left-sidebar','right-sidebar','both-sidebars','narrow-left-sidebar','narrow-right-sidebar'))),'required'=>array('page_id','confirm','expected_modified_gmt'),'additionalProperties'=>false);}
}
