<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'page-duplicate',
	'files'        => array( 'class-wpcmcp-page-duplicate.php' ),
	'abilities'    => array( 'WPCMCP_Page_Duplicate', 'abilities' ),
	'service_caps' => array( 'edit_posts' ),
);
