<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'backup-restore',
	'files'     => array( 'class-wpcmcp-backup-restore.php' ),
	'abilities' => array( 'WPCMCP_Backup_Restore', 'abilities' ),
);
