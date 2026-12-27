<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'cache-purge',
	'files'     => array( 'class-wpcmcp-cache-purge.php' ),
	'abilities' => array( 'WPCMCP_Cache_Purge', 'abilities' ),
	'boot'      => array( 'WPCMCP_Cache_Purge', 'boot' ),
);
