<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'wpml-menus',
	'files'     => array( 'class-wpcmcp-wpml-menus.php' ),
	'abilities' => array( 'WPCMCP_WPML_Menus', 'abilities' ),
	'boot'      => array( 'WPCMCP_WPML_Menus', 'boot' ),
);
