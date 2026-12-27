<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'site-context',
	'files'     => array( 'class-wpcmcp-site-context.php' ),
	'abilities' => array( 'WPCMCP_Site_Context', 'abilities' ),
);
