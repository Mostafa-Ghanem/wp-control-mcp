<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'         => 'search-console',
	'files'        => array( 'class-wpcmcp-search-console.php' ),
	'abilities'    => array( 'WPCMCP_Search_Console', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_insights' ),
);
