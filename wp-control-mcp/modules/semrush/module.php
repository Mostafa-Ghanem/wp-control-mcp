<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'         => 'semrush',
	'files'        => array( 'class-wpcmcp-semrush.php' ),
	'abilities'    => array( 'WPCMCP_Semrush', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_insights' ),
);
