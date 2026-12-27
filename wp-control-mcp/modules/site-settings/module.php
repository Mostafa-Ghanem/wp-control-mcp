<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'site-settings',
	'files'     => array( 'class-wpcmcp-site-settings.php' ),
	'abilities' => array( 'WPCMCP_Site_Settings', 'abilities' ),
	'boot'      => array( 'WPCMCP_Site_Settings', 'boot' ),
);
