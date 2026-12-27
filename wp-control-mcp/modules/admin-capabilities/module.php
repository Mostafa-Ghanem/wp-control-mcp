<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'admin-capabilities',
	'files'     => array( 'class-wpcmcp-admin-capabilities.php' ),
	'abilities' => array( 'WPCMCP_Admin_Capabilities', 'abilities' ),
	'boot'      => array( 'WPCMCP_Admin_Capabilities', 'boot' ),
);
