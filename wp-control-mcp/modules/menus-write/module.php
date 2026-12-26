<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'menus-write',
	'files'        => array( 'class-wpcmcp-menus-write.php' ),
	'abilities'    => array( 'WPCMCP_Menus_Write', 'abilities' ),
	'service_caps' => array( 'wpcmcp_manage_menus' ),
	'boot'         => array( 'WPCMCP_Menus_Write', 'boot' ),
);
