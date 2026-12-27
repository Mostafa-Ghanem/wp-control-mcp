<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'forms-read',
	'files'        => array(
		'class-wpcmcp-forms-read.php',
		'class-wpcmcp-forms-elementor.php',
		'class-wpcmcp-forms-contact-form-7.php',
		'class-wpcmcp-forms-wpforms.php',
		'class-wpcmcp-forms-gravity-forms.php',
		'class-wpcmcp-forms-fluent-forms.php',
	),
	'abilities'    => array( 'WPCMCP_Forms_Read', 'abilities' ),
);
