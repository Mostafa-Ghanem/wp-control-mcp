<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'oauth-resource',
	'files'     => array( 'class-wpcmcp-oauth-resource.php' ),
	'abilities' => array( 'WPCMCP_OAuth_Resource', 'abilities' ),
	'boot'      => array( 'WPCMCP_OAuth_Resource', 'boot' ),
);
