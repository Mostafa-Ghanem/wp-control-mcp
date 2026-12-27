<?php
/**
 * Version-checked adapter for WPML String Translation.
 *
 * Isolates all WPML String Translation version checks, native capability checks,
 * prepared read-only table queries, and native write/delete API calls.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_WPML_Strings_Adapter {
	const MIN_ST_VERSION = '3.0.0';
	const MAX_ST_VERSION = '5.0.0';
	const ST_CAP         = 'wpml_manage_string_translation';

	/**
	 * Verify that WPML String Translation version is supported.
	 *
	 * @param string|null $version Version string to check (defaults to WPML_ST_VERSION).
	 * @return true|WP_Error
	 */
	public static function check_version( $version = null ) {
		if ( null === $version ) {
			$version = defined( 'WPML_ST_VERSION' ) ? WPML_ST_VERSION : '';
		}
		if ( ! is_string( $version ) || ! preg_match( '/\A[0-9]+(?:\.[0-9]+){1,3}(?:[-+][A-Za-z0-9.-]+)?\z/', $version ) ) {
			return self::error( 'wpcmcp_wpml_st_unsupported', 'The installed WPML String Translation version is invalid or unsupported.', 409 );
		}
		if ( version_compare( $version, self::MIN_ST_VERSION, '<' ) || version_compare( $version, self::MAX_ST_VERSION, '>=' ) ) {
			return self::error( 'wpcmcp_wpml_st_unsupported', 'The installed WPML String Translation version is not supported by this adapter.', 409 );
		}
		return true;
	}

	/**
	 * Verify WPML core, String Translation add-on, version, and read-only tables.
	 *
	 * @return true|WP_Error
	 */
	public static function check_ready() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return self::error( 'wpcmcp_wpml_inactive', 'WPML is not active on this site.', 409 );
		}
		if ( ! defined( 'WPML_ST_VERSION' ) ) {
			return self::error( 'wpcmcp_wpml_st_inactive', 'WPML String Translation is not active on this site.', 409 );
		}
		$version_ok = self::check_version( WPML_ST_VERSION );
		if ( is_wp_error( $version_ok ) ) {
			return $version_ok;
		}
		$tables_ok = self::check_tables();
		if ( is_wp_error( $tables_ok ) ) {
			return $tables_ok;
		}
		return true;
	}

	/**
	 * Verify both WordPress administrator and WPML String Translation native authorization.
	 *
	 * @return true|WP_Error
	 */
	public static function authorize() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( self::ST_CAP ) ) {
			return self::error( 'wpcmcp_forbidden', 'You do not have permission to manage WPML String Translation.', 403 );
		}
		if ( function_exists( 'wpml_st_user_can_manage_strings' ) && true !== wpml_st_user_can_manage_strings() ) {
			return self::error( 'wpcmcp_forbidden', 'WPML String Translation denied authorization for this user.', 403 );
		}
		$native_allowed = apply_filters( 'wpml_st_user_can_manage_string_translation', true );
		if ( true !== $native_allowed ) {
			return self::error( 'wpcmcp_forbidden', 'WPML String Translation denied authorization for this user.', 403 );
		}
		return true;
	}

	/**
	 * Active WPML language codes.
	 *
	 * @return array|WP_Error
	 */
	public static function active_languages() {
		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) || ! $raw ) {
			return self::error( 'wpcmcp_wpml_languages_unavailable', 'WPML did not return its active languages.', 503 );
		}
		$codes = array();
		foreach ( $raw as $key => $row ) {
			$code = '';
			if ( is_object( $row ) && isset( $row->language_code ) && is_scalar( $row->language_code ) ) {
				$code = (string) $row->language_code;
			} elseif ( is_array( $row ) && isset( $row['language_code'] ) && is_scalar( $row['language_code'] ) ) {
				$code = (string) $row['language_code'];
			}
			if ( '' === $code && is_string( $key ) ) {
				$code = $key;
			}
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}
		$codes = array_values( array_unique( $codes ) );
		return $codes ? $codes : self::error( 'wpcmcp_wpml_languages_unavailable', 'WPML did not return its active languages.', 503 );
	}

	/**
	 * Whether native single-translation write API is available.
	 *
	 * @return bool
	 */
	public static function can_write() {
		return function_exists( 'icl_add_string_translation' );
	}

	/**
	 * Whether native single-translation delete API is available (needed to roll back newly added translations).
	 *
	 * @return bool
	 */
	public static function can_delete_translation() {
		if ( function_exists( 'icl_st_delete_string_translation' ) ) {
			return true;
		}
		if ( has_filter( 'wpml_st_delete_string_translation' ) ) {
			return true;
		}
		if ( class_exists( 'WPML_ST_String_Factory' ) && class_exists( 'WPML_ST_String' ) && method_exists( 'WPML_ST_String', 'delete_translation' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Default completed translation status constant.
	 *
	 * @return int
	 */
	public static function default_status() {
		return defined( 'ICL_TM_COMPLETE' ) ? (int) ICL_TM_COMPLETE : 10;
	}

	/**
	 * Prepared read-only search over icl_strings (and optional target language in icl_string_translations).
	 *
	 * @param array $filters Validated search filters.
	 * @return array|WP_Error
	 */
	public static function search( $filters ) {
		global $wpdb;
		$strings_table = self::strings_table();
		$tr_table      = self::translations_table();

		$select = "SELECT s.id, s.language, s.context, s.gettext_context, s.name, s.value";
		$join   = '';
		$args   = array();

		$target_language = isset( $filters['target_language'] ) ? (string) $filters['target_language'] : '';
		if ( '' !== $target_language ) {
			$select .= ", t.id AS translation_id, t.value AS translation_value, t.status AS translation_status";
			$join    = " LEFT JOIN {$tr_table} t ON t.string_id = s.id AND t.language = %s";
			$args[]  = $target_language;
		}

		$where = array( '1 = 1' );
		if ( ! empty( $filters['after_id'] ) ) {
			$where[] = 's.id > %d';
			$args[]  = (int) $filters['after_id'];
		}
		if ( isset( $filters['domain'] ) && '' !== $filters['domain'] ) {
			$where[] = 's.context = %s';
			$args[]  = (string) $filters['domain'];
		}
		if ( isset( $filters['context'] ) && '' !== $filters['context'] ) {
			$where[] = 's.gettext_context = %s';
			$args[]  = (string) $filters['context'];
		}
		if ( isset( $filters['name'] ) && '' !== $filters['name'] ) {
			$where[] = 's.name = %s';
			$args[]  = (string) $filters['name'];
		}
		if ( isset( $filters['source_language'] ) && '' !== $filters['source_language'] ) {
			$where[] = 's.language = %s';
			$args[]  = (string) $filters['source_language'];
		}
		if ( isset( $filters['text'] ) && '' !== $filters['text'] ) {
			$where[] = 's.value LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( (string) $filters['text'] ) . '%';
		}

		$limit  = (int) $filters['per_page'] + 1;
		$args[] = $limit;

		$sql      = "{$select} FROM {$strings_table} s{$join} WHERE " . implode( ' AND ', $where ) . ' ORDER BY s.id ASC LIMIT %d';
		$prepared = $wpdb->prepare( $sql, $args );
		$rows     = $wpdb->get_results( $prepared, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return self::error( 'wpcmcp_wpml_st_read_failed', 'Could not read WPML String Translation records.', 500 );
		}
		return $rows;
	}

	/**
	 * Read one registered string and its target-language translation state.
	 *
	 * @param int    $string_id Registered string ID.
	 * @param string $language  Target language code.
	 * @return array|WP_Error
	 */
	public static function read_state( $string_id, $language ) {
		global $wpdb;
		$string_id = absint( $string_id );
		$language  = (string) $language;
		if ( $string_id < 1 ) {
			return self::error( 'wpcmcp_wpml_string_not_found', 'The WPML string was not found.', 404 );
		}

		$strings_table = self::strings_table();
		$tr_table      = self::translations_table();

		$string_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, language, context, gettext_context, name, value FROM {$strings_table} WHERE id = %d", $string_id ),
			ARRAY_A
		);
		if ( ! is_array( $string_row ) || empty( $string_row['id'] ) ) {
			return self::error( 'wpcmcp_wpml_string_not_found', 'The WPML string was not found.', 404 );
		}

		$tr_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, string_id, language, value, status FROM {$tr_table} WHERE string_id = %d AND language = %s", $string_id, $language ),
			ARRAY_A
		);
		$exists = is_array( $tr_row ) && isset( $tr_row['id'] ) && (int) $tr_row['id'] > 0;

		return self::build_state( $string_row, $language, $exists, $exists ? $tr_row : null );
	}

	/**
	 * Build canonical state array from raw string + translation rows.
	 *
	 * @param array      $string_row Raw icl_strings row.
	 * @param string     $language   Target language code.
	 * @param bool       $exists     Whether target translation row exists.
	 * @param array|null $tr_row     Raw icl_string_translations row or null.
	 * @return array
	 */
	public static function build_state( $string_row, $language, $exists, $tr_row = null ) {
		$string_id       = (int) $string_row['id'];
		$domain          = isset( $string_row['context'] ) ? (string) $string_row['context'] : '';
		$context         = isset( $string_row['gettext_context'] ) ? (string) $string_row['gettext_context'] : '';
		$name            = isset( $string_row['name'] ) ? (string) $string_row['name'] : '';
		$source_language = isset( $string_row['language'] ) ? (string) $string_row['language'] : '';
		$source_value    = isset( $string_row['value'] ) ? (string) $string_row['value'] : '';

		$source_fingerprint = hash(
			'sha256',
			wp_json_encode(
				array(
					'id'              => $string_id,
					'domain'          => $domain,
					'context'         => $context,
					'name'            => $name,
					'source_language' => $source_language,
					'source_value'    => $source_value,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);

		return array(
			'string_id'          => $string_id,
			'language'           => (string) $language,
			'domain'             => $domain,
			'context'            => $context,
			'name'               => $name,
			'source_language'    => $source_language,
			'source_fingerprint' => $source_fingerprint,
			'exists'             => (bool) $exists,
			'value'              => $exists && is_array( $tr_row ) && isset( $tr_row['value'] ) ? (string) $tr_row['value'] : null,
			'status'             => $exists && is_array( $tr_row ) && isset( $tr_row['status'] ) ? (int) $tr_row['status'] : null,
			'translation_id'     => $exists && is_array( $tr_row ) && isset( $tr_row['id'] ) ? (int) $tr_row['id'] : 0,
		);
	}

	/**
	 * Add or update one target-language translation via WPML ST native API.
	 *
	 * @param int    $string_id Registered string ID.
	 * @param string $language  Target language code.
	 * @param string $value     Plain-text translation value.
	 * @param int    $status    WPML translation status.
	 * @return true|WP_Error
	 */
	public static function set_translation( $string_id, $language, $value, $status ) {
		if ( ! self::can_write() ) {
			return self::error( 'wpcmcp_wpml_st_write_unavailable', 'WPML String Translation write API is unavailable.', 409 );
		}
		$written = icl_add_string_translation( (int) $string_id, (string) $language, (string) $value, (int) $status );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		if ( empty( $written ) ) {
			return self::error( 'wpcmcp_wpml_st_write_failed', 'WPML String Translation did not confirm the translation write.', 500 );
		}
		return true;
	}

	/**
	 * Delete one target-language translation via WPML ST native API (for rollback to absent state).
	 *
	 * @param int    $string_id Registered string ID.
	 * @param string $language  Target language code.
	 * @return true|WP_Error
	 */
	public static function delete_translation( $string_id, $language ) {
		if ( ! self::can_delete_translation() ) {
			return self::error( 'wpcmcp_wpml_st_rollback_unavailable', 'WPML String Translation cannot delete a single target translation for rollback.', 409 );
		}
		$string_id = (int) $string_id;
		$language  = (string) $language;
		if ( function_exists( 'icl_st_delete_string_translation' ) ) {
			$deleted = icl_st_delete_string_translation( $string_id, $language );
			return is_wp_error( $deleted ) ? $deleted : ( false === $deleted ? self::error( 'wpcmcp_wpml_st_delete_failed', 'Could not delete target string translation.', 500 ) : true );
		}
		if ( has_filter( 'wpml_st_delete_string_translation' ) ) {
			do_action( 'wpml_st_delete_string_translation', $string_id, $language );
			return true;
		}
		if ( class_exists( 'WPML_ST_String_Factory' ) ) {
			$factory = new WPML_ST_String_Factory( $GLOBALS['wpdb'] );
			$string  = $factory->find_by_id( $string_id );
			if ( is_object( $string ) && method_exists( $string, 'delete_translation' ) ) {
				$string->delete_translation( $language );
				return true;
			}
		}
		return self::error( 'wpcmcp_wpml_st_rollback_unavailable', 'WPML String Translation cannot delete a single target translation for rollback.', 409 );
	}

	private static function check_tables() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! is_string( $wpdb->prefix ) ) {
			return self::error( 'wpcmcp_wpml_st_unavailable', 'WordPress database handle is unavailable.', 503 );
		}
		foreach ( array( self::strings_table(), self::translations_table() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $found !== $table ) {
				return self::error( 'wpcmcp_wpml_st_tables_missing', 'WPML String Translation database tables are missing.', 409 );
			}
		}
		return true;
	}

	private static function strings_table() {
		global $wpdb;
		return $wpdb->prefix . 'icl_strings';
	}

	private static function translations_table() {
		global $wpdb;
		return $wpdb->prefix . 'icl_string_translations';
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => (int) $status ) );
	}
}
