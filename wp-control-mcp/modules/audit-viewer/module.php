<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'audit-viewer',
	'files'     => array( 'class-wpcmcp-audit-viewer.php' ),
	'abilities' => array( 'WPCMCP_Audit_Viewer', 'abilities' ),
	'boot'      => array( 'WPCMCP_Audit_Viewer', 'boot' ),
);
