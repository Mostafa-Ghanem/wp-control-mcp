<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'checkpoint-info',
	'files'     => array( 'class-wpcmcp-checkpoint-info.php' ),
	'abilities' => array( 'WPCMCP_Checkpoint_Info', 'abilities' ),
	'boot'      => array( 'WPCMCP_Checkpoint_Info', 'boot' ),
);
