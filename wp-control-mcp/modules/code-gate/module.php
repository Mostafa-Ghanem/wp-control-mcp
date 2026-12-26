<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'code-gate',
	'files'     => array( 'class-wpcmcp-code-gate.php' ),
	'abilities' => array( 'WPCMCP_Code_Gate', 'abilities' ),
	'boot'      => array( 'WPCMCP_Code_Gate', 'boot' ),
);
