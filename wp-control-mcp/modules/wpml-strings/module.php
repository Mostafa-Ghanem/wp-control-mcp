<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'wpml-strings',
	'files'     => array(
		'class-wpcmcp-wpml-strings-adapter.php',
		'class-wpcmcp-wpml-strings.php',
	),
	'abilities' => array( 'WPCMCP_WPML_Strings', 'abilities' ),
	'boot'      => array( 'WPCMCP_WPML_Strings', 'boot' ),
);
