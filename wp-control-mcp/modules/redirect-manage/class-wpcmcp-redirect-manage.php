<?php
/**
 * R01: change and delete one plain URL redirect in the Redirection plugin. Listing and creating stay in
 * class-wpcmcp-redirect-abilities.php. Task: docs/tasks/R01.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Redirect_Manage {
	const CAPABILITY = 'manage_options';

	/* Loaded before the text domain may be used, so these definitions are not translated. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'redirect-update',
				'label'         => 'Update Redirect',
				'description'   => 'Changes one plain URL redirect in the Redirection plugin: its source, target, action code or enabled state. Only the fields you pass change; hits and the other settings are kept. Call with dry_run=true first to get the redirect state_hash, then with confirm=true and that hash. Refuses a change that would create a duplicate or a loop, and conditional redirects. Get the ID from redirect-list.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'update_redirect' ),
				'input_schema'  => WPCMCP_Guard::write_schema( self::update_properties(), array( 'id' ) ),
				'output_schema' => self::write_output(),
				'keywords'      => array( 'redirect', 'redirection', 'update', 'edit', 'source', 'target', 'code', 'enable', 'disable' ),
			),
			array(
				'name'          => 'redirect-delete',
				'label'         => 'Delete Redirect',
				'description'   => 'Deletes one plain URL redirect in the Redirection plugin by ID. Call with dry_run=true first to get the redirect state_hash, then with confirm=true and that hash. If the check after the delete fails, the redirect is recreated under a new ID. Get the ID from redirect-list.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'delete_redirect' ),
				'input_schema'  => WPCMCP_Guard::write_schema( array( 'id' => self::id_property() ), array( 'id' ) ),
				'output_schema' => self::write_output(),
				'keywords'      => array( 'redirect', 'redirection', 'delete', 'remove' ),
				'destructive'   => true,
			),
		);
	}

	public static function update_redirect( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$available = WPCMCP_Redirect_Support::ensure_redirection_available();
		if ( is_wp_error( $available ) ) {
			return $available;
		}
		$changes = array_intersect_key( $input, array_flip( array( 'source', 'target', 'code', 'enabled' ) ) );
		if ( array() === $changes ) {
			return new WP_Error( 'wpcmcp_redirect_no_changes', __( 'Pass at least one of source, target, code or enabled.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$id  = self::id_from( $input );
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$raw = self::find( $all, $id );
		if ( null === $raw ) {
			return self::not_found();
		}
		if ( ! self::is_plain( $raw ) ) {
			return self::unsupported();
		}

		$current  = self::state_of( $raw );
		$proposed = self::proposed( $current, $changes );
		if ( is_wp_error( $proposed ) ) {
			return $proposed;
		}
		$conflict = self::conflict( $all, $id, $current, $proposed );
		if ( null !== $conflict ) {
			return $conflict;
		}

		$applied = null;
		return WPCMCP_Guard::run_write(
			array(
				'ability'       => 'redirect-update',
				'operation'     => 'update',
				'resource_type' => 'redirect',
				'resource_id'   => (string) $id,
				'input'         => $input,
				'read'          => static function () use ( $id ) {
					return self::read_state( $id );
				},
				'apply'         => static function ( $before ) use ( $id, $changes, &$applied ) {
					// Built from the state the guard read, which is the one the hash was checked against.
					$applied = self::proposed( $before, $changes );
					return is_wp_error( $applied ) ? $applied : self::send_change( $id, $before, $applied );
				},
				'verify'        => static function ( $after ) use ( &$applied ) {
					return self::same_rule( $after, $applied ) ? true : self::verification_failed();
				},
				'restore'       => static function ( $before ) use ( $id ) {
					if ( empty( $before['exists'] ) ) {
						return true;
					}
					$now  = self::read_state( $id );
					$sent = self::send_change( $id, is_wp_error( $now ) ? null : $now, $before );
					return is_wp_error( $sent ) ? self::restore_error( $sent ) : true;
				},
			)
		);
	}

	public static function delete_redirect( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$available = WPCMCP_Redirect_Support::ensure_redirection_available();
		if ( is_wp_error( $available ) ) {
			return $available;
		}

		$id  = self::id_from( $input );
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$raw = self::find( $all, $id );
		if ( null === $raw ) {
			return self::not_found();
		}
		if ( ! self::is_plain( $raw ) ) {
			return self::unsupported();
		}

		$others     = self::ids_of( self::others( $all, $id ) );
		$hits       = WPCMCP_Redirect_Support::normalize_item( $raw )['hits'];
		$current_id = $id; // Follows the rule when a restore recreates it under a new ID.
		return WPCMCP_Guard::run_write(
			array(
				'ability'       => 'redirect-delete',
				'operation'     => 'delete',
				'resource_type' => 'redirect',
				'resource_id'   => (string) $id,
				'input'         => $input,
				'read'          => static function () use ( &$current_id ) {
					return self::read_state( $current_id );
				},
				'apply'         => static function () use ( $id ) {
					return WPCMCP_Redirect_Support::delete_redirect( $id ) ? true : new WP_Error( 'wpcmcp_redirect_delete_failed', __( 'Redirection did not delete the redirect.', 'wp-control-mcp' ), array( 'status' => 502 ) );
				},
				'verify'        => static function ( $after ) use ( $others ) {
					return ( is_array( $after ) && empty( $after['exists'] ) && self::all_present( $others ) ) ? true : self::verification_failed();
				},
				'restore'       => static function ( $before ) use ( &$current_id, $hits ) {
					if ( empty( $before['exists'] ) ) {
						return true;
					}
					$now = self::read_state( $current_id );
					if ( is_wp_error( $now ) ) {
						return self::restore_error( $now );
					}
					if ( ! empty( $now['exists'] ) ) {
						return true; // Still there, so there is nothing to recreate.
					}
					$old_id = $current_id;
					$new_id = self::recreate( $before, $hits );
					if ( is_wp_error( $new_id ) ) {
						// A recreated rule that does not match is still in Redirection, so the read after this follows it.
						$made = self::redirect_id_of( $new_id );
						if ( $made > 0 ) {
							$current_id = $made;
						}
						return array(
							'id_changes'    => $made > 0 ? array( $old_id => $made ) : array(),
							'restore_error' => self::error_info( $new_id ),
						);
					}
					$current_id = $new_id;
					return array( 'id_changes' => array( $old_id => $new_id ) );
				},
				'same'          => static function ( $now, $before ) use ( $others ) {
					return is_array( $now ) && ! empty( $now['exists'] ) && self::same_rule( $now, $before ) && self::all_present( $others );
				},
			)
		);
	}

	/**
	 * The state after the change, or a WP_Error when the change is not valid for this redirect.
	 * Pass the state the guard read, so the result matches the hash that was checked.
	 */
	private static function proposed( $state, $changes ) {
		if ( empty( $state['exists'] ) ) {
			return self::not_found();
		}
		$next = $state;
		if ( array_key_exists( 'source', $changes ) ) {
			$source = WPCMCP_Redirect_Support::validate_source_url( $changes['source'], $state['regex'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
			$next['url'] = $source;
		}
		if ( array_key_exists( 'target', $changes ) ) {
			$target = WPCMCP_Redirect_Support::validate_target_url( $changes['target'] );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$next['target_url'] = $target;
		}
		if ( array_key_exists( 'code', $changes ) ) {
			$code = (int) $changes['code'];
			if ( ! in_array( $code, WPCMCP_Redirect_Support::ALLOWED_CODES, true ) ) {
				return new WP_Error( 'wpcmcp_redirect_invalid_code', __( 'action_code must be one of 301, 302, 303, 307, 308.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			$next['action_code'] = $code;
		}
		if ( array_key_exists( 'enabled', $changes ) ) {
			if ( ! is_bool( $changes['enabled'] ) ) {
				return new WP_Error( 'wpcmcp_redirect_invalid_enabled', __( 'enabled must be true or false.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			$next['status'] = $changes['enabled'] ? 'enabled' : 'disabled';
		}
		return $next;
	}

	/** A duplicate or loop that the change would create, or null. The redirect is not compared with itself. */
	private static function conflict( $all, $id, $current, $proposed ) {
		$others         = self::others( $all, $id );
		$source_changed = rawurldecode( $current['url'] ) !== rawurldecode( $proposed['url'] );
		$target_changed = $current['target_url'] !== $proposed['target_url'];
		$status_changed = $current['status'] !== $proposed['status'];

		if ( $source_changed ) {
			$duplicate = WPCMCP_Redirect_Support::find_duplicate( $proposed['url'], $proposed['regex'], $proposed['flag_query'], $others );
			if ( null !== $duplicate ) {
				return new WP_Error(
					'wpcmcp_redirect_duplicate',
					sprintf( __( 'A redirect for "%s" already exists (ID %d, status: %s).', 'wp-control-mcp' ), $proposed['url'], $duplicate['id'], $duplicate['status'] ),
					array( 'status' => 409, 'existing_id' => $duplicate['id'], 'existing_status' => $duplicate['status'] )
				);
			}
		}
		// A disabled redirect never redirects, so it cannot make a loop. Disabling is never refused for one.
		if ( 'enabled' === $proposed['status'] && ( $source_changed || $target_changed || $status_changed ) ) {
			$loop = WPCMCP_Redirect_Support::find_loop( $proposed['url'], $proposed['target_url'], $proposed['regex'], $proposed['flag_trailing'], $proposed['flag_case'], $proposed['flag_query'], $others );
			if ( null !== $loop ) {
				return new WP_Error(
					'wpcmcp_redirect_loop',
					sprintf( __( 'This redirect could cause a redirect loop: %s. For a regex, anchor it with ^ and $ so it cannot match its own target.', 'wp-control-mcp' ), implode( ' -> ', $loop ) ),
					array( 'status' => 409, 'cycle_path' => $loop )
				);
			}
		}
		return null;
	}

	/** Read one redirect. A redirect that is not there is an "absent" state, not an error, so a delete can be verified. */
	private static function read_state( $id ) {
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$raw = self::find( $all, (int) $id );
		return null === $raw ? array( 'exists' => false, 'id' => (int) $id ) : self::state_of( $raw );
	}

	/**
	 * The redirect as the guard hashes it. Visits and last access are left out: they change on every request,
	 * so including them would make every write look stale.
	 */
	private static function state_of( $raw ) {
		$item   = WPCMCP_Redirect_Support::normalize_item( $raw );
		$source = isset( $raw['match_data']['source'] ) && is_array( $raw['match_data']['source'] ) ? $raw['match_data']['source'] : array();
		return array(
			'exists'        => true,
			'id'            => $item['id'],
			'url'           => $item['url'],
			'target_url'    => $item['target_url'],
			'title'         => $item['title'],
			'status'        => $item['status'],
			'match_type'    => $item['match_type'],
			'action_type'   => $item['action_type'],
			'action_code'   => $item['action_code'],
			'group_id'      => $item['group_id'],
			'position'      => $item['position'],
			'regex'         => $item['regex'],
			'flag_trailing' => isset( $source['flag_trailing'] ) ? (bool) $source['flag_trailing'] : true,
			'flag_case'     => ! empty( $source['flag_case'] ),
			'flag_query'    => isset( $source['flag_query'] ) ? (string) $source['flag_query'] : 'exact',
			'log_exclude'   => ! empty( $raw['match_data']['options']['log_exclude'] ),
		);
	}

	/** The request body that makes Redirection store this state. Same shape as redirect-create sends. */
	private static function payload( $state ) {
		return array(
			'url'         => (string) $state['url'],
			'title'       => (string) $state['title'],
			'status'      => (string) $state['status'],
			'match_type'  => 'url',
			'action_type' => 'url',
			'action_code' => (int) $state['action_code'],
			'group_id'    => (int) $state['group_id'],
			'position'    => (int) $state['position'],
			'match_data'  => array(
				'source'  => array(
					'flag_regex'    => (bool) $state['regex'],
					'flag_trailing' => (bool) $state['flag_trailing'],
					'flag_case'     => (bool) $state['flag_case'],
					'flag_query'    => (string) $state['flag_query'],
				),
				// Redirection drops an option that is not sent.
				'options' => empty( $state['log_exclude'] ) ? new stdClass() : array( 'log_exclude' => true ),
			),
			'action_data' => array( 'url' => (string) $state['target_url'] ),
		);
	}

	/**
	 * Send what differs between two states. $from is null when the current state is not known, and then everything is sent.
	 * Redirection's update route ignores the status, so that goes through its bulk routes: disabled first and enabled last,
	 * so that a half-made change never redirects visitors.
	 */
	private static function send_change( $id, $from, $to ) {
		$known  = is_array( $from ) && ! empty( $from['exists'] );
		$status = ! $known || $from['status'] !== $to['status'];
		$steps  = array();
		if ( $status && 'enabled' !== $to['status'] ) {
			$steps[] = 'disable';
		}
		if ( ! $known || array_merge( $from, array( 'status' => $to['status'] ) ) !== $to ) {
			$steps[] = 'update';
		}
		if ( $status && 'enabled' === $to['status'] ) {
			$steps[] = 'enable';
		}
		foreach ( $steps as $step ) {
			$sent = 'update' === $step
				? self::send_update( $id, $to )
				: WPCMCP_Redirect_Support::rest_request( 'POST', array(), array( 'items' => array( absint( $id ) ) ), '/redirection/v1/bulk/redirect/' . $step );
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}
		}
		return true;
	}

	private static function send_update( $id, $state ) {
		$response = WPCMCP_Redirect_Support::rest_request( 'POST', array(), self::payload( $state ), WPCMCP_Redirect_Support::REST_ROUTE . '/' . absint( $id ) );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Create the deleted redirect again and return its new ID. The new rule must match the old one, or the restore fails
	 * and the rule is left for a person to check. Nothing is deleted here, because a mismatch may only be a representation difference.
	 */
	private static function recreate( $state, $hits ) {
		$before = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$sent = WPCMCP_Redirect_Support::rest_request( 'POST', array(), self::payload( $state ) + array( 'hits' => (int) $hits ) );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$after = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$new = WPCMCP_Redirect_Support::new_items( $before, $after, $state['url'] );
		if ( 1 !== count( $new ) ) {
			return self::restore_failed( 0 );
		}
		$created = self::state_of( $new[0] );
		// On create, Redirection reads position 0 as "last in the group". An update stores the 0.
		if ( $created['position'] !== $state['position'] && self::same_rule( $created, array_merge( $state, array( 'position' => $created['position'] ) ) ) ) {
			$sent    = self::send_update( $created['id'], $state );
			$created = is_wp_error( $sent ) ? $created : self::read_state( $created['id'] );
			if ( is_wp_error( $created ) ) {
				return self::restore_failed( self::state_of( $new[0] )['id'] );
			}
		}
		if ( ! self::same_rule( $created, $state ) ) {
			return self::restore_failed( $created['id'] );
		}
		return (int) $created['id'];
	}

	/** Two states describe the same redirect. The ID is ignored, and the wanted source may be stored decoded, as Redirection does. */
	private static function same_rule( $now, $want ) {
		if ( ! is_array( $now ) || ! is_array( $want ) || empty( $now['exists'] ) || empty( $want['exists'] ) ) {
			return false;
		}
		foreach ( array( 'target_url', 'title', 'status', 'match_type', 'action_type', 'action_code', 'group_id', 'position', 'regex', 'flag_trailing', 'flag_case', 'flag_query', 'log_exclude' ) as $key ) {
			if ( ( $now[ $key ] ?? null ) !== ( $want[ $key ] ?? null ) ) {
				return false;
			}
		}
		return in_array( (string) $now['url'], array( (string) $want['url'], rawurldecode( (string) $want['url'] ) ), true );
	}

	/** True when the list can be read and every one of these IDs is still in it. */
	private static function all_present( $ids ) {
		$all = WPCMCP_Redirect_Support::fetch_all_redirects();
		return ! is_wp_error( $all ) && array() === array_diff( $ids, self::ids_of( $all ) );
	}

	private static function find( $all, $id ) {
		if ( $id < 1 ) {
			return null;
		}
		foreach ( $all as $raw ) {
			if ( is_array( $raw ) && WPCMCP_Redirect_Support::normalize_item( $raw )['id'] === $id ) {
				return $raw;
			}
		}
		return null;
	}

	private static function others( $all, $id ) {
		$others = array();
		foreach ( $all as $raw ) {
			if ( is_array( $raw ) && WPCMCP_Redirect_Support::normalize_item( $raw )['id'] !== $id ) {
				$others[] = $raw;
			}
		}
		return $others;
	}

	private static function ids_of( $items ) {
		$ids = array();
		foreach ( $items as $raw ) {
			if ( is_array( $raw ) ) {
				$ids[] = WPCMCP_Redirect_Support::normalize_item( $raw )['id'];
			}
		}
		return $ids;
	}

	/** Only a plain URL redirect is handled. Rebuilding a conditional one would drop its conditions. */
	private static function is_plain( $raw ) {
		$item = WPCMCP_Redirect_Support::normalize_item( $raw );
		return 'url' === $item['match_type'] && 'url' === $item['action_type'];
	}

	private static function id_from( $input ) {
		return isset( $input['id'] ) ? absint( $input['id'] ) : 0;
	}

	private static function not_found() {
		return new WP_Error( 'wpcmcp_redirect_not_found', __( 'The redirect was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	private static function unsupported() {
		return new WP_Error( 'wpcmcp_redirect_unsupported', __( 'Only plain URL redirects can be changed or deleted here. Use the Redirection plugin for conditional redirects.', 'wp-control-mcp' ), array( 'status' => 422 ) );
	}

	private static function verification_failed() {
		return new WP_Error( 'wpcmcp_redirect_verification_failed', __( 'The change could not be verified in Redirection.', 'wp-control-mcp' ), array( 'status' => 500 ) );
	}

	private static function restore_failed( $redirect_id ) {
		return new WP_Error( 'wpcmcp_redirect_restore_failed', __( 'The deleted redirect could not be recreated. Check the Redirection plugin manually.', 'wp-control-mcp' ), array( 'status' => 500, 'redirect_id' => (int) $redirect_id ) );
	}

	/**
	 * The guard keeps restore_info only when restore returns an array, so a failed restore is returned as one.
	 * Without this a failed restore would not reach the caller.
	 */
	private static function restore_error( $error ) {
		return array( 'restore_error' => self::error_info( $error ) );
	}

	private static function error_info( $error ) {
		return array( 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'redirect_id' => self::redirect_id_of( $error ) );
	}

	/** The ID of a rule that a failed restore left in Redirection, or 0 when none was created. */
	private static function redirect_id_of( $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['redirect_id'] ) ? (int) $data['redirect_id'] : 0;
	}

	private static function update_properties() {
		return array(
			'id'      => self::id_property(),
			'source'  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'New source: a path such as /old-page, or a regex for a regex redirect.' ),
			'target'  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000, 'description' => 'New target: a path such as /new-page, or an http or https URL.' ),
			'code'    => array( 'type' => 'integer', 'enum' => WPCMCP_Redirect_Support::ALLOWED_CODES, 'description' => 'Action code: 301, 302, 303, 307 or 308.' ),
			'enabled' => array( 'type' => 'boolean', 'description' => 'false turns the redirect off without deleting it.' ),
		);
	}

	private static function id_property() {
		return array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Redirect ID from redirect-list.' );
	}

	private static function write_output() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'before'           => self::state_schema(),
				'after'            => self::state_schema(),
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after' ),
			'additionalProperties' => false,
		);
	}

	private static function state_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'exists'        => array( 'type' => 'boolean', 'description' => 'false when the redirect is no longer in Redirection, for example after a delete.' ),
				'id'            => array( 'type' => 'integer' ),
				'url'           => array( 'type' => 'string' ),
				'target_url'    => array( 'type' => 'string' ),
				'title'         => array( 'type' => 'string' ),
				'status'        => array( 'type' => 'string' ),
				'match_type'    => array( 'type' => 'string' ),
				'action_type'   => array( 'type' => 'string' ),
				'action_code'   => array( 'type' => 'integer' ),
				'group_id'      => array( 'type' => 'integer' ),
				'position'      => array( 'type' => 'integer' ),
				'regex'         => array( 'type' => 'boolean' ),
				'flag_trailing' => array( 'type' => 'boolean' ),
				'flag_case'     => array( 'type' => 'boolean' ),
				'flag_query'    => array( 'type' => 'string' ),
				'log_exclude'   => array( 'type' => 'boolean', 'description' => 'true when Redirection does not log visits to this redirect.' ),
			),
			'required'             => array( 'exists', 'id' ),
			'additionalProperties' => false,
		);
	}
}
