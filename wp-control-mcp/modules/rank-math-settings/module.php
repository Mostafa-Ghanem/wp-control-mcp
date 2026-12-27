<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'      => 'rank-math-settings',
	'files'     => array( 'class-wpcmcp-rank-math-settings.php' ),
	'abilities' => array( 'WPCMCP_Rank_Math_Settings', 'abilities' ),
	'boot'      => array( 'WPCMCP_Rank_Math_Settings', 'boot' ),
);
