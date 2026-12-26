<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'redirect-manage',
	'files'     => array( 'class-wpcmcp-redirect-manage.php' ),
	'abilities' => array( 'WPCMCP_Redirect_Manage', 'abilities' ),
);
