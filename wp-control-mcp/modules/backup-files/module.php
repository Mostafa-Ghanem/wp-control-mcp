<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'backup-files',
	'files'     => array( 'class-wpcmcp-backup-files.php' ),
	'abilities' => array( 'WPCMCP_Backup_Files', 'abilities' ),
	'boot'      => array( 'WPCMCP_Backup_Files', 'boot' ),
);
