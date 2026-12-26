<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'content-write',
	'files'        => array( 'class-wpcmcp-content-write.php' ),
	'abilities'    => array( 'WPCMCP_Content_Write', 'abilities' ),
	'service_caps' => array( 'publish_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts' ),
);
