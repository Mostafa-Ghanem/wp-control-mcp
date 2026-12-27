<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'seo-content',
	'files'        => array( 'class-wpcmcp-seo-content.php' ),
	'abilities'    => array( 'WPCMCP_SEO_Content', 'abilities' ),
	'boot'         => array( 'WPCMCP_SEO_Content', 'boot' ),
	'service_caps' => array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'read_private_posts' ),
);
