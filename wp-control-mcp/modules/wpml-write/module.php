<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'wpml-write',
	'files'        => array( 'class-wpcmcp-wpml-write.php' ),
	'abilities'    => array( 'WPCMCP_WPML_Write', 'abilities' ),
	'service_caps' => array( 'edit_posts' ),
);
