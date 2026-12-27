<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'elementor-edit',
	'files'     => array( 'class-wpcmcp-elementor-edit.php' ),
	'abilities' => array( 'WPCMCP_Elementor_Edit', 'abilities' ),
	'boot'      => array( 'WPCMCP_Elementor_Edit', 'boot' ),
);
