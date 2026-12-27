<?php
/**
 * GR1: what a write would change. A resolver takes the ability input and returns
 * array( 'posts' => int[], 'types' => string[], 'areas' => string[] ), or null when it cannot tell. 'site' => true marks a
 * write that changes rules for the whole site. Later modules add their own through the filter wpcmcp_guardrail_targets,
 * and resources of guarded writes and checkpoints through wpcmcp_guardrail_resource_targets ( targets, type, id ).
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Guardrail_Targets {
	const PREFIX = 'grenada-wp-control/';

	/** The targets of one call, or null: no entry, a broken resolver or a broken filter. */
	public static function resolve( $name, $input ) {
		$map = self::all();
		if ( ! is_array( $map ) || ! isset( $map[ $name ] ) || ! is_callable( $map[ $name ] ) ) {
			return null;
		}
		return call_user_func( $map[ $name ], $input );
	}

	/** The entries of this module and of every module that adds its own. */
	public static function all() {
		return apply_filters( 'wpcmcp_guardrail_targets', self::defaults() );
	}

	/** Layer 2: the resource of a guarded write. A type that is not listed was already resolved by layer 1. */
	public static function resource( $type, $id ) {
		return apply_filters( 'wpcmcp_guardrail_resource_targets', self::default_resource( $type, $id ), $type, $id );
	}

	private static function default_resource( $type, $id ) {
		switch ( $type ) {
			case 'content_seo':
			case 'page_seo':
				return self::seo_post( $id );
			case 'rank_math_settings':
				return in_array( $id, array( 'sitemap', 'titles', 'general' ), true ) ? self::site_wide() : null;
			case 'rank_math_module':
				return self::module_targets( $id );
			case 'rank_math_redirection':
				return self::rank_math_redirect( $id );
			case 'rank_math_redirect_path':
				return self::endpoints( array( $id ) );
			case 'content':
			case 'page':
			case 'media':
			case 'elementor':
			case 'elementor_document':
			case 'wpml-translation':
			case 'contact-form-7-form':
				return self::posts( array( $id ) );
			case 'content-create':
				$post_type = (string) strstr( $id, ':', true );
				return '' === $post_type ? null : self::types( $post_type );
			case 'page-duplicate':
				return self::type_of( absint( $id ) );
			case 'contact-form-7-new':
				return self::types( 'wpcf7_contact_form' );
			case 'menu':
				return self::areas( 'menus' );
			case 'redirect':
				return self::areas( 'redirects' );
			case 'kit':
				return self::areas( 'kit' );
			case 'term':
				return 'nav_menu' === $id ? self::areas( 'menus' ) : array();
		}
		return array();
	}

	/**
	 * Resolve revisions to their parent and add the types and areas of each post. Null when the targets are malformed.
	 */
	public static function expand( $targets ) {
		if ( ! is_array( $targets ) ) {
			return null;
		}
		foreach ( array( 'posts', 'types', 'areas' ) as $key ) {
			if ( ! isset( $targets[ $key ] ) ) {
				$targets[ $key ] = array();
			} elseif ( ! is_array( $targets[ $key ] ) ) {
				return null;
			}
		}
		$site  = ! empty( $targets['site'] );
		$posts = array();
		$types = array();
		$areas = array();
		foreach ( $targets['areas'] as $area ) {
			if ( ! is_string( $area ) ) {
				return null;
			}
			$areas[] = $area;
		}
		foreach ( $targets['types'] as $type ) {
			if ( ! is_string( $type ) || '' === $type ) {
				return null;
			}
			$types[] = $type;
			// A create names only the type. An existing kit is a post, and is told apart from a template below.
			if ( 'elementor_library' === $type ) {
				$areas[] = 'templates';
			}
		}

		$queue = array();
		foreach ( $targets['posts'] as $id ) {
			if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
				return null;
			}
			$queue[] = (int) $id;
		}
		$kit = absint( get_option( 'elementor_active_kit', 0 ) );
		while ( $queue ) {
			$id = array_shift( $queue );
			if ( isset( $posts[ $id ] ) ) {
				continue;
			}
			$posts[ $id ] = $id;
			if ( $id === $kit ) {
				$areas[] = 'kit';
			}
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$parent = (int) $post->post_parent;
			// An autosave is a revision too. A product variation changes what its product shows.
			if ( $parent && in_array( $post->post_type, array( 'revision', 'product_variation' ), true ) ) {
				$queue[] = $parent;
			}
			if ( 'revision' === $post->post_type ) {
				continue;
			}
			$types[] = (string) $post->post_type;
			if ( 'elementor_library' === $post->post_type && ( 'kit' === get_post_meta( $id, '_elementor_template_type', true ) || $id === $kit ) ) {
				$areas[] = 'kit';
			} elseif ( 'elementor_library' === $post->post_type ) {
				$areas[] = 'templates';
			}
		}
		foreach ( $types as $type ) {
			if ( in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) ) {
				$areas[] = 'templates';
			} elseif ( in_array( $type, array( 'nav_menu_item', 'wp_navigation' ), true ) ) {
				$areas[] = 'menus';
			}
		}
		$found = array( 'posts' => array_values( $posts ), 'types' => array_values( array_unique( $types ) ), 'areas' => array_values( array_unique( $areas ) ) );
		return $site ? $found + array( 'site' => true ) : $found;
	}

	/** One entry for every present write that is not on the blocked list. */
	private static function defaults() {
		$map    = array();
		$nothing = static function () { return array(); };
		$add    = static function ( $names, $resolver ) use ( &$map ) {
			foreach ( $names as $name ) {
				$map[ false === strpos( $name, '/' ) ? self::PREFIX . $name : $name ] = $resolver;
			}
		};
		$post   = static function ( $key ) {
			return static function ( $input ) use ( $key ) { return self::posts( array( self::value( $input, $key ) ) ); };
		};
		$areas  = static function ( $area ) {
			return static function () use ( $area ) { return self::areas( $area ); };
		};
		$types  = static function ( $type ) {
			return static function () use ( $type ) { return self::types( $type ); };
		};

		// Legacy tools.
		$add( array( 'wordpress-create-page' ), $types( 'page' ) );
		$add( array( 'wordpress-update-page', 'wordpress-publish-page', 'wordpress-trash-page', 'wordpress-restore-page', 'elementor-update-widget', 'elementor-regenerate-css', 'elementor-clear-cache' ), $post( 'page_id' ) );
		$add( array( 'seo-update-meta' ), static function ( $input ) { return self::seo_post( self::value( $input, 'page_id' ) ); } );
		$add( array( 'media-update-alt' ), $post( 'media_id' ) );
		$add( array( 'plugin-create-managed', 'plugin-activate', 'plugin-deactivate', 'plugin-update-managed-file' ), $areas( 'plugins' ) );
		// theme-*: only style.css, theme.json and a new inactive child theme. backup-*: copies, no site content.
		$add( array( 'theme-create-child-theme', 'theme-update-managed-file', 'security-restrict-user-enumeration', 'backup-create', 'backup-files-create', 'backup-prune' ), $nothing );

		// Content, terms, WPML, SEO, pages.
		$add( array( 'content-create' ), static function ( $input ) {
			$type = self::value( $input, 'post_type' );
			return is_string( $type ) && '' !== $type ? self::types( $type ) : null;
		} );
		$add( array( 'content-update', 'content-set-status', 'content-trash', 'content-restore' ), $post( 'post_id' ) );
		$add( array( 'seo-content-update' ), static function ( $input ) { return self::seo_post( self::value( $input, 'post_id' ) ); } );

		// Rank Math: modules and settings are site-wide, redirections also reach both endpoints.
		$add( array( 'rank-math-module-set' ), static function ( $input ) { return self::module_targets( self::value( $input, 'module' ) ); } );
		$add( array( 'rank-math-settings-update' ), static function ( $input ) { return self::resource( 'rank_math_settings', self::value( $input, 'group' ) ); } );
		$add( array( 'rank-math-redirection-create' ), static function ( $input ) {
			return self::endpoints( array( self::value( $input, 'source' ), self::value( $input, 'destination' ) ) );
		} );
		$add( array( 'rank-math-redirection-update', 'rank-math-redirection-delete' ), static function ( $input ) {
			$current  = self::rank_math_redirect( (string) absint( self::value( $input, 'id' ) ) );
			$proposed = null === self::value( $input, 'destination' ) ? array() : self::endpoints( array( self::value( $input, 'destination' ) ) );
			if ( null === $current || null === $proposed ) {
				return null;
			}
			return array_merge_recursive( $current, $proposed );
		} );
		$add( array( 'content-set-terms' ), static function ( $input ) {
			$found = self::posts( array( self::value( $input, 'post_id' ) ) );
			return 'nav_menu' === self::value( $input, 'taxonomy' ) ? self::both( $found, self::areas( 'menus' ) ) : $found;
		} );
		$add( array( 'term-create' ), static function ( $input ) { return self::resource( 'term', (string) self::value( $input, 'taxonomy' ) ); } );
		$add( array( 'page-duplicate' ), static function ( $input ) { return self::type_of( absint( self::value( $input, 'source_id' ) ) ); } );
		$add( array( 'wpml-translation-create' ), static function ( $input ) {
			$id = absint( self::value( $input, 'original_post_id' ) );
			return self::both( self::posts( array( $id ) ), self::type_of( $id ) );
		} );
		$add( array( 'wpml-translation-link' ), static function ( $input ) {
			return self::posts( array( self::value( $input, 'original_post_id' ), self::value( $input, 'translation_post_id' ) ) );
		} );

		// Menus and forms.
		$add( array( 'menu-create', 'menu-item-save', 'menu-item-delete', 'menu-reorder', 'menu-location-assign' ), $areas( 'menus' ) );
		$add( array( 'form-create', 'form-update' ), static function ( $input ) {
			$provider = self::value( $input, 'provider' );
			if ( null !== $provider && 'contact-form-7' !== $provider ) {
				return null; // A bridged form lives inside a page that the input does not name reliably.
			}
			$id = absint( self::value( $input, 'form_id' ) );
			return self::both( self::types( 'wpcf7_contact_form' ), $id ? self::posts( array( $id ) ) : array() );
		} );

		// Redirects: also the content behind the source URL.
		$add( array( 'redirect-create' ), static function ( $input ) {
			return self::redirect( array( array( self::value( $input, 'url' ), ! empty( $input['flag_regex'] ) ) ) );
		} );
		$add( array( 'redirect-update', 'redirect-delete' ), static function ( $input ) { return self::stored_redirect( $input ); } );

		// Restores.
		$add( array( 'revision-restore' ), static function ( $input ) {
			return self::posts( array( self::value( $input, 'post_id' ), self::value( $input, 'revision_id' ) ) );
		} );
		$add( array( 'checkpoint-restore' ), static function ( $input ) { return self::checkpoint( absint( self::value( $input, 'checkpoint_id' ) ) ); } );

		// Bridged WooCommerce writes. Orders are not looked up by post ID: with HPOS they are not posts.
		$add( array( 'woocommerce/order-create', 'woocommerce/order-update', 'woocommerce/order-update-status', 'woocommerce/order-add-note', 'woocommerce/order-send-email', 'woocommerce/order-refund-create' ), $types( 'shop_order' ) );
		$add( array( 'woocommerce/payment-gateway-update', 'woocommerce/settings-update', 'woocommerce/customer-update', 'woocommerce/product-term-create', 'woocommerce/product-term-update' ), $nothing );
		$add( array( 'woocommerce/product-create' ), $types( 'product' ) );
		$add( array( 'woocommerce/coupon-create' ), $types( 'shop_coupon' ) );
		$add( array( 'woocommerce/product-update' ), static function ( $input ) { return self::both( self::posts( array( self::value( $input, 'id' ) ) ), self::types( 'product' ) ); } );
		$add( array( 'woocommerce/coupon-update' ), static function ( $input ) { return self::both( self::posts( array( self::value( $input, 'id' ) ) ), self::types( 'shop_coupon' ) ); } );
		$add( array( 'woocommerce/product-review-reply' ), static function ( $input ) {
			$product = absint( self::value( $input, 'product_id' ) );
			foreach ( array( 'review_id', 'parent_id', 'id' ) as $key ) {
				$comment = ! $product && absint( self::value( $input, $key ) ) && function_exists( 'get_comment' ) ? get_comment( absint( self::value( $input, $key ) ) ) : null;
				$product = $comment ? absint( $comment->comment_post_ID ) : $product;
			}
			return $product ? self::both( self::posts( array( $product ) ), self::types( 'product' ) ) : null;
		} );

		// Theme Builder conditions.
		$add( array( 'elementor/manage-site-parts' ), static function ( $input ) {
			$posts      = array();
			$operations = self::value( $input, 'operations' );
			if ( null !== $operations && ! is_array( $operations ) ) {
				return null;
			}
			foreach ( (array) $operations as $operation ) {
				$id = is_array( $operation ) && isset( $operation['post_id'] ) ? absint( $operation['post_id'] ) : 0;
				if ( ! $id ) {
					return null;
				}
				$posts[] = $id;
			}
			return array( 'posts' => $posts, 'types' => array( 'elementor_library' ), 'areas' => array( 'templates' ) );
		} );

		return $map;
	}

	private static function value( $input, $key ) {
		return is_array( $input ) && isset( $input[ $key ] ) ? $input[ $key ] : null;
	}

	/* Two sets of targets with different keys. Unknown stays unknown. */
	private static function both( $a, $b ) {
		return null === $a || null === $b ? null : $a + $b;
	}

	/* An ID that is missing or not positive cannot be checked. */
	private static function posts( $ids ) {
		$posts = array();
		foreach ( $ids as $id ) {
			if ( ! is_scalar( $id ) || absint( $id ) < 1 ) {
				return null;
			}
			$posts[] = absint( $id );
		}
		return array( 'posts' => $posts );
	}

	private static function types( $type ) {
		return array( 'types' => array( $type ) );
	}

	private static function areas( $area ) {
		return array( 'areas' => array( $area ) );
	}

	/* A create resolves to its post type. A source that is missing creates nothing. */
	private static function type_of( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		return $post ? self::types( (string) $post->post_type ) : array();
	}

	private static function checkpoint( $checkpoint_id ) {
		if ( ! class_exists( 'WPCMCP_Checkpoint_Info' ) ) {
			return null;
		}
		$info = WPCMCP_Checkpoint_Info::describe( $checkpoint_id );
		$type = isset( $info['resource_type'] ) ? (string) $info['resource_type'] : '';
		$id   = isset( $info['resource_id'] ) ? (string) $info['resource_id'] : '';
		if ( in_array( $type, array( 'content', 'page', 'media', 'elementor', 'elementor_document', 'contact-form-7-form' ), true ) ) {
			return self::posts( array( $id ) );
		}
		if ( in_array( $type, array( 'content_seo', 'page_seo', 'rank_math_settings', 'rank_math_module', 'rank_math_redirection', 'menu', 'kit' ), true ) ) {
			return self::resource( $type, $id );
		}
		// Anything else, a redirect too, does not say enough about what a restore would change, unless a module says so.
		return apply_filters( 'wpcmcp_guardrail_resource_targets', null, $type, $id );
	}

	private static function seo_post( $id ) {
		return self::both( self::posts( array( $id ) ), self::areas( 'seo' ) );
	}

	private static function site_wide() {
		return array( 'areas' => array( 'seo' ), 'site' => true );
	}

	private static function module_targets( $slug ) {
		if ( ! in_array( $slug, array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo' ), true ) ) {
			return null;
		}
		$targets = self::site_wide();
		if ( 'redirections' === $slug ) {
			$targets['areas'][] = 'redirects';
		}
		return $targets;
	}

	/* The content behind each path or URL, and the redirects and seo areas. */
	private static function endpoints( $urls ) {
		$sources = array();
		foreach ( $urls as $url ) {
			$sources[] = array( $url, false );
		}
		$found = self::redirect( $sources );
		if ( null !== $found ) {
			$found['areas'][] = 'seo';
		}
		return $found;
	}

	/* $id is a Rank Math record ID, or "new:/path" for the checkpoint of a create. */
	private static function rank_math_redirect( $id ) {
		if ( ! class_exists( 'WPCMCP_Rank_Math_Operations' ) ) {
			return null;
		}
		$id     = (string) $id;
		$urls   = array();
		$record = null;
		if ( 0 === strpos( $id, 'new:/' ) ) {
			$urls[] = substr( $id, 4 );
			$record = WPCMCP_Rank_Math_Operations::record_by_source( substr( $id, 5 ) );
		} elseif ( ctype_digit( $id ) ) {
			$record = WPCMCP_Rank_Math_Operations::record_by_id( (int) $id );
			if ( ! $record ) {
				return null;
			}
		} else {
			return null;
		}
		if ( $record ) {
			foreach ( $record['sources'] as $source ) {
				// A pattern can match any page, so it cannot be resolved.
				if ( 'exact' !== $source['comparison'] ) {
					return null;
				}
				$urls[] = '/' . trim( $source['pattern'], '/' );
			}
			$urls[] = $record['url_to'];
		}
		return self::endpoints( $urls );
	}

	private static function stored_redirect( $input ) {
		if ( ! class_exists( 'WPCMCP_Redirect_Support' ) || is_wp_error( WPCMCP_Redirect_Support::ensure_redirection_available() ) ) {
			return null;
		}
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $all ) ) {
			return null;
		}
		$sources = array();
		$id      = absint( self::value( $input, 'id' ) );
		foreach ( $all as $raw ) {
			$item = WPCMCP_Redirect_Support::normalize_item( $raw );
			if ( $item['id'] === $id ) {
				$sources[] = array( $item['url'], $item['regex'] );
			}
		}
		if ( null !== self::value( $input, 'source' ) ) {
			$sources[] = array( self::value( $input, 'source' ), $sources ? $sources[0][1] : false );
		}
		return self::redirect( $sources );
	}

	/* The path of the home page, and of each WPML language home such as /ar/. The translations share one front page rule. */
	private static function home_paths() {
		$urls      = array( home_url( '/' ) );
		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		foreach ( is_array( $languages ) ? $languages : array() as $key => $language ) {
			$language = (array) $language;
			$code     = isset( $language['language_code'] ) ? $language['language_code'] : $key;
			$urls[]   = apply_filters( 'wpml_permalink', home_url( '/' ), $code );
			$urls[]   = isset( $language['url'] ) ? $language['url'] : '';
		}
		$paths = array();
		foreach ( $urls as $url ) {
			$path = is_string( $url ) && '' !== $url ? parse_url( $url, PHP_URL_PATH ) : null;
			if ( is_string( $path ) ) {
				$paths[] = strtolower( trim( rawurldecode( $path ), '/' ) );
			}
		}
		return $paths;
	}

	/* $sources: list of array( URL, is regex ). A pattern can match any page, so it cannot be resolved. */
	private static function redirect( $sources ) {
		$home  = parse_url( home_url( '/' ) );
		$posts = array();
		foreach ( $sources as $source ) {
			list( $url, $regex ) = $source;
			if ( $regex || ! is_string( $url ) || '' === trim( $url ) ) {
				return null;
			}
			$url = trim( $url );
			if ( ! preg_match( '#\A(?:https?:)?//#i', $url ) ) {
				$url = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . '/' . ltrim( $url, '/' );
			}
			$parts = parse_url( $url );
			if ( ! is_array( $parts ) || ! function_exists( 'url_to_postid' ) ) {
				return null;
			}
			$path  = trim( isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '', '/' );
			$query = isset( $parts['query'] ) ? $parts['query'] : '';
			// url_to_postid() does not know the front page.
			$is_front = ( '' === $path || 'index.php' === substr( $path, -9 ) || in_array( strtolower( $path ), self::home_paths(), true ) ) && ! preg_match( '/(?:\A|&)(?:p|page_id)=/', $query );
			$id       = $is_front ? absint( get_option( 'page_on_front', 0 ) ) : absint( url_to_postid( $url ) );
			if ( $id ) {
				$posts[] = $id;
			}
		}
		return array( 'posts' => $posts, 'areas' => array( 'redirects' ) );
	}
}
