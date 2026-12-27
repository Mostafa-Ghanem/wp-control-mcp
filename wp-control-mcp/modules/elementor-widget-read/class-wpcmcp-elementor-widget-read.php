<?php
defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Widget_Read {
	public static function abilities() {
		return array(
			array(
				'name'          => 'elementor-get-widget',
				'label'         => 'Get One Elementor Widget',
				'description'   => 'Read one Elementor widget by post_id and widget_id, with its settings, parent context and document version hash. Supports pages and elementor_library templates without returning the full tree.',
				'mode'          => 'read',
				'capability'    => 'edit_pages',
				'callback'      => array( 'WPCMCP_Elementor_Read_Abilities', 'get_widget' ),
				'input_schema'  => array(
					'type' => 'object',
					'properties' => array(
						'post_id'   => array( 'type' => 'integer', 'minimum' => 1 ),
						'widget_id' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
					),
					'required' => array( 'post_id', 'widget_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type' => 'object',
					'properties' => array(
						'id'             => array( 'type' => 'string' ),
						'elType'         => array( 'type' => 'string' ),
						'widgetType'     => array( 'type' => 'string' ),
						'settings'       => array( 'type' => 'object', 'additionalProperties' => true ),
						'parent_id'      => array( 'type' => 'string' ),
						'parent_path'    => array( 'type' => 'string' ),
						'parent_context' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
						'modified_gmt'   => array( 'type' => 'string' ),
						'state_hash'     => array( 'type' => 'string' ),
					),
					'required' => array( 'id', 'elType', 'widgetType', 'settings', 'parent_id', 'parent_path', 'parent_context', 'modified_gmt', 'state_hash' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'elementor', 'widget', 'template', 'single widget' ),
				'idempotent'    => true,
			),
		);
	}
}
