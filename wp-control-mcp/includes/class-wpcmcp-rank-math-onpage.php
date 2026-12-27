<?php

defined( 'ABSPATH' ) || exit;

/**
 * The on-page SEO fields beyond title, description and canonical, shared by the page tools and seo-content-*.
 * Every meta key is fixed here; callers never name one. Rank Math supports all fields, Yoast only robots.
 * Also holds the write path of both tool families and a small per-resource lock.
 */
final class WPCMCP_Rank_Math_Onpage {
	const LEGACY = array( 'title', 'description', 'canonical' );
	const FIELDS = array( 'focus_keyword', 'robots', 'advanced_robots', 'breadcrumb_title', 'pillar_content', 'primary_term', 'open_graph', 'twitter', 'schema' );

	const ROBOTS        = array( 'index', 'noindex', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );
	const YOAST_NOINDEX = '_yoast_wpseo_meta-robots-noindex';
	const YOAST_FOLLOW  = '_yoast_wpseo_meta-robots-nofollow';
	const YOAST_ADV     = '_yoast_wpseo_meta-robots-adv';
	const SCHEMA_PREFIX = 'rank_math_schema_';
	const SCHEMA_TYPES  = array( 'Article', 'BlogPosting', 'NewsArticle', 'WebPage', 'Service', 'FAQPage', 'Product' );
	/* Which typed properties each schema type takes, and their length limit. */
	const SCHEMA_FIELDS = array(
		'Article'     => array( 'headline' => 200, 'description' => 1000 ),
		'BlogPosting' => array( 'headline' => 200, 'description' => 1000 ),
		'NewsArticle' => array( 'headline' => 200, 'description' => 1000 ),
		'WebPage'     => array( 'name' => 200, 'description' => 1000 ),
		'Service'     => array( 'name' => 200, 'description' => 1000, 'serviceType' => 100 ),
		'FAQPage'     => array( 'questions' => 0 ),
		'Product'     => array( 'name' => 200, 'description' => 1000, 'sku' => 100, 'brand' => 200, 'price' => 0, 'currency' => 0, 'availability' => 0, 'image_id' => 0 ),
	);
	const AVAILABILITY = array( 'InStock', 'OutOfStock', 'PreOrder', 'BackOrder', 'Discontinued' );
	const SCHEMA_ORG   = 'https://schema.org/';
	/* Active ISO 4217 codes. */
	const CURRENCIES = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG';
	/* Group of each field, which decides the Rank Math capability. */
	const GROUPS = array(
		'focus_keyword'    => 'general',
		'pillar_content'   => 'general',
		'primary_term'     => 'general',
		'robots'           => 'advanced',
		'advanced_robots'  => 'advanced',
		'breadcrumb_title' => 'advanced',
		'open_graph'       => 'social',
		'twitter'          => 'social',
		'schema'           => 'snippet',
	);
	const LOCK_TTL = 120;

	/* ---- Schemas. ---- */

