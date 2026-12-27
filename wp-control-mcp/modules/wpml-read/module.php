<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'wpml-read',
	'files'        => array( 'class-wpcmcp-wpml-read.php' ),
	'abilities'    => array( 'WPCMCP_WPML_Read', 'abilities' ),
	'service_caps' => array( 'edit_posts' ),
);
