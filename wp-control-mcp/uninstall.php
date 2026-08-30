<?php
/**
 * WP Control MCP uninstall handler.
 * Data is preserved by default for forensic/audit safety.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Deliberately do not delete audit logs, snapshots, or credentials automatically.
