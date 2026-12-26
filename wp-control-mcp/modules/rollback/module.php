<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'rollback',
	'files'     => array( 'class-wpcmcp-rollback.php' ),
	'abilities' => array( 'WPCMCP_Rollback', 'abilities' ),
	'boot'      => array( 'WPCMCP_Rollback', 'boot' ),
);
