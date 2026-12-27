<?php
/**
 * ED1: the full state of an Elementor document and its exact restore.
 * Task: docs/tasks/ED1.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Document {
	const RESOURCE_TYPE = 'elementor_document';
	const POST_TYPES    = array( 'page', 'elementor_library' );
	const SETTINGS_META = '_elementor_page_settings';
	const TEMPLATE_META = '_wp_page_template';
	const MODE_META     = '_elementor_edit_mode';

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
	}

	public static function register_restorer( $restorers ) {
		$restorers                        = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = array(
			'read'    => static function ( $id ) { return self::state( $id ); },
			'restore' => static function ( $id, $state ) { return self::restore( $id, $state ); },
			'same'    => static function ( $now, $before ) { return self::same( $now, $before ); },
			'verify'  => static function ( $after, $target, $before ) { return self::restored( $after, $target, $before ); },
			'public'  => static function ( $state ) { return self::public_view( $state ); },
		);
		return $restorers;
	}

	/**
	 * The full state of one document. Meta that does not exist is null, so that a restore can remove it again.
	 * Holds settings: never return it to a client, use public_view().
	 *
	 * @return array|WP_Error
	 */
	public static function state( $post_id ) {
		$post_id = absint( $post_id );
		$post    = self::target( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$document = WPCMCP_Elementor_Support::get_document( $post_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		// Saving elements rewrites post_content, and no state holds it. So only Elementor documents have a state.
		if ( method_exists( $document, 'is_built_with_elementor' ) && ! $document->is_built_with_elementor() ) {
			return self::error( 'wpcmcp_not_elementor_page', __( 'This page or template is not built with Elementor.', 'wp-control-mcp' ), 404 );
		}
		$lock = WPCMCP_Page_Support::lock_conflict( $post_id );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( ( method_exists( $document, 'get_newer_autosave' ) && $document->get_newer_autosave() ) || self::has_newer_autosave( $post ) ) {
			return self::error( 'wpcmcp_elementor_staged_changes', __( 'This document has unpublished staged changes in an autosave, possibly from another user. Publish or discard them in Elementor first, then read it again.', 'wp-control-mcp' ), 409 );
		}

		// Elementor reads broken JSON as an empty document. A restore of that would delete the page.
		$stored = get_post_meta( $post_id, WPCMCP_Elementor_Support::DATA_META, true );
		if ( is_string( $stored ) && '' !== $stored && ! is_array( json_decode( $stored, true ) ) ) {
			return self::error( 'wpcmcp_elementor_data_invalid', __( 'The stored Elementor data cannot be read.', 'wp-control-mcp' ), 500 );
		}
		$elements = WPCMCP_Elementor_Support::get_raw_data( $post_id );
		if ( is_wp_error( $elements ) ) {
			return $elements;
		}

		// A checkpoint stores the state as JSON, so the state must read the same before and after that.
		return WPCMCP_Elementor_Support::as_stored(
			array(
				'id'            => $post_id,
				'post_type'     => (string) $post->post_type,
				'status'        => (string) $post->post_status,
				'title'         => (string) $post->post_title,
				'modified_gmt'  => (string) $post->post_modified_gmt,
				'elements'      => $elements,
				'page_settings' => self::meta( $post_id, self::SETTINGS_META ),
				'template'      => self::meta( $post_id, self::TEMPLATE_META ),
				'edit_mode'     => self::meta( $post_id, self::MODE_META ),
			)
		);
	}

	/**
	 * Put a state from state() back: elements, page settings, template and edit mode, then CSS. The status never changes.
	 * It does not check the lock or autosaves: it also has to roll back a write that is already half done.
	 *
	 * @param array $state Only a state that state() returned for this document. It is written without any filter.
	 * @return true|WP_Error
	 */
	public static function restore( $post_id, $state ) {
		$post_id = absint( $post_id );
		$post    = self::target( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! self::is_state_of( $state, $post ) ) {
			return self::error( 'wpcmcp_checkpoint_corrupt', __( 'The saved state does not belong to this document or is incomplete.', 'wp-control-mcp' ), 500 );
		}
		// Refuse before anything is written when Elementor does not let this user edit the document.
		$document = WPCMCP_Elementor_Support::get_document( $post_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		$saved = WPCMCP_Elementor_Support::save_exact( $post_id, $state['elements'], true );

		// Also after a failed save: put back as much as possible.
		try {
			self::restore_settings( $post_id, $state['page_settings'] );
			self::put_meta( $post_id, self::TEMPLATE_META, $state['template'] );
			self::put_meta( $post_id, self::MODE_META, $state['edit_mode'] );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_restore_failed', __( 'The document settings could not be restored.', 'wp-control-mcp' ), 500 );
		}
		delete_post_meta( $post_id, '_elementor_element_cache' );
		// save_exact() built the CSS with the old settings. Build it again.
		$css = WPCMCP_Elementor_Support::regenerate_page_css( $post_id );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( is_wp_error( $css ) ) {
			return $css;
		}
		foreach ( array( 'page_settings' => self::SETTINGS_META, 'template' => self::TEMPLATE_META, 'edit_mode' => self::MODE_META ) as $key => $meta_key ) {
			if ( self::normalized( self::meta( $post_id, $meta_key ) ) !== self::normalized( $state[ $key ] ) ) {
				return self::error( 'wpcmcp_elementor_restore_failed', __( 'The document settings could not be restored.', 'wp-control-mcp' ), 500 );
			}
		}
		return true;
	}

	/** Everything except modified_gmt. The order of keys means nothing, types and list order do. */
	public static function same( $now, $before ) {
		if ( ! is_array( $now ) || ! is_array( $before ) ) {
			return false;
		}
		unset( $now['modified_gmt'], $before['modified_gmt'] );
		return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before );
	}

	/**
	 * Did checkpoint-restore do its work? What restore() writes must equal the checkpoint. The status and the title, which it
	 * never writes, must equal what they were just before, so a page published since the checkpoint stays published.
	 */
	private static function restored( $after, $target, $before ) {
		if ( ! is_array( $after ) || ! is_array( $target ) || ! is_array( $before ) ) {
			return false;
		}
		foreach ( array( 'status', 'title' ) as $key ) {
			if ( ! array_key_exists( $key, $before ) ) {
				return false;
			}
			$target[ $key ] = $before[ $key ];
		}
		return self::same( $after, $target );
	}

	/** What a client may see. Never settings. */
	public static function public_view( $state ) {
		$values = is_array( $state ) ? $state : array();
		return array(
			'state_hash'    => WPCMCP_Guard::state_hash( $state ),
			'status'        => isset( $values['status'] ) ? (string) $values['status'] : '',
			'title'         => isset( $values['title'] ) ? (string) $values['title'] : '',
			'element_count' => self::count_elements( isset( $values['elements'] ) ? $values['elements'] : array() ),
			'template'      => isset( $values['template'] ) && is_string( $values['template'] ) ? $values['template'] : '',
		);
	}

	private static function count_elements( $elements ) {
		$count = 0;
		foreach ( is_array( $elements ) ? $elements : array() as $element ) {
			$count += 1 + self::count_elements( is_array( $element ) && isset( $element['elements'] ) ? $element['elements'] : array() );
		}
		return $count;
	}

	/** The post, when it has a supported type and the user may edit it. */
	private static function target( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! in_array( (string) $post->post_type, self::POST_TYPES, true ) ) {
			return self::error( 'wpcmcp_page_not_found', __( 'Page or Elementor template not found.', 'wp-control-mcp' ), 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot access this Elementor document.', 'wp-control-mcp' ), 403 );
		}
		return $post;
	}

	private static function is_state_of( $state, $post ) {
		if ( ! is_array( $state ) ) {
			return false;
		}
		foreach ( array( 'id', 'post_type', 'elements', 'page_settings', 'template', 'edit_mode' ) as $key ) {
			if ( ! array_key_exists( $key, $state ) ) {
				return false;
			}
		}
		return (int) $post->ID === $state['id'] && (string) $post->post_type === $state['post_type'] && is_array( $state['elements'] );
	}

	// WordPress keeps one autosave per author, and Elementor looks only at the one of the current user.
	private static function has_newer_autosave( $post ) {
		$autosaves = wp_get_post_revisions( $post->ID, array( 'name' => $post->ID . '-autosave-v1', 'check_enabled' => false ) );
		foreach ( $autosaves as $autosave ) {
			if ( strcmp( (string) $autosave->post_modified_gmt, (string) $post->post_modified_gmt ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/** Null when the meta does not exist. */
	private static function meta( $post_id, $key ) {
		return metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
	}

	private static function normalized( $value ) {
		$json = wp_json_encode( $value );
		return is_string( $json ) ? json_decode( $json, true ) : $value;
	}

	private static function put_meta( $post_id, $key, $value ) {
		// Unchanged values are left alone, so that their stored types do not move.
		if ( self::normalized( self::meta( $post_id, $key ) ) === self::normalized( $value ) ) {
			return;
		}
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * Elementor's manager keeps one settings model per post for the request, and the CSS is built from it. Saving through the
	 * manager drops that model. It leaves some keys out, so the exact meta is written after it.
	 */
	private static function restore_settings( $post_id, $settings ) {
		if ( is_callable( array( '\\Elementor\\Core\\Settings\\Manager', 'get_settings_managers' ) ) ) {
			$manager = \Elementor\Core\Settings\Manager::get_settings_managers( 'page' );
			if ( is_object( $manager ) && is_callable( array( $manager, 'save_settings' ) ) ) {
				try {
					$manager->save_settings( is_array( $settings ) ? $settings : array(), $post_id );
				} catch ( Throwable $error ) {
					unset( $error ); // It builds CSS too, which can fail. The exact meta is written below and the CSS is built again after it.
				}
			}
		}
		self::put_meta( $post_id, self::SETTINGS_META, $settings );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
