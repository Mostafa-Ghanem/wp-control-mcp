<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'media-read',
	'files'        => array( 'class-wpcmcp-media-read.php' ),
	'abilities'    => array( 'WPCMCP_Media_Read', 'abilities' ),
);
