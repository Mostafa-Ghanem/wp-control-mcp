<?php

defined( 'ABSPATH' ) || exit;

return array(
	'core/get-site-info' => array(
		'mode'    => 'read',
		'note'    => 'Read WordPress site information.',
		'state'   => null,
		'restore' => null,
	),
	'core/content-query' => array(
		'mode'    => 'read',
		'note'    => 'Query WordPress content.',
		'state'   => null,
		'restore' => null,
	),
	'core/users-query' => array(
		'mode'    => 'read',
		'note'    => 'Query WordPress users.',
		'state'   => null,
		'restore' => null,
	),
);
