<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Redirect_Abilities {
	public static function list_redirects( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$available = WPCMCP_Redirect_Support::ensure_redirection_available();
		if ( is_wp_error( $available ) ) {
			return $available;
		}

		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 200, max( WPCMCP_Redirect_Support::MIN_PER_PAGE, absint( $input['per_page'] ) ) ) : 25;

		$query = array(
			'page'     => $page - 1, // Redirection pages start at 0.
			'per_page' => $per_page,
		);

		$filter_by = array();
		if ( isset( $input['status'] ) && in_array( $input['status'], WPCMCP_Redirect_Support::ALLOWED_STATUSES, true ) ) {
			$filter_by['status'] = $input['status'];
		}
		if ( isset( $input['url'] ) && '' !== trim( (string) $input['url'] ) ) {
			$filter_by['url'] = sanitize_text_field( (string) $input['url'] );
		}
		if ( isset( $input['target'] ) && '' !== trim( (string) $input['target'] ) ) {
			$filter_by['target'] = sanitize_text_field( (string) $input['target'] );
		}
		if ( isset( $input['group_id'] ) && absint( $input['group_id'] ) > 0 ) {
			$filter_by['group'] = absint( $input['group_id'] );
		}
		if ( ! empty( $filter_by ) ) {
			$query['filterBy'] = $filter_by;
		}
		if ( isset( $input['orderby'] ) && in_array( $input['orderby'], array( 'source', 'last_count', 'last_access', 'position', 'id' ), true ) ) {
			$query['orderby'] = $input['orderby'];
		}
		if ( isset( $input['direction'] ) && in_array( strtolower( (string) $input['direction'] ), array( 'asc', 'desc' ), true ) ) {
			$query['direction'] = strtolower( (string) $input['direction'] );
		}

		$data = WPCMCP_Redirect_Support::rest_request( 'GET', $query );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || ! isset( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return new WP_Error(
				'wpcmcp_redirection_unexpected_schema',
				__( 'Redirection REST API response did not contain an items array.', 'wp-control-mcp' ),
				array( 'status' => 502 )
			);
		}

		$items = array();
		foreach ( $data['items'] as $raw_item ) {
			if ( is_array( $raw_item ) ) {
				$items[] = WPCMCP_Redirect_Support::normalize_item( $raw_item );
			}
		}

		$all_items = WPCMCP_Redirect_Support::fetch_all_redirects();
		// Empty when the full list is unreadable: a one-page hash could never match on create.
		$state_hash = is_wp_error( $all_items ) ? '' : WPCMCP_Redirect_Support::compute_state_hash( $all_items );

		return array(
			'items'      => $items,
			'total'      => isset( $data['total'] ) ? absint( $data['total'] ) : count( $items ),
			'page'       => $page,
			'per_page'   => $per_page,
			'state_hash' => $state_hash,
		);
	}

	public static function create_redirect( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$available = WPCMCP_Redirect_Support::ensure_redirection_available();
		if ( is_wp_error( $available ) ) {
			return $available;
		}

		$dry_run = ! empty( $input['dry_run'] );
		if ( ! $dry_run && ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) ) {
			return new WP_Error(
				'wpcmcp_confirmation_required',
				__( 'Creating a redirect requires confirm=true (or dry_run=true to validate only).', 'wp-control-mcp' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $dry_run && empty( $input['expected_state_hash'] ) ) {
			return new WP_Error( 'wpcmcp_redirect_version_required', __( 'Creating a redirect requires expected_state_hash from a fresh redirect-list or dry_run.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$flag_regex    = ! empty( $input['flag_regex'] );
		$flag_trailing = array_key_exists( 'flag_trailing', $input ) ? (bool) $input['flag_trailing'] : true;
		$flag_case     = ! empty( $input['flag_case'] );
		$flag_query    = isset( $input['flag_query'] ) ? (string) $input['flag_query'] : 'exact';
		if ( ! in_array( $flag_query, WPCMCP_Redirect_Support::ALLOWED_QUERY_FLAGS, true ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_query_flag', __( 'Invalid flag_query value.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		if ( $flag_regex ) {
			$flag_query = 'exact'; // Redirection forces this for regex rules.
		}

		$source_url = WPCMCP_Redirect_Support::validate_source_url( isset( $input['url'] ) ? $input['url'] : '', $flag_regex );
		if ( is_wp_error( $source_url ) ) {
			return $source_url;
		}

		$target_url = WPCMCP_Redirect_Support::validate_target_url( isset( $input['target_url'] ) ? $input['target_url'] : '' );
		if ( is_wp_error( $target_url ) ) {
			return $target_url;
		}

		$status = isset( $input['status'] ) ? (string) $input['status'] : 'enabled';
		if ( ! in_array( $status, WPCMCP_Redirect_Support::ALLOWED_STATUSES, true ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_status', __( 'Status must be enabled or disabled.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$action_code = isset( $input['action_code'] ) ? (int) $input['action_code'] : 301;
		if ( ! in_array( $action_code, WPCMCP_Redirect_Support::ALLOWED_CODES, true ) ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_code', __( 'action_code must be one of 301, 302, 303, 307, 308.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$group_id = isset( $input['group_id'] ) ? absint( $input['group_id'] ) : 1;
		if ( $group_id < 1 ) {
			return new WP_Error( 'wpcmcp_redirect_invalid_group', __( 'group_id must be a positive integer.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$position = isset( $input['position'] ) ? max( 0, (int) $input['position'] ) : 0;
		$title    = isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';

		$existing = WPCMCP_Redirect_Support::fetch_all_redirects();
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$before_hash = WPCMCP_Redirect_Support::compute_state_hash( $existing );
		if ( isset( $input['expected_state_hash'] ) && '' !== (string) $input['expected_state_hash'] ) {
			if ( ! hash_equals( $before_hash, (string) $input['expected_state_hash'] ) ) {
				return new WP_Error(
					'wpcmcp_redirect_state_conflict',
					__( 'Redirect list changed since the last read; fetch redirect-list again and retry.', 'wp-control-mcp' ),
					array( 'status' => 409, 'current_state_hash' => $before_hash )
				);
			}
		}

		$duplicate = WPCMCP_Redirect_Support::find_duplicate( $source_url, $flag_regex, $flag_query, $existing );
		if ( null !== $duplicate ) {
			return new WP_Error(
				'wpcmcp_redirect_duplicate',
				sprintf( __( 'A redirect for "%s" already exists (ID %d, status: %s).', 'wp-control-mcp' ), $source_url, $duplicate['id'], $duplicate['status'] ),
				array( 'status' => 409, 'existing_id' => $duplicate['id'], 'existing_status' => $duplicate['status'] )
			);
		}

		$loop = WPCMCP_Redirect_Support::find_loop( $source_url, $target_url, $flag_regex, $flag_trailing, $flag_case, $flag_query, $existing );
		if ( null !== $loop ) {
			return new WP_Error(
				'wpcmcp_redirect_loop',
				sprintf( __( 'This redirect could cause a redirect loop: %s. For a regex, anchor it with ^ and $ so it cannot match its own target.', 'wp-control-mcp' ), implode( ' -> ', $loop ) ),
				array( 'status' => 409, 'cycle_path' => $loop )
			);
		}

		$payload = array(
			'url'         => $source_url,
			'title'       => $title,
			'status'      => $status,
			'match_type'  => 'url',
			'action_type' => 'url',
			'action_code' => $action_code,
			'group_id'    => $group_id,
			'position'    => $position,
			'match_data'  => array(
				'source'  => array(
					'flag_regex'    => $flag_regex,
					'flag_trailing' => $flag_trailing,
					'flag_case'     => $flag_case,
					'flag_query'    => $flag_query,
				),
				'options' => new stdClass(),
			),
			'action_data' => array(
				'url' => $target_url,
			),
		);

		$preview = array(
			'id'          => 0,
			'url'         => $source_url,
			'target_url'  => $target_url,
			'title'       => $title,
			'status'      => $status,
			'match_type'  => 'url',
			'action_type' => 'url',
			'action_code' => $action_code,
			'group_id'    => $group_id,
			'position'    => $position,
			'regex'       => $flag_regex,
			'hits'        => 0,
			'last_access' => '-',
		);

		if ( $dry_run ) {
			return array(
				'applied'          => false,
				'verification'     => 'validated',
				'redirect'         => $preview,
				'state_hash'       => $before_hash,
				'checkpoint_id'    => 0,
				'audit_request_id' => '',
			);
		}

		$checkpoint_id = WPCMCP_Redirect_Support::create_checkpoint( $before_hash, count( $existing ), $payload );
		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$before_state = array(
			'count'      => count( $existing ),
			'state_hash' => $before_hash,
		);

		$response = WPCMCP_Redirect_Support::rest_request( 'POST', array(), $payload );
		if ( is_wp_error( $response ) ) {
			WPCMCP_Audit::log( 'redirect-create', 'create', 'redirect', 0, $before_state, array(), 'failed', $response->get_error_code(), $checkpoint_id );
			return $response;
		}

		// The POST response is one page of the whole list, so find the new rule by comparing full scans.
		$after_items = WPCMCP_Redirect_Support::fetch_all_redirects();
		$new_items   = is_wp_error( $after_items ) ? array() : WPCMCP_Redirect_Support::new_items( $existing, $after_items, $source_url );
		if ( 1 !== count( $new_items ) || ! WPCMCP_Redirect_Support::matches_payload( $new_items[0], $payload ) ) {
			// Delete only when the new rule is identified beyond doubt.
			$new_id      = 1 === count( $new_items ) ? WPCMCP_Redirect_Support::normalize_item( $new_items[0] )['id'] : 0;
			$rolled_back = $new_id > 0 && WPCMCP_Redirect_Support::delete_redirect( $new_id );
			WPCMCP_Audit::log( 'redirect-create', 'create', 'redirect', $new_id, $before_state, array(), $rolled_back ? 'rolled_back' : 'failed', 'wpcmcp_redirect_verification_failed', $checkpoint_id );
			return new WP_Error(
				'wpcmcp_redirect_verification_failed',
				$rolled_back
					? __( 'Redirection stored a different rule than requested; it was removed.', 'wp-control-mcp' )
					: __( 'The new redirect could not be verified or removed. Check the Redirection plugin manually.', 'wp-control-mcp' ),
				array( 'status' => 500, 'rolled_back' => $rolled_back, 'redirect_id' => $new_id, 'checkpoint_id' => $checkpoint_id )
			);
		}

		$created     = WPCMCP_Redirect_Support::normalize_item( $new_items[0] );
		$after_hash  = WPCMCP_Redirect_Support::compute_state_hash( $after_items );
		$after_state = array(
			'id'          => $created['id'],
			'url'         => $created['url'],
			'target_url'  => $created['target_url'],
			'action_code' => $created['action_code'],
			'status'      => $created['status'],
			'state_hash'  => $after_hash,
		);

		$request_id = WPCMCP_Audit::log(
			'redirect-create',
			'create',
			'redirect',
			$created['id'],
			$before_state,
			$after_state,
			'success',
			'',
			$checkpoint_id
		);

		return array(
			'applied'          => true,
			'verification'     => 'verified',
			'redirect'         => $created,
			'state_hash'       => $after_hash,
			'checkpoint_id'    => $checkpoint_id,
			'audit_request_id' => $request_id,
		);
	}
}
