<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'         => 'ga4',
	'files'        => array( 'class-wpcmcp-ga4.php' ),
	'abilities'    => array( 'WPCMCP_GA4', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_insights' ),
);
