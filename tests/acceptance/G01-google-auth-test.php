<?php
/** G01: Google service-account authentication and request boundaries. */
require __DIR__ . '/../lib/harness.php';

/* Keep the first task commit red until the module exists. */
if ( ! is_file( WPT_PLUGIN . '/modules/google-auth/module.php' ) ) {
	check( 'Google authentication module exists', false );
	finish();
}

finish();
