<?php
/**
 * GR2: the wp-admin page Settings > MCP Guardrails. Task: docs/tasks/GR2.md
 *
 * Rules are read and stored only through WPCMCP_Guardrails. There is no ability and no REST route here.
 * Every change is a POST to admin-post.php with manage_options and a nonce. Whatever loosens a protection
 * (remove a rule, allow managed code, reset) also needs the account password. A password is never stored,
 * logged, echoed or put into an address.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Guardrails_Admin {
	const SLUG        = 'wpcmcp-guardrails';
	const ACTION      = 'wpcmcp_guardrails';
	const TRIES_META  = '_wpcmcp_guardrails_pw_tries';
	const MAX_TRIES   = 5;
	const TRY_SECONDS = 900;
	const NOTE_MAX    = 200;

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function register_menu() {
		$title = __( 'MCP Guardrails', 'wp-control-mcp' );
		add_options_page( $title, $title, 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	/* ---- Saving. ---- */

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( __( 'Only an administrator can change guardrails.', 'wp-control-mcp' ) ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? wp_unslash( $_POST['_wpnonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html( __( 'The form has expired. Reload the page and try again.', 'wp-control-mcp' ) ), '', array( 'response' => 403 ) );
		}
		$result = self::process( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'wpcmcp_result' => $result ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** @return string One of the keys of messages(). */
	private static function process( $post ) {
		if ( ! class_exists( 'WPCMCP_Guardrails' ) ) {
			return 'failed';
		}
		$op    = self::field( $post, 'op' );
		$rules = WPCMCP_Guardrails::rules();

		if ( is_wp_error( $rules ) ) {
			return 'reset' === $op ? self::reset( $post ) : 'corrupt';
		}
		if ( 'reset' === $op ) {
			return 'not_corrupt';
		}
		// Another tab may have saved since this form was loaded.
		if ( ! hash_equals( self::state( $rules ), self::field( $post, 'state' ) ) ) {
			return 'stale';
		}

		// Only the rules of the database go back into save(). Those of wp-config.php stay where they are.
		$stored = array();
		foreach ( $rules as $rule ) {
			if ( ! $rule['locked'] ) {
				$stored[] = $rule;
			}
		}

		switch ( $op ) {
			case 'add':
			case 'protect_front':
				$rule = 'add' === $op ? self::posted_rule( $post ) : array( 'type' => 'front_page', 'value' => null, 'note' => '' );
				if ( null === $rule ) {
					return 'invalid';
				}
				foreach ( $rules as $existing ) {
					if ( $existing['type'] === $rule['type'] && $existing['value'] === $rule['value'] ) {
						return 'exists';
					}
				}
				$stored[] = $rule;
				return self::store( $stored, self::stored_managed_code(), 'added' );

			case 'remove':
				$id   = self::field( $post, 'rule_id' );
				$left = array();
				foreach ( $rules as $rule ) {
					if ( $rule['id'] === $id && $rule['locked'] ) {
						return 'locked_rule';
					}
				}
				foreach ( $stored as $rule ) {
					if ( $rule['id'] !== $id ) {
						$left[] = $rule;
					}
				}
				if ( count( $left ) === count( $stored ) ) {
					return 'missing';
				}
				$password = self::check_password( $post );
				return true === $password ? self::store( $left, self::stored_managed_code(), 'removed' ) : $password;

			case 'managed':
				$value = self::field( $post, 'value' );
				if ( 'block' === $value ) {
					return self::store( $stored, 'block', 'blocked' );
				}
				if ( 'allow' !== $value ) {
					return 'invalid';
				}
				$password = self::check_password( $post );
				if ( true !== $password ) {
					return $password;
				}
				$result = self::store( $stored, 'allow', 'allowed' );
				return 'allowed' === $result && WPCMCP_Guardrails::managed_code_blocked() ? 'still_blocked' : $result;
		}
		return 'invalid';
	}

	/* A reset keeps managed code blocked, as a corrupt configuration does. Allowing it again is a second step. */
	private static function reset( $post ) {
		$password = self::check_password( $post );
		if ( true !== $password ) {
			return $password;
		}
		$result = self::store( array(), 'block', 'reset' );
		return 'reset' === $result && is_wp_error( WPCMCP_Guardrails::rules() ) ? 'still_corrupt' : $result;
	}

	private static function store( $rules, $managed_code, $success ) {
		return true === WPCMCP_Guardrails::save( $rules, $managed_code ) ? $success : 'failed';
	}

	/* The rule of the add form, or null when anything about it is wrong. */
	private static function posted_rule( $post ) {
		$type  = self::field( $post, 'type' );
		$note  = self::field( $post, 'note' );
		$value = null;
		// Counted without mbstring, which is optional. false also means that the note is not UTF-8.
		$length = preg_match_all( '/./su', $note );
		if ( false === $length || $length > self::NOTE_MAX ) {
			return null;
		}
		switch ( $type ) {
			case 'front_page':
				break;
			case 'post':
				$id = trim( self::field( $post, 'post_id' ) );
				if ( ! ctype_digit( $id ) || (int) $id < 1 ) {
					return null;
				}
				$found = get_post( (int) $id );
				// A rule on a revision would not protect the page it belongs to.
				if ( ! $found || 'revision' === $found->post_type ) {
					return null;
				}
				$value = (int) $id;
				break;
			case 'post_type':
				$value = self::field( $post, 'post_type' );
				if ( ! in_array( $value, self::post_types(), true ) ) {
					return null;
				}
				break;
			case 'area':
				$value = self::field( $post, 'area' );
				if ( ! in_array( $value, WPCMCP_Guardrails::AREAS, true ) ) {
					return null;
				}
				break;
			case 'ability':
				$value = self::field( $post, 'ability' );
				if ( ! in_array( $value, self::write_abilities(), true ) ) {
					return null;
				}
				break;
			default:
				return null;
		}
		return array( 'type' => $type, 'value' => $value, 'note' => $note );
	}

	/**
	 * The account password, at most MAX_TRIES wrong ones per user in TRY_SECONDS.
	 * Each try is one user meta row, written before the comparison, so that parallel requests cannot share a slot.
	 *
	 * @return true|string True, or the result code of the refusal.
	 */
	private static function check_password( $post ) {
		$user_id  = (int) get_current_user_id();
		$password = self::field( $post, 'password' );
		if ( count( self::recent_tries( $user_id ) ) >= self::MAX_TRIES ) {
			return self::refused( 'locked_out' );
		}
		if ( '' === $password ) {
			return self::refused( 'password' );
		}
		$try = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( ! add_user_meta( $user_id, self::TRIES_META, $try ) ) {
			return 'failed';
		}
		if ( count( self::recent_tries( $user_id ) ) > self::MAX_TRIES ) {
			delete_user_meta( $user_id, self::TRIES_META, $try );
			return self::refused( 'locked_out' );
		}
		$user = wp_get_current_user();
		// Core may have hashed the password with the slashes that WordPress adds to $_POST, so both forms are the password.
		foreach ( array_unique( array( $password, wp_slash( $password ) ) ) as $form ) {
			if ( isset( $user->user_pass ) && wp_check_password( $form, (string) $user->user_pass, $user_id ) ) {
				// Only this try was not a wrong one.
				delete_user_meta( $user_id, self::TRIES_META, $try );
				return true;
			}
		}
		return self::refused( 'password' );
	}

	/* The wrong tries that still count. Older rows are removed. */
	private static function recent_tries( $user_id ) {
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

	private static function refused( $code ) {
		if ( class_exists( 'WPCMCP_Audit' ) ) {
			WPCMCP_Audit::log( 'guardrails-save', 'update', 'guardrails', WPCMCP_Guardrails::OPTION, null, null, 'denied', 'wpcmcp_guardrails_' . $code );
		}
		return $code;
	}

	/* ---- State. ---- */

	/* What the database says, without wp-config.php. Only asked while the configuration is valid. Read only. */
	private static function stored_managed_code() {
		$option = get_option( WPCMCP_Guardrails::OPTION, null );
		return is_array( $option ) && isset( $option['managed_code'] ) && 'block' === $option['managed_code'] ? 'block' : 'allow';
	}

	private static function state( $rules ) {
		return WPCMCP_Guard::state_hash( array( 'rules' => $rules, 'blocked' => WPCMCP_Guardrails::managed_code_blocked(), 'stored' => self::stored_managed_code() ) );
	}

	private static function post_types() {
		$types = array();
		foreach ( get_post_types() as $type ) {
			if ( 'revision' !== $type ) {
				$types[] = (string) $type;
			}
		}
		sort( $types );
		return $types;
	}

	/* Registered abilities that a rule can refuse: everything that the guardrails do not treat as a read. */
	private static function write_abilities() {
		$definitions = class_exists( 'WPCMCP_Module_Registry' ) ? WPCMCP_Module_Registry::definitions() : array();
		$names       = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $ability ) {
			$name = (string) $ability->get_name();
			if ( isset( $definitions[ $name ]['mode'] ) ) {
				$read = in_array( $definitions[ $name ]['mode'], array( 'read', 'meta' ), true );
			} elseif ( 0 === strpos( $name, WPCMCP_Guardrails::PREFIX ) ) {
				$meta = $ability->get_meta();
				$read = isset( $meta['annotations']['readonly'] ) && true === $meta['annotations']['readonly'];
			} else {
				// Another plugin's readonly annotation is not trusted, as in the guardrails themselves.
				$read = 1 === preg_match( '#\Acore/(?:get-[a-z0-9-]+|[a-z0-9-]+-query)\z#', $name );
			}
			if ( ! $read ) {
				$names[] = $name;
			}
		}
		sort( $names );
		return $names;
	}

	private static function field( $post, $key ) {
		return isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? $post[ $key ] : '';
	}

	/* ---- The page. ---- */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html( __( 'MCP Guardrails', 'wp-control-mcp' ) ) . '</h1>';
		if ( ! class_exists( 'WPCMCP_Guardrails' ) ) {
			self::notice( 'error', __( 'The guardrails module is not available.', 'wp-control-mcp' ) );
			echo '</div>';
			return;
		}

		// Only a known code selects a message. Nothing from the address is printed.
		$result   = isset( $_GET['wpcmcp_result'] ) && is_string( $_GET['wpcmcp_result'] ) ? $_GET['wpcmcp_result'] : '';
		$messages = self::messages();
		if ( isset( $messages[ $result ] ) ) {
			self::notice( $messages[ $result ][0], $messages[ $result ][1] );
		}

		$rules = WPCMCP_Guardrails::rules();
		if ( is_wp_error( $rules ) ) {
			self::render_reset( $rules );
		} else {
			$state = self::state( $rules );
			self::render_rules( $rules, $state );
			self::render_add( $state );
			self::render_managed( $state );
			self::render_define( $rules );
		}

		echo '<h2>' . esc_html( __( 'Limits', 'wp-control-mcp' ) ) . '</h2><ul class="ul-disc">';
		$list = WPCMCP_Guardrails::guardrail_list();
		foreach ( $list['limits'] as $limit ) {
			echo '<li>' . esc_html( $limit ) . '</li>';
		}
		echo '</ul></div>';
	}

	private static function messages() {
		return array(
			'added'         => array( 'success', __( 'The rule was added. It is listed below.', 'wp-control-mcp' ) ),
			'removed'       => array( 'success', __( 'The rule was removed.', 'wp-control-mcp' ) ),
			'blocked'       => array( 'success', __( 'PHP through managed plugins is now blocked for the service account.', 'wp-control-mcp' ) ),
			'allowed'       => array( 'success', __( 'PHP through managed plugins is now allowed for the service account.', 'wp-control-mcp' ) ),
			'reset'         => array( 'success', __( 'The stored settings were reset. There are no stored rules now, and managed code stays blocked until you allow it.', 'wp-control-mcp' ) ),
			'still_blocked' => array( 'warning', __( 'The stored switch was set to allow, but wp-config.php still blocks managed code.', 'wp-control-mcp' ) ),
			'still_corrupt' => array( 'error', __( 'The stored settings were reset, but the configuration is still corrupt. Repair WPCMCP_GUARDRAILS in wp-config.php.', 'wp-control-mcp' ) ),
			'locked_rule'   => array( 'error', __( 'That rule comes from wp-config.php and cannot be removed here. Nothing was changed.', 'wp-control-mcp' ) ),
			'missing'       => array( 'error', __( 'That rule does not exist any more. Nothing was changed.', 'wp-control-mcp' ) ),
			'exists'        => array( 'warning', __( 'That rule is already there. Nothing was changed.', 'wp-control-mcp' ) ),
			'invalid'       => array( 'error', __( 'The input is not valid: check the post ID, the list value and the note (at most 200 characters). Nothing was changed.', 'wp-control-mcp' ) ),
			'stale'         => array( 'error', __( 'The rules changed after this page was loaded. Nothing was changed; check the list and try again.', 'wp-control-mcp' ) ),
			'password'      => array( 'error', __( 'The account password could not be verified. Nothing was changed.', 'wp-control-mcp' ) ),
			'locked_out'    => array( 'error', __( 'Too many wrong passwords. Wait 15 minutes. Nothing was changed.', 'wp-control-mcp' ) ),
			'corrupt'       => array( 'error', __( 'The configuration is corrupt. It must be reset first. Nothing was changed.', 'wp-control-mcp' ) ),
			'not_corrupt'   => array( 'warning', __( 'The configuration is not corrupt, so nothing was reset.', 'wp-control-mcp' ) ),
			'failed'        => array( 'error', __( 'The change could not be stored.', 'wp-control-mcp' ) ),
		);
	}

	private static function render_rules( $rules, $state ) {
		echo '<h2>' . esc_html( __( 'Rules', 'wp-control-mcp' ) ) . '</h2>';
		if ( ! $rules ) {
			echo '<p>' . esc_html( __( 'There are no rules.', 'wp-control-mcp' ) ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Type', 'wp-control-mcp' ), __( 'Target', 'wp-control-mcp' ), __( 'Note', 'wp-control-mcp' ), __( 'Remove', 'wp-control-mcp' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$types = self::type_labels();
		foreach ( $rules as $rule ) {
			echo '<tr><td>' . esc_html( $types[ $rule['type'] ] ) . '</td><td>';
			self::render_target( $rule );
			echo '</td><td dir="auto">' . esc_html( $rule['note'] ) . '</td><td>';
			if ( $rule['locked'] ) {
				echo esc_html( __( 'Locked: comes from wp-config.php.', 'wp-control-mcp' ) );
			} else {
				self::open_form( 'remove', $state );
				echo '<input type="hidden" name="rule_id" value="' . esc_attr( $rule['id'] ) . '">';
				self::password_input();
				echo ' <button type="submit" class="button">' . esc_html( __( 'Remove', 'wp-control-mcp' ) ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_target( $rule ) {
		if ( 'post' !== $rule['type'] && 'front_page' !== $rule['type'] ) {
			echo '<code>' . esc_html( $rule['value'] ) . '</code>';
			return;
		}
		$id = 'post' === $rule['type'] ? (int) $rule['value'] : absint( get_option( 'page_on_front', 0 ) );
		if ( ! $id ) {
			echo esc_html( __( 'No static front page is set, so this rule protects no page now.', 'wp-control-mcp' ) );
			return;
		}
		$post = get_post( $id );
		if ( ! $post ) {
			echo '#' . (int) $id . ' ' . esc_html( __( '(this post does not exist)', 'wp-control-mcp' ) );
			return;
		}
		$title = '' === (string) $post->post_title ? __( '(no title)', 'wp-control-mcp' ) : $post->post_title;
		echo '<a href="' . esc_url( admin_url( 'post.php?post=' . $id . '&action=edit' ) ) . '">' . esc_html( $title ) . '</a> (#' . (int) $id . ')';
	}

	private static function render_add( $state ) {
		echo '<h2>' . esc_html( __( 'Protect the front page', 'wp-control-mcp' ) ) . '</h2>';
		self::open_form( 'protect_front', $state );
		echo '<button type="submit" class="button button-primary">' . esc_html( __( 'Protect the front page', 'wp-control-mcp' ) ) . '</button></form>';

		echo '<h2>' . esc_html( __( 'Add a rule', 'wp-control-mcp' ) ) . '</h2>';
		echo '<p>' . esc_html( __( 'Choose the type and fill the field that belongs to it. While any rule exists, the code tools, backup restore and the managed plugin writes are refused for everyone.', 'wp-control-mcp' ) ) . '</p>';
		self::open_form( 'add', $state );
		echo '<table class="form-table" role="presentation">';
		self::select_row( 'type', __( 'Type', 'wp-control-mcp' ), self::type_labels() );
		echo '<tr><th scope="row"><label for="wpcmcp-post-id">' . esc_html( __( 'Post ID', 'wp-control-mcp' ) ) . '</label></th><td><input type="number" min="1" id="wpcmcp-post-id" name="post_id"></td></tr>';
		$abilities = self::write_abilities();
		$types     = self::post_types();
		self::select_row( 'ability', __( 'Ability', 'wp-control-mcp' ), array_combine( $abilities, $abilities ) );
		self::select_row( 'post_type', __( 'Post type', 'wp-control-mcp' ), array_combine( $types, $types ) );
		self::select_row( 'area', __( 'Area', 'wp-control-mcp' ), array_combine( WPCMCP_Guardrails::AREAS, WPCMCP_Guardrails::AREAS ) );
		echo '<tr><th scope="row"><label for="wpcmcp-note">' . esc_html( __( 'Note', 'wp-control-mcp' ) ) . '</label></th><td><input type="text" class="regular-text" dir="auto" id="wpcmcp-note" name="note" maxlength="' . (int) self::NOTE_MAX . '"></td></tr>';
		echo '</table><button type="submit" class="button button-primary">' . esc_html( __( 'Add rule', 'wp-control-mcp' ) ) . '</button></form>';
	}

	private static function render_managed( $state ) {
		$blocked = WPCMCP_Guardrails::managed_code_blocked();
		echo '<h2>' . esc_html( __( 'Block PHP through managed plugins for the service account', 'wp-control-mcp' ) ) . '</h2>';
		echo '<p><strong>' . esc_html( $blocked ? __( 'Now: blocked.', 'wp-control-mcp' ) : __( 'Now: allowed.', 'wp-control-mcp' ) ) . '</strong></p>';
		echo '<p>' . esc_html( __( 'Blocks, for users with the service role: creating a managed plugin, updating a managed plugin file, and activating a plugin.', 'wp-control-mcp' ) ) . '</p>';
		echo '<p>' . esc_html( __( 'Still works: reading, content and design edits, deactivating plugins, the managed child theme tools, and administrators are not affected. This switch does not cover code-run-php and the other code tools; they have their own gate under Tools > Code Execution Gate.', 'wp-control-mcp' ) ) . '</p>';
		self::open_form( 'managed', $state );
		echo '<input type="hidden" name="value" value="' . ( $blocked ? 'allow' : 'block' ) . '">';
		if ( $blocked ) {
			self::password_input();
			echo ' ';
		}
		echo '<button type="submit" class="button">' . esc_html( $blocked ? __( 'Allow again', 'wp-control-mcp' ) : __( 'Block', 'wp-control-mcp' ) ) . '</button></form>';
	}

	private static function render_reset( $error ) {
		self::notice( 'error', $error->get_error_message() );
		echo '<p>' . esc_html( __( 'The guardrail configuration is corrupt. A reset deletes every rule that is stored in the database and keeps managed code blocked. It does not change wp-config.php.', 'wp-control-mcp' ) ) . '</p>';
		if ( defined( 'WPCMCP_GUARDRAILS' ) ) {
			echo '<p><strong>' . esc_html( __( 'WPCMCP_GUARDRAILS is defined in wp-config.php. Check that line first: if it is the broken part, a reset does not help and still deletes the stored rules.', 'wp-control-mcp' ) ) . '</strong></p>';
		}
		self::open_form( 'reset', '' );
		self::password_input();
		echo ' <button type="submit" class="button">' . esc_html( __( 'Reset the stored settings', 'wp-control-mcp' ) ) . '</button></form>';
	}

	/* The rules now in force as one line for wp-config.php, where no one can remove them from wp-admin. */
	private static function render_define( $rules ) {
		$list = array();
		foreach ( $rules as $rule ) {
			$list[] = array( 'type' => $rule['type'], 'value' => $rule['value'], 'note' => $rule['note'] );
		}
		$config = array( 'rules' => $list, 'managed_code' => WPCMCP_Guardrails::managed_code_blocked() ? 'block' : 'allow' );
		$json   = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// In a single-quoted PHP string only the backslash and the quote need escaping.
		$line = "define( 'WPCMCP_GUARDRAILS', '" . addcslashes( (string) $json, "\\'" ) . "' );";

		echo '<h2>' . esc_html( __( 'Lock these rules in wp-config.php', 'wp-control-mcp' ) ) . '</h2>';
		echo '<p>' . esc_html( __( 'Put this line in wp-config.php, above "That\'s all, stop editing". If the constant is already there, replace it. These rules then cannot be removed in wp-admin.', 'wp-control-mcp' ) ) . '</p>';
		echo '<textarea readonly rows="4" class="large-text code" dir="ltr">' . esc_textarea( $line ) . '</textarea>';
	}

	private static function type_labels() {
		return array(
			'post'       => __( 'Post', 'wp-control-mcp' ),
			'front_page' => __( 'Front page', 'wp-control-mcp' ),
			'ability'    => __( 'Ability', 'wp-control-mcp' ),
			'post_type'  => __( 'Post type', 'wp-control-mcp' ),
			'area'       => __( 'Area', 'wp-control-mcp' ),
		);
	}

	private static function select_row( $name, $label, $options ) {
		echo '<tr><th scope="row"><label for="wpcmcp-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><select id="wpcmcp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	}

	private static function open_form( $op, $state ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="state" value="' . esc_attr( $state ) . '">';
		echo wp_nonce_field( self::ACTION, '_wpnonce', false, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core markup.
	}

	private static function password_input() {
		$label = __( 'Account password', 'wp-control-mcp' );
		echo '<input type="password" name="password" autocomplete="current-password" required aria-label="' . esc_attr( $label ) . '" placeholder="' . esc_attr( $label ) . '">';
	}

	private static function notice( $type, $message ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}
}
