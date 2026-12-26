<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'meta-tools',
	'files'     => array( 'class-wpcmcp-meta-tools.php' ),
	'abilities' => array( 'WPCMCP_Meta_Tools', 'abilities' ),
	'boot'      => array( 'WPCMCP_Meta_Tools', 'boot' ),
);
