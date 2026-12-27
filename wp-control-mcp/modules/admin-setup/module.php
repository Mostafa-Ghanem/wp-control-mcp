<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'admin-setup',
	'files'     => array( 'class-wpcmcp-admin-setup.php' ),
	'abilities' => array( 'WPCMCP_Admin_Setup', 'abilities' ),
	'boot'      => array( 'WPCMCP_Admin_Setup', 'boot' ),
);
