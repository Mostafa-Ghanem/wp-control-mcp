<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'header-read',
	'files'        => array( 'class-wpcmcp-header-read.php' ),
	'abilities'    => array( 'WPCMCP_Header_Read', 'abilities' ),
	'service_caps' => array( 'wpcmcp_manage_menus' ),
);
