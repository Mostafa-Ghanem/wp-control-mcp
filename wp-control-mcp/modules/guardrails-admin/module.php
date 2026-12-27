<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'guardrails-admin',
	'files'     => array( 'class-wpcmcp-guardrails-admin.php' ),
	'abilities' => array( 'WPCMCP_Guardrails_Admin', 'abilities' ),
	'boot'      => array( 'WPCMCP_Guardrails_Admin', 'boot' ),
);
