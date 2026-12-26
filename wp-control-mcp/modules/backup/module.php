<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'backup',
	'files'     => array( 'class-wpcmcp-backup.php' ),
	'abilities' => array( 'WPCMCP_Backup', 'abilities' ),
	'boot'      => array( 'WPCMCP_Backup', 'boot' ),
);
