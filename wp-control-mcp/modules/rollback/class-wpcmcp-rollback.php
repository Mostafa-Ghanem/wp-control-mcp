<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Rollback {
	const ELEMENTOR_META = '_elementor_data';
	const NOT_RESTORED   = array( 'terms', 'thumbnail', 'SEO meta', 'comments' );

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
				'description'   => 'Restore a stored content, menu, page, media or Elementor checkpoint. Give the resource_type and resource_id recorded by the checkpoint, call with dry_run first, and use its state_hash. The current state is checkpointed first so this restore can be undone. External bridge checkpoints are refused because their original arguments are not stored.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'checkpoint_restore' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'checkpoint_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The ID returned by a write or checkpoint creation.' ),
						'resource_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'description' => 'The checkpoint resource type, such as content, menu, page, media or elementor.' ),
						'resource_id'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'The exact resource ID stored with this checkpoint.' ),
					),
					array( 'checkpoint_id', 'resource_type', 'resource_id' )
				),
				'output_schema' => self::result_schema(
					array(
						'restored_checkpoint_id' => array( 'type' => 'integer' ),
						'resource_type'          => array( 'type' => 'string' ),
						'resource_id'            => array( 'type' => 'string' ),
						'css_regenerated'        => array( 'type' => 'boolean' ),
					),
					array( 'restored_checkpoint_id', 'resource_type', 'resource_id', 'css_regenerated' )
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
			'restore' => static function ( $id, $state ) { return self::restore_page( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_page( $now, $state ); },
		);
		$restorers['media'] = array(
			'read'    => static function ( $id ) { return self::read_media( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::restore_media( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_media( $now, $state ); },
		);
		$restorers['elementor'] = array(
			'read'    => static function ( $id ) { return self::read_elementor( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::restore_elementor( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return is_array( $now ) && is_array( $state ) && $now === $state; },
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
					$context = self::revision_context( $post_id, $revision_id );
					if ( is_wp_error( $context ) ) {
						return $context;
					}
					return self::read_content( $post_id );
				},
				'apply'         => static function () use ( $post_id, $revision_id, &$context ) {
					$parent = get_post( $post_id );
					if ( ! $parent ) {
						return self::error( 'wpcmcp_revision_parent_not_found', 'The content for this revision no longer exists.', 404 );
					}
					$restored = wp_restore_post_revision( $revision_id );
					if ( is_wp_error( $restored ) || (int) $restored !== $post_id ) {
						return self::error( 'wpcmcp_revision_restore_failed', 'WordPress could not restore this revision.', 500 );
					}
					if ( $context['elementor'] ) {
						$saved = self::save_elementor( $post_id, $context['elements'] );
						if ( is_wp_error( $saved ) ) {
							return $saved;
						}
						$css = self::regenerate_css( $post_id );
						if ( is_wp_error( $css ) ) {
							return $css;
						}
					}
					return true;
				},
				'verify'        => static function ( $after ) use ( &$context ) {
					$post = get_post( $context['post_id'] );
					if ( ! $post || (string) $post->post_title !== (string) $context['revision']->post_title || (string) $post->post_content !== (string) $context['revision']->post_content || (string) $post->post_excerpt !== (string) $context['revision']->post_excerpt ) {
						return false;
					}
					if ( $context['elementor'] ) {
						return self::is_elementor_state( $after ) && $after['elementor_data'] === $context['elements'];
					}
					return is_array( $after );
				},
				'restore'       => static function ( $before ) use ( $post_id ) { return self::restore_content( $post_id, $before ); },
				'same'          => static function ( $now, $before ) { return self::same_content( $now, $before ); },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['post_id']            = $post_id;
		$result['revision_id']        = $revision_id;
		$result['elementor_restored'] = $context['elementor'] && ! $result['dry_run'];
		$result['css_regenerated']   = $context['elementor'] && ! $result['dry_run'];
		$result['not_restored']      = self::NOT_RESTORED;
		return $result;
	}

	public static function checkpoint_restore( $input = array() ) {
		$input        = is_array( $input ) ? $input : array();
		$checkpoint_id = isset( $input['checkpoint_id'] ) ? absint( $input['checkpoint_id'] ) : 0;
		$resource_type = isset( $input['resource_type'] ) ? sanitize_key( (string) $input['resource_type'] ) : '';
		$resource_id   = isset( $input['resource_id'] ) ? trim( (string) $input['resource_id'] ) : '';
		$target        = null;
		$restorer      = null;
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'checkpoint-restore',
				'operation'     => 'restore_checkpoint',
				'resource_type' => $resource_type,
				'resource_id'   => $resource_id,
				'input'         => $input,
				'read'          => static function () use ( $checkpoint_id, $resource_type, $resource_id, &$target, &$restorer ) {
					$target = self::load_target_checkpoint( $checkpoint_id, $resource_type, $resource_id );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					$restorer = self::restorer( $resource_type );
					if ( is_wp_error( $restorer ) ) {
						return $restorer;
					}
					return self::read_resource( $resource_type, $target['numeric_id'], $restorer );
				},
				'apply'         => static function () use ( &$target, $checkpoint_id, $resource_type, &$restorer ) {
					$id = $target['numeric_id'];
					if ( 'content-checkpoint' === $target['kind'] ) {
						return WPCMCP_Content_Checkpoint::restore( $checkpoint_id, $resource_type, $id );
					}
					if ( 'elementor-checkpoint' === $target['kind'] ) {
						$restored = WPCMCP_Elementor_Checkpoint::restore( $checkpoint_id );
						if ( is_wp_error( $restored ) ) {
							return $restored;
						}
						return self::regenerate_css( $id );
					}
					return self::call_restorer( $restorer, 'restore', array( $id, $target['state'] ) );
				},
				'verify'        => static function ( $after ) use ( &$restorer, &$target ) {
					return true === self::call_restorer( $restorer, 'same', array( $after, $target['state'] ) );
				},
				'restore'       => static function ( $before ) use ( &$restorer, &$target ) { return self::call_restorer( $restorer, 'restore', array( $target['numeric_id'], $before ) ); },
				'same'          => static function ( $now, $before ) use ( &$restorer ) { return true === self::call_restorer( $restorer, 'same', array( $now, $before ) ); },
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['restored_checkpoint_id'] = $checkpoint_id;
		$result['resource_type']          = $resource_type;
		$result['resource_id']            = $resource_id;
		$result['css_regenerated']        = ! $result['dry_run'] && ( 'elementor' === $resource_type || ( 'content' === $resource_type && self::is_elementor_state( $target['state'] ) ) );
		return $result;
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

		$elementor = metadata_exists( 'post', $post_id, self::ELEMENTOR_META );
		$elements  = array();
		if ( $elementor ) {
			if ( ! metadata_exists( 'post', $revision_id, self::ELEMENTOR_META ) ) {
				return self::error( 'wpcmcp_revision_elementor_data_missing', 'This Elementor revision does not contain document settings.', 409 );
			}
			$raw      = get_post_meta( $revision_id, self::ELEMENTOR_META, true );
			$elements = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $elements ) ) {
				return self::error( 'wpcmcp_revision_elementor_data_corrupt', 'The Elementor revision data is invalid.', 500 );
			}
		}
		return array( 'post_id' => $post_id, 'revision' => $revision, 'elementor' => $elementor, 'elements' => $elements );
	}

	private static function read_content( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return self::error( 'wpcmcp_content_not_found', 'Content not found.', 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot access this content.', 403 );
		}
		$state = WPCMCP_Content_Read::content_state( $post );
		if ( ! metadata_exists( 'post', $post_id, self::ELEMENTOR_META ) ) {
			return $state;
		}
		$elements = WPCMCP_Elementor_Support::get_raw_data( $post_id );
		if ( is_wp_error( $elements ) ) {
			return $elements;
		}
		return array( 'content_state' => $state, 'elementor_data' => $elements );
	}

	private static function restore_content( $post_id, $state ) {
		$elementor = self::is_elementor_state( $state );
		$content   = $elementor ? $state['content_state'] : $state;
		if ( ! is_array( $content ) ) {
			return self::error( 'wpcmcp_content_rollback_failed', 'The content state could not be restored.', 500 );
		}
		$restored = WPCMCP_Content_Write::restore_state( $post_id, $content );
		if ( is_wp_error( $restored ) ) {
			return $restored;
		}
		if ( $elementor ) {
			$saved = self::save_elementor( $post_id, $state['elementor_data'] );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			return self::regenerate_css( $post_id );
		}
		return true;
	}

	private static function same_content( $now, $before ) {
		$now_elementor    = self::is_elementor_state( $now );
		$before_elementor = self::is_elementor_state( $before );
		$now_content      = $now_elementor ? $now['content_state'] : $now;
		$before_content   = $before_elementor ? $before['content_state'] : $before;
		if ( ! WPCMCP_Content_Write::same_state( $now_content, $before_content ) ) {
			return false;
		}
		return ! $before_elementor || ( $now_elementor && $now['elementor_data'] === $before['elementor_data'] );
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
		if ( ! $page || 'page' !== $page->post_type ) {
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
		$saved = self::save_elementor( $page_id, $state );
		return is_wp_error( $saved ) ? $saved : self::regenerate_css( $page_id );
	}

	private static function save_elementor( $page_id, $elements ) {
		if ( ! is_array( $elements ) ) {
			return self::error( 'wpcmcp_revision_elementor_data_corrupt', 'The Elementor revision data is invalid.', 500 );
		}
		$document = WPCMCP_Elementor_Support::get_document( $page_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		try {
			$saved = $document->save( array( 'elements' => $elements ) );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_restore_failed', 'The Elementor document could not be restored.', 500 );
		}
		if ( ! $saved ) {
			return self::error( 'wpcmcp_elementor_restore_failed', 'Elementor did not confirm document restoration.', 500 );
		}
		return true;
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

	private static function load_target_checkpoint( $checkpoint_id, $resource_type, $resource_id ) {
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
			if ( ! in_array( $resource_type, array( 'content', 'menu', 'page', 'media', 'elementor' ), true ) ) {
				return self::error( 'wpcmcp_checkpoint_type_unsupported', 'This checkpoint resource type cannot be restored.', 409 );
			}
			if ( 'content' === $resource_type && ! self::is_content_state( $state ) && ! self::is_elementor_state( $state ) ) {
				return self::error( 'wpcmcp_checkpoint_not_restorable', 'This content checkpoint does not contain a restorable content state.', 409 );
			}
			if ( 'content' === $resource_type ) {
				$content_state = self::is_elementor_state( $state ) ? $state['content_state'] : $state;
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
			return array( 'kind' => 'state', 'state' => $state, 'numeric_id' => absint( $resource_id ) );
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
			return array( 'kind' => 'content-checkpoint', 'state' => $payload['state'], 'numeric_id' => absint( $resource_id ) );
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
			return array( 'kind' => 'elementor-checkpoint', 'state' => $payload['elements'], 'numeric_id' => absint( $resource_id ) );
		}
		return self::error( 'wpcmcp_checkpoint_type_unsupported', 'This checkpoint type cannot be restored.', 409 );
	}

	private static function read_resource( $resource_type, $id, $restorer ) {
		if ( 'menu' === $resource_type && ! current_user_can( 'wpcmcp_manage_menus' ) ) {
			return self::error( 'wpcmcp_forbidden', 'You cannot restore this menu.', 403 );
		}
		return self::call_restorer( $restorer, 'read', array( $id ) );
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

	private static function is_content_state( $state ) {
		return is_array( $state ) && isset( $state['id'], $state['post_type'], $state['title'], $state['content'], $state['excerpt'], $state['status'] );
	}

	private static function is_elementor_state( $state ) {
		return is_array( $state ) && isset( $state['content_state'], $state['elementor_data'] ) && is_array( $state['content_state'] ) && is_array( $state['elementor_data'] );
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
