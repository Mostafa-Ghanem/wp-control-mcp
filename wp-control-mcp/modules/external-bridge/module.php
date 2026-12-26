<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'external-bridge',
	'files'     => array( 'class-wpcmcp-external-bridge.php' ),
	'abilities' => array( 'WPCMCP_External_Bridge', 'abilities' ),
	'boot'      => array( 'WPCMCP_External_Bridge', 'boot' ),
);
