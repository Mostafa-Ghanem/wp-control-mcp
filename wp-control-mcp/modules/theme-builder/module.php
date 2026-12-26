<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'theme-builder',
	'files'     => array( 'class-wpcmcp-theme-builder.php' ),
	'abilities' => array( 'WPCMCP_Theme_Builder', 'abilities' ),
);
