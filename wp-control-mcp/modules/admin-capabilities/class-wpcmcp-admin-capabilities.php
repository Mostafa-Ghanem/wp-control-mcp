<?php
/**
 * AD3: the wp-admin page Settings > MCP Capabilities. Task: docs/tasks/AD3.md
 *
 * Gives or takes wpcmcp_manage_backups and wpcmcp_view_audit, on one administrator of this site, never on a role.
 * There is no ability and no REST route. Every change is a POST to admin-post.php with manage_options (and on
 * multisite a super administrator), a nonce, a confirmation that names the change, and the account password.
 * A password is never stored, logged, emailed, echoed or put into an address.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Admin_Capabilities {
	const SLUG         = 'wpcmcp-capabilities';
	const ACTION       = 'wpcmcp_capabilities';
	const TRIES_META   = '_wpcmcp_capability_pw_tries';
	const MAX_TRIES    = 5;
	const TRY_SECONDS  = 900;
	const SERVICE_ROLE = 'grenada_mcp_service';
	/* The only capabilities this page can write. Nothing from a request is added to this list. */
	const CAPABILITIES = array( 'wpcmcp_manage_backups', 'wpcmcp_view_audit' );

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function register_menu() {
		if ( is_multisite() && ! is_super_admin() ) {
			return;
		}
		$title = __( 'MCP Capabilities', 'wp-control-mcp' );
		add_options_page( $title, $title, 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function can_manage() {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
	}

	/* ---- Saving. ---- */

	public static function handle() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html( __( 'You are not allowed to change capabilities.', 'wp-control-mcp' ) ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? wp_unslash( $_POST['_wpnonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html( __( 'The form has expired. Reload the page and try again.', 'wp-control-mcp' ) ), '', array( 'response' => 403 ) );
		}
		$result = self::process( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'wpcmcp_result' => $result ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** @return string A key of messages(), or several joined with a dot. */
	private static function process( $post ) {
		$op  = self::field( $post, 'op' );
		$cap = self::field( $post, 'capability' );
		$id  = self::field( $post, 'user_id' );
		if ( ( 'grant' !== $op && 'revoke' !== $op ) || ! in_array( $cap, self::CAPABILITIES, true ) || 1 !== preg_match( '/\A[1-9][0-9]{0,18}\z/', $id ) ) {
			return 'invalid';
		}
		$user_id = (int) $id;
		if ( self::field( $post, 'confirm' ) !== self::confirmation( $op, $cap, $user_id ) ) {
			return 'confirm';
		}
		$password = self::check_password( $post, $op, $cap, $user_id );
		if ( true !== $password ) {
			return $password;
		}

		// Read only now, directly before the change.
		$user = self::fresh_user( $user_id );
		$refusal = self::target_refusal( $user );
		if ( '' !== $refusal ) {
			return $refusal;
		}
		$source = self::source( $user, $cap );
		if ( 'role' === $source ) {
			return 'from_role';
		}
		if ( 'other' === $source ) {
			return 'other_source';
		}
		if ( 'grant' === $op ) {
			return 'direct' === $source ? 'already' : self::grant( $user, $cap );
		}
		return 'none' === $source ? 'not_granted' : self::revoke( $user, $cap );
	}

	/* A grant stands only when it can be read back and its audit entry is stored. Otherwise it is taken back. */
	private static function grant( $user, $cap ) {
		$user_id = (int) $user->ID;
		$before  = self::stored_entry( $user, $cap );
		self::write( $user, $cap, true );

		$after = self::fresh_user( $user_id );
		if ( ! $after || empty( $after->caps[ $cap ] ) || ! $after->has_cap( $cap ) ) {
			$undone = self::put_back( $user_id, $cap, $before );
			self::audit( 'grant', $cap, $user_id, $before, $before, $undone ? 'rolled_back' : 'failed', 'wpcmcp_capability_verify_failed' );
			return $undone ? 'failed' : 'stuck';
		}
		if ( ! self::audit( 'grant', $cap, $user_id, $before, array( $cap => true ), 'success' ) ) {
			return self::put_back( $user_id, $cap, $before ) ? 'audit_failed' : 'stuck';
		}
		return self::notify( 'grant', $cap, $after ) ? 'granted' : 'granted_email_failed';
	}

	/* A removal is never undone: a failing audit or email is reported instead. */
	private static function revoke( $user, $cap ) {
		$user_id = (int) $user->ID;
		$before  = self::stored_entry( $user, $cap );
		self::write( $user, $cap, null );

		$after = self::fresh_user( $user_id );
		if ( ! $after || array_key_exists( $cap, (array) $after->caps ) ) {
			self::audit( 'revoke', $cap, $user_id, $before, $before, 'failed', 'wpcmcp_capability_verify_failed' );
			return 'failed';
		}
		$audited = self::audit( 'revoke', $cap, $user_id, $before, array(), 'success' );
		$emailed = self::notify( 'revoke', $cap, $after );
		// One problem must not hide another.
		$problems = array_keys(
			array_filter(
				array(
					'revoked_audit_failed' => ! $audited,
					'revoked_still_has'    => $after->has_cap( $cap ),
					'revoked_email_failed' => ! $emailed,
				)
			)
		);
		return $problems ? implode( '.', $problems ) : 'revoked';
	}

	/* The entry on the user itself: array( cap => value ), or an empty array when there is none. */
	private static function stored_entry( $user, $cap ) {
		return array_key_exists( $cap, (array) $user->caps ) ? array( $cap => (bool) $user->caps[ $cap ] ) : array();
	}

	/* $value null removes the entry. Whatever a hook does, the caller reads the user again. */
	private static function write( $user, $cap, $value ) {
		try {
			if ( null === $value ) {
				$user->remove_cap( $cap );
			} else {
				$user->add_cap( $cap, $value );
			}
		} catch ( Throwable $e ) {
			error_log( 'Grenada WP Control: a capability change raised an error.' );
		}
	}

	/* Restores the entry that was on the user before a grant. */
	private static function put_back( $user_id, $cap, $before ) {
		$user = self::fresh_user( $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( self::stored_entry( $user, $cap ) !== $before ) {
			self::write( $user, $cap, $before ? $before[ $cap ] : null );
			$user = self::fresh_user( $user_id );
		}
		return $user && self::stored_entry( $user, $cap ) === $before;
	}

	private static function fresh_user( $user_id ) {
		clean_user_cache( $user_id );
		wp_cache_delete( $user_id, 'user_meta' );
		$user = get_userdata( $user_id );
		return $user ? $user : null;
	}

	/* '' when the user may be a target. */
	private static function target_refusal( $user ) {
		if ( ! $user || ! is_user_member_of_blog( (int) $user->ID ) ) {
			return 'no_user';
		}
		if ( in_array( self::SERVICE_ROLE, (array) $user->roles, true ) ) {
			return 'service';
		}
		if ( ! in_array( 'administrator', (array) $user->roles, true ) ) {
			return 'not_admin';
		}
		// A super administrator passes every check, so a switch here would report something that is not true.
		return is_multisite() && is_super_admin( (int) $user->ID ) ? 'super_admin' : '';
	}

	/* The roles of the user that give the capability. */
	private static function granting_roles( $user, $cap ) {
		$names = array();
		foreach ( (array) $user->roles as $name ) {
			$role = get_role( $name );
			if ( $role && $role->has_cap( $cap ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** Where the user's capability comes from: role, direct, other (another plugin), or none. */
	private static function source( $user, $cap ) {
		if ( self::granting_roles( $user, $cap ) ) {
			return 'role';
		}
		if ( ! empty( $user->caps[ $cap ] ) ) {
			return 'direct';
		}
		return $user->has_cap( $cap ) ? 'other' : 'none';
	}

	/**
	 * The acting user's password, at most MAX_TRIES wrong ones per user in TRY_SECONDS.
	 * Each try is one user meta row, written before the rows are counted again and before the comparison, so that
	 * parallel requests see each other and cannot each count from zero.
	 *
	 * @return true|string True, or the result code of the refusal.
	 */
	private static function check_password( $post, $op, $cap, $target ) {
		$actor    = (int) get_current_user_id();
		$password = self::field( $post, 'password' );
		if ( count( self::recent_tries( $actor ) ) >= self::MAX_TRIES ) {
			return self::refused( 'locked_out', $op, $cap, $target );
		}
		if ( '' === $password ) {
			return self::refused( 'password', $op, $cap, $target );
		}
		$try = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( ! add_user_meta( $actor, self::TRIES_META, $try ) ) {
			return 'failed';
		}
		$recent = self::recent_tries( $actor );
		// A parallel request can put older rows back into a shared object cache. A count without this try is such an old one.
		if ( ! in_array( $try, $recent, true ) ) {
			delete_user_meta( $actor, self::TRIES_META, $try );
			return self::refused( 'failed', $op, $cap, $target );
		}
		if ( count( $recent ) > self::MAX_TRIES ) {
			delete_user_meta( $actor, self::TRIES_META, $try );
			return self::refused( 'locked_out', $op, $cap, $target );
		}
		$user = wp_get_current_user();
		// Core may have hashed the password with the slashes that WordPress adds to $_POST, so both forms are the password.
		foreach ( array_unique( array( $password, wp_slash( $password ) ) ) as $form ) {
			if ( isset( $user->user_pass ) && wp_check_password( $form, (string) $user->user_pass, $actor ) ) {
				// Only this try was not a wrong one.
				delete_user_meta( $actor, self::TRIES_META, $try );
				return true;
			}
		}
		return self::refused( 'password', $op, $cap, $target );
	}

	/* The wrong tries that still count, read from the database. Older rows are removed. */
	private static function recent_tries( $user_id ) {
		wp_cache_delete( $user_id, 'user_meta' );
		$recent = array();
		foreach ( (array) get_user_meta( $user_id, self::TRIES_META, false ) as $try ) {
			if ( (int) $try > time() - self::TRY_SECONDS ) {
				$recent[] = $try;
			} else {
				delete_user_meta( $user_id, self::TRIES_META, $try );
			}
		}
		return $recent;
	}

	private static function refused( $code, $op, $cap, $target ) {
		self::audit( $op, $cap, $target, null, null, 'denied', 'wpcmcp_capability_' . $code );
		return $code;
	}

	/* ---- Audit and email. ---- */

	/** @return bool Whether the entry is really stored. */
	private static function audit( $op, $cap, $user_id, $before, $after, $status, $error = '', $operation = '' ) {
		if ( ! class_exists( 'WPCMCP_Audit' ) ) {
			return false;
		}
		$operation = '' === $operation ? $op . '_capability' : $operation;
		try {
			$request_id = WPCMCP_Audit::log( 'admin-capabilities', $operation, 'user_capability', $user_id . ':' . $cap, $before, $after, $status, $error );
		} catch ( Throwable $e ) {
			return false;
		}
		// log() returns an ID even when the insert failed, so look for the entry itself.
		$posts = get_posts(
			array(
				'post_type'              => WPCMCP_Audit::POST_TYPE,
				'post_status'            => 'private',
				'posts_per_page'         => 20,
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		foreach ( (array) $posts as $post ) {
			if ( is_string( $request_id ) && '' !== $request_id && false !== strpos( (string) $post->post_content, $request_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tells the site administrator and the target user. One message each, so neither sees the other's address.
	 * A failure is audited as its own entry and changes nothing else.
	 *
	 * @return bool Whether both were handed to the mailer.
	 */
	private static function notify( $op, $cap, $target ) {
		$actor   = wp_get_current_user();
		$site    = self::plain( get_option( 'blogname', '' ) );
		$subject = 'grant' === $op
			? __( 'An MCP capability was given', 'wp-control-mcp' )
			: __( 'An MCP capability was taken back', 'wp-control-mcp' );
		$lines   = array(
			sprintf( __( 'Site: %1$s (%2$s)', 'wp-control-mcp' ), $site, home_url( '/' ) ),
			sprintf( __( 'Who: %s', 'wp-control-mcp' ), self::person( $actor ) ),
			sprintf(
				'grant' === $op ? __( 'What: gave %1$s to %2$s', 'wp-control-mcp' ) : __( 'What: took %1$s back from %2$s', 'wp-control-mcp' ),
				$cap,
				self::person( $target )
			),
			sprintf( __( 'When: %s UTC', 'wp-control-mcp' ), gmdate( 'Y-m-d H:i:s' ) ),
			'grant' === $op
				? __( 'Existing OAuth connections and Application Passwords of this user have the capability at once.', 'wp-control-mcp' )
				: __( 'Existing OAuth connections and Application Passwords of this user lose the capability at once.', 'wp-control-mcp' ),
			sprintf( __( 'To undo it: %s', 'wp-control-mcp' ), admin_url( 'options-general.php?page=' . self::SLUG ) ),
		);

		$recipients = array();
		$sent       = true;
		foreach ( array( get_option( 'admin_email', '' ), isset( $target->user_email ) ? $target->user_email : '' ) as $address ) {
			$address = is_string( $address ) ? trim( $address ) : '';
			if ( '' === $address ) {
				$sent = false;
			} else {
				$recipients[ strtolower( $address ) ] = $address;
			}
		}
		foreach ( $recipients as $address ) {
			try {
				$ok = wp_mail( $address, '[' . $site . '] ' . $subject, implode( "\n", $lines ), array( 'Content-Type: text/plain; charset=UTF-8' ) );
			} catch ( Throwable $e ) {
				$ok = false;
			}
			$sent = true === $ok && $sent;
		}
		if ( ! $sent ) {
			self::audit( $op, $cap, (int) $target->ID, null, null, 'failed', 'wpcmcp_capability_email_failed', 'email_capability' );
		}
		return $sent;
	}

	/* Text for a plain email: no entities, no markup, one line. */
	private static function plain( $text ) {
		return preg_replace( '/[\r\n]+/', ' ', wp_strip_all_tags( wp_specialchars_decode( (string) $text, ENT_QUOTES ) ) );
	}

	private static function person( $user ) {
		return sprintf( '%1$s (%2$s, ID %3$d)', self::plain( $user->display_name ), self::plain( $user->user_login ), (int) $user->ID );
	}

	private static function field( $post, $key ) {
		return isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? $post[ $key ] : '';
	}

	/* The value of the confirmation box. It binds the tick to one change for one user. */
	private static function confirmation( $op, $cap, $user_id ) {
		return $op . ':' . $cap . ':' . (int) $user_id;
	}

	/* ---- The page. ---- */

	public static function render() {
		if ( ! self::can_manage() ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html( __( 'MCP Capabilities', 'wp-control-mcp' ) ) . '</h1>';

		// Only a known code selects a message. Nothing from the address is printed.
		$result   = isset( $_GET['wpcmcp_result'] ) && is_string( $_GET['wpcmcp_result'] ) ? $_GET['wpcmcp_result'] : '';
		$messages = self::messages();
		foreach ( array_unique( explode( '.', $result ) ) as $code ) {
			if ( isset( $messages[ $code ] ) ) {
				echo '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . '"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
			}
		}

		self::render_explanations();
		self::render_users();
		echo '</div>';
	}

	private static function render_explanations() {
		$rows = array(
			'wpcmcp_manage_backups' => __( 'Make, verify and restore backups. A backup is a full copy of the database, with personal data and password hashes. A file backup also holds wp-config.php, with the database password and the security keys. A restore (which also needs manage_options) replaces the site\'s data.', 'wp-control-mcp' ),
			'wpcmcp_view_audit'     => __( 'Read the audit log and the list of checkpoints: who changed what, and when. It does not show saved content.', 'wp-control-mcp' ),
			'wpcmcp_execute_code'   => __( 'Run code. It is not offered here: only by WP-CLI, see the code gate.', 'wp-control-mcp' ),
		);
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $cap => $text ) {
			echo '<tr><th scope="row"><code dir="ltr">' . esc_html( $cap ) . '</code></th><td>' . esc_html( $text ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><strong>' . esc_html( __( 'A change works at once for the existing OAuth connections and Application Passwords of that user. Nobody has to connect again.', 'wp-control-mcp' ) ) . '</strong></p>';
	}

	private static function render_users() {
		echo '<h2>' . esc_html( __( 'Administrators of this site', 'wp-control-mcp' ) ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html( __( 'User', 'wp-control-mcp' ) ) . '</th>';
		foreach ( self::CAPABILITIES as $cap ) {
			echo '<th scope="col"><code dir="ltr">' . esc_html( $cap ) . '</code></th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( get_users( array( 'role' => 'administrator', 'orderby' => 'ID' ) ) as $user ) {
			echo '<tr><th scope="row" dir="auto">' . esc_html( $user->display_name ) . '<br>' . esc_html( $user->user_login ) . ' (#' . (int) $user->ID . ')</th>';
			$refusal = self::target_refusal( $user );
			foreach ( self::CAPABILITIES as $cap ) {
				echo '<td>';
				self::render_cell( $user, $cap, $refusal );
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_cell( $user, $cap, $refusal ) {
		if ( 'service' === $refusal ) {
			self::paragraph( __( 'This account has the service role. It cannot be changed here.', 'wp-control-mcp' ) );
			return;
		}
		if ( 'super_admin' === $refusal ) {
			self::paragraph( __( 'Yes: a super administrator has it anyway. It cannot be switched here.', 'wp-control-mcp' ) );
			return;
		}
		if ( '' !== $refusal ) {
			return;
		}
		switch ( self::source( $user, $cap ) ) {
			case 'role':
				self::paragraph( sprintf( __( 'Yes, from the role: %s. It cannot be switched here.', 'wp-control-mcp' ), implode( ', ', self::granting_roles( $user, $cap ) ) ) );
				break;
			case 'other':
				self::paragraph( __( 'Yes, added by other code on this site. It cannot be switched here.', 'wp-control-mcp' ) );
				break;
			case 'direct':
				self::paragraph( __( 'Yes, given to this user.', 'wp-control-mcp' ) );
				self::render_form( 'revoke', $cap, $user );
				break;
			default:
				self::paragraph( __( 'No.', 'wp-control-mcp' ) );
				self::render_form( 'grant', $cap, $user );
		}
	}

	private static function render_form( $op, $cap, $user ) {
		$label = __( 'Your account password', 'wp-control-mcp' );
		$text  = sprintf(
			'grant' === $op ? __( 'Give %1$s to %2$s (%3$s).', 'wp-control-mcp' ) : __( 'Take %1$s back from %2$s (%3$s).', 'wp-control-mcp' ),
			$cap,
			$user->display_name,
			$user->user_login
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="capability" value="' . esc_attr( $cap ) . '">';
		echo '<input type="hidden" name="user_id" value="' . (int) $user->ID . '">';
		echo wp_nonce_field( self::ACTION, '_wpnonce', false, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
		echo '<p><label><input type="checkbox" name="confirm" required value="' . esc_attr( self::confirmation( $op, $cap, $user->ID ) ) . '"> ' . esc_html( $text ) . '</label></p>';
		echo '<input type="password" name="password" autocomplete="current-password" required aria-label="' . esc_attr( $label ) . '" placeholder="' . esc_attr( $label ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html( 'grant' === $op ? __( 'Give', 'wp-control-mcp' ) : __( 'Take back', 'wp-control-mcp' ) ) . '</button></form>';
	}

	private static function paragraph( $text ) {
		echo '<p>' . esc_html( $text ) . '</p>';
	}

	private static function messages() {
		return array(
			'granted'              => array( 'success', __( 'The capability was given. Both emails were sent.', 'wp-control-mcp' ) ),
			'revoked'              => array( 'success', __( 'The capability was taken back. Both emails were sent.', 'wp-control-mcp' ) ),
			'granted_email_failed' => array( 'warning', __( 'The capability was given, but an email could not be sent. Tell the site administrator and the user yourself.', 'wp-control-mcp' ) ),
			'revoked_email_failed' => array( 'warning', __( 'The capability was taken back, but an email could not be sent. Tell the site administrator and the user yourself.', 'wp-control-mcp' ) ),
			'revoked_audit_failed' => array( 'error', __( 'The capability was taken back, but the audit entry could not be stored. Record this change yourself.', 'wp-control-mcp' ) ),
			'revoked_still_has'    => array( 'warning', __( 'The capability was taken back from the user, but other code on this site still gives it.', 'wp-control-mcp' ) ),
			'audit_failed'         => array( 'error', __( 'The audit entry could not be stored, so the capability was not given.', 'wp-control-mcp' ) ),
			'stuck'                => array( 'error', __( 'The change failed and could not be undone. Check the user now and remove the capability with WP-CLI: wp user remove-cap.', 'wp-control-mcp' ) ),
			'failed'               => array( 'error', __( 'The change could not be stored.', 'wp-control-mcp' ) ),
			'invalid'              => array( 'error', __( 'The input is not valid. Nothing was changed.', 'wp-control-mcp' ) ),
			'confirm'              => array( 'error', __( 'Tick the confirmation for this user and capability. Nothing was changed.', 'wp-control-mcp' ) ),
			'password'             => array( 'error', __( 'The account password could not be verified. Nothing was changed.', 'wp-control-mcp' ) ),
			'locked_out'           => array( 'error', __( 'Too many wrong passwords. Wait 15 minutes. Nothing was changed.', 'wp-control-mcp' ) ),
			'no_user'              => array( 'error', __( 'That user is not a user of this site. Nothing was changed.', 'wp-control-mcp' ) ),
			'not_admin'            => array( 'error', __( 'Only an administrator of this site can be changed here. Nothing was changed.', 'wp-control-mcp' ) ),
			'service'              => array( 'error', __( 'A user with the service role cannot be changed here. Nothing was changed.', 'wp-control-mcp' ) ),
			'super_admin'          => array( 'error', __( 'A super administrator has these capabilities anyway. Nothing was changed.', 'wp-control-mcp' ) ),
			'from_role'            => array( 'error', __( 'The capability comes from a role and cannot be switched here. Nothing was changed.', 'wp-control-mcp' ) ),
			'other_source'         => array( 'error', __( 'Other code on this site gives the capability, so it cannot be switched here. Nothing was changed.', 'wp-control-mcp' ) ),
			'already'              => array( 'warning', __( 'The user already has the capability. Nothing was changed.', 'wp-control-mcp' ) ),
			'not_granted'          => array( 'warning', __( 'The user does not have the capability. Nothing was changed.', 'wp-control-mcp' ) ),
		);
	}
}
