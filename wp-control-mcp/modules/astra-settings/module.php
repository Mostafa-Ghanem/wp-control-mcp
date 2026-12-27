<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'astra-settings',
	'files'     => array( 'class-wpcmcp-astra-settings.php' ),
	'abilities' => array( 'WPCMCP_Astra_Settings', 'abilities' ),
	'boot'      => array( 'WPCMCP_Astra_Settings', 'boot' ),
);
