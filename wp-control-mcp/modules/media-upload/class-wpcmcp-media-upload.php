<?php
/**
 * MU1: safe image upload. Task: docs/tasks/MU1.md, use and limits: docs/abilities/media-upload.md.
 *
 * Two ways in, one way through: a small file comes as base64 with the ability call; a large one is posted to a route
 * with a one-time ticket, and the route runs the same ability as the ticket's user. So permission, guardrails, the
 * guarded write and ingest() apply to both.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Media_Upload {
	const ABILITY       = 'grenada-wp-control/media-upload';
	const NAMESPACE_V1  = 'wp-control-mcp/v1';
	const ROUTE         = '/media-upload';
	const HEADER        = 'X-WPCMCP-Upload';
	const RESOURCE_TYPE = 'media-upload';
	const SOURCE_META   = '_wpcmcp_source_sha256';
	const TICKET_PREFIX = 'wpcmcp_mu_ticket_';
	const TICKET_INDEX  = 'wpcmcp_mu_tickets';
	const CLEANUP_HOOK  = 'wpcmcp_media_upload_cleanup';
	const TICKET_TTL    = 600;
	const MAX_TICKETS   = 5;
	const MAX_BYTES     = 10485760;
	const MAX_INLINE    = 262144;
	const MAX_PIXELS    = 40000000;
	const LOCK_SECONDS  = 10;
	const EXTENSIONS    = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' );
	const MIMES         = array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp' );

	/** Deletes a ticket option. True only for the one caller that removed the row. A test replaces it. */
	public static $delete_ticket = 'delete_option';

	/* The body that the route received, for the one ability call that it makes. */
	private static $pending = null;

	public static function abilities() {
		return array(
			array(
				'name'          => 'media-upload',
				'label'         => 'Upload Image',
				'description'   => 'Add a JPEG, PNG, WebP or still GIF of at most 10 MB and 40 megapixels to the media library. It is re-encoded and its metadata (GPS) is removed. Give the file name, SHA-256 and byte size. Up to 256 KB can be sent as data_base64. For a larger file leave data_base64 out: a confirmed call returns a one-time ticket; then POST the raw file bytes to ticket.upload_url within 10 minutes, with the header named in ticket.header set to ticket.token and Content-Type application/octet-stream. Call with dry_run first for expected_state_hash.',
				'mode'          => 'write',
				'capability'    => 'upload_files',
				'callback'      => array( __CLASS__, 'upload' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'filename'    => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'description' => 'The extension is set from the real image type.' ),
						'sha256'      => array( 'type' => 'string', 'minLength' => 64, 'maxLength' => 64, 'description' => 'SHA-256 of the file, hex.' ),
						'bytes'       => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_BYTES, 'description' => 'Exact file size.' ),
						'alt_text'    => array( 'type' => 'string', 'maxLength' => 2000 ),
						'title'       => array( 'type' => 'string', 'maxLength' => 800, 'description' => 'Empty: the file name.' ),
						'data_base64' => array( 'type' => 'string', 'maxLength' => 349528, 'description' => 'The file, at most 256 KB decoded.' ),
					),
					array( 'filename', 'sha256', 'bytes', 'alt_text', 'title' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'media', 'image', 'upload', 'photo', 'attachment' ),
				'idempotent'    => false,
			),
		);
	}

	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
	}

	public static function guardrail_targets( $targets ) {
		if ( is_array( $targets ) ) {
			$targets[ self::ABILITY ] = static function () {
				return array( 'types' => array( 'attachment' ) );
			};
		}
		return $targets;
	}

	public static function register_route() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE_V1,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_upload' ),
				// The ticket is the authentication. rest_upload() checks it before anything else.
				'permission_callback' => '__return_true',
				'show_in_index'       => false,
			)
		);
	}

	/* ---- The ability. ---- */

	public static function upload( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$spec  = array(
			'filename' => isset( $input['filename'] ) ? (string) $input['filename'] : '',
			'sha256'   => isset( $input['sha256'] ) ? strtolower( (string) $input['sha256'] ) : '',
			'bytes'    => isset( $input['bytes'] ) ? (int) $input['bytes'] : 0,
			'alt_text' => isset( $input['alt_text'] ) ? (string) $input['alt_text'] : '',
			'title'    => isset( $input['title'] ) ? (string) $input['title'] : '',
		);
		if ( '' === $spec['filename'] || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $spec['sha256'] ) || $spec['bytes'] < 1 || $spec['bytes'] > self::MAX_BYTES ) {
			return self::error( 'wpcmcp_upload_input', __( 'Give a file name, a SHA-256 in hex and a size of at most 10 MB.', 'wp-control-mcp' ), 400 );
		}

		$data = null;
		if ( array_key_exists( 'data_base64', $input ) ) {
			$encoded = (string) $input['data_base64'];
			$data    = strlen( $encoded ) <= 349528 ? base64_decode( $encoded, true ) : false;
			if ( false === $data || '' === $data || strlen( $data ) > self::MAX_INLINE ) {
				return self::error( 'wpcmcp_upload_base64', __( 'data_base64 must be valid base64 of at most 256 KB. For a larger file leave it out and use the ticket.', 'wp-control-mcp' ), 400 );
			}
		} elseif ( self::$pending && self::$pending['sha256'] === $spec['sha256'] && self::$pending['bytes'] === $spec['bytes'] ) {
			$data          = self::$pending['body'];
			self::$pending = null;
		}

		$attachment_id = 0;
		$reused        = false;
		$ticket        = null;
		$failure       = null;
		$result        = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'media-upload',
				'operation'     => null === $data ? 'ticket' : 'create',
				'resource_type' => self::RESOURCE_TYPE,
				'resource_id'   => $spec['sha256'],
				'input'         => $input,
				'read'          => static function () use ( $spec ) { return self::state( $spec['sha256'] ); },
				'apply'         => static function () use ( $data, $spec, &$attachment_id, &$reused, &$ticket, &$failure ) {
					if ( null !== $data ) {
						$done = self::ingest( $data, $spec );
					} else {
						$found = self::existing( $spec['sha256'] );
						$done  = $found ? array( 'id' => $found[0], 'reused' => true ) : self::issue_ticket( $spec );
					}
					if ( is_wp_error( $done ) ) {
						$failure = $done;
						return $done;
					}
					if ( isset( $done['token'] ) ) {
						$ticket = $done;
					} else {
						$attachment_id = $done['id'];
						$reused        = $done['reused'];
					}
					return true;
				},
				'verify'        => static function () use ( $spec, &$attachment_id, &$ticket ) {
					if ( $ticket ) {
						return false !== get_option( self::TICKET_PREFIX . hash( 'sha256', $ticket['token'] ), false );
					}
					$post = $attachment_id ? get_post( $attachment_id ) : null;
					return $post && 'attachment' === $post->post_type && get_post_meta( $attachment_id, self::SOURCE_META, true ) === $spec['sha256'];
				},
				'restore'       => static function () use ( &$attachment_id, &$reused, &$ticket ) {
					if ( $ticket ) {
						delete_option( self::TICKET_PREFIX . hash( 'sha256', $ticket['token'] ) );
					}
					// Only what this call made.
					if ( $attachment_id && ! $reused ) {
						self::remove( $attachment_id, '' );
					}
					return true;
				},
			)
		);

		if ( is_wp_error( $result ) ) {
			$info = $result->get_error_data();
			// Say why, once it is known that nothing is left behind.
			if ( $failure && is_array( $info ) && ! empty( $info['rolled_back'] ) ) {
				$data_out = (array) $failure->get_error_data() + array_intersect_key( $info, array_flip( array( 'cause', 'rolled_back', 'checkpoint_id', 'audit_request_id' ) ) );
				return new WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data_out );
			}
			return $result;
		}

		$output = array_intersect_key( $result, array_flip( array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id' ) ) );
		if ( $attachment_id ) {
			$post                 = get_post( $attachment_id );
			$meta                 = wp_get_attachment_metadata( $attachment_id );
			$output['attachment'] = array(
				'id'        => $attachment_id,
				'url'       => (string) wp_get_attachment_url( $attachment_id ),
				'mime_type' => isset( $post->post_mime_type ) ? (string) $post->post_mime_type : '',
				'width'     => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
				'height'    => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
				'reused'    => $reused,
			);
		}
		if ( $ticket ) {
			$output['ticket'] = $ticket;
		}
		return $output;
	}

	/* ---- The route. ---- */

	public static function rest_upload( $request ) {
		$token = $request->get_header( self::HEADER );
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
			return self::unauthorized();
		}
		$hash   = hash( 'sha256', $token );
		$name   = self::TICKET_PREFIX . $hash;
		$ticket = get_option( $name, false );
		if ( ! self::valid_ticket( $ticket ) || ! hash_equals( $ticket['token_sha256'], $hash ) ) {
			return self::unauthorized();
		}
		// Consume before the body is looked at. Of two requests with one ticket only one removes the row.
		if ( true !== call_user_func( self::$delete_ticket, $name ) || $ticket['expires_at'] <= time() ) {
			return self::unauthorized();
		}

		$length = $request->get_header( 'content-length' );
		if ( ! is_string( $length ) || 1 !== preg_match( '/\A[0-9]{1,10}\z/', $length ) ) {
			return self::error( 'wpcmcp_upload_length', __( 'Send a Content-Length header. Ask for a new ticket.', 'wp-control-mcp' ), 411 );
		}
		if ( (int) $length > self::MAX_BYTES ) {
			return self::too_large();
		}
		if ( (int) $length !== $ticket['bytes'] ) {
			return self::mismatch();
		}

		$previous = get_current_user_id();
		wp_set_current_user( $ticket['user_id'] );
		try {
			if ( ! current_user_can( 'upload_files' ) ) {
				WPCMCP_Audit::log( 'media-upload', 'create', self::RESOURCE_TYPE, $ticket['sha256'], null, null, 'denied', 'wpcmcp_forbidden' );
				return self::error( 'wpcmcp_forbidden', __( 'This user may not upload files.', 'wp-control-mcp' ), 403 );
			}
			$body = (string) $request->get_body();
			if ( strlen( $body ) > self::MAX_BYTES ) {
				return self::too_large();
			}
			if ( strlen( $body ) !== $ticket['bytes'] ) {
				return self::mismatch();
			}
			if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( self::ABILITY ) ) {
				return self::failed();
			}
			self::$pending = array( 'body' => $body, 'sha256' => $ticket['sha256'], 'bytes' => $ticket['bytes'] );
			$result        = wp_get_ability( self::ABILITY )->execute(
				array(
					'filename'            => $ticket['filename'],
					'sha256'              => $ticket['sha256'],
					'bytes'               => $ticket['bytes'],
					'alt_text'            => $ticket['alt_text'],
					'title'               => $ticket['title'],
					'confirm'             => true,
					'expected_state_hash' => WPCMCP_Guard::state_hash( self::state( $ticket['sha256'] ) ),
				)
			);
			if ( is_wp_error( $result ) && 'ability_invalid_permissions' === $result->get_error_code() ) {
				return self::error( 'wpcmcp_forbidden', __( 'This user may not upload files.', 'wp-control-mcp' ), 403 );
			}
			return $result;
		} finally {
			self::$pending = null;
			wp_set_current_user( $previous );
		}
	}

	/* ---- The one way a file gets in. ---- */

	/** @return array{id:int,reused:bool}|WP_Error */
	private static function ingest( $data, $spec ) {
		WPCMCP_Audit::log( 'media-upload', 'start', self::RESOURCE_TYPE, $spec['sha256'], null, null, 'started' );
		if ( strlen( $data ) > self::MAX_BYTES ) {
			return self::too_large();
		}
		if ( strlen( $data ) !== $spec['bytes'] || ! hash_equals( $spec['sha256'], hash( 'sha256', $data ) ) ) {
			return self::mismatch();
		}
		// One upload of one file at a time, so that the same file cannot become two attachments.
		return self::with_lock(
			'file:' . $spec['sha256'],
			static function () use ( $data, $spec ) {
				$found = self::existing( $spec['sha256'] );
				return $found ? array( 'id' => $found[0], 'reused' => true ) : self::store( $data, $spec );
			}
		);
	}

	private static function store( $data, $spec ) {
		global $wp_filesystem;
		self::load_admin( 'file.php', 'wp_tempnam' );
		self::load_admin( 'image.php', 'wp_generate_attachment_metadata' );
		if ( ! function_exists( 'wp_tempnam' ) || ! function_exists( 'WP_Filesystem' ) || ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
			return self::failed();
		}

		$temps = array();
		$path  = '';
		$id    = 0;
		$done  = false;
		try {
			$source  = wp_tempnam( 'wpcmcp-upload' );
			$temps[] = $source;
			if ( ! $source || ! $wp_filesystem->put_contents( $source, $data ) ) {
				return self::failed();
			}

			// Headers only. Nothing is decoded until the type and the size are known to be allowed.
			$info = @getimagesize( $source );
			$mime = is_array( $info ) && isset( $info['mime'] ) ? (string) $info['mime'] : '';
			if ( ! isset( self::EXTENSIONS[ $mime ] ) || $info[0] < 1 || $info[1] < 1 ) {
				return self::bad_type();
			}
			if ( $info[0] * $info[1] > self::MAX_PIXELS ) {
				return self::too_many_pixels();
			}
			$parsed = WPCMCP_Media_Image::parse( $data, $mime );
			if ( null === $parsed ) {
				return self::bad_type();
			}
			if ( $parsed['pixels'] > self::MAX_PIXELS ) {
				return self::too_many_pixels();
			}
			if ( $parsed['animated'] ) {
				return self::error( 'wpcmcp_upload_animated', __( 'Animated images are not accepted: re-encoding would lose frames.', 'wp-control-mcp' ), 400 );
			}
			$extension = self::EXTENSIONS[ $mime ];
			$base      = self::base_name( $spec['filename'] );
			$name      = $base . '.' . $extension;
			$check     = wp_check_filetype_and_ext( $source, $name );
			if ( empty( $check['ext'] ) || empty( $check['type'] ) || $mime !== $check['type'] ) {
				return self::bad_type();
			}

			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'image' );
			}
			$editor = wp_get_image_editor( $source, array( 'mime_type' => $mime ) );
			if ( is_wp_error( $editor ) ) {
				return self::error( 'wpcmcp_upload_no_editor', __( 'This site has no image editor for this type, so the upload is refused.', 'wp-control-mcp' ), 501 );
			}
			// The orientation is in the metadata that is about to go.
			if ( is_callable( array( $editor, 'maybe_exif_rotate' ) ) && is_wp_error( $editor->maybe_exif_rotate() ) ) {
				return self::failed();
			}
			$editor->set_quality( 90 );
			$temps[] = $source . '.' . $extension;
			// A site may turn JPEG into WebP on save. The type that was checked must stay.
			add_filter( 'image_editor_output_format', array( __CLASS__, 'keep_format' ), PHP_INT_MAX );
			try {
				$saved = $editor->save( $source . '.' . $extension, $mime );
			} finally {
				remove_filter( 'image_editor_output_format', array( __CLASS__, 'keep_format' ), PHP_INT_MAX );
			}
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
				return self::failed();
			}
			$temps[] = $saved['path'];
			$clean   = isset( $saved['mime-type'] ) && $mime === $saved['mime-type'] ? WPCMCP_Media_Image::parse( $wp_filesystem->get_contents( $saved['path'] ), $mime ) : null;
			if ( null === $clean || $clean['animated'] || ! $wp_filesystem->put_contents( $saved['path'], $clean['clean'] ) ) {
				return self::failed();
			}

			$file  = array( 'name' => $name, 'type' => $mime, 'tmp_name' => $saved['path'], 'error' => 0, 'size' => strlen( $clean['clean'] ) );
			$moved = wp_handle_sideload( $file, array( 'test_form' => false, 'mimes' => self::MIMES ) );
			if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
				return self::failed();
			}
			$path = $moved['file'];

			$title = sanitize_text_field( $spec['title'] );
			$id    = wp_insert_attachment(
				wp_slash(
					array(
						'post_mime_type' => $mime,
						'post_title'     => '' !== $title ? $title : $base,
						'post_content'   => '',
						'post_status'    => 'inherit',
						'post_author'    => get_current_user_id(),
						'guid'           => $moved['url'],
					)
				),
				$path,
				0,
				true
			);
			if ( is_wp_error( $id ) || ! $id ) {
				$id = 0;
				return self::failed();
			}
			$id       = (int) $id;
			$metadata = wp_generate_attachment_metadata( $id, $path );
			if ( ! is_array( $metadata ) || empty( $metadata['width'] ) || empty( $metadata['height'] ) ) {
				return self::failed();
			}
			wp_update_attachment_metadata( $id, $metadata );
			if ( ! wp_get_attachment_metadata( $id ) ) {
				return self::failed();
			}
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $spec['alt_text'] ) ) );
			// Last: only a complete attachment is found again by its hash.
			update_post_meta( $id, self::SOURCE_META, $spec['sha256'] );
			$done = true;
			return array( 'id' => $id, 'reused' => false );
		} catch ( Throwable $e ) {
			return self::failed();
		} finally {
			foreach ( $temps as $temp ) {
				if ( $temp && is_file( $temp ) ) {
					wp_delete_file( $temp );
				}
			}
			if ( ! $done ) {
				self::remove( $id, $path );
			}
		}
	}

	public static function keep_format() {
		return array();
	}

	private static function remove( $id, $path ) {
		if ( $id ) {
			wp_delete_attachment( $id, true );
		}
		if ( $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/* The name without extension and without any other dot, so that no server reads a second extension.
	   50 characters are at most 200 bytes, which leaves room for the suffixes of the image sizes. */
	private static function base_name( $filename ) {
		$name = sanitize_file_name( $filename );
		$name = preg_replace( '/\.[^.]*\z/', '', $name );
		$name = trim( str_replace( '.', '-', (string) $name ), '-_ ' );
		$name = 1 === preg_match( '/\A.{1,50}/us', $name, $cut ) ? rtrim( $cut[0], '-_ ' ) : '';
		return '' !== $name ? $name : 'image';
	}

	/* Attachments made from this file that the current user can edit, oldest first. */
	private static function existing( $sha256 ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => array( 'inherit', 'private' ),
				'posts_per_page' => 20,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				// Another request may have stored the file since this one last asked.
				'cache_results'  => false,
				'meta_key'       => self::SOURCE_META,
				'meta_value'     => $sha256,
			)
		);
		$found = array();
		foreach ( (array) $ids as $id ) {
			if ( current_user_can( 'edit_post', (int) $id ) ) {
				$found[] = (int) $id;
			}
		}
		return $found;
	}

	private static function state( $sha256 ) {
		return array( 'sha256' => $sha256, 'attachments' => self::existing( $sha256 ) );
	}

	/* ---- Tickets. ---- */

	private static function issue_ticket( $spec ) {
		$user_id = get_current_user_id();
		return self::with_lock(
			'tickets',
			static function () use ( $spec, $user_id ) {
				$index = self::prune();
				$open  = 0;
				foreach ( $index as $row ) {
					$open += $row['user_id'] === $user_id ? 1 : 0;
				}
				if ( $open >= self::MAX_TICKETS ) {
					return self::error( 'wpcmcp_upload_ticket_limit', __( 'Five upload tickets are already open. Use one, or wait 10 minutes.', 'wp-control-mcp' ), 429 );
				}
				$token   = bin2hex( random_bytes( 32 ) );
				$hash    = hash( 'sha256', $token );
				$expires = time() + self::TICKET_TTL;
				$record  = $spec + array( 'token_sha256' => $hash, 'user_id' => $user_id, 'expires_at' => $expires );
				if ( ! add_option( self::TICKET_PREFIX . $hash, $record, '', false ) ) {
					return self::failed();
				}
				$index[ $hash ] = array( 'user_id' => $user_id, 'expires_at' => $expires );
				update_option( self::TICKET_INDEX, $index, false );
				self::schedule_cleanup( $expires );
				return array(
					'upload_url' => rest_url( self::NAMESPACE_V1 . self::ROUTE ),
					'header'     => self::HEADER,
					'token'      => $token,
					'expires_at' => gmdate( 'c', $expires ),
				);
			}
		);
	}

	private static function valid_ticket( $ticket ) {
		if ( ! is_array( $ticket ) ) {
			return false;
		}
		foreach ( array( 'token_sha256', 'sha256', 'filename', 'alt_text', 'title' ) as $key ) {
			if ( ! isset( $ticket[ $key ] ) || ! is_string( $ticket[ $key ] ) ) {
				return false;
			}
		}
		foreach ( array( 'user_id', 'bytes', 'expires_at' ) as $key ) {
			if ( ! isset( $ticket[ $key ] ) || ! is_int( $ticket[ $key ] ) || $ticket[ $key ] < 1 ) {
				return false;
			}
		}
		return true;
	}

	/* Delete expired tickets and return the index of the open ones. Call only inside the "tickets" lock. */
	private static function prune() {
		$index = get_option( self::TICKET_INDEX, array() );
		$open  = array();
		foreach ( is_array( $index ) ? $index : array() as $hash => $row ) {
			$name = self::TICKET_PREFIX . $hash;
			if ( ! isset( $row['user_id'], $row['expires_at'] ) || $row['expires_at'] <= time() ) {
				delete_option( $name );
			} elseif ( false !== get_option( $name, false ) ) {
				$open[ $hash ] = $row;
			}
		}
		return $open;
	}

	/** Cron: a single event per ticket, so that nothing stays scheduled when no ticket is left. */
	public static function cleanup() {
		self::with_lock(
			'tickets',
			static function () {
				$open = self::prune();
				if ( ! $open ) {
					delete_option( self::TICKET_INDEX );
					return true;
				}
				update_option( self::TICKET_INDEX, $open, false );
				$times = array_column( $open, 'expires_at' );
				self::schedule_cleanup( min( $times ) );
				return true;
			}
		);
	}

	private static function schedule_cleanup( $expires ) {
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( $expires + 60, self::CLEANUP_HOOK );
		}
	}

	/* ---- Helpers. ---- */

	/* One callback at a time per name, across requests. */
	private static function with_lock( $name, $callback ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! is_callable( array( $wpdb, 'get_var' ) ) || ! is_callable( array( $wpdb, 'prepare' ) ) ) {
			return call_user_func( $callback );
		}
		$lock = 'wpcmcp_mu_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $wpdb->options . ':' . $name );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, self::LOCK_SECONDS ) ) ) {
			return self::error( 'wpcmcp_upload_busy', __( 'Another upload is running. Try again.', 'wp-control-mcp' ), 503 );
		}
		try {
			return call_user_func( $callback );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	}

	private static function load_admin( $file, $function ) {
		if ( ! function_exists( $function ) && is_file( ABSPATH . 'wp-admin/includes/' . $file ) ) {
			require_once ABSPATH . 'wp-admin/includes/' . $file;
		}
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
				'attachment'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'        => array( 'type' => 'integer' ),
						'url'       => array( 'type' => 'string' ),
						'mime_type' => array( 'type' => 'string' ),
						'width'     => array( 'type' => 'integer' ),
						'height'    => array( 'type' => 'integer' ),
						'reused'    => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
				'ticket'           => array(
					'type'                 => 'object',
					'properties'           => array(
						'upload_url' => array( 'type' => 'string' ),
						'header'     => array( 'type' => 'string' ),
						'token'      => array( 'type' => 'string' ),
						'expires_at' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id' ),
			'additionalProperties' => false,
		);
	}

	private static function unauthorized() {
		return self::error( 'wpcmcp_upload_unauthorized', __( 'The upload ticket is not valid.', 'wp-control-mcp' ), 401 );
	}

	private static function too_large() {
		return self::error( 'wpcmcp_upload_too_large', __( 'The file is larger than 10 MB.', 'wp-control-mcp' ), 413 );
	}

	private static function mismatch() {
		return self::error( 'wpcmcp_upload_mismatch', __( 'The file does not have the announced size or SHA-256.', 'wp-control-mcp' ), 400 );
	}

	private static function bad_type() {
		return self::error( 'wpcmcp_upload_type', __( 'Only a well-formed JPEG, PNG, WebP or GIF image is accepted.', 'wp-control-mcp' ), 415 );
	}

	private static function too_many_pixels() {
		return self::error( 'wpcmcp_upload_pixels', __( 'The image has more than 40 megapixels.', 'wp-control-mcp' ), 413 );
	}

	private static function failed() {
		return self::error( 'wpcmcp_upload_failed', __( 'WordPress could not store the image.', 'wp-control-mcp' ), 500 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
