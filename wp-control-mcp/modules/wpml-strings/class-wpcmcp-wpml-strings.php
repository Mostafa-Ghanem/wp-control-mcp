<?php
/**
 * WPML String Translation abilities: wpml-strings-search and wpml-string-translate.
 *
 * Uses WPCMCP_WPML_Strings_Adapter for version checks, prepared read-only search,
 * native writes/deletes, and exact checkpoint restoration.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_WPML_Strings {
	const RESOURCE_TYPE  = 'wpml_string_translation';
	const CAPABILITY     = 'manage_options';
	const DEFAULT_LIMIT  = 20;
	const MAX_LIMIT      = 50;
	const MAX_FILTER_LEN = 200;
	const MAX_VALUE_LEN  = 4096;
	const ALLOWED_STATUS = array( 1, 2, 3, 10 );

	public static function abilities() {
		return array(
			array(
				'name'          => 'wpml-strings-search',
				'label'         => 'Search WPML Strings',
				'description'   => 'Search registered WPML String Translation entries by domain, context, name, source language, or literal text substring. Returns stable ID-ordered pages (default 20, max 50) with a continuation cursor and optional target_language translation projection and state_hash. Requires WPML, String Translation, manage_options, and wpml_manage_string_translation. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'search_strings' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'domain'          => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_FILTER_LEN ),
						'context'         => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_FILTER_LEN ),
						'name'            => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_FILTER_LEN ),
						'source_language' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35 ),
						'text'            => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_FILTER_LEN ),
						'target_language' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35 ),
						'per_page'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT ),
						'cursor'          => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64 ),
					),
					'additionalProperties' => false,
				),
				'output_schema' => self::search_output_schema(),
				'keywords'      => array( 'wpml', 'string', 'strings', 'translation', 'gettext', 'search' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'wpml-string-translate',
				'label'         => 'Translate WPML String',
				'description'   => 'Add or update a single target-language translation for a registered WPML string_id. Rejects the source language and unsafe markup while preserving bounded UTF-8 plain text, punctuation, whitespace, and placeholders. Call with dry_run=true first, then confirm=true with expected_state_hash. Requires WPML, String Translation, manage_options, and wpml_manage_string_translation.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'translate_string' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'string_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'language'  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35 ),
						'value'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_VALUE_LEN ),
						'status'    => array( 'type' => 'integer', 'enum' => self::ALLOWED_STATUS ),
					),
					array( 'string_id', 'language', 'value' )
				),
				'output_schema' => self::translate_output_schema(),
				'keywords'      => array( 'wpml', 'string', 'translate', 'translation', 'gettext' ),
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
		add_filter( 'wpcmcp_guardrail_resource_targets', array( __CLASS__, 'guardrail_resource_targets' ), 10, 3 );
	}

	public static function register_restorer( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = array(
			'read'    => static function ( $resource_id ) { return self::checkpoint_read( (string) $resource_id ); },
			'restore' => static function ( $resource_id, $state ) { return self::checkpoint_restore( (string) $resource_id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_state( $now, $state ); },
			'public'  => static function ( $state ) { return self::public_state( $state ); },
		);
		return $restorers;
	}

	public static function guardrail_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		$targets['grenada-wp-control/wpml-string-translate'] = static function ( $input ) {
			if ( ! is_array( $input ) || ! isset( $input['string_id'], $input['language'] ) ) {
				return null;
			}
			$sid = is_int( $input['string_id'] ) ? $input['string_id'] : ( is_string( $input['string_id'] ) && ctype_digit( $input['string_id'] ) ? (int) $input['string_id'] : 0 );
			if ( $sid < 1 || ! is_string( $input['language'] ) || ! self::valid_language_token( $input['language'] ) ) {
				return null;
			}
			return apply_filters( 'wpcmcp_guardrail_resource_targets', null, self::RESOURCE_TYPE, $sid . ':' . $input['language'] );
		};
		return $targets;
	}

	/**
	 * Strings are site-wide; malformed or ambiguous resource IDs fail closed (null).
	 */
	public static function guardrail_resource_targets( $targets, $resource_type, $resource_id ) {
		if ( self::RESOURCE_TYPE !== $resource_type ) {
			return $targets;
		}
		if ( null === self::parse_resource_id( (string) $resource_id ) ) {
			return null;
		}
		$types = function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ), 'names' ) : array();
		$types = is_array( $types ) ? array_values( array_filter( $types, 'is_string' ) ) : array();
		$posts = array();
		if ( 'page' === get_option( 'show_on_front' ) ) {
			foreach ( array( get_option( 'page_on_front' ), get_option( 'page_for_posts' ) ) as $id ) {
				$id = absint( $id );
				if ( $id > 0 ) {
					$posts[] = $id;
				}
			}
		}
		return array(
			'posts' => array_values( array_unique( $posts ) ),
			'types' => array_values( array_unique( $types ) ),
			'areas' => array(),
			'site'  => true,
		);
	}

	public static function search_strings( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$allowed = array( 'domain', 'context', 'name', 'source_language', 'text', 'target_language', 'per_page', 'cursor' );
		if ( ! self::only_keys( $input, $allowed ) ) {
			return self::error( 'wpcmcp_wpml_string_input_invalid', 'The WPML strings search input contains an unsupported field.', 400 );
		}

		$ready = WPCMCP_WPML_Strings_Adapter::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = WPCMCP_WPML_Strings_Adapter::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$filters = array(
			'per_page' => self::DEFAULT_LIMIT,
			'after_id' => 0,
		);
		if ( array_key_exists( 'per_page', $input ) ) {
			if ( ! is_int( $input['per_page'] ) || $input['per_page'] < 1 || $input['per_page'] > self::MAX_LIMIT ) {
				return self::error( 'wpcmcp_wpml_string_input_invalid', 'per_page must be an integer between 1 and 50.', 400 );
			}
			$filters['per_page'] = $input['per_page'];
		}
		if ( array_key_exists( 'cursor', $input ) ) {
			$after_id = self::decode_cursor( $input['cursor'] );
			if ( null === $after_id ) {
				return self::error( 'wpcmcp_wpml_string_cursor_invalid', 'The continuation cursor is invalid.', 400 );
			}
			$filters['after_id'] = $after_id;
		}
		foreach ( array( 'domain', 'context', 'name', 'text' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				if ( ! is_string( $input[ $key ] ) || '' === $input[ $key ] || ! self::within_length( $input[ $key ], self::MAX_FILTER_LEN ) || false !== strpos( $input[ $key ], "\0" ) ) {
					return self::error( 'wpcmcp_wpml_string_input_invalid', 'A search filter value is invalid or exceeds its bound.', 400 );
				}
				$filters[ $key ] = $input[ $key ];
			}
		}
		foreach ( array( 'source_language', 'target_language' ) as $lang_key ) {
			if ( array_key_exists( $lang_key, $input ) ) {
				if ( ! is_string( $input[ $lang_key ] ) || ! self::valid_language_token( $input[ $lang_key ] ) ) {
					return self::error( 'wpcmcp_wpml_string_input_invalid', 'A language filter is invalid.', 400 );
				}
				$filters[ $lang_key ] = $input[ $lang_key ];
			}
		}

		$target_language = isset( $filters['target_language'] ) ? $filters['target_language'] : '';
		if ( '' !== $target_language ) {
			$languages = WPCMCP_WPML_Strings_Adapter::active_languages();
			if ( is_wp_error( $languages ) ) {
				return $languages;
			}
			if ( ! in_array( $target_language, $languages, true ) ) {
				return self::error( 'wpcmcp_wpml_language_unknown', 'The target language is not active in WPML.', 400 );
			}
		}

		$rows = WPCMCP_WPML_Strings_Adapter::search( $filters );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$has_more = count( $rows ) > $filters['per_page'];
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $filters['per_page'] );
		}

		$items   = array();
		$last_id = 0;
		foreach ( $rows as $row ) {
			$sid     = (int) $row['id'];
			$last_id = $sid;
			$item    = array(
				'string_id'       => $sid,
				'domain'          => isset( $row['context'] ) ? (string) $row['context'] : '',
				'context'         => isset( $row['gettext_context'] ) ? (string) $row['gettext_context'] : '',
				'name'            => isset( $row['name'] ) ? (string) $row['name'] : '',
				'source_language' => isset( $row['language'] ) ? (string) $row['language'] : '',
				'source_value'    => isset( $row['value'] ) ? (string) $row['value'] : '',
			);
			if ( '' !== $target_language ) {
				$exists = isset( $row['translation_id'] ) && null !== $row['translation_id'] && (int) $row['translation_id'] > 0;
				$tr_row = $exists ? array(
					'id'     => (int) $row['translation_id'],
					'value'  => isset( $row['translation_value'] ) ? (string) $row['translation_value'] : '',
					'status' => isset( $row['translation_status'] ) ? (int) $row['translation_status'] : 0,
				) : null;
				$state  = WPCMCP_WPML_Strings_Adapter::build_state( $row, $target_language, $exists, $tr_row );

				$item['translation'] = array(
					'language'   => $target_language,
					'exists'     => $exists,
					'value'      => $exists ? (string) $tr_row['value'] : null,
					'status'     => $exists ? (int) $tr_row['status'] : null,
					'value_hash' => $exists ? hash( 'sha256', (string) $tr_row['value'] ) : null,
				);
				$item['state_hash'] = WPCMCP_Guard::state_hash( $state );
			}
			$items[] = $item;
		}

		return array(
			'items'       => $items,
			'has_more'    => $has_more,
			'next_cursor' => $has_more && $last_id > 0 ? self::encode_cursor( $last_id ) : null,
		);
	}

	public static function translate_string( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$allowed = array( 'string_id', 'language', 'value', 'status', 'confirm', 'dry_run', 'expected_state_hash' );
		if ( ! self::only_keys( $input, $allowed ) || ! isset( $input['string_id'], $input['language'], $input['value'] ) ) {
			return self::error( 'wpcmcp_wpml_string_input_invalid', 'The string translation request is invalid.', 400 );
		}
		if ( ! is_int( $input['string_id'] ) || $input['string_id'] < 1 || ! is_string( $input['language'] ) || ! self::valid_language_token( $input['language'] ) ) {
			return self::error( 'wpcmcp_wpml_string_input_invalid', 'string_id and language must be valid.', 400 );
		}
		$validated_value = self::validate_plain_text( $input['value'] );
		if ( is_wp_error( $validated_value ) ) {
			return $validated_value;
		}
		$status = WPCMCP_WPML_Strings_Adapter::default_status();
		if ( array_key_exists( 'status', $input ) ) {
			if ( ! is_int( $input['status'] ) || ! in_array( $input['status'], self::ALLOWED_STATUS, true ) ) {
				return self::error( 'wpcmcp_wpml_string_input_invalid', 'The translation status is invalid.', 400 );
			}
			$status = $input['status'];
		}

		$ready = WPCMCP_WPML_Strings_Adapter::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = WPCMCP_WPML_Strings_Adapter::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$string_id   = (int) $input['string_id'];
		$language    = (string) $input['language'];
		$resource_id = $string_id . ':' . $language;

		$languages = WPCMCP_WPML_Strings_Adapter::active_languages();
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		if ( ! in_array( $language, $languages, true ) ) {
			return self::error( 'wpcmcp_wpml_language_unknown', 'The target language is not active in WPML.', 400 );
		}

		$initial = WPCMCP_WPML_Strings_Adapter::read_state( $string_id, $language );
		if ( is_wp_error( $initial ) ) {
			return $initial;
		}
		if ( $language === (string) $initial['source_language'] ) {
			return self::error( 'wpcmcp_wpml_same_language', 'Target language cannot match the string source language.', 409 );
		}

		$is_noop = ! empty( $initial['exists'] )
			&& (string) $initial['value'] === $validated_value
			&& (int) $initial['status'] === $status;

		if ( ! $is_noop ) {
			if ( ! WPCMCP_WPML_Strings_Adapter::can_write() ) {
				return self::error( 'wpcmcp_wpml_st_write_unavailable', 'WPML String Translation write API is unavailable.', 409 );
			}
			if ( ! empty( $initial['exists'] ) && null === $initial['value'] ) {
				return self::error( 'wpcmcp_wpml_st_rollback_unavailable', 'This translation has no value yet, for example because it waits for a translator, and the native API could not restore that.', 409 );
			}
			if ( empty( $initial['exists'] ) && ! WPCMCP_WPML_Strings_Adapter::can_delete_translation() ) {
				return self::error( 'wpcmcp_wpml_st_rollback_unavailable', 'Adding a new string translation is blocked because native single-translation deletion is unavailable for rollback.', 409 );
			}
		}

		$applied_noop = false;
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'wpml-string-translate',
				'operation'     => 'translate',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => $resource_id,
				'input'         => $input,
				'read'          => static function () use ( $string_id, $language ) {
					return WPCMCP_WPML_Strings_Adapter::read_state( $string_id, $language );
				},
				'apply'         => static function ( $before ) use ( $string_id, $language, $validated_value, $status, &$applied_noop ) {
					if ( ! empty( $before['exists'] ) && (string) $before['value'] === $validated_value && (int) $before['status'] === $status ) {
						$applied_noop = true;
						return true;
					}
					if ( empty( $before['exists'] ) && ! WPCMCP_WPML_Strings_Adapter::can_delete_translation() ) {
						return self::error( 'wpcmcp_wpml_st_rollback_unavailable', 'Native single-translation deletion is unavailable for rollback.', 409 );
					}
					return WPCMCP_WPML_Strings_Adapter::set_translation( $string_id, $language, $validated_value, $status );
				},
				'verify'        => static function ( $after, $before ) use ( $validated_value, $status ) {
					return is_array( $after )
						&& (string) $after['source_fingerprint'] === (string) $before['source_fingerprint']
						&& true === (bool) $after['exists']
						&& (string) $after['value'] === $validated_value
						&& (int) $after['status'] === $status;
				},
				'restore'       => static function ( $before ) use ( $string_id, $language ) {
					return self::restore_translation( $string_id, $language, $before );
				},
				'same'          => array( __CLASS__, 'same_state' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'applied'          => (bool) $result['applied'],
			'dry_run'          => (bool) $result['dry_run'],
			'no_op'            => $result['dry_run'] ? $is_noop : $applied_noop,
			'string_id'        => $string_id,
			'language'         => $language,
			'state_hash'       => (string) $result['state_hash'],
			'checkpoint_id'    => (int) $result['checkpoint_id'],
			'audit_request_id' => (string) $result['audit_request_id'],
			'before'           => self::public_state( $result['before'] ),
			'after'            => self::public_state( $result['after'] ),
		);
	}

	private static function checkpoint_read( $resource_id ) {
		$ready = WPCMCP_WPML_Strings_Adapter::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = WPCMCP_WPML_Strings_Adapter::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$parsed = self::parse_resource_id( $resource_id );
		if ( null === $parsed ) {
			return self::error( 'wpcmcp_wpml_string_resource_invalid', 'The string translation checkpoint resource ID is invalid.', 400 );
		}
		$languages = WPCMCP_WPML_Strings_Adapter::active_languages();
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		if ( ! in_array( $parsed['language'], $languages, true ) ) {
			return self::error( 'wpcmcp_wpml_language_unknown', 'The checkpoint target language is no longer active in WPML.', 409 );
		}
		return WPCMCP_WPML_Strings_Adapter::read_state( $parsed['string_id'], $parsed['language'] );
	}

	private static function checkpoint_restore( $resource_id, $state ) {
		$current = self::checkpoint_read( $resource_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$parsed = self::parse_resource_id( $resource_id );
		if ( ! is_array( $state ) || ! isset( $state['string_id'], $state['language'], $state['source_fingerprint'], $state['exists'] ) ) {
			return self::error( 'wpcmcp_wpml_string_checkpoint_invalid', 'The string translation checkpoint state is invalid.', 409 );
		}
		if ( (int) $state['string_id'] !== $parsed['string_id'] || (string) $state['language'] !== $parsed['language'] ) {
			return self::error( 'wpcmcp_wpml_string_checkpoint_invalid', 'The checkpoint state does not match the resource identity.', 409 );
		}
		if ( (string) $state['source_fingerprint'] !== (string) $current['source_fingerprint'] ) {
			return self::error( 'wpcmcp_wpml_string_source_changed', 'The source string changed since the checkpoint was recorded.', 409 );
		}
		if ( ! empty( $state['exists'] ) ) {
			if ( ! isset( $state['value'], $state['status'] ) || ! is_string( $state['value'] ) || ! is_int( $state['status'] ) ) {
				return self::error( 'wpcmcp_wpml_string_checkpoint_invalid', 'The checkpoint translation value or status is invalid.', 409 );
			}
			// Not checked as client input: WPML already had this value, which may hold markup or be longer than this tool writes.
		}
		return self::restore_translation( $parsed['string_id'], $parsed['language'], $state );
	}

	private static function restore_translation( $string_id, $language, $state ) {
		if ( empty( $state['exists'] ) ) {
			return WPCMCP_WPML_Strings_Adapter::delete_translation( $string_id, $language );
		}
		return WPCMCP_WPML_Strings_Adapter::set_translation( $string_id, $language, (string) $state['value'], (int) $state['status'] );
	}

	public static function same_state( $now, $state ) {
		if ( ! is_array( $now ) || ! is_array( $state ) ) {
			return false;
		}
		return (int) ( $now['string_id'] ?? 0 ) === (int) ( $state['string_id'] ?? -1 )
			&& (string) ( $now['language'] ?? '' ) === (string) ( $state['language'] ?? '' )
			&& (string) ( $now['source_fingerprint'] ?? '' ) === (string) ( $state['source_fingerprint'] ?? '' )
			&& (bool) ( $now['exists'] ?? false ) === (bool) ( $state['exists'] ?? false )
			&& ( $now['value'] ?? null ) === ( $state['value'] ?? null )
			&& ( $now['status'] ?? null ) === ( $state['status'] ?? null );
	}

	/**
	 * Safe public checkpoint view: redacts raw translation text and exposes only hashes/metadata.
	 */
	public static function public_state( $state ) {
		if ( ! is_array( $state ) ) {
			return array();
		}
		$exists = ! empty( $state['exists'] );
		$value  = $exists && isset( $state['value'] ) && is_string( $state['value'] ) ? $state['value'] : null;
		return array(
			'string_id'          => isset( $state['string_id'] ) ? (int) $state['string_id'] : 0,
			'language'           => isset( $state['language'] ) ? (string) $state['language'] : '',
			'domain'             => isset( $state['domain'] ) ? (string) $state['domain'] : '',
			'context'            => isset( $state['context'] ) ? (string) $state['context'] : '',
			'name'               => isset( $state['name'] ) ? (string) $state['name'] : '',
			'source_language'    => isset( $state['source_language'] ) ? (string) $state['source_language'] : '',
			'source_fingerprint' => isset( $state['source_fingerprint'] ) ? (string) $state['source_fingerprint'] : '',
			'exists'             => $exists,
			'status'             => $exists && isset( $state['status'] ) ? (int) $state['status'] : null,
			'value_hash'         => null !== $value ? hash( 'sha256', $value ) : null,
			'value_length'       => null !== $value ? strlen( $value ) : 0,
		);
	}

	private static function validate_plain_text( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! self::within_length( $value, self::MAX_VALUE_LEN ) ) {
			return self::error( 'wpcmcp_wpml_string_value_invalid', 'Translation value must be a non-empty bounded UTF-8 string.', 400 );
		}
		if ( false !== strpos( $value, "\0" ) || preg_match( '/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
			return self::error( 'wpcmcp_wpml_string_value_invalid', 'Translation value must be valid UTF-8 plain text without control characters.', 400 );
		}
		if ( preg_match( '#<[a-z!/?]#i', $value ) ) {
			return self::error( 'wpcmcp_wpml_string_value_invalid', 'HTML or markup tags are not allowed in plain-text string translations.', 400 );
		}
		return $value;
	}

	/** Valid UTF-8 of at most this many characters, as maxLength in the schema counts them. */
	private static function within_length( $text, $max ) {
		$length = preg_match_all( '/./us', $text );
		return false !== $length && $length <= $max;
	}

	private static function parse_resource_id( $resource_id ) {
		if ( ! preg_match( '/\A([1-9][0-9]*):([A-Za-z0-9_-]{1,35})\z/', $resource_id, $m ) ) {
			return null;
		}
		return array(
			'string_id' => (int) $m[1],
			'language'  => (string) $m[2],
		);
	}

	private static function valid_language_token( $code ) {
		return is_string( $code ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,35}\z/', $code );
	}

	private static function encode_cursor( $last_id ) {
		return 'id:' . (int) $last_id;
	}

	private static function decode_cursor( $cursor ) {
		if ( ! is_string( $cursor ) || ! preg_match( '/\Aid:([1-9][0-9]*)\z/', $cursor, $m ) ) {
			return null;
		}
		return (int) $m[1];
	}

	private static function search_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'string_id'       => array( 'type' => 'integer' ),
							'domain'          => array( 'type' => 'string' ),
							'context'         => array( 'type' => 'string' ),
							'name'            => array( 'type' => 'string' ),
							'source_language' => array( 'type' => 'string' ),
							'source_value'    => array( 'type' => 'string' ),
							'translation'     => array(
								'type'                 => 'object',
								'properties'           => array(
									'language'   => array( 'type' => 'string' ),
									'exists'     => array( 'type' => 'boolean' ),
									'value'      => array( 'type' => array( 'string', 'null' ) ),
									'status'     => array( 'type' => array( 'integer', 'null' ) ),
									'value_hash' => array( 'type' => array( 'string', 'null' ) ),
								),
								'required'             => array( 'language', 'exists', 'value', 'status', 'value_hash' ),
								'additionalProperties' => false,
							),
							'state_hash'      => array( 'type' => 'string' ),
						),
						'required'             => array( 'string_id', 'domain', 'context', 'name', 'source_language', 'source_value' ),
						'additionalProperties' => false,
					),
				),
				'has_more'    => array( 'type' => 'boolean' ),
				'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
			),
			'required'             => array( 'items', 'has_more', 'next_cursor' ),
			'additionalProperties' => false,
		);
	}

	private static function translate_output_schema() {
		$public_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'string_id'          => array( 'type' => 'integer' ),
				'language'           => array( 'type' => 'string' ),
				'domain'             => array( 'type' => 'string' ),
				'context'            => array( 'type' => 'string' ),
				'name'               => array( 'type' => 'string' ),
				'source_language'    => array( 'type' => 'string' ),
				'source_fingerprint' => array( 'type' => 'string' ),
				'exists'             => array( 'type' => 'boolean' ),
				'status'             => array( 'type' => array( 'integer', 'null' ) ),
				'value_hash'         => array( 'type' => array( 'string', 'null' ) ),
				'value_length'       => array( 'type' => 'integer' ),
			),
			'required'             => array( 'string_id', 'language', 'domain', 'context', 'name', 'source_language', 'source_fingerprint', 'exists', 'status', 'value_hash', 'value_length' ),
			'additionalProperties' => false,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'no_op'            => array( 'type' => 'boolean' ),
				'string_id'        => array( 'type' => 'integer' ),
				'language'         => array( 'type' => 'string' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'before'           => $public_schema,
				'after'            => $public_schema,
			),
			'required'             => array( 'applied', 'dry_run', 'no_op', 'string_id', 'language', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after' ),
			'additionalProperties' => false,
		);
	}

	private static function only_keys( $data, $allowed ) {
		if ( ! is_array( $data ) ) {
			return false;
		}
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => (int) $status ) );
	}
}
