<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'elementor-kit',
	'files'     => array( 'class-wpcmcp-elementor-kit.php' ),
	'abilities' => array( 'WPCMCP_Elementor_Kit', 'abilities' ),
	'boot'      => array( 'WPCMCP_Elementor_Kit', 'boot' ),
);
