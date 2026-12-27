<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'elementor-document',
	'files'     => array( 'class-wpcmcp-elementor-document.php', 'class-wpcmcp-elementor-policy.php' ),
	'abilities' => array( 'WPCMCP_Elementor_Document', 'abilities' ),
	'boot'      => array( 'WPCMCP_Elementor_Document', 'boot' ),
);
