<?php

defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'guardrails',
	'files'     => array( 'class-wpcmcp-guardrail-targets.php', 'class-wpcmcp-guardrails.php' ),
	'abilities' => array( 'WPCMCP_Guardrails', 'abilities' ),
	'boot'      => array( 'WPCMCP_Guardrails', 'boot' ),
);
