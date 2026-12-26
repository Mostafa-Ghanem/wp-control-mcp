<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'terms',
	'files'        => array( 'class-wpcmcp-terms.php' ),
	'abilities'    => array( 'WPCMCP_Terms', 'abilities' ),
	'service_caps' => array( 'edit_posts' ),
);
