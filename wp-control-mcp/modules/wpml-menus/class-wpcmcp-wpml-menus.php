<?php
/**
 * WPML Menu Translation abilities: wpml-menu-translations-get and wpml-menu-link.
 *
 * Converts public nav_menu term IDs to term_taxonomy_id values for WPML taxonomy hooks
 * (tax_nav_menu / nav_menu), leaves all WPML table writes to native APIs, and guards
 * both writes and manual checkpoint restores under the menus guardrail area.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_WPML_Menus {
	const RESOURCE_TYPE = 'wpml_menu_translation';
	const CAPABILITY    = 'edit_theme_options';
	const WPML_MENU_CAP = 'wpml_manage_navigation';
	const TAXONOMY      = 'nav_menu';
	const ELEMENT_TYPE  = 'tax_nav_menu';

	public static function abilities() {
		return array(
			array(
				'name'          => 'wpml-menu-translations-get',
				'label'         => 'Get WPML Menu Translations',
				'description'   => 'Read a classic navigation menu and its WPML translation group membership across active languages, exposing term_taxonomy_id, language, source_language, trid, missing_languages, and state_hash. Requires WPML, edit_theme_options, and wpml_manage_navigation. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'get_menu_translations' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'menu_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Classic nav_menu term ID.' ),
					),
					'required'             => array( 'menu_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::get_output_schema(),
				'keywords'      => array( 'wpml', 'menu', 'menus', 'navigation', 'translation', 'trid' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'wpml-menu-link',
				'label'         => 'Link WPML Menu Translation',
				'description'   => 'Link an existing standalone or unassigned classic navigation menu into a source menu WPML translation group for a missing active language. Refuses self-linking, occupied slots, and moves from another populated group. Call with dry_run=true first, then confirm=true with expected_state_hash. Requires WPML, edit_theme_options, and wpml_manage_navigation.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'link_menu' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'source_menu_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Source nav_menu term ID whose WPML group receives the translation.' ),
						'menu_id'        => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Target nav_menu term ID to link into the source group.' ),
						'language'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 35, 'description' => 'Active WPML language code to assign to menu_id.' ),
						'trid'           => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Optional trid assertion that must match the source menu group.' ),
					),
					array( 'source_menu_id', 'menu_id', 'language' )
				),
				'output_schema' => self::link_output_schema(),
				'keywords'      => array( 'wpml', 'menu', 'menus', 'navigation', 'translation', 'link' ),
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
			'same'    => static function ( $now, $state ) { return self::same_assignment( $now, $state ); },
			'public'  => static function ( $state ) { return self::public_state( $state ); },
		);
		return $restorers;
	}

	public static function guardrail_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		$targets['grenada-wp-control/wpml-menu-link'] = static function ( $input ) {
			if ( ! is_array( $input ) || ! isset( $input['source_menu_id'], $input['menu_id'] ) ) {
				return null;
			}
			$src = is_int( $input['source_menu_id'] ) ? $input['source_menu_id'] : ( is_string( $input['source_menu_id'] ) && ctype_digit( $input['source_menu_id'] ) ? (int) $input['source_menu_id'] : 0 );
			$dst = is_int( $input['menu_id'] ) ? $input['menu_id'] : ( is_string( $input['menu_id'] ) && ctype_digit( $input['menu_id'] ) ? (int) $input['menu_id'] : 0 );
			if ( $src < 1 || $dst < 1 ) {
				return null;
			}
			return apply_filters( 'wpcmcp_guardrail_resource_targets', null, self::RESOURCE_TYPE, $src . ':' . $dst );
		};
		return $targets;
	}

	public static function guardrail_resource_targets( $targets, $resource_type, $resource_id ) {
		if ( self::RESOURCE_TYPE !== $resource_type ) {
			return $targets;
		}
		if ( null === self::parse_resource_id( (string) $resource_id ) ) {
			return null;
		}
		return array(
			'posts' => array(),
			'types' => array(),
			'areas' => array( 'menus' ),
		);
	}

	public static function get_menu_translations( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! self::only_keys( $input, array( 'menu_id' ) ) || ! isset( $input['menu_id'] ) || ! is_int( $input['menu_id'] ) || $input['menu_id'] < 1 ) {
			return self::error( 'wpcmcp_wpml_menu_input_invalid', 'A valid menu_id is required.', 400 );
		}
		$ready = self::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = self::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$menu_id = (int) $input['menu_id'];
		$group   = self::in_all_languages( static function () use ( $menu_id ) { return self::load_menu_group( $menu_id ); } );
		if ( is_wp_error( $group ) ) {
			return $group;
		}

		$present = array_column( $group['translations'], 'language' );
		$missing = array();
		foreach ( $group['active_languages'] as $code ) {
			if ( ! in_array( $code, $present, true ) ) {
				$missing[] = $code;
			}
		}

		$hash_state = array(
			'menu'         => $group['menu'],
			'translations' => $group['translations'],
		);

		return array(
			'menu'              => $group['menu'],
			'translations'      => $group['translations'],
			'missing_languages' => $missing,
			'state_hash'        => WPCMCP_Guard::state_hash( $hash_state ),
		);
	}

	public static function link_menu( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$allowed = array( 'source_menu_id', 'menu_id', 'language', 'trid', 'confirm', 'dry_run', 'expected_state_hash' );
		if ( ! self::only_keys( $input, $allowed ) || ! isset( $input['source_menu_id'], $input['menu_id'], $input['language'] ) ) {
			return self::error( 'wpcmcp_wpml_menu_input_invalid', 'source_menu_id, menu_id, and language are required.', 400 );
		}
		if ( ! is_int( $input['source_menu_id'] ) || $input['source_menu_id'] < 1 || ! is_int( $input['menu_id'] ) || $input['menu_id'] < 1 || ! is_string( $input['language'] ) || ! self::valid_language_token( $input['language'] ) ) {
			return self::error( 'wpcmcp_wpml_menu_input_invalid', 'Invalid menu ID or language code.', 400 );
		}
		$expected_trid = null;
		if ( array_key_exists( 'trid', $input ) ) {
			if ( ! is_int( $input['trid'] ) || $input['trid'] < 1 ) {
				return self::error( 'wpcmcp_wpml_menu_input_invalid', 'trid must be a positive integer when supplied.', 400 );
			}
			$expected_trid = (int) $input['trid'];
		}

		$ready = self::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = self::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$source_menu_id = (int) $input['source_menu_id'];
		$target_menu_id = (int) $input['menu_id'];
		$language       = (string) $input['language'];
		$resource_id    = $source_menu_id . ':' . $target_menu_id;

		if ( $source_menu_id === $target_menu_id ) {
			return self::error( 'wpcmcp_wpml_menu_self_link', 'A menu cannot be linked as its own translation.', 409 );
		}

		$initial = self::read_pair_state( $source_menu_id, $target_menu_id );
		if ( is_wp_error( $initial ) ) {
			return $initial;
		}

		$check = self::validate_link_plan( $initial, $language, $expected_trid );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$is_noop = true === $check['no_op'];

		$applied_noop = false;
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'wpml-menu-link',
				'operation'     => 'link_menu',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => $resource_id,
				'input'         => $input,
				'read'          => static function () use ( $source_menu_id, $target_menu_id ) {
					return self::read_pair_state( $source_menu_id, $target_menu_id );
				},
				'apply'         => static function ( $before ) use ( $language, $expected_trid, &$applied_noop ) {
					$plan = self::validate_link_plan( $before, $language, $expected_trid );
					if ( is_wp_error( $plan ) ) {
						return $plan;
					}
					if ( true === $plan['no_op'] ) {
						$applied_noop = true;
						return true;
					}
					return self::apply_element_language(
						(int) $before['target_prior']['term_taxonomy_id'],
						(int) $before['source_group']['trid'],
						$language,
						(string) $before['source_group']['language']
					);
				},
				'verify'        => static function ( $after, $before ) use ( $language ) {
					return self::verify_linked_state( $after, $before, $language );
				},
				'restore'       => static function ( $before ) {
					return self::restore_pair_state( $before );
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
			'source_menu_id'   => $source_menu_id,
			'menu_id'          => $target_menu_id,
			'language'         => $language,
			'trid'             => (int) $result['after']['source_group']['trid'],
			'state_hash'       => (string) $result['state_hash'],
			'checkpoint_id'    => (int) $result['checkpoint_id'],
			'audit_request_id' => (string) $result['audit_request_id'],
			'before'           => self::public_state( $result['before'] ),
			'after'            => self::public_state( $result['after'] ),
		);
	}

	/**
	 * Run a read with all WPML languages on. In one language WPML replaces a menu by its translation, hides the menus of
	 * the other languages and translates the theme locations.
	 */
	private static function in_all_languages( $callback ) {
		$language = apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', 'all' );
		try {
			return $callback();
		} finally {
			do_action( 'wpml_switch_language', $language );
		}
	}

	private static function validate_link_plan( $state, $language, $expected_trid ) {
		$languages = self::active_languages();
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		if ( ! in_array( $language, $languages, true ) ) {
			return self::error( 'wpcmcp_wpml_language_unknown', 'The requested language is not active in WPML.', 400 );
		}

		$source_trid = (int) $state['source_group']['trid'];
		$source_lang = (string) $state['source_group']['language'];
		if ( null !== $expected_trid && $expected_trid !== $source_trid ) {
			return self::error( 'wpcmcp_wpml_menu_trid_mismatch', 'The source menu trid does not match the asserted trid.', 409 );
		}
		if ( $language === $source_lang ) {
			return self::error( 'wpcmcp_wpml_same_language', 'Target language cannot match the source menu language.', 409 );
		}

		$prior = $state['target_prior'];
		/* Identical link: target is already in source group at this language with source_lang as source. */
		if ( ! empty( $prior['assigned'] ) && (int) $prior['trid'] === $source_trid && (string) $prior['language'] === $language && (string) $prior['source_language'] === $source_lang ) {
			return array( 'no_op' => true );
		}

		/* Check if target language slot is already occupied in the source group. */
		foreach ( $state['source_group']['translations'] as $member ) {
			if ( (string) $member['language'] === $language ) {
				return self::error( 'wpcmcp_wpml_language_exists', 'The source menu group already has a translation in that language.', 409 );
			}
		}

		/* Check target menu's current group / rollbackability. */
		if ( empty( $prior['assigned'] ) ) {
			if ( ! self::can_remove_assignment() ) {
				return self::error( 'wpcmcp_wpml_menu_rollback_unavailable', 'Linking an unassigned menu is blocked because the native API cannot restore absence on rollback.', 409 );
			}
			return array( 'no_op' => false );
		}

		/* Only a standalone menu may be linked. That includes a member of the source group, whose language would change. */
		if ( (int) $prior['trid'] === $source_trid || count( $state['target_group']['translations'] ) > 1 ) {
			return self::error( 'wpcmcp_wpml_menu_group_conflict', 'The target menu belongs to a populated WPML translation group and cannot be moved.', 409 );
		}

		return array( 'no_op' => false );
	}

	private static function verify_linked_state( $after, $before, $language ) {
		if ( ! is_array( $after ) || ! is_array( $before ) ) {
			return false;
		}
		if ( $after['fingerprints'] !== $before['fingerprints'] ) {
			return false;
		}
		$source_trid = (int) $before['source_group']['trid'];
		$source_lang = (string) $before['source_group']['language'];
		$target_tt   = (int) $before['target_prior']['term_taxonomy_id'];

		if ( (int) $after['source_group']['trid'] !== $source_trid || (string) $after['source_group']['language'] !== $source_lang ) {
			return false;
		}
		if ( empty( $after['target_prior']['assigned'] )
			|| (int) $after['target_prior']['trid'] !== $source_trid
			|| (string) $after['target_prior']['language'] !== $language
			|| (string) $after['target_prior']['source_language'] !== $source_lang ) {
			return false;
		}

		/* Every prior sibling member of the source group (other than target itself) must remain intact. */
		$after_by_tt = array();
		foreach ( $after['source_group']['translations'] as $member ) {
			$after_by_tt[ (int) $member['term_taxonomy_id'] ] = $member;
		}
		if ( ! isset( $after_by_tt[ $target_tt ] ) || (string) $after_by_tt[ $target_tt ]['language'] !== $language ) {
			return false;
		}
		foreach ( $before['source_group']['translations'] as $member ) {
			$tt = (int) $member['term_taxonomy_id'];
			if ( $tt === $target_tt ) {
				continue;
			}
			if ( ! isset( $after_by_tt[ $tt ] ) || $after_by_tt[ $tt ] !== $member ) {
				return false;
			}
		}
		return true;
	}

	private static function checkpoint_read( $resource_id ) {
		$ready = self::check_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$auth = self::authorize();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$parsed = self::parse_resource_id( $resource_id );
		if ( null === $parsed ) {
			return self::error( 'wpcmcp_wpml_menu_resource_invalid', 'The menu translation checkpoint resource ID is invalid.', 400 );
		}
		return self::read_pair_state( $parsed['source_menu_id'], $parsed['menu_id'] );
	}

	private static function checkpoint_restore( $resource_id, $state ) {
		$current = self::checkpoint_read( $resource_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$parsed = self::parse_resource_id( $resource_id );
		if ( ! is_array( $state ) || ! isset( $state['source_menu_id'], $state['menu_id'], $state['target_prior'], $state['source_group'] ) ) {
			return self::error( 'wpcmcp_wpml_menu_checkpoint_invalid', 'The menu translation checkpoint state is invalid.', 409 );
		}
		if ( (int) $state['source_menu_id'] !== $parsed['source_menu_id'] || (int) $state['menu_id'] !== $parsed['menu_id'] ) {
			return self::error( 'wpcmcp_wpml_menu_checkpoint_invalid', 'The checkpoint does not match the menu resource identity.', 409 );
		}
		$prior = $state['target_prior'];
		if ( (int) $prior['term_taxonomy_id'] !== (int) $current['target_prior']['term_taxonomy_id'] ) {
			return self::error( 'wpcmcp_wpml_menu_checkpoint_invalid', 'The target menu term_taxonomy_id changed since checkpoint creation.', 409 );
		}

		/* Revalidate prior slot before manual restore: refuse if another menu now occupies that slot. */
		if ( ! empty( $prior['assigned'] ) ) {
			$prior_trid = (int) $prior['trid'];
			$prior_lang = (string) $prior['language'];
			$prior_tt   = (int) $prior['term_taxonomy_id'];
			$languages  = self::active_languages();
			if ( is_wp_error( $languages ) ) {
				return $languages;
			}
			if ( ! in_array( $prior_lang, $languages, true ) ) {
				return self::error( 'wpcmcp_wpml_language_unknown', 'The prior language of the menu is no longer active in WPML.', 409 );
			}
			$existing = self::in_all_languages( static function () use ( $prior_trid ) { return self::group_members_by_trid( $prior_trid ); } );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			foreach ( $existing as $member ) {
				if ( (string) $member['language'] === $prior_lang && (int) $member['term_taxonomy_id'] !== $prior_tt ) {
					return self::error( 'wpcmcp_wpml_menu_restore_slot_occupied', 'Cannot restore the menu because its prior translation slot is now occupied by another menu.', 409 );
				}
			}
		}

		$restored = self::restore_pair_state( $state );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}
		$after = self::checkpoint_read( $resource_id );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$target_tt = (int) $prior['term_taxonomy_id'];
		if ( $after['fingerprints'] !== $current['fingerprints'] || self::other_members( $after, $target_tt ) !== self::other_members( $current, $target_tt ) ) {
			return self::error( 'wpcmcp_wpml_menu_restore_side_effect', 'The restore also changed menu items, theme locations or another menu of the group.', 500 );
		}
		return true;
	}

	/** The source group without the restored menu. */
	private static function other_members( $state, $target_tt ) {
		$others = array();
		foreach ( $state['source_group']['translations'] as $member ) {
			if ( (int) $member['term_taxonomy_id'] !== $target_tt ) {
				$others[] = $member;
			}
		}
		return $others;
	}

	private static function restore_pair_state( $state ) {
		$prior = isset( $state['target_prior'] ) && is_array( $state['target_prior'] ) ? $state['target_prior'] : null;
		if ( ! $prior || empty( $prior['term_taxonomy_id'] ) ) {
			return self::error( 'wpcmcp_wpml_menu_checkpoint_invalid', 'Target prior assignment is missing from checkpoint.', 409 );
		}
		$tt_id = (int) $prior['term_taxonomy_id'];
		if ( empty( $prior['assigned'] ) ) {
			return self::remove_element_language( $tt_id );
		}
		return self::apply_element_language(
			$tt_id,
			(int) $prior['trid'],
			(string) $prior['language'],
			$prior['source_language']
		);
	}

	private static function read_pair_state( $source_menu_id, $target_menu_id ) {
		return self::in_all_languages( static function () use ( $source_menu_id, $target_menu_id ) { return self::load_pair_state( $source_menu_id, $target_menu_id ); } );
	}

	private static function load_pair_state( $source_menu_id, $target_menu_id ) {
		$source_group = self::load_menu_group( $source_menu_id );
		if ( is_wp_error( $source_group ) ) {
			return $source_group;
		}
		$target_menu = self::resolve_nav_menu( $target_menu_id );
		if ( is_wp_error( $target_menu ) ) {
			return $target_menu;
		}
		$target_tt      = (int) $target_menu->term_taxonomy_id;
		$target_details = self::element_details( $target_tt );
		$target_trid    = absint( apply_filters( 'wpml_element_trid', null, $target_tt, self::element_type() ) );
		if ( ! $target_trid && is_array( $target_details ) ) {
			$target_trid = absint( $target_details['trid'] );
		}

		$assigned = $target_trid > 0 && is_array( $target_details ) && '' !== (string) $target_details['language_code'];
		$target_prior = array(
			'menu_id'          => (int) $target_menu->term_id,
			'term_taxonomy_id' => $target_tt,
			'assigned'         => $assigned,
			'trid'             => $assigned ? $target_trid : 0,
			'language'         => $assigned ? (string) $target_details['language_code'] : null,
			'source_language'  => $assigned ? $target_details['source_language_code'] : null,
		);

		$members = $assigned ? self::group_members_by_trid( $target_trid, $target_tt ) : array();
		if ( is_wp_error( $members ) ) {
			return $members;
		}
		$target_group = array(
			'trid'         => $assigned ? $target_trid : 0,
			'translations' => $members,
		);

		return array(
			'source_menu_id' => $source_menu_id,
			'menu_id'        => $target_menu_id,
			'source_group'   => array(
				'menu_id'          => (int) $source_group['menu']['menu_id'],
				'term_taxonomy_id' => (int) $source_group['menu']['term_taxonomy_id'],
				'language'         => (string) $source_group['menu']['language'],
				'source_language'  => $source_group['menu']['source_language'],
				'trid'             => (int) $source_group['menu']['trid'],
				'translations'     => $source_group['translations'],
			),
			'target_group'   => $target_group,
			'target_prior'   => $target_prior,
			'fingerprints'   => array(
				'source_items' => self::menu_items_fingerprint( $source_menu_id ),
				'target_items' => self::menu_items_fingerprint( $target_menu_id ),
				'locations'    => self::locations_fingerprint(),
			),
		);
	}

	private static function load_menu_group( $menu_id ) {
		$menu = self::resolve_nav_menu( $menu_id );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$languages = self::active_languages();
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		$tt_id        = (int) $menu->term_taxonomy_id;
		$element_type = self::element_type();
		$trid         = absint( apply_filters( 'wpml_element_trid', null, $tt_id, $element_type ) );
		$details      = self::element_details( $tt_id );
		if ( ! $trid && is_array( $details ) ) {
			$trid = absint( $details['trid'] );
		}
		if ( ! $trid || ! is_array( $details ) || '' === (string) $details['language_code'] ) {
			return self::error( 'wpcmcp_wpml_untracked', 'WPML gives this navigation menu no language or translation group.', 409 );
		}

		$translations = self::group_members_by_trid( $trid, $tt_id );
		if ( is_wp_error( $translations ) ) {
			return $translations;
		}

		return array(
			'menu'             => array(
				'menu_id'          => (int) $menu->term_id,
				'term_taxonomy_id' => $tt_id,
				'name'             => (string) $menu->name,
				'slug'             => (string) $menu->slug,
				'language'         => (string) $details['language_code'],
				'source_language'  => $details['source_language_code'],
				'trid'             => $trid,
			),
			'translations'     => $translations,
			'active_languages' => $languages,
		);
	}

	/** The members of a group. With $must_hold, a group that does not list this menu counts as unreadable, not as empty. */
	private static function group_members_by_trid( $trid, $must_hold = 0 ) {
		$unreadable = self::error( 'wpcmcp_wpml_menu_group_unavailable', 'WPML did not return the translation group of this menu.', 503 );
		$rows       = apply_filters( 'wpml_get_element_translations', null, (int) $trid, self::element_type() );
		if ( ! is_array( $rows ) ) {
			return $unreadable;
		}
		$members = array();
		foreach ( $rows as $key => $row ) {
			$tt_id = absint( self::field( $row, 'element_id' ) );
			$code  = self::text( $row, 'language_code' );
			if ( '' === $code ) {
				$code = (string) $key;
			}
			if ( ! $tt_id || '' === $code ) {
				continue;
			}
			$menu     = self::resolve_menu_by_tt_id( $tt_id );
			$original = self::field( $row, 'original' );
			$src_lang = self::field( $row, 'source_language_code' );
			$members[] = array(
				'language'         => $code,
				'menu_id'          => $menu ? (int) $menu->term_id : 0,
				'term_taxonomy_id' => $tt_id,
				'name'             => $menu ? (string) $menu->name : '',
				'is_original'      => null !== $original ? 1 === (int) $original : ( null === $src_lang || '' === (string) $src_lang ),
			);
		}
		if ( $must_hold && ! in_array( (int) $must_hold, array_column( $members, 'term_taxonomy_id' ), true ) ) {
			return $unreadable;
		}
		usort( $members, array( __CLASS__, 'compare_members' ) );
		return $members;
	}

	public static function compare_members( $a, $b ) {
		$order = strcmp( (string) $a['language'], (string) $b['language'] );
		return 0 !== $order ? $order : ( (int) $a['term_taxonomy_id'] - (int) $b['term_taxonomy_id'] );
	}

	private static function apply_element_language( $tt_id, $trid, $language, $source_language ) {
		$element_type = self::element_type();
		if ( self::ELEMENT_TYPE !== $element_type ) {
			return self::error( 'wpcmcp_wpml_element_type_unavailable', 'WPML did not resolve tax_nav_menu element type.', 503 );
		}
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => (int) $tt_id,
				'element_type'         => $element_type,
				'trid'                 => (int) $trid,
				'language_code'        => (string) $language,
				'source_language_code' => null === $source_language || '' === (string) $source_language ? null : (string) $source_language,
			)
		);
		return true;
	}

	private static function can_remove_assignment() {
		return has_filter( 'wpml_remove_element_language_details' ) || function_exists( 'wpml_remove_element_language_details' );
	}

	private static function remove_element_language( $tt_id ) {
		if ( ! self::can_remove_assignment() ) {
			return self::error( 'wpcmcp_wpml_menu_rollback_unavailable', 'The native WPML API cannot restore an unassigned menu state.', 409 );
		}
		$args = array(
			'element_id'   => (int) $tt_id,
			'element_type' => self::element_type(),
		);
		if ( function_exists( 'wpml_remove_element_language_details' ) ) {
			$res = wpml_remove_element_language_details( $args );
			return is_wp_error( $res ) ? $res : true;
		}
		do_action( 'wpml_remove_element_language_details', $args );
		return true;
	}

	private static function resolve_nav_menu( $menu_id ) {
		$menu_id = absint( $menu_id );
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		if ( ! is_object( $menu ) || is_wp_error( $menu ) || (int) $menu->term_id !== $menu_id ) {
			return self::error( 'wpcmcp_menu_not_found', 'The navigation menu was not found.', 404 );
		}
		if ( isset( $menu->taxonomy ) && self::TAXONOMY !== (string) $menu->taxonomy ) {
			return self::error( 'wpcmcp_menu_not_found', 'The supplied ID does not belong to the nav_menu taxonomy.', 404 );
		}
		if ( ! isset( $menu->term_taxonomy_id ) || (int) $menu->term_taxonomy_id < 1 ) {
			return self::error( 'wpcmcp_menu_not_found', 'The navigation menu is missing a valid term_taxonomy_id.', 404 );
		}
		return $menu;
	}

	private static function resolve_menu_by_tt_id( $tt_id ) {
		$tt_id = absint( $tt_id );
		if ( $tt_id < 1 ) {
			return null;
		}
		$menus = wp_get_nav_menus( array( 'hide_empty' => false ) );
		if ( is_array( $menus ) ) {
			foreach ( $menus as $menu ) {
				if ( is_object( $menu ) && isset( $menu->term_taxonomy_id ) && (int) $menu->term_taxonomy_id === $tt_id ) {
					if ( ! isset( $menu->taxonomy ) || self::TAXONOMY === (string) $menu->taxonomy ) {
						return $menu;
					}
				}
			}
		}
		if ( function_exists( 'get_term_by' ) ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, self::TAXONOMY );
			if ( is_object( $term ) && ! is_wp_error( $term ) ) {
				return $term;
			}
		}
		return null;
	}

	private static function element_type() {
		$type = apply_filters( 'wpml_element_type', self::TAXONOMY );
		return is_string( $type ) && '' !== $type ? $type : self::ELEMENT_TYPE;
	}

	private static function element_details( $tt_id ) {
		$details = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => (int) $tt_id,
				'element_type' => self::TAXONOMY,
			)
		);
		if ( is_object( $details ) ) {
			$details = get_object_vars( $details );
		}
		if ( ! is_array( $details ) ) {
			return null;
		}
		$src = array_key_exists( 'source_language_code', $details ) ? $details['source_language_code'] : null;
		return array(
			'trid'                 => isset( $details['trid'] ) ? (int) $details['trid'] : 0,
			'language_code'        => isset( $details['language_code'] ) && is_scalar( $details['language_code'] ) ? (string) $details['language_code'] : '',
			'source_language_code' => null === $src || '' === (string) $src ? null : (string) $src,
		);
	}

	private static function menu_items_fingerprint( $menu_id ) {
		$items = wp_get_nav_menu_items( (int) $menu_id, array( 'post_status' => 'any', 'output' => 'OBJECT' ) );
		$summary = array();
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( is_object( $item ) ) {
					$summary[] = array(
						'id'    => isset( $item->ID ) ? (int) $item->ID : 0,
						'order' => isset( $item->menu_order ) ? (int) $item->menu_order : 0,
					);
				}
			}
		}
		return hash( 'sha256', wp_json_encode( $summary ) );
	}

	private static function locations_fingerprint() {
		// The stored map: get_nav_menu_locations() passes through WPML, which changes the IDs per language.
		$mods      = get_option( 'theme_mods_' . get_option( 'stylesheet' ) );
		$locations = is_array( $mods ) && isset( $mods['nav_menu_locations'] ) ? (array) $mods['nav_menu_locations'] : (array) get_nav_menu_locations();
		ksort( $locations, SORT_STRING );
		return hash( 'sha256', wp_json_encode( $locations ) );
	}

	public static function same_state( $now, $state ) {
		return is_array( $now ) && is_array( $state ) && WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $state );
	}

	/** For a manual restore: only the assignment of the target menu goes back. Later links and item edits stay. */
	public static function same_assignment( $now, $state ) {
		return is_array( $now ) && isset( $now['target_prior'] ) && is_array( $state ) && isset( $state['target_prior'] )
			&& WPCMCP_Guard::state_hash( $now['target_prior'] ) === WPCMCP_Guard::state_hash( $state['target_prior'] );
	}

	public static function public_state( $state ) {
		if ( ! is_array( $state ) ) {
			return array();
		}
		return array(
			'source_menu_id' => isset( $state['source_menu_id'] ) ? (int) $state['source_menu_id'] : 0,
			'menu_id'        => isset( $state['menu_id'] ) ? (int) $state['menu_id'] : 0,
			'source_group'   => isset( $state['source_group'] ) && is_array( $state['source_group'] ) ? $state['source_group'] : array(),
			'target_prior'   => isset( $state['target_prior'] ) && is_array( $state['target_prior'] ) ? $state['target_prior'] : array(),
		);
	}

	private static function check_ready() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return self::error( 'wpcmcp_wpml_inactive', 'WPML is not active on this site.', 409 );
		}
		return true;
	}

	private static function authorize() {
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( self::WPML_MENU_CAP ) ) {
			return self::error( 'wpcmcp_forbidden', 'You do not have permission to manage WPML menu translations.', 403 );
		}
		$native_allowed = apply_filters( 'wpml_user_can_manage_nav_menu_translations', true );
		if ( true !== $native_allowed ) {
			return self::error( 'wpcmcp_forbidden', 'WPML denied menu translation authorization for this user.', 403 );
		}
		return true;
	}

	private static function active_languages() {
		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) || ! $raw ) {
			return self::error( 'wpcmcp_wpml_languages_unavailable', 'WPML did not return its active languages.', 503 );
		}
		$codes = array();
		foreach ( $raw as $key => $row ) {
			$code = self::text( $row, 'language_code' );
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

	private static function parse_resource_id( $resource_id ) {
		if ( ! preg_match( '/\A([1-9][0-9]*):([1-9][0-9]*)\z/', $resource_id, $m ) ) {
			return null;
		}
		return array(
			'source_menu_id' => (int) $m[1],
			'menu_id'        => (int) $m[2],
		);
	}

	private static function valid_language_token( $code ) {
		return is_string( $code ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,35}\z/', $code );
	}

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

	private static function member_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'language'         => array( 'type' => 'string' ),
				'menu_id'          => array( 'type' => 'integer' ),
				'term_taxonomy_id' => array( 'type' => 'integer' ),
				'name'             => array( 'type' => 'string' ),
				'is_original'      => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'language', 'menu_id', 'term_taxonomy_id', 'name', 'is_original' ),
			'additionalProperties' => false,
		);
	}

	private static function get_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'menu'              => array(
					'type'                 => 'object',
					'properties'           => array(
						'menu_id'          => array( 'type' => 'integer' ),
						'term_taxonomy_id' => array( 'type' => 'integer' ),
						'name'             => array( 'type' => 'string' ),
						'slug'             => array( 'type' => 'string' ),
						'language'         => array( 'type' => 'string' ),
						'source_language'  => array( 'type' => array( 'string', 'null' ) ),
						'trid'             => array( 'type' => 'integer' ),
					),
					'required'             => array( 'menu_id', 'term_taxonomy_id', 'name', 'slug', 'language', 'source_language', 'trid' ),
					'additionalProperties' => false,
				),
				'translations'      => array(
					'type'  => 'array',
					'items' => self::member_schema(),
				),
				'missing_languages' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'state_hash'        => array( 'type' => 'string' ),
			),
			'required'             => array( 'menu', 'translations', 'missing_languages', 'state_hash' ),
			'additionalProperties' => false,
		);
	}

	private static function link_output_schema() {
		$public_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'source_menu_id' => array( 'type' => 'integer' ),
				'menu_id'        => array( 'type' => 'integer' ),
				'source_group'   => array( 'type' => 'object', 'additionalProperties' => true ),
				'target_prior'   => array( 'type' => 'object', 'additionalProperties' => true ),
			),
			'required'             => array( 'source_menu_id', 'menu_id', 'source_group', 'target_prior' ),
			'additionalProperties' => false,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'no_op'            => array( 'type' => 'boolean' ),
				'source_menu_id'   => array( 'type' => 'integer' ),
				'menu_id'          => array( 'type' => 'integer' ),
				'language'         => array( 'type' => 'string' ),
				'trid'             => array( 'type' => 'integer' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'before'           => $public_schema,
				'after'            => $public_schema,
			),
			'required'             => array( 'applied', 'dry_run', 'no_op', 'source_menu_id', 'menu_id', 'language', 'trid', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after' ),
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
