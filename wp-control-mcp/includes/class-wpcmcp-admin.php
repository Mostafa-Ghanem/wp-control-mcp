<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Admin {
	const PAGE_SLUG = 'wp-control-mcp';

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
	}

	public static function admin_menu() {
		add_management_page(
			__( 'WP Control MCP', 'wp-control-mcp' ),
			__( 'WP Control MCP', 'wp-control-mcp' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'wp-control-mcp' ) );
		}

		$message = '';
		$token   = '';
		if ( isset( $_POST['wpcmcp_action'] ) ) {
			check_admin_referer( 'wpcmcp_token_action' );
			$action = sanitize_key( wp_unslash( $_POST['wpcmcp_action'] ) );
			if ( 'generate' === $action ) {
				$user_id = isset( $_POST['wpcmcp_user_id'] ) ? absint( $_POST['wpcmcp_user_id'] ) : get_current_user_id();
				$result  = WPCMCP_Auth::generate_token( $user_id );
				if ( is_wp_error( $result ) ) {
					$message = $result->get_error_message();
				} else {
					$token   = $result;
					$message = __( 'A new token was generated. Copy it now; it will not be shown again.', 'wp-control-mcp' );
				}
			} elseif ( 'revoke' === $action ) {
				WPCMCP_Auth::revoke_token();
				$message = __( 'The MCP API token was revoked.', 'wp-control-mcp' );
			}
		}

		$info  = WPCMCP_Auth::token_info();
		$users = get_users( array( 'role__in' => array( 'administrator', 'editor' ), 'orderby' => 'user_login' ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'WP Control MCP', 'wp-control-mcp' ); ?></h1>
			<p><?php echo esc_html__( 'Secure WordPress abilities exposed through the official MCP Adapter.', 'wp-control-mcp' ); ?></p>
			<?php if ( $message ) : ?><div class="notice notice-info inline"><p><?php echo esc_html( $message ); ?></p></div><?php endif; ?>
			<?php if ( $token ) : ?>
				<div class="notice notice-warning inline"><p><strong><?php echo esc_html__( 'New token (copy once):', 'wp-control-mcp' ); ?></strong></p><p><code style="user-select:all;word-break:break-all"><?php echo esc_html( $token ); ?></code></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Connection', 'wp-control-mcp' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
				<tr><td><strong>MCP endpoint</strong></td><td><code><?php echo esc_html( rest_url( 'wp-control-mcp/mcp' ) ); ?></code></td></tr>
				<tr><td><strong>Token</strong></td><td><?php echo ! empty( $info['configured'] ) ? esc_html__( 'Configured', 'wp-control-mcp' ) : esc_html__( 'Not configured', 'wp-control-mcp' ); ?></td></tr>
				<tr><td><strong>Header</strong></td><td><code>Authorization: Bearer &lt;token&gt;</code> <?php echo esc_html__( 'or', 'wp-control-mcp' ); ?> <code>X-WP-Control-Key: &lt;token&gt;</code></td></tr>
			</tbody></table>

			<h2><?php echo esc_html__( 'Token management', 'wp-control-mcp' ); ?></h2>
			<p><?php echo esc_html__( 'Use a dedicated WordPress service user where possible. The token only authenticates MCP and WP Control routes.', 'wp-control-mcp' ); ?></p>
			<form method="post" style="margin-bottom:16px">
				<?php wp_nonce_field( 'wpcmcp_token_action' ); ?>
				<input type="hidden" name="wpcmcp_action" value="generate">
				<select name="wpcmcp_user_id">
					<?php foreach ( $users as $user ) : ?>
						<option value="<?php echo esc_attr( $user->ID ); ?>"><?php echo esc_html( $user->user_login . ' — ' . implode( ', ', $user->roles ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Generate / Rotate Token', 'wp-control-mcp' ), 'primary', 'submit', false ); ?>
			</form>
			<?php if ( ! empty( $info['configured'] ) ) : ?>
				<form method="post">
					<?php wp_nonce_field( 'wpcmcp_token_action' ); ?>
					<input type="hidden" name="wpcmcp_action" value="revoke">
					<?php submit_button( __( 'Revoke Token', 'wp-control-mcp' ), 'delete', 'submit', false, array( 'onclick' => "return confirm('Revoke the active MCP token?')" ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
