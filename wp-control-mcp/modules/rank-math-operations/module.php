<?php
defined( 'ABSPATH' ) || exit;

return array(
	'slug'      => 'rank-math-operations',
	'files'     => array( 'class-wpcmcp-rank-math-operations.php' ),
	'abilities' => array( 'WPCMCP_Rank_Math_Operations', 'abilities' ),
	'boot'      => array( 'WPCMCP_Rank_Math_Operations', 'boot' ),
);
