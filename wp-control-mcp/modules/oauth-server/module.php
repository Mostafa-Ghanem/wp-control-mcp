<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'     => 'oauth-server',
	'files'    => array( 'class-wpcmcp-oauth-server.php' ),
	'abilities' => array( 'WPCMCP_OAuth_Server', 'abilities' ),
	'boot'     => array( 'WPCMCP_OAuth_Server', 'boot' ),
);
