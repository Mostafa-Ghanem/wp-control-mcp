<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'content-read',
	'files'        => array( 'class-wpcmcp-content-read.php' ),
	'abilities'    => array( 'WPCMCP_Content_Read', 'abilities' ),
	'service_caps' => array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'read_private_posts' ),
);
