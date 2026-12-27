<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'media-upload',
	'files'     => array( 'class-wpcmcp-media-image.php', 'class-wpcmcp-media-upload.php' ),
	'abilities' => array( 'WPCMCP_Media_Upload', 'abilities' ),
	'boot'      => array( 'WPCMCP_Media_Upload', 'boot' ),
);
