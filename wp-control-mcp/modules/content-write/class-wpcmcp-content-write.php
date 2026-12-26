<?php

defined( 'ABSPATH' ) || exit;

/**
 * Guarded writes for posts and custom post types. Pages keep using their page abilities.
 *
 * The state is WPCMCP_Content_Read::content_state(). It leaves out some things a rollback needs (the local date, the
 * password, WordPress's own Trash notes). snapshot() keeps those in memory for one request; no checkpoint holds them.
 */
final class WPCMCP_Content_Write {
	const STATUSES        = array( 'draft', 'pending', 'private', 'publish', 'future' );
	const PUBLIC_STATUSES = array( 'publish', 'private', 'future' );
	/* resource_type of every checkpoint and audit entry here, whatever the post type is. */
	const RESOURCE_TYPE   = 'content';
	const NO_DATE         = '0000-00-00 00:00:00';
	const TEXT_COLUMNS    = array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' );
	const SNAPSHOT_META   = array( '_wp_page_template', '_thumbnail_id', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' );

	public static function abilities() {
		return array(
			array(
				'name'          => 'content-create',
				'label'         => 'Create Content',
				'description'   => 'Create a draft post or custom post. The status is always draft; use content-set-status to publish or schedule it. Start with dry_run to get the state hash for a confirmed write.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'create' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array_merge(
						array( 'post_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 20, 'description' => 'A name from post-type-list, except page.' ) ),
						self::content_fields(),
						array( 'title' => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Post title.' ) )
					),
					array( 'post_type', 'title' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'post', 'custom post type', 'draft', 'create' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'content-update',
				'label'         => 'Update Content',
				'description'   => 'Update editable title, content, excerpt, slug, parent, template, featured media and terms on a post or custom post. Fields left out stay as they are. Pages use page tools; Elementor content uses Elementor tools. Call content-get first for expected_state_hash.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'update' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array_merge( array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ), self::content_fields() ),
					array( 'post_id' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'post', 'custom post type', 'update', 'content' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'content-set-status',
				'label'         => 'Set Content Status',
				'description'   => 'Set an editable post or custom post to draft, pending, private, publish or future. Publish, private and future require the post type publish_posts capability; future requires a date. publish on an item dated in the future publishes it now. private removes a post password.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'set_status' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'status'  => array( 'type' => 'string', 'enum' => self::STATUSES ),
						'date'    => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Required for future, and only allowed there. Site timezone, YYYY-MM-DD HH:MM:SS, at least two minutes from now.' ),
					),
					array( 'post_id', 'status' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'post', 'status', 'publish', 'schedule' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'content-trash',
				'label'         => 'Move Content to Trash',
				'description'   => 'Move one editable non-page post or custom post to Trash. Requires delete_post, confirm and Trash enabled; it never permanently deletes content.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'trash' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					array( 'post_id' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'post', 'trash', 'delete' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
			array(
				'name'          => 'content-restore',
				'label'         => 'Restore Content from Trash',
				'description'   => 'Restore one editable non-page post or custom post from Trash. WordPress restores it as a draft unless the site changes that. Pages use page tools.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'restore' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
					array( 'post_id' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'post', 'restore', 'trash' ),
				'idempotent'    => false,
			),
		);
	}

	public static function create( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$post_type = isset( $input['post_type'] ) ? (string) $input['post_type'] : '';
		$object    = self::editable_type( $post_type );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		$create_cap = isset( $object->cap->create_posts ) ? (string) $object->cap->create_posts : '';
		if ( '' === $create_cap || ! current_user_can( $create_cap ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot create this content type.', 'wp-control-mcp' ), 403 );
		}
		$titles = self::stored_text( 'title', isset( $input['title'] ) ? $input['title'] : '', 0 );
		if ( '' === $titles[0] ) {
			return self::error( 'wpcmcp_title_required', __( 'The title is empty after WordPress cleans it.', 'wp-control-mcp' ), 400 );
		}
		$valid = self::validate_fields( $input, $post_type, 0 );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$created_id = 0;
		$result     = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'content-create',
				'operation'     => 'create',
				// Not RESOURCE_TYPE: this state is a list of IDs, which cannot be restored onto an item.
				'resource_type' => 'content-create',
				'resource_id'   => $post_type . ':' . hash( 'sha256', $titles[0] ),
				'input'         => $input,
				'read'          => static function () use ( $post_type, $titles ) { return self::matching_ids( $post_type, $titles ); },
				'apply'         => static function () use ( $input, $post_type, &$created_id ) {
					$id = wp_insert_post( wp_slash( array( 'post_type' => $post_type, 'post_status' => 'draft' ) + self::columns( $input ) ), true );
					if ( is_wp_error( $id ) || ! $id ) {
						return is_wp_error( $id ) ? $id : self::error( 'wpcmcp_content_create_failed', __( 'WordPress did not create the content.', 'wp-control-mcp' ), 500 );
					}
					$created_id = (int) $id;
					return self::apply_meta_and_terms( $created_id, $input );
				},
				'verify'        => static function ( $after, $before ) use ( &$created_id, $input, $post_type ) {
					$post = $created_id ? get_post( $created_id ) : null;
					if ( ! $post || $post_type !== $post->post_type || 'draft' !== $post->post_status || ! in_array( $created_id, $after, true ) || in_array( $created_id, $before, true ) ) {
						return false;
					}
					$state = WPCMCP_Content_Read::content_state( $post );
					return self::state_matches( $state, $state, $input );
				},
				'restore'       => static function () use ( &$created_id ) {
					// The only permanent delete here: the draft this same call made a moment ago.
					return ! $created_id || wp_delete_post( $created_id, true ) ? true : self::error( 'wpcmcp_content_rollback_failed', __( 'The new content could not be removed after the write failed.', 'wp-control-mcp' ), 500 );
				},
			)
		);
		return self::result( $result, $created_id, $input );
	}

	public static function update( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::load_editable_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post_id = (int) $post->ID;
		if ( array_key_exists( 'content', $input ) && metadata_exists( 'post', $post_id, '_elementor_data' ) ) {
			return self::error( 'wpcmcp_use_elementor_tools', __( 'Use Elementor tools to change content built with Elementor.', 'wp-control-mcp' ), 409 );
		}
		if ( 'trash' === $post->post_status ) {
			return self::error( 'wpcmcp_content_trashed', __( 'This content is in Trash. Restore it first.', 'wp-control-mcp' ), 409 );
		}
		if ( empty( $input['dry_run'] ) && ! array_intersect_key( $input, self::content_fields() ) ) {
			return self::error( 'wpcmcp_content_update_empty', __( 'Provide at least one content field to update.', 'wp-control-mcp' ), 400 );
		}
		$valid = self::validate_fields( $input, (string) $post->post_type, $post_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$result = self::run_post_write(
			'content-update',
			'update',
			$input,
			static function () use ( $post_id, $input ) {
				$columns = self::columns( $input );
				if ( $columns ) {
					$saved = self::save_post( $post_id, $columns, self::untouched_text( $post_id, $columns ) );
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
				}
				return self::apply_meta_and_terms( $post_id, $input );
			},
			static function ( $after, $before ) use ( $input ) { return self::state_matches( $after, $before, $input ); }
		);
		return self::result( $result, $post_id, $input );
	}

	public static function set_status( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::load_editable_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post_id = (int) $post->ID;
		$status  = isset( $input['status'] ) ? (string) $input['status'] : '';
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return self::error( 'wpcmcp_content_status_invalid', __( 'This status is not supported.', 'wp-control-mcp' ), 400 );
		}
		if ( in_array( $status, self::PUBLIC_STATUSES, true ) && ! self::may_publish( $post->post_type ) ) {
			return self::error( 'wpcmcp_publish_forbidden', __( 'You cannot publish this content type.', 'wp-control-mcp' ), 403 );
		}
		if ( 'trash' === $post->post_status ) {
			return self::error( 'wpcmcp_content_trashed', __( 'This content is in Trash. Restore it first.', 'wp-control-mcp' ), 409 );
		}
		$date_gmt = '';
		if ( 'future' === $status ) {
			$date_gmt = self::future_date_gmt( isset( $input['date'] ) ? $input['date'] : '' );
			if ( '' === $date_gmt ) {
				return self::error( 'wpcmcp_content_date_invalid', __( 'A future status requires date as YYYY-MM-DD HH:MM:SS in the site timezone, at least two minutes from now.', 'wp-control-mcp' ), 400 );
			}
		} elseif ( array_key_exists( 'date', $input ) ) {
			return self::error( 'wpcmcp_content_date_invalid', __( 'Only future status accepts a date.', 'wp-control-mcp' ), 400 );
		}
		$loses_password = 'private' === $status && '' !== (string) $post->post_password;

		$result = self::run_post_write(
			'content-set-status',
			'set_status',
			$input,
			static function ( $before ) use ( $post_id, $status, $input, $date_gmt ) {
				$columns = array( 'post_status' => $status );
				if ( 'future' === $status ) {
					// Without edit_date, wp_update_post() replaces the date of a draft that never had one with the present.
					$columns += array( 'post_date' => (string) $input['date'], 'post_date_gmt' => $date_gmt, 'edit_date' => true );
				} elseif ( 'publish' === $status && self::is_future( $before['date_gmt'] ) ) {
					// Otherwise WordPress turns publish back into future.
					$columns += array( 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true );
				}
				return self::save_post( $post_id, $columns, self::untouched_text( $post_id, $columns ) );
			},
			static function ( $after, $before ) use ( $status, $date_gmt ) {
				$expected           = $before;
				$expected['status'] = $status;
				if ( 'future' === $status ) {
					$expected['date_gmt'] = $date_gmt;
				} elseif ( in_array( $status, self::PUBLIC_STATUSES, true ) && ( ! self::date_is_set( $before['date_gmt'] ) || ( 'publish' === $status && self::is_future( $before['date_gmt'] ) ) ) ) {
					// WordPress dates an undated draft when it leaves draft.
					if ( ! self::date_is_set( $after['date_gmt'] ) || self::is_future( $after['date_gmt'] ) ) {
						return false;
					}
					$expected['date_gmt'] = $after['date_gmt'];
				}
				return self::state_matches( $after, $expected, array() );
			}
		);
		$result = self::result( $result, $post_id, array() );
		if ( ! is_wp_error( $result ) ) {
			$result['password_removed'] = $loses_password;
		}
		return $result;
	}

	public static function trash( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::load_editable_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post_id = (int) $post->ID;
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return self::error( 'wpcmcp_content_delete_forbidden', __( 'You cannot move this content to Trash.', 'wp-control-mcp' ), 403 );
		}
		// wp_trash_post() deletes for good in this case.
		if ( ! defined( 'EMPTY_TRASH_DAYS' ) || 0 === (int) EMPTY_TRASH_DAYS ) {
			return self::error( 'wpcmcp_trash_disabled', __( 'Trash is disabled because EMPTY_TRASH_DAYS is 0 or unavailable.', 'wp-control-mcp' ), 409 );
		}
		if ( 'trash' === $post->post_status ) {
			return self::error( 'wpcmcp_content_already_trashed', __( 'This content is already in Trash.', 'wp-control-mcp' ), 409 );
		}
		$result = self::run_post_write(
			'content-trash',
			'trash',
			$input,
			static function () use ( $post_id ) {
				$trashed = self::with_exact_text( $post_id, self::untouched_text( $post_id, array() ), static function () use ( $post_id ) { return wp_trash_post( $post_id ); } );
				return $trashed && ! is_wp_error( $trashed ) ? true : self::error( 'wpcmcp_content_trash_failed', __( 'WordPress did not move the content to Trash.', 'wp-control-mcp' ), 500 );
			},
			static function ( $after, $before ) { return 'trash' === $after['status'] && self::only_trash_changed( $after, $before ); }
		);
		return self::result( $result, $post_id, array() );
	}

	public static function restore( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$post  = self::load_editable_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post_id = (int) $post->ID;
		if ( ! current_user_can( 'delete_post', $post_id ) ) {
			return self::error( 'wpcmcp_content_delete_forbidden', __( 'You cannot restore this content from Trash.', 'wp-control-mcp' ), 403 );
		}
		if ( 'trash' !== $post->post_status ) {
			return self::error( 'wpcmcp_content_not_trashed', __( 'This content is not in Trash.', 'wp-control-mcp' ), 409 );
		}
		$may_publish = self::may_publish( $post->post_type );
		$result      = self::run_post_write(
			'content-restore',
			'restore',
			$input,
			static function () use ( $post_id, $may_publish ) {
				// A site can filter the restored status back to publish. That must not get around publish_posts.
				$limit = static function ( $status ) use ( $may_publish ) { return ! $may_publish && in_array( $status, self::PUBLIC_STATUSES, true ) ? 'draft' : $status; };
				add_filter( 'wp_untrash_post_status', $limit, PHP_INT_MAX );
				try {
					$restored = self::with_exact_text( $post_id, self::untouched_text( $post_id, array() ), static function () use ( $post_id ) { return wp_untrash_post( $post_id ); } );
				} finally {
					remove_filter( 'wp_untrash_post_status', $limit, PHP_INT_MAX );
				}
				return $restored && ! is_wp_error( $restored ) ? true : self::error( 'wpcmcp_content_restore_failed', __( 'WordPress did not restore the content from Trash.', 'wp-control-mcp' ), 500 );
			},
			static function ( $after, $before ) use ( $may_publish ) {
				return 'trash' !== $after['status'] && ( $may_publish || ! in_array( $after['status'], self::PUBLIC_STATUSES, true ) ) && self::only_trash_changed( $after, $before );
			}
		);
		return self::result( $result, $post_id, array() );
	}

	/**
	 * Put a content_state() array back. $snapshot comes from snapshot(); without it (a stored checkpoint) the local date
	 * is worked out from the GMT date. Every part is tried, and the first problem is returned.
	 */
	public static function restore_state( $post_id, $state, $snapshot = null ) {
		// WordPress refuses to save an item without title, content and excerpt, but the item may have been like that.
		$allow_empty = static function () { return false; };
		add_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
		try {
			return self::put_state_back( $post_id, $state, $snapshot );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
		}
	}

	private static function put_state_back( $post_id, $state, $snapshot ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || ! is_array( $state ) ) {
			return self::error( 'wpcmcp_content_rollback_failed', __( 'The content state could not be restored.', 'wp-control-mcp' ), 500 );
		}
		$was_trash = 'trash' === $post->post_status;
		$to_trash  = 'trash' === $state['status'];
		$local     = $snapshot ? $snapshot['local_date'] : '';
		$columns   = array(
			'post_name'     => (string) $state['slug'],
			'post_status'   => (string) $state['status'],
			'post_parent'   => (int) $state['parent_id'],
			'edit_date'     => true,
			'post_date_gmt' => self::date_is_set( $state['date_gmt'] ) ? (string) $state['date_gmt'] : self::NO_DATE,
		);
		$exact     = array();
		foreach ( self::TEXT_COLUMNS as $key => $column ) {
			$columns[ $column ] = (string) $state[ $key ];
			$exact[ $column ]   = (string) $state[ $key ];
		}
		if ( self::date_is_set( $local ) ) {
			$columns['post_date'] = $local;
		} elseif ( self::date_is_set( $state['date_gmt'] ) ) {
			$columns['post_date'] = get_date_from_gmt( (string) $state['date_gmt'] );
		}
		// WordPress clears the password of a private post. Put back what this request saw, never a checkpoint value.
		if ( $snapshot && '' !== $snapshot['password'] && '' === (string) $post->post_password && 'private' !== $state['status'] ) {
			$columns['post_password'] = $snapshot['password'];
		}
		$errors = array( self::save_post( $post_id, $columns, $exact ) );

		// Going into or out of Trash, WordPress picks the slug itself. A second save keeps the one it is given.
		$post = get_post( $post_id );
		if ( $post && (string) $post->post_name !== (string) $state['slug'] ) {
			$errors[] = self::save_post( $post_id, array( 'post_name' => (string) $state['slug'] ) + $columns, $exact );
		}

		if ( $was_trash && ! $to_trash ) {
			wp_untrash_post_comments( $post_id );
		} elseif ( $to_trash && ! $was_trash && ! metadata_exists( 'post', $post_id, '_wp_trash_meta_comments_status' ) ) {
			wp_trash_post_comments( $post_id );
		}
		$meta = $snapshot ? $snapshot['meta'] : array(
			'_wp_page_template' => '' === (string) $state['template'] ? null : (string) $state['template'],
			'_thumbnail_id'     => (int) $state['featured_media_id'] > 0 ? (int) $state['featured_media_id'] : null,
		);
		foreach ( $meta as $key => $value ) {
			self::set_meta( $post_id, $key, $value );
		}
		foreach ( isset( $state['terms'] ) ? (array) $state['terms'] : array() as $taxonomy => $term_ids ) {
			$errors[] = wp_set_object_terms( $post_id, array_map( 'intval', (array) $term_ids ), (string) $taxonomy, false );
		}
		foreach ( $errors as $error ) {
			if ( is_wp_error( $error ) ) {
				return $error;
			}
		}
		return true;
	}

	/* True when two states are equal apart from modified_gmt, which every save changes. */
	public static function same_state( $now, $before ) {
		if ( ! is_array( $now ) || ! is_array( $before ) ) {
			return false;
		}
		foreach ( array( &$now, &$before ) as &$state ) {
			unset( $state['modified_gmt'] );
			if ( isset( $state['date_gmt'] ) && ! self::date_is_set( $state['date_gmt'] ) ) {
				$state['date_gmt'] = '';
			}
		}
		unset( $state );
		return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before );
	}

	/* The guarded write that update, set-status, trash and restore share. */
	private static function run_post_write( $ability, $operation, $input, $apply, $verify ) {
		$post_id  = absint( $input['post_id'] );
		$snapshot = null;
		return WPCMCP_Guard::run_write(
			array(
				'ability'       => $ability,
				'operation'     => $operation,
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => (string) $post_id,
				'input'         => $input,
				'read'          => static function () use ( $input, &$snapshot ) {
					$post = self::load_editable_post( $input );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					if ( null === $snapshot ) {
						$snapshot = self::snapshot( $post );
					}
					return WPCMCP_Content_Read::content_state( $post );
				},
				'apply'         => $apply,
				'verify'        => $verify,
				'restore'       => static function ( $before ) use ( $post_id, &$snapshot ) { return self::restore_state( $post_id, $before, $snapshot ); },
				'same'          => static function ( $now, $before ) use ( $post_id, &$snapshot ) {
					$post = get_post( $post_id );
					if ( ! $post || ! self::same_state( $now, $before ) ) {
						return false;
					}
					$found = self::snapshot( $post );
					if ( ! self::date_is_set( $snapshot['local_date'] ) ) {
						$found['local_date'] = $snapshot['local_date'];
					}
					return $found === $snapshot;
				},
			)
		);
	}

	/* What a rollback needs and content_state() does not hold. Stays in memory: it has the password. */
	private static function snapshot( $post ) {
		$meta = array();
		foreach ( self::SNAPSHOT_META as $key ) {
			$meta[ $key ] = metadata_exists( 'post', $post->ID, $key ) ? (string) get_post_meta( $post->ID, $key, true ) : null;
		}
		return array(
			'local_date' => isset( $post->post_date ) ? (string) $post->post_date : '',
			'password'   => (string) $post->post_password,
			'meta'       => $meta,
		);
	}

	private static function set_meta( $post_id, $key, $value ) {
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, wp_slash( (string) $value ) );
		}
	}

	private static function save_post( $post_id, $columns, $exact ) {
		// An empty page_template: with the stored one, a template the theme no longer has makes WordPress fail after saving.
		$data  = wp_slash( array( 'ID' => $post_id, 'page_template' => '' ) + $columns );
		$saved = self::with_exact_text( $post_id, $exact, static function () use ( $data ) { return wp_update_post( $data, true ); } );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return $saved ? true : self::error( 'wpcmcp_content_update_failed', __( 'WordPress did not save the content.', 'wp-control-mcp' ), 500 );
	}

	/**
	 * Every WordPress save filters the title, content and excerpt again, also when only another field changes. For a user
	 * without unfiltered_html that strips embeds an administrator added. This writes $exact (column => text that is or was
	 * already stored) unchanged. Text from the client must never go in here.
	 */
	private static function with_exact_text( $post_id, $exact, $save ) {
		$done   = false;
		$filter = static function ( $data, $postarr ) use ( $post_id, $exact, &$done ) {
			if ( ! $done && isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post_id ) {
				$done = true;
				$data = array_merge( $data, wp_slash( $exact ) );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX, 2 );
		try {
			return $save();
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX );
		}
	}

	private static function untouched_text( $post_id, $columns ) {
		$post  = get_post( $post_id );
		$exact = array();
		foreach ( self::TEXT_COLUMNS as $column ) {
			if ( $post && ! array_key_exists( $column, $columns ) ) {
				$exact[ $column ] = (string) $post->$column;
			}
		}
		return $exact;
	}

	private static function content_fields() {
		return array(
			'title'             => array( 'type' => 'string', 'description' => 'Post title.' ),
			'content'           => array( 'type' => 'string', 'description' => 'Raw post content. WordPress removes some markup when the user lacks unfiltered_html; content_filtered says so.' ),
			'excerpt'           => array( 'type' => 'string' ),
			'slug'              => array( 'type' => 'string', 'description' => 'WordPress cleans it and may add a number to keep it unique. Read the result in after.' ),
			'parent_id'         => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'An item of the same hierarchical type. 0 for none.' ),
			'template'          => array( 'type' => 'string', 'description' => 'Template file of the active theme. Empty or default for none.' ),
			'featured_media_id' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'An image from the media library. 0 for none.' ),
			'terms'             => array( 'type' => 'object', 'description' => 'Taxonomy name => list of term IDs. Replaces the terms of each taxonomy given.', 'additionalProperties' => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ) ),
		);
	}

	private static function output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'post_id'          => array( 'type' => 'integer' ),
				'content_filtered' => array( 'type' => 'boolean' ),
				'password_removed' => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'post_id', 'content_filtered' ),
			'additionalProperties' => true,
		);
	}

	private static function columns( $input ) {
		$columns = array();
		foreach ( self::TEXT_COLUMNS + array( 'slug' => 'post_name', 'parent_id' => 'post_parent' ) as $key => $column ) {
			if ( array_key_exists( $key, $input ) ) {
				$columns[ $column ] = 'parent_id' === $key ? (int) $input[ $key ] : (string) $input[ $key ];
			}
		}
		return $columns;
	}

	/* WordPress accepts or silently drops most bad values here, so check them before anything is written. */
	private static function validate_fields( $input, $post_type, $post_id ) {
		$current = $post_id ? get_post( $post_id ) : null;
		if ( ! empty( $input['parent_id'] ) && ( ! $current || (int) $current->post_parent !== (int) $input['parent_id'] ) ) {
			$parent_id = (int) $input['parent_id'];
			$parent    = get_post( $parent_id );
			if ( ! is_post_type_hierarchical( $post_type ) || ! $parent || $post_type !== $parent->post_type || 'trash' === $parent->post_status ) {
				return self::error( 'wpcmcp_parent_not_found', __( 'The parent must be an existing item of the same hierarchical type.', 'wp-control-mcp' ), 400 );
			}
			if ( ! current_user_can( 'edit_post', $parent_id ) ) {
				return self::error( 'wpcmcp_parent_forbidden', __( 'You cannot use this parent.', 'wp-control-mcp' ), 403 );
			}
			if ( $post_id && ( $parent_id === $post_id || in_array( $post_id, array_map( 'intval', get_post_ancestors( $parent_id ) ), true ) ) ) {
				return self::error( 'wpcmcp_parent_cycle', __( 'This parent would create a cycle.', 'wp-control-mcp' ), 400 );
			}
		}
		if ( array_key_exists( 'template', $input ) && '' !== self::template( $input ) && ( ! $current || (string) get_page_template_slug( $current ) !== $input['template'] ) ) {
			if ( ! array_key_exists( $input['template'], wp_get_theme()->get_page_templates( null, $post_type ) ) ) {
				return self::error( 'wpcmcp_invalid_template', __( 'The active theme has no such template for this content type.', 'wp-control-mcp' ), 400 );
			}
		}
		if ( ! empty( $input['featured_media_id'] ) && ! wp_attachment_is_image( (int) $input['featured_media_id'] ) ) {
			return self::error( 'wpcmcp_featured_media_invalid', __( 'The featured media must be an image in the media library.', 'wp-control-mcp' ), 400 );
		}
		foreach ( isset( $input['terms'] ) ? (array) $input['terms'] : array() as $taxonomy => $term_ids ) {
			$object = in_array( (string) $taxonomy, get_object_taxonomies( $post_type ), true ) ? get_taxonomy( (string) $taxonomy ) : false;
			if ( ! $object ) {
				return self::error( 'wpcmcp_content_taxonomy_invalid', __( 'The taxonomy is not registered for this content type.', 'wp-control-mcp' ), 400 );
			}
			// wp_set_object_terms() checks no permission.
			if ( ! current_user_can( $object->cap->assign_terms ) ) {
				return self::error( 'wpcmcp_terms_forbidden', __( 'You cannot assign terms of this taxonomy.', 'wp-control-mcp' ), 403 );
			}
			foreach ( (array) $term_ids as $term_id ) {
				if ( ! term_exists( (int) $term_id, (string) $taxonomy ) ) {
					return self::error( 'wpcmcp_term_not_found', __( 'A term does not exist in this taxonomy.', 'wp-control-mcp' ), 400 );
				}
			}
		}
		return true;
	}

	private static function apply_meta_and_terms( $post_id, $input ) {
		if ( array_key_exists( 'template', $input ) ) {
			$template = self::template( $input );
			self::set_meta( $post_id, '_wp_page_template', '' === $template ? null : $template );
		}
		if ( array_key_exists( 'featured_media_id', $input ) ) {
			self::set_meta( $post_id, '_thumbnail_id', (int) $input['featured_media_id'] > 0 ? (int) $input['featured_media_id'] : null );
		}
		foreach ( isset( $input['terms'] ) ? (array) $input['terms'] : array() as $taxonomy => $term_ids ) {
			$set = wp_set_object_terms( $post_id, self::ids( $term_ids ), (string) $taxonomy, false );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}
		return true;
	}

	/* "default" means no template; get_page_template_slug() reads it back as ''. */
	private static function template( $input ) {
		return 'default' === $input['template'] ? '' : (string) $input['template'];
	}

	private static function ids( $ids ) {
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Does $after hold the requested fields, and $before everywhere else? Allows only what WordPress itself does to a
	 * value: cleaned text, a unique slug, and the default term for a taxonomy that had none.
	 */
	private static function state_matches( $after, $before, $input ) {
		$expected = $before;
		foreach ( self::TEXT_COLUMNS as $key => $column ) {
			if ( array_key_exists( $key, $input ) ) {
				if ( ! in_array( $after[ $key ], self::stored_text( $key, $input[ $key ], (int) $after['id'] ), true ) ) {
					return false;
				}
				$expected[ $key ] = $after[ $key ];
			}
		}
		$slug = array_key_exists( 'slug', $input ) ? sanitize_title( (string) $input['slug'] ) : (string) $before['slug'];
		if ( ! self::slug_matches( (string) $after['slug'], $slug, $after ) ) {
			return false;
		}
		$expected['slug'] = $after['slug'];
		if ( array_key_exists( 'parent_id', $input ) ) {
			$expected['parent_id'] = (int) $input['parent_id'];
		}
		if ( array_key_exists( 'template', $input ) ) {
			$expected['template'] = self::template( $input );
		}
		if ( array_key_exists( 'featured_media_id', $input ) ) {
			$expected['featured_media_id'] = (int) $input['featured_media_id'];
		}
		foreach ( $after['terms'] as $taxonomy => $ids ) {
			if ( isset( $input['terms'][ $taxonomy ] ) ) {
				$expected['terms'][ $taxonomy ] = self::ids( $input['terms'][ $taxonomy ] );
			} elseif ( isset( $before['terms'][ $taxonomy ] ) && array() === $before['terms'][ $taxonomy ] && array( (int) get_option( 'category' === $taxonomy ? 'default_category' : 'default_term_' . $taxonomy ) ) === $ids ) {
				$expected['terms'][ $taxonomy ] = $ids;
			}
		}
		return self::same_state( $after, $expected );
	}

	/* After trash or untrash only the status may differ, plus the slug and the date of an undated draft. */
	private static function only_trash_changed( $after, $before ) {
		$before['status'] = $after['status'];
		$before['slug']   = $after['slug'];
		if ( ! self::date_is_set( $before['date_gmt'] ) ) {
			$before['date_gmt'] = $after['date_gmt'];
		}
		return self::state_matches( $after, $before, array() );
	}

	/* The forms WordPress may store a text in: after its save filters, and with emoji encoded on an old utf8 database. */
	private static function stored_text( $key, $value, $post_id ) {
		$text = (string) wp_unslash( sanitize_post_field( self::TEXT_COLUMNS[ $key ], wp_slash( (string) $value ), $post_id, 'db' ) );
		return array( $text, wp_encode_emoji( $text ) );
	}

	private static function slug_matches( $actual, $wanted, $state ) {
		if ( $actual === $wanted ) {
			return true;
		}
		if ( in_array( $state['status'], array( 'draft', 'pending' ), true ) ) {
			// WordPress drops the slug of a pending item when the user may not publish. Otherwise it stores it as given.
			return 'pending' === $state['status'] && '' === $actual && ! current_user_can( 'publish_post', $state['id'] );
		}
		if ( '' === $wanted ) {
			return '' !== $actual;
		}
		$base = preg_replace( '/-\d+\z/', '', $actual );
		return $base === $wanted || ( strlen( $wanted ) > 190 && '' !== $base && 0 === strpos( $wanted, $base ) );
	}

	private static function load_editable_post( $input ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		// A missing item and an internal type look the same, as in content-get.
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return self::error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), 404 );
		}
		$type = self::editable_type( (string) $post->post_type );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		return current_user_can( 'edit_post', $post_id ) ? $post : self::error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ), 403 );
	}

	private static function editable_type( $post_type ) {
		if ( 'page' === $post_type ) {
			return self::error( 'wpcmcp_use_page_tools', __( 'Use page tools for pages.', 'wp-control-mcp' ), 409 );
		}
		if ( ! WPCMCP_Content_Read::allowed( $post_type ) ) {
			return self::error( 'wpcmcp_post_type_not_allowed', __( 'This content type is not available.', 'wp-control-mcp' ), 403 );
		}
		return self::type_can( $post_type, 'edit_posts' ) ? get_post_type_object( $post_type ) : self::error( 'wpcmcp_forbidden', __( 'You cannot edit this content type.', 'wp-control-mcp' ), 403 );
	}

	private static function may_publish( $post_type ) {
		return self::type_can( (string) $post_type, 'publish_posts' );
	}

	private static function type_can( $post_type, $capability ) {
		$object = get_post_type_object( $post_type );
		$cap    = is_object( $object ) && isset( $object->cap->$capability ) ? (string) $object->cap->$capability : '';
		return '' !== $cap && current_user_can( $cap );
	}

	/* IDs of the items of this type with this title, in any status, in ascending order. */
	private static function matching_ids( $post_type, $titles ) {
		$ids = array();
		foreach ( array_unique( $titles ) as $title ) {
			$posts = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
					// WP_Query removes slashes from title.
					'title'                  => wp_slash( $title ),
					'posts_per_page'         => -1,
					// WPML would hide the other languages.
					'suppress_filters'       => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $posts as $post ) {
				// The database compares without case and accents.
				if ( (string) $post->post_title === $title ) {
					$ids[] = (int) $post->ID;
				}
			}
		}
		return self::ids( $ids );
	}

	/* GMT form of a local date at least two minutes ahead, or ''. WordPress publishes at once anything less than one minute ahead. */
	private static function future_date_gmt( $date ) {
		if ( ! is_string( $date ) || ! preg_match( '/\A(\d{4})-(\d\d)-(\d\d) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		$gmt = (string) get_gmt_from_date( $date );
		return self::is_future( $gmt, 120 ) ? $gmt : '';
	}

	private static function is_future( $date_gmt, $seconds = 60 ) {
		return self::date_is_set( $date_gmt ) && strtotime( $date_gmt . ' UTC' ) >= time() + $seconds;
	}

	private static function date_is_set( $date ) {
		return '' !== (string) $date && self::NO_DATE !== (string) $date;
	}

	private static function result( $result, $post_id, $input ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$post                       = $post_id ? get_post( $post_id ) : null;
		$result['post_id']          = (int) $post_id;
		$result['content_filtered'] = $result['applied'] && $post && array_key_exists( 'content', $input ) && (string) $post->post_content !== (string) $input['content'];
		return $result;
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
