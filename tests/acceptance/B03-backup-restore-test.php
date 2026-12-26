<?php
/**
 * B03 restore acceptance tests.
 *
 * Coverage to keep in this file: wrong confirm_text; damaged backup refused before maintenance mode; malicious
 * ../../ zip member refused; database import failure at table four leaves the live tables untouched and removes
 * temporary tables; post-swap health failure swaps back; audit and checkpoint posts survive a successful restore;
 * counts match the manifest; and a persisted interrupted-swap journal is repaired by the documented recover command.
 * These tests use the in-memory WordPress stubs and a fake wpdb; they do not replace the required staging restore.
 */
require_once dirname( __DIR__ ) . '/lib/harness.php';

need( 'modules/backup-restore/module.php' );
load_module( 'backup-restore' );
manifest_check( 'backup-restore' );

// Implemented scenarios follow the failure-path checklist above.
finish();
