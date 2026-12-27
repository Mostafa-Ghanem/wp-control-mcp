<?php
/**
 * AD1: wp-admin Settings > MCP Setup guide, local health checks, on-demand loopback check,
 * and core Site Health integration. Read-only: changes nothing and never creates or displays secrets.
 * Task: docs/tasks/AD1.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Admin_Setup {
	const SLUG            = 'wpcmcp-setup';
	const NONCE_ACTION    = 'wpcmcp_setup_live_check';
	const SITE_HEALTH_ID  = 'wpcmcp_setup_health';
	const MIN_WP_VERSION  = '6.9';
	const MIN_PHP_VERSION = '7.4';
	const SERVICE_ROLE    = 'grenada_mcp_service';

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'register_site_health_test' ) );
	}

	public static function register_menu() {
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'add_options_page' ) ) {
			return;
		}
		$title = __( 'MCP Setup', 'wp-control-mcp' );
		add_options_page( $title, $title, 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function register_site_health_test( $tests ) {
		if ( ! is_array( $tests ) ) {
			$tests = array();
		}
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}
		$tests['direct'][ self::SITE_HEALTH_ID ] = array(
			'label' => __( 'Grenada WP Control MCP Setup', 'wp-control-mcp' ),
			'test'  => array( __CLASS__, 'site_health_test' ),
		);
		return $tests;
	}

	/** Core Site Health direct test: aggregates all local checks without making HTTP requests. */
	public static function site_health_test() {
		$checks   = self::local_checks();
		$problems = array();
		$warnings = array();
		foreach ( $checks as $check ) {
			if ( 'problem' === $check['status'] ) {
				$problems[] = $check;
			} elseif ( 'warning' === $check['status'] ) {
				$warnings[] = $check;
			}
		}

		if ( $problems ) {
			$status  = 'critical';
			$color   = 'red';
			$label   = __( 'MCP setup has problems that need attention', 'wp-control-mcp' );
			$summary = __( 'One or more required MCP setup checks reported a problem.', 'wp-control-mcp' );
		} elseif ( $warnings ) {
			$status  = 'recommended';
			$color   = 'orange';
			$label   = __( 'MCP setup has recommended improvements', 'wp-control-mcp' );
			$summary = __( 'All required MCP setup checks passed, but some warnings should be reviewed.', 'wp-control-mcp' );
		} else {
			$status  = 'good';
			$color   = 'blue';
			$label   = __( 'MCP setup local checks passed', 'wp-control-mcp' );
			$summary = __( 'All local Grenada WP Control MCP setup checks passed.', 'wp-control-mcp' );
		}

		$description = '<p>' . esc_html( $summary ) . '</p>';
		$issues      = array_merge( $problems, $warnings );
		if ( $issues ) {
			$description .= '<ul>';
			foreach ( $issues as $issue ) {
				$description .= '<li><strong>' . esc_html( $issue['label'] ) . ' (' . esc_html( $issue['status'] ) . '):</strong> ' . esc_html( $issue['message'] ) . '</li>';
			}
			$description .= '</ul>';
		}

		$actions = '';
		if ( function_exists( 'admin_url' ) ) {
			$actions = '<p><a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open MCP Setup', 'wp-control-mcp' ) . '</a></p>';
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'MCP', 'wp-control-mcp' ),
				'color' => $color,
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => self::SITE_HEALTH_ID,
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$live_results = null;
		$live_notice  = '';
		if ( isset( $_POST['wpcmcp_live_check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
			$nonce = isset( $_POST['_wpnonce'] ) && is_scalar( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
			if ( function_exists( 'wp_verify_nonce' ) && wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
				$live_results = self::run_live_check();
			} else {
				$live_notice = __( 'The live check request could not be verified. Reload the page and try again.', 'wp-control-mcp' );
			}
		}

		$mcp_url   = self::endpoint_url( 'mcp' );
		$meta_url  = self::endpoint_url( 'meta' );
		$oauth_url = self::oauth_metadata_url();
		$has_user  = self::has_service_user();
		$links     = self::related_links();
		$checks    = self::local_checks();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'MCP Setup', 'wp-control-mcp' ) . '</h1>';
		echo '<p>' . esc_html__( 'Follow the four steps below to connect an MCP client and review your site health. This page makes no changes and never shows or creates passwords, tokens, or keys.', 'wp-control-mcp' ) . '</p>';

		if ( '' !== $live_notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $live_notice ) . '</p></div>';
		}

		self::render_guide( $mcp_url, $meta_url, $oauth_url, $has_user, $links );
		self::render_local_health( $checks );
		self::render_live_check( $live_results );

		echo '</div>';
	}

	/** Run all local checks without making any network requests or database writes. */
	public static function local_checks() {
		return array(
			self::check_versions(),
			self::check_mcp_adapter(),
			self::check_abilities_api(),
			self::check_https(),
			self::check_module_errors(),
			self::check_permalinks(),
			self::check_application_passwords(),
			self::check_oauth_module(),
			self::check_revisions(),
			self::check_trash_days(),
			self::check_cache_plugins(),
			self::check_managed_code(),
			self::check_guardrails_corrupt(),
			self::check_code_gate(),
		);
	}

	/**
	 * Run the on-demand loopback check against this site's own /mcp, /meta, and OAuth metadata URLs.
	 * Uses timeout 5, redirection 0 (no redirects followed), and no credentials.
	 */
	public static function run_live_check() {
		$args = array(
			'timeout'     => 5,
			'redirection' => 0,
			'headers'     => array(),
			'cookies'     => array(),
		);

		return array(
			self::probe_mcp_endpoint( 'live_mcp', __( 'Live check: /mcp endpoint', 'wp-control-mcp' ), self::endpoint_url( 'mcp' ), $args ),
			self::probe_mcp_endpoint( 'live_meta', __( 'Live check: /meta endpoint', 'wp-control-mcp' ), self::endpoint_url( 'meta' ), $args ),
			self::probe_oauth_metadata( self::oauth_metadata_url(), $args ),
		);
	}

	private static function render_guide( $mcp_url, $meta_url, $oauth_url, $has_user, $links ) {
		echo '<h2>' . esc_html__( 'Setup Guide', 'wp-control-mcp' ) . '</h2>';

		/* Step 1: Requirements. */
		echo '<h3>' . esc_html__( '1. Requirements', 'wp-control-mcp' ) . '</h3>';
		echo '<p>' . esc_html__( 'You need WordPress 6.9 or newer, PHP 7.4 or newer, the WordPress Abilities API, the official WordPress MCP Adapter plugin, HTTPS, and pretty permalinks. Check the Health Check table below to confirm every requirement is green.', 'wp-control-mcp' ) . '</p>';

		/* Step 2: Service account. */
		echo '<h3>' . esc_html__( '2. Service Account', 'wp-control-mcp' ) . '</h3>';
		$role = self::service_role();
		if ( $has_user ) {
			echo '<p>' . esc_html( sprintf( __( 'A service user with the %s role is configured on this site.', 'wp-control-mcp' ), $role ) ) . '</p>';
		} else {
			echo '<p>' . esc_html( sprintf( __( 'No user with the %s role was found. Create a dedicated WordPress user and assign it the Grenada MCP Service (%s) role instead of connecting with an Administrator account.', 'wp-control-mcp' ), $role, $role ) ) . '</p>';
		}
		if ( function_exists( 'admin_url' ) ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'user-new.php' ) ) . '">' . esc_html__( 'Add New User', 'wp-control-mcp' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( admin_url( 'users.php' ) ) . '">' . esc_html__( 'View Users', 'wp-control-mcp' ) . '</a></p>';
		}

		/* Step 3: Connection. */
		echo '<h3>' . esc_html__( '3. Connection', 'wp-control-mcp' ) . '</h3>';
		echo '<p>' . esc_html__( 'Connect your MCP client to one of the two endpoints below using either OAuth 2.1 or a WordPress Application Password created on the service user profile:', 'wp-control-mcp' ) . '</p>';
		echo '<ul>';
		echo '<li><strong>' . esc_html__( 'Meta-tools endpoint (recommended):', 'wp-control-mcp' ) . '</strong> <code dir="ltr">' . esc_html( $meta_url ) . '</code></li>';
		echo '<li><strong>' . esc_html__( 'Legacy frozen endpoint:', 'wp-control-mcp' ) . '</strong> <code dir="ltr">' . esc_html( $mcp_url ) . '</code></li>';
		echo '<li><strong>' . esc_html__( 'OAuth protected resource metadata:', 'wp-control-mcp' ) . '</strong> <code dir="ltr">' . esc_html( $oauth_url ) . '</code></li>';
		echo '</ul>';

		$snippet = wp_json_encode(
			array(
				'mcpServers' => array(
					'wordpress' => array(
						'url'     => $meta_url,
						'headers' => array(
							'Authorization' => 'Basic <BASE64_USERNAME_AND_APPLICATION_PASSWORD>',
						),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
		echo '<p>' . esc_html__( 'Sample client configuration using placeholders (replace the placeholder locally in your client; for OAuth-capable clients, omit the headers block and sign in via browser):', 'wp-control-mcp' ) . '</p>';
		echo '<pre dir="ltr"><code>' . esc_html( (string) $snippet ) . '</code></pre>';

		/* Step 4: First call. */
		echo '<h3>' . esc_html__( '4. First Call', 'wp-control-mcp' ) . '</h3>';
		$first_call = wp_json_encode(
			array(
				'calls' => array(
					array(
						'name'      => 'grenada-wp-control/site-context-get',
						'arguments' => new stdClass(),
					),
				),
			),
			JSON_UNESCAPED_SLASHES
		);
		echo '<p>' . esc_html__( 'Verify the connection on /meta by calling grenada-wp-control-tools-execute with site-context-get:', 'wp-control-mcp' ) . '</p>';
		echo '<pre dir="ltr"><code>' . esc_html( (string) $first_call ) . '</code></pre>';

		if ( $links ) {
			echo '<h3>' . esc_html__( 'Related MCP Pages', 'wp-control-mcp' ) . '</h3>';
			echo '<ul>';
			foreach ( $links as $link ) {
				echo '<li><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['label'] ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	private static function render_local_health( $checks ) {
		echo '<h2>' . esc_html__( 'Health Check', 'wp-control-mcp' ) . '</h2>';
		self::render_checks_table( $checks );
	}

	private static function render_live_check( $live_results ) {
		echo '<h2>' . esc_html__( 'Live Endpoint Check', 'wp-control-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'Run an on-demand loopback request to this site only (timeout 5 seconds, no redirects, no credentials) to confirm that /mcp and /meta reject unauthenticated requests and that OAuth metadata returns JSON.', 'wp-control-mcp' ) . '</p>';
		echo '<form method="post">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::NONCE_ACTION, '_wpnonce', false );
		}
		echo '<p><button type="submit" class="button button-primary" name="wpcmcp_live_check" value="1">' . esc_html__( 'Run Live Check', 'wp-control-mcp' ) . '</button></p>';
		echo '</form>';

		if ( is_array( $live_results ) ) {
			self::render_checks_table( $live_results );
		}
	}

	private static function render_checks_table( $checks ) {
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Check', 'wp-control-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'wp-control-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Details', 'wp-control-mcp' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $checks as $check ) {
			echo '<tr>';
			echo '<td><bdi>' . esc_html( $check['label'] ) . '</bdi></td>';
			echo '<td><strong class="wpcmcp-status wpcmcp-status-' . esc_attr( $check['status'] ) . '">' . esc_html( $check['status'] ) . '</strong></td>';
			echo '<td>' . esc_html( $check['message'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/* ---- Local health checks ---- */

	private static function check_versions() {
		$wp_version  = self::wp_version();
		$php_version = (string) PHP_VERSION;
		$wp_ok       = '' === $wp_version || version_compare( $wp_version, self::MIN_WP_VERSION, '>=' );
		$php_ok      = version_compare( $php_version, self::MIN_PHP_VERSION, '>=' );
		if ( ! $wp_ok || ! $php_ok ) {
			return self::item(
				'versions',
				__( 'WordPress and PHP versions', 'wp-control-mcp' ),
				'problem',
				__( 'Upgrade WordPress to 6.9 or newer and PHP to 7.4 or newer.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'versions',
			__( 'WordPress and PHP versions', 'wp-control-mcp' ),
			'good',
			__( 'WordPress and PHP meet the minimum requirements (WordPress 6.9+ and PHP 7.4+).', 'wp-control-mcp' )
		);
	}

	private static function check_mcp_adapter() {
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) ) {
			return self::item(
				'mcp_adapter',
				__( 'MCP Adapter', 'wp-control-mcp' ),
				'problem',
				__( 'Install and activate the official WordPress MCP Adapter plugin to expose the MCP endpoints.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'mcp_adapter',
			__( 'MCP Adapter', 'wp-control-mcp' ),
			'good',
			__( 'The official WordPress MCP Adapter plugin is active.', 'wp-control-mcp' )
		);
	}

	private static function check_abilities_api() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return self::item(
				'abilities_api',
				__( 'Abilities API', 'wp-control-mcp' ),
				'problem',
				__( 'Update to WordPress 6.9 or activate the Abilities API so plugin tools can register.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'abilities_api',
			__( 'Abilities API', 'wp-control-mcp' ),
			'good',
			__( 'The WordPress Abilities API is available.', 'wp-control-mcp' )
		);
	}

	private static function check_https() {
		$https = function_exists( 'wp_is_using_https' ) ? wp_is_using_https() : ( 0 === stripos( self::home_url(), 'https://' ) );
		if ( ! $https ) {
			return self::item(
				'https',
				__( 'HTTPS', 'wp-control-mcp' ),
				'problem',
				__( 'Enable HTTPS on this site before connecting an MCP client.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'https',
			__( 'HTTPS', 'wp-control-mcp' ),
			'good',
			__( 'The site uses HTTPS.', 'wp-control-mcp' )
		);
	}

	private static function check_module_errors() {
		if ( ! class_exists( 'WPCMCP_Module_Registry' ) || ! is_callable( array( 'WPCMCP_Module_Registry', 'errors' ) ) ) {
			return self::item(
				'module_errors',
				__( 'Plugin modules', 'wp-control-mcp' ),
				'warning',
				__( 'The module registry is not loaded, so module status could not be checked.', 'wp-control-mcp' )
			);
		}
		$errors = WPCMCP_Module_Registry::errors();
		if ( is_array( $errors ) && $errors ) {
			$parts = array();
			foreach ( $errors as $slug => $error ) {
				$msg     = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
				$parts[] = (string) $slug . ': ' . $msg;
			}
			return self::item(
				'module_errors',
				__( 'Plugin modules', 'wp-control-mcp' ),
				'problem',
				sprintf( __( 'Some modules failed to load and were skipped: %s', 'wp-control-mcp' ), implode( '; ', $parts ) )
			);
		}
		return self::item(
			'module_errors',
			__( 'Plugin modules', 'wp-control-mcp' ),
			'good',
			__( 'All plugin modules loaded without errors.', 'wp-control-mcp' )
		);
	}

	private static function check_permalinks() {
		$structure = trim( (string) get_option( 'permalink_structure', '' ) );
		if ( '' === $structure ) {
			return self::item(
				'permalinks',
				__( 'Permalinks', 'wp-control-mcp' ),
				'warning',
				__( 'Switch from Plain permalinks under Settings > Permalinks so /wp-json/ MCP URLs work cleanly.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'permalinks',
			__( 'Permalinks', 'wp-control-mcp' ),
			'good',
			__( 'Pretty permalinks are enabled.', 'wp-control-mcp' )
		);
	}

	private static function check_application_passwords() {
		$available = function_exists( 'wp_is_application_passwords_available' )
			? (bool) wp_is_application_passwords_available()
			: ( 0 === stripos( self::home_url(), 'https://' ) );
		if ( ! $available ) {
			return self::item(
				'application_passwords',
				__( 'Application Passwords', 'wp-control-mcp' ),
				'warning',
				__( 'Enable HTTPS or remove filters disabling Application Passwords if you plan to connect without OAuth.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'application_passwords',
			__( 'Application Passwords', 'wp-control-mcp' ),
			'good',
			__( 'WordPress Application Passwords are available.', 'wp-control-mcp' )
		);
	}

	private static function check_oauth_module() {
		if ( class_exists( 'WPCMCP_OAuth_Resource' ) && class_exists( 'WPCMCP_OAuth_Server' ) ) {
			return self::item(
				'oauth_module',
				__( 'OAuth module', 'wp-control-mcp' ),
				'good',
				__( 'The built-in OAuth resource and authorization server modules are active.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'oauth_module',
			__( 'OAuth module', 'wp-control-mcp' ),
			'warning',
			__( 'Ensure the OAuth modules are loaded if you want browser-based OAuth sign-in.', 'wp-control-mcp' )
		);
	}

	private static function check_revisions() {
		if ( defined( 'WP_POST_REVISIONS' ) && ( false === WP_POST_REVISIONS || 0 === WP_POST_REVISIONS || '0' === WP_POST_REVISIONS ) ) {
			return self::item(
				'revisions',
				__( 'Post revisions', 'wp-control-mcp' ),
				'warning',
				__( 'Enable WP_POST_REVISIONS in wp-config.php so page edits have an extra safety net.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'revisions',
			__( 'Post revisions', 'wp-control-mcp' ),
			'good',
			__( 'WordPress post revisions are enabled.', 'wp-control-mcp' )
		);
	}

	private static function check_trash_days() {
		if ( defined( 'EMPTY_TRASH_DAYS' ) && (int) EMPTY_TRASH_DAYS <= 0 ) {
			return self::item(
				'trash_days',
				__( 'Trash retention (EMPTY_TRASH_DAYS)', 'wp-control-mcp' ),
				'warning',
				__( 'Set EMPTY_TRASH_DAYS to a positive number in wp-config.php so trashed pages are not permanently deleted immediately.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'trash_days',
			__( 'Trash retention (EMPTY_TRASH_DAYS)', 'wp-control-mcp' ),
			'good',
			__( 'WordPress trash retention is enabled.', 'wp-control-mcp' )
		);
	}

	private static function check_cache_plugins() {
		if ( class_exists( 'WPCMCP_Site_Context' ) && is_callable( array( 'WPCMCP_Site_Context', 'cache_plugins' ) ) ) {
			$caches = WPCMCP_Site_Context::cache_plugins();
		} else {
			$caches = array(
				'litespeed' => defined( 'LSCWP_V' ),
				'wp_rocket' => defined( 'WP_ROCKET_VERSION' ),
			);
		}
		$active = is_array( $caches ) ? array_filter( $caches ) : array();
		if ( count( $active ) >= 2 ) {
			return self::item(
				'cache_plugins',
				__( 'Page cache plugins', 'wp-control-mcp' ),
				'warning',
				__( 'Two page cache plugins are active at once; disable one to avoid stale or conflicting pages.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'cache_plugins',
			__( 'Page cache plugins', 'wp-control-mcp' ),
			'good',
			__( 'No conflicting page cache plugins were detected.', 'wp-control-mcp' )
		);
	}

	private static function check_managed_code() {
		if ( ! class_exists( 'WPCMCP_Guardrails' ) || ! is_callable( array( 'WPCMCP_Guardrails', 'managed_code_blocked' ) ) ) {
			return self::item(
				'managed_code',
				__( 'Managed code for service account', 'wp-control-mcp' ),
				'warning',
				__( 'The guardrails module is not loaded, so managed plugin code is not blocked for the service account.', 'wp-control-mcp' )
			);
		}
		if ( ! WPCMCP_Guardrails::managed_code_blocked() ) {
			return self::item(
				'managed_code',
				__( 'Managed code for service account', 'wp-control-mcp' ),
				'warning',
				__( 'Managed plugin code is allowed for the service account; block it in MCP Guardrails unless needed.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'managed_code',
			__( 'Managed code for service account', 'wp-control-mcp' ),
			'good',
			__( 'Managed plugin code is blocked for the service account.', 'wp-control-mcp' )
		);
	}

	private static function check_guardrails_corrupt() {
		if ( ! class_exists( 'WPCMCP_Guardrails' ) || ! is_callable( array( 'WPCMCP_Guardrails', 'rules' ) ) ) {
			return self::item(
				'guardrails_corrupt',
				__( 'Guardrails configuration', 'wp-control-mcp' ),
				'warning',
				__( 'The guardrails module is not loaded.', 'wp-control-mcp' )
			);
		}
		if ( is_wp_error( WPCMCP_Guardrails::rules() ) ) {
			return self::item(
				'guardrails_corrupt',
				__( 'Guardrails configuration', 'wp-control-mcp' ),
				'problem',
				__( 'Guardrail settings are corrupt and every MCP write is refused; repair or reset them in MCP Guardrails.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'guardrails_corrupt',
			__( 'Guardrails configuration', 'wp-control-mcp' ),
			'good',
			__( 'Guardrail settings are valid.', 'wp-control-mcp' )
		);
	}

	private static function check_code_gate() {
		if ( ! class_exists( 'WPCMCP_Code_Gate' ) ) {
			return self::item(
				'code_gate',
				__( 'Code execution gate', 'wp-control-mcp' ),
				'good',
				__( 'The code execution gate module is not loaded.', 'wp-control-mcp' )
			);
		}
		$open = is_callable( array( 'WPCMCP_Code_Gate', 'execution_enabled' ) ) && WPCMCP_Code_Gate::execution_enabled();
		if ( ! $open ) {
			$window = get_option( WPCMCP_Code_Gate::OPT_WINDOW, null );
			if ( is_array( $window ) && isset( $window['expires_at'] ) && (int) $window['expires_at'] > time() ) {
				$open = true;
			}
		}
		if ( $open ) {
			return self::item(
				'code_gate',
				__( 'Code execution gate', 'wp-control-mcp' ),
				'warning',
				__( 'The code execution gate window is open; close it in Tools > Code Execution Gate when finished.', 'wp-control-mcp' )
			);
		}
		return self::item(
			'code_gate',
			__( 'Code execution gate', 'wp-control-mcp' ),
			'good',
			__( 'The code execution gate is closed.', 'wp-control-mcp' )
		);
	}

	/* ---- Live loopback probes ---- */

	private static function probe_mcp_endpoint( $id, $label, $url, $args ) {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return self::item( $id, $label, 'warning', __( 'The WordPress HTTP API is unavailable for loopback checks.', 'wp-control-mcp' ) );
		}
		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::item(
				$id,
				$label,
				'warning',
				__( 'The loopback request failed or timed out; your host may block self-requests, so test the endpoint from your MCP client.', 'wp-control-mcp' )
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			return self::item(
				$id,
				$label,
				'good',
				sprintf( __( 'Unauthenticated request was rejected as expected with HTTP %d.', 'wp-control-mcp' ), $code )
			);
		}
		if ( $code >= 200 && $code < 300 ) {
			return self::item(
				$id,
				$label,
				'problem',
				sprintf( __( 'The endpoint returned HTTP %d without authentication; check your authentication and server rules immediately.', 'wp-control-mcp' ), $code )
			);
		}
		if ( $code >= 300 && $code < 400 ) {
			return self::item(
				$id,
				$label,
				'warning',
				sprintf( __( 'The endpoint returned a redirect (HTTP %d) which was not followed; check your site URL and HTTPS rules.', 'wp-control-mcp' ), $code )
			);
		}
		return self::item(
			$id,
			$label,
			'problem',
			sprintf( __( 'The endpoint returned HTTP %d; check that MCP Adapter and pretty permalinks are active.', 'wp-control-mcp' ), $code )
		);
	}

	private static function probe_oauth_metadata( $url, $args ) {
		$id    = 'live_oauth';
		$label = __( 'Live check: OAuth metadata', 'wp-control-mcp' );
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return self::item( $id, $label, 'warning', __( 'The WordPress HTTP API is unavailable for loopback checks.', 'wp-control-mcp' ) );
		}
		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::item(
				$id,
				$label,
				'warning',
				__( 'The loopback request to the OAuth metadata URL failed or timed out.', 'wp-control-mcp' )
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			$body    = (string) wp_remote_retrieve_body( $response );
			$decoded = json_decode( $body, true );
			if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) {
				return self::item(
					$id,
					$label,
					'good',
					__( 'The OAuth metadata URL returned HTTP 200 with valid JSON.', 'wp-control-mcp' )
				);
			}
			return self::item(
				$id,
				$label,
				'problem',
				__( 'The OAuth metadata URL returned HTTP 200 but the body was not valid JSON.', 'wp-control-mcp' )
			);
		}
		if ( $code >= 300 && $code < 400 ) {
			return self::item(
				$id,
				$label,
				'warning',
				sprintf( __( 'The OAuth metadata URL returned a redirect (HTTP %d) which was not followed.', 'wp-control-mcp' ), $code )
			);
		}
		return self::item(
			$id,
			$label,
			class_exists( 'WPCMCP_OAuth_Resource' ) ? 'problem' : 'warning',
			sprintf( __( 'The OAuth metadata URL returned HTTP %d instead of HTTP 200 with JSON.', 'wp-control-mcp' ), $code )
		);
	}

	/* ---- Helpers ---- */

	private static function item( $id, $label, $status, $message ) {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
		);
	}

	private static function endpoint_url( $endpoint ) {
		$path = 'wp-control-mcp/' . $endpoint;
		if ( function_exists( 'rest_url' ) ) {
			return (string) rest_url( $path );
		}
		return rtrim( self::home_url(), '/' ) . '/wp-json/' . $path;
	}

	private static function oauth_metadata_url() {
		if ( class_exists( 'WPCMCP_OAuth_Resource' ) && is_callable( array( 'WPCMCP_OAuth_Resource', 'metadata_url' ) ) ) {
			return (string) WPCMCP_OAuth_Resource::metadata_url();
		}
		$origin = preg_replace( '#\A([^:/]+://[^/]+).*\z#s', '$1', self::home_url() );
		return $origin . '/.well-known/oauth-protected-resource';
	}

	private static function home_url() {
		return function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
	}

	private static function wp_version() {
		if ( function_exists( 'get_bloginfo' ) ) {
			return (string) get_bloginfo( 'version' );
		}
		return isset( $GLOBALS['wp_version'] ) && is_scalar( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
	}

	private static function service_role() {
		return class_exists( 'WPCMCP_Roles' ) && defined( 'WPCMCP_Roles::ROLE' ) ? WPCMCP_Roles::ROLE : self::SERVICE_ROLE;
	}

	private static function has_service_user() {
		if ( ! function_exists( 'get_users' ) ) {
			return false;
		}
		$users = get_users(
			array(
				'role'   => self::service_role(),
				'fields' => 'ID',
				'number' => 1,
			)
		);
		return is_array( $users ) && ! empty( $users );
	}

	private static function related_links() {
		if ( ! function_exists( 'admin_url' ) ) {
			return array();
		}
		$links = array();
		if ( class_exists( 'WPCMCP_OAuth_Server' ) ) {
			$links[] = array(
				'label' => __( 'OAuth Clients', 'wp-control-mcp' ),
				'url'   => admin_url( 'options-general.php?page=wpcmcp-oauth' ),
			);
		}
		if ( class_exists( 'WPCMCP_External_Bridge' ) ) {
			$slug    = defined( 'WPCMCP_External_Bridge::PAGE_SLUG' ) ? WPCMCP_External_Bridge::PAGE_SLUG : 'wpcmcp-external-profiles';
			$links[] = array(
				'label' => __( 'External Profiles', 'wp-control-mcp' ),
				'url'   => admin_url( 'options-general.php?page=' . $slug ),
			);
		}
		if ( class_exists( 'WPCMCP_Guardrails_Admin' ) ) {
			$slug    = defined( 'WPCMCP_Guardrails_Admin::SLUG' )
				? WPCMCP_Guardrails_Admin::SLUG
				: ( defined( 'WPCMCP_Guardrails_Admin::PAGE_SLUG' ) ? WPCMCP_Guardrails_Admin::PAGE_SLUG : 'wpcmcp-guardrails' );
			$links[] = array(
				'label' => __( 'MCP Guardrails', 'wp-control-mcp' ),
				'url'   => admin_url( 'options-general.php?page=' . $slug ),
			);
		}
		if ( class_exists( 'WPCMCP_Code_Gate' ) ) {
			$slug    = defined( 'WPCMCP_Code_Gate::PAGE_SLUG' ) ? WPCMCP_Code_Gate::PAGE_SLUG : 'wpcmcp-code-gate';
			$links[] = array(
				'label' => __( 'Code Execution Gate', 'wp-control-mcp' ),
				'url'   => admin_url( 'tools.php?page=' . $slug ),
			);
		}
		if ( class_exists( 'WPCMCP_Audit_Viewer' ) ) {
			$slug    = defined( 'WPCMCP_Audit_Viewer::SLUG' ) ? WPCMCP_Audit_Viewer::SLUG : 'wpcmcp-audit-log';
			$links[] = array(
				'label' => __( 'MCP Audit Log', 'wp-control-mcp' ),
				'url'   => admin_url( 'tools.php?page=' . $slug ),
			);
		}
		return $links;
	}
}
