<?php
/**
 * KT1: change existing global colors and fonts of the active Elementor kit.
 * Task: docs/tasks/KT1.md, limits: docs/abilities/elementor-kit.md.
 *
 * Kit::save() replaces all settings, so the full stored settings are always sent. A state is the kit ID and the raw
 * _elementor_page_settings. It holds settings of the whole site: never return it to a client, use public_view().
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Kit {
	const RESOURCE_TYPE = 'elementor_kit';
	const SETTINGS_META = '_elementor_page_settings';
	const CSS_META      = '_elementor_css';
	const CAPABILITY    = 'edit_theme_options';
	const MAX_CHANGES   = 20;
	const MAX_DOCUMENTS = 500;

	/*
	 * Elementor writes these to the post, not to the settings. post_status "publish" would also write the site name,
	 * description, logo and icon to WordPress options.
	 */
	const SPECIAL_KEYS = array( 'id', 'post_title', 'post_status', 'template', 'post_excerpt', 'post_featured_image', 'menu_order', 'comment_status' );

	const COLOR_LISTS      = array( 'system_colors', 'custom_colors' );
	const TYPOGRAPHY_LISTS = array( 'system_typography', 'custom_typography' );

	const SIZE_FIELDS = array(
		'font_size'      => array( 'units' => array( 'px', 'em', 'rem', 'vw' ), 'min' => 0, 'max' => 1000 ),
		'line_height'    => array( 'units' => array( 'px', 'em', 'rem' ), 'min' => 0, 'max' => 1000 ),
		'letter_spacing' => array( 'units' => array( 'px', 'em', 'rem' ), 'min' => -100, 'max' => 100 ),
	);
	const DEVICES     = array( '', '_tablet', '_mobile' );
	const CHOICES     = array(
		'font_weight'    => array( '', 'normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900' ),
		'text_transform' => array( '', 'uppercase', 'lowercase', 'capitalize', 'none' ),
		'font_style'     => array( '', 'normal', 'italic', 'oblique' ),
	);

	public static function abilities() {
		$size = array(
			'type'                 => 'object',
			'properties'           => array( 'size' => array( 'type' => 'number' ), 'unit' => array( 'type' => 'string' ) ),
			'required'             => array( 'size', 'unit' ),
			'additionalProperties' => false,
		);
		$font = array(
			'id'          => array( 'type' => 'string' ),
			'title'       => array( 'type' => 'string' ),
			'font_family' => array( 'type' => 'string', 'description' => 'Letters, digits, spaces and hyphens, at most 80 characters. Not checked against installed fonts.' ),
		);
		foreach ( self::CHOICES as $field => $choices ) {
			$font[ $field ] = array( 'type' => 'string', 'enum' => $choices );
		}
		foreach ( self::SIZE_FIELDS as $field => $rule ) {
			foreach ( self::DEVICES as $device ) {
				$font[ $field . $device ] = $size + array( 'description' => 'Units: ' . implode( ', ', $rule['units'] ) . '.' );
			}
		}

		$values = array( 'type' => array( 'string', 'integer', 'number', 'boolean', 'object', 'array', 'null' ) );

		return array(
			array(
				'name'          => 'elementor-update-kit',
				'label'         => 'Update Global Colors and Fonts',
				'description'   => 'Change existing Elementor global colors and fonts. This changes the whole site and needs confirm_sitewide true and an administrator. IDs come from elementor-get-site-settings; none can be added, removed or reordered. Call with dry_run first and use its state_hash. Elementor then clears the CSS of the whole site, so purge all page caches. Undo with checkpoint-restore.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'update_kit' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'colors'           => array(
							'type'     => 'array',
							'maxItems' => self::MAX_CHANGES,
							'items'    => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'    => array( 'type' => 'string' ),
									'value' => array( 'type' => 'string', 'description' => '#RGB, #RRGGBB or #RRGGBBAA.' ),
									'title' => array( 'type' => 'string' ),
								),
								'required'             => array( 'id', 'value' ),
								'additionalProperties' => false,
							),
						),
						'typography'       => array(
							'type'     => 'array',
							'maxItems' => self::MAX_CHANGES,
							'items'    => array( 'type' => 'object', 'properties' => $font, 'required' => array( 'id' ), 'additionalProperties' => false ),
						),
						'confirm_sitewide' => array( 'type' => 'boolean', 'description' => 'Must be true, also for a dry run: the change applies to every page.' ),
					)
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'applied'               => array( 'type' => 'boolean' ),
						'dry_run'               => array( 'type' => 'boolean' ),
						'state_hash'            => array( 'type' => 'string' ),
						'checkpoint_id'         => array( 'type' => 'integer' ),
						'audit_request_id'      => array( 'type' => 'string' ),
						'before'                => array( 'type' => 'object' ),
						'after'                 => array( 'type' => 'object' ),
						'changes'               => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'kind'  => array( 'type' => 'string', 'enum' => array( 'color', 'typography' ) ),
									'id'    => array( 'type' => 'string' ),
									'field' => array( 'type' => 'string' ),
									'old'   => $values,
									'new'   => $values,
								),
								'required'             => array( 'kind', 'id', 'field', 'old', 'new' ),
								'additionalProperties' => false,
							),
						),
						'references'            => array(
							'type'                 => 'object',
							'properties'           => array( 'documents' => array( 'type' => 'integer' ), 'more' => array( 'type' => 'boolean' ) ),
							'required'             => array( 'documents', 'more' ),
							'additionalProperties' => false,
						),
						'css_regenerated'       => array( 'type' => 'boolean' ),
						'cache_purge_suggested' => array( 'type' => 'string', 'enum' => array( 'all' ) ),
						'note'                  => array( 'type' => 'string' ),
					),
					'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after', 'changes', 'references', 'css_regenerated', 'cache_purge_suggested', 'note' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'global', 'colors', 'fonts', 'typography', 'kit', 'brand', 'sitewide' ),
				'destructive'   => true,
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'register_guardrail_targets' ) );
	}

	public static function register_restorer( $restorers ) {
		$restorers                        = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = array(
			'read'    => static function ( $id ) { return self::state( $id ); },
			'restore' => static function ( $id, $state ) { return self::restore( $id, $state ); },
			'same'    => static function ( $now, $before ) { return is_array( $now ) && is_array( $before ) && WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before ); },
			'public'  => static function ( $state ) { return self::public_view( $state ); },
		);
		return $restorers;
	}

	public static function register_guardrail_targets( $targets ) {
		if ( ! is_array( $targets ) ) {
			return $targets;
		}
		$targets['grenada-wp-control/elementor-update-kit'] = static function () {
			return self::kit_target( absint( get_option( 'elementor_active_kit', 0 ) ) );
		};

		// GR1 does not know this checkpoint type, so with any rule it could not tell what a restore changes.
		$name  = 'grenada-wp-control/checkpoint-restore';
		$other = isset( $targets[ $name ] ) ? $targets[ $name ] : null;
		if ( $other ) {
			$targets[ $name ] = static function ( $input ) use ( $other ) {
				$id = is_array( $input ) && isset( $input['checkpoint_id'] ) ? absint( $input['checkpoint_id'] ) : 0;
				if ( $id && class_exists( 'WPCMCP_Checkpoint_Info' ) ) {
					$info = WPCMCP_Checkpoint_Info::describe( $id );
					if ( self::RESOURCE_TYPE === $info['resource_type'] ) {
						return self::kit_target( absint( $info['resource_id'] ) );
					}
				}
				return call_user_func( $other, $input );
			};
		}
		return $targets;
	}

	private static function kit_target( $kit_id ) {
		return array( 'areas' => array( 'kit' ), 'posts' => $kit_id ? array( $kit_id ) : array() );
	}

	public static function update_kit( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! isset( $input['confirm_sitewide'] ) || true !== $input['confirm_sitewide'] ) {
			return self::error( 'wpcmcp_sitewide_confirmation_required', __( 'This changes every page of the site. Set confirm_sitewide to true.', 'wp-control-mcp' ), 400 );
		}
		$changes = self::parse_changes( $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		$kit_id     = absint( get_option( 'elementor_active_kit', 0 ) );
		$plan       = null;
		$references = null;
		$css        = false;

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'elementor-update-kit',
				'operation'     => 'update',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => (string) $kit_id,
				'input'         => $input,
				'read'          => static function () use ( $kit_id, $changes, &$plan, &$references ) {
					if ( null !== $plan ) {
						return self::raw_state( $kit_id ); // After the write: only what is stored.
					}
					$state = self::state( $kit_id );
					if ( is_wp_error( $state ) ) {
						return $state;
					}
					$built = self::plan( $kit_id, $state['settings'], $changes );
					if ( is_wp_error( $built ) ) {
						return $built;
					}
					$plan       = $built;
					$references = self::references( $kit_id, $changes );
					return $state;
				},
				'apply'         => static function () use ( $kit_id, &$plan, &$css ) {
					if ( absint( get_option( 'elementor_active_kit', 0 ) ) !== $kit_id ) {
						return self::kit_changed();
					}
					$saved = self::put( $kit_id, $plan['settings'], false );
					$css   = true === $saved;
					return $saved;
				},
				'verify'        => static function ( $after ) use ( $kit_id, &$plan, &$css ) {
					return $css
						&& absint( get_option( 'elementor_active_kit', 0 ) ) === $kit_id
						&& WPCMCP_Guard::state_hash( $after ) === WPCMCP_Guard::state_hash( array( 'kit_id' => $kit_id, 'settings' => $plan['settings'] ) );
				},
				'restore'       => static function ( $before ) use ( $kit_id ) { return self::put( $kit_id, $before['settings'], true ); },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		foreach ( array( 'before', 'after' ) as $side ) {
			$view            = self::public_view( $result[ $side ] );
			$result[ $side ] = $view ? $view : new stdClass(); // An empty array would become a JSON list.
		}
		$result['changes']               = $plan['changes'];
		$result['references']            = $references;
		$result['css_regenerated']       = $result['applied'] && $css;
		$result['cache_purge_suggested'] = 'all';
		$result['note']                  = $result['applied']
			? __( 'Elementor cleared the CSS of the whole site. Purge all page caches.', 'wp-control-mcp' )
			: __( 'Nothing was changed. A write makes Elementor clear the CSS of the whole site, so purge all page caches afterwards.', 'wp-control-mcp' );
		return $result;
	}

	/* ---- State. ---- */

	/**
	 * The state of the active kit, after every check that has to pass before a write.
	 *
	 * @return array|WP_Error
	 */
	public static function state( $kit_id ) {
		$kit_id   = absint( $kit_id );
		$document = self::target( $kit_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$lock = WPCMCP_Page_Support::lock_conflict( $kit_id );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( ( method_exists( $document, 'get_newer_autosave' ) && $document->get_newer_autosave() ) || self::has_newer_autosave( get_post( $kit_id ) ) ) {
			return self::error( 'wpcmcp_elementor_staged_changes', __( 'The site settings have unpublished changes in an autosave. Publish or discard them in Elementor first.', 'wp-control-mcp' ), 409 );
		}
		return self::raw_state( $kit_id );
	}

	/** The document of the active kit, when this user may change it. */
	private static function target( $kit_id ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot change the site design.', 'wp-control-mcp' ), 403 );
		}
		if ( absint( get_option( 'elementor_active_kit', 0 ) ) !== $kit_id ) {
			return self::kit_changed();
		}
		$post = $kit_id ? get_post( $kit_id ) : null;
		if ( ! $post || 'elementor_library' !== $post->post_type || 'trash' === $post->post_status ) {
			return self::error( 'wpcmcp_kit_not_found', __( 'There is no active Elementor kit.', 'wp-control-mcp' ), 404 );
		}
		if ( ! current_user_can( 'edit_post', $kit_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot edit the active Elementor kit.', 'wp-control-mcp' ), 403 );
		}
		// Also asks is_editable_by_current_user().
		return WPCMCP_Elementor_Support::get_document( $kit_id );
	}

	/** Settings are null when the meta does not exist, so that a restore removes it again. */
	private static function raw_state( $kit_id ) {
		$settings = metadata_exists( 'post', $kit_id, self::SETTINGS_META ) ? get_post_meta( $kit_id, self::SETTINGS_META, true ) : null;
		if ( null !== $settings && ! is_array( $settings ) ) {
			return self::error( 'wpcmcp_kit_settings_invalid', __( 'The stored kit settings cannot be read.', 'wp-control-mcp' ), 500 );
		}
		return array( 'kit_id' => (int) $kit_id, 'settings' => $settings );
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

	/**
	 * Put a checkpoint state back. The kit must still be the active one. It does not check the lock or autosaves, which
	 * state() did before: it also has to take back a restore that is already half done.
	 *
	 * @return array|WP_Error Facts for the answer of checkpoint-restore.
	 */
	public static function restore( $kit_id, $state ) {
		$kit_id = absint( $kit_id );
		if ( ! is_array( $state ) || ! isset( $state['kit_id'] ) || $state['kit_id'] !== $kit_id || ! array_key_exists( 'settings', $state ) || ( null !== $state['settings'] && ! is_array( $state['settings'] ) ) ) {
			return self::error( 'wpcmcp_checkpoint_corrupt', __( 'The saved state does not belong to this kit or is incomplete.', 'wp-control-mcp' ), 500 );
		}
		$allowed = self::target( $kit_id );
		$done    = is_wp_error( $allowed ) ? $allowed : self::put( $kit_id, $state['settings'], true );
		return true === $done ? array( 'css_regenerated' => true, 'cache_purge_suggested' => 'all' ) : $done;
	}

	/** Colors and typography only: the kit also holds custom CSS, site identity and settings of other plugins. */
	public static function public_view( $state ) {
		$settings = is_array( $state ) && isset( $state['settings'] ) && is_array( $state['settings'] ) ? $state['settings'] : array();
		$view     = array();
		foreach ( array_merge( self::COLOR_LISTS, self::TYPOGRAPHY_LISTS ) as $list ) {
			if ( ! isset( $settings[ $list ] ) || ! is_array( $settings[ $list ] ) ) {
				continue;
			}
			$view[ $list ] = array();
			foreach ( $settings[ $list ] as $item ) {
				$shown = array();
				foreach ( is_array( $item ) ? $item : array() as $key => $value ) {
					if ( in_array( $key, array( '_id', 'title', 'color' ), true ) || 0 === strpos( (string) $key, 'typography_' ) ) {
						$shown[ $key ] = $value;
					}
				}
				$view[ $list ][] = $shown;
			}
		}
		return $view;
	}

	/* ---- Saving. ---- */

	/**
	 * Save the full settings through Elementor, then make the stored value exactly $settings and rebuild the CSS.
	 *
	 * Elementor filters everything with kses on save for a user without unfiltered_html, so other keys can change.
	 * $settings holds only stored values, defaults of the kit and values that parse_changes() accepted.
	 *
	 * @param bool $restoring Put back as much as possible even when Elementor's save fails.
	 * @return true|WP_Error
	 */
	private static function put( $kit_id, $settings, $restoring ) {
		$document = WPCMCP_Elementor_Support::get_document( $kit_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$started = time();

		if ( ! empty( $settings ) ) {
			try {
				$saved = $document->save( array( 'settings' => array_diff_key( $settings, array_flip( self::SPECIAL_KEYS ) ) ) );
			} catch ( Throwable $error ) {
				$saved = false;
			}
			if ( ! $saved && ! $restoring ) {
				return self::error( 'wpcmcp_kit_save_failed', __( 'Elementor could not save the kit.', 'wp-control-mcp' ), 500 );
			}
		}

		try {
			if ( self::stored( $kit_id ) !== $settings ) {
				self::write_exact( $kit_id, $settings );
			}
			if ( self::stored( $kit_id ) !== $settings ) {
				return self::error( 'wpcmcp_kit_save_mismatch', __( 'The stored kit settings do not match the settings to save.', 'wp-control-mcp' ), 500 );
			}
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_kit_save_failed', __( 'Elementor could not save the kit.', 'wp-control-mcp' ), 500 );
		}

		return self::regenerate_css( $kit_id, $started );
	}

	private static function stored( $kit_id ) {
		return metadata_exists( 'post', $kit_id, self::SETTINGS_META ) ? get_post_meta( $kit_id, self::SETTINGS_META, true ) : null;
	}

	private static function write_exact( $kit_id, $settings ) {
		// Saving through the manager drops its cached settings model, from which the CSS is built.
		if ( is_callable( array( '\\Elementor\\Core\\Settings\\Manager', 'get_settings_managers' ) ) ) {
			$manager = \Elementor\Core\Settings\Manager::get_settings_managers( 'page' );
			if ( is_object( $manager ) && is_callable( array( $manager, 'save_settings' ) ) ) {
				try {
					$manager->save_settings( is_array( $settings ) ? $settings : array(), $kit_id );
				} catch ( Throwable $error ) {
					unset( $error ); // The exact value is written below.
				}
			}
		}
		if ( null === $settings ) {
			delete_post_meta( $kit_id, self::SETTINGS_META );
		} else {
			update_post_meta( $kit_id, self::SETTINGS_META, wp_slash( $settings ) );
		}
	}

	/** Every page uses the kit's variables, so the CSS of the whole site is cleared and the kit's is built again. */
	private static function regenerate_css( $kit_id, $started ) {
		if ( ! class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			return self::error( 'wpcmcp_elementor_css_unavailable', __( 'Elementor CSS generator is unavailable.', 'wp-control-mcp' ), 503 );
		}
		try {
			// A new instance, so that the CSS is not built from the settings that the cached one holds.
			\Elementor\Plugin::$instance->documents->get( $kit_id, false );
			if ( isset( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
			// Not Post::create(): it returns one object per request, which keeps the rules of settings that were taken back.
			$css = new \Elementor\Core\Files\CSS\Post( $kit_id );
			$css->delete();
			$css->update();
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_css_failed', __( 'Elementor could not rebuild the CSS.', 'wp-control-mcp' ), 500 );
		}
		$meta = get_post_meta( $kit_id, self::CSS_META, true );
		if ( ! is_array( $meta ) || ! isset( $meta['time'] ) || (int) $meta['time'] < $started ) {
			return self::error( 'wpcmcp_elementor_css_failed', __( 'The CSS of the kit was not regenerated.', 'wp-control-mcp' ), 500 );
		}
		return true;
	}

	/* ---- Input. ---- */

	/** @return array|WP_Error list of array( kind, id, fields: input field => array( stored key, stored value ) ) */
	private static function parse_changes( $input ) {
		$changes = array();
		foreach ( array( 'colors' => 'color', 'typography' => 'typography' ) as $key => $kind ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			if ( ! is_array( $input[ $key ] ) ) {
				return self::invalid( $key );
			}
			$seen = array();
			foreach ( $input[ $key ] as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_string( $item['id'] ) || '' === $item['id'] ) {
					return self::invalid( $key . '.id' );
				}
				$id = $item['id'];
				if ( isset( $seen[ $id ] ) ) {
					return self::error( 'wpcmcp_kit_duplicate_change', __( 'Give each ID only once.', 'wp-control-mcp' ), 400 );
				}
				$seen[ $id ] = true;
				unset( $item['id'] );
				if ( 'color' === $kind && ! isset( $item['value'] ) ) {
					return self::invalid( 'value' );
				}
				$fields = array();
				foreach ( $item as $field => $value ) {
					$parsed = self::parse_field( $kind, (string) $field, $value );
					if ( null === $parsed ) {
						return self::invalid( (string) $field );
					}
					$fields[ $field ] = $parsed;
				}
				if ( ! $fields ) {
					return self::invalid( $key );
				}
				$changes[] = array( 'kind' => $kind, 'id' => $id, 'fields' => $fields );
			}
		}
		if ( ! $changes || count( $changes ) > self::MAX_CHANGES ) {
			return self::invalid( 'colors, typography' );
		}
		return $changes;
	}

	/** The stored key and value of one input field, or null when it is not allowed. */
	private static function parse_field( $kind, $field, $value ) {
		if ( 'title' === $field ) {
			$title = is_string( $value ) ? sanitize_text_field( $value ) : '';
			return preg_match( '/\A.{1,100}\z/su', $title ) ? array( 'title', $title ) : null;
		}
		if ( 'color' === $kind ) {
			return 'value' === $field && is_string( $value ) && preg_match( '/\A#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})\z/i', $value ) ? array( 'color', $value ) : null;
		}
		if ( 'font_family' === $field ) {
			return is_string( $value ) && preg_match( '/\A(?=.*[\p{L}\p{N}])[\p{L}\p{M}\p{N} -]{1,80}\z/u', $value ) ? array( 'typography_font_family', $value ) : null;
		}
		if ( isset( self::CHOICES[ $field ] ) ) {
			return in_array( $value, self::CHOICES[ $field ], true ) ? array( 'typography_' . $field, $value ) : null;
		}
		$base = preg_replace( '/_(?:tablet|mobile)\z/', '', $field );
		if ( ! isset( self::SIZE_FIELDS[ $base ] ) || ! is_array( $value ) || array_diff( array_keys( $value ), array( 'size', 'unit' ) ) || ! isset( $value['size'], $value['unit'] ) ) {
			return null;
		}
		$rule = self::SIZE_FIELDS[ $base ];
		$size = $value['size'];
		if ( ! ( is_int( $size ) || is_float( $size ) ) || ! ( $size >= $rule['min'] && $size <= $rule['max'] ) || ! in_array( $value['unit'], $rule['units'], true ) ) {
			return null;
		}
		return array( 'typography_' . $field, array( 'unit' => $value['unit'], 'size' => $size, 'sizes' => array() ) );
	}

	/**
	 * The full settings with the changes in it. A system list that is not stored yet is taken whole from the kit, so that
	 * its other defaults stay. Nothing is added, removed or reordered.
	 *
	 * @return array|WP_Error array( settings, changes )
	 */
	private static function plan( $kit_id, $settings, $changes ) {
		$document = WPCMCP_Elementor_Support::get_document( $kit_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		$settings = is_array( $settings ) ? $settings : array();
		$lists    = array();
		$found    = array( 'color' => array(), 'typography' => array() ); // kind => id => array( list, index )
		foreach ( array( 'color' => self::COLOR_LISTS, 'typography' => self::TYPOGRAPHY_LISTS ) as $kind => $names ) {
			foreach ( $names as $name ) {
				$list = isset( $settings[ $name ] ) ? $settings[ $name ] : null;
				if ( null === $list && 0 === strpos( $name, 'system_' ) ) {
					$list = $document->get_settings( $name );
				}
				$lists[ $name ] = is_array( $list ) ? $list : array();
				foreach ( $lists[ $name ] as $index => $item ) {
					if ( is_array( $item ) && isset( $item['_id'] ) && ! isset( $found[ $kind ][ (string) $item['_id'] ] ) ) {
						$found[ $kind ][ (string) $item['_id'] ] = array( $name, $index );
					}
				}
			}
		}

		$diff = array();
		foreach ( $changes as $change ) {
			$kind = $change['kind'];
			if ( ! isset( $found[ $kind ][ $change['id'] ] ) ) {
				$valid = array(
					'colors'     => array_map( 'strval', array_keys( $found['color'] ) ),
					'typography' => array_map( 'strval', array_keys( $found['typography'] ) ),
				);
				return new WP_Error(
					'wpcmcp_kit_unknown_id',
					__( 'Unknown ID. Only existing global colors and fonts can be changed.', 'wp-control-mcp' ) . ' colors: ' . implode( ', ', $valid['colors'] ) . '; typography: ' . implode( ', ', $valid['typography'] ),
					array( 'status' => 404, 'valid_ids' => $valid )
				);
			}
			list( $name, $index ) = $found[ $kind ][ $change['id'] ];
			$item   = $lists[ $name ][ $index ];
			$fields = $change['fields'];
			// Elementor uses the font fields of an item only while its type is "custom", which is also the default.
			if ( 'typography' === $kind && array_diff( array_keys( $fields ), array( 'title' ) ) && isset( $item['typography_typography'] ) && 'custom' !== $item['typography_typography'] ) {
				$fields['type'] = array( 'typography_typography', 'custom' );
			}
			foreach ( $fields as $field => $pair ) {
				list( $key, $new ) = $pair;
				$old = isset( $item[ $key ] ) ? $item[ $key ] : null;
				// Keep what else Elementor stored with a size.
				if ( is_array( $new ) && is_array( $old ) ) {
					$new = array_merge( $old, array( 'unit' => $new['unit'], 'size' => $new['size'] ) );
				}
				$item[ $key ] = $new;
				$diff[]       = array( 'kind' => $kind, 'id' => $change['id'], 'field' => $field, 'old' => $old, 'new' => $new );
			}
			$lists[ $name ][ $index ] = $item;
			$settings[ $name ]        = $lists[ $name ];
		}
		return array( 'settings' => $settings, 'changes' => $diff );
	}

	/* ---- References. ---- */

	/** How many published Elementor documents use one of the changed IDs. */
	private static function references( $kit_id, $changes ) {
		$wanted = array();
		foreach ( $changes as $change ) {
			$wanted[ 'globals/' . ( 'color' === $change['kind'] ? 'colors' : 'typography' ) . '?id=' . $change['id'] ] = true;
		}
		// All types by name: "any" leaves out those excluded from search, such as templates.
		$ids  = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array(), 'names' ) ),
				'post_status'      => 'publish',
				'meta_key'         => '_elementor_edit_mode',
				'meta_value'       => 'builder',
				'posts_per_page'   => self::MAX_DOCUMENTS + 1,
				'fields'           => 'ids',
				'suppress_filters' => true, // Also the documents in other languages.
			)
		);
		$count  = 0;
		$shared = wp_using_ext_object_cache();
		foreach ( array_slice( $ids, 0, self::MAX_DOCUMENTS ) as $id ) {
			if ( (int) $id === $kit_id ) {
				continue;
			}
			$data     = get_post_meta( $id, WPCMCP_Elementor_Support::DATA_META, true );
			$elements = is_string( $data ) && false !== strpos( $data, '?id=' ) ? json_decode( $data, true ) : null;
			if ( self::refers( $elements, $wanted ) || self::refers( get_post_meta( $id, self::SETTINGS_META, true ), $wanted ) ) {
				$count++;
			}
			// WordPress would keep the content of all these pages in memory until the request ends.
			if ( ! $shared ) {
				wp_cache_delete( $id, 'post_meta' );
			}
		}
		return array( 'documents' => $count, 'more' => count( $ids ) > self::MAX_DOCUMENTS );
	}

	private static function refers( $value, $wanted ) {
		if ( is_string( $value ) ) {
			return isset( $wanted[ $value ] );
		}
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			if ( self::refers( $item, $wanted ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---- Errors. ---- */

	private static function kit_changed() {
		return self::error( 'wpcmcp_kit_changed', __( 'Another Elementor kit is active now. Read the site settings again.', 'wp-control-mcp' ), 409 );
	}

	private static function invalid( $field ) {
		/* translators: %s: field name. */
		return self::error( 'wpcmcp_kit_invalid_input', sprintf( __( 'Not allowed: %s. Give 1 to 20 changes with valid values.', 'wp-control-mcp' ), sanitize_key( $field ) ), 400 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
