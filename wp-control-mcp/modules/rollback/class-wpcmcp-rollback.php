<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Rollback {
	const ELEMENTOR_META = '_elementor_data';
	const NOT_RESTORED   = array( 'terms', 'thumbnail', 'SEO meta', 'comments' );
	const PUBLIC_STATUSES = array( 'publish', 'future', 'private' );

	/* Elementor keeps these next to _elementor_data and copies them with a revision. */
	const ELEMENTOR_SETTINGS = array( '_elementor_page_settings', '_elementor_edit_mode', '_elementor_template_type' );

	/* Existing restorer types whose before/after views predate the optional public callback. */
	const BUILTIN_PUBLIC_TYPES = array( 'content', 'menu', 'page', 'media', 'elementor', 'contact-form-7-form' );

	/* What a checkpoint of each type does not hold. */
	const CHECKPOINT_NOT_RESTORED = array(
		'content'   => array( 'SEO meta', 'comments', 'password' ),
		'page'      => array( 'title, content and excerpt', 'terms', 'thumbnail', 'SEO meta', 'comments' ),
		'media'     => array( 'title, caption and description', 'file' ),
		'elementor' => array( 'title', 'page settings', 'terms', 'thumbnail', 'SEO meta', 'comments' ),
		'elementor_document' => array( 'title', 'status', 'terms', 'thumbnail', 'SEO meta', 'comments' ),
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'revision-restore',
				'label'         => 'Restore a Revision',
				'description'   => 'Restore one revision of editable content. Call with dry_run first and use its state_hash. WordPress restores the fields stored in that revision; terms, thumbnail, SEO meta and comments are not restored. Elementor revisions restore the document settings and regenerate page CSS.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'revision_restore' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'post_id'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The editable post, page or custom post that owns the revision.' ),
						'revision_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'A revision ID from revision-list for this post.' ),
					),
					array( 'post_id', 'revision_id' )
				),
				'output_schema' => self::result_schema(
					array(
						'post_id'           => array( 'type' => 'integer' ),
						'revision_id'       => array( 'type' => 'integer' ),
						'elementor_restored' => array( 'type' => 'boolean' ),
						'css_regenerated'   => array( 'type' => 'boolean' ),
						'not_restored'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					array( 'post_id', 'revision_id', 'elementor_restored', 'css_regenerated', 'not_restored' )
				),
				'keywords'      => array( 'revision', 'restore', 'undo', 'history' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
			array(
				'name'          => 'checkpoint-restore',
				'label'         => 'Restore a Checkpoint',
				'description'   => 'Restore a stored content, menu, page, media, Elementor or registered checkpoint. Pass checkpoint_id (resource_type and resource_id are optional and read from the checkpoint when omitted, or checked for an exact match when supplied), call with dry_run first, and use its state_hash. The current state is checkpointed first so this restore can be undone. External bridge checkpoints are refused because their original arguments are not stored.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'checkpoint_restore' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'checkpoint_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The ID returned by a write or checkpoint creation.' ),
						'resource_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'description' => 'Optional checkpoint resource type, such as content, menu, page, media or elementor. Read from the checkpoint when omitted; must match exactly when supplied.' ),
						'resource_id'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Optional exact resource ID stored with this checkpoint. Read from the checkpoint when omitted; must match exactly when supplied.' ),
					),
					array( 'checkpoint_id' )
				),
				'output_schema' => self::result_schema(
					array(
						'restored_checkpoint_id' => array( 'type' => 'integer' ),
						'resource_type'          => array( 'type' => 'string' ),
						'resource_id'            => array( 'type' => 'string' ),
						'css_regenerated'        => array( 'type' => 'boolean' ),
						'cache_purge_suggested'  => array( 'type' => 'string', 'enum' => array( 'all' ), 'description' => 'Present when the restore changed the whole site, so all page caches need a purge.' ),
						'not_restored'           => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'restore_info'           => array( 'type' => 'object', 'additionalProperties' => true ),
					),
					array( 'restored_checkpoint_id', 'resource_type', 'resource_id', 'css_regenerated', 'not_restored', 'restore_info' )
				),
				'keywords'      => array( 'checkpoint', 'restore', 'undo', 'rollback' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorers' ) );
	}

	public static function register_restorers( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers['content'] = array(
			'read'    => static function ( $id ) { return self::read_content( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::restore_content( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_content( $now, $state ); },
		);
		$restorers['page'] = array(
			'read'    => static function ( $id ) { return self::read_page( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::keep_text( (int) $id, static function () use ( $id, $state ) { return self::restore_page( (int) $id, $state ); } ); },
			'same'    => static function ( $now, $state ) { return self::same_page( $now, $state ); },
		);
		$restorers['media'] = array(
			'read'    => static function ( $id ) { return self::read_media( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::keep_text( (int) $id, static function () use ( $id, $state ) { return self::restore_media( (int) $id, $state ); } ); },
			'same'    => static function ( $now, $state ) { return self::same_media( $now, $state ); },
		);
		$restorers['elementor'] = array(
			'read'    => static function ( $id ) { return self::read_elementor( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::restore_elementor( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return is_array( $now ) && is_array( $state ) && self::equal( $now, $state ); },
		);
		return $restorers;
	}

	public static function revision_restore( $input = array() ) {
		$input       = is_array( $input ) ? $input : array();
		$post_id     = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$revision_id = isset( $input['revision_id'] ) ? absint( $input['revision_id'] ) : 0;
		$context     = null;

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'revision-restore',
				'operation'     => 'restore_revision',
				'resource_type' => 'content',
				'resource_id'   => (string) $post_id,
				'input'         => $input,
				'read'          => static function () use ( $post_id, $revision_id, &$context ) {
					if ( null === $context ) {
						$found = self::revision_context( $post_id, $revision_id );
						if ( is_wp_error( $found ) ) {
							return $found;
						}
						$context = $found;
					}
					return self::read_content( $post_id, null !== $context['revision_meta'] );
				},
				'apply'         => static function () use ( $post_id, $revision_id, &$context ) { return self::apply_revision( $post_id, $revision_id, $context ); },
				'verify'        => static function ( $after ) use ( &$context ) {
					$content = self::is_wrapped( $after ) ? $after['content_state'] : $after;
					foreach ( $context['text'] as $key => $value ) {
						if ( $content[ $key ] !== $value ) {
							return false;
						}
					}
					foreach ( array( 'elementor_data', 'elementor_settings', 'revision_meta' ) as $key ) {
						if ( null !== $context[ $key ] && ( ! isset( $after[ $key ] ) || ! self::equal( $after[ $key ], $context[ $key ] ) ) ) {
							return false;
						}
					}
					return true;
				},
				'restore'       => static function ( $before ) use ( $post_id ) { return self::restore_content( $post_id, $before ); },
				'same'          => static function ( $now, $before ) { return self::same_content( $now, $before ); },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// Elementor copies a thumbnail that it stored with the revision.
		$thumbnail = self::featured_media( $result['before'] ) !== self::featured_media( $result['after'] );
		$elementor = null !== $context['elementor_data'] && ! $result['dry_run'];
		$result    = self::without_raw_data( $result, 'content' );
		$result['post_id']            = $post_id;
		$result['revision_id']        = $revision_id;
		$result['elementor_restored'] = $elementor;
		$result['css_regenerated']    = $elementor;
		$result['not_restored']       = $thumbnail ? array_values( array_diff( self::NOT_RESTORED, array( 'thumbnail' ) ) ) : self::NOT_RESTORED;
		return $result;
	}

	private static function apply_revision( $post_id, $revision_id, $context ) {
		$text = array( 'post_title' => $context['text']['title'], 'post_content' => $context['text']['content'], 'post_excerpt' => $context['text']['excerpt'] );
		// Keep this revision alive while WordPress saves the current version, after validation has checked revisions are enabled.
		$keep = static function ( $number, $post ) use ( $post_id ) { return is_object( $post ) && (int) $post->ID === $post_id && 0 !== (int) $number ? -1 : $number; };
		add_filter( 'wp_revisions_to_keep', $keep, PHP_INT_MAX, 2 );
		try {
			// WordPress returns the post ID, 0, false, null or a WP_Error.
			$restored = self::with_exact_text( $post_id, $text, static function () use ( $revision_id ) { return wp_restore_post_revision( $revision_id ); } );
		} finally {
			remove_filter( 'wp_revisions_to_keep', $keep, PHP_INT_MAX );
		}
		if ( is_wp_error( $restored ) || (int) $restored !== $post_id ) {
			return self::error( 'wpcmcp_revision_restore_failed', 'WordPress could not restore this revision.', 500 );
		}
		if ( null === $context['elementor_data'] ) {
			return true;
		}
		$saved = self::save_elementor( $post_id, $context['elementor_data'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		self::put_meta( $post_id, $context['elementor_settings'] );
		// Elementor writes the plain text of the page to post_content on every save. Put the text of the revision back.
		$post = get_post( $post_id );
		if ( ! $post || (string) $post->post_content !== $text['post_content'] ) {
			$saved = self::with_exact_text( $post_id, $text, static function () use ( $post_id, $text ) { return wp_update_post( wp_slash( array( 'ID' => $post_id ) + $text ), true ); } );
			if ( is_wp_error( $saved ) || ! $saved ) {
				return self::error( 'wpcmcp_revision_restore_failed', 'WordPress could not restore this revision.', 500 );
			}
		}
		return self::regenerate_css( $post_id );
	}

	public static function checkpoint_restore( $input = array() ) {
		$input         = is_array( $input ) ? $input : array();
		$checkpoint_id = isset( $input['checkpoint_id'] ) ? absint( $input['checkpoint_id'] ) : 0;
		$has_type      = isset( $input['resource_type'] );
		$has_id        = isset( $input['resource_id'] );
		$resource_type = $has_type ? sanitize_key( (string) $input['resource_type'] ) : '';
		$resource_id   = $has_id ? (string) $input['resource_id'] : '';
		if ( ! $has_type || ! $has_id ) {
			$detected = self::resolve_checkpoint_resource( $checkpoint_id );
			if ( ! $has_type && null !== $detected['resource_type'] ) {
				$resource_type = sanitize_key( $detected['resource_type'] );
			}
			if ( ! $has_id && null !== $detected['resource_id'] ) {
				$resource_id = $detected['resource_id'];
			}
		}
		$target        = null;
		$restorer      = null;
		$info          = array();

		// The guard saves the present state first and then removes the oldest checkpoint, which may be the one to restore.
		$keep = static function ( $delete, $post ) use ( $checkpoint_id ) { return is_object( $post ) && (int) $post->ID === $checkpoint_id ? false : $delete; };
		add_filter( 'pre_delete_post', $keep, PHP_INT_MAX, 2 );
		try {
			$result = WPCMCP_Guard::run_write(
				array(
					'ability'       => 'checkpoint-restore',
					'operation'     => 'restore_checkpoint',
					'resource_type' => $resource_type,
					'resource_id'   => $resource_id,
					'input'         => $input,
					'read'          => static function () use ( $checkpoint_id, $resource_type, $resource_id, &$target, &$restorer ) {
						if ( null === $target ) {
							$found = self::load_target_checkpoint( $checkpoint_id, $resource_type, $resource_id );
							if ( is_wp_error( $found ) ) {
								return $found;
							}
							$restorer = self::restorer( $resource_type );
							if ( is_wp_error( $restorer ) ) {
								return $restorer;
							}
							$allowed = self::check_target( $resource_type, $found );
							if ( is_wp_error( $allowed ) ) {
								return $allowed;
							}
							$target = $found;
						}
						if ( 'content' === $resource_type ) {
							return self::read_content( $target['id'], isset( $target['state']['revision_meta'] ) );
						}
						return self::call_restorer( $restorer, 'read', array( $target['id'] ) );
					},
					'apply'         => static function () use ( &$target, &$restorer, &$info ) {
						$restored = self::call_restorer( $restorer, 'restore', array( $target['id'], $target['state'] ) );
						if ( is_array( $restored ) ) {
							// Facts for the client, such as the new IDs of menu items.
							$info     = $restored;
							$restored = true;
						}
						return $restored;
					},
					'verify'        => static function ( $after, $before ) use ( &$restorer, &$target ) {
						// A restorer that leaves some fields as they are now, such as the status, compares them with $before.
						if ( isset( $restorer['verify'] ) ) {
							return is_callable( $restorer['verify'] ) && true === self::call_restorer( $restorer, 'verify', array( $after, $target['state'], $before ) );
						}
						return true === self::call_restorer( $restorer, 'same', array( $after, $target['state'] ) );
					},
					'restore'       => static function ( $before ) use ( &$restorer, &$target ) { return self::call_restorer( $restorer, 'restore', array( $target['id'], $before ) ); },
					'same'          => static function ( $now, $before ) use ( &$restorer ) { return true === self::call_restorer( $restorer, 'same', array( $now, $before ) ); },
				)
			);
		} finally {
			remove_filter( 'pre_delete_post', $keep, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$not_restored = isset( self::CHECKPOINT_NOT_RESTORED[ $resource_type ] ) ? self::CHECKPOINT_NOT_RESTORED[ $resource_type ] : array();
		if ( 'content' === $resource_type && self::is_elementor_state( $result['before'] ) && ! self::is_elementor_state( $target['state'] ) ) {
			$not_restored[] = 'Elementor data';
		}
		$result = self::without_raw_data( $result, $resource_type, $restorer );
		$result['restored_checkpoint_id'] = $checkpoint_id;
		$result['resource_type']          = $resource_type;
		$result['resource_id']            = $resource_id;
		// A restorer reports these two itself. They have their own fields in the answer.
		$css = isset( $info['css_regenerated'] ) && true === $info['css_regenerated'];
		if ( isset( $info['cache_purge_suggested'] ) && 'all' === $info['cache_purge_suggested'] ) {
			$result['cache_purge_suggested'] = 'all';
		}
		unset( $info['css_regenerated'], $info['cache_purge_suggested'] );
		$result['css_regenerated']        = ! $result['dry_run'] && ( $css || in_array( $resource_type, array( 'elementor', 'elementor_document' ), true ) || ( 'content' === $resource_type && self::is_elementor_state( $target['state'] ) ) );
		$result['not_restored']           = $not_restored;
		$result['restore_info']           = $info;
		return $result;
	}

	/* The permissions that the write tools ask for the same change, before anything is read or written. */
	private static function check_target( $resource_type, $target ) {
		if ( 'menu' === $resource_type ) {
			return current_user_can( 'wpcmcp_manage_menus' ) ? true : self::error( 'wpcmcp_forbidden', 'You cannot restore this menu.', 403 );
		}
		if ( ! in_array( $resource_type, array( 'content', 'page' ), true ) ) {
			return true; // The read of the restorer checks the object.
		}
		$post = get_post( $target['id'] );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return true; // The read that follows answers "not found" or "forbidden".
		}
		$state  = self::is_wrapped( $target['state'] ) ? $target['state']['content_state'] : $target['state'];
		$status = (string) $state['status'];
		if ( $status === $post->post_status ) {
			return true;
		}
		if ( in_array( 'trash', array( $status, $post->post_status ), true ) && ! current_user_can( 'delete_post', $post->ID ) ) {
			return self::error( 'wpcmcp_content_delete_forbidden', 'You cannot move this content to or from Trash.', 403 );
		}
		if ( $status !== $post->post_status && in_array( $status, self::PUBLIC_STATUSES, true ) ) {
			$object = get_post_type_object( (string) $post->post_type );
			$cap    = is_object( $object ) && isset( $object->cap->publish_posts ) ? (string) $object->cap->publish_posts : '';
			if ( '' === $cap || ! current_user_can( $cap ) ) {
				return self::error( 'wpcmcp_publish_forbidden', 'You cannot publish this content type.', 403 );
			}
		}
		// WordPress clears the password of private content, and no checkpoint holds it, so this could not be undone.
		if ( 'private' === $status && '' !== (string) $post->post_password ) {
			return self::error( 'wpcmcp_checkpoint_removes_password', 'This checkpoint makes the content private, which removes its password. Remove the password first, or use content-set-status.', 409 );
		}
		return true;
	}

	private static function revision_context( $post_id, $revision_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return self::error( 'wpcmcp_revision_parent_not_found', 'The content for this revision no longer exists.', 404 );
		}
		if ( ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return self::error( 'wpcmcp_content_not_found', 'Content not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot restore this content.', 403 );
		}
		$revision = $revision_id ? get_post( $revision_id ) : null;
		if ( ! $revision || 'revision' !== $revision->post_type || (int) $revision->post_parent !== $post_id || ! wp_revisions_enabled( $post ) ) {
			return self::error( 'wpcmcp_revision_not_found', 'Revision not found for this content.', 404 );
		}

		if ( 'trash' === $post->post_status ) {
			return self::error( 'wpcmcp_content_trashed', 'This content is in Trash. Restore it first.', 409 );
		}

		$elementor = metadata_exists( 'post', $post_id, self::ELEMENTOR_META );
		$stored    = metadata_exists( 'post', $revision_id, self::ELEMENTOR_META );
		$elements  = null;
		$settings  = null;
		if ( $elementor && ! $stored ) {
			return self::error( 'wpcmcp_revision_elementor_data_missing', 'This Elementor revision does not contain document settings.', 409 );
		}
		if ( ! $elementor && $stored ) {
			return self::error( 'wpcmcp_revision_elementor_mismatch', 'This revision was built with Elementor, but the content is not now.', 409 );
		}
		if ( $elementor ) {
			$raw      = get_post_meta( $revision_id, self::ELEMENTOR_META, true );
			$elements = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( ! is_array( $elements ) ) {
				return self::error( 'wpcmcp_revision_elementor_data_corrupt', 'The Elementor revision data is invalid.', 500 );
			}
			// Page settings that the revision does not have were not there. The other two keys are only replaced.
			$settings = self::elementor_settings( $revision_id );
			$now      = self::elementor_settings( $post_id );
			foreach ( array( '_elementor_edit_mode', '_elementor_template_type' ) as $key ) {
				$settings[ $key ] = null === $settings[ $key ] ? $now[ $key ] : $settings[ $key ];
			}
		}
		$meta = self::revision_meta( $post->post_type, $revision_id );
		return array(
			'text'               => array( 'title' => (string) $revision->post_title, 'content' => (string) $revision->post_content, 'excerpt' => (string) $revision->post_excerpt ),
			'elementor_data'     => $elements,
			'elementor_settings' => $settings,
			// Null when neither side has revisioned meta. The state then stays the one that content-get returns.
			'revision_meta'      => array_filter( $meta ) || array_filter( self::revision_meta( $post->post_type, $post_id ) ) ? $meta : null,
		);
	}

	/* Meta that WordPress keeps with revisions (since 6.4), such as footnotes: key => list of values. */
	private static function revision_meta( $post_type, $post_id ) {
		$out = array();
		foreach ( function_exists( 'wp_post_revision_meta_keys' ) ? (array) wp_post_revision_meta_keys( $post_type ) : array() as $key ) {
			$out[ (string) $key ] = metadata_exists( 'post', $post_id, $key ) ? array_values( (array) get_post_meta( $post_id, $key, false ) ) : array();
		}
		return $out;
	}

	/* Null marks a key that is not there. */
	private static function elementor_settings( $post_id ) {
		$out = array();
		foreach ( self::ELEMENTOR_SETTINGS as $key ) {
			$out[ $key ] = metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
		}
		return $out;
	}

	private static function put_meta( $post_id, $values ) {
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
	}

	/* content_state(), and around it what else a restore changes: Elementor data and revisioned meta, when there is any. */
	private static function read_content( $post_id, $with_meta = false ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return self::error( 'wpcmcp_content_not_found', 'Content not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot access this content.', 403 );
		}
		$state = WPCMCP_Content_Read::content_state( $post );
		$extra = array();
		if ( metadata_exists( 'post', $post_id, self::ELEMENTOR_META ) ) {
			$elements = WPCMCP_Elementor_Support::get_raw_data( $post_id );
			if ( is_wp_error( $elements ) ) {
				return $elements;
			}
			$extra = array( 'elementor_data' => $elements, 'elementor_settings' => self::elementor_settings( $post_id ) );
		}
		$meta = self::revision_meta( $post->post_type, $post_id );
		if ( $with_meta || array_filter( $meta ) ) {
			$extra['revision_meta'] = $meta;
		}
		return $extra ? array( 'content_state' => $state ) + $extra : $state;
	}

	private static function restore_content( $post_id, $state ) {
		$content = self::is_wrapped( $state ) ? $state['content_state'] : $state;
		if ( ! is_array( $content ) ) {
			return self::error( 'wpcmcp_content_rollback_failed', 'The content state could not be restored.', 500 );
		}
		$elementor = self::is_elementor_state( $state );
		$problem   = null;
		if ( $elementor ) {
			// Before the content: this save writes to post_content too.
			$saved   = self::save_elementor( $post_id, $state['elementor_data'], true );
			$problem = is_wp_error( $saved ) ? $saved : null;
			self::put_meta( $post_id, isset( $state['elementor_settings'] ) ? $state['elementor_settings'] : array() );
		}
		$restored = WPCMCP_Content_Write::restore_state( $post_id, $content );
		$problem  = null === $problem && is_wp_error( $restored ) ? $restored : $problem;
		foreach ( isset( $state['revision_meta'] ) ? $state['revision_meta'] : array() as $key => $values ) {
			delete_post_meta( $post_id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
		if ( null !== $problem ) {
			return $problem;
		}
		return $elementor ? self::regenerate_css( $post_id ) : true;
	}

	/* $before can be the plain state of another tool. Then only its fields are compared. */
	private static function same_content( $now, $before ) {
		$now_content    = self::is_wrapped( $now ) ? $now['content_state'] : $now;
		$before_content = self::is_wrapped( $before ) ? $before['content_state'] : $before;
		if ( ! WPCMCP_Content_Write::same_state( $now_content, $before_content ) ) {
			return false;
		}
		foreach ( array( 'elementor_data', 'elementor_settings', 'revision_meta' ) as $key ) {
			if ( self::is_wrapped( $before ) && isset( $before[ $key ] ) && ( ! isset( $now[ $key ] ) || ! self::equal( $now[ $key ], $before[ $key ] ) ) ) {
				return false;
			}
		}
		return true;
	}

	/* The order of keys means nothing. */
	private static function equal( $a, $b ) {
		return WPCMCP_Guard::state_hash( $a ) === WPCMCP_Guard::state_hash( $b );
	}

	private static function featured_media( $state ) {
		$content = self::is_wrapped( $state ) ? $state['content_state'] : $state;
		return isset( $content['featured_media_id'] ) ? (int) $content['featured_media_id'] : 0;
	}

	/* Elementor settings can hold keys and passwords, and are long. Custom restorers use their public callback or a hash. */
	private static function without_raw_data( $result, $resource_type, $restorer = null ) {
		foreach ( array( 'before', 'after' ) as $side ) {
			$state = $result[ $side ];
			if ( is_array( $restorer ) && array_key_exists( 'public', $restorer ) && null !== $restorer['public'] ) {
				$public = null;
				if ( is_callable( $restorer['public'] ) ) {
					try {
						$public = call_user_func( $restorer['public'], $state );
					} catch ( Throwable $error ) {
						$public = null;
					}
				}
				$result[ $side ] = is_array( $public ) ? $public : array( 'state_hash' => WPCMCP_Guard::state_hash( $state ) );
			} elseif ( 'elementor' === $resource_type ) {
				$result[ $side ] = array( 'elementor_hash' => WPCMCP_Guard::state_hash( $state ) );
			} elseif ( 'content' === $resource_type && self::is_wrapped( $state ) ) {
				$out = $state['content_state'];
				if ( self::is_elementor_state( $state ) ) {
					$out['elementor_hash'] = WPCMCP_Guard::state_hash( array( $state['elementor_data'], $state['elementor_settings'] ) );
				}
				if ( isset( $state['revision_meta'] ) ) {
					$out['revision_meta_hash'] = WPCMCP_Guard::state_hash( $state['revision_meta'] );
				}
				$result[ $side ] = $out;
			} elseif ( ! in_array( $resource_type, self::BUILTIN_PUBLIC_TYPES, true ) ) {
				$result[ $side ] = array( 'state_hash' => WPCMCP_Guard::state_hash( $state ) );
			}
		}
		return $result;
	}

	/**
	 * Saves text that is already stored in this site as it is. Without this, WordPress filters it again for a user without
	 * unfiltered_html, and refuses an item without any text. Text from the client must never go in here.
	 */
	private static function with_exact_text( $post_id, $text, $save ) {
		$filter = static function ( $data, $postarr ) use ( $post_id, $text ) {
			return isset( $postarr['ID'] ) && (int) $postarr['ID'] === $post_id ? array_merge( $data, wp_slash( $text ) ) : $data;
		};
		$allow_empty = static function () { return false; };
		add_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
		try {
			return $save();
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
		}
	}

	/* Runs a change that is not about the text, so WordPress must not filter the text on the way. */
	private static function keep_text( $post_id, $change ) {
		$post = get_post( $post_id );
		return $post ? self::with_exact_text( $post_id, array( 'post_title' => (string) $post->post_title, 'post_content' => (string) $post->post_content, 'post_excerpt' => (string) $post->post_excerpt ), $change ) : $change();
	}

	private static function read_page( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || 'page' !== $post->post_type ) {
			return self::error( 'wpcmcp_content_not_found', 'Page not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot access this page.', 403 );
		}
		return WPCMCP_Content_Checkpoint::page_state( $post );
	}

	private static function restore_page( $post_id, $state ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || 'page' !== $post->post_type || ! is_array( $state ) || empty( $state['status'] ) ) {
			return self::error( 'wpcmcp_content_checkpoint_target_missing', 'The page for this checkpoint is unavailable.', 404 );
		}
		$previous_status = (string) $state['status'];
		if ( 'trash' === $previous_status && 'trash' !== $post->post_status ) {
			if ( ! defined( 'EMPTY_TRASH_DAYS' ) || 0 === (int) EMPTY_TRASH_DAYS ) {
				return self::error( 'wpcmcp_content_checkpoint_restore_unsafe', 'The page checkpoint cannot be restored while WordPress Trash is disabled.', 409 );
			}
			$trashed = wp_trash_post( $post_id );
			if ( ! $trashed || is_wp_error( $trashed ) ) {
				return self::error( 'wpcmcp_content_checkpoint_restore_failed', 'The page could not be returned to its checkpoint status.', 500 );
			}
		} elseif ( 'trash' !== $previous_status && 'trash' === $post->post_status ) {
			$untrashed = wp_untrash_post( $post_id );
			if ( ! $untrashed || is_wp_error( $untrashed ) ) {
				return self::error( 'wpcmcp_content_checkpoint_restore_failed', 'The page could not be restored before checkpoint rollback.', 500 );
			}
		}
		$post = get_post( $post_id );
		if ( ! $post || $previous_status !== $post->post_status ) {
			$updated = wp_update_post( array( 'ID' => $post_id, 'post_status' => $previous_status ), true );
			if ( is_wp_error( $updated ) || ! $updated ) {
				return self::error( 'wpcmcp_content_checkpoint_restore_failed', 'The page checkpoint could not be restored.', 500 );
			}
		}
		if ( ! self::set_meta( $post_id, '_wp_trash_meta_status', ! empty( $state['trash_meta_status_exists'] ), isset( $state['trash_meta_status'] ) ? $state['trash_meta_status'] : '' ) || ! self::set_meta( $post_id, '_wp_trash_meta_time', ! empty( $state['trash_meta_time_exists'] ), isset( $state['trash_meta_time'] ) ? $state['trash_meta_time'] : '' ) ) {
			return self::error( 'wpcmcp_content_checkpoint_restore_failed', 'The page Trash metadata checkpoint could not be restored.', 500 );
		}
		return true;
	}

	private static function same_page( $now, $before ) {
		if ( ! is_array( $now ) || ! is_array( $before ) ) {
			return false;
		}
		unset( $now['modified_gmt'], $before['modified_gmt'] );
		return $now === $before;
	}

	private static function read_media( $media_id ) {
		$post = $media_id ? get_post( $media_id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return self::error( 'wpcmcp_content_not_found', 'Media not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $media_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot access this media item.', 403 );
		}
		return WPCMCP_Content_Checkpoint::media_state( $media_id );
	}

	private static function restore_media( $media_id, $state ) {
		$post = $media_id ? get_post( $media_id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type || ! is_array( $state ) || ! array_key_exists( 'alt_text', $state ) ) {
			return self::error( 'wpcmcp_content_checkpoint_target_missing', 'The media item for this checkpoint is unavailable.', 404 );
		}
		$exists = ! empty( $state['alt_text_exists'] );
		if ( $exists ) {
			update_post_meta( $media_id, '_wp_attachment_image_alt', wp_slash( (string) $state['alt_text'] ) );
		} else {
			delete_post_meta( $media_id, '_wp_attachment_image_alt' );
		}
		$touch = wp_update_post( array( 'ID' => $media_id, 'post_modified' => current_time( 'mysql' ), 'post_modified_gmt' => current_time( 'mysql', true ) ), true );
		if ( is_wp_error( $touch ) || ! $touch || metadata_exists( 'post', $media_id, '_wp_attachment_image_alt' ) !== $exists || (string) get_post_meta( $media_id, '_wp_attachment_image_alt', true ) !== (string) $state['alt_text'] ) {
			return self::error( 'wpcmcp_content_checkpoint_restore_failed', 'The media alt text checkpoint could not be restored.', 500 );
		}
		return true;
	}

	private static function same_media( $now, $before ) {
		if ( ! is_array( $now ) || ! is_array( $before ) ) {
			return false;
		}
		unset( $now['modified_gmt'], $before['modified_gmt'] );
		return $now === $before;
	}

	private static function read_elementor( $page_id ) {
		$page = $page_id ? get_post( $page_id ) : null;
		if ( ! $page || ! in_array( (string) $page->post_type, array( 'page', 'elementor_library' ), true ) ) {
			return self::error( 'wpcmcp_content_not_found', 'Elementor page not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $page_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot access this Elementor page.', 403 );
		}
		return WPCMCP_Elementor_Support::get_raw_data( $page_id );
	}

	private static function restore_elementor( $page_id, $state ) {
		if ( ! is_array( $state ) ) {
			return self::error( 'wpcmcp_checkpoint_corrupt', 'The Elementor checkpoint data is invalid.', 500 );
		}
		return self::save_elementor( $page_id, $state, true );
	}

	/* The elements were stored on this site before, so they go back unchanged. $restoring is for a checkpoint: it is written whole
	 * even when a hook of another plugin throws after Elementor stored its filtered copy. */
	private static function save_elementor( $page_id, $elements, $restoring = false ) {
		if ( ! is_array( $elements ) ) {
			return self::error( 'wpcmcp_revision_elementor_data_corrupt', 'The Elementor revision data is invalid.', 500 );
		}
		return WPCMCP_Elementor_Support::save_exact( $page_id, $elements, $restoring );
	}

	private static function regenerate_css( $page_id ) {
		if ( ! class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			return self::error( 'wpcmcp_elementor_css_unavailable', 'The Elementor CSS generator is unavailable.', 503 );
		}
		try {
			\Elementor\Core\Files\CSS\Post::create( $page_id )->update();
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_css_failed', 'Elementor page CSS could not be regenerated.', 500 );
		}
		return true;
	}

	/* Read resource_type and resource_id from a checkpoint record when omitted by the caller. Never exposes data before permission checks run. */
	private static function resolve_checkpoint_resource( $checkpoint_id ) {
		$empty      = array( 'resource_type' => null, 'resource_id' => null );
		$checkpoint = $checkpoint_id > 0 ? get_post( $checkpoint_id ) : null;
		if ( ! $checkpoint || 'private' !== $checkpoint->post_status ) {
			return $empty;
		}
		if ( WPCMCP_State_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$raw     = get_post_meta( $checkpoint_id, WPCMCP_State_Checkpoint::META_KEY, true );
			$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || ! isset( $payload['resource_type'], $payload['resource_id'] ) || ! is_scalar( $payload['resource_type'] ) || ! is_scalar( $payload['resource_id'] ) ) {
				return $empty;
			}
			return array( 'resource_type' => (string) $payload['resource_type'], 'resource_id' => (string) $payload['resource_id'] );
		}
		if ( WPCMCP_Content_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$stored_type = (string) get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_type', true );
			$stored_id   = (int) get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_id', true );
			return '' !== $stored_type && $stored_id > 0 ? array( 'resource_type' => $stored_type, 'resource_id' => (string) $stored_id ) : $empty;
		}
		if ( WPCMCP_Elementor_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$stored_id = (int) get_post_meta( $checkpoint_id, '_wpcmcp_page_id', true );
			return $stored_id > 0 ? array( 'resource_type' => 'elementor', 'resource_id' => (string) $stored_id ) : $empty;
		}
		return $empty;
	}

	private static function load_target_checkpoint( $checkpoint_id, $resource_type, $resource_id ) {
		$known = in_array( $resource_type, array( 'content', 'menu', 'page', 'media', 'elementor' ), true );
		if ( $known && 1 !== preg_match( '/\A[1-9][0-9]*\z/', $resource_id ) ) {
			return self::error( 'wpcmcp_checkpoint_resource_invalid', 'resource_id must be the ID as a plain number.', 400 );
		}
		$id         = 1 === preg_match( '/\A[1-9][0-9]*\z/', $resource_id ) ? (int) $resource_id : $resource_id;
		$checkpoint = $checkpoint_id ? get_post( $checkpoint_id ) : null;
		if ( ! $checkpoint || 'private' !== $checkpoint->post_status ) {
			return self::error( 'wpcmcp_checkpoint_not_found', 'Checkpoint not found.', 404 );
		}
		if ( WPCMCP_State_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$raw     = get_post_meta( $checkpoint_id, WPCMCP_State_Checkpoint::META_KEY, true );
			$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || ! isset( $payload['resource_type'], $payload['resource_id'], $payload['state'] ) || ! is_array( $payload['state'] ) ) {
				return self::error( 'wpcmcp_state_checkpoint_corrupt', 'The state checkpoint is corrupt.', 500 );
			}
			$state = WPCMCP_State_Checkpoint::load( $checkpoint_id, $resource_type, $resource_id );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			if ( 'external' === $resource_type ) {
				return self::error( 'wpcmcp_external_checkpoint_unsupported', 'External bridge checkpoints cannot be restored because their original arguments are not stored.', 409 );
			}
			if ( 'content' === $resource_type && ! self::is_content_state( self::is_wrapped( $state ) ? $state['content_state'] : $state ) ) {
				return self::error( 'wpcmcp_checkpoint_not_restorable', 'This content checkpoint does not contain a restorable content state.', 409 );
			}
			if ( 'content' === $resource_type ) {
				$content_state = self::is_wrapped( $state ) ? $state['content_state'] : $state;
				if ( (int) $content_state['id'] !== absint( $resource_id ) ) {
					return self::error( 'wpcmcp_state_checkpoint_mismatch', 'The state checkpoint does not match this resource.', 409 );
				}
			}
			if ( 'menu' === $resource_type && ( ! isset( $state['menu'], $state['items'] ) || ! is_array( $state['menu'] ) || ! is_array( $state['items'] ) ) ) {
				return self::error( 'wpcmcp_checkpoint_not_restorable', 'This menu checkpoint does not contain a restorable menu state.', 409 );
			}
			if ( 'menu' === $resource_type && (int) $state['menu']['id'] !== absint( $resource_id ) ) {
				return self::error( 'wpcmcp_state_checkpoint_mismatch', 'The state checkpoint does not match this resource.', 409 );
			}
			if ( 'page' === $resource_type && empty( $state['status'] ) ) {
				return self::error( 'wpcmcp_checkpoint_not_restorable', 'This page checkpoint does not contain a restorable state.', 409 );
			}
			return array( 'state' => $state, 'id' => $id );
		}

		if ( WPCMCP_Content_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$stored_type = (string) get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_type', true );
			$stored_id   = (int) get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_id', true );
			if ( $resource_type !== $stored_type || (string) absint( $resource_id ) !== (string) $stored_id ) {
				return self::error( 'wpcmcp_content_checkpoint_mismatch', 'Content checkpoint resource mismatch.', 409 );
			}
			$raw     = get_post_meta( $checkpoint_id, '_wpcmcp_content_snapshot', true );
			$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || empty( $payload['state'] ) || ! is_array( $payload['state'] ) ) {
				return self::error( 'wpcmcp_content_checkpoint_corrupt', 'Content checkpoint verification failed.', 500 );
			}
			if ( ! isset( $payload['resource_type'], $payload['resource_id'] ) || (string) $payload['resource_type'] !== $stored_type || absint( $payload['resource_id'] ) !== $stored_id ) {
				return self::error( 'wpcmcp_content_checkpoint_corrupt', 'Content checkpoint verification failed.', 500 );
			}
			if ( ! in_array( $resource_type, array( 'page', 'media' ), true ) ) {
				return self::error( 'wpcmcp_checkpoint_type_unsupported', 'This content checkpoint resource type cannot be restored.', 409 );
			}
			if ( 'page' === $resource_type && empty( $payload['state']['status'] ) ) {
				return self::error( 'wpcmcp_content_checkpoint_corrupt', 'Content checkpoint verification failed.', 500 );
			}
			return array( 'state' => $payload['state'], 'id' => $id );
		}

		if ( WPCMCP_Elementor_Checkpoint::POST_TYPE === $checkpoint->post_type ) {
			$stored_id = (int) get_post_meta( $checkpoint_id, '_wpcmcp_page_id', true );
			if ( 'elementor' !== $resource_type || (string) absint( $resource_id ) !== (string) $stored_id ) {
				return self::error( 'wpcmcp_checkpoint_resource_mismatch', 'The Elementor checkpoint does not match this resource.', 409 );
			}
			$raw     = get_post_meta( $checkpoint_id, '_wpcmcp_snapshot', true );
			$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || empty( $payload['page_id'] ) || ! isset( $payload['elements'] ) || ! is_array( $payload['elements'] ) ) {
				return self::error( 'wpcmcp_checkpoint_corrupt', 'Elementor checkpoint data is invalid.', 500 );
			}
			if ( absint( $payload['page_id'] ) !== $stored_id ) {
				return self::error( 'wpcmcp_checkpoint_corrupt', 'Elementor checkpoint data is invalid.', 500 );
			}
			return array( 'state' => $payload['elements'], 'id' => $id );
		}
		return self::error( 'wpcmcp_checkpoint_type_unsupported', 'This checkpoint type cannot be restored.', 409 );
	}

	private static function restorer( $resource_type ) {
		$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
		if ( ! is_array( $restorers ) || ! isset( $restorers[ $resource_type ] ) || ! is_array( $restorers[ $resource_type ] ) ) {
			return self::error( 'wpcmcp_checkpoint_restorer_missing', 'No checkpoint restorer is registered for this resource type.', 409 );
		}
		foreach ( array( 'read', 'restore', 'same' ) as $key ) {
			if ( ! isset( $restorers[ $resource_type ][ $key ] ) || ! is_callable( $restorers[ $resource_type ][ $key ] ) ) {
				return self::error( 'wpcmcp_checkpoint_restorer_missing', 'The checkpoint restorer is incomplete.', 409 );
			}
		}
		return $restorers[ $resource_type ];
	}

	private static function call_restorer( $restorer, $method, $arguments ) {
		try {
			$result = call_user_func_array( $restorer[ $method ], $arguments );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_checkpoint_restore_failed', 'The checkpoint could not be restored.', 500 );
		}
		return $result;
	}

	/* Every field that content_state() has. A missing one would be restored as empty. */
	private static function is_content_state( $state ) {
		foreach ( array( 'id', 'post_type', 'title', 'content', 'excerpt', 'slug', 'status', 'date_gmt', 'parent_id', 'template', 'featured_media_id', 'terms' ) as $key ) {
			if ( ! is_array( $state ) || ! isset( $state[ $key ] ) ) {
				return false;
			}
		}
		return is_array( $state['terms'] ) && '' !== $state['status'];
	}

	private static function is_wrapped( $state ) {
		return is_array( $state ) && isset( $state['content_state'] ) && is_array( $state['content_state'] );
	}

	private static function is_elementor_state( $state ) {
		return self::is_wrapped( $state ) && isset( $state['elementor_data'] ) && is_array( $state['elementor_data'] );
	}

	private static function result_schema( $extra, $required_extra ) {
		$properties = array_merge(
			array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'before'           => array( 'type' => array( 'object', 'array' ), 'additionalProperties' => true ),
				'after'            => array( 'type' => array( 'object', 'array' ), 'additionalProperties' => true ),
			),
			$extra
		);
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_merge( array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after' ), $required_extra ),
			'additionalProperties' => false,
		);
	}

	private static function set_meta( $post_id, $key, $exists, $value ) {
		if ( $exists ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
		return metadata_exists( 'post', $post_id, $key ) === $exists && ( ! $exists || get_post_meta( $post_id, $key, true ) === $value );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => (int) $status ) );
	}
}
