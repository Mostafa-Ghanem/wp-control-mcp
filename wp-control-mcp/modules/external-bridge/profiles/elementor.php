<?php
/**
 * Elementor 4.4.4 MCP abilities. Writes are enabled only when they can be restored.
 * The V4 names and shapes come from the 4.4.4 source and were not yet seen on a site.
 */

defined( 'ABSPATH' ) || exit;

// The two native V4 writes: draft pages and templates only, restored through the elementor-document module.
$write = static function ( $note, $check, $verify ) {
	return array(
		'mode'        => 'write',
		'note'        => $note,
		'reversible'  => true,
		'resource'    => array( 'WPCMCP_External_Elementor', 'resource' ),
		'targets'     => array( 'WPCMCP_External_Elementor', 'targets' ),
		'state'       => array( 'WPCMCP_External_Elementor', 'state' ),
		'restore'     => array( 'WPCMCP_External_Elementor', 'restore' ),
		'pre_execute' => array( 'WPCMCP_External_Elementor', $check ),
		'verify'      => array( 'WPCMCP_External_Elementor', $verify ),
	);
};

return array(
	'elementor/list-widget-schemas' => array(
		'mode' => 'read',
		'note' => 'List the element types that the native Elementor writes accept.',
	),
	'elementor/get-widget-schemas'  => array(
		'mode' => 'read',
		'note' => 'Get the settings schema of element types.',
	),
	'elementor/build-composition'   => $write( 'Add V4 elements to a draft page or template from an XML structure. No custom HTML, shortcode, script or form elements. The native dry_run is refused.', 'check_build', 'verify_build' ),
	'elementor/manage-elements'     => $write( 'Update, delete, move or duplicate elements of a draft page or template. If one operation fails, none is kept.', 'check_manage', 'verify_manage' ),
	'elementor/manage-site-parts' => array(
		'mode'    => 'write',
		'note'    => 'Updates display conditions for existing Elementor Pro headers, footers, single and archive templates. The profile snapshots their type, status and conditions, then restores conditions through Elementor after a failure. Permanent deletion is blocked because Elementor deletes the post and its conditions.',
		'state'   => static function ( $input ) {
			$input = is_array( $input ) ? $input : array();
			if ( array_diff( array_keys( $input ), array( 'operations' ) ) || ! isset( $input['operations'] ) || ! is_array( $input['operations'] ) || array() === $input['operations'] ) {
				return new WP_Error( 'wpcmcp_elementor_not_restorable', __( 'Only condition updates for existing Elementor Pro templates can be restored.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}

			$templates = array();
			$seen      = array();
			foreach ( $input['operations'] as $operation ) {
				if ( ! is_array( $operation ) || ! isset( $operation['action'] ) || ! is_string( $operation['action'] ) ) {
					return new WP_Error( 'wpcmcp_elementor_not_restorable', __( 'Only condition updates for existing Elementor Pro templates can be restored.', 'wp-control-mcp' ), array( 'status' => 400 ) );
				}
				if ( 'delete' === $operation['action'] ) {
					return new WP_Error( 'wpcmcp_elementor_delete_blocked', __( 'Deleting a site part cannot be restored, so this action is blocked.', 'wp-control-mcp' ), array( 'status' => 400 ) );
				}
				$allowed_keys = array( 'action', 'post_id', 'conditions', 'type' );
				if ( 'update' !== $operation['action'] || array_diff( array_keys( $operation ), $allowed_keys ) || ! isset( $operation['post_id'], $operation['conditions'] ) || ! is_int( $operation['post_id'] ) || $operation['post_id'] < 1 || ! is_array( $operation['conditions'] ) ) {
					return new WP_Error( 'wpcmcp_elementor_not_restorable', __( 'Only condition updates for existing Elementor Pro templates can be restored.', 'wp-control-mcp' ), array( 'status' => 400 ) );
				}

				$id = $operation['post_id'];
				if ( isset( $seen[ $id ] ) ) {
					return new WP_Error( 'wpcmcp_elementor_not_restorable', __( 'A template can appear only once in a condition update.', 'wp-control-mcp' ), array( 'status' => 400 ) );
				}
				$post = get_post( $id );
				if ( ! is_object( $post ) || 'elementor_library' !== (string) ( $post->post_type ?? '' ) || 'trash' === (string) ( $post->post_status ?? '' ) || ! current_user_can( 'edit_post', $id ) ) {
					return new WP_Error( 'wpcmcp_elementor_template_unavailable', __( 'The Elementor Pro template is unavailable or cannot be edited.', 'wp-control-mcp' ), array( 'status' => 404 ) );
				}

				$type = get_post_meta( $id, '_elementor_template_type', true );
				if ( ! is_string( $type ) || ! in_array( $type, array( 'header', 'footer', 'single', 'archive' ), true ) || ( isset( $operation['type'] ) && $operation['type'] !== $type ) ) {
					return new WP_Error( 'wpcmcp_elementor_not_restorable', __( 'This template type is outside the supported Theme Builder scope.', 'wp-control-mcp' ), array( 'status' => 400 ) );
				}

				$conditions = get_post_meta( $id, '_elementor_conditions', true );
				if ( ! is_array( $conditions ) ) {
					$conditions = array();
				}
				$seen[ $id ] = true;
				$templates[] = array(
					'id'             => $id,
					'type'           => $type,
					'status'         => (string) $post->post_status,
					'conditions'     => $conditions,
					'operation_type' => isset( $operation['type'] ) ? (string) $operation['type'] : null,
				);
			}

			return array( 'templates' => $templates );
		},
		'restore' => static function ( $before ) {
			if ( ! is_array( $before ) || ! isset( $before['templates'] ) || ! is_array( $before['templates'] ) || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'elementor/manage-site-parts' ) ) {
				return new WP_Error( 'wpcmcp_elementor_restore_failed', __( 'The previous Elementor conditions could not be restored.', 'wp-control-mcp' ) );
			}

			$operations = array();
			foreach ( $before['templates'] as $template ) {
				if ( ! is_array( $template ) || ! isset( $template['id'], $template['type'], $template['status'], $template['conditions'] ) || ! is_array( $template['conditions'] ) ) {
					return new WP_Error( 'wpcmcp_elementor_restore_failed', __( 'The previous Elementor conditions could not be restored.', 'wp-control-mcp' ) );
				}
				$post = get_post( (int) $template['id'] );
				if ( ! is_object( $post ) || 'elementor_library' !== (string) ( $post->post_type ?? '' ) || (string) $template['type'] !== (string) get_post_meta( (int) $template['id'], '_elementor_template_type', true ) || (string) $template['status'] !== (string) ( $post->post_status ?? '' ) || ! current_user_can( 'edit_post', (int) $template['id'] ) ) {
					return new WP_Error( 'wpcmcp_elementor_restore_failed', __( 'The Elementor Pro template changed or became unavailable before its conditions could be restored.', 'wp-control-mcp' ) );
				}
				$operation = array(
					'action'     => 'update',
					'post_id'    => (int) $template['id'],
					'conditions' => $template['conditions'],
				);
				if ( array_key_exists( 'operation_type', $template ) && null !== $template['operation_type'] ) {
					$operation['type'] = $template['operation_type'];
				}
				$operations[] = $operation;
			}

			try {
				$result = wp_get_ability( 'elementor/manage-site-parts' )->execute( array( 'operations' => $operations ) );
			} catch ( Throwable $e ) {
				return new WP_Error( 'wpcmcp_elementor_restore_failed', __( 'The previous Elementor conditions could not be restored.', 'wp-control-mcp' ) );
			}
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'wpcmcp_elementor_restore_failed', __( 'The previous Elementor conditions could not be restored.', 'wp-control-mcp' ) );
			}
			return true;
		},
	),
);
