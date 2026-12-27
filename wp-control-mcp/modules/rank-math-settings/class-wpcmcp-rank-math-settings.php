<?php
/**
 * Version checked Rank Math global settings adapter.
 *
 * The public patch surface is intentionally smaller than the native option. Writes always start from the latest
 * native option, touch only fields in the adapter contract, and preserve every sibling field.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Rank_Math_Settings {
	const RESOURCE_TYPE = 'rank_math_settings';
	const VERSION       = 1;
	const MAX_OBJECTS   = 100;
	const MAX_DOMAINS   = 100;
	const MAX_EXCLUDES  = 100;
	const MAX_XML_BYTES = 262144;
	const MAX_TEXT      = 2048;
	const MAX_LLMS_ITEMS = 50;
	const MAX_LLMS_TEXT  = 4096;
	const MAX_ROBOTS_TEXT = 16384;
	const GROUPS        = array( 'sitemap', 'titles', 'general' );
	const GROUP_CAPS    = array( 'sitemap' => 'rank_math_sitemap', 'titles' => 'rank_math_titles', 'general' => 'rank_math_general' );
	const TOKEN_KEYS    = array(
		'google'    => 'google_verify',
		'bing'      => 'bing_verify',
		'baidu'     => 'baidu_verify',
		'yandex'    => 'yandex_verify',
		'pinterest' => 'pinterest_verify',
		'norton'    => 'norton_verify',
	);
	const LOCAL_TITLE_KEYS = array(
		'knowledgegraph_type', 'knowledgegraph_name', 'website_name', 'website_alternate_name',
		'knowledgegraph_logo', 'knowledgegraph_logo_id', 'local_address', 'email', 'url', 'phone',
		'phone_numbers', 'local_business_type', 'opening_hours', 'opening_hours_format', 'geo', 'price_range',
		'local_seo_about_page', 'local_seo_contact_page',
	);
	const IMAGE_SEO_KEYS = array( 'add_img_alt', 'img_alt_format', 'add_img_title', 'img_title_format' );
	const MONITOR_KEYS   = array( '404_monitor_mode', '404_monitor_limit', '404_monitor_ignore_query_parameters' );
	const LLMS_KEYS      = array( 'llms_post_types', 'llms_taxonomies', 'llms_limit', 'llms_extra_content' );
	const ROBOTS_KEYS    = array( 'robots_txt_content' );

	public static function abilities() {
		return array(
			array(
				'name'          => 'rank-math-settings-get',
				'label'         => 'Get Rank Math Settings',
				'description'   => 'Read the supported Rank Math sitemap, titles and Local SEO, or general settings. The group is required. Webmaster verification values are returned as presence flags only. General reads include llms.txt settings and virtual robots.txt physical-file status. For sitemap, probe_sitemap=true performs a separately reported, read-only request to the native sitemap index.',
				'mode'          => 'read',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'get_settings' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'group'        => array( 'type' => 'string', 'enum' => self::GROUPS ),
						'probe_sitemap' => array( 'type' => 'boolean', 'description' => 'For sitemap only, request a bounded safe read-only XML probe.' ),
					),
					'required'             => array( 'group' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::get_output_schema(),
				'keywords'      => array( 'rank math', 'settings', 'sitemap', 'titles', 'local seo', 'general' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'rank-math-settings-update',
				'label'         => 'Update Rank Math Settings',
				'description'   => 'Apply one typed patch to one Rank Math settings group. Call first with dry_run=true, then confirm=true and expected_state_hash from the read or dry run. Sitewide noindex, permalink changes, and a robots.txt root block require their explicit acknowledgements. Each write checkpoints exact managed key presence, verifies the patched option, and preserves unrelated option siblings.',
				'mode'          => 'write',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'update_settings' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'group'                       => array( 'type' => 'string', 'enum' => self::GROUPS ),
						'settings'                   => array( 'type' => 'object', 'description' => 'A bounded patch for exactly one group. The callback rejects every key outside its versioned adapter contract.' ),
						'allow_sitewide_noindex'      => array( 'type' => 'boolean', 'description' => 'Must be true when robots_global includes noindex.' ),
						'acknowledge_permalink_change' => array( 'type' => 'boolean', 'description' => 'Must be true when changing category-base or attachment redirect behavior.' ),
						'acknowledge_robots_block_all' => array( 'type' => 'boolean', 'description' => 'Must be literal true when robots_txt_content contains a Disallow rule for the entire site root.' ),
					),
					array( 'group', 'settings' )
				),
				'output_schema' => self::update_output_schema(),
				'keywords'      => array( 'rank math', 'settings', 'sitemap', 'titles', 'local seo', 'general', 'update' ),
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
		// T1A's resolver receives the resource type and stable group ID for both guarded writes and restores.
		add_filter( 'wpcmcp_guardrail_resource_targets', array( __CLASS__, 'guardrail_resource_targets' ), 10, 3 );
		// Layer 1 maps the write ability to the same T1A resource contract used by Layer 2 and checkpoint restore.
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
	}

	public static function guardrail_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		$targets['grenada-wp-control/rank-math-settings-update'] = static function ( $input ) {
			if ( ! is_array( $input ) || ! isset( $input['group'] ) || ! is_string( $input['group'] ) || ! in_array( $input['group'], self::GROUPS, true ) ) { return null; }
			return apply_filters( 'wpcmcp_guardrail_resource_targets', null, self::RESOURCE_TYPE, $input['group'] );
		};
		return $targets;
	}

	public static function register_restorer( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = array(
			'read'    => static function ( $group ) { return self::checkpoint_read( (string) $group ); },
			'restore' => static function ( $group, $state ) { return self::checkpoint_restore( (string) $group, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_state( $now, $state ); },
			'public'  => static function ( $state ) { return self::public_state( $state ); },
		);
		return $restorers;
	}

	/**
	 * Conservative site-wide target: every public post type, current front/posts pages, and SEO settings.
	 * The same mapping applies to layer 2 and to a checkpoint restore through the T1A resolver.
	 */
	public static function guardrail_resource_targets( $targets, $resource_type, $resource_id ) {
		if ( self::RESOURCE_TYPE !== $resource_type ) {
			return $targets;
		}
		if ( ! in_array( (string) $resource_id, self::GROUPS, true ) ) {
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
			'areas' => array( 'seo' ),
			'site'  => true,
		);
	}

	public static function get_settings( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! self::only_keys( $input, array( 'group', 'probe_sitemap' ) ) || ! isset( $input['group'] ) || ! is_string( $input['group'] ) || ! in_array( $input['group'], self::GROUPS, true ) ) {
			return self::error( 'wpcmcp_rank_math_settings_input_invalid', 'The Rank Math settings request is invalid.', 400 );
		}
		if ( isset( $input['probe_sitemap'] ) && ! is_bool( $input['probe_sitemap'] ) ) {
			return self::error( 'wpcmcp_rank_math_settings_input_invalid', 'probe_sitemap must be a boolean.', 400 );
		}
		$group = $input['group'];
		$auth  = self::authorize_group( $group, array() );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$state = self::read_state( $group );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$native = self::native_settings( $group );
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$out = array(
			'group'                       => $group,
			'option_exists'               => $state['option_exists'],
			'state_hash'                  => WPCMCP_Guard::state_hash( $state ),
			'settings'                    => self::object_maps( self::settings_view( $group, $native['effective'] ), array( 'post_types', 'taxonomies', 'local_address', 'advanced_robots_global' ) ),
			'webmaster_verification'      => self::object_map( 'general' === $group ? self::token_presence( $native['effective'] ) : array() ),
			'providers'                   => 'sitemap' === $group ? self::object_maps( self::provider_view( $native['effective'] ), array( 'post_types', 'taxonomies' ) ) : new stdClass(),
			'static_front_page'           => self::has_static_front_page(),
			'front_page_note'             => self::has_static_front_page() ? 'Use the front page on-page SEO fields for a static front page.' : '',
			'sitemap_url'                 => 'sitemap' === $group ? self::sitemap_url() : '',
			'sitemap_probe'               => array( 'state' => 'not_requested', 'http_status' => 0, 'index_observed' => false, 'child_sitemaps_observed' => false, 'url_entries_observed' => false, 'note' => '' ),
			'robots_txt_status'           => 'general' === $group ? self::robots_txt_status() : array( 'state' => 'not_applicable', 'site_public' => self::robots_site_public() ),
			'setup_pending'               => WPCMCP_Rank_Math_Onpage::setup_pending(),
		);
		if ( 'sitemap' === $group && ! empty( $input['probe_sitemap'] ) ) {
			$out['sitemap_probe'] = self::probe_sitemap();
		}
		return $out;
	}

	public static function update_settings( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$allowed = array( 'group', 'settings', 'allow_sitewide_noindex', 'acknowledge_permalink_change', 'acknowledge_robots_block_all', 'confirm', 'dry_run', 'expected_state_hash' );
		if ( ! self::only_keys( $input, $allowed ) || ! isset( $input['group'], $input['settings'] ) || ! is_string( $input['group'] ) || ! in_array( $input['group'], self::GROUPS, true ) || ! is_array( $input['settings'] ) || array() === $input['settings'] || self::is_list( $input['settings'] ) ) {
			return self::error( 'wpcmcp_rank_math_settings_input_invalid', 'The Rank Math settings patch is invalid.', 400 );
		}
		foreach ( array( 'allow_sitewide_noindex', 'acknowledge_permalink_change', 'acknowledge_robots_block_all', 'confirm', 'dry_run' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) && ! is_bool( $input[ $flag ] ) ) {
				return self::error( 'wpcmcp_rank_math_settings_input_invalid', 'A settings acknowledgement must be a boolean.', 400 );
			}
		}
		$group = $input['group'];
		$auth  = self::authorize_group( $group, array() );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$native = self::native_settings( $group );
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$patch = self::prepare_patch( $group, $input['settings'], $native['effective'], $input );
		if ( is_wp_error( $patch ) ) {
			return $patch;
		}
		$auth = self::authorize_group( $group, $patch['keys'] );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$group_id  = $group;
		$rewrite   = self::changes_rewrite_settings( $group, $patch['writes'], $native['effective'] );
		$write_spec = array(
			'ability'       => 'rank-math-settings-update',
			'operation'     => 'update',
			'resource_type' => self::RESOURCE_TYPE,
			'resource_id'   => $group_id,
			'input'         => $input,
			'read'          => static function () use ( $group_id, $patch ) {
				if ( array_key_exists( 'robots_txt_content', $patch['writes'] ) ) {
					$gate = self::robots_write_gate( $patch['writes']['robots_txt_content'], ! empty( $patch['acknowledge_robots_block_all'] ) );
					if ( is_wp_error( $gate ) ) { return $gate; }
				}
				return self::read_state( $group_id );
			},
			'apply'         => static function ( $before ) use ( $group_id, $patch, $rewrite ) { return self::apply_patch( $group_id, $patch, $before, $rewrite ); },
			'verify'        => static function ( $after, $before ) use ( $patch, $rewrite ) { return self::verify_patch( $after, $before, $patch, $rewrite ); },
			'restore'       => static function ( $before ) use ( $group_id, $patch, $rewrite ) { return self::compensate_patch( $group_id, $before, $patch, $rewrite ); },
			'same'          => array( __CLASS__, 'same_exact_state' ),
		);
		$lock = WPCMCP_Rank_Math_Onpage::lock( self::RESOURCE_TYPE . ':' . $group, ! empty( $input['dry_run'] ) );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$result = WPCMCP_Guard::run_write( $write_spec );
		} finally {
			WPCMCP_Rank_Math_Onpage::unlock( $lock );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'applied'                     => (bool) $result['applied'],
			'dry_run'                     => (bool) $result['dry_run'],
			'group'                       => $group,
			'state_hash'                  => $result['state_hash'],
			'checkpoint_id'               => (int) $result['checkpoint_id'],
			'audit_request_id'            => (string) $result['audit_request_id'],
			'changed_fields'              => array_values( $patch['public_fields'] ),
			'settings_preview'            => self::object_map( self::settings_preview( $input['settings'] ) ),
			'option_exists'               => ! empty( $result['after']['option_exists'] ),
			'webmaster_verification'      => self::object_map( self::state_token_presence( $result['after'] ) ),
			'setup_pending'               => WPCMCP_Rank_Math_Onpage::setup_pending(),
		);
	}

	private static function get_output_schema() {
		$object = array( 'type' => 'object', 'additionalProperties' => true );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'group'                  => array( 'type' => 'string', 'enum' => self::GROUPS ),
				'option_exists'          => array( 'type' => 'boolean' ),
				'state_hash'             => array( 'type' => 'string' ),
				'settings'               => $object,
				'webmaster_verification' => $object,
				'providers'              => $object,
				'static_front_page'      => array( 'type' => 'boolean' ),
				'front_page_note'        => array( 'type' => 'string' ),
				'sitemap_url'            => array( 'type' => 'string' ),
				'sitemap_probe'          => $object,
				'robots_txt_status'      => $object,
				'setup_pending'          => array( 'type' => 'boolean', 'description' => 'True: Rank Math still waits for its setup (connect or skip in wp-admin). Changes are stored, but no Rank Math feature runs on the site.' ),
			),
			'required'             => array( 'group', 'option_exists', 'state_hash', 'settings', 'webmaster_verification', 'providers', 'static_front_page', 'front_page_note', 'sitemap_url', 'sitemap_probe', 'robots_txt_status', 'setup_pending' ),
			'additionalProperties' => false,
		);
	}

	private static function update_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'                => array( 'type' => 'boolean' ),
				'dry_run'                => array( 'type' => 'boolean' ),
				'group'                  => array( 'type' => 'string', 'enum' => self::GROUPS ),
				'state_hash'             => array( 'type' => 'string' ),
				'checkpoint_id'          => array( 'type' => 'integer' ),
				'audit_request_id'       => array( 'type' => 'string' ),
				'changed_fields'         => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'settings_preview'       => array( 'type' => 'object', 'additionalProperties' => true ),
				'option_exists'          => array( 'type' => 'boolean' ),
				'webmaster_verification' => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'boolean' ) ),
				'setup_pending'          => array( 'type' => 'boolean', 'description' => 'True: Rank Math still waits for its setup (connect or skip in wp-admin). Changes are stored, but no Rank Math feature runs on the site.' ),
			),
			'required'             => array( 'applied', 'dry_run', 'group', 'state_hash', 'checkpoint_id', 'audit_request_id', 'changed_fields', 'settings_preview', 'option_exists', 'webmaster_verification', 'setup_pending' ),
			'additionalProperties' => false,
		);
	}

	private static function authorize_group( $group, $keys ) {
		if ( ! current_user_can( 'manage_options' ) || ! isset( self::GROUP_CAPS[ $group ] ) || ! current_user_can( self::GROUP_CAPS[ $group ] ) ) {
			return self::error( 'wpcmcp_rank_math_settings_forbidden', 'You cannot manage this Rank Math settings group.', 403 );
		}
		$ready = self::rank_math_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		if ( 'sitemap' === $group && ! self::module_active( 'sitemap' ) ) {
			return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math sitemap module is not active.', 409 );
		}
		if ( 'titles' === $group ) {
			foreach ( (array) $keys as $key ) {
				if ( in_array( $key, self::LOCAL_TITLE_KEYS, true ) && ! self::module_active( 'local-seo' ) ) {
					return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math Local SEO module is not active.', 409 );
				}
			}
		}
		if ( 'general' === $group ) {
			foreach ( (array) $keys as $key ) {
				if ( in_array( $key, self::LLMS_KEYS, true ) && ! self::module_active( 'llms-txt' ) ) {
					return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math llms.txt module is not active.', 409 );
				}
				if ( in_array( $key, self::ROBOTS_KEYS, true ) && ! self::module_active( 'robots-txt' ) ) {
					return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math robots.txt module is not active.', 409 );
				}
				if ( in_array( $key, self::IMAGE_SEO_KEYS, true ) && ! self::module_active( 'image-seo' ) ) {
					return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math Image SEO module is not active.', 409 );
				}
				if ( in_array( $key, self::MONITOR_KEYS, true ) || 0 === strpos( (string) $key, '404_monitor_' ) ) {
					if ( ! self::module_active( '404-monitor' ) ) {
						return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math 404 Monitor module is not active.', 409 );
					}
					if ( ! current_user_can( 'rank_math_404_monitor' ) ) {
						return self::error( 'wpcmcp_rank_math_settings_forbidden', 'You cannot manage Rank Math 404 Monitor settings.', 403 );
					}
				}
			}
		}
		return true;
	}

	private static function rank_math_ready() {
		if ( ! class_exists( '\\RankMath\\Helper' ) || ! is_callable( array( '\\RankMath\\Helper', 'get_settings' ) ) ) {
			return self::error( 'wpcmcp_rank_math_settings_unavailable', 'Rank Math settings are unavailable.', 503 );
		}
		$version = get_option( 'rank_math_version', '' );
		if ( ! is_string( $version ) || ! preg_match( '/\\A[0-9]+(?:\\.[0-9]+){1,3}(?:[-+][A-Za-z0-9.-]+)?\\z/', $version ) || version_compare( $version, '1.0.0', '<' ) ) {
			return self::error( 'wpcmcp_rank_math_settings_unsupported', 'The installed Rank Math release does not expose a supported settings contract.', 409 );
		}
		return true;
	}

	private static function native_settings( $group ) {
		$ready = self::rank_math_ready();
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		try {
			self::reset_native_cache();
			$effective = call_user_func( array( '\\RankMath\\Helper', 'get_settings' ), $group );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_rank_math_settings_unsupported', 'Rank Math did not return a settings definition for this group.', 409 );
		}
		if ( false === $effective || null === $effective ) {
			$effective = array();
		}
		if ( ! is_array( $effective ) ) {
			return self::error( 'wpcmcp_rank_math_settings_unsupported', 'Rank Math did not return a supported settings map for this group.', 409 );
		}
		$option = get_option( self::option_name( $group ), null );
		if ( null !== $option && ! is_array( $option ) ) {
			return self::error( 'wpcmcp_rank_math_settings_store_corrupt', 'The Rank Math settings option is not a map.', 500 );
		}
		return array( 'effective' => $effective, 'option' => $option, 'option_exists' => null !== $option );
	}

	private static function read_state( $group ) {
		$auth = self::authorize_group( $group, array() );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$native = self::native_settings( $group );
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$keys = self::managed_keys( $group, $native['effective'] );
		$fields = array();
		foreach ( $keys as $key ) {
			$exists = is_array( $native['option'] ) && array_key_exists( $key, $native['option'] );
			$value  = $exists ? $native['option'][ $key ] : null;
			$effective_value = array_key_exists( $key, $native['effective'] ) ? $native['effective'][ $key ] : null;
			if ( ! self::safe_native_value( $effective_value ) || ( $exists && ! self::safe_native_value( $value ) ) ) {
				return self::error( 'wpcmcp_rank_math_settings_store_corrupt', 'A managed Rank Math setting contains an unsupported value.', 500 );
			}
			$fields[ $key ] = array(
				'exists'    => $exists,
				'value'     => $value,
				'effective' => $effective_value,
			);
		}
		$opaque = array();
		if ( is_array( $native['option'] ) ) {
			foreach ( $native['option'] as $key => $value ) {
				if ( ! in_array( $key, $keys, true ) ) {
					$opaque[ $key ] = $value;
				}
			}
		}
		return array(
			'version'       => self::VERSION,
			'group'         => $group,
			'option_exists' => (bool) $native['option_exists'],
			'fields'        => $fields,
			'opaque_hash'   => hash( 'sha256', serialize( self::canonicalize( $opaque ) ) ),
		);
	}

	private static function managed_keys( $group, $effective ) {
		$keys = array();
		if ( 'sitemap' === $group ) {
			$keys = array( 'items_per_page', 'include_images', 'include_featured_image' );
			$providers = self::provider_objects( $effective );
			foreach ( array( 'post_types', 'taxonomies' ) as $kind ) {
				if ( isset( $providers[ $kind ] ) && is_array( $providers[ $kind ] ) ) {
					foreach ( $providers[ $kind ] as $slug => $item ) {
						if ( ! empty( $item['eligible'] ) ) {
							$keys[] = ( 'post_types' === $kind ? 'pt_' : 'tax_' ) . $slug . '_sitemap';
						}
					}
				}
			}
		} elseif ( 'titles' === $group ) {
			$keys = array(
				'homepage_title', 'homepage_description', 'robots_global', 'advanced_robots_global',
				'knowledgegraph_type', 'knowledgegraph_name', 'website_name', 'website_alternate_name',
				'knowledgegraph_logo', 'knowledgegraph_logo_id', 'local_address', 'email', 'url', 'phone',
				'phone_numbers', 'local_business_type', 'opening_hours', 'opening_hours_format', 'geo', 'price_range',
				'local_seo_about_page', 'local_seo_contact_page',
			);
			foreach ( self::title_post_types() as $slug ) {
				foreach ( array( 'title', 'description', 'custom_robots', 'robots', 'advanced_robots' ) as $suffix ) {
					$keys[] = 'pt_' . $slug . '_' . $suffix;
				}
			}
			if ( ! self::module_active( 'local-seo' ) ) {
				$keys = array_values( array_diff( $keys, self::LOCAL_TITLE_KEYS ) );
			}
		} else {
			$keys = array(
				'breadcrumbs', 'breadcrumbs_home', 'breadcrumbs_separator', 'breadcrumbs_home_label', 'breadcrumbs_home_link',
				'breadcrumbs_prefix', 'breadcrumbs_archive_format', 'breadcrumbs_search_format', 'breadcrumbs_404_label',
				'breadcrumbs_remove_post_title', 'breadcrumbs_ancestor_categories', 'breadcrumbs_hide_taxonomy_name',
				'add_img_alt', 'img_alt_format', 'add_img_title', 'img_title_format', 'strip_category_base',
				'attachment_redirect_urls', 'attachment_redirect_default', 'nofollow_external_links', 'nofollow_image_links',
				'nofollow_domains', 'nofollow_exclude_domains', 'new_window_external_links',
			);
			foreach ( self::TOKEN_KEYS as $key ) {
				$keys[] = $key;
			}
			if ( ! self::module_active( 'image-seo' ) ) {
				$keys = array_values( array_diff( $keys, self::IMAGE_SEO_KEYS ) );
			}
			if ( self::module_active( '404-monitor' ) && current_user_can( 'rank_math_404_monitor' ) ) {
				$keys = array_merge( $keys, self::MONITOR_KEYS, array( '404_monitor_exclude' ) );
			}
			if ( self::module_active( 'llms-txt' ) ) {
				$keys = array_merge( $keys, self::LLMS_KEYS );
			}
			if ( self::module_active( 'robots-txt' ) ) {
				$keys = array_merge( $keys, self::ROBOTS_KEYS );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	private static function title_post_types() {
		$slugs = self::accessible_objects( 'post' );
		return array_slice( array_values( array_filter( $slugs, static function ( $slug ) { return self::valid_slug( $slug, 20 ); } ) ), 0, self::MAX_OBJECTS );
	}

	private static function settings_view( $group, $effective ) {
		$out = array();
		if ( 'sitemap' === $group ) {
			foreach ( array( 'items_per_page' ) as $key ) {
				if ( array_key_exists( $key, $effective ) && is_numeric( $effective[ $key ] ) ) { $out[ $key ] = (int) $effective[ $key ]; }
			}
			foreach ( array( 'include_images', 'include_featured_image' ) as $key ) {
				if ( array_key_exists( $key, $effective ) ) { $out[ $key ] = self::native_bool( $effective[ $key ] ); }
			}
			$providers = self::provider_view( $effective );
			$out['post_types'] = array();
			$out['taxonomies'] = array();
			foreach ( array( 'post_types', 'taxonomies' ) as $kind ) {
				foreach ( isset( $providers[ $kind ] ) ? $providers[ $kind ] : array() as $slug => $item ) {
					$out[ $kind ][ $slug ] = (bool) $item['configured_inclusion'];
				}
			}
			return $out;
		}
		if ( 'titles' === $group ) {
			$keys = array( 'knowledgegraph_type', 'knowledgegraph_name', 'website_name', 'website_alternate_name', 'email', 'url', 'phone', 'local_address', 'phone_numbers', 'local_business_type', 'homepage_title', 'homepage_description', 'robots_global', 'advanced_robots_global' );
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $effective ) && ( ! in_array( $key, self::LOCAL_TITLE_KEYS, true ) || self::module_active( 'local-seo' ) ) ) { $out[ $key ] = $effective[ $key ]; }
			}
			if ( self::module_active( 'local-seo' ) ) {
				$out['opening_hours'] = self::opening_hours_view( isset( $effective['opening_hours'] ) ? $effective['opening_hours'] : array() );
				$out['opening_hours_format'] = isset( $effective['opening_hours_format'] ) && self::native_bool( $effective['opening_hours_format'] ) ? '12h' : '24h';
				$out['geo'] = self::geo_view( isset( $effective['geo'] ) ? $effective['geo'] : '' );
				$out['price_range'] = isset( $effective['price_range'] ) && is_string( $effective['price_range'] ) ? $effective['price_range'] : '';
				$out['local_seo_about_page'] = isset( $effective['local_seo_about_page'] ) ? absint( $effective['local_seo_about_page'] ) : 0;
				$out['local_seo_contact_page'] = isset( $effective['local_seo_contact_page'] ) ? absint( $effective['local_seo_contact_page'] ) : 0;
				$logo_id = isset( $effective['knowledgegraph_logo_id'] ) ? absint( $effective['knowledgegraph_logo_id'] ) : 0;
				if ( $logo_id && function_exists( 'wp_attachment_is_image' ) && wp_attachment_is_image( $logo_id ) ) {
					$url = function_exists( 'wp_get_attachment_url' ) ? wp_get_attachment_url( $logo_id ) : false;
					if ( is_string( $url ) && self::valid_http_url( $url, false ) ) { $out['logo_attachment_id'] = $logo_id; $out['logo_url'] = $url; }
				}
			}
			foreach ( self::title_post_types() as $slug ) {
				foreach ( array( 'title', 'description', 'custom_robots', 'robots', 'advanced_robots' ) as $suffix ) {
					$key = 'pt_' . $slug . '_' . $suffix;
					if ( array_key_exists( $key, $effective ) ) { $out[ $key ] = $effective[ $key ]; }
				}
			}
			return $out;
		}
		$keys = array(
			'breadcrumbs', 'breadcrumbs_home', 'breadcrumbs_separator', 'breadcrumbs_home_label', 'breadcrumbs_home_link',
			'breadcrumbs_prefix', 'breadcrumbs_archive_format', 'breadcrumbs_search_format', 'breadcrumbs_404_label',
			'breadcrumbs_remove_post_title', 'breadcrumbs_ancestor_categories', 'breadcrumbs_hide_taxonomy_name',
			'add_img_alt', 'img_alt_format', 'add_img_title', 'img_title_format', 'strip_category_base',
			'attachment_redirect_urls', 'attachment_redirect_default', 'nofollow_external_links', 'nofollow_image_links',
			'nofollow_domains', 'nofollow_exclude_domains', 'new_window_external_links',
		);
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $effective ) ) { continue; }
			if ( in_array( $key, self::IMAGE_SEO_KEYS, true ) && ! self::module_active( 'image-seo' ) ) { continue; }
			if ( in_array( $key, array( 'nofollow_domains', 'nofollow_exclude_domains' ), true ) ) { $out[ $key ] = self::domain_list_from_native( $effective[ $key ] ); }
			elseif ( in_array( $key, array( 'breadcrumbs', 'breadcrumbs_home', 'breadcrumbs_remove_post_title', 'breadcrumbs_ancestor_categories', 'breadcrumbs_hide_taxonomy_name', 'add_img_alt', 'add_img_title', 'strip_category_base', 'attachment_redirect_urls', 'nofollow_external_links', 'nofollow_image_links', 'new_window_external_links' ), true ) ) { $out[ $key ] = self::native_bool( $effective[ $key ] ); }
			else { $out[ $key ] = $effective[ $key ]; }
		}
		if ( self::module_active( '404-monitor' ) && current_user_can( 'rank_math_404_monitor' ) ) {
			foreach ( self::MONITOR_KEYS as $key ) { if ( array_key_exists( $key, $effective ) ) { $out[ $key ] = '404_monitor_ignore_query_parameters' === $key ? self::native_bool( $effective[ $key ] ) : $effective[ $key ]; } }
			$out['404_monitor_excludes'] = self::exclude_paths( isset( $effective['404_monitor_exclude'] ) ? $effective['404_monitor_exclude'] : array() );
		}
		if ( self::module_active( 'llms-txt' ) ) {
			$out['llms_post_types'] = self::llms_list_view( 'post_types', isset( $effective['llms_post_types'] ) ? $effective['llms_post_types'] : array() );
			$out['llms_taxonomies'] = self::llms_list_view( 'taxonomies', isset( $effective['llms_taxonomies'] ) ? $effective['llms_taxonomies'] : array() );
			$out['llms_limit'] = self::llms_limit_view();
			$out['llms_extra_content'] = isset( $effective['llms_extra_content'] ) && is_string( $effective['llms_extra_content'] ) ? $effective['llms_extra_content'] : '';
		}
		if ( self::module_active( 'robots-txt' ) ) {
			$out['robots_txt_content'] = isset( $effective['robots_txt_content'] ) && is_string( $effective['robots_txt_content'] ) ? $effective['robots_txt_content'] : '';
		}
		return $out;
	}

	private static function prepare_patch( $group, $settings, $effective, $input ) {
		if ( count( $settings ) > 40 ) {
			return self::error( 'wpcmcp_rank_math_settings_field_invalid', 'The patch has too many fields.', 400 );
		}
		if ( 'sitemap' === $group ) { return self::prepare_sitemap_patch( $settings, $effective ); }
		if ( 'titles' === $group ) { return self::prepare_titles_patch( $settings, $effective, $input ); }
		return self::prepare_general_patch( $settings, $effective, $input );
	}

	private static function prepare_sitemap_patch( $settings, $effective ) {
		$allowed = array( 'items_per_page', 'include_images', 'include_featured_image', 'post_types', 'taxonomies' );
		if ( ! self::only_keys( $settings, $allowed ) ) {
			return self::error( 'wpcmcp_rank_math_settings_field_unsupported', 'The sitemap patch contains an unsupported field.', 400 );
		}
		$writes = array(); $public = array(); $keys = array();
		if ( array_key_exists( 'items_per_page', $settings ) ) {
			$v = $settings['items_per_page'];
			if ( ! is_int( $v ) || $v < 1 || $v > 5000 ) { return self::invalid_value( 'items_per_page must be an integer from 1 to 5000.' ); }
			$writes['items_per_page'] = $v; $public[] = 'items_per_page'; $keys[] = 'items_per_page';
		}
		foreach ( array( 'include_images', 'include_featured_image' ) as $field ) {
			if ( array_key_exists( $field, $settings ) ) {
				if ( ! is_bool( $settings[ $field ] ) ) { return self::invalid_value( $field . ' must be a boolean.' ); }
				$writes[ $field ] = $settings[ $field ] ? 'on' : 'off'; $public[] = $field; $keys[] = $field;
			}
		}
		$providers = self::provider_objects( $effective );
		foreach ( array( 'post_types', 'taxonomies' ) as $kind ) {
			if ( ! array_key_exists( $kind, $settings ) ) { continue; }
			$objects = $settings[ $kind ];
			if ( ! is_array( $objects ) || self::is_list( $objects ) || count( $objects ) > self::MAX_OBJECTS ) { return self::invalid_field( 'Each sitemap provider map must be a bounded object.' ); }
			foreach ( $objects as $slug => $enabled ) {
				if ( ! is_string( $slug ) || ! self::valid_slug( $slug, 32 ) || ! is_bool( $enabled ) ) { return self::invalid_field( 'Sitemap provider entries require a valid slug and boolean.' ); }
				if ( ! isset( $providers[ $kind ][ $slug ] ) || empty( $providers[ $kind ][ $slug ]['registered'] ) ) { return self::error( 'wpcmcp_rank_math_settings_object_unsupported', 'The sitemap provider is not registered and eligible in Rank Math.', 400 ); }
				if ( ! empty( $providers[ $kind ][ $slug ]['filtered'] ) ) { return self::error( 'wpcmcp_rank_math_settings_object_filtered', 'A Rank Math filter excludes this sitemap provider.', 409 ); }
				if ( empty( $providers[ $kind ][ $slug ]['eligible'] ) ) { return self::error( 'wpcmcp_rank_math_settings_object_unsupported', 'The sitemap provider is not supported by this Rank Math release.', 400 ); }
				$key = ( 'post_types' === $kind ? 'pt_' : 'tax_' ) . $slug . '_sitemap';
				$writes[ $key ] = $enabled ? 'on' : 'off'; $public[] = $kind . '.' . $slug; $keys[] = $key;
			}
		}
		return self::patch_result( $writes, $public, $keys );
	}

	private static function prepare_titles_patch( $settings, $effective, $input ) {
		$writes = array(); $public = array(); $keys = array(); $dynamic_seen = array();
		$static = array(
			'knowledgegraph_type', 'knowledgegraph_name', 'website_name', 'website_alternate_name', 'email', 'url', 'phone',
			'phone_numbers', 'local_address', 'local_business_type', 'homepage_title', 'homepage_description',
			'robots_global', 'advanced_robots_global', 'logo_attachment_id', 'opening_hours', 'opening_hours_format',
			'geo', 'price_range', 'local_seo_about_page', 'local_seo_contact_page',
		);
		foreach ( $settings as $field => $value ) {
			if ( ! is_string( $field ) ) { return self::invalid_field( 'Title fields must be named.' ); }
			if ( in_array( $field, $static, true ) ) {
				$converted = self::validate_title_field( $field, $value, $effective, $input );
				if ( is_wp_error( $converted ) ) { return $converted; }
				foreach ( $converted as $key => $native_value ) { $writes[ $key ] = $native_value; $keys[] = $key; }
				$public[] = $field;
				continue;
			}
			if ( preg_match( '/\\Apt_([a-z0-9_-]{1,20}?)_(title|description|custom_robots|robots|advanced_robots)\\z/', $field, $match ) ) {
				$slug = $match[1]; $suffix = $match[2];
				if ( ! in_array( $slug, self::title_post_types(), true ) || ! post_type_exists( $slug ) ) { return self::error( 'wpcmcp_rank_math_settings_field_unsupported', 'The post type title field is not exposed by Rank Math.', 400 ); }
				$key = $field;
				if ( 'title' === $suffix || 'description' === $suffix ) {
					$max = 'title' === $suffix ? 500 : 2000;
					$validated = self::bounded_text( $value, $max ); if ( is_wp_error( $validated ) ) { return $validated; }
					$writes[ $key ] = $validated;
				} elseif ( 'custom_robots' === $suffix ) {
					if ( ! is_bool( $value ) ) { return self::invalid_value( $field . ' must be a boolean.' ); }
					$writes[ $key ] = $value ? 'on' : 'off';
				} elseif ( 'robots' === $suffix ) {
					$validated = self::validate_robots( $value ); if ( is_wp_error( $validated ) ) { return $validated; }
					$writes[ $key ] = $validated;
				} else {
					$validated = self::merge_advanced_robots( $value, isset( $effective[ $key ] ) ? $effective[ $key ] : array() ); if ( is_wp_error( $validated ) ) { return $validated; }
					$writes[ $key ] = $validated;
				}
				$dynamic_seen[ $slug ][ $suffix ] = true; $keys[] = $key; $public[] = $field;
				continue;
			}
			return self::error( 'wpcmcp_rank_math_settings_field_unsupported', 'The titles patch contains an unsupported field.', 400 );
		}
		foreach ( $dynamic_seen as $slug => $fields ) {
			if ( isset( $fields['robots'] ) || isset( $fields['advanced_robots'] ) ) {
				$custom = 'pt_' . $slug . '_custom_robots';
				$on = isset( $writes[ $custom ] ) ? 'on' === $writes[ $custom ] : ( isset( $effective[ $custom ] ) && self::native_bool( $effective[ $custom ] ) );
				if ( ! $on ) { return self::error( 'wpcmcp_rank_math_settings_dependency', 'Enable this post type custom robots setting in the same patch before changing its robots directives.', 409 ); }
			}
		}
		return self::patch_result( $writes, $public, $keys );
	}

	private static function validate_title_field( $field, $value, $effective, $input ) {
		$native_key = $field;
		if ( 'logo_attachment_id' === $field ) {
			if ( ! is_int( $value ) || $value < 1 || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $value ) ) { return self::invalid_value( 'logo_attachment_id must identify an image attachment.' ); }
			$url = function_exists( 'wp_get_attachment_url' ) ? wp_get_attachment_url( $value ) : false;
			if ( ! is_string( $url ) || ! self::valid_http_url( $url, false ) ) { return self::invalid_value( 'The logo attachment does not have a usable HTTP(S) URL.' ); }
			return array( 'knowledgegraph_logo' => $url, 'knowledgegraph_logo_id' => (string) $value );
		}
		if ( in_array( $field, self::LOCAL_TITLE_KEYS, true ) && ! self::module_active( 'local-seo' ) ) { return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math Local SEO module is not active.', 409 ); }
		if ( in_array( $field, array( 'homepage_title', 'homepage_description' ), true ) && self::has_static_front_page() ) { return self::error( 'wpcmcp_rank_math_settings_front_page_managed_by_page', 'Use the static front page on-page SEO fields instead of Rank Math homepage templates.', 409 ); }
		if ( 'opening_hours' === $field ) {
			$hours = self::validate_opening_hours( $value );
			return is_wp_error( $hours ) ? $hours : array( $native_key => $hours );
		}
		if ( 'opening_hours_format' === $field ) {
			if ( ! in_array( $value, array( '12h', '24h' ), true ) ) { return self::invalid_value( 'opening_hours_format must be 12h or 24h.' ); }
			return array( $native_key => '12h' === $value ? 'on' : 'off' );
		}
		if ( 'geo' === $field ) {
			$coordinates = self::validate_geo( $value );
			return is_wp_error( $coordinates ) ? $coordinates : array( $native_key => $coordinates );
		}
		if ( 'price_range' === $field ) {
			$price = self::bounded_text( $value, 80 );
			if ( ! is_wp_error( $price ) && preg_match( '/[\x00-\x1F\x7F]/', $price ) ) { return self::invalid_value( 'price_range must be safe single-line plain text.' ); }
			return is_wp_error( $price ) ? $price : array( $native_key => $price );
		}
		if ( in_array( $field, array( 'local_seo_about_page', 'local_seo_contact_page' ), true ) ) {
			if ( ! is_int( $value ) || $value < 0 || ( 0 !== $value && ! self::published_page( $value ) ) ) { return self::invalid_value( $field . ' must be zero or the ID of a published page.' ); }
			return array( $native_key => $value );
		}
		if ( 'knowledgegraph_type' === $field ) {
			if ( ! in_array( $value, array( 'person', 'company' ), true ) ) { return self::invalid_value( 'knowledgegraph_type must be person or company.' ); }
			return array( $native_key => $value );
		}
		if ( in_array( $field, array( 'knowledgegraph_name', 'website_name', 'website_alternate_name', 'homepage_title', 'homepage_description' ), true ) ) {
			$max = in_array( $field, array( 'homepage_description' ), true ) ? 2000 : 500;
			$v = self::bounded_text( $value, $max ); return is_wp_error( $v ) ? $v : array( $native_key => $v );
		}
		if ( 'email' === $field ) {
			if ( ! is_string( $value ) || '' !== $value && ( ! function_exists( 'is_email' ) || ! is_email( $value ) ) || strlen( (string) $value ) > 254 ) { return self::invalid_value( 'email must be a bounded address.' ); }
			return array( $native_key => $value );
		}
		if ( 'url' === $field ) {
			if ( ! self::valid_http_url( $value, false ) ) { return self::invalid_value( 'url must be an absolute HTTP(S) URL without credentials.' ); }
			return array( $native_key => $value );
		}
		if ( 'phone' === $field ) {
			$kind = isset( $input['settings']['knowledgegraph_type'] ) ? $input['settings']['knowledgegraph_type'] : ( isset( $effective['knowledgegraph_type'] ) ? $effective['knowledgegraph_type'] : '' );
			if ( 'person' !== $kind ) { return self::invalid_value( 'phone is available only for the person Knowledge Graph type.' ); }
			$v = self::phone_value( $value ); return is_wp_error( $v ) ? $v : array( $native_key => $v );
		}
		if ( 'phone_numbers' === $field ) {
			$kind = isset( $input['settings']['knowledgegraph_type'] ) ? $input['settings']['knowledgegraph_type'] : ( isset( $effective['knowledgegraph_type'] ) ? $effective['knowledgegraph_type'] : '' );
			if ( 'company' !== $kind ) { return self::invalid_value( 'phone_numbers is available only for the company Knowledge Graph type.' ); }
			$rows = self::validate_phone_numbers( $value ); return is_wp_error( $rows ) ? $rows : array( $native_key => $rows );
		}
		if ( 'local_address' === $field ) {
			$parts = self::validate_address( $value ); if ( is_wp_error( $parts ) ) { return $parts; }
			$current = isset( $effective['local_address'] ) && is_array( $effective['local_address'] ) ? $effective['local_address'] : array();
			$map = array( 'address' => 'streetAddress', 'locality' => 'addressLocality', 'region' => 'addressRegion', 'postalcode' => 'postalCode', 'country' => 'addressCountry' );
			foreach ( $parts as $part => $text ) { $current[ $map[ $part ] ] = $text; }
			return array( $native_key => $current );
		}
		if ( 'local_business_type' === $field ) {
			$kind = isset( $input['settings']['knowledgegraph_type'] ) ? $input['settings']['knowledgegraph_type'] : ( isset( $effective['knowledgegraph_type'] ) ? $effective['knowledgegraph_type'] : '' );
			if ( 'company' !== $kind ) { return self::invalid_value( 'local_business_type is available only for company settings.' ); }
			$choices = self::native_choices( 'choices_business_types', true );
			if ( is_wp_error( $choices ) || ! array_key_exists( $value, $choices ) ) { return self::invalid_value( 'local_business_type is not a native Rank Math business type.' ); }
			return array( $native_key => $value );
		}
		if ( 'robots_global' === $field ) {
			$robots = self::validate_robots( $value ); if ( is_wp_error( $robots ) ) { return $robots; }
			if ( in_array( 'noindex', $robots, true ) && ( ! isset( $input['allow_sitewide_noindex'] ) || true !== $input['allow_sitewide_noindex'] ) ) { return self::error( 'wpcmcp_rank_math_settings_noindex_confirmation_required', 'Set allow_sitewide_noindex=true to apply noindex globally.', 400 ); }
			return array( $native_key => $robots );
		}
		if ( 'advanced_robots_global' === $field ) {
			$advanced = self::merge_advanced_robots( $value, isset( $effective[ $native_key ] ) ? $effective[ $native_key ] : array() ); return is_wp_error( $advanced ) ? $advanced : array( $native_key => $advanced );
		}
		return self::invalid_field( 'The titles field is not supported.' );
	}

	private static function prepare_general_patch( $settings, $effective, $input ) {
		$bools = array(
			'breadcrumbs', 'breadcrumbs_home', 'breadcrumbs_remove_post_title', 'breadcrumbs_ancestor_categories', 'breadcrumbs_hide_taxonomy_name',
			'add_img_alt', 'add_img_title', 'strip_category_base', 'attachment_redirect_urls', 'nofollow_external_links',
			'nofollow_image_links', 'new_window_external_links', '404_monitor_ignore_query_parameters',
		);
		$texts = array(
			'breadcrumbs_home_label' => 120, 'breadcrumbs_prefix' => 120, 'breadcrumbs_archive_format' => 250,
			'breadcrumbs_search_format' => 250, 'breadcrumbs_404_label' => 250, 'img_alt_format' => 500, 'img_title_format' => 500,
			'attachment_redirect_default' => 2048,
		);
		$writes = array(); $public = array(); $keys = array();
		$allowed = array_merge( $bools, array_keys( $texts ), array( 'breadcrumbs_separator', 'breadcrumbs_home_link', 'nofollow_domains', 'nofollow_exclude_domains', 'webmaster_verification', '404_monitor_mode', '404_monitor_limit', '404_monitor_excludes', 'llms_post_types', 'llms_taxonomies', 'llms_limit', 'llms_extra_content', 'robots_txt_content' ) );
		if ( ! self::only_keys( $settings, $allowed ) ) { return self::error( 'wpcmcp_rank_math_settings_field_unsupported', 'The general patch contains an unsupported field.', 400 ); }
		foreach ( $bools as $field ) {
			if ( ! array_key_exists( $field, $settings ) ) { continue; }
			if ( ! is_bool( $settings[ $field ] ) ) { return self::invalid_value( $field . ' must be a boolean.' ); }
			if ( in_array( $field, self::IMAGE_SEO_KEYS, true ) && ! self::module_active( 'image-seo' ) ) { return self::error( 'wpcmcp_rank_math_settings_feature_unavailable', 'The Rank Math Image SEO module is not active.', 409 ); }
			if ( in_array( $field, array( 'strip_category_base', 'attachment_redirect_urls' ), true ) && self::native_bool( isset( $effective[ $field ] ) ? $effective[ $field ] : 'off' ) !== $settings[ $field ] && ( ! isset( $input['acknowledge_permalink_change'] ) || true !== $input['acknowledge_permalink_change'] ) ) {
				return self::error( 'wpcmcp_rank_math_settings_permalink_confirmation_required', 'Set acknowledge_permalink_change=true before changing URL behavior.', 400 );
			}
			$writes[ $field ] = $settings[ $field ] ? 'on' : 'off'; $public[] = $field; $keys[] = $field;
		}
		foreach ( $texts as $field => $max ) {
			if ( ! array_key_exists( $field, $settings ) ) { continue; }
			$v = self::bounded_text( $settings[ $field ], $max ); if ( is_wp_error( $v ) ) { return $v; }
			if ( 'attachment_redirect_default' === $field && '' !== $v && ! self::valid_http_url( $v, false ) ) { return self::invalid_value( 'attachment_redirect_default must be an absolute HTTP(S) URL without credentials.' ); }
			if ( 'attachment_redirect_default' === $field ) {
				$redirect_active = array_key_exists( 'attachment_redirect_urls', $settings ) ? $settings['attachment_redirect_urls'] : self::native_bool( isset( $effective['attachment_redirect_urls'] ) ? $effective['attachment_redirect_urls'] : 'off' );
				$current_default = isset( $effective['attachment_redirect_default'] ) ? (string) $effective['attachment_redirect_default'] : '';
				if ( $redirect_active && $current_default !== $v && ( ! isset( $input['acknowledge_permalink_change'] ) || true !== $input['acknowledge_permalink_change'] ) ) {
					return self::error( 'wpcmcp_rank_math_settings_permalink_confirmation_required', 'Set acknowledge_permalink_change=true before changing the attachment redirect destination.', 400 );
				}
			}
			$writes[ $field ] = $v; $public[] = $field; $keys[] = $field;
		}
		foreach ( array( 'llms_post_types' => 'post_types', 'llms_taxonomies' => 'taxonomies' ) as $field => $kind ) {
			if ( ! array_key_exists( $field, $settings ) ) { continue; }
			$list = self::validate_llms_list( $settings[ $field ], $kind );
			if ( is_wp_error( $list ) ) { return $list; }
			$writes[ $field ] = $list; $public[] = $field; $keys[] = $field;
		}
		if ( array_key_exists( 'llms_limit', $settings ) ) {
			$limit = $settings['llms_limit'];
			if ( ! is_int( $limit ) || $limit < 1 || $limit > 100 ) { return self::invalid_value( 'llms_limit must be an integer from 1 to 100.' ); }
			$writes['llms_limit'] = $limit; $public[] = 'llms_limit'; $keys[] = 'llms_limit';
		}
		if ( array_key_exists( 'llms_extra_content', $settings ) ) {
			$text = self::multiline_text( $settings['llms_extra_content'], self::MAX_LLMS_TEXT );
			if ( is_wp_error( $text ) ) { return $text; }
			$writes['llms_extra_content'] = $text; $public[] = 'llms_extra_content'; $keys[] = 'llms_extra_content';
		}
		$robots_acknowledged = isset( $input['acknowledge_robots_block_all'] ) && true === $input['acknowledge_robots_block_all'];
		if ( array_key_exists( 'robots_txt_content', $settings ) ) {
			$robots = self::validate_robots_content( $settings['robots_txt_content'] );
			if ( is_wp_error( $robots ) ) { return $robots; }
			$gate = self::robots_write_gate( $robots['text'], $robots_acknowledged, $robots['blocks_all'] );
			if ( is_wp_error( $gate ) ) { return $gate; }
			$writes['robots_txt_content'] = $robots['text']; $public[] = 'robots_txt_content'; $keys[] = 'robots_txt_content';
		}
		if ( array_key_exists( 'breadcrumbs_separator', $settings ) ) {
			$choices = self::native_choices( 'choices_separator', isset( $effective['breadcrumbs_separator'] ) ? $effective['breadcrumbs_separator'] : '-' );
			if ( is_wp_error( $choices ) || ! array_key_exists( $settings['breadcrumbs_separator'], $choices ) ) { return self::invalid_value( 'breadcrumbs_separator is not a current Rank Math separator.' ); }
			$writes['breadcrumbs_separator'] = $settings['breadcrumbs_separator']; $public[] = 'breadcrumbs_separator'; $keys[] = 'breadcrumbs_separator';
		}
		if ( array_key_exists( 'breadcrumbs_home_link', $settings ) ) {
			if ( ! self::valid_http_url( $settings['breadcrumbs_home_link'], false ) ) { return self::invalid_value( 'breadcrumbs_home_link must be an absolute HTTP(S) URL without credentials.' ); }
			$writes['breadcrumbs_home_link'] = $settings['breadcrumbs_home_link']; $public[] = 'breadcrumbs_home_link'; $keys[] = 'breadcrumbs_home_link';
		}
		foreach ( array( 'nofollow_domains', 'nofollow_exclude_domains' ) as $field ) {
			if ( ! array_key_exists( $field, $settings ) ) { continue; }
			$list = self::validate_domain_list( $settings[ $field ] ); if ( is_wp_error( $list ) ) { return $list; }
			$writes[ $field ] = implode( "\n", $list ); $public[] = $field; $keys[] = $field;
		}
		if ( array_key_exists( 'webmaster_verification', $settings ) ) {
			$tokens = $settings['webmaster_verification'];
			if ( ! is_array( $tokens ) || self::is_list( $tokens ) || count( $tokens ) > count( self::TOKEN_KEYS ) ) { return self::invalid_field( 'webmaster_verification must be a bounded object of allowlisted service tokens.' ); }
			foreach ( $tokens as $service => $token ) {
				if ( ! is_string( $service ) || ! isset( self::TOKEN_KEYS[ $service ] ) || ! is_string( $token ) || strlen( $token ) > 200 || ( '' !== $token && ! preg_match( '/\\A[A-Za-z0-9._~=-]+\\z/', $token ) ) ) { return self::invalid_value( 'Webmaster verification values must be plain allowlisted tokens.' ); }
				$key = self::TOKEN_KEYS[ $service ];
				$writes[ $key ] = $token; $keys[] = $key; $public[] = 'webmaster_verification.' . $service;
			}
		}
		if ( array_key_exists( '404_monitor_mode', $settings ) ) {
			if ( ! in_array( $settings['404_monitor_mode'], array( 'simple', 'advanced' ), true ) ) { return self::invalid_value( '404_monitor_mode must be simple or advanced.' ); }
			$writes['404_monitor_mode'] = $settings['404_monitor_mode']; $keys[] = '404_monitor_mode'; $public[] = '404_monitor_mode';
		}
		if ( array_key_exists( '404_monitor_limit', $settings ) ) {
			$v = $settings['404_monitor_limit'];
			if ( ! is_int( $v ) || $v < 1 || $v > 10000 ) { return self::invalid_value( '404_monitor_limit must be an integer from 1 to 10000.' ); }
			$writes['404_monitor_limit'] = $v; $keys[] = '404_monitor_limit'; $public[] = '404_monitor_limit';
		}
		if ( array_key_exists( '404_monitor_ignore_query_parameters', $settings ) ) {
			if ( ! is_bool( $settings['404_monitor_ignore_query_parameters'] ) ) { return self::invalid_value( '404_monitor_ignore_query_parameters must be a boolean.' ); }
			$writes['404_monitor_ignore_query_parameters'] = $settings['404_monitor_ignore_query_parameters'] ? 'on' : 'off'; $keys[] = '404_monitor_ignore_query_parameters'; $public[] = '404_monitor_ignore_query_parameters';
		}
		if ( array_key_exists( '404_monitor_excludes', $settings ) ) {
			$list = self::validate_exclude_list( $settings['404_monitor_excludes'] ); if ( is_wp_error( $list ) ) { return $list; }
			// Rank Math reads rows of exclude/comparison; pattern rows made in its editor are kept.
			$stored = self::option_map( 'general' );
			$rows = array_values( array_filter( is_array( $stored ) && isset( $stored['404_monitor_exclude'] ) && is_array( $stored['404_monitor_exclude'] ) ? $stored['404_monitor_exclude'] : array(), static function ( $row ) { return is_array( $row ) && ! self::is_exact_exclude( $row ); } ) );
			foreach ( $list as $path ) { $rows[] = array( 'exclude' => $path, 'comparison' => 'exact' ); }
			$writes['404_monitor_exclude'] = $rows; $keys[] = '404_monitor_exclude'; $public[] = '404_monitor_excludes';
		}
		if ( array() === $writes ) { return self::invalid_field( 'The patch must include at least one supported field.' ); }
		$result = self::patch_result( $writes, $public, $keys );
		if ( ! is_wp_error( $result ) ) { $result['acknowledge_robots_block_all'] = $robots_acknowledged; }
		return $result;
	}

	private static function apply_patch( $group, $patch, $before, $rewrite ) {
		$auth = self::authorize_group( $group, $patch['keys'] );
		if ( is_wp_error( $auth ) ) { return $auth; }
		if ( ! self::valid_state( $before, $group ) ) { return self::error( 'wpcmcp_rank_math_settings_checkpoint_invalid', 'The Rank Math settings checkpoint is invalid.', 500 ); }
		$native = self::native_settings( $group );
		if ( is_wp_error( $native ) ) { return $native; }
		$current = is_array( $native['option'] ) ? $native['option'] : array();
		$map = $current;
		foreach ( $patch['writes'] as $key => $value ) { $map[ $key ] = $value; }
		if ( array_key_exists( 'robots_txt_content', $patch['writes'] ) ) {
			$gate = self::robots_write_gate( $patch['writes']['robots_txt_content'], ! empty( $patch['acknowledge_robots_block_all'] ) );
			if ( is_wp_error( $gate ) ) { return $gate; }
		}
		if ( $map !== $current ) {
			$updated = update_option( self::option_name( $group ), $map );
			if ( false === $updated && self::option_map( $group ) !== $map ) { return self::error( 'wpcmcp_rank_math_settings_write_failed', 'The Rank Math option did not accept the patch.', 500 ); }
		}
		try {
			self::native_lifecycle( $group, $rewrite, $patch['writes'] );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_rank_math_settings_lifecycle_failed', 'Rank Math settings invalidation did not complete.', 500 );
		}
		$after = self::read_state( $group );
		if ( is_wp_error( $after ) ) { return $after; }
		return self::verify_patch( $after, $before, $patch, $rewrite ) ? true : self::error( 'wpcmcp_rank_math_settings_verify_failed', 'The Rank Math settings patch did not verify.', 500 );
	}

	private static function verify_patch( $after, $before, $patch, $rewrite ) {
		if ( ! self::valid_state( $after, isset( $before['group'] ) ? $before['group'] : '' ) || ! self::valid_state( $before, $before['group'] ) || $after['opaque_hash'] !== $before['opaque_hash'] ) { return false; }
		foreach ( $patch['writes'] as $key => $expected ) {
			if ( ! isset( $after['fields'][ $key ] ) || true !== $after['fields'][ $key ]['exists'] || $after['fields'][ $key ]['value'] !== $expected ) { return false; }
		}
		return true;
	}

	private static function compensate_patch( $group, $before, $patch, $rewrite ) {
		if ( ! self::valid_state( $before, $group ) ) { return array( 'compensated' => false ); }
		$auth = self::authorize_group( $group, $patch['keys'] );
		if ( is_wp_error( $auth ) ) { return array( 'compensated' => false ); }
		$current = self::option_map( $group );
		if ( is_wp_error( $current ) ) { return array( 'compensated' => false ); }
		$map = $current;
		foreach ( $patch['writes'] as $key => $expected ) {
			$already_before = isset( $before['fields'][ $key ] ) && $before['fields'][ $key ]['exists'] && $before['fields'][ $key ]['value'] === $expected;
			$currently_expected = array_key_exists( $key, $map ) && $map[ $key ] === $expected;
			if ( ! $currently_expected && ! $already_before ) { return array( 'compensated' => false ); }
			if ( $currently_expected && isset( $before['fields'][ $key ] ) && $before['fields'][ $key ]['exists'] ) { $map[ $key ] = $before['fields'][ $key ]['value']; }
			elseif ( $currently_expected ) { unset( $map[ $key ] ); }
		}
		if ( array() === $map && empty( $before['option_exists'] ) ) { delete_option( self::option_name( $group ) ); }
		else { update_option( self::option_name( $group ), $map ); }
		try { self::native_lifecycle( $group, $rewrite, $map ); } catch ( Throwable $error ) { return array( 'compensated' => false ); }
		$after = self::read_state( $group );
		return array( 'compensated' => ! is_wp_error( $after ) && self::same_exact_state( $after, $before ) );
	}

	private static function patch_result( $writes, $public, $keys ) {
		if ( array() === $writes ) { return self::invalid_field( 'The patch must include at least one supported field.' ); }
		return array( 'writes' => $writes, 'public_fields' => array_values( array_unique( $public ) ), 'keys' => array_values( array_unique( array_keys( $writes ) ) ) );
	}

	private static function changes_rewrite_settings( $group, $writes, $effective ) {
		if ( 'general' !== $group ) { return false; }
		foreach ( array( 'strip_category_base', 'attachment_redirect_urls' ) as $key ) {
			if ( array_key_exists( $key, $writes ) && self::native_bool( isset( $effective[ $key ] ) ? $effective[ $key ] : 'off' ) !== ( 'on' === $writes[ $key ] ) ) { return true; }
		}
		return false;
	}

	/* Rank Math keeps its options in memory and registers its rewrite filters at load, so rules must rebuild on a later request. */
	private static function native_lifecycle( $group, $rewrite, $changed ) {
		self::reset_native_cache();
		if ( $rewrite ) {
			if ( is_callable( array( '\\RankMath\\Helper', 'schedule_flush_rewrite' ) ) ) { call_user_func( array( '\\RankMath\\Helper', 'schedule_flush_rewrite' ) ); }
			delete_option( 'rewrite_rules' );
		}
		do_action( 'rank_math/settings/after_save', $group, $changed );
	}

	private static function reset_native_cache() {
		$plugin = function_exists( 'rank_math' ) ? rank_math() : null;
		if ( is_object( $plugin ) && isset( $plugin->settings ) && is_callable( array( $plugin->settings, 'reset' ) ) ) { $plugin->settings->reset(); }
	}

	private static function object_maps( $data, $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) ) { $data[ $key ] = self::object_map( $data[ $key ] ); }
		}
		return $data;
	}

	/* An empty PHP array encodes as a JSON list, but these fields are objects in the output schema. */
	private static function object_map( $map ) { return array() === $map ? new stdClass() : $map; }

	private static function checkpoint_read( $group ) {
		if ( ! in_array( $group, self::GROUPS, true ) ) { return self::error( 'wpcmcp_rank_math_settings_checkpoint_invalid', 'The Rank Math settings checkpoint group is invalid.', 409 ); }
		$auth = self::authorize_group( $group, array() );
		return is_wp_error( $auth ) ? $auth : self::read_state( $group );
	}

	private static function checkpoint_restore( $group, $state ) {
		if ( ! in_array( $group, self::GROUPS, true ) || ! self::valid_state( $state, $group ) ) { return self::error( 'wpcmcp_rank_math_settings_checkpoint_invalid', 'The Rank Math settings checkpoint is invalid.', 409 ); }
		$keys = array_keys( $state['fields'] );
		$auth = self::authorize_group( $group, $keys );
		if ( is_wp_error( $auth ) ) { return $auth; }
		$native_before = self::native_settings( $group );
		if ( is_wp_error( $native_before ) ) { return $native_before; }
		$current = self::option_map( $group );
		if ( is_wp_error( $current ) ) { return $current; }
		$map = $current;
		foreach ( $state['fields'] as $key => $field ) {
			if ( ! is_string( $key ) || ! is_array( $field ) || ! array_key_exists( 'exists', $field ) || ! is_bool( $field['exists'] ) ) { return self::error( 'wpcmcp_rank_math_settings_checkpoint_invalid', 'The Rank Math settings checkpoint fields are invalid.', 500 ); }
			if ( $field['exists'] ) { $map[ $key ] = $field['value']; }
			else { unset( $map[ $key ] ); }
		}
		if ( array() === $map && empty( $state['option_exists'] ) ) { delete_option( self::option_name( $group ) ); }
		else {
			$updated = update_option( self::option_name( $group ), $map );
			if ( false === $updated && self::option_map( $group ) !== $map ) { return self::error( 'wpcmcp_rank_math_settings_restore_failed', 'The Rank Math option did not accept the checkpoint.', 500 ); }
		}
		$rewrite = false;
		if ( 'general' === $group ) {
			foreach ( array( 'strip_category_base', 'attachment_redirect_urls' ) as $key ) {
				if ( ! isset( $state['fields'][ $key ] ) ) { continue; }
				$field = $state['fields'][ $key ];
				$target = $field['exists'] ? $field['value'] : $field['effective'];
				$before = array_key_exists( $key, $native_before['effective'] ) ? $native_before['effective'][ $key ] : 'off';
				if ( self::native_bool( $before ) !== self::native_bool( $target ) ) { $rewrite = true; }
			}
		}
		try { self::native_lifecycle( $group, $rewrite, $map ); } catch ( Throwable $error ) { return self::error( 'wpcmcp_rank_math_settings_lifecycle_failed', 'Rank Math settings invalidation did not complete.', 500 ); }
		$after = self::read_state( $group );
		if ( is_wp_error( $after ) || ! self::managed_matches_snapshot( $after, $state ) ) { return self::error( 'wpcmcp_rank_math_settings_restore_failed', 'The Rank Math settings checkpoint did not verify.', 500 ); }
		return true;
	}

	private static function managed_matches_snapshot( $now, $before ) {
		if ( ! is_array( $now ) || ! is_array( $before ) || ! isset( $now['fields'], $before['fields'] ) || ! is_array( $now['fields'] ) || ! is_array( $before['fields'] ) ) { return false; }
		foreach ( $before['fields'] as $key => $field ) {
			if ( ! isset( $now['fields'][ $key ] ) || $now['fields'][ $key ]['exists'] !== $field['exists'] || ( $field['exists'] && $now['fields'][ $key ]['value'] !== $field['value'] ) ) { return false; }
		}
		return true;
	}

	public static function same_state( $now, $before ) {
		return is_array( $now ) && is_array( $before ) && isset( $now['group'], $before['group'] ) && $now['group'] === $before['group'] && self::managed_matches_snapshot( $now, $before );
	}

	public static function same_exact_state( $now, $before ) {
		return is_array( $now ) && is_array( $before ) && WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before );
	}

	private static function valid_state( $state, $group ) {
		if ( ! is_array( $state ) || ! isset( $state['version'], $state['group'], $state['option_exists'], $state['fields'], $state['opaque_hash'] ) || self::VERSION !== $state['version'] || $group !== $state['group'] || ! is_bool( $state['option_exists'] ) || ! is_array( $state['fields'] ) || count( $state['fields'] ) > 600 || ! is_string( $state['opaque_hash'] ) ) { return false; }
		foreach ( $state['fields'] as $key => $field ) {
			if ( ! is_string( $key ) || ! is_array( $field ) || ! isset( $field['exists'] ) || ! is_bool( $field['exists'] ) || ! array_key_exists( 'value', $field ) || ! array_key_exists( 'effective', $field ) ) { return false; }
			if ( ! self::safe_native_value( $field['effective'] ) || ( $field['exists'] && ! self::safe_native_value( $field['value'] ) ) ) { return false; }
		}
		return true;
	}

	public static function public_state( $state ) {
		if ( ! is_array( $state ) || ! isset( $state['group'], $state['fields'] ) || ! is_array( $state['fields'] ) ) { return array( 'state_hash' => is_array( $state ) ? WPCMCP_Guard::state_hash( $state ) : '' ); }
		return array(
			'group'                    => (string) $state['group'],
			'managed_fields'           => array_values( array_map( 'strval', array_keys( $state['fields'] ) ) ),
			'webmaster_verification'   => self::state_token_presence( $state ),
			'state_hash'               => WPCMCP_Guard::state_hash( $state ),
		);
	}

	private static function state_token_presence( $state ) {
		$out = array();
		if ( ! is_array( $state ) || ! isset( $state['fields'] ) || ! is_array( $state['fields'] ) ) { return $out; }
		foreach ( self::TOKEN_KEYS as $service => $key ) {
			if ( isset( $state['fields'][ $key ] ) ) { $field = $state['fields'][ $key ]; $out[ $service ] = ! empty( $field['exists'] ) && is_string( $field['value'] ) && '' !== $field['value']; }
		}
		return $out;
	}

	private static function token_presence( $effective ) {
		$out = array();
		foreach ( self::TOKEN_KEYS as $service => $key ) {
			if ( array_key_exists( $key, $effective ) ) { $out[ $service ] = is_string( $effective[ $key ] ) && '' !== $effective[ $key ]; }
		}
		return $out;
	}

	private static function provider_view( $effective ) {
		$providers = self::provider_objects( $effective );
		$out = array( 'post_types' => array(), 'taxonomies' => array(), 'unsupported' => array(), 'truncated' => false );
		foreach ( array( 'post_types', 'taxonomies' ) as $kind ) {
			if ( isset( $providers[ $kind ] ) && is_array( $providers[ $kind ] ) ) {
				if ( count( $providers[ $kind ] ) >= self::MAX_OBJECTS ) { $out['truncated'] = true; }
				foreach ( $providers[ $kind ] as $slug => $info ) {
					if ( count( $out[ $kind ] ) >= self::MAX_OBJECTS ) { $out['truncated'] = true; break; }
					$out[ $kind ][ $slug ] = array(
						'configured_inclusion' => (bool) $info['configured'],
						'eligible'              => (bool) $info['eligible'],
						'writable'              => (bool) $info['eligible'],
						'reason'                => (string) $info['reason'],
					);
					if ( empty( $info['eligible'] ) ) { $out['unsupported'][] = array( 'kind' => $kind, 'slug' => (string) $slug, 'reason' => (string) $info['reason'] ); }
				}
			}
		}
		return $out;
	}

	private static function provider_objects( $effective ) {
		$out = array( 'post_types' => array(), 'taxonomies' => array() );
		// The native handles_type() is also false for a provider that is only switched off, so its other conditions are checked here.
		$post_types    = self::accessible_objects( 'post' );
		$taxonomies    = self::accessible_objects( 'taxonomy' );
		foreach ( $post_types as $slug ) {
			if ( ! self::valid_slug( $slug, 32 ) ) { continue; }
			$key = 'pt_' . $slug . '_sitemap';
			$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $slug ) : null;
			$configured = array_key_exists( $key, $effective ) && self::native_bool( $effective[ $key ] );
			$filtered = self::provider_filtered( 'rank_math/sitemap/exclude_post_type', $slug );
			$eligible = $object && ! $filtered && ( 'attachment' !== $slug || ! self::attachments_redirect() );
			$reason = $filtered ? 'filtered' : ( ! $object ? 'not_registered' : ( ! $eligible ? 'ineligible' : '' ) );
			$out['post_types'][ $slug ] = array( 'registered' => (bool) $object, 'eligible' => (bool) $eligible, 'filtered' => (bool) $filtered, 'configured' => (bool) $configured, 'reason' => $reason );
		}
		$registered = function_exists( 'get_post_types' ) ? get_post_types( array(), 'objects' ) : array();
		if ( is_array( $registered ) ) {
			foreach ( $registered as $slug => $object ) {
				if ( count( $out['post_types'] ) >= self::MAX_OBJECTS ) { break; }
				if ( isset( $out['post_types'][ $slug ] ) || ! self::valid_slug( (string) $slug, 32 ) ) { continue; }
				$key = 'pt_' . $slug . '_sitemap';
				$filtered = self::provider_filtered( 'rank_math/sitemap/exclude_post_type', $slug );
				$out['post_types'][ $slug ] = array( 'registered' => true, 'eligible' => false, 'filtered' => $filtered, 'configured' => array_key_exists( $key, $effective ) && self::native_bool( $effective[ $key ] ), 'reason' => $filtered ? 'filtered' : 'not_rank_math_accessible' );
			}
		}
		foreach ( $taxonomies as $slug ) {
			if ( ! self::valid_slug( $slug, 32 ) ) { continue; }
			$key = 'tax_' . $slug . '_sitemap';
			$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $slug ) : null;
			$configured = array_key_exists( $key, $effective ) && self::native_bool( $effective[ $key ] );
			$filtered = self::provider_filtered( 'rank_math/sitemap/exclude_taxonomy', $slug );
			$viewable = $object && ( ! isset( $object->public ) || true === $object->public ) && ( ! isset( $object->object_type ) || ! is_array( $object->object_type ) || array() !== $object->object_type );
			if ( is_callable( array( '\\RankMath\\Helper', 'is_taxonomy_viewable' ) ) ) { try { $viewable = (bool) call_user_func( array( '\\RankMath\\Helper', 'is_taxonomy_viewable' ), $slug ); } catch ( Throwable $error ) { $viewable = false; } }
			$eligible = $object && $viewable && ! $filtered && ! in_array( $slug, array( 'link_category', 'nav_menu', 'post_format' ), true );
			$reason = $filtered ? 'filtered' : ( ! $object ? 'not_registered' : ( ! $eligible ? 'ineligible' : '' ) );
			$out['taxonomies'][ $slug ] = array( 'registered' => (bool) $object, 'eligible' => (bool) $eligible, 'filtered' => (bool) $filtered, 'configured' => (bool) $configured, 'reason' => $reason );
		}
		$registered_tax = function_exists( 'get_taxonomies' ) ? get_taxonomies( array(), 'objects' ) : array();
		if ( is_array( $registered_tax ) ) {
			foreach ( $registered_tax as $slug => $object ) {
				if ( count( $out['taxonomies'] ) >= self::MAX_OBJECTS ) { break; }
				if ( isset( $out['taxonomies'][ $slug ] ) || ! self::valid_slug( (string) $slug, 32 ) ) { continue; }
				$key = 'tax_' . $slug . '_sitemap';
				$filtered = self::provider_filtered( 'rank_math/sitemap/exclude_taxonomy', $slug );
				$out['taxonomies'][ $slug ] = array( 'registered' => true, 'eligible' => false, 'filtered' => $filtered, 'configured' => array_key_exists( $key, $effective ) && self::native_bool( $effective[ $key ] ), 'reason' => $filtered ? 'filtered' : 'not_rank_math_accessible' );
			}
		}
		return $out;
	}

	private static function attachments_redirect() {
		return self::native_bool( call_user_func( array( '\\RankMath\\Helper', 'get_settings' ), 'general.attachment_redirect_urls', true ) );
	}

	private static function provider_filtered( $hook, $slug ) {
		if ( ! function_exists( 'apply_filters' ) ) { return false; }
		try { return (bool) apply_filters( $hook, false, $slug ); } catch ( Throwable $error ) { return true; }
	}

	private static function accessible_objects( $kind ) {
		$method = 'post' === $kind ? 'get_accessible_post_types' : 'get_accessible_taxonomies';
		if ( ! is_callable( array( '\\RankMath\\Helper', $method ) ) ) { return array(); }
		try { $values = call_user_func( array( '\\RankMath\\Helper', $method ) ); } catch ( Throwable $error ) { return array(); }
		if ( ! is_array( $values ) ) { return array(); }
		$out = array();
		foreach ( $values as $key => $value ) {
			$slug = is_string( $key ) ? $key : ( is_string( $value ) ? $value : '' );
			if ( '' !== $slug && ! in_array( $slug, $out, true ) ) { $out[] = $slug; }
			if ( count( $out ) >= self::MAX_OBJECTS ) { break; }
		}
		return $out;
	}

	private static function probe_sitemap() {
		$url = self::sitemap_url();
		if ( '' === $url || ! self::same_site_origin( $url ) ) { return self::probe_result( 'unavailable', 0, false, false, false, 'The native sitemap URL is unavailable or outside the site origin.' ); }
		if ( ! function_exists( 'wp_safe_remote_get' ) ) { return self::probe_result( 'unavailable', 0, false, false, false, 'Safe HTTP is unavailable.' ); }
		$args = array(
			'timeout'             => 3,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_XML_BYTES,
			'reject_unsafe_urls'  => true,
			'headers'             => array( 'Accept' => 'application/xml, text/xml;q=0.9' ),
		);
		try { $response = wp_safe_remote_get( $url, $args ); } catch ( Throwable $error ) { return self::probe_result( 'unavailable', 0, false, false, false, 'The sitemap request did not complete.' ); }
		if ( is_wp_error( $response ) || ! is_array( $response ) ) { return self::probe_result( 'unavailable', 0, false, false, false, 'The sitemap request did not complete.' ); }
		$status = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		if ( $status < 200 || $status >= 300 ) { return self::probe_result( 'inconclusive', $status, false, false, false, 'The sitemap endpoint did not return a successful response.' ); }
		$body = function_exists( 'wp_remote_retrieve_body' ) ? wp_remote_retrieve_body( $response ) : '';
		if ( is_string( $body ) && strlen( $body ) >= self::MAX_XML_BYTES ) { return self::probe_result( 'inconclusive', $status, false, false, false, 'The sitemap response reached the size bound.' ); }
		if ( ! is_string( $body ) || '' === $body || preg_match( '/<!\\s*(?:DOCTYPE|ENTITY)\\b/i', $body ) ) { return self::probe_result( 'invalid_xml', $status, false, false, false, 'The response is empty or contains a forbidden DTD/entity declaration.' ); }
		if ( ! class_exists( 'DOMDocument' ) || ! function_exists( 'libxml_use_internal_errors' ) || ! defined( 'LIBXML_NONET' ) ) { return self::probe_result( 'unavailable', $status, false, false, false, 'A safe XML parser is unavailable.' ); }
		$previous = libxml_use_internal_errors( true );
		try {
			$document = new DOMDocument();
			$document->resolveExternals = false;
			$document->substituteEntities = false;
			$loaded = $document->loadXML( $body, LIBXML_NONET | ( defined( 'LIBXML_COMPACT' ) ? LIBXML_COMPACT : 0 ) );
			$root = $loaded ? $document->documentElement : null;
			if ( ! $loaded || ! $root || $document->doctype ) { return self::probe_result( 'invalid_xml', $status, false, false, false, 'The response is not a safe, well-formed sitemap document.' ); }
			$name = (string) $root->localName;
			$namespace = (string) $root->namespaceURI;
			if ( ! in_array( $name, array( 'sitemapindex', 'urlset' ), true ) || ( '' !== $namespace && 'http://www.sitemaps.org/schemas/sitemap/0.9' !== $namespace ) ) { return self::probe_result( 'invalid_xml', $status, false, false, false, 'The XML root is not a sitemap index or URL set.' ); }
			$child = false; $entries = false; $seen = 0;
			foreach ( $root->childNodes as $node ) {
				if ( XML_ELEMENT_NODE !== $node->nodeType ) { continue; }
				if ( 'sitemapindex' === $name && 'sitemap' === $node->localName ) { $child = true; $seen++; }
				if ( 'urlset' === $name && 'url' === $node->localName ) { $entries = true; $seen++; }
				if ( $seen >= 1000 ) { break; }
			}
			return self::probe_result( 'valid', $status, 'sitemapindex' === $name, $child, $entries, '' );
		} catch ( Throwable $error ) {
			return self::probe_result( 'invalid_xml', $status, false, false, false, 'The XML response could not be parsed safely.' );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	private static function probe_result( $state, $status, $index, $children, $entries, $note ) {
		return array(
			'state'                   => $state,
			'http_status'             => (int) $status,
			'index_observed'          => (bool) $index,
			'child_sitemaps_observed' => (bool) $children,
			'url_entries_observed'    => (bool) $entries,
			'note'                    => (string) $note,
		);
	}

	private static function sitemap_url() {
		$router = '\\RankMath\\Sitemap\\Router'; $sitemap = '\\RankMath\\Sitemap\\Sitemap';
		if ( ! is_callable( array( $router, 'get_base_url' ) ) || ! is_callable( array( $sitemap, 'get_sitemap_index_slug' ) ) ) { return ''; }
		try {
			$slug = call_user_func( array( $sitemap, 'get_sitemap_index_slug' ) );
			if ( ! is_string( $slug ) || ! preg_match( '/\\A[a-zA-Z0-9_-]{1,80}\\z/', $slug ) ) { return ''; }
			$url = call_user_func( array( $router, 'get_base_url' ), $slug . '.xml' );
			return is_string( $url ) && self::valid_http_url( $url, false ) ? $url : '';
		} catch ( Throwable $error ) { return ''; }
	}

	private static function same_site_origin( $url ) {
		$home = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		$left = is_string( $home ) ? parse_url( $home ) : false;
		$right = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $left ) || ! is_array( $right ) || ! isset( $left['scheme'], $left['host'], $right['scheme'], $right['host'] ) || isset( $right['user'] ) || isset( $right['pass'] ) ) { return false; }
		return strtolower( $left['scheme'] ) === strtolower( $right['scheme'] ) && strtolower( $left['host'] ) === strtolower( $right['host'] ) && self::effective_port( $left ) === self::effective_port( $right );
	}

	private static function effective_port( $parts ) {
		if ( isset( $parts['port'] ) ) { return (int) $parts['port']; }
		return isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] ) ? 443 : 80;
	}

	private static function validate_robots( $value ) {
		$allowed = array( 'index', 'noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > count( $allowed ) ) { return self::invalid_value( 'robots directives must be a bounded array.' ); }
		$out = array();
		foreach ( $value as $directive ) {
			if ( ! is_string( $directive ) || ! in_array( $directive, $allowed, true ) || in_array( $directive, $out, true ) ) { return self::invalid_value( 'A robots directive is unknown or duplicated.' ); }
			$out[] = $directive;
		}
		if ( in_array( 'index', $out, true ) && in_array( 'noindex', $out, true ) ) { return self::invalid_value( 'index and noindex cannot be combined.' ); }
		return $out;
	}

	private static function validate_opening_hours( $value ) {
		$days = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > 28 ) { return self::invalid_value( 'opening_hours must be a list of at most 28 day and time rows.' ); }
		$out = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) || self::is_list( $row ) || ! self::only_keys( $row, array( 'day', 'time' ) ) || 2 !== count( $row ) || ! isset( $row['day'], $row['time'] ) || ! is_string( $row['day'] ) || ! in_array( $row['day'], $days, true ) || ! is_string( $row['time'] ) || ! preg_match( '/\A((?:[01][0-9]|2[0-3]):[0-5][0-9])-((?:[01][0-9]|2[0-3]):[0-5][0-9])\z/', $row['time'], $parts ) ) {
				return self::invalid_value( 'Each opening_hours row needs an English weekday and a 24-hour HH:MM-HH:MM range.' );
			}
			$out[] = array( 'day' => $row['day'], 'time' => $row['time'] );
		}
		return $out;
	}

	private static function validate_geo( $value ) {
		if ( ! is_array( $value ) || self::is_list( $value ) || 2 !== count( $value ) || ! self::only_keys( $value, array( 'latitude', 'longitude' ) ) || ! array_key_exists( 'latitude', $value ) || ! array_key_exists( 'longitude', $value ) ) {
			return self::invalid_value( 'geo must contain numeric latitude and longitude values.' );
		}
		$latitude = $value['latitude'];
		$longitude = $value['longitude'];
		if ( ( ! is_int( $latitude ) && ! is_float( $latitude ) ) || ( ! is_int( $longitude ) && ! is_float( $longitude ) ) || ! is_finite( (float) $latitude ) || ! is_finite( (float) $longitude ) || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 ) {
			return self::invalid_value( 'geo coordinates must be finite numbers within latitude ±90 and longitude ±180.' );
		}
		return self::coordinate_text( $latitude ) . ',' . self::coordinate_text( $longitude );
	}

	private static function coordinate_text( $value ) {
		$value = (float) $value;
		if ( floor( $value ) === $value ) { return (string) (int) $value; }
		$text = rtrim( rtrim( number_format( $value, 14, '.', '' ), '0' ), '.' );
		return '' === $text || '-0' === $text ? '0' : $text;
	}

	private static function geo_view( $value ) {
		if ( ! is_string( $value ) || 2 !== count( explode( ',', $value ) ) ) { return null; }
		$parts = array_map( 'trim', explode( ',', $value ) );
		if ( ! is_numeric( $parts[0] ) || ! is_numeric( $parts[1] ) ) { return null; }
		$latitude = (float) $parts[0];
		$longitude = (float) $parts[1];
		if ( ! is_finite( $latitude ) || ! is_finite( $longitude ) || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 ) { return null; }
		return array( 'latitude' => $latitude, 'longitude' => $longitude );
	}

	private static function opening_hours_view( $value ) {
		$days = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) { return array(); }
		$out = array();
		foreach ( array_slice( $value, 0, 28 ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['day'], $row['time'] ) || ! is_string( $row['day'] ) || ! in_array( $row['day'], $days, true ) || ! is_string( $row['time'] ) || ! preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]-(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $row['time'] ) ) { continue; }
			$out[] = array( 'day' => $row['day'], 'time' => $row['time'] );
		}
		return $out;
	}

	private static function published_page( $id ) {
		if ( ! function_exists( 'get_post' ) || ! function_exists( 'get_post_type' ) || ! function_exists( 'get_post_status' ) ) { return false; }
		$page = get_post( $id );
		return is_object( $page ) && 'page' === get_post_type( $page ) && 'publish' === get_post_status( $page );
	}

	private static function multiline_text( $value, $max ) {
		if ( ! is_string( $value ) || strlen( $value ) > $max || 1 !== preg_match( '//u', $value ) || preg_match( '/<[a-z!\/?]/i', $value ) ) { return self::invalid_value( 'Multiline text must be plain UTF-8 within its byte limit.' ); }
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) || preg_match( '/[\x{80}-\x{9F}]/u', $value ) ) { return self::invalid_value( 'Multiline text contains a forbidden control character.' ); }
		return $value;
	}

	private static function validate_robots_content( $value ) {
		$text = self::multiline_text( $value, self::MAX_ROBOTS_TEXT );
		if ( is_wp_error( $text ) ) { return $text; }
		$active_group = false;
		$group_has_rules = false;
		$blocks_all = false;
		foreach ( explode( "\n", $text ) as $line ) {
			$commentless = preg_replace( '/#.*/', '', $line );
			$trimmed = trim( $commentless );
			if ( '' === $trimmed ) {
				if ( $group_has_rules ) { $active_group = false; $group_has_rules = false; }
				continue;
			}
			if ( ! preg_match( '/\A([A-Za-z][A-Za-z0-9_-]*)[ \t]*:[ \t]*(.*)\z/u', $trimmed, $match ) ) { return self::invalid_value( 'Each robots.txt line must be a valid directive or comment.' ); }
			$name = strtolower( $match[1] );
			$argument = trim( $match[2] );
			if ( 'user-agent' === $name ) {
				if ( '' === $argument || strlen( $argument ) > 100 || ! preg_match( '/\A[\pL\pN._*+\/-]+\z/u', $argument ) ) { return self::invalid_value( 'A robots.txt User-agent value is invalid.' ); }
				$active_group = true;
				$group_has_rules = false;
				continue;
			}
			if ( 'sitemap' === $name ) {
				if ( ! self::valid_http_url( $argument, false ) ) { return self::invalid_value( 'A robots.txt Sitemap directive needs an absolute HTTP(S) URL.' ); }
				continue;
			}
			if ( ! $active_group ) { return self::invalid_value( 'Robots.txt rules must belong to a User-agent group.' ); }
			$group_has_rules = true;
			if ( 'allow' === $name || 'disallow' === $name ) {
				if ( '' !== $argument && '/' !== substr( $argument, 0, 1 ) ) { return self::invalid_value( 'Robots.txt Allow and Disallow paths must be empty or start with slash.' ); }
				if ( 'disallow' === $name && ( '/' === $argument || preg_match( '/\A\/\*+\$?\z/', $argument ) ) ) { $blocks_all = true; }
				continue;
			}
			if ( 'crawl-delay' === $name ) {
				if ( ! preg_match( '/\A[0-9]{1,5}(?:\.[0-9]{1,3})?\z/', $argument ) || (float) $argument > 86400 ) { return self::invalid_value( 'A robots.txt Crawl-delay value is invalid.' ); }
				continue;
			}
			if ( 'host' === $name ) {
				if ( '' === $argument || strlen( $argument ) > 255 || ! preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::[0-9]{1,5})?\z/', $argument ) ) { return self::invalid_value( 'A robots.txt Host value is invalid.' ); }
				continue;
			}
			if ( 'clean-param' === $name ) {
				if ( '' === $argument || strlen( $argument ) > 2048 ) { return self::invalid_value( 'A robots.txt Clean-param value is invalid.' ); }
				continue;
			}
			return self::invalid_value( 'A robots.txt directive is not supported.' );
		}
		return array( 'text' => $text, 'blocks_all' => $blocks_all );
	}

	private static function robots_write_gate( $content, $acknowledged, $blocks_all = null ) {
		if ( null === $blocks_all ) {
			$validated = self::validate_robots_content( $content );
			if ( is_wp_error( $validated ) ) { return $validated; }
			$content = $validated['text'];
			$blocks_all = $validated['blocks_all'];
		}
		if ( $blocks_all && true !== $acknowledged ) { return self::error( 'wpcmcp_rank_math_settings_robots_block_all_confirmation_required', 'Set acknowledge_robots_block_all=true before adding a root Disallow rule.', 400 ); }
		$status = self::robots_file_status();
		if ( 'present' === $status['state'] ) { return self::error( 'wpcmcp_rank_math_settings_robots_physical_override', 'A physical robots.txt file overrides Rank Math virtual content.', 409 ); }
		if ( 'absent' !== $status['state'] ) { return self::error( 'wpcmcp_rank_math_settings_robots_filesystem_unknown', 'The physical robots.txt state could not be determined safely.', 409 ); }
		if ( ! $status['site_public'] ) { return self::error( 'wpcmcp_rank_math_settings_robots_site_private', 'Rank Math does not apply custom robots.txt content while the site is hidden from search engines.', 409 ); }
		return true;
	}

	private static function robots_site_public() {
		return absint( get_option( 'blog_public', 1 ) ) > 0;
	}

	private static function robots_txt_status() {
		$status = self::robots_file_status();
		return array( 'state' => $status['state'], 'site_public' => (bool) $status['site_public'] );
	}

	private static function robots_file_status() {
		$native_valid = false;
		$native_exists = false;
		$robots_class = '\\RankMath\\Robots_Txt';
		if ( class_exists( $robots_class ) && is_callable( array( $robots_class, 'get_robots_data' ) ) ) {
			try {
				$native = call_user_func( array( $robots_class, 'get_robots_data' ) );
				if ( is_array( $native ) && array_key_exists( 'exists', $native ) && is_bool( $native['exists'] ) && array_key_exists( 'public', $native ) ) {
					$native_valid = true;
					$native_exists = $native['exists'];
				}
			} catch ( Throwable $error ) { $native_valid = false; }
		}
		if ( $native_exists ) { return array( 'state' => 'present', 'site_public' => self::robots_site_public() ); }
		$paths = self::robots_file_paths();
		if ( is_array( $paths ) ) {
			$directories_readable = true;
			foreach ( $paths as $path ) {
				if ( file_exists( $path ) || is_link( $path ) ) { return array( 'state' => 'present', 'site_public' => self::robots_site_public() ); }
				$directory = dirname( $path );
				if ( ! is_dir( $directory ) || ! is_readable( $directory ) ) { $directories_readable = false; }
			}
			if ( $native_valid && $directories_readable ) { return array( 'state' => 'absent', 'site_public' => self::robots_site_public() ); }
		}
		return array( 'state' => 'indeterminate', 'site_public' => self::robots_site_public() );
	}

	private static function robots_file_paths() {
		if ( ! defined( 'ABSPATH' ) || '' === ABSPATH || ! function_exists( 'home_url' ) || ! function_exists( 'site_url' ) ) { return null; }
		$base = rtrim( ABSPATH, '/\\' );
		if ( '' === $base ) { return null; }
		$home = parse_url( home_url( '/' ) );
		$site = parse_url( site_url( '/' ) );
		if ( ! is_array( $home ) || ! is_array( $site ) || empty( $home['host'] ) || empty( $site['host'] ) || strtolower( $home['host'] ) !== strtolower( $site['host'] ) ) { return null; }
		$home_path = trim( isset( $home['path'] ) ? $home['path'] : '', '/' );
		$site_path = trim( isset( $site['path'] ) ? $site['path'] : '', '/' );
		$mapped = $base;
		if ( $home_path !== $site_path ) {
			if ( '' === $site_path || 0 === strpos( $home_path, $site_path . '/' ) ) {
				$suffix = '' === $site_path ? $home_path : substr( $home_path, strlen( $site_path ) + 1 );
				foreach ( array_filter( explode( '/', $suffix ), 'strlen' ) as $segment ) {
					if ( '.' === $segment || '..' === $segment || false !== strpos( $segment, '\\' ) ) { return null; }
					$mapped .= DIRECTORY_SEPARATOR . $segment;
				}
			} elseif ( '' === $home_path || 0 === strpos( $site_path, $home_path . '/' ) ) {
				$suffix = '' === $home_path ? $site_path : substr( $site_path, strlen( $home_path ) + 1 );
				foreach ( array_filter( explode( '/', $suffix ), 'strlen' ) as $segment ) {
					if ( '.' === $segment || '..' === $segment || false !== strpos( $segment, '\\' ) ) { return null; }
					$mapped = dirname( $mapped );
				}
			} else { return null; }
		}
		$roots = array_values( array_unique( array( $base, $mapped ) ) );
		return array_map( static function ( $root ) { return rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR . 'robots.txt'; }, $roots );
	}

	private static function llms_eligible_slugs( $kind ) {
		$out = array();
		if ( 'post_types' === $kind ) {
			$choices = self::native_choices( 'choices_post_types', true );
			if ( is_wp_error( $choices ) ) { return $choices; }
			unset( $choices['attachment'] );
			foreach ( array_keys( $choices ) as $slug ) {
				if ( self::valid_slug( $slug, 20 ) && post_type_exists( $slug ) ) { $out[] = $slug; }
			}
			return array_values( array_unique( $out ) );
		}
		if ( 'taxonomies' !== $kind || ! is_callable( array( '\\RankMath\\Helper', 'get_accessible_taxonomies' ) ) ) {
			return self::error( 'wpcmcp_rank_math_settings_unsupported', 'Rank Math llms.txt choices are unavailable.', 409 );
		}
		try { $choices = call_user_func( array( '\\RankMath\\Helper', 'get_accessible_taxonomies' ) ); } catch ( Throwable $error ) { $choices = null; }
		if ( ! is_array( $choices ) ) { return self::error( 'wpcmcp_rank_math_settings_unsupported', 'Rank Math llms.txt choices are unavailable.', 409 ); }
		foreach ( $choices as $key => $choice ) {
			$slug = is_string( $key ) ? $key : ( is_string( $choice ) ? $choice : ( is_object( $choice ) && isset( $choice->name ) ? $choice->name : '' ) );
			if ( self::valid_slug( $slug, 32 ) && function_exists( 'taxonomy_exists' ) && taxonomy_exists( $slug ) ) { $out[] = $slug; }
		}
		return array_values( array_unique( $out ) );
	}

	private static function validate_llms_list( $value, $kind ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > self::MAX_LLMS_ITEMS ) { return self::invalid_value( 'llms.txt selections must be string arrays of at most 50 eligible slugs.' ); }
		$eligible = self::llms_eligible_slugs( $kind );
		if ( is_wp_error( $eligible ) ) { return $eligible; }
		$out = array();
		foreach ( $value as $slug ) {
			if ( ! self::valid_slug( $slug, 32 ) ) { return self::invalid_value( 'Each llms.txt selection must be an eligible slug string.' ); }
			if ( in_array( $slug, $out, true ) ) { return self::invalid_value( 'llms.txt selection arrays cannot contain duplicate slugs.' ); }
			if ( ! in_array( $slug, $eligible, true ) ) { return self::error( 'wpcmcp_rank_math_settings_object_unsupported', 'The llms.txt selection is not an eligible Rank Math choice.', 400 ); }
			$out[] = $slug;
		}
		return $out;
	}

	private static function llms_list_view( $kind, $value ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) ) { return array(); }
		$eligible = self::llms_eligible_slugs( $kind );
		if ( is_wp_error( $eligible ) ) { return array(); }
		$out = array();
		foreach ( $value as $slug ) {
			if ( is_string( $slug ) && in_array( $slug, $eligible, true ) && ! in_array( $slug, $out, true ) ) { $out[] = $slug; }
			if ( count( $out ) >= self::MAX_LLMS_ITEMS ) { break; }
		}
		return $out;
	}

	private static function llms_limit_view() {
		try { $limit = call_user_func( array( '\\RankMath\\Helper', 'get_settings' ), 'general.llms_limit', 100 ); } catch ( Throwable $error ) { $limit = 100; }
		$limit = is_numeric( $limit ) ? (int) $limit : 100;
		return 1 <= $limit && $limit <= 100 ? $limit : 100;
	}

	private static function settings_preview( $settings ) {
		$fields = array( 'opening_hours', 'opening_hours_format', 'geo', 'price_range', 'local_seo_about_page', 'local_seo_contact_page', 'llms_post_types', 'llms_taxonomies', 'llms_limit', 'llms_extra_content', 'robots_txt_content' );
		$preview = array();
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $settings ) ) { continue; }
			$preview[ $field ] = 'robots_txt_content' === $field ? str_replace( array( "\r\n", "\r" ), "\n", $settings[ $field ] ) : $settings[ $field ];
		}
		return $preview;
	}

	private static function merge_advanced_robots( $patch, $current ) {
		if ( ! is_array( $patch ) || self::is_list( $patch ) || array() === $patch || count( $patch ) > 3 ) { return self::invalid_value( 'Advanced robots must be a bounded object.' ); }
		$allowed = array( 'max-snippet', 'max-video-preview', 'max-image-preview' );
		if ( ! is_array( $current ) ) { $current = array(); }
		foreach ( $patch as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) { return self::invalid_field( 'The advanced robots field is not supported.' ); }
			if ( 'max-image-preview' === $key ) {
				if ( ! in_array( $value, array( 'none', 'standard', 'large' ), true ) ) { return self::invalid_value( 'max-image-preview must be none, standard, or large.' ); }
			} elseif ( ! is_int( $value ) || $value < -1 || $value > 10000 ) { return self::invalid_value( $key . ' must be an integer from -1 to 10000.' ); }
			$current[ $key ] = is_int( $value ) ? (string) $value : $value;
		}
		return $current;
	}

	private static function validate_address( $value ) {
		$map = array( 'address' => 250, 'locality' => 120, 'region' => 120, 'postalcode' => 40, 'country' => 100 );
		if ( ! is_array( $value ) || self::is_list( $value ) || array() === $value || count( $value ) > count( $map ) || ! self::only_keys( $value, array_keys( $map ) ) ) { return self::invalid_field( 'local_address must contain supported address parts only.' ); }
		$out = array();
		foreach ( $value as $key => $text ) { $clean = self::bounded_text( $text, $map[ $key ] ); if ( is_wp_error( $clean ) ) { return $clean; } $out[ $key ] = $clean; }
		return $out;
	}

	private static function validate_phone_numbers( $value ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > 5 ) { return self::invalid_field( 'phone_numbers must be a bounded list.' ); }
		$choices = self::native_choices( 'choices_phone_types' );
		if ( is_wp_error( $choices ) ) { return self::error( 'wpcmcp_rank_math_settings_unsupported', 'Rank Math phone type definitions are unavailable.', 409 ); }
		$out = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) || self::is_list( $row ) || ! self::only_keys( $row, array( 'type', 'number' ) ) || ! isset( $row['type'], $row['number'] ) || ! is_string( $row['type'] ) || ! array_key_exists( $row['type'], $choices ) ) { return self::invalid_field( 'Each phone number needs a native type and number.' ); }
			$number = self::phone_value( $row['number'] ); if ( is_wp_error( $number ) || '' === $number ) { return self::invalid_value( 'A company phone number is invalid.' ); }
			$out[] = array( 'type' => $row['type'], 'number' => $number );
		}
		return $out;
	}

	private static function phone_value( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 40 || ( '' !== $value && ! preg_match( '/\\A[+0-9(). x#-]{3,40}\\z/', $value ) ) ) { return self::invalid_value( 'A phone value is invalid.' ); }
		return $value;
	}

	private static function validate_domain_list( $value ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > self::MAX_DOMAINS ) { return self::invalid_field( 'Domain lists must be bounded arrays.' ); }
		$out = array();
		foreach ( $value as $domain ) {
			if ( ! is_string( $domain ) || strlen( $domain ) > 253 || ! preg_match( '/\\A(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*\\z/', $domain ) ) { return self::invalid_value( 'Each domain must be an exact hostname without URL syntax.' ); }
			$domain = strtolower( $domain ); if ( ! in_array( $domain, $out, true ) ) { $out[] = $domain; }
		}
		return $out;
	}

	private static function validate_exclude_list( $value ) {
		if ( ! is_array( $value ) || ! self::is_list( $value ) || count( $value ) > self::MAX_EXCLUDES ) { return self::invalid_field( '404 exclusions must be a bounded array.' ); }
		$out = array();
		foreach ( $value as $path ) {
			if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 200 || false !== strpos( $path, '?' ) || false !== strpos( $path, '#' ) || false !== strpos( $path, '*' ) || false !== strpos( $path, '\\' ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $path ) || false !== strpos( $path, '..' ) ) { return self::invalid_value( '404 exclusions must be exact local paths without query, fragment, wildcard, or traversal.' ); }
			// The monitor compares the raw request path, without outer slashes and with non-ASCII bytes percent-encoded.
			$path = preg_replace_callback( '/[\\x80-\\xFF]/', static function ( $byte ) { return rawurlencode( $byte[0] ); }, trim( $path, '/' ) );
			if ( '' === $path || preg_match( '/[\\x00-\\x20]/', $path ) ) { return self::invalid_value( 'A 404 exclusion is invalid.' ); }
			if ( ! in_array( $path, $out, true ) ) { $out[] = $path; }
		}
		return $out;
	}

	private static function domain_list_from_native( $value ) {
		if ( is_array( $value ) ) { return array_values( array_filter( array_map( 'trim', $value ), 'strlen' ) ); }
		if ( ! is_string( $value ) || '' === trim( $value ) ) { return array(); }
		return array_values( array_filter( array_map( 'trim', preg_split( '/\\r?\\n/', $value ) ), 'strlen' ) );
	}

	private static function is_exact_exclude( $row ) {
		return empty( $row['comparison'] ) || 'exact' === $row['comparison'];
	}

	private static function exclude_paths( $rows ) {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && isset( $row['exclude'] ) && is_string( $row['exclude'] ) && '' !== $row['exclude'] && self::is_exact_exclude( $row ) ) { $out[] = $row['exclude']; }
		}
		return $out;
	}

	private static function native_choices( $method, ...$args ) {
		if ( ! is_callable( array( '\\RankMath\\Helper', $method ) ) ) { return self::error( 'wpcmcp_rank_math_settings_unsupported', 'A native Rank Math choice list is unavailable.', 409 ); }
		try { $choices = call_user_func_array( array( '\\RankMath\\Helper', $method ), $args ); } catch ( Throwable $error ) { return self::error( 'wpcmcp_rank_math_settings_unsupported', 'A native Rank Math choice list is unavailable.', 409 ); }
		return is_array( $choices ) ? $choices : self::error( 'wpcmcp_rank_math_settings_unsupported', 'A native Rank Math choice list is invalid.', 409 );
	}

	private static function option_map( $group ) {
		$map = get_option( self::option_name( $group ), null );
		if ( null !== $map && ! is_array( $map ) ) { return self::error( 'wpcmcp_rank_math_settings_store_corrupt', 'The Rank Math settings option is not a map.', 500 ); }
		return is_array( $map ) ? $map : array();
	}

	private static function option_name( $group ) { return 'rank-math-options-' . $group; }

	private static function module_active( $slug ) {
		return WPCMCP_Rank_Math_Onpage::module_available( $slug ) && WPCMCP_Rank_Math_Onpage::module_active( $slug );
	}

	private static function has_static_front_page() {
		return 'page' === get_option( 'show_on_front' ) && absint( get_option( 'page_on_front', 0 ) ) > 0;
	}

	private static function valid_slug( $slug, $max ) {
		return is_string( $slug ) && strlen( $slug ) <= $max && 1 === preg_match( '/\\A[a-z0-9_-]+\\z/', $slug );
	}

	private static function valid_http_url( $url, $same_origin ) {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || preg_match( '/[\\x00-\\x20\\x7F]/', $url ) ) { return false; }
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) { return false; }
		return ! $same_origin || self::same_site_origin( $url );
	}

	private static function bounded_text( $value, $max ) {
		if ( ! is_string( $value ) || strlen( $value ) > $max || false !== strpos( $value, chr( 0 ) ) || preg_match( '/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F]/', $value ) || preg_match( '#<[a-z!/?]#i', $value ) || 1 !== preg_match( '//u', $value ) ) { return self::invalid_value( 'A text field is invalid or exceeds its bound.' ); }
		return $value;
	}

	private static function safe_native_value( $value, $depth = 0 ) {
		if ( $depth > 8 ) { return false; }
		if ( is_string( $value ) ) { return strlen( $value ) <= 32768 && 1 === preg_match( '//u', $value ); }
		if ( is_null( $value ) || is_bool( $value ) || is_int( $value ) ) { return true; }
		if ( is_float( $value ) ) { return is_finite( $value ); }
		if ( ! is_array( $value ) || count( $value ) > 256 ) { return false; }
		foreach ( $value as $key => $item ) {
			if ( ! ( is_int( $key ) || ( is_string( $key ) && strlen( $key ) <= 128 ) ) || ! self::safe_native_value( $item, $depth + 1 ) ) { return false; }
		}
		return true;
	}

	private static function native_bool( $value ) {
		if ( ! is_bool( $value ) && ! is_int( $value ) && ! is_string( $value ) ) { return false; }
		$normalized = strtolower( (string) $value );
		return true === $value || 1 === $value || '1' === $normalized || 'on' === $normalized || 'yes' === $normalized;
	}

	private static function only_keys( $data, $allowed ) {
		if ( ! is_array( $data ) ) { return false; }
		foreach ( $data as $key => $value ) { if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) { return false; } }
		return true;
	}

	private static function is_list( $value ) {
		if ( ! is_array( $value ) ) { return false; }
		if ( array() === $value ) { return true; }
		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) { return $value; }
		if ( ! self::is_list( $value ) ) { ksort( $value, SORT_STRING ); }
		$out = array();
		foreach ( $value as $key => $item ) { $out[ $key ] = self::canonicalize( $item ); }
		return $out;
	}

	private static function invalid_value( $message ) { return self::error( 'wpcmcp_rank_math_settings_value_invalid', $message, 400 ); }
	private static function invalid_field( $message ) { return self::error( 'wpcmcp_rank_math_settings_field_invalid', $message, 400 ); }
	private static function error( $code, $message, $status ) { return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => (int) $status ) ); }
}
