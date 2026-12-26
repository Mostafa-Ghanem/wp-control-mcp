<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'menus-read',
	'files'        => array( 'class-wpcmcp-menus-read.php' ),
	'abilities'    => array( 'WPCMCP_Menus_Read', 'abilities' ),
	'service_caps' => array( 'wpcmcp_manage_menus' ),
);
