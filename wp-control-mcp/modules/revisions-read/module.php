<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'revisions-read',
	'files'        => array( 'class-wpcmcp-revisions-read.php' ),
	'abilities'    => array( 'WPCMCP_Revisions_Read', 'abilities' ),
	'service_caps' => array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ),
);
