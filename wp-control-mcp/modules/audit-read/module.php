<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'audit-read',
	'files'        => array( 'class-wpcmcp-audit-read.php' ),
	'abilities'    => array( 'WPCMCP_Audit_Read', 'abilities' ),
	'service_caps' => array( 'wpcmcp_view_audit' ),
);
