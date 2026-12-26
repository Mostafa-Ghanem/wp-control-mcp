<?php

defined( 'ABSPATH' ) || exit;

/** Guarded creation and linking of WPML post translations. */
final class WPCMCP_WPML_Write {
	const CAPABILITY    = 'edit_posts';
	const RESOURCE_TYPE = 'wpml-translation';

	public static function abilities() {
		return array(
			array(
				'name'          => 'wpml-translation-create',
				'label'         => 'Create WPML Translation Draft',
				'description'   => 'Create an empty draft for a missing active WPML language and link it to the original. The title defaults to the original title. No post body or Elementor content is copied. Call wpml-translation-get first for expected_state_hash.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create_translation' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'original_post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'language_code'    => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35 ),
						'title'            => array( 'type' => 'string', 'minLength' => 1 ),
					),
					array( 'original_post_id', 'language_code' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'wpml', 'translation', 'draft', 'create', 'language' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'wpml-translation-link',
				'label'         => 'Link WPML Translation',
				'description'   => 'Link an existing ungrouped post to the original post as a WPML translation in a missing active language. A post already assigned to a WPML group is refused. Call wpml-translation-get first for expected_state_hash.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'link_translation' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'original_post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
						'translation_post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'language_code'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35 ),
					),
					array( 'original_post_id', 'translation_post_id', 'language_code' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'wpml', 'translation', 'link', 'language' ),
				'idempotent'    => false,
			),
		);
	}

	public static function create_translation( $input = array() ) {
		$input       = is_array( $input ) ? $input : array();
		$original_id = isset( $input['original_post_id'] ) ? absint( $input['original_post_id'] ) : 0;
		$language    = isset( $input['language_code'] ) ? (string) $input['language_code'] : '';
		$before      = self::source_state( $original_id, $language );
		if ( is_wp_error( $before ) ) {
			return $before;
		}

		$source_post = get_post( $original_id );
		$title       = array_key_exists( 'title', $input ) ? (string) $input['title'] : (string) $source_post->post_title;
		if ( '' === trim( $title ) ) {
			return self::error( 'wpcmcp_title_required', __( 'Provide a title for the translation draft because the original has no title.', 'wp-control-mcp' ), 400 );
		}
		if ( ! self::is_dry_run( $input ) ) {
			if ( ! self::trash_enabled() ) {
				return self::trash_unavailable();
			}
			$checked = self::check_content_draft( (string) $source_post->post_type, $title );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		$created_id = 0;
		$result     = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'wpml-translation-create',
				'operation'     => 'create_translation',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => (string) $original_id,
				'input'         => $input,
				'read'          => static function () use ( $original_id ) { return WPCMCP_WPML_Read::translation_state( $original_id ); },
				'apply'         => static function ( $state ) use ( $original_id, $language, $title, &$created_id ) {
					$valid = self::assert_language_missing( $state, $language );
					if ( is_wp_error( $valid ) ) { return $valid; }
					$post = get_post( $original_id );
					if ( ! $post ) { return self::error( 'wpcmcp_content_not_found', __( 'The original post was not found.', 'wp-control-mcp' ), 404 ); }
					$made = self::create_empty_draft( (string) $post->post_type, $title, $created_id );
					if ( is_wp_error( $made ) ) { return $made; }
					return self::set_language_details( $created_id, (string) $post->post_type, (int) $state['element']['trid'], $language, (string) $state['element']['language'] );
				},
				'verify'        => static function ( $after, $state ) use ( $language, &$created_id ) {
					return self::verify_added_translation( $after, $state, $created_id, $language, (string) $state['element']['language'] );
				},
				'restore'       => static function ( $state ) use ( &$created_id, $language ) { return self::restore_created_draft( $created_id, $state, $language ); },
				'same'          => static function ( $now, $state ) { return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $state ); },
			)
		);
		return self::finish_result( $result, $created_id, 'The draft is empty. No post body or Elementor content was copied.' );
	}

	public static function link_translation( $input = array() ) {
		$input          = is_array( $input ) ? $input : array();
		$original_id    = isset( $input['original_post_id'] ) ? absint( $input['original_post_id'] ) : 0;
		$translation_id = isset( $input['translation_post_id'] ) ? absint( $input['translation_post_id'] ) : 0;
		$language       = isset( $input['language_code'] ) ? (string) $input['language_code'] : '';
		$before         = self::source_state( $original_id, $language );
		if ( is_wp_error( $before ) ) { return $before; }
		if ( $translation_id === $original_id ) {
			return self::error( 'wpcmcp_wpml_post_group_conflict', __( 'The original post cannot be linked as its own translation.', 'wp-control-mcp' ), 409 );
		}
		$target = self::validate_link_target( $translation_id, $before );
		if ( is_wp_error( $target ) ) { return $target; }

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'wpml-translation-link',
				'operation'     => 'link_translation',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => (string) $original_id,
				'input'         => $input,
				'read'          => static function () use ( $original_id ) { return WPCMCP_WPML_Read::translation_state( $original_id ); },
				'apply'         => static function ( $state ) use ( $translation_id, $language ) {
					$valid = self::assert_language_missing( $state, $language );
					if ( is_wp_error( $valid ) ) { return $valid; }
					$target = self::validate_link_target( $translation_id, $state );
					if ( is_wp_error( $target ) ) { return $target; }
					return self::set_language_details( $translation_id, (string) $state['element']['post_type'], (int) $state['element']['trid'], $language, (string) $state['element']['language'] );
				},
				'verify'        => static function ( $after, $state ) use ( $translation_id, $language ) {
					return self::verify_added_translation( $after, $state, $translation_id, $language, (string) $state['element']['language'] ) && self::is_post_type( $translation_id, (string) $state['element']['post_type'] );
				},
				'restore'       => static function ( $state ) use ( $translation_id, $language ) { return self::detach_if_in_source_group( $translation_id, $state, $language ); },
				'same'          => static function ( $now, $state ) { return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $state ); },
			)
		);
		return self::finish_result( $result, $translation_id, 'The existing post was linked. Its content was not changed.' );
	}

	private static function source_state( $original_id, $language ) {
		if ( ! class_exists( 'WPCMCP_WPML_Read' ) ) {
			return self::error( 'wpcmcp_wpml_read_unavailable', __( 'The WPML read module is not available.', 'wp-control-mcp' ), 500 );
		}
		$state = WPCMCP_WPML_Read::translation_state( $original_id );
		if ( is_wp_error( $state ) ) { return $state; }
		$valid = self::assert_language_missing( $state, $language );
		return is_wp_error( $valid ) ? $valid : $state;
	}

	private static function assert_language_missing( $state, $language ) {
		if ( ! is_array( $state ) || empty( $state['element']['language'] ) || empty( $state['element']['post_type'] ) || empty( $state['element']['trid'] ) ) {
			return self::error( 'wpcmcp_wpml_state_invalid', __( 'The translation group could not be read.', 'wp-control-mcp' ), 500 );
		}
		$languages = self::active_language_codes();
		if ( is_wp_error( $languages ) ) { return $languages; }
		if ( ! in_array( $language, $languages, true ) ) {
			return self::error( 'wpcmcp_wpml_language_unknown', __( 'The language code is not active in WPML.', 'wp-control-mcp' ), 400 );
		}
		if ( $language === (string) $state['element']['language'] ) {
			return self::error( 'wpcmcp_wpml_same_language', __( 'Choose a language other than the original language.', 'wp-control-mcp' ), 409 );
		}
		foreach ( isset( $state['translations'] ) ? $state['translations'] : array() as $row ) {
			if ( isset( $row['language'] ) && $language === (string) $row['language'] ) {
				return self::error( 'wpcmcp_wpml_language_exists', __( 'The translation group already has a post in that language.', 'wp-control-mcp' ), 409 );
			}
		}
		return true;
	}

	private static function active_language_codes() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return self::error( 'wpcmcp_wpml_inactive', __( 'WPML is not active on this site.', 'wp-control-mcp' ), 409 );
		}
		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) || ! $raw ) {
			return self::error( 'wpcmcp_wpml_languages_unavailable', __( 'WPML did not return its active languages.', 'wp-control-mcp' ), 503 );
		}
		$codes = array();
		foreach ( $raw as $key => $row ) {
			$code = self::field( $row, 'language_code' );
			if ( ! is_scalar( $code ) || '' === (string) $code ) { $code = $key; }
			if ( is_string( $code ) && '' !== $code ) { $codes[] = $code; }
		}
		return $codes ? array_values( array_unique( $codes ) ) : self::error( 'wpcmcp_wpml_languages_unavailable', __( 'WPML did not return its active languages.', 'wp-control-mcp' ), 503 );
	}

	private static function validate_link_target( $translation_id, $state ) {
		$target = $translation_id ? get_post( $translation_id ) : null;
		if ( ! $target ) {
			return self::error( 'wpcmcp_content_not_found', __( 'The translation post was not found.', 'wp-control-mcp' ), 404 );
		}
		if ( ! current_user_can( 'edit_post', $translation_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot edit the translation post.', 'wp-control-mcp' ), 403 );
		}
		if ( (string) $target->post_type !== (string) $state['element']['post_type'] ) {
			return self::error( 'wpcmcp_wpml_post_type_mismatch', __( 'The original and translation posts must have the same post type.', 'wp-control-mcp' ), 400 );
		}
		if ( 'trash' === (string) $target->post_status ) {
			return self::error( 'wpcmcp_wpml_translation_trashed', __( 'Restore the translation post before linking it.', 'wp-control-mcp' ), 409 );
		}
		$element_type = self::element_type( (string) $target->post_type );
		$details      = self::element_details( $translation_id, (string) $target->post_type );
		$trid         = absint( apply_filters( 'wpml_element_trid', null, $translation_id, $element_type ) );
		$known_trid   = is_array( $details ) ? absint( $details['trid'] ) : 0;
		if ( $known_trid || $trid ) {
			return self::error( 'wpcmcp_wpml_post_group_conflict', __( 'The translation post already belongs to a WPML group and cannot be moved.', 'wp-control-mcp' ), 409 );
		}
		return $target;
	}

	private static function check_content_draft( $post_type, $title ) {
		if ( ! class_exists( 'WPCMCP_Content_Write' ) ) {
			return self::error( 'wpcmcp_content_create_unavailable', __( 'The content-create code is not available.', 'wp-control-mcp' ), 500 );
		}
		$probe = WPCMCP_Content_Write::create( array( 'post_type' => $post_type, 'title' => $title, 'dry_run' => true ) );
		return is_wp_error( $probe ) ? $probe : true;
	}

	private static function create_empty_draft( $post_type, $title, &$created_id ) {
		if ( ! class_exists( 'WPCMCP_Content_Write' ) ) {
			return self::error( 'wpcmcp_content_create_unavailable', __( 'The content-create code is not available.', 'wp-control-mcp' ), 500 );
		}
		$input = array( 'post_type' => $post_type, 'title' => $title );
		$dry   = WPCMCP_Content_Write::create( $input + array( 'dry_run' => true ) );
		if ( is_wp_error( $dry ) ) { return $dry; }
		$made = WPCMCP_Content_Write::create( $input + array( 'confirm' => true, 'expected_state_hash' => (string) $dry['state_hash'] ) );
		if ( is_wp_error( $made ) ) { return $made; }
		$created_id = isset( $made['post_id'] ) ? absint( $made['post_id'] ) : 0;
		$post       = $created_id ? get_post( $created_id ) : null;
		if ( empty( $made['applied'] ) || ! $post || 'draft' !== (string) $post->post_status || '' !== (string) $post->post_content ) {
			return self::error( 'wpcmcp_content_create_failed', __( 'The empty translation draft could not be verified.', 'wp-control-mcp' ), 500 );
		}
		return true;
	}

	private static function set_language_details( $post_id, $post_type, $trid, $language, $source_language ) {
		$element_type = self::element_type( $post_type );
		if ( '' === $element_type ) {
			return self::error( 'wpcmcp_wpml_element_type_unavailable', __( 'WPML did not provide an element type for this post.', 'wp-control-mcp' ), 503 );
		}
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => (int) $post_id,
				'element_type'         => $element_type,
				'trid'                 => (int) $trid,
				'language_code'        => (string) $language,
				'source_language_code' => (string) $source_language,
			)
		);
		return true;
	}

	private static function verify_added_translation( $after, $before, $translation_id, $language, $source_language ) {
		$translation_id = absint( $translation_id );
		if ( ! is_array( $after ) || ! $translation_id || ! isset( $before['element'], $before['translations'], $after['element'], $after['translations'] ) || $before['element'] !== $after['element'] ) {
			return false;
		}
		if ( count( $after['translations'] ) !== count( $before['translations'] ) + 1 ) { return false; }
		foreach ( $before['translations'] as $row ) {
			if ( ! in_array( $row, $after['translations'], true ) ) { return false; }
		}
		$expected = array( 'language' => (string) $language, 'post_id' => $translation_id, 'is_original' => false );
		if ( ! in_array( $expected, $after['translations'], true ) ) { return false; }
		$details = self::element_details( $translation_id, (string) $before['element']['post_type'] );
		if ( ! $details || absint( $details['trid'] ) !== absint( $before['element']['trid'] ) || (string) $details['language_code'] !== (string) $language || (string) $details['source_language_code'] !== (string) $source_language ) {
			return false;
		}
		return true;
	}

	private static function restore_created_draft( $created_id, $state, $language ) {
		$created_id = absint( $created_id );
		if ( ! $created_id ) { return true; }
		self::detach_if_in_source_group( $created_id, $state, $language );
		$post = get_post( $created_id );
		if ( ! $post ) { return array( 'trashed_post_id' => $created_id, 'post_missing' => true ); }
		if ( 'trash' !== (string) $post->post_status ) {
			if ( ! self::trash_enabled() ) { return self::error( 'wpcmcp_trash_disabled', __( 'The failed translation draft could not be moved to Trash.', 'wp-control-mcp' ), 409 ); }
			wp_trash_post( $created_id );
		}
		$post = get_post( $created_id );
		if ( ! $post || 'trash' !== (string) $post->post_status ) {
			return self::error( 'wpcmcp_wpml_rollback_failed', __( 'The failed translation draft could not be moved to Trash.', 'wp-control-mcp' ), 500 );
		}
		return array( 'trashed_post_id' => $created_id );
	}

	private static function detach_if_in_source_group( $translation_id, $state, $language ) {
		$translation_id = absint( $translation_id );
		$post           = $translation_id ? get_post( $translation_id ) : null;
		if ( ! $post || ! isset( $state['element']['trid'] ) ) { return true; }
		$details = self::element_details( $translation_id, (string) $post->post_type );
		if ( ! $details || absint( $details['trid'] ) !== absint( $state['element']['trid'] ) ) { return true; }
		$element_type = self::element_type( (string) $post->post_type );
		if ( '' === $element_type ) { return false; }
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $translation_id,
				'element_type'         => $element_type,
				'trid'                 => false,
				'language_code'        => (string) $language,
				'source_language_code' => null,
			)
		);
		return true;
	}

	private static function element_details( $post_id, $post_type ) {
		$details = apply_filters(
			'wpml_element_language_details',
			null,
			array( 'element_id' => (int) $post_id, 'element_type' => (string) $post_type )
		);
		if ( is_object( $details ) ) { $details = get_object_vars( $details ); }
		if ( ! is_array( $details ) ) { return null; }
		return array(
			'trid'                 => isset( $details['trid'] ) ? $details['trid'] : 0,
			'language_code'        => isset( $details['language_code'] ) ? $details['language_code'] : '',
			'source_language_code' => array_key_exists( 'source_language_code', $details ) ? $details['source_language_code'] : null,
		);
	}

	private static function element_type( $post_type ) {
		$type = apply_filters( 'wpml_element_type', (string) $post_type );
		return is_string( $type ) ? $type : '';
	}

	private static function is_post_type( $post_id, $post_type ) {
		$post = get_post( (int) $post_id );
		return $post && (string) $post->post_type === (string) $post_type;
	}

	private static function field( $row, $key ) {
		if ( is_object( $row ) ) { return isset( $row->$key ) ? $row->$key : null; }
		return is_array( $row ) && isset( $row[ $key ] ) ? $row[ $key ] : null;
	}

	private static function finish_result( $result, $translation_id, $note ) {
		if ( is_wp_error( $result ) ) { return $result; }
		$result['translation_post_id'] = absint( $translation_id );
		$result['note']                = (string) $note;
		return $result;
	}

	private static function output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'             => array( 'type' => 'boolean' ),
				'dry_run'             => array( 'type' => 'boolean' ),
				'state_hash'          => array( 'type' => 'string' ),
				'checkpoint_id'       => array( 'type' => 'integer' ),
				'audit_request_id'    => array( 'type' => 'string' ),
				'before'              => self::state_schema(),
				'after'               => self::state_schema(),
				'translation_post_id' => array( 'type' => 'integer', 'minimum' => 0 ),
				'note'                => array( 'type' => 'string' ),
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after', 'translation_post_id', 'note' ),
			'additionalProperties' => false,
		);
	}

	private static function state_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'element'      => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'   => array( 'type' => 'integer' ),
						'post_type' => array( 'type' => 'string' ),
						'language'  => array( 'type' => 'string' ),
						'trid'      => array( 'type' => 'integer' ),
					),
					'required'             => array( 'post_id', 'post_type', 'language', 'trid' ),
					'additionalProperties' => false,
				),
				'translations' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'language'    => array( 'type' => 'string' ),
							'post_id'     => array( 'type' => 'integer' ),
							'is_original' => array( 'type' => 'boolean' ),
						),
						'required'             => array( 'language', 'post_id', 'is_original' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'element', 'translations' ),
			'additionalProperties' => false,
		);
	}

	private static function is_dry_run( $input ) {
		return isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
	}

	private static function trash_enabled() {
		return defined( 'EMPTY_TRASH_DAYS' ) && (int) EMPTY_TRASH_DAYS > 0;
	}

	private static function trash_unavailable() {
		return self::error( 'wpcmcp_trash_disabled', __( 'A translation draft cannot be created because Trash is disabled.', 'wp-control-mcp' ), 409 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
