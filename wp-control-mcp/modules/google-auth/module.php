<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'         => 'google-auth',
	'files'        => array( 'class-wpcmcp-google-auth.php' ),
	'abilities'    => array( 'WPCMCP_Google_Auth', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_insights' ),
);
