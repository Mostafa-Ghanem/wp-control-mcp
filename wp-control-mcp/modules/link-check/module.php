<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'link-check',
	'files'        => array( 'class-wpcmcp-link-check.php' ),
	'abilities'    => array( 'WPCMCP_Link_Check', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_insights' ),
	'boot'         => array( 'WPCMCP_Link_Check', 'boot' ),
);
