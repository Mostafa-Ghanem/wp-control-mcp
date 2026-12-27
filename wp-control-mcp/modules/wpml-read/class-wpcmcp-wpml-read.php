<?php

defined( 'ABSPATH' ) || exit;

/* Read-only WPML languages and translation groups. Writes belong to wpml-write (W02). Only documented WPML filters are used, and no WPML table is read. */
final class WPCMCP_WPML_Read {
	const CAPABILITY = 'edit_posts';

	public static function abilities() {
		return array(
			array(
				'name'          => 'wpml-language-list',
				'label'         => 'List WPML Languages',
				'description'   => 'Lists the languages WPML has active, with their codes and the default language. Needs WPML (ICL_SITEPRESS_VERSION); otherwise it returns wpcmcp_wpml_inactive. Call this first: the codes it returns are the ones wpml-translation-get uses. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'language_list' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'default_language' => array( 'type' => array( 'string', 'null' ) ),
						'items'            => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'code'        => array( 'type' => 'string' ),
									'native_name' => array( 'type' => 'string' ),
									'is_default'  => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'code', 'native_name', 'is_default' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'default_language', 'items' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'wpml', 'language', 'languages', 'locale', 'multilingual' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'wpml-translation-get',
				'label'         => 'Get WPML Translations',
				'description'   => 'For one post: its WPML language, its translation group (each translation with its post ID, title, status and whether the user can edit it), and the active languages that have no translation yet. Titles are empty for translations the user cannot edit. Returns state_hash, which a later write needs. Needs WPML and edit rights on the post. Returns wpcmcp_wpml_untracked when WPML gives the post no language. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'translation_get' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'The post to inspect.',
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'element'           => array(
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
						'translations'      => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'language'    => array( 'type' => 'string' ),
									'post_id'     => array( 'type' => 'integer' ),
									'title'       => array( 'type' => 'string' ),
									'status'      => array( 'type' => array( 'string', 'null' ) ),
									'is_original' => array( 'type' => 'boolean' ),
									'editable'    => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'language', 'post_id', 'title', 'status', 'is_original', 'editable' ),
								'additionalProperties' => false,
							),
						),
						'missing_languages' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'state_hash'        => array( 'type' => 'string' ),
					),
					'required'             => array( 'element', 'translations', 'missing_languages', 'state_hash' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'wpml', 'translation', 'translations', 'language', 'trid', 'missing' ),
				'idempotent'    => true,
			),
		);
	}

	public static function language_list( $input = array() ) {
		if ( ! self::is_active() ) {
			return self::inactive();
		}
		$languages = self::active_languages();
		if ( ! $languages ) {
			return self::languages_unavailable();
		}
		$default = self::default_language();
		$items   = array();
		foreach ( $languages as $code => $language ) {
			$code    = (string) $code;
			$items[] = array(
				'code'        => $code,
				'native_name' => self::text( $language, 'native_name' ),
				'is_default'  => $code === $default,
			);
		}
		return array(
			'default_language' => $default,
			'items'            => $items,
		);
	}

	public static function translation_get( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$group = self::load_group( isset( $input['post_id'] ) ? $input['post_id'] : 0 );
		if ( is_wp_error( $group ) ) {
			return $group;
		}

		$translations = array();
		$present      = array();
		foreach ( $group['translations'] as $row ) {
			$post      = $row['post'];
			$editable  = null !== $post && current_user_can( 'edit_post', $row['post_id'] );
			$present[] = $row['language'];
			$translations[] = array(
				'language'    => $row['language'],
				'post_id'     => $row['post_id'],
				'title'       => $editable ? (string) $post->post_title : '',
				'status'      => null === $post ? null : (string) $post->post_status,
				'is_original' => $row['is_original'],
				'editable'    => $editable,
			);
		}

		$missing = array();
		foreach ( $group['languages'] as $code ) {
			if ( ! in_array( $code, $present, true ) ) {
				$missing[] = $code;
			}
		}

		return array(
			'element'           => $group['element'],
			'translations'      => $translations,
			'missing_languages' => $missing,
			'state_hash'        => WPCMCP_Guard::state_hash( self::state( $group ) ),
		);
	}

	/* For wpml-write (W02): the state of a post's translation group, or a WP_Error. The post must be editable by the current user. */
	public static function translation_state( $post_id ) {
		$group = self::load_group( $post_id );
		return is_wp_error( $group ) ? $group : self::state( $group );
	}

	/* The one place that checks WPML, the post, its edit permission and its translation group. */
	private static function load_group( $post_id ) {
		if ( ! self::is_active() ) {
			return self::inactive();
		}
		$post_id = absint( $post_id );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'The post was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this post.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}

		$languages = array_map( 'strval', array_keys( self::active_languages() ) );
		if ( ! $languages ) {
			return self::languages_unavailable();
		}

		$element_type = (string) apply_filters( 'wpml_element_type', $post->post_type );
		$trid         = absint( apply_filters( 'wpml_element_trid', null, $post_id, $element_type ) );
		if ( ! $trid ) {
			return self::untracked();
		}
		$rows = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );
		$rows = is_array( $rows ) ? $rows : array();

		$language     = '';
		$translations = array();
		foreach ( $rows as $key => $row ) {
			$element_id = absint( self::field( $row, 'element_id' ) );
			$code       = self::text( $row, 'language_code' );
			if ( '' === $code ) {
				$code = (string) $key;
			}
			if ( ! $element_id || '' === $code ) {
				continue;
			}
			$original       = self::field( $row, 'original' );
			$translations[] = array(
				'language'    => $code,
				'post_id'     => $element_id,
				'is_original' => null !== $original ? 1 === (int) $original : '' === self::text( $row, 'source_language_code' ),
				'post'        => get_post( $element_id ),
			);
			if ( $element_id === $post_id ) {
				$language = $code;
			}
		}

		// Outside wp-admin, and so in MCP requests, WPML leaves drafts and other unpublished posts out of that list.
		// Look up the post itself and every language that is still absent, or a draft translation would look missing.
		$candidates = '' === $language ? array( $post_id ) : array();
		foreach ( array_diff( $languages, array_column( $translations, 'language' ) ) as $code ) {
			$candidates[] = absint( apply_filters( 'wpml_object_id', $post_id, $post->post_type, false, $code ) );
		}
		foreach ( array_unique( array_filter( $candidates ) ) as $element_id ) {
			$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $element_id, 'element_type' => $post->post_type ) );
			$code    = self::text( $details, 'language_code' );
			if ( '' === $code || absint( self::field( $details, 'trid' ) ) !== $trid || in_array( $element_id, array_column( $translations, 'post_id' ), true ) ) {
				continue;
			}
			$translations[] = array(
				'language'    => $code,
				'post_id'     => $element_id,
				'is_original' => '' === self::text( $details, 'source_language_code' ),
				'post'        => get_post( $element_id ),
			);
			if ( $element_id === $post_id ) {
				$language = $code;
			}
		}
		if ( '' === $language ) {
			return self::untracked();
		}

		return array(
			'element'      => array(
				'post_id'   => $post_id,
				'post_type' => (string) $post->post_type,
				'language'  => $language,
				'trid'      => $trid,
			),
			'translations' => $translations,
			'languages'    => $languages,
		);
	}

	/* What the state hash covers: group membership and languages. Titles, statuses and content are left out on purpose, so ordinary edits do not look like conflicts. */
	private static function state( $group ) {
		$translations = array();
		foreach ( $group['translations'] as $row ) {
			$translations[] = array(
				'language'    => $row['language'],
				'post_id'     => $row['post_id'],
				'is_original' => $row['is_original'],
			);
		}
		// WPML does not promise an order, and the hash depends on list order.
		usort(
			$translations,
			static function ( $a, $b ) {
				$order = strcmp( $a['language'], $b['language'] );
				return 0 !== $order ? $order : $a['post_id'] - $b['post_id'];
			}
		);
		return array(
			'element'      => $group['element'],
			'translations' => $translations,
		);
	}

	/* Keyed by language code, in WPML's own order. */
	private static function active_languages() {
		$raw       = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		$list      = is_array( $raw ) ? $raw : array();
		$languages = array();
		foreach ( $list as $key => $language ) {
			$code = self::text( $language, 'language_code' );
			if ( '' === $code ) {
				$code = (string) $key;
			}
			if ( '' !== $code ) {
				$languages[ $code ] = $language;
			}
		}
		return $languages;
	}

	private static function default_language() {
		$code = apply_filters( 'wpml_default_language', null );
		return is_string( $code ) && '' !== $code ? $code : null;
	}

	private static function is_active() {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	private static function inactive() {
		return new WP_Error( 'wpcmcp_wpml_inactive', __( 'WPML is not active on this site.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}

	/* WPML always has a default language, so an empty list means it could not answer, not that nothing is missing. */
	private static function languages_unavailable() {
		return new WP_Error( 'wpcmcp_wpml_languages_unavailable', __( 'WPML did not return its active languages.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}

	private static function untracked() {
		return new WP_Error( 'wpcmcp_wpml_untracked', __( 'WPML gives this post no language or translation group.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}

	/* WPML may return objects or arrays. */
	private static function field( $row, $key ) {
		if ( is_object( $row ) ) {
			return isset( $row->$key ) ? $row->$key : null;
		}
		return is_array( $row ) && isset( $row[ $key ] ) ? $row[ $key ] : null;
	}

	private static function text( $row, $key ) {
		$value = self::field( $row, $key );
		return is_scalar( $value ) ? (string) $value : '';
	}
}
