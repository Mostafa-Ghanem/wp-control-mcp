<?php
/**
 * EL4 and EL5: elementor-edit: change a draft or a live page with one batch of operations.
 * One hash, one checkpoint, one save. Tasks: docs/tasks/EL4.md and EL5.md, use: docs/abilities/elementor-edit.md.
 *
 * The batch is planned on a copy of the tree inside the first read of the guarded write, so that an invalid operation is
 * refused before any checkpoint and the plan is made from exactly the state whose hash is checked.
 *
 * A published, private or scheduled document is live: it needs more confirmations and the publish permission, takes fewer
 * operations, and must still render after the save, or the guard puts the old tree back.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Edit {
	const NAME           = 'elementor-edit';
	const CAPABILITY     = 'edit_pages';
	const MAX_OPERATIONS = 50;
	const MAX_LIVE_OPS   = 20;
	const LIVE_STATUSES  = array( 'publish', 'private', 'future' );
	const MAX_REFS       = 60;
	const MAX_REPORTED   = 200;
	const MAX_WARNINGS   = 10;
	const MAX_TITLE      = 80;

	/* Widgets that a duplicate may not copy: ED1 never lets them be written. "wp-widget-" and "e-" are prefixes. */
	const NEVER_COPY = array( 'html', 'shortcode', 'form', 'global', 'template', 'code-highlight' );

	/* The keys of each operation besides "op". */
	const KEYS = array(
		'add'       => array( 'parent_id', 'position', 'element' ),
		'update'    => array( 'element_id', 'settings', 'unset' ),
		'move'      => array( 'element_id', 'parent_id', 'position' ),
		'duplicate' => array( 'element_id' ),
		'delete'    => array( 'element_id', 'expected_descendants' ),
	);

	/* What may hold what. A widget holds nothing that this module can change. */
	const CHILDREN = array(
		'document'  => array( 'container', 'section' ),
		'container' => array( 'container', 'widget' ),
		'section'   => array( 'column' ),
		'column'    => array( 'widget' ),
	);

	public static function abilities() {
		return array(
			array(
				'name'          => self::NAME,
				'label'         => 'Edit Elementor Page',
				'description'   => 'Change one Elementor page or template with 1 to 50 operations (add, update, move, duplicate, delete) in one save with one checkpoint. All or nothing. Call with dry_run first for state_hash, then confirm; the answer holds the next state_hash. Set require_preflight to render and inspect the planned candidate before a write and verify the saved result; a failed required check blocks the write or restores it. Call elementor-widget-schema for widget names and settings. Published, private and scheduled documents are live: at most 20 operations, confirm_live and the publish permission; a delete of more than half of the elements also needs confirm_large_delete.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'edit' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'elementor', 'edit', 'batch', 'add', 'move', 'duplicate', 'delete', 'layout', 'widget', 'container' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
	}

	public static function guardrail_targets( $map ) {
		$map = is_array( $map ) ? $map : array();

		$map[ 'grenada-wp-control/' . self::NAME ] = static function ( $input ) {
			$id = is_array( $input ) && isset( $input['post_id'] ) && is_scalar( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
			if ( ! $id ) {
				return null;
			}
			$targets = array( 'posts' => array( $id ) );
			$post    = get_post( $id );
			if ( $post && self::is_published_template( $post->post_type, $post->post_status ) ) {
				$targets['areas'] = array( 'templates' );
			}
			return $targets;
		};
		return $map;
	}

	public static function edit( $input = array() ) {
		$input      = is_array( $input ) ? $input : array();
		$post_id    = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$operations = isset( $input['operations'] ) ? $input['operations'] : null;
		$require_preflight = WPCMCP_Guard::flag( $input, 'require_preflight' );
		$preflight_options = array();
		foreach ( array( 'expected_template', 'expected_sidebar' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$preflight_options[ $key ] = $input[ $key ];
			}
		}
		$do_preflight = $require_preflight || ! empty( $preflight_options );
		if ( $do_preflight && ! class_exists( 'WPCMCP_Elementor_Preflight' ) ) {
			return self::error( 'wpcmcp_elementor_preflight_unavailable', __( 'The Elementor preflight module is unavailable.', 'wp-control-mcp' ), 503 );
		}
		if ( $do_preflight ) {
			$valid_preflight = WPCMCP_Elementor_Preflight::validate_options( $preflight_options );
			if ( is_wp_error( $valid_preflight ) ) {
				return $valid_preflight;
			}
		}
		if ( ! class_exists( 'WPCMCP_Elementor_Document' ) || ! class_exists( 'WPCMCP_Elementor_Policy' ) || ! class_exists( 'WPCMCP_Elementor_Support' ) ) {
			return self::error( 'wpcmcp_elementor_unavailable', __( 'Elementor authoring is unavailable.', 'wp-control-mcp' ), 503 );
		}
		if ( ! self::is_list( $operations ) || ! $operations || count( $operations ) > self::MAX_OPERATIONS ) {
			return self::error( 'wpcmcp_elementor_operations_invalid', __( 'operations must be a list of 1 to 50 operations.', 'wp-control-mcp' ), 400 );
		}

		$plan  = null;
		$first = true;
		$read  = static function () use ( $post_id, $operations, $input, $preflight_options, $do_preflight, $require_preflight, &$plan, &$first ) {
			$state = WPCMCP_Elementor_Document::state( $post_id );
			if ( is_wp_error( $state ) || ! $first ) {
				return $state;
			}
			$first = false;
			$dry   = self::is_dry_run( $input );
			// The status is part of the hash, so a page published since the dry run is a conflict. A stale hash also explains
			// most operation errors. The guard reports the conflict and writes nothing.
			if ( ! $dry && isset( $input['expected_state_hash'] ) && WPCMCP_Guard::state_hash( $state ) !== $input['expected_state_hash'] ) {
				return $state;
			}
			$live    = self::is_live( $state );
			$allowed = self::check_target( $state );
			if ( true === $allowed && $live ) {
				$allowed = self::check_live( $state, $operations, $input, $dry );
			}
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			$planned = self::plan( $state['elements'], $operations );
			if ( is_wp_error( $planned ) ) {
				return $planned;
			}
			if ( $live && ! $dry && $planned['large_delete_at'] && ! self::is_confirmed( $input, 'confirm_large_delete' ) ) {
				return self::at(
					self::error( 'wpcmcp_elementor_large_delete_confirmation_required', __( 'This batch deletes more than half of the elements of a live document. Set confirm_large_delete to true to allow it.', 'wp-control-mcp' ), 400 ),
					$planned['large_delete_at']
				);
			}
			$planned['live']     = $live;
			$planned['template'] = self::is_published_template( $state['post_type'], $state['status'] );
			$planned['require_preflight'] = $require_preflight;
			if ( $do_preflight ) {
				$post = get_post( $post_id );
				$preflight = WPCMCP_Elementor_Preflight::check_candidate( $post, $planned['elements'], $preflight_options, array_merge( $state, array( 'elements' => $planned['elements'] ) ) );
				if ( is_wp_error( $preflight ) ) {
					return $preflight;
				}
				$planned['preflight'] = $preflight;
				if ( $require_preflight && 'pass' !== $preflight['status'] ) {
					return WPCMCP_Elementor_Preflight::strict_error( $preflight );
				}
				$fresh_state = WPCMCP_Elementor_Document::state( $post_id );
				if ( is_wp_error( $fresh_state ) ) {
					return $fresh_state;
				}
				if ( WPCMCP_Guard::state_hash( $fresh_state ) !== WPCMCP_Guard::state_hash( $state ) ) {
					return self::error( 'wpcmcp_edit_conflict', __( 'The Elementor page changed during preflight. Read its state again before writing.', 'wp-control-mcp' ), 409 );
				}
			}
			$plan                = $planned;
			return $state;
		};

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => self::NAME,
				'operation'     => 'update',
				'resource_type' => WPCMCP_Elementor_Document::RESOURCE_TYPE,
				'resource_id'   => (string) $post_id,
				'input'         => $input,
				'read'          => $read,
				// The plan holds stored values, server IDs and settings that passed ED1's policy. Nothing else.
				'apply'         => static function () use ( $post_id, &$plan ) {
					if ( null === $plan ) {
						return self::error( 'wpcmcp_elementor_plan_missing', __( 'The batch was not planned.', 'wp-control-mcp' ), 500 );
					}
					return WPCMCP_Elementor_Support::save_exact( $post_id, $plan['elements'] );
				},
				// The tree must be exactly the planned one, everything else as before, and a live page must still render.
				'verify'        => static function ( $after, $before ) use ( $post_id, $preflight_options, $do_preflight, $require_preflight, &$plan ) {
					$expected             = $before;
					$expected['elements'] = $plan['elements'];
					if ( $after['elements'] !== $plan['elements'] || ! WPCMCP_Elementor_Document::same( $after, $expected ) ) {
						return false;
					}
					if ( $do_preflight ) {
						$stored_preflight = WPCMCP_Elementor_Preflight::check_candidate( get_post( $post_id ), $after['elements'], $preflight_options, $after );
						if ( is_wp_error( $stored_preflight ) ) {
							return $stored_preflight;
						}
						$plan['preflight'] = $stored_preflight;
						if ( $require_preflight && 'pass' !== $stored_preflight['status'] ) {
							return WPCMCP_Elementor_Preflight::strict_error( $stored_preflight, true );
						}
					}
					return $plan['live'] ? self::check_render( $post_id, $plan['elements'], $plan['new_ids'] ) : true;
				},
				'restore'       => static function ( $before ) use ( $post_id ) { return WPCMCP_Elementor_Document::restore( $post_id, $before ); },
				'same'          => static function ( $now, $before ) { return WPCMCP_Elementor_Document::same( $now, $before ); },
			)
		);
		if ( is_wp_error( $result ) ) {
			// The new tree was live until it was taken back, so a page cache may hold it.
			if ( 'wpcmcp_write_failed' === $result->get_error_code() && $plan && $plan['live'] && self::has_page_cache() ) {
				return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'cache_purge_suggested' => array( 'post_ids' => array( $post_id ) ) ) + (array) $result->get_error_data() );
			}
			return $result;
		}
		if ( null === $plan ) {
			return self::error( 'wpcmcp_elementor_plan_missing', __( 'The batch was not planned.', 'wp-control-mcp' ), 500 );
		}
		return self::answer( $post_id, $result, $plan );
	}

	/* Read exactly as WPCMCP_Guard::run_write() reads it. A difference would let a write skip the live checks. */
	private static function is_dry_run( $input ) {
		return isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
	}

	private static function is_confirmed( $input, $key ) {
		return isset( $input[ $key ] ) && true === $input[ $key ];
	}

	private static function is_live( $state ) {
		return in_array( $state['status'], self::LIVE_STATUSES, true );
	}

	/** Without the site-context module no cache is known. */
	private static function has_page_cache() {
		return class_exists( 'WPCMCP_Site_Context' ) && in_array( true, WPCMCP_Site_Context::cache_plugins(), true );
	}

	private static function is_published_template( $post_type, $status ) {
		return 'elementor_library' === $post_type && 'publish' === $status;
	}

	/** Drafts and live documents, never the kit. */
	private static function check_target( $state ) {
		if ( 'draft' !== $state['status'] && ! self::is_live( $state ) ) {
			return self::error( 'wpcmcp_elementor_status_refused', __( 'Only drafts and published, private or scheduled documents can be changed with this tool.', 'wp-control-mcp' ), 409 );
		}
		if ( 'elementor_library' === $state['post_type'] && ( (int) get_option( 'elementor_active_kit', 0 ) === $state['id'] || 'kit' === get_post_meta( $state['id'], '_elementor_template_type', true ) ) ) {
			return self::error( 'wpcmcp_elementor_kit_refused', __( 'The Elementor kit cannot be changed with this tool.', 'wp-control-mcp' ), 403 );
		}
		return true;
	}

	/** The rules that only a live document has. Nothing here writes. */
	private static function check_live( $state, $operations, $input, $dry ) {
		$type = get_post_type_object( $state['post_type'] );
		$cap  = is_object( $type ) && isset( $type->cap->publish_posts ) ? (string) $type->cap->publish_posts : '';
		if ( '' === $cap || ! current_user_can( $cap ) ) {
			return self::error( 'wpcmcp_publish_forbidden', __( 'Changing a live document needs the publish permission of its post type.', 'wp-control-mcp' ), 403 );
		}
		if ( count( $operations ) > self::MAX_LIVE_OPS ) {
			return self::error( 'wpcmcp_elementor_live_operations_limit', __( 'A live document takes at most 20 operations in one batch.', 'wp-control-mcp' ), 400 );
		}
		if ( ! $dry && ! self::is_confirmed( $input, 'confirm_live' ) ) {
			return self::error( 'wpcmcp_elementor_live_confirmation_required', __( 'This document is live. Set confirm_live to true to change it.', 'wp-control-mcp' ), 400 );
		}
		// Without a renderer the save could not be checked, so nothing is saved.
		if ( ! isset( \Elementor\Plugin::$instance->frontend ) || ! is_callable( array( \Elementor\Plugin::$instance->frontend, 'get_builder_content' ) ) ) {
			return self::error( 'wpcmcp_elementor_render_unavailable', __( 'Elementor cannot render this document, so a live change cannot be checked.', 'wp-control-mcp' ), 503 );
		}
		return true;
	}

	/**
	 * The page must render at least one element of the new tree, and every new element.
	 *
	 * @return true|WP_Error
	 */
	private static function check_render( $post_id, $elements, $new_ids ) {
		$html  = self::render( $post_id );
		$shown = static function ( $id ) use ( $html ) {
			return 1 === preg_match( '/\sdata-id=(["\'])' . preg_quote( $id, '/' ) . '\1/', $html );
		};
		if ( ! array_filter( self::ids( $elements ), $shown ) ) {
			return self::error( 'wpcmcp_elementor_render_failed', __( 'The changed document did not render.', 'wp-control-mcp' ), 500 );
		}
		foreach ( $new_ids as $id ) {
			if ( ! $shown( $id ) ) {
				return self::error( 'wpcmcp_elementor_render_missing', __( 'A new element did not render.', 'wp-control-mcp' ), 500 );
			}
		}
		return true;
	}

	/**
	 * Renders with the method that elementor-preview-check uses (PV1), here so that this module works without that one.
	 * An empty string means that nothing rendered. The HTML is never returned to the client.
	 */
	private static function render( $post_id ) {
		$documents = \Elementor\Plugin::$instance->documents;
		$current   = is_callable( array( $documents, 'get_current' ) ) ? $documents->get_current() : null;
		$had_post  = array_key_exists( 'post', $GLOBALS );
		$previous  = $had_post ? $GLOBALS['post'] : null;
		$post      = get_post( $post_id );
		// Elementor renders nothing for a password-protected post without the visitor's cookie. The user may edit it.
		$password = static function ( $required, $checked = null ) use ( $post_id ) {
			return is_object( $checked ) && (int) $checked->ID === $post_id ? false : $required;
		};
		$level    = ob_get_level();
		$html     = '';

		add_filter( 'post_password_required', $password, PHP_INT_MAX, 2 );
		ob_start();
		try {
			$GLOBALS['post'] = $post;
			if ( function_exists( 'setup_postdata' ) ) {
				setup_postdata( $post );
			}
			$html = \Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, false );
		} catch ( Throwable $error ) {
			unset( $error ); // Its message can hold paths. A page that throws did not render.
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			remove_filter( 'post_password_required', $password, PHP_INT_MAX );
			if ( $had_post ) {
				$GLOBALS['post'] = $previous;
			} else {
				unset( $GLOBALS['post'] );
			}
			if ( is_object( $previous ) && function_exists( 'setup_postdata' ) ) {
				setup_postdata( $previous );
			} elseif ( function_exists( 'wp_reset_postdata' ) ) {
				wp_reset_postdata();
			}
			// A render that threw leaves its document as the current one.
			for ( $i = 0; $i < 10 && is_callable( array( $documents, 'restore_document' ) ) && is_callable( array( $documents, 'get_current' ) ) && $documents->get_current() !== $current; $i++ ) {
				$documents->restore_document();
			}
			// Rendering fills the element cache with what this user sees. Visitors get their own.
			delete_post_meta( $post_id, '_elementor_element_cache' );
		}
		return is_string( $html ) ? $html : '';
	}

	private static function answer( $post_id, $result, $plan ) {
		$applied = true === $result['applied'];
		$changed = array_map( 'strval', array_keys( $applied ? $plan['changed'] : $plan['changed_existing'] ) );
		$answer  = array(
			'applied'           => $applied,
			'dry_run'           => (bool) $result['dry_run'],
			'state_hash'        => $result['state_hash'],
			'checkpoint_id'     => (int) $result['checkpoint_id'],
			'audit_request_id'  => (string) $result['audit_request_id'],
			'css_regenerated'   => $applied, // save_exact() fails the write when the CSS cannot be built.
			'element_count'     => $plan['counts']['elements_after'],
			'id_map'            => (object) ( $applied ? $plan['refs'] : array() ), // Always an object, also for refs such as "0".
			'changed_ids'       => array_slice( $changed, 0, self::MAX_REPORTED ),
			'changed_total'     => count( $changed ),
			'changed_truncated' => count( $changed ) > self::MAX_REPORTED,
			'before'            => self::view( $result['before'] ),
			'after'             => self::view( $result['after'] ),
			'live'              => $plan['live'],
		);
		if ( $plan['live'] ) {
			$answer['url'] = (string) get_permalink( $post_id );
		}
		if ( $plan['template'] ) {
			$answer['affects'] = 'template';
		}
		// Nothing is purged here.
		if ( $applied && $plan['live'] && self::has_page_cache() ) {
			$answer['cache_purge_suggested'] = array( 'post_ids' => array( $post_id ) );
		}
		if ( ! $applied ) {
			$warnings = array_slice( $plan['warnings'], 0, self::MAX_WARNINGS );
			if ( $plan['live'] && $plan['large_delete_at'] ) {
				array_unshift( $warnings, __( 'This batch deletes more than half of the elements. Applying it also needs confirm_large_delete: true.', 'wp-control-mcp' ) );
			}
			if ( $plan['live'] ) {
				array_unshift( $warnings, __( 'This document is live. Applying the batch needs confirm_live: true.', 'wp-control-mcp' ) );
			}
			// New IDs are made again when the batch is applied, so only existing ones are listed here.
			if ( $plan['counts']['added'] || $plan['counts']['duplicated'] ) {
				array_unshift( $warnings, __( 'New elements get their IDs when the batch is applied.', 'wp-control-mcp' ) );
			}
			$answer['plan'] = array(
				'counts'      => $plan['counts'],
				'changed_ids' => $answer['changed_ids'],
				'warnings'    => $warnings,
			);
		}
		if ( isset( $plan['preflight'] ) && is_array( $plan['preflight'] ) ) {
			$answer['preflight'] = $plan['preflight'];
		}
		return $answer;
	}

	/** ED1's public view, with the two free texts cut so that the answer stays small. */
	private static function view( $state ) {
		$view = WPCMCP_Elementor_Document::public_view( $state );
		foreach ( array( 'title', 'template' ) as $key ) {
			if ( preg_match( '/\A.{' . self::MAX_TITLE . '}/us', $view[ $key ], $match ) ) {
				$view[ $key ] = $match[0];
			}
		}
		return $view;
	}

	/* ---- Planning. Nothing here writes. ---- */

	/**
	 * @return array|WP_Error The planned tree with what changed, or the error of the first invalid operation.
	 */
	private static function plan( $current, $operations ) {
		$ctx = array(
			'tree'             => $current,
			'used'             => array(), // Every ID that was or is in the tree. A deleted ID is not given out again.
			'refs'             => array(),
			'copies'           => array(),
			'existing'         => array(),
			'changed'          => array(),
			'changed_existing' => array(),
			'warnings'         => array(),
			'counts'           => array( 'added' => 0, 'updated' => 0, 'moved' => 0, 'duplicated' => 0, 'deleted' => 0 ),
			'removed'          => 0, // Deleted elements that were on the page before the batch.
		);
		$original = self::ids( $current );
		foreach ( $original as $id ) {
			$ctx['used'][ $id ]     = true;
			$ctx['existing'][ $id ] = true;
		}
		$large_delete_at = 0; // The number of the operation that took the deletes past half of the page.

		foreach ( $operations as $number => $operation ) {
			$index = $number + 1; // Operations are counted from 1.
			$done  = self::operation( $ctx, $operation );
			if ( ! is_wp_error( $done ) ) {
				// Limits of the whole tree and the types of new and changed elements. A checked copy counts as known.
				$done = WPCMCP_Elementor_Policy::check_tree( $ctx['tree'], array_merge( $current, $ctx['copies'] ) );
			}
			if ( is_wp_error( $done ) ) {
				return self::at( $done, $index );
			}
			// All deletes of the batch count together, so that splitting one does not avoid the confirmation.
			if ( ! $large_delete_at && $ctx['removed'] * 2 > count( $original ) ) {
				$large_delete_at = $index;
			}
		}

		$elements = WPCMCP_Elementor_Support::as_stored( $ctx['tree'] );
		if ( is_wp_error( $elements ) ) {
			return $elements;
		}
		$ctx['counts']['elements_before'] = count( $original );
		$ctx['counts']['elements_after']  = count( self::ids( $elements ) );

		return array(
			'elements'         => $elements,
			'refs'             => $ctx['refs'],
			'changed'          => $ctx['changed'],
			'changed_existing' => $ctx['changed_existing'],
			'warnings'         => $ctx['warnings'],
			'counts'           => $ctx['counts'],
			'new_ids'          => array_values( array_diff( self::ids( $elements ), $original ) ),
			'large_delete_at'  => $large_delete_at,
		);
	}

	private static function operation( &$ctx, $operation ) {
		$op = is_array( $operation ) && isset( $operation['op'] ) && is_string( $operation['op'] ) ? $operation['op'] : '';
		if ( ! isset( self::KEYS[ $op ] ) || array_diff( array_keys( $operation ), self::KEYS[ $op ], array( 'op' ) ) ) {
			return self::invalid( __( 'Unknown operation, or a key that this operation does not take.', 'wp-control-mcp' ) );
		}
		switch ( $op ) {
			case 'add':
				return self::add( $ctx, $operation );
			case 'update':
				return self::update( $ctx, $operation );
			case 'move':
				return self::move( $ctx, $operation );
			case 'duplicate':
				return self::duplicate( $ctx, $operation );
		}
		return self::delete( $ctx, $operation );
	}

	private static function add( &$ctx, $operation ) {
		$parent = self::parent_path( $ctx, $operation );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$spec    = isset( $operation['element'] ) ? $operation['element'] : null;
		$inner   = array() !== $parent;
		$refs    = array();
		$element = self::build( $ctx, $spec, $inner, 1, $refs );
		if ( is_wp_error( $element ) ) {
			return $element;
		}
		$placed = self::insert( $ctx, $parent, $operation, $element );
		if ( is_wp_error( $placed ) ) {
			return $placed;
		}
		// Refs become usable only after their own add.
		foreach ( $refs as $ref => $id ) {
			$ctx['refs'][ $ref ] = $id;
		}
		foreach ( self::ids( array( $element ) ) as $id ) {
			$ctx['changed'][ $id ] = true;
			++$ctx['counts']['added'];
		}
		return true;
	}

	/** A new element from a client description. The server sets the ID and every structural key. */
	private static function build( &$ctx, $spec, $inner, $depth, &$refs ) {
		if ( is_array( $spec ) && array_key_exists( 'id', $spec ) ) {
			return self::error( 'wpcmcp_elementor_client_id', __( 'The server makes element IDs. Use ref to name a new element.', 'wp-control-mcp' ), 400 );
		}
		if ( ! is_array( $spec ) || array_diff( array_keys( $spec ), array( 'type', 'settings', 'children', 'ref' ) ) || $depth > WPCMCP_Elementor_Policy::MAX_DEPTH ) {
			return self::invalid( __( 'element takes type, settings, children and ref, at most 12 levels deep.', 'wp-control-mcp' ) );
		}
		if ( count( $ctx['used'] ) > WPCMCP_Elementor_Policy::MAX_ELEMENTS * 2 ) {
			return self::invalid( __( 'The batch makes too many elements.', 'wp-control-mcp' ) );
		}
		$type = isset( $spec['type'] ) ? $spec['type'] : '';
		if ( ! WPCMCP_Elementor_Policy::widget_allowed( $type ) ) {
			return self::not_allowed();
		}
		$settings = isset( $spec['settings'] ) ? self::client_settings( $type, $spec['settings'] ) : array();
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		$children = isset( $spec['children'] ) ? $spec['children'] : array();
		if ( ! self::is_list( $children ) || ( $children && 'container' !== $type ) ) {
			return self::invalid( __( 'children must be a list, and only a container has them.', 'wp-control-mcp' ) );
		}

		$id      = self::new_id( $ctx );
		$element = 'container' === $type
			? array( 'id' => $id, 'elType' => 'container', 'settings' => $settings, 'elements' => array(), 'isInner' => (bool) $inner )
			: array( 'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings, 'elements' => array(), 'isInner' => false );

		if ( array_key_exists( 'ref', $spec ) ) {
			$ref = $spec['ref'];
			if ( ! is_string( $ref ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,32}\z/', $ref ) || isset( $ctx['refs'][ $ref ] ) || isset( $refs[ $ref ] ) || count( $ctx['refs'] ) + count( $refs ) >= self::MAX_REFS ) {
				return self::error( 'wpcmcp_elementor_ref_invalid', __( 'A ref must be new, 1 to 32 letters, digits, hyphens or underscores, with at most 60 refs in a batch.', 'wp-control-mcp' ), 400 );
			}
			$refs[ $ref ] = $id;
		}
		foreach ( $children as $child ) {
			$built = self::build( $ctx, $child, true, $depth + 1, $refs );
			if ( is_wp_error( $built ) ) {
				return $built;
			}
			$element['elements'][] = $built;
		}
		return $element;
	}

	private static function update( &$ctx, $operation ) {
		$path = self::target_path( $ctx, $operation );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = self::get( $ctx['tree'], $path );
		$type    = 'widget' === self::el_type( $element ) ? ( isset( $element['widgetType'] ) ? $element['widgetType'] : '' ) : self::el_type( $element );
		// Legacy sections and columns take settings changes only. A widget with such a type name is not one.
		$legacy = in_array( self::el_type( $element ), WPCMCP_Elementor_Policy::LEGACY, true );
		if ( ! $legacy && ( in_array( $type, WPCMCP_Elementor_Policy::LEGACY, true ) || ! WPCMCP_Elementor_Policy::widget_allowed( $type ) ) ) {
			return self::not_allowed();
		}
		$patch = isset( $operation['settings'] ) ? $operation['settings'] : array();
		$unset = isset( $operation['unset'] ) ? $operation['unset'] : array();
		if ( ! is_array( $patch ) || ! self::is_list( $unset ) || ( ! $patch && ! $unset ) ) {
			return self::invalid( __( 'update needs settings to merge or a list of keys in unset.', 'wp-control-mcp' ) );
		}
		$before = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
		$after  = $before;
		foreach ( $unset as $key ) {
			// Keys that start with "__" hold the links to global styles and dynamic tags.
			if ( ! is_string( $key ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,128}\z/', $key ) || 0 === strpos( $key, '__' ) || array_key_exists( $key, $patch ) ) {
				return self::invalid( __( 'unset takes setting keys that settings does not name, and none that start with "__".', 'wp-control-mcp' ) );
			}
			if ( WPCMCP_Elementor_Policy::has_listed_keys( $type ) && null === WPCMCP_Elementor_Policy::control_rule( $type, $key ) ) {
				return self::error( 'wpcmcp_elementor_setting_blocked', __( 'This setting cannot be written on this element type.', 'wp-control-mcp' ), 400 );
			}
			if ( ! array_key_exists( $key, $after ) ) {
				/* translators: %s: setting key. */
				$ctx['warnings'][] = sprintf( __( 'unset: "%s" is not set on this element.', 'wp-control-mcp' ), $key );
			}
			unset( $after[ $key ] );
		}
		if ( $patch ) {
			$clean = self::client_settings( $type, $patch );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$after = self::merge( $after, $clean );
			$media = self::check_merged_media( $type, $clean, $after );
			if ( is_wp_error( $media ) ) {
				return $media;
			}
			// A partial object can be valid alone and wrong together with the stored rest, such as a unit without its sizes.
			if ( WPCMCP_Elementor_Policy::has_listed_keys( $type ) ) {
				foreach ( array_keys( $clean ) as $key ) {
					$valid = WPCMCP_Elementor_Policy::check_listed_value( $type, (string) $key, $after[ $key ] );
					if ( is_wp_error( $valid ) ) {
						return $valid;
					}
				}
			}
			if ( 'section' === $type && isset( $clean['structure'] ) ) {
				$columns = 0;
				foreach ( isset( $element['elements'] ) && is_array( $element['elements'] ) ? $element['elements'] : array() as $child ) {
					$columns += is_array( $child ) && 'column' === self::el_type( $child ) ? 1 : 0;
				}
				if ( ! WPCMCP_Elementor_Policy::structure_fits( (string) $clean['structure'], $columns ) ) {
					return self::error( 'wpcmcp_elementor_setting_invalid', __( 'structure does not fit the number of columns in this section.', 'wp-control-mcp' ), 400 );
				}
			}
		}
		// A patch is merged into the stored value, so it could change a dynamic value without naming its type.
		$old = self::dynamic_values( $before );
		foreach ( self::dynamic_values( $after ) as $where => $value ) {
			if ( ! array_key_exists( $where, $old ) || $old[ $where ] !== $value ) {
				return self::error( 'wpcmcp_elementor_setting_blocked', __( 'Dynamic tags cannot be added or changed here. Leave them out of the patch, or replace one with a plain value.', 'wp-control-mcp' ), 400 );
			}
		}

		$element['settings'] = $after;
		self::set( $ctx['tree'], $path, $element );
		self::changed( $ctx, (string) $element['id'] );
		++$ctx['counts']['updated'];
		return true;
	}

	private static function move( &$ctx, $operation ) {
		$path = self::target_path( $ctx, $operation );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = self::get( $ctx['tree'], $path );
		$id      = (string) $element['id'];
		$parent  = self::parent_path( $ctx, $operation, self::el_type( $element ) );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		if ( array_slice( $parent, 0, count( $path ) ) === $path ) {
			return self::error( 'wpcmcp_elementor_move_into_self', __( 'An element cannot be moved into itself or its own descendant.', 'wp-control-mcp' ), 400 );
		}
		// An inner section belongs in a column, and its isInner flag cannot be changed here.
		if ( 'section' === self::el_type( $element ) && ! empty( $element['isInner'] ) ) {
			return self::error( 'wpcmcp_elementor_parent_invalid', __( 'An inner section cannot be moved to the document root.', 'wp-control-mcp' ), 400 );
		}
		$parent_id = $parent ? (string) self::get( $ctx['tree'], $parent )['id'] : '';
		self::remove( $ctx['tree'], $path );
		// Removing shifts the paths behind it.
		$parent = '' === $parent_id ? array() : self::find( $ctx['tree'], $parent_id )[0];

		if ( 'container' === self::el_type( $element ) && ! empty( $element['isInner'] ) !== ( array() !== $parent ) ) {
			$element['isInner'] = array() !== $parent;
		}
		$placed = self::insert( $ctx, $parent, $operation, $element );
		if ( is_wp_error( $placed ) ) {
			return $placed;
		}
		self::changed( $ctx, $id );
		++$ctx['counts']['moved'];
		return true;
	}

	private static function duplicate( &$ctx, $operation ) {
		$path = self::target_path( $ctx, $operation );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = self::get( $ctx['tree'], $path );
		if ( self::holds_uncopyable( $element ) ) {
			return self::error( 'wpcmcp_elementor_duplicate_refused', __( 'This element is or holds an HTML, form, shortcode, template, global, code or atomic widget, which cannot be duplicated.', 'wp-control-mcp' ), 400 );
		}
		$copy     = self::renumber( $ctx, $element );
		$position = array_pop( $path );
		self::splice( $ctx['tree'], $path, $position + 1, 0, array( $copy ) );
		$ctx['copies'][] = $copy;

		foreach ( self::ids( array( $copy ) ) as $id ) {
			$ctx['changed'][ $id ] = true;
			++$ctx['counts']['duplicated'];
		}
		return true;
	}

	private static function delete( &$ctx, $operation ) {
		$path = self::target_path( $ctx, $operation );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element  = self::get( $ctx['tree'], $path );
		$ids      = self::ids( array( $element ) );
		$expected = self::number( $operation, 'expected_descendants' );
		if ( count( $ids ) - 1 !== $expected ) {
			return new WP_Error(
				'wpcmcp_elementor_descendants_mismatch',
				__( 'expected_descendants does not match the number of elements inside this element.', 'wp-control-mcp' ),
				array( 'status' => 409, 'descendants' => count( $ids ) - 1 )
			);
		}
		self::remove( $ctx['tree'], $path );
		foreach ( $ids as $id ) {
			self::changed( $ctx, $id );
			++$ctx['counts']['deleted'];
			$ctx['removed'] += isset( $ctx['existing'][ $id ] ) ? 1 : 0;
		}
		return true;
	}

	/* ---- Client values. ---- */

	/** The only way client settings enter the tree. */
	private static function client_settings( $type, $settings ) {
		if ( self::has_script( $settings ) ) {
			return self::error( 'wpcmcp_elementor_setting_unsafe', __( 'The Elementor setting contains blocked executable markup.', 'wp-control-mcp' ), 400 );
		}
		return WPCMCP_Elementor_Policy::check_settings( $type, $settings );
	}

	/* kses would strip the tags and keep the code as text, so a script is refused and not silently rewritten. */
	private static function has_script( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_script( $item ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && 1 === preg_match( '#<\s*/?\s*script\b#i', $value );
	}

	/**
	 * A patch can set only the ID of a stored media value, and then the check of the patch alone sees no media. Every value
	 * with an ID and a URL that the patch touched must still point at an attachment.
	 */
	private static function check_merged_media( $type, $patch, $merged ) {
		foreach ( $patch as $key => $value ) {
			if ( ! is_array( $value ) || ! isset( $merged[ $key ] ) || ! is_array( $merged[ $key ] ) ) {
				continue;
			}
			if ( array_key_exists( 'id', $value ) && array_key_exists( 'url', $merged[ $key ] ) ) {
				// Only the attachment is checked here. A type with a reviewed key list has no "image" key.
				$checked = WPCMCP_Elementor_Policy::check_settings( WPCMCP_Elementor_Policy::has_listed_keys( $type ) ? 'image' : $type, array( 'image' => array( 'id' => $merged[ $key ]['id'], 'url' => '' ) ) );
				if ( is_wp_error( $checked ) ) {
					return $checked;
				}
			}
			$deeper = self::check_merged_media( $type, $value, $merged[ $key ] );
			if ( is_wp_error( $deeper ) ) {
				return $deeper;
			}
		}
		return true;
	}

	/** Like elementor-update-widget: objects are merged, lists and plain values are replaced. JSON {} arrives as array() and changes no stored object. */
	private static function merge( $base, $patch ) {
		foreach ( $patch as $key => $value ) {
			if ( is_array( $value ) && ( array() === $value || ! self::is_list( $value ) ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list( $base[ $key ] ) ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	private static function dynamic_values( $settings, $path = '' ) {
		$found = array();
		foreach ( $settings as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			$here = $path . '/' . $key;
			if ( isset( $value['$$type'] ) && 'dynamic' === $value['$$type'] ) {
				$found[ $here ] = $value;
			} else {
				$found += self::dynamic_values( $value, $here );
			}
		}
		return $found;
	}

	/* ---- The tree. A path is the list of child positions from the root. ---- */

	/** The path of the element that element_id or @ref names. */
	private static function target_path( &$ctx, $operation ) {
		$path = self::resolve( $ctx, isset( $operation['element_id'] ) ? $operation['element_id'] : null );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$element = self::get( $ctx['tree'], $path );
		if ( 0 === strpos( self::el_type( $element ), 'e-' ) || ( isset( $element['widgetType'] ) && 0 === strpos( (string) $element['widgetType'], 'e-' ) ) ) {
			return self::error( 'wpcmcp_elementor_atomic', __( 'Atomic elements are changed with the Elementor V4 abilities, not with this tool.', 'wp-control-mcp' ), 400 );
		}
		if ( count( $path ) > 1 && 'widget' === self::el_type( self::get( $ctx['tree'], array_slice( $path, 0, -1 ) ) ) ) {
			return self::error( 'wpcmcp_elementor_widget_child', __( 'The direct children of a widget cannot be changed here.', 'wp-control-mcp' ), 400 );
		}
		return $path;
	}

	/** The path of parent_id ("document" is the root), when it may hold the element. */
	private static function parent_path( &$ctx, $operation, $kind = null ) {
		$parent_id = isset( $operation['parent_id'] ) ? $operation['parent_id'] : null;
		$path      = array();
		$holder    = 'document';
		if ( 'document' !== $parent_id ) {
			$path = self::resolve( $ctx, $parent_id );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			$holder = self::el_type( self::get( $ctx['tree'], $path ) );
		}
		if ( null === $kind ) {
			$spec = isset( $operation['element'] ) && is_array( $operation['element'] ) && isset( $operation['element']['type'] ) ? $operation['element']['type'] : '';
			$kind = 'container' === $spec ? 'container' : 'widget';
		}
		if ( ! isset( self::CHILDREN[ $holder ] ) || ! in_array( $kind, self::CHILDREN[ $holder ], true ) ) {
			return self::error( 'wpcmcp_elementor_parent_invalid', __( 'This parent cannot hold the element. A widget holds nothing, and only containers go at the document root.', 'wp-control-mcp' ), 400 );
		}
		return $path;
	}

	/** An ID or @ref to the path of exactly one element. */
	private static function resolve( &$ctx, $id ) {
		if ( is_string( $id ) && 0 === strpos( $id, '@' ) ) {
			$ref = substr( $id, 1 );
			if ( ! isset( $ctx['refs'][ $ref ] ) ) {
				return self::error( 'wpcmcp_elementor_ref_unknown', __( 'This ref was not defined by an earlier add.', 'wp-control-mcp' ), 400 );
			}
			$id = $ctx['refs'][ $ref ];
		}
		$paths = is_string( $id ) && '' !== $id ? self::find( $ctx['tree'], $id ) : array();
		if ( ! $paths ) {
			return self::error( 'wpcmcp_elementor_element_not_found', __( 'No element with this ID is on the page.', 'wp-control-mcp' ), 404 );
		}
		if ( 1 !== count( $paths ) ) {
			return self::error( 'wpcmcp_elementor_id_not_unique', __( 'More than one element has this ID.', 'wp-control-mcp' ), 409 );
		}
		return $paths[0];
	}

	private static function find( $elements, $id, $prefix = array() ) {
		$paths = array();
		foreach ( $elements as $position => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$path = array_merge( $prefix, array( $position ) );
			if ( isset( $element['id'] ) && (string) $element['id'] === $id ) {
				$paths[] = $path;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$paths = array_merge( $paths, self::find( $element['elements'], $id, $path ) );
			}
		}
		return $paths;
	}

	private static function get( $tree, $path ) {
		$element = $tree[ array_shift( $path ) ];
		foreach ( $path as $position ) {
			$element = $element['elements'][ $position ];
		}
		return $element;
	}

	private static function set( &$tree, $path, $element ) {
		$position = array_pop( $path );
		self::splice( $tree, $path, $position, 1, array( $element ) );
	}

	private static function remove( &$tree, $path ) {
		$position = array_pop( $path );
		self::splice( $tree, $path, $position, 1, array() );
	}

	/** array_splice() on the child list of the element at $parent, or on the root list. */
	private static function splice( &$tree, $parent, $position, $length, $insert ) {
		if ( ! $parent ) {
			array_splice( $tree, $position, $length, $insert );
			return;
		}
		$next = array_shift( $parent );
		if ( ! isset( $tree[ $next ]['elements'] ) ) {
			$tree[ $next ]['elements'] = array();
		}
		self::splice( $tree[ $next ]['elements'], $parent, $position, $length, $insert );
	}

	/** Put an element at operation.position in the child list of $parent. */
	private static function insert( &$ctx, $parent, $operation, $element ) {
		$list     = $parent ? self::get( $ctx['tree'], $parent ) : array( 'elements' => $ctx['tree'] );
		$count    = isset( $list['elements'] ) && is_array( $list['elements'] ) ? count( $list['elements'] ) : 0;
		$position = self::number( $operation, 'position' );
		if ( null === $position || $position < 0 || $position > $count ) {
			return new WP_Error(
				'wpcmcp_elementor_position_invalid',
				__( 'position must be from 0 to the number of children of the parent.', 'wp-control-mcp' ),
				array( 'status' => 400, 'maximum' => $count )
			);
		}
		self::splice( $ctx['tree'], $parent, $position, 0, array( $element ) );
		return true;
	}

	/** A copy with a new ID on every element. Settings stay as they are. */
	private static function renumber( &$ctx, $element ) {
		$element['id'] = self::new_id( $ctx );
		if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
			foreach ( $element['elements'] as $position => $child ) {
				$element['elements'][ $position ] = self::renumber( $ctx, $child );
			}
		}
		return $element;
	}

	private static function new_id( &$ctx ) {
		do {
			$id = substr( bin2hex( random_bytes( 4 ) ), 0, 7 );
		} while ( isset( $ctx['used'][ $id ] ) );
		$ctx['used'][ $id ] = true;
		return $id;
	}

	private static function holds_uncopyable( $element ) {
		$el_type = self::el_type( $element );
		$widget  = isset( $element['widgetType'] ) ? (string) $element['widgetType'] : '';
		if ( in_array( $widget, self::NEVER_COPY, true ) || 0 === strpos( $widget, 'wp-widget-' ) || 0 === strpos( $widget, 'e-' ) || 0 === strpos( $el_type, 'e-' ) ) {
			return true;
		}
		foreach ( isset( $element['elements'] ) && is_array( $element['elements'] ) ? $element['elements'] : array() as $child ) {
			if ( ! is_array( $child ) || self::holds_uncopyable( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/** The IDs of these elements and all their descendants. */
	private static function ids( $elements ) {
		$ids = array();
		foreach ( is_array( $elements ) ? $elements : array() as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$ids[] = isset( $element['id'] ) ? (string) $element['id'] : '';
			if ( isset( $element['elements'] ) ) {
				$ids = array_merge( $ids, self::ids( $element['elements'] ) );
			}
		}
		return $ids;
	}

	private static function changed( &$ctx, $id ) {
		$ctx['changed'][ $id ] = true;
		if ( isset( $ctx['existing'][ $id ] ) ) {
			$ctx['changed_existing'][ $id ] = true;
		}
	}

	private static function el_type( $element ) {
		return isset( $element['elType'] ) && is_string( $element['elType'] ) ? $element['elType'] : '';
	}

	/** An integer, also as a string of digits with an optional minus sign. Null when it is neither. */
	private static function number( $operation, $key ) {
		$value = isset( $operation[ $key ] ) ? $operation[ $key ] : null;
		return is_int( $value ) || ( is_string( $value ) && preg_match( '/\A-?[0-9]{1,6}\z/', $value ) ) ? (int) $value : null;
	}

	private static function is_list( $value ) {
		return is_array( $value ) && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}

	/* ---- Errors and schemas. ---- */

	/** The same error with the number of the operation that caused it. */
	private static function at( $error, $index ) {
		$data                    = $error->get_error_data();
		$data                    = is_array( $data ) ? $data : array( 'status' => 400 );
		$data['operation_index'] = $index;
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	private static function not_allowed() {
		return self::error( 'wpcmcp_elementor_widget_not_allowed', __( 'Elements of this type cannot be added or updated here. They can only be moved, duplicated or deleted.', 'wp-control-mcp' ), 400 );
	}

	private static function invalid( $message ) {
		return self::error( 'wpcmcp_elementor_operation_invalid', $message, 400 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	/* Not translated: modules load before the text domain may be used. Operations are checked by hand, to report their number. */
	private static function input_schema() {
		$templates = class_exists( 'WPCMCP_Elementor_Preflight' ) ? WPCMCP_Elementor_Preflight::TEMPLATES : array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
		$sidebars  = class_exists( 'WPCMCP_Elementor_Preflight' ) ? WPCMCP_Elementor_Preflight::SIDEBARS : array( 'default', 'no-sidebar', 'left-sidebar', 'right-sidebar', 'both-sidebars', 'narrow-left-sidebar', 'narrow-right-sidebar' );
		return WPCMCP_Guard::write_schema(
			array(
				'post_id'              => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'A page or template built with Elementor.' ),
				'require_preflight'    => array( 'type' => 'boolean', 'description' => 'Render and inspect the planned candidate before apply, then verify the saved result; any failed or incomplete result blocks or restores the write.' ),
				'expected_template'    => array( 'type' => 'string', 'enum' => $templates ),
				'expected_sidebar'     => array( 'type' => 'string', 'enum' => $sidebars ),
				'confirm_live'         => array( 'type' => 'boolean', 'description' => 'Also needed to apply to a published, private or scheduled document.' ),
				'confirm_large_delete' => array( 'type' => 'boolean', 'description' => 'Also needed when the batch deletes more than half of the elements of a live document.' ),
				'operations' => array(
					'type'        => 'array',
					'minItems'    => 1,
					'maxItems'    => self::MAX_OPERATIONS,
					'description' => 'At most 20 on a live document. Applied in order, all or nothing. Errors count operations from 1. add: parent_id, position, element. update: element_id, settings and/or unset. move: element_id, parent_id, position. duplicate: element_id (copy goes right after). delete: element_id, expected_descendants.',
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'op'                   => array( 'type' => 'string', 'enum' => array_keys( self::KEYS ) ),
							'element_id'           => array( 'type' => 'string', 'description' => 'An element ID, or @ref of an earlier add.' ),
							'parent_id'            => array( 'type' => 'string', 'description' => '"document", an element ID, or @ref. Only containers go at the document root.' ),
							'position'             => array( 'type' => 'integer', 'description' => '0 to the number of children. For move, counted after the element is taken out.' ),
							'element'              => array( 'type' => 'object', 'additionalProperties' => true, 'description' => '{type, settings?, children?, ref?}. type is container or an allowed widget. The server makes the IDs.' ),
							'settings'             => array( 'type' => 'object', 'additionalProperties' => true, 'description' => 'Merged into the settings; lists are replaced. Legacy sections and columns take layout, background, spacing, visibility and css_classes keys; nav-menu takes reviewed keys only.' ),
							'unset'                => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
							'expected_descendants' => array( 'type' => 'integer', 'description' => 'Number of elements inside the deleted one, at any depth.' ),
						),
						'required'             => array( 'op' ),
						'additionalProperties' => true,
					),
				),
			),
			array( 'post_id', 'operations' )
		);
	}

	private static function output_schema() {
		$view = array(
			'type'                 => 'object',
			'properties'           => array(
				'state_hash'    => array( 'type' => 'string' ),
				'status'        => array( 'type' => 'string' ),
				'title'         => array( 'type' => 'string' ),
				'element_count' => array( 'type' => 'integer' ),
				'template'      => array( 'type' => 'string' ),
			),
			'required'             => array( 'state_hash', 'status', 'title', 'element_count', 'template' ),
			'additionalProperties' => false,
		);
		$list       = array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
		$properties = array(
			'applied'           => array( 'type' => 'boolean' ),
			'dry_run'           => array( 'type' => 'boolean' ),
			'state_hash'        => array( 'type' => 'string' ),
			'checkpoint_id'     => array( 'type' => 'integer' ),
			'audit_request_id'  => array( 'type' => 'string' ),
			'css_regenerated'   => array( 'type' => 'boolean' ),
			'element_count'     => array( 'type' => 'integer' ),
			'id_map'            => array( 'type' => 'object', 'additionalProperties' => true ),
			'changed_ids'       => $list,
			'changed_total'     => array( 'type' => 'integer' ),
			'changed_truncated' => array( 'type' => 'boolean' ),
			'before'            => $view,
			'after'             => $view,
			'live'              => array( 'type' => 'boolean' ),
		);
		$required                            = array_keys( $properties );
		$properties['url']                   = array( 'type' => 'string' );
		$properties['affects']               = array( 'type' => 'string', 'enum' => array( 'template' ) );
		$properties['cache_purge_suggested'] = array(
			'type'                 => 'object',
			'properties'           => array( 'post_ids' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ) ),
			'required'             => array( 'post_ids' ),
			'additionalProperties' => false,
		);
		$properties['plan']                  = array(
			'type'                 => 'object',
			'properties'           => array(
				'counts'      => array( 'type' => 'object', 'additionalProperties' => true ),
				'changed_ids' => $list,
				'warnings'    => $list,
			),
			'required'             => array( 'counts', 'changed_ids', 'warnings' ),
			'additionalProperties' => false,
		);
		$properties['preflight'] = class_exists( 'WPCMCP_Elementor_Preflight' ) ? WPCMCP_Elementor_Preflight::output_schema() : array( 'type' => 'object', 'additionalProperties' => true );
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}
}
