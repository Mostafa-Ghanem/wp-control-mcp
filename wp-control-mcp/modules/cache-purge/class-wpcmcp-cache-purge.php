<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Cache_Purge {
	const CAPABILITY_PURGE         = 'edit_pages';
	const CAPABILITY_PURGE_ALL     = 'manage_options';
	const MAX_TARGETS              = 20;
	const PURGE_ALL_LOCK_TRANSIENT = 'wpcmcp_purge_all_lock';
	const PURGE_ALL_LOCK_SECONDS   = 300;

	public static function boot() {
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'register_guardrail_targets' ) );
	}

	public static function register_guardrail_targets( $targets ) {
		if ( ! is_array( $targets ) ) {
			$targets = array();
		}
		$empty = static function ( $input = array() ) {
			return array(
				'posts' => array(),
				'types' => array(),
				'areas' => array(),
			);
		};
		$targets['grenada-wp-control/cache-purge']     = $empty;
		$targets['grenada-wp-control/cache-purge-all'] = $empty;
		return $targets;
	}

	public static function abilities() {
		return array(
			array(
				'name'          => 'cache-purge',
				'label'         => 'Purge Page Cache',
				'description'   => 'Request page cache purges for 1 to 20 targets (post_ids and/or same-site URLs, including editable WPML translations) via LiteSpeed Cache and/or WP Rocket. Requires confirm: true unless dry_run: true. Maintenance operation with no checkpoint to restore.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY_PURGE,
				'callback'      => array( __CLASS__, 'purge' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_ids' => array(
							'type'        => 'array',
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => 'Editable post or page IDs to purge (combined with urls, 1 to 20 targets).',
						),
						'urls'     => array(
							'type'        => 'array',
							'items'       => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'description' => 'Same-site or active WPML domain URLs resolving to editable posts or the home URL (combined with post_ids, 1 to 20 targets).',
						),
						'confirm'  => array(
							'type'        => 'boolean',
							'description' => 'Must be true to execute the cache purge.',
						),
						'dry_run'  => array(
							'type'        => 'boolean',
							'description' => 'When true, validate targets and list resolved URLs and providers without requesting a purge.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema' => self::purge_output_schema(),
				'keywords'      => array( 'cache', 'purge', 'clear', 'litespeed', 'wp-rocket', 'rocket', 'url', 'post' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
			array(
				'name'          => 'cache-purge-all',
				'label'         => 'Purge All Site Caches',
				'description'   => 'Request a full-site cache purge via LiteSpeed Cache and/or WP Rocket. Note: litespeed_purge_all also clears generated CSS/JS, the object cache, and OPcache. Limited to once every 5 minutes per site, requires confirm: true, and requires manage_options (not available to the service role).',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY_PURGE_ALL,
				'callback'      => array( __CLASS__, 'purge_all' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Must be true to execute the full-site cache purge.',
						),
						'dry_run' => array(
							'type'        => 'boolean',
							'description' => 'When true, list active cache providers without requesting a purge.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema' => self::purge_all_output_schema(),
				'keywords'      => array( 'cache', 'purge', 'clear', 'all', 'site', 'litespeed', 'wp-rocket', 'rocket' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	public static function purge( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$dry_run = isset( $input['dry_run'] ) && true === $input['dry_run'];
		$confirm = isset( $input['confirm'] ) && true === $input['confirm'];

		if ( ! $dry_run && ! $confirm ) {
			return new WP_Error(
				'wpcmcp_confirmation_required',
				__( 'Set confirm to true to request a cache purge.', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}

		$raw_post_ids = isset( $input['post_ids'] ) && is_array( $input['post_ids'] ) ? $input['post_ids'] : array();
		$raw_urls     = isset( $input['urls'] ) && is_array( $input['urls'] ) ? $input['urls'] : array();
		$total        = count( $raw_post_ids ) + count( $raw_urls );

		if ( $total < 1 ) {
			return new WP_Error(
				'wpcmcp_invalid_input',
				__( 'Provide at least one post_id or url.', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}
		if ( $total > self::MAX_TARGETS ) {
			return new WP_Error(
				'wpcmcp_too_many_targets',
				__( 'At most 20 targets may be purged in a single request.', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}

		$allowed_hosts = self::allowed_hosts();
		$home_urls     = self::allowed_home_urls();
		$post_ids      = array();
		$url_targets   = array();
		$all_urls      = array();

		foreach ( $raw_post_ids as $raw_id ) {
			$post_id = is_int( $raw_id ) ? $raw_id : absint( $raw_id );
			if ( $post_id < 1 ) {
				return new WP_Error(
					'wpcmcp_invalid_input',
					__( 'Each post_id must be a positive integer.', 'wp-control-mcp' ),
					array( 'status' => 400 )
				);
			}
			$post = get_post( $post_id );
			if ( ! $post ) {
				return new WP_Error(
					'wpcmcp_content_not_found',
					__( 'The requested post was not found.', 'wp-control-mcp' ),
					array( 'status' => 404 )
				);
			}
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error(
					'wpcmcp_forbidden',
					__( 'You cannot edit one or more of the requested posts.', 'wp-control-mcp' ),
					array( 'status' => 403 )
				);
			}

			if ( ! in_array( $post_id, $post_ids, true ) ) {
				$post_ids[] = $post_id;
			}

			$permalink = get_permalink( $post_id );
			if ( is_string( $permalink ) && '' !== $permalink && ! in_array( $permalink, $all_urls, true ) ) {
				$all_urls[] = $permalink;
			}

			foreach ( self::editable_wpml_translation_urls( $post, $allowed_hosts ) as $tr_url ) {
				if ( ! in_array( $tr_url, $url_targets, true ) ) {
					$url_targets[] = $tr_url;
				}
				if ( ! in_array( $tr_url, $all_urls, true ) ) {
					$all_urls[] = $tr_url;
				}
			}
		}

		foreach ( $raw_urls as $raw_url ) {
			$validated = self::validate_url( $raw_url, $allowed_hosts );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			if ( ! self::is_allowed_home_url( $validated, $home_urls ) ) {
				$resolved_id = function_exists( 'url_to_postid' ) ? absint( url_to_postid( $validated ) ) : 0;
				if ( $resolved_id < 1 ) {
					return new WP_Error(
						'wpcmcp_url_not_allowed',
						__( 'URL must resolve to an editable post or be the site home URL.', 'wp-control-mcp' ),
						array( 'status' => 403 )
					);
				}
				$resolved_post = get_post( $resolved_id );
				if ( ! $resolved_post || ! current_user_can( 'edit_post', $resolved_id ) ) {
					return new WP_Error(
						'wpcmcp_forbidden',
						__( 'You cannot edit the post resolved from the requested URL.', 'wp-control-mcp' ),
						array( 'status' => 403 )
					);
				}
			}

			if ( ! in_array( $validated, $url_targets, true ) ) {
				$url_targets[] = $validated;
			}
			if ( ! in_array( $validated, $all_urls, true ) ) {
				$all_urls[] = $validated;
			}
		}

		$active   = self::active_cache_plugins();
		$warnings = self::build_warnings( $active );

		if ( $dry_run ) {
			return array(
				'dry_run'          => true,
				'providers'        => array(
					'litespeed' => $active['litespeed'] ? 'would_request' : 'not_active',
					'wp_rocket' => $active['wp_rocket'] ? 'would_request' : 'not_active',
				),
				'post_ids'         => $post_ids,
				'urls'             => $all_urls,
				'warnings'         => $warnings,
				'audit_request_id' => '',
				'checkpoint_id'    => 0,
			);
		}

		$providers = array(
			'litespeed' => 'not_active',
			'wp_rocket' => 'not_active',
		);

		if ( $active['litespeed'] ) {
			try {
				foreach ( $post_ids as $pid ) {
					do_action( 'litespeed_purge_post', $pid );
				}
				foreach ( $url_targets as $target_url ) {
					do_action( 'litespeed_purge_url', $target_url );
				}
				$providers['litespeed'] = 'requested';
			} catch ( Throwable $e ) {
				$providers['litespeed'] = 'failed';
			}
		}

		if ( $active['wp_rocket'] ) {
			try {
				$missing = false;
				if ( ! empty( $post_ids ) ) {
					if ( function_exists( 'rocket_clean_post' ) ) {
						foreach ( $post_ids as $pid ) {
							rocket_clean_post( $pid );
						}
					} else {
						$missing = true;
					}
				}
				if ( ! empty( $url_targets ) ) {
					if ( function_exists( 'rocket_clean_files' ) ) {
						rocket_clean_files( $url_targets );
					} else {
						$missing = true;
					}
				}
				$providers['wp_rocket'] = $missing ? 'failed' : 'requested';
			} catch ( Throwable $e ) {
				$providers['wp_rocket'] = 'failed';
			}
		}

		$any_failed = in_array( 'failed', $providers, true );
		$resource   = ! empty( $post_ids ) ? 'posts:' . implode( ',', $post_ids ) : 'urls:' . count( $all_urls );
		$audit_id   = WPCMCP_Audit::log(
			'grenada-wp-control/cache-purge',
			'maintenance',
			'cache',
			$resource,
			null,
			array(
				'providers' => $providers,
				'post_ids'  => $post_ids,
				'urls'      => $all_urls,
				'warnings'  => $warnings,
			),
			$any_failed ? 'failed' : 'success',
			$any_failed ? 'provider_failed' : '',
			0
		);

		return array(
			'dry_run'          => false,
			'providers'        => $providers,
			'post_ids'         => $post_ids,
			'urls'             => $all_urls,
			'warnings'         => $warnings,
			'audit_request_id' => $audit_id,
			'checkpoint_id'    => 0,
		);
	}

	public static function purge_all( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$dry_run = isset( $input['dry_run'] ) && true === $input['dry_run'];
		$confirm = isset( $input['confirm'] ) && true === $input['confirm'];

		if ( ! $dry_run && ! $confirm ) {
			return new WP_Error(
				'wpcmcp_confirmation_required',
				__( 'Set confirm to true to request a full-site cache purge.', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}

		$active   = self::active_cache_plugins();
		$warnings = self::build_warnings( $active );
		$urls     = array( home_url( '/' ) );

		if ( $dry_run ) {
			return array(
				'dry_run'          => true,
				'providers'        => array(
					'litespeed' => $active['litespeed'] ? 'would_request' : 'not_active',
					'wp_rocket' => $active['wp_rocket'] ? 'would_request' : 'not_active',
				),
				'urls'             => $urls,
				'warnings'         => $warnings,
				'audit_request_id' => '',
				'checkpoint_id'    => 0,
			);
		}

		$locked_until = get_transient( self::PURGE_ALL_LOCK_TRANSIENT );
		if ( false !== $locked_until ) {
			$now         = time();
			$retry_after = is_numeric( $locked_until ) && (int) $locked_until > $now
				? (int) $locked_until - $now
				: self::PURGE_ALL_LOCK_SECONDS;
			return new WP_Error(
				'wpcmcp_rate_limited',
				__( 'Full-site cache purge may run at most once every 5 minutes.', 'wp-control-mcp' ),
				array(
					'status'      => 429,
					'retry_after' => max( 1, (int) $retry_after ),
				)
			);
		}

		set_transient(
			self::PURGE_ALL_LOCK_TRANSIENT,
			time() + self::PURGE_ALL_LOCK_SECONDS,
			self::PURGE_ALL_LOCK_SECONDS
		);

		$providers = array(
			'litespeed' => 'not_active',
			'wp_rocket' => 'not_active',
		);

		if ( $active['litespeed'] ) {
			try {
				do_action( 'litespeed_purge_all' );
				$providers['litespeed'] = 'requested';
			} catch ( Throwable $e ) {
				$providers['litespeed'] = 'failed';
			}
		}

		if ( $active['wp_rocket'] ) {
			try {
				if ( function_exists( 'rocket_clean_domain' ) ) {
					rocket_clean_domain();
					$providers['wp_rocket'] = 'requested';
				} else {
					$providers['wp_rocket'] = 'failed';
				}
			} catch ( Throwable $e ) {
				$providers['wp_rocket'] = 'failed';
			}
		}

		$any_failed = in_array( 'failed', $providers, true );
		$audit_id   = WPCMCP_Audit::log(
			'grenada-wp-control/cache-purge-all',
			'maintenance',
			'cache',
			'site',
			null,
			array(
				'providers' => $providers,
				'urls'      => $urls,
				'warnings'  => $warnings,
			),
			$any_failed ? 'failed' : 'success',
			$any_failed ? 'provider_failed' : '',
			0
		);

		return array(
			'dry_run'          => false,
			'providers'        => $providers,
			'urls'             => $urls,
			'warnings'         => $warnings,
			'audit_request_id' => $audit_id,
			'checkpoint_id'    => 0,
		);
	}

	private static function active_cache_plugins() {
		if ( class_exists( 'WPCMCP_Site_Context' ) && is_callable( array( 'WPCMCP_Site_Context', 'cache_plugins' ) ) ) {
			$detected = WPCMCP_Site_Context::cache_plugins();
			if ( is_array( $detected ) ) {
				return array(
					'litespeed' => ! empty( $detected['litespeed'] ),
					'wp_rocket' => ! empty( $detected['wp_rocket'] ),
				);
			}
		}
		return array(
			'litespeed' => defined( 'LSCWP_V' ),
			'wp_rocket' => defined( 'WP_ROCKET_VERSION' ),
		);
	}

	private static function build_warnings( $active ) {
		if ( ! empty( $active['litespeed'] ) && ! empty( $active['wp_rocket'] ) ) {
			return array( 'two_page_caches' );
		}
		return array();
	}

	private static function allowed_hosts() {
		$hosts   = array();
		$sources = array( home_url( '/' ) );
		if ( function_exists( 'site_url' ) ) {
			$sources[] = site_url( '/' );
		}
		foreach ( self::wpml_language_urls() as $lang_url ) {
			$sources[] = $lang_url;
		}
		foreach ( $sources as $url ) {
			$parsed = self::parse_url( $url );
			if ( is_array( $parsed ) && ! empty( $parsed['host'] ) ) {
				$host = strtolower( trim( (string) $parsed['host'] ) );
				if ( '' !== $host && ! in_array( $host, $hosts, true ) ) {
					$hosts[] = $host;
				}
			}
		}
		return $hosts;
	}

	private static function allowed_home_urls() {
		$urls    = array();
		$sources = array( home_url( '/' ) );
		foreach ( self::wpml_language_urls() as $lang_url ) {
			$sources[] = $lang_url;
		}
		foreach ( $sources as $url ) {
			$normalized = self::normalize_home_key( $url );
			if ( '' !== $normalized && ! in_array( $normalized, $urls, true ) ) {
				$urls[] = $normalized;
			}
		}
		return $urls;
	}

	private static function wpml_language_urls() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return array();
		}
		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$urls = array();
		foreach ( $raw as $row ) {
			$url = '';
			if ( is_array( $row ) && isset( $row['url'] ) && is_string( $row['url'] ) ) {
				$url = $row['url'];
			} elseif ( is_object( $row ) && isset( $row->url ) && is_string( $row->url ) ) {
				$url = $row->url;
			}
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	private static function editable_wpml_translation_urls( $post, $allowed_hosts ) {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return array();
		}
		$element_type = (string) apply_filters( 'wpml_element_type', $post->post_type );
		$trid         = absint( apply_filters( 'wpml_element_trid', null, $post->ID, $element_type ) );
		if ( ! $trid ) {
			return array();
		}
		$rows = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$urls = array();
		foreach ( $rows as $key => $row ) {
			$element_id = is_object( $row ) && isset( $row->element_id )
				? absint( $row->element_id )
				: ( is_array( $row ) && isset( $row['element_id'] ) ? absint( $row['element_id'] ) : 0 );
			if ( $element_id < 1 || $element_id === (int) $post->ID ) {
				continue;
			}
			$tr_post = get_post( $element_id );
			if ( ! $tr_post || ! current_user_can( 'edit_post', $element_id ) ) {
				continue;
			}

			$lang_code = is_object( $row ) && isset( $row->language_code )
				? (string) $row->language_code
				: ( is_array( $row ) && isset( $row['language_code'] ) ? (string) $row['language_code'] : (string) $key );

			$permalink = get_permalink( $element_id );
			$tr_url    = is_string( $permalink ) ? (string) apply_filters( 'wpml_permalink', $permalink, $lang_code ) : '';
			$valid     = self::validate_url( $tr_url, $allowed_hosts );
			if ( ! is_wp_error( $valid ) && ! in_array( $valid, $urls, true ) ) {
				$urls[] = $valid;
			}
		}

		return $urls;
	}

	private static function validate_url( $raw_url, $allowed_hosts ) {
		if ( ! is_string( $raw_url ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URL must be a string.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$url = trim( $raw_url );
		if ( '' === $url || preg_match( '/[\s\x00-\x1f\x7f]/', $url ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URL is empty or contains invalid characters.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( 0 === strpos( $url, '//' ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'Scheme-relative URLs are not allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( false !== strpos( $url, '*' ) || false !== strpos( $url, '#' ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'Wildcards and fragments are not allowed in purge URLs.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$parsed = self::parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URL could not be parsed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'Only http and https URLs are allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URLs with user info are not allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( isset( $parsed['port'] ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URLs with an explicit port are not allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( isset( $parsed['fragment'] ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URL fragments are not allowed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$host = strtolower( (string) $parsed['host'] );
		if ( ! in_array( $host, $allowed_hosts, true ) ) {
			return new WP_Error( 'wpcmcp_invalid_url', __( 'URL host is not allowed for this site.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		return $url;
	}

	private static function is_allowed_home_url( $url, $home_urls ) {
		$key = self::normalize_home_key( $url );
		return '' !== $key && in_array( $key, $home_urls, true );
	}

	private static function normalize_home_key( $url ) {
		$parsed = self::parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return '';
		}
		if ( isset( $parsed['query'] ) && '' !== (string) $parsed['query'] ) {
			return '';
		}
		$scheme = strtolower( (string) $parsed['scheme'] );
		$host   = strtolower( (string) $parsed['host'] );
		$path   = isset( $parsed['path'] ) ? rtrim( (string) $parsed['path'], '/' ) : '';
		return $scheme . '://' . $host . $path;
	}

	private static function parse_url( $url ) {
		return function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( (string) $url );
	}

	private static function providers_schema() {
		$status_enum = array( 'requested', 'not_active', 'failed', 'would_request' );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'litespeed' => array(
					'type' => 'string',
					'enum' => $status_enum,
				),
				'wp_rocket' => array(
					'type' => 'string',
					'enum' => $status_enum,
				),
			),
			'required'             => array( 'litespeed', 'wp_rocket' ),
			'additionalProperties' => false,
		);
	}

	private static function purge_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dry_run'          => array( 'type' => 'boolean' ),
				'providers'        => self::providers_schema(),
				'post_ids'         => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'urls'             => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'warnings'         => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'audit_request_id' => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
			),
			'required'             => array( 'dry_run', 'providers', 'post_ids', 'urls', 'warnings', 'audit_request_id', 'checkpoint_id' ),
			'additionalProperties' => false,
		);
	}

	private static function purge_all_output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dry_run'          => array( 'type' => 'boolean' ),
				'providers'        => self::providers_schema(),
				'urls'             => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'warnings'         => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'audit_request_id' => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
			),
			'required'             => array( 'dry_run', 'providers', 'urls', 'warnings', 'audit_request_id', 'checkpoint_id' ),
			'additionalProperties' => false,
		);
	}
}