	public static function input_properties() {
		$text = static function ( $max, $description ) { return array( 'type' => 'string', 'maxLength' => $max, 'description' => $description ); };
		$social = array(
			'title'       => $text( 500, 'Empty string restores inheritance.' ),
			'description' => $text( 1000, 'Empty string restores inheritance.' ),
			'image_id'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'An image attachment ID. 0 removes the override.' ),
		);
		return array(
			'focus_keyword'    => array( 'type' => 'array', 'maxItems' => 5, 'items' => array( 'type' => 'string', 'maxLength' => 100 ), 'description' => 'Rank Math focus keywords. An empty list removes them.' ),
			'robots'           => array( 'type' => 'array', 'maxItems' => 6, 'items' => array( 'type' => 'string', 'enum' => self::ROBOTS ), 'description' => 'Robots directives. index and noindex exclude each other. An empty list restores the default.' ),
			'advanced_robots'  => array(
				'type'                 => 'object',
				'properties'           => array(
					'max-snippet'       => array( 'type' => 'integer', 'minimum' => -1, 'maximum' => 10000 ),
					'max-video-preview' => array( 'type' => 'integer', 'minimum' => -1, 'maximum' => 10000 ),
					'max-image-preview' => array( 'type' => 'string', 'enum' => array( 'none', 'standard', 'large' ) ),
				),
				'additionalProperties' => false,
				'description'          => 'Rank Math only. Replaces the whole set; an empty object restores the default.',
			),
			'breadcrumb_title' => $text( 200, 'Rank Math only. Empty string restores the default.' ),
			'pillar_content'   => array( 'type' => 'boolean', 'description' => 'Rank Math only. false removes the flag.' ),
			'primary_term'     => array(
				'type'                 => 'object',
				'properties'           => array( 'taxonomy' => array( 'type' => 'string', 'maxLength' => 32 ), 'term_id' => array( 'type' => 'integer', 'minimum' => 0 ) ),
				'required'             => array( 'taxonomy', 'term_id' ),
				'additionalProperties' => false,
				'description'          => 'Rank Math primary term. The term must be assigned to the item. term_id 0 removes it.',
			),
			'open_graph'       => array( 'type' => 'object', 'properties' => $social, 'additionalProperties' => false ),
			'twitter'          => array(
				'type'                 => 'object',
				'properties'           => $social + array(
					'use_facebook' => array( 'type' => 'boolean', 'description' => 'true inherits the Facebook values.' ),
					'card_type'    => array( 'type' => 'string', 'enum' => array( '', 'summary_large_image', 'summary' ) ),
				),
				'additionalProperties' => false,
			),
			'schema'           => array(
				'type'                 => 'object',
				'properties'           => array(
					'type'        => array( 'type' => 'string', 'enum' => array_merge( self::SCHEMA_TYPES, array( 'none' ) ) ),
					'headline'    => $text( 200, 'Article types.' ),
					'name'        => $text( 200, 'WebPage, Service and Product.' ),
					'description' => $text( 1000, 'All types but FAQPage.' ),
					'serviceType' => $text( 100, 'Service only.' ),
					'questions'   => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 20,
						'items'       => array(
							'type'                 => 'object',
							'properties'           => array( 'question' => $text( 250, 'Plain text.' ), 'answer' => $text( 1500, 'Plain text.' ) ),
							'required'             => array( 'question', 'answer' ),
							'additionalProperties' => false,
						),
						'description' => 'FAQPage only, required.',
					),
					'sku'          => $text( 100, 'Product only. All Product fields are required.' ),
					'brand'        => $text( 200, 'Product only.' ),
					'price'        => $text( 15, 'Product only. A non-negative decimal with up to two fraction digits, for example "19.90".' ),
					'currency'     => $text( 3, 'Product only. An ISO 4217 code in uppercase.' ),
					'availability' => array( 'type' => 'string', 'enum' => self::AVAILABILITY, 'description' => 'Product only.' ),
					'image_id'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Product only. An image attachment ID.' ),
				),
				'required'             => array( 'type' ),
				'additionalProperties' => false,
				'description'          => 'One schema entry owned by this plugin. "none" removes it. Editor-made schemas are kept.',
			),
		);
	}

	/* ---- Stored keys. ---- */

	/** The meta keys the new fields can write, for this plugin and this item. */
	public static function keys( $plugin, $post ) {
		if ( 'yoast' === $plugin ) {
			return array( self::YOAST_NOINDEX, self::YOAST_FOLLOW, self::YOAST_ADV );
		}
		$keys = array( 'rank_math_focus_keyword', 'rank_math_robots', 'rank_math_advanced_robots', 'rank_math_breadcrumb_title', 'rank_math_pillar_content' );
		foreach ( (array) get_object_taxonomies( (string) $post->post_type ) as $taxonomy ) {
			$keys[] = 'rank_math_primary_' . $taxonomy;
		}
		foreach ( array( 'facebook', 'twitter' ) as $network ) {
			foreach ( array( 'title', 'description', 'image', 'image_id' ) as $part ) {
				$keys[] = "rank_math_{$network}_{$part}";
			}
		}
		$keys[] = 'rank_math_twitter_use_facebook';
		$keys[] = 'rank_math_twitter_card_type';
		foreach ( self::SCHEMA_TYPES as $type ) {
			$keys[] = self::SCHEMA_PREFIX . $type;
		}
		return $keys;
	}

	/**
	 * Present values of the new keys (null for absent ones named in $with_absent, true for all). A schema entry that this
	 * plugin does not own is left out, so no write or restore of ours can touch it.
	 */
	public static function snapshot( $post, $plugin, $with_absent = array() ) {
		$values = array();
		foreach ( self::keys( $plugin, $post ) as $key ) {
			if ( metadata_exists( 'post', $post->ID, $key ) ) {
				$value = get_post_meta( $post->ID, $key, true );
				if ( 0 === strpos( $key, self::SCHEMA_PREFIX ) && ! self::owned( $value ) ) {
					continue;
				}
				$values[ $key ] = $value;
			} elseif ( true === $with_absent || in_array( $key, (array) $with_absent, true ) ) {
				$values[ $key ] = null;
			}
		}
		return $values;
	}

	/** WP_Error when a mutable key has more than one row: which one counts is not defined. */
	public static function check_rows( $post, $plugin ) {
		$keys = array_merge( array_values( WPCMCP_SEO_Abilities::META_KEYS[ $plugin ] ), self::keys( $plugin, $post ) );
		foreach ( $keys as $key ) {
			$rows = get_post_meta( $post->ID, $key, false );
			if ( is_array( $rows ) && count( $rows ) > 1 && array_keys( $rows ) === range( 0, count( $rows ) - 1 ) ) {
				// The Rank Math editor stores two schemas of one type as two rows, and this plugin leaves those alone.
				if ( 0 === strpos( $key, self::SCHEMA_PREFIX ) && ! array_filter( $rows, array( __CLASS__, 'owned' ) ) ) {
					continue;
				}
				return new WP_Error( 'wpcmcp_seo_ambiguous_meta', __( 'This content has duplicate SEO meta rows. Repair them in WordPress before writing.', 'wp-control-mcp' ), array( 'status' => 409 ) );
			}
		}
		return true;
	}

	private static function owned( $value ) {
		return is_array( $value ) && isset( $value['metadata']['wpcmcp'] ) && '1' === (string) $value['metadata']['wpcmcp'];
	}

	/* ---- Permissions. ---- */

	public static function allowed_field( $plugin, $field ) {
		if ( 'yoast' === $plugin ) {
			return true === WPCMCP_SEO_Abilities::check_field_capability( $plugin, 'canonical' );
		}
		return current_user_can( 'rank_math_onpage_' . self::GROUPS[ $field ] );
	}

	private static function require_field( $plugin, $field ) {
		if ( 'yoast' === $plugin ) {
			if ( 'robots' !== $field ) {
				return self::error( 'wpcmcp_seo_field_unsupported', sprintf( __( 'Yoast SEO does not support %s through this tool.', 'wp-control-mcp' ), $field ), 400 );
			}
		} elseif ( 'schema' === $field && ! self::module_active( 'rich-snippet' ) ) {
			return self::error( 'wpcmcp_seo_module_inactive', __( 'The Rank Math Schema module (rich-snippet) is not active.', 'wp-control-mcp' ), 409 );
		}
		if ( ! self::allowed_field( $plugin, $field ) ) {
			return self::error( 'wpcmcp_seo_field_forbidden', sprintf( __( 'The MCP service user lacks the capability to change %s.', 'wp-control-mcp' ), $field ), 403 );
		}
		return true;
	}

	/** The capability check for one stored key, for a manual restore. */
	public static function check_key( $plugin, $key ) {
		$field = self::field_of( $plugin, $key );
		if ( null === $field ) {
			return WPCMCP_SEO_Abilities::check_field_capability( $plugin, $key );
		}
		return self::require_field( $plugin, $field );
	}

	private static function field_of( $plugin, $key ) {
		if ( in_array( $key, self::LEGACY, true ) ) {
			return null;
		}
		if ( 'yoast' === $plugin ) {
			return 'robots';
		}
		if ( 0 === strpos( $key, self::SCHEMA_PREFIX ) ) {
			return 'schema';
		}
		if ( 0 === strpos( $key, 'rank_math_primary_' ) ) {
			return 'primary_term';
		}
		if ( 0 === strpos( $key, 'rank_math_facebook_' ) ) {
			return 'open_graph';
		}
		if ( 0 === strpos( $key, 'rank_math_twitter_' ) ) {
			return 'twitter';
		}
		return substr( $key, strlen( 'rank_math_' ) );
	}

	/**
	 * True when Rank Math waits for its setup: the site was never connected to a Rank Math account and that step was not
	 * skipped. Rank Math then keeps its settings but creates no module manager and runs no feature, on any request.
	 */
	public static function setup_pending() {
		try {
			$rank_math = function_exists( 'rank_math' ) ? rank_math() : null;
			return is_object( $rank_math ) && isset( $rank_math->registration->invalid ) && true === $rank_math->registration->invalid;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/* The native manager. While the setup is pending it is created for this request only; the setup itself is not touched. */
	private static function module_manager() {
		$rank_math = rank_math();
		if ( ! is_object( $rank_math ) ) {
			return null;
		}
		if ( ! isset( $rank_math->manager ) && self::setup_pending() && class_exists( '\\RankMath\\Module\\Manager' ) ) {
			$manager = new \RankMath\Module\Manager();
			$manager->setup_modules(); // Its own hook, after_setup_theme, has already run.
			$rank_math->manager = $manager; // Native helpers read it from here.
		}
		return isset( $rank_math->manager ) && is_object( $rank_math->manager ) ? $rank_math->manager : null;
	}

	/** Whether the installed Rank Math registers this module and does not disable it. */
	public static function module_available( $slug ) {
		if ( ! is_string( $slug ) || '' === $slug || ! function_exists( 'rank_math' ) ) {
			return false;
		}

		try {
			$manager = self::module_manager();
		} catch ( Throwable $error ) {
			return false;
		}
		if ( null === $manager ) {
			return false;
		}

		$modules = isset( $manager->modules ) && is_array( $manager->modules ) ? $manager->modules : array();
		if ( ! isset( $modules[ $slug ] ) && is_callable( array( $manager, 'setup_modules' ) ) ) {
			try {
				$manager->setup_modules();
			} catch ( Throwable $error ) {
				return false;
			}
			$modules = isset( $manager->modules ) && is_array( $manager->modules ) ? $manager->modules : array();
		}

		if ( ! isset( $modules[ $slug ] ) ) {
			return false;
		}

		$module = $modules[ $slug ];
		if ( is_object( $module ) && is_callable( array( $module, 'is_disabled' ) ) ) {
			try {
				if ( call_user_func( array( $module, 'is_disabled' ) ) ) {
					return false;
				}
			} catch ( Throwable $error ) {
				return false;
			}
		}

		return true;
	}

	public static function module_active( $slug ) {
		return in_array( $slug, (array) get_option( 'rank_math_modules', array() ), true );
	}

	/* ---- Planning a patch. ---- */

	public static function supplied( $input ) {
		return array_values( array_intersect( self::FIELDS, array_keys( (array) $input ) ) );
	}

	/**
	 * Validate every supplied new field before anything is written.
	 *
	 * @return array|WP_Error array( 'writes' => key => value|null, 'fields' => key => field name ) with changes only.
	 */
	public static function plan( $post, $plugin, $input ) {
		$writes = array();
		$fields = array();
		foreach ( self::supplied( $input ) as $field ) {
			$allowed = self::require_field( $plugin, $field );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			$planned = self::plan_field( $post, $plugin, $field, $input[ $field ] );
			if ( is_wp_error( $planned ) ) {
				return $planned;
			}
			foreach ( $planned as $key => $value ) {
				$current = metadata_exists( 'post', $post->ID, $key ) ? get_post_meta( $post->ID, $key, true ) : null;
				if ( $current !== $value ) {
					$writes[ $key ] = $value;
					$fields[ $key ] = $field;
				}
			}
		}
		return array( 'writes' => $writes, 'fields' => $fields );
	}

	private static function invalid( $field ) {
		return self::error( 'wpcmcp_seo_invalid_value', sprintf( __( 'The %s value is not valid.', 'wp-control-mcp' ), $field ), 400 );
	}

	/* Plain text, or null when it is not a usable string. */
	private static function text( $value, $max ) {
		if ( ! is_string( $value ) || strlen( $value ) > $max * 4 || ( function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value ) ) > $max ) {
			return null;
		}
		if ( '' === trim( $value ) ) {
			return '';
		}
		$clean = trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( html_entity_decode( wp_check_invalid_utf8( $value ), ENT_QUOTES, 'UTF-8' ) ) ) );
		return '' === $clean ? null : $clean;
	}

	/* key => value to store, null to delete. */
	private static function plan_field( $post, $plugin, $field, $value ) {
		switch ( $field ) {
			case 'robots':
				if ( ! is_array( $value ) || array_diff( $value, self::ROBOTS ) || count( array_unique( $value ) ) !== count( $value ) || ( in_array( 'index', $value, true ) && in_array( 'noindex', $value, true ) ) ) {
					return self::invalid( $field );
				}
				// Stored in the order of the enum, so that a set always reads the same.
				$value = array_values( array_intersect( self::ROBOTS, $value ) );
				if ( 'yoast' === $plugin ) {
					$adv = array_values( array_intersect( $value, array( 'noarchive', 'nosnippet', 'noimageindex' ) ) );
					return array(
						self::YOAST_NOINDEX => in_array( 'noindex', $value, true ) ? '1' : ( in_array( 'index', $value, true ) ? '2' : null ),
						self::YOAST_FOLLOW  => in_array( 'nofollow', $value, true ) ? '1' : null,
						self::YOAST_ADV     => $adv ? implode( ',', $adv ) : null,
					);
				}
				return array( 'rank_math_robots' => $value ? $value : null );

			case 'advanced_robots':
				if ( ! is_array( $value ) || array_diff( array_keys( $value ), array( 'max-snippet', 'max-video-preview', 'max-image-preview' ) ) ) {
					return self::invalid( $field );
				}
				$stored = array();
				foreach ( $value as $name => $setting ) {
					$ok = 'max-image-preview' === $name ? in_array( $setting, array( 'none', 'standard', 'large' ), true ) : is_int( $setting ) && $setting >= -1 && $setting <= 10000;
					if ( ! $ok ) {
						return self::invalid( $field );
					}
					$stored[ $name ] = (string) $setting;
				}
				return array( 'rank_math_advanced_robots' => $stored ? $stored : null );

			case 'focus_keyword':
				if ( ! is_array( $value ) || count( $value ) > 5 ) {
					return self::invalid( $field );
				}
				$words = array();
				foreach ( $value as $word ) {
					$word = self::text( $word, 100 );
					if ( null === $word || '' === $word || false !== strpos( $word, ',' ) ) {
						return self::invalid( $field );
					}
					$words[] = $word;
				}
				return array( 'rank_math_focus_keyword' => $words ? implode( ',', $words ) : null );

			case 'breadcrumb_title':
				$text = self::text( $value, 200 );
				return null === $text ? self::invalid( $field ) : array( 'rank_math_breadcrumb_title' => '' === $text ? null : $text );

			case 'pillar_content':
				return is_bool( $value ) ? array( 'rank_math_pillar_content' => $value ? 'on' : null ) : self::invalid( $field );

			case 'primary_term':
				return self::plan_primary_term( $post, $value );

			case 'open_graph':
			case 'twitter':
				return self::plan_social( 'open_graph' === $field ? 'facebook' : 'twitter', $field, $value );

			case 'schema':
				return self::plan_schema( $post, $value );
		}
		return self::invalid( $field );
	}

	private static function plan_primary_term( $post, $value ) {
		if ( ! is_array( $value ) || ! isset( $value['taxonomy'], $value['term_id'] ) || ! is_string( $value['taxonomy'] ) || ! is_int( $value['term_id'] ) || $value['term_id'] < 0 ) {
			return self::invalid( 'primary_term' );
		}
		$taxonomy = $value['taxonomy'];
		$options  = get_option( 'rank-math-options-titles', array() );
		$primary  = is_array( $options ) && isset( $options[ 'pt_' . $post->post_type . '_primary_taxonomy' ] ) ? (string) $options[ 'pt_' . $post->post_type . '_primary_taxonomy' ] : '';
		if ( ! in_array( $taxonomy, (array) get_object_taxonomies( (string) $post->post_type ), true ) || $taxonomy !== $primary ) {
			return self::error( 'wpcmcp_seo_invalid_term', __( 'This is not the primary taxonomy Rank Math uses for this post type.', 'wp-control-mcp' ), 400 );
		}
		if ( $value['term_id'] ) {
			$terms    = wp_get_object_terms( $post->ID, $taxonomy );
			$assigned = false;
			foreach ( is_wp_error( $terms ) ? array() : (array) $terms as $term ) {
				$assigned = $assigned || (int) $term->term_id === $value['term_id'];
			}
			if ( ! $assigned ) {
				return self::error( 'wpcmcp_seo_invalid_term', __( 'The term is not assigned to this content.', 'wp-control-mcp' ), 400 );
			}
		}
		return array( 'rank_math_primary_' . $taxonomy => $value['term_id'] ? (string) $value['term_id'] : null );
	}

	private static function plan_social( $network, $field, $value ) {
		$allowed = array( 'title', 'description', 'image_id' );
		if ( 'twitter' === $network ) {
			$allowed = array_merge( $allowed, array( 'use_facebook', 'card_type' ) );
		}
		if ( ! is_array( $value ) || array_diff( array_keys( $value ), $allowed ) ) {
			return self::invalid( $field );
		}
		$writes = array();
		foreach ( $value as $name => $setting ) {
			if ( 'title' === $name || 'description' === $name ) {
				$text = self::text( $setting, 'title' === $name ? 500 : 1000 );
				if ( null === $text ) {
					return self::invalid( $field );
				}
				$writes[ "rank_math_{$network}_{$name}" ] = '' === $text ? null : $text;
			} elseif ( 'use_facebook' === $name ) {
				if ( ! is_bool( $setting ) ) {
					return self::invalid( $field );
				}
				// Rank Math inherits when the row is absent.
				$writes['rank_math_twitter_use_facebook'] = $setting ? null : 'off';
			} elseif ( 'card_type' === $name ) {
				if ( ! in_array( $setting, array( '', 'summary_large_image', 'summary' ), true ) ) {
					return self::invalid( $field );
				}
				$writes['rank_math_twitter_card_type'] = '' === $setting ? null : ( 'summary' === $setting ? 'summary_card' : $setting );
			} else {
				if ( ! is_int( $setting ) || $setting < 0 ) {
					return self::invalid( $field );
				}
				$url = $setting ? self::image_url( $setting, $field ) : null;
				if ( is_wp_error( $url ) ) {
					return $url;
				}
				$writes[ "rank_math_{$network}_image_id" ] = $setting ? (string) $setting : null;
				$writes[ "rank_math_{$network}_image" ]    = $url;
			}
		}
		return $writes;
	}

	/* The URL of an image attachment this user may read, or WP_Error. */
	private static function image_url( $id, $field ) {
		$attachment = get_post( $id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || 0 !== strpos( (string) $attachment->post_mime_type, 'image/' ) || ! current_user_can( 'read_post', $id ) ) {
			return self::error( 'wpcmcp_seo_invalid_image', __( 'The image_id is not an image you may use.', 'wp-control-mcp' ), 400 );
		}
		$url = (string) wp_get_attachment_url( $id );
		return '' === $url ? self::invalid( $field ) : $url;
	}

	/* Non-empty plain text, or null. */
	private static function required_text( $value, $max ) {
		$text = self::text( $value, $max );
		return '' === $text ? null : $text;
	}

	/* The native FAQPage properties, or null. */
	private static function faq_properties( $value ) {
		$pairs = isset( $value['questions'] ) ? $value['questions'] : null;
		if ( ! is_array( $pairs ) || ! $pairs || count( $pairs ) > 20 ) {
			return null;
		}
		$entities = array();
		foreach ( $pairs as $pair ) {
			if ( ! is_array( $pair ) || array_diff( array_keys( $pair ), array( 'question', 'answer' ) ) || ! isset( $pair['question'], $pair['answer'] ) ) {
				return null;
			}
			$question = self::required_text( $pair['question'], 250 );
			$answer   = self::required_text( $pair['answer'], 1500 );
			if ( null === $question || null === $answer ) {
				return null;
			}
			$entities[] = array( '@type' => 'Question', 'name' => $question, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $answer ) );
		}
		return array( 'mainEntity' => $entities );
	}

	/* The native Product properties, null when a value is not valid, or WP_Error for the image. */
	private static function product_properties( $value ) {
		$text = array();
		foreach ( array( 'name', 'description', 'sku', 'brand' ) as $name ) {
			$text[ $name ] = isset( $value[ $name ] ) ? self::required_text( $value[ $name ], self::SCHEMA_FIELDS['Product'][ $name ] ) : null;
			if ( null === $text[ $name ] ) {
				return null;
			}
		}
		if ( ! isset( $value['price'], $value['currency'], $value['availability'], $value['image_id'] )
			|| ! is_string( $value['price'] ) || ! preg_match( '/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/', $value['price'] )
			|| ! is_string( $value['currency'] ) || ! in_array( $value['currency'], explode( ' ', self::CURRENCIES ), true )
			|| ! in_array( $value['availability'], self::AVAILABILITY, true )
			|| ! is_int( $value['image_id'] ) || $value['image_id'] < 1 ) {
			return null;
		}
		$url = self::image_url( $value['image_id'], 'schema' );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		return array(
			'name'        => $text['name'],
			'description' => $text['description'],
			'sku'         => $text['sku'],
			'brand'       => array( '@type' => 'Brand', 'name' => $text['brand'] ),
			// Rank Math's front end drops an image given as a plain string.
			'image'       => array( '@type' => 'ImageObject', 'url' => $url ),
			'offers'      => array( '@type' => 'Offer', 'price' => $value['price'], 'priceCurrency' => $value['currency'], 'availability' => self::SCHEMA_ORG . $value['availability'] ),
		);
	}

	/* True when Rank Math would already print this type from another source, which a new entry would double. */
	private static function printed_elsewhere( $post, $type ) {
		if ( 'FAQPage' === $type ) {
			return false !== strpos( (string) $post->post_content, '<!-- wp:rank-math/faq-block ' );
		}
		if ( 'Product' === $type ) {
			return metadata_exists( 'post', $post->ID, self::SCHEMA_PREFIX . 'WooCommerceProduct' ) || metadata_exists( 'post', $post->ID, self::SCHEMA_PREFIX . 'EDDProduct' );
		}
		return false;
	}

	private static function plan_schema( $post, $value ) {
		if ( ! is_array( $value ) || ! isset( $value['type'] ) || ! in_array( $value['type'], array_merge( self::SCHEMA_TYPES, array( 'none' ) ), true ) ) {
			return self::invalid( 'schema' );
		}
		$type  = $value['type'];
		$props = 'none' === $type ? array() : self::SCHEMA_FIELDS[ $type ];
		if ( array_diff( array_keys( $value ), array_merge( array( 'type' ), array_keys( $props ) ) ) ) {
			return self::invalid( 'schema' );
		}
		if ( self::printed_elsewhere( $post, $type ) ) {
			return self::error( 'wpcmcp_seo_schema_conflict', __( 'This content already gets a schema of this type from a block or a saved Rank Math entry.', 'wp-control-mcp' ), 409 );
		}
		$writes = array();
		foreach ( self::SCHEMA_TYPES as $candidate ) {
			$key = self::SCHEMA_PREFIX . $candidate;
			if ( metadata_exists( 'post', $post->ID, $key ) ) {
				if ( self::owned( get_post_meta( $post->ID, $key, true ) ) ) {
					$writes[ $key ] = null;
				} elseif ( $candidate === $type ) {
					return self::error( 'wpcmcp_seo_schema_conflict', __( 'A schema of this type was made in the editor. It is left as it is.', 'wp-control-mcp' ), 409 );
				}
			}
		}
		if ( 'none' === $type ) {
			return $writes;
		}
		$entry = array(
			'@type'    => $type,
			'metadata' => array( 'title' => $type, 'type' => 'template', 'shortcode' => 's-wpcmcp' . (int) $post->ID, 'isPrimary' => '0', 'wpcmcp' => '1' ),
		);
		if ( 'FAQPage' === $type || 'Product' === $type ) {
			$built = 'FAQPage' === $type ? self::faq_properties( $value ) : self::product_properties( $value );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			if ( null === $built ) {
				return self::invalid( 'schema' );
			}
			$entry += $built;
			if ( 'Product' === $type ) {
				$entry['metadata']['image_id'] = (string) $value['image_id']; // Not printed; only for reading back.
			}
		} else {
			foreach ( $props as $name => $max ) {
				if ( ! array_key_exists( $name, $value ) ) {
					continue;
				}
				$text = self::text( $value[ $name ], $max );
				if ( null === $text ) {
					return self::invalid( 'schema' );
				}
				if ( '' !== $text ) {
					$entry[ $name ] = $text;
				}
			}
		}
		$writes[ self::SCHEMA_PREFIX . $type ] = $entry;
		return $writes;
	}

	/* ---- Reading. ---- */

	/** Field => configured override. A field that is not listed inherits the site default. Fields the user may not edit are left out. */
	public static function overrides( $plugin, $extra ) {
		$out = array();
		if ( 'yoast' === $plugin ) {
			$robots = array();
			if ( isset( $extra[ self::YOAST_NOINDEX ] ) ) {
				$robots[] = '2' === (string) $extra[ self::YOAST_NOINDEX ] ? 'index' : 'noindex';
			}
			if ( isset( $extra[ self::YOAST_FOLLOW ] ) && '1' === (string) $extra[ self::YOAST_FOLLOW ] ) {
				$robots[] = 'nofollow';
			}
			if ( isset( $extra[ self::YOAST_ADV ] ) && '' !== $extra[ self::YOAST_ADV ] ) {
				$robots = array_merge( $robots, explode( ',', (string) $extra[ self::YOAST_ADV ] ) );
			}
			$robots = array_values( array_intersect( self::ROBOTS, $robots ) );
			return $robots && self::allowed_field( $plugin, 'robots' ) ? array( 'robots' => $robots ) : array();
		}
		foreach ( $extra as $key => $value ) {
			if ( null === $value ) {
				continue;
			}
			$field = self::field_of( $plugin, $key );
			if ( ! self::allowed_field( $plugin, $field ) ) {
				continue;
			}
			switch ( $field ) {
				case 'focus_keyword':
					$out[ $field ] = explode( ',', (string) $value );
					break;
				case 'robots':
					$out[ $field ] = array_values( (array) $value );
					break;
				case 'advanced_robots':
					$out[ $field ] = (array) $value;
					break;
				case 'breadcrumb_title':
					$out[ $field ] = (string) $value;
					break;
				case 'pillar_content':
					$out[ $field ] = 'on' === $value;
					break;
				case 'primary_term':
					$out[ $field ] = array( 'taxonomy' => substr( $key, strlen( 'rank_math_primary_' ) ), 'term_id' => (int) $value );
					break;
				case 'open_graph':
				case 'twitter':
					$name = preg_replace( '/\Arank_math_(?:facebook|twitter)_/', '', $key );
					if ( 'use_facebook' === $name ) {
						$value = 'off' !== $value;
					} elseif ( 'image_id' === $name ) {
						$value = (int) $value;
					} elseif ( 'card_type' === $name && 'summary_card' === $value ) {
						$value = 'summary';
					}
					$out[ $field ][ $name ] = $value;
					break;
				case 'schema':
					$out[ $field ] = self::schema_view( substr( $key, strlen( self::SCHEMA_PREFIX ) ), (array) $value );
					break;
			}
		}
		return $out;
	}

	/* A stored entry in the shape of the input. It may have been edited since, so nothing is assumed about nesting. */
	private static function schema_view( $type, $entry ) {
		$view = array( 'type' => $type );
		$add  = static function ( $name, $value ) use ( &$view ) {
			if ( is_scalar( $value ) ) {
				$view[ $name ] = (string) $value;
			}
		};
		$get = static function ( $data, $name ) { return is_array( $data ) && isset( $data[ $name ] ) ? $data[ $name ] : null; };
		foreach ( array( 'headline', 'name', 'description', 'serviceType', 'sku' ) as $name ) {
			$add( $name, $get( $entry, $name ) );
		}
		if ( 'FAQPage' === $type ) {
			$view['questions'] = array();
			foreach ( (array) $get( $entry, 'mainEntity' ) as $entity ) {
				$question = $get( $entity, 'name' );
				$answer   = $get( $get( $entity, 'acceptedAnswer' ), 'text' );
				if ( is_scalar( $question ) && is_scalar( $answer ) ) {
					$view['questions'][] = array( 'question' => (string) $question, 'answer' => (string) $answer );
				}
			}
		} elseif ( 'Product' === $type ) {
			$offer = $get( $entry, 'offers' );
			$add( 'brand', $get( $get( $entry, 'brand' ), 'name' ) );
			$add( 'price', $get( $offer, 'price' ) );
			$add( 'currency', $get( $offer, 'priceCurrency' ) );
			$availability = $get( $offer, 'availability' );
			$add( 'availability', is_string( $availability ) ? str_replace( self::SCHEMA_ORG, '', $availability ) : null );
			$image_id = $get( $get( $entry, 'metadata' ), 'image_id' );
			if ( is_scalar( $image_id ) ) {
				$view['image_id'] = (int) $image_id;
			}
		}
		return $view;
	}

	/* ---- State, writing and restoring. ---- */

	/** Title, description and canonical (null when absent), plus 'extra' only when a new override exists. */
	public static function state( $post, $plugin ) {
		$state = array( 'seo_plugin' => $plugin );
		foreach ( WPCMCP_SEO_Abilities::META_KEYS[ $plugin ] as $field => $key ) {
			$state[ $field ] = metadata_exists( 'post', $post->ID, $key ) ? (string) get_post_meta( $post->ID, $key, true ) : null;
		}
		$extra = self::snapshot( $post, $plugin );
		if ( $extra ) {
			$state['extra'] = $extra;
		}
		return $state;
	}

	private static function write_one( $post_id, $key, $value ) {
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}
		update_post_meta( $post_id, $key, wp_slash( $value ) );
	}

	private static function equal( $a, $b ) {
		return WPCMCP_Guard::state_hash( array( $a ) ) === WPCMCP_Guard::state_hash( array( $b ) );
	}

	/* A missing row and an empty one both mean "no override" for the three text fields. */
	private static function same_text( $a, $b ) {
		return (string) $a === (string) $b;
	}

	/**
	 * The one guarded write of both tool families.
	 *
	 * $spec: ability, resource_type, post_id, plugin, input, load (returns the post or WP_Error),
	 * legacy (field => value, '' deletes), extra (key => value|null).
	 */
	public static function write( $spec ) {
		$post_id = (int) $spec['post_id'];
		$plugin  = $spec['plugin'];
		$legacy  = $spec['legacy'];
		$extra   = $spec['extra'];
		$load    = $spec['load'];
		$input   = $spec['input'];
		$written = null;
		$read    = static function () use ( $load, $plugin, $extra ) {
			$post = call_user_func( $load );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$rows = self::check_rows( $post, $plugin );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$state = self::state( $post, $plugin );
			// The keys this write touches are listed even when absent, so that a restore can delete them again.
			$touched = self::snapshot( $post, $plugin, array_keys( $extra ) );
			if ( $touched ) {
				$state['extra'] = $touched;
			}
			return $state;
		};
		$public = static function () use ( $load, $plugin ) {
			$post = call_user_func( $load );
			return is_wp_error( $post ) ? $post : self::state( $post, $plugin );
		};

		$dry = ! empty( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( 'false', 'FALSE', '0' ), true );
		if ( ! $dry && isset( $input['confirm'], $input['expected_state_hash'] ) && true === $input['confirm'] && '' !== $input['expected_state_hash'] ) {
			$current = $public();
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			$hash = WPCMCP_Guard::state_hash( $current );
			if ( $hash !== $input['expected_state_hash'] ) {
				return new WP_Error( 'wpcmcp_edit_conflict', __( 'The resource changed after it was read. Read it again before writing.', 'wp-control-mcp' ), array( 'status' => 409, 'current_state_hash' => $hash ) );
			}
			$internal = $read();
			if ( is_wp_error( $internal ) ) {
				return $internal;
			}
			$input['expected_state_hash'] = WPCMCP_Guard::state_hash( $internal );
		}

		$locked = $dry ? true : WPCMCP_Page_Support::lock_conflict( $post_id );
		if ( is_wp_error( $locked ) ) {
			return $locked;
		}
		$lock = self::lock( 'post:' . $post_id, $dry );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$result = WPCMCP_Guard::run_write(
				array(
					'ability'       => $spec['ability'],
					'operation'     => 'update',
					'resource_type' => $spec['resource_type'],
					'resource_id'   => (string) $post_id,
					'input'         => $input,
					'read'          => $read,
					'apply'         => static function ( $before ) use ( $post_id, $plugin, $legacy, $extra, $read, &$written ) {
						$locked = WPCMCP_Page_Support::lock_conflict( $post_id );
						if ( is_wp_error( $locked ) ) {
							return $locked;
						}
						foreach ( $legacy as $field => $value ) {
							if ( (string) $before[ $field ] !== $value ) {
								self::write_one( $post_id, WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], '' === $value ? null : $value );
							}
						}
						foreach ( $extra as $key => $value ) {
							self::write_one( $post_id, $key, $value );
						}
						$written = $read();
						return true;
					},
					'verify'        => static function ( $after ) use ( $legacy, $extra ) {
						foreach ( $legacy as $field => $value ) {
							if ( (string) $after[ $field ] !== $value ) {
								return new WP_Error( 'wpcmcp_seo_verification_failed', __( 'The SEO metadata was not stored as requested.', 'wp-control-mcp' ), array( 'status' => 500 ) );
							}
						}
						foreach ( $extra as $key => $value ) {
							$now = isset( $after['extra'][ $key ] ) ? $after['extra'][ $key ] : null;
							if ( ! self::equal( $now, $value ) ) {
								return new WP_Error( 'wpcmcp_seo_verification_failed', __( 'The SEO metadata was not stored as requested.', 'wp-control-mcp' ), array( 'status' => 500 ) );
							}
						}
						return true;
					},
					// Only what this write attempted, and never over a value that changed again after our own write.
					'restore'       => static function ( $before ) use ( $post_id, $plugin, $legacy, $extra, $read, &$written ) {
						$now = is_array( $written ) ? $read() : null;
						foreach ( array_keys( $legacy ) as $field ) {
							if ( is_array( $now ) && $now[ $field ] !== $written[ $field ] ) {
								continue;
							}
							self::write_one( $post_id, WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], $before[ $field ] );
						}
						foreach ( array_keys( $extra ) as $key ) {
							if ( is_array( $now ) && ! self::equal( isset( $now['extra'][ $key ] ) ? $now['extra'][ $key ] : null, isset( $written['extra'][ $key ] ) ? $written['extra'][ $key ] : null ) ) {
								continue;
							}
							self::write_one( $post_id, $key, isset( $before['extra'][ $key ] ) ? $before['extra'][ $key ] : null );
						}
						return true;
					},
					'same'          => static function ( $now, $before ) { return self::same( $now, $before ); },
				)
			);
		} finally {
			self::unlock( $lock );
		}
		if ( ! is_wp_error( $result ) ) {
			$current = $public();
			if ( ! is_wp_error( $current ) ) {
				$result['state_hash'] = WPCMCP_Guard::state_hash( $current );
			}
		}
		return $result;
	}

	/** Equality of two states. An absent row and an empty string are the same for the three text fields. */
	public static function same( $now, $before ) {
		foreach ( self::LEGACY as $field ) {
			if ( ! self::same_text( $now[ $field ], $before[ $field ] ) ) {
				return false;
			}
		}
		$a = isset( $now['extra'] ) ? $now['extra'] : array();
		$b = isset( $before['extra'] ) ? $before['extra'] : array();
		foreach ( $a + $b as $key => $unused ) {
			if ( ! self::equal( isset( $a[ $key ] ) ? $a[ $key ] : null, isset( $b[ $key ] ) ? $b[ $key ] : null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A restorer for checkpoint-restore. $load( post_id ) returns the post or WP_Error.
	 * A checkpoint without 'extra' (made before these fields existed) leaves them as they are.
	 */
	public static function restorer( $load ) {
		$read = static function ( $id ) use ( $load ) {
			$post = call_user_func( $load, (int) $id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$plugin = WPCMCP_SEO_Abilities::detect_plugin();
			if ( is_wp_error( $plugin ) ) {
				return $plugin;
			}
			$rows = self::check_rows( $post, $plugin );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$state          = self::state( $post, $plugin );
			$state['extra'] = self::snapshot( $post, $plugin, true );
			return $state;
		};
		$restore = static function ( $id, $target ) use ( $read ) {
			$now = $read( $id );
			if ( is_wp_error( $now ) ) {
				return $now;
			}
			$plugin = $now['seo_plugin'];
			if ( ! isset( $target['seo_plugin'] ) || $target['seo_plugin'] !== $plugin ) {
				return self::error( 'wpcmcp_seo_provider_mismatch', __( 'This checkpoint was made with another SEO plugin.', 'wp-control-mcp' ), 409 );
			}
			$locked = WPCMCP_Page_Support::lock_conflict( (int) $id );
			if ( is_wp_error( $locked ) ) {
				return $locked;
			}
			$writes = array();
			foreach ( self::LEGACY as $field ) {
				if ( array_key_exists( $field, $target ) && $target[ $field ] !== $now[ $field ] ) {
					$writes[ $field ] = array( WPCMCP_SEO_Abilities::META_KEYS[ $plugin ][ $field ], $target[ $field ] );
				}
			}
			$keys = self::keys( $plugin, get_post( (int) $id ) );
			foreach ( isset( $target['extra'] ) && is_array( $target['extra'] ) ? $target['extra'] : array() as $key => $value ) {
				$current = isset( $now['extra'][ $key ] ) ? $now['extra'][ $key ] : null;
				// A key that is not listed for this item, or holds a schema we do not own, is never written.
				if ( in_array( $key, $keys, true ) && array_key_exists( $key, $now['extra'] ) && ! self::equal( $current, $value ) ) {
					$writes[ $key ] = array( $key, $value );
				}
			}
			foreach ( array_keys( $writes ) as $name ) {
				$allowed = self::check_key( $plugin, $name );
				if ( is_wp_error( $allowed ) ) {
					return $allowed;
				}
			}
			foreach ( $writes as $write ) {
				self::write_one( (int) $id, $write[0], $write[1] );
			}
			return true;
		};
		return array(
			'read'    => $read,
			'restore' => $restore,
			'verify'  => static function ( $after, $target ) {
				foreach ( self::LEGACY as $field ) {
					if ( array_key_exists( $field, $target ) && ! self::same_text( $after[ $field ], $target[ $field ] ) ) {
						return false;
					}
				}
				foreach ( isset( $target['extra'] ) ? $target['extra'] : array() as $key => $value ) {
					if ( ! self::equal( isset( $after['extra'][ $key ] ) ? $after['extra'][ $key ] : null, $value ) ) {
						return false;
					}
				}
				return true;
			},
			'same'    => static function ( $now, $before ) { return self::same( $now, $before ); },
			'public'  => static function ( $state ) {
				$present = isset( $state['extra'] ) ? array_keys( array_filter( $state['extra'], static function ( $v ) { return null !== $v; } ) ) : array();
				return array(
					'seo_plugin'  => (string) $state['seo_plugin'],
					'title'       => (string) $state['title'],
					'description' => (string) $state['description'],
					'canonical'   => (string) $state['canonical'],
					'overrides'   => $present,
				);
			},
		);
	}

	/* ---- Per-resource lock. MCP writes only: wp-admin does not take it. ---- */

	public static function lock( $resource, $skip = false ) {
		if ( $skip || ! function_exists( 'add_option' ) ) {
			return '';
		}
		$name = 'wpcmcp_lock_' . md5( $resource );
		if ( add_option( $name, time(), '', false ) ) {
			return $name;
		}
		if ( (int) get_option( $name, 0 ) < time() - self::LOCK_TTL ) {
			delete_option( $name );
			if ( add_option( $name, time(), '', false ) ) {
				return $name;
			}
		}
		return self::error( 'wpcmcp_resource_busy', __( 'Another write to this resource is in progress. Try again shortly.', 'wp-control-mcp' ), 409 );
	}

	public static function unlock( $lock ) {
		if ( is_string( $lock ) && '' !== $lock ) {
			delete_option( $lock );
		}
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
