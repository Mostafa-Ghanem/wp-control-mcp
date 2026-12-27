<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'forms-write',
	'files'     => array( 'class-wpcmcp-forms-write.php' ),
	'abilities' => array( 'WPCMCP_Forms_Write', 'abilities' ),
	'boot'      => array( 'WPCMCP_Forms_Write', 'boot' ),
);
