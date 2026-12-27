<?php
/**
 * AD2: the read-only wp-admin page Tools > MCP Audit Log and its CSV export. All data comes from WPCMCP_Audit_Read,
 * which returns metadata only. Nothing here writes, deletes or restores. Task: docs/tasks/AD2.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Audit_Viewer {
	const SLUG        = 'wpcmcp-audit-log';
	const ACTION      = 'wpcmcp_audit_export';
	const PER_PAGE    = 20;
	const EXPORT_MAX  = 5000;
	const EXPORT_STEP = 100;
	const WRITE_FILTERS      = array( 'ability', 'status', 'resource_type', 'resource_id', 'date_from', 'date_to' );
	const CHECKPOINT_FILTERS = array( 'type', 'resource_type', 'resource_id' );

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'export' ) );
	}

	public static function register_menu() {
		if ( ! self::can_view() ) {
			return;
		}
		// The menu takes one capability, and an administrator need not hold wpcmcp_view_audit.
		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'wpcmcp_view_audit';
		$title      = __( 'MCP Audit Log', 'wp-control-mcp' );
		add_management_page( $title, $title, $capability, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! self::can_view() ) {
			return;
		}
		$tab = 'checkpoints' === self::query_value( 'tab' ) ? 'checkpoints' : 'writes';

		echo '<div class="wrap"><h1>' . esc_html( __( 'MCP Audit Log', 'wp-control-mcp' ) ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		$tabs = array( 'writes' => __( 'Writes', 'wp-control-mcp' ), 'checkpoints' => __( 'Checkpoints', 'wp-control-mcp' ) );
		foreach ( $tabs as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::page_url( array( 'tab' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		if ( ! class_exists( 'WPCMCP_Audit_Read' ) ) {
			self::notice( __( 'The audit reader module is not available.', 'wp-control-mcp' ) );
		} elseif ( 'writes' === $tab ) {
			self::render_writes();
		} else {
			self::render_checkpoints();
		}
		echo '</div>';
	}

	public static function export() {
		if ( ! self::can_view() ) {
			self::refuse( __( 'You are not allowed to export the audit log.', 'wp-control-mcp' ), 403 );
		}
		if ( ! wp_verify_nonce( self::query_value( '_wpnonce' ), self::ACTION ) ) {
			self::refuse( __( 'The export link has expired. Reload the audit log and try again.', 'wp-control-mcp' ), 403 );
		}
		if ( ! class_exists( 'WPCMCP_Audit_Read' ) ) {
			self::refuse( __( 'The audit reader module is not available.', 'wp-control-mcp' ), 500 );
		}

		$input = self::filters( self::WRITE_FILTERS ) + array( 'per_page' => self::EXPORT_STEP );
		$rows  = array();
		for ( $page = 1; count( $rows ) < self::EXPORT_MAX; $page++ ) {
			$result = WPCMCP_Audit_Read::list_audit( array( 'page' => $page ) + $input );
			if ( is_wp_error( $result ) ) {
				self::refuse( $result->get_error_message(), 400 );
			}
			// Keyed by post: a write logged during the export shifts the pages and would repeat a row.
			foreach ( $result['items'] as $item ) {
				$rows[ $item['post_id'] ] = $item;
			}
			if ( ! $result['has_more'] ) {
				break;
			}
		}

		nocache_headers();
		if ( ! headers_sent() ) {
			foreach ( self::csv_headers() as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}

		// The byte order mark makes spreadsheets read Arabic as UTF-8.
		echo "\xEF\xBB\xBF";
		echo self::csv_line( array( 'time', 'user', 'ability', 'operation', 'resource_type', 'resource_id', 'status', 'error_code', 'checkpoint_id', 'corrupt' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, not HTML.
		foreach ( array_slice( $rows, 0, self::EXPORT_MAX ) as $item ) {
			echo self::csv_line( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, not HTML.
				array(
					self::site_time( $item['timestamp'] ),
					self::user_name( $item['actor_user_id'] ),
					$item['ability_name'],
					$item['operation_type'],
					$item['resource_type'],
					$item['resource_id'],
					$item['status'],
					$item['error'],
					$item['checkpoint_id'],
					$item['corrupt'] ? 'yes' : 'no',
				)
			);
		}
	}

	public static function csv_headers() {
		return array(
			'Content-Type'           => 'text/csv; charset=utf-8',
			'Content-Disposition'    => 'attachment; filename="mcp-audit-' . gmdate( 'Y-m-d' ) . '.csv"',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'no-store, no-cache, must-revalidate, max-age=0',
			'Pragma'                 => 'no-cache',
		);
	}

	/** One quoted CSV cell. A leading ' stops a spreadsheet from reading the text as a formula. */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	private static function csv_line( $values ) {
		return implode( ',', array_map( array( __CLASS__, 'csv_cell' ), $values ) ) . "\r\n";
	}

	private static function render_writes() {
		$filters = self::filters( self::WRITE_FILTERS );
		$page    = self::page_number();

		self::filter_form(
			'writes',
			$filters,
			array(
				'ability'       => __( 'Ability', 'wp-control-mcp' ),
				'status'        => __( 'Status', 'wp-control-mcp' ),
				'resource_type' => __( 'Resource type', 'wp-control-mcp' ),
				'resource_id'   => __( 'Resource ID', 'wp-control-mcp' ),
				'date_from'     => __( 'From (UTC day)', 'wp-control-mcp' ),
				'date_to'       => __( 'To (UTC day)', 'wp-control-mcp' ),
			)
		);

		$result = WPCMCP_Audit_Read::list_audit( $filters + array( 'page' => $page, 'per_page' => self::PER_PAGE ) );
		if ( is_wp_error( $result ) ) {
			self::notice( $result->get_error_message() );
			return;
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( array( 'action' => self::ACTION ) + $filters );
		wp_nonce_field( self::ACTION, '_wpnonce', false );
		/* translators: %d: the largest number of rows in one export. */
		echo '<p><button type="submit" class="button">' . esc_html( sprintf( __( 'Export CSV (at most %d rows)', 'wp-control-mcp' ), self::EXPORT_MAX ) ) . '</button></p></form>';

		self::table_start( array( __( 'Time', 'wp-control-mcp' ), __( 'User', 'wp-control-mcp' ), __( 'Ability', 'wp-control-mcp' ), __( 'Resource', 'wp-control-mcp' ), __( 'Status', 'wp-control-mcp' ), __( 'Error code', 'wp-control-mcp' ), __( 'Checkpoint', 'wp-control-mcp' ) ) );
		foreach ( $result['items'] as $item ) {
			$time = self::site_time( $item['timestamp'] );
			if ( $item['corrupt'] ) {
				/* translators: %d: post ID of the broken audit record. */
				echo '<tr><td>' . self::cell( $time ) . '</td><td colspan="6"><strong>' . esc_html( sprintf( __( 'Corrupt entry (record %d): its details cannot be read.', 'wp-control-mcp' ), $item['post_id'] ) ) . '</strong></td></tr>';
				continue;
			}
			self::table_row(
				array(
					self::cell( $time ),
					self::cell( self::user_name( $item['actor_user_id'] ) ),
					self::cell( $item['ability_name'] ),
					self::cell( $item['resource_type'] ) . ' ' . self::cell( $item['resource_id'] ),
					self::cell( $item['status'] ),
					self::cell( $item['error'] ),
					self::cell( $item['checkpoint_id'] ),
				)
			);
		}
		self::table_end( $result, 7 );
		self::pager( 'writes', $filters, $result );
	}

	private static function render_checkpoints() {
		$filters = self::filters( self::CHECKPOINT_FILTERS );
		$page    = self::page_number();

		self::filter_form(
			'checkpoints',
			$filters,
			array(
				'type'          => __( 'Checkpoint type', 'wp-control-mcp' ),
				'resource_type' => __( 'Resource type', 'wp-control-mcp' ),
				'resource_id'   => __( 'Resource ID', 'wp-control-mcp' ),
			)
		);

		$result = WPCMCP_Audit_Read::list_checkpoints( $filters + array( 'page' => $page, 'per_page' => self::PER_PAGE ) );
		if ( is_wp_error( $result ) ) {
			self::notice( $result->get_error_message() );
			return;
		}

		echo '<p class="wpcmcp-help">' . esc_html( __( 'This page restores nothing. To undo a write, ask your MCP client to send the call shown to the tool grenada-wp-control-tools-execute. It is a dry run of checkpoint-restore; to apply it, repeat it with "confirm": true instead of "dry_run", and "expected_state_hash" set to the state_hash of the dry run.', 'wp-control-mcp' ) ) . '</p>';

		self::table_start( array( __( 'ID', 'wp-control-mcp' ), __( 'Time', 'wp-control-mcp' ), __( 'Type', 'wp-control-mcp' ), __( 'Resource', 'wp-control-mcp' ), __( 'Ability', 'wp-control-mcp' ), __( 'Restorable', 'wp-control-mcp' ), __( 'Restore call', 'wp-control-mcp' ) ) );
		foreach ( $result['items'] as $item ) {
			$call = '';
			if ( true === $item['restorable'] ) {
				$json = wp_json_encode(
					array( 'calls' => array( array( 'name' => 'grenada-wp-control/checkpoint-restore', 'arguments' => array( 'checkpoint_id' => (int) $item['checkpoint_id'], 'dry_run' => true ) ) ) ),
					JSON_UNESCAPED_SLASHES
				);
				$call = '<code dir="ltr">' . esc_html( $json ) . '</code>';
			}
			self::table_row(
				array(
					self::cell( $item['checkpoint_id'] ),
					self::cell( self::site_time( $item['created_at'] ) ),
					self::cell( $item['type'] ) . ( $item['corrupt'] ? ' <strong>' . esc_html( __( 'Corrupt', 'wp-control-mcp' ) ) . '</strong>' : '' ),
					self::cell( $item['resource_type'] ) . ' ' . self::cell( $item['resource_id'] ),
					self::cell( $item['ability_name'] ),
					esc_html( $item['restorable'] ? __( 'Yes', 'wp-control-mcp' ) : __( 'No', 'wp-control-mcp' ) ),
					$call,
				)
			);
		}
		self::table_end( $result, 7 );
		self::pager( 'checkpoints', $filters, $result );
	}

	private static function filter_form( $tab, $filters, $labels ) {
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		self::hidden( array( 'page' => self::SLUG, 'tab' => $tab ) );
		echo '<p>';
		foreach ( $labels as $name => $label ) {
			$type = 0 === strpos( $name, 'date_' ) ? 'date' : 'text';
			echo '<label>' . esc_html( $label ) . ' <input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( isset( $filters[ $name ] ) ? $filters[ $name ] : '' ) . '" /></label> ';
		}
		echo '<input type="submit" class="button" value="' . esc_attr( __( 'Filter', 'wp-control-mcp' ) ) . '" /></p></form>';
	}

	private static function hidden( $values ) {
		foreach ( $values as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	private static function table_start( $headings ) {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $headings as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	/* Each cell is HTML that the caller has already escaped. */
	private static function table_row( $cells ) {
		echo '<tr><td>' . implode( '</td><td>', $cells ) . '</td></tr>';
	}

	private static function table_end( $result, $columns ) {
		if ( ! $result['items'] ) {
			echo '<tr><td colspan="' . (int) $columns . '">' . esc_html( __( 'Nothing to show.', 'wp-control-mcp' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/* An escaped value, isolated so that Latin IDs keep their order in a right-to-left page. */
	private static function cell( $value ) {
		return null === $value || '' === (string) $value ? '' : '<bdi>' . esc_html( (string) $value ) . '</bdi>';
	}

	private static function pager( $tab, $filters, $result ) {
		$links = array();
		if ( $result['page'] > 1 ) {
			$links['prev'] = array( $result['page'] - 1, __( 'Previous', 'wp-control-mcp' ) );
		}
		if ( $result['has_more'] ) {
			$links['next'] = array( $result['page'] + 1, __( 'Next', 'wp-control-mcp' ) );
		}
		echo '<p>';
		foreach ( $links as $class => $link ) {
			$url = self::page_url( array( 'tab' => $tab ) + $filters + array( 'paged' => $link[0] ) );
			echo '<a class="wpcmcp-' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $link[1] ) . '</a> ';
		}
		echo '</p>';
	}

	private static function page_url( $args ) {
		return admin_url( 'tools.php' ) . '?' . http_build_query( array( 'page' => self::SLUG ) + $args, '', '&' );
	}

	/* A request value as clean text. Arrays and missing values are the empty string. */
	private static function query_value( $key ) {
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters.
	}

	private static function filters( $names ) {
		$filters = array();
		foreach ( $names as $name ) {
			$value = self::query_value( $name );
			if ( '' !== $value ) {
				$filters[ $name ] = $value;
			}
		}
		return $filters;
	}

	private static function page_number() {
		return max( 1, (int) self::query_value( 'paged' ) );
	}

	/* A stored UTC time in the site's time zone. */
	private static function site_time( $iso ) {
		$time = is_string( $iso ) ? strtotime( $iso ) : false;
		return false === $time ? '' : wp_date( 'Y-m-d H:i:s', $time );
	}

	private static function user_name( $user_id ) {
		if ( null === $user_id ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? $user->user_login : '#' . (int) $user_id;
	}

	private static function can_view() {
		return current_user_can( 'manage_options' ) || current_user_can( 'wpcmcp_view_audit' );
	}

	private static function notice( $message ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
	}

	private static function refuse( $message, $status ) {
		wp_die( esc_html( $message ), '', array( 'response' => (int) $status ) );
	}
}
