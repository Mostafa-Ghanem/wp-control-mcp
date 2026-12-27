<?php
defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'elementor-preview',
	'files'     => array( 'class-wpcmcp-elementor-preflight.php', 'class-wpcmcp-elementor-preview.php' ),
	'abilities' => array( 'WPCMCP_Elementor_Preview', 'abilities' ),
);
