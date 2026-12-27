<?php
defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'elementor-page-create',
	'files'     => array( 'class-wpcmcp-elementor-layout.php', 'class-wpcmcp-elementor-page-create.php' ),
	'abilities' => array( 'WPCMCP_Elementor_Page_Create', 'abilities' ),
	'boot'      => array( 'WPCMCP_Elementor_Page_Create', 'boot' ),
);
