<?php
/** H02: Phase 9 staging harness enforces host allowlist, protects credentials, cleans up drafts on failure, and validates IDs. */
require __DIR__ . '/../lib/harness.php';

$root        = dirname( __DIR__, 2 );
$phase9_dir  = $root . '/tests/staging/phase9';
$lib_path    = $phase9_dir . '/lib.sh';
$run_path    = $phase9_dir . '/run.sh';
$evidence    = $root . '/tests/staging/elementor/site-evidence.json';

/**
 * Resolve the bash executable (preferring Git Bash on Windows over WSL bash).
 *
 * @return string
 */
function h02_bash_bin() {
	if ( '\\' === DIRECTORY_SEPARATOR ) {
		foreach ( array( 'C:/Program Files/Git/bin/bash.exe', 'C:/Program Files/Git/usr/bin/bash.exe' ) as $candidate ) {
			if ( is_file( $candidate ) ) {
				return $candidate;
			}
		}
	}
	return 'bash';
}

/**
 * Run a bash command with controlled environment variables and return status/stdout/stderr.
 *
 * @param array  $cmd Command array starting with 'bash'.
 * @param array  $env Extra/override environment variables.
 * @param string $cwd Working directory.
 * @return array
 */
function h02_run_bash( $cmd, $env, $cwd ) {
	if ( isset( $cmd[0] ) && 'bash' === $cmd[0] ) {
		$cmd[0] = h02_bash_bin();
	}
	$base_env = getenv();
	if ( ! is_array( $base_env ) ) {
		$base_env = array();
	}
	foreach ( array( 'SITE_URL', 'STAGING_HOSTS', 'WP_USER', 'WP_APP_PASSWORD', 'WP_ADMIN_USER', 'WP_ADMIN_APP_PASSWORD', 'CURL_BIN' ) as $clear_key ) {
		unset( $base_env[ $clear_key ] );
	}
	foreach ( $env as $k => $v ) {
		if ( null === $v ) {
			unset( $base_env[ $k ] );
		} else {
			$base_env[ $k ] = (string) $v;
		}
	}

	$descriptors = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( $cmd, $descriptors, $pipes, $cwd, $base_env );
	if ( ! is_resource( $proc ) ) {
		return array( 'exit' => -1, 'stdout' => '', 'stderr' => 'proc_open failed' );
	}
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $proc );

	return array(
		'exit'   => $code,
		'stdout' => (string) $stdout,
		'stderr' => (string) $stderr,
	);
}

/**
 * Convert a Windows path to a forward-slash path usable in Git Bash.
 *
 * @param string $path Local filesystem path.
 * @return string
 */
function h02_bash_path( $path ) {
	return str_replace( '\\', '/', $path );
}

$tmp_dir = sys_get_temp_dir() . '/wpcmcp-h02-test-' . getmypid() . '-' . mt_rand( 1000, 9999 );
mkdir( $tmp_dir, 0700, true );

register_shutdown_function(
	static function () use ( $tmp_dir ) {
		if ( ! is_dir( $tmp_dir ) ) {
			return;
		}
		$items = scandir( $tmp_dir );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				@unlink( $tmp_dir . '/' . $item );
			}
		}
		@rmdir( $tmp_dir );
	}
);

check( 'phase9 lib.sh exists', is_file( $lib_path ), $lib_path );
check( 'phase9 run.sh exists', is_file( $run_path ), $run_path );
foreach ( array( 'H02.sh', 'E03.sh', 'C04.sh', 'V03.sh', 'SC1.sh' ) as $script_name ) {
	check( 'phase9 script exists: ' . $script_name, is_file( $phase9_dir . '/' . $script_name ), $script_name );
}

// 1. Host not in the list: exits before curl runs.
$curl_marker = $tmp_dir . '/curl-called.txt';
$fake_curl   = $tmp_dir . '/fake-curl.sh';
file_put_contents(
	$fake_curl,
	"#!/usr/bin/env bash\n"
	. "printf 'CALLED %s\\n' \"\$*\" >> '" . h02_bash_path( $curl_marker ) . "'\n"
	. "printf '200'\n"
);
@chmod( $fake_curl, 0755 );

$res_host = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'H02' ),
	array(
		'SITE_URL'        => 'https://live-production.example.com',
		'STAGING_HOSTS'   => 'staging.example.test',
		'WP_USER'         => 'svc-user',
		'WP_APP_PASSWORD' => 'secret-pass-value',
		'CURL_BIN'        => h02_bash_path( $fake_curl ),
	),
	$root
);
check( 'host not in STAGING_HOSTS exits non-zero', 0 !== $res_host['exit'], $res_host['exit'] );
check( 'host not in STAGING_HOSTS exits before curl runs', ! is_file( $curl_marker ), is_file( $curl_marker ) ? 'curl was called' : 'not called' );

// 2. Missing password: clear message, value never printed.
$res_nopass = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'H02' ),
	array(
		'SITE_URL'        => 'https://staging.example.test',
		'STAGING_HOSTS'   => 'staging.example.test',
		'WP_USER'         => 'svc-user',
		'WP_APP_PASSWORD' => null,
		'CURL_BIN'        => h02_bash_path( $fake_curl ),
	),
	$root
);
$nopass_out = $res_nopass['stdout'] . "\n" . $res_nopass['stderr'];
check( 'missing password exits non-zero', 0 !== $res_nopass['exit'], $res_nopass['exit'] );
check( 'missing password reports clear WP_APP_PASSWORD message', false !== strpos( $nopass_out, 'WP_APP_PASSWORD' ), trim( $nopass_out ) );

// Also verify a secret password value is never printed on auth error (HTTP 401).
$secret_pw      = 'S3cr3t-App-P4ss-DoNotPrint';
$fake_curl_401  = $tmp_dir . '/fake-curl-401.sh';
file_put_contents(
	$fake_curl_401,
	"#!/usr/bin/env bash\n"
	. "out=''\n"
	. "while [ \$# -gt 0 ]; do\n"
	. "  if [ \"\$1\" = '--output' ]; then out=\"\$2\"; shift 2; continue; fi\n"
	. "  shift\n"
	. "done\n"
	. "if [ -n \"\$out\" ]; then printf '{\"code\":\"rest_forbidden\"}' > \"\$out\"; fi\n"
	. "printf '401'\n"
);
@chmod( $fake_curl_401, 0755 );

$res_401 = h02_run_bash(
	array( 'bash', '-c', 'source "' . h02_bash_path( $lib_path ) . '" && p9_initialize "$META_URL" meta' ),
	array(
		'SITE_URL'        => 'https://staging.example.test',
		'STAGING_HOSTS'   => 'staging.example.test',
		'WP_USER'         => 'svc-user',
		'WP_APP_PASSWORD' => $secret_pw,
		'CURL_BIN'        => h02_bash_path( $fake_curl_401 ),
	),
	$root
);
$out_401 = $res_401['stdout'] . "\n" . $res_401['stderr'];
check( '401 failure never prints password value', 0 !== $res_401['exit'] && false === strpos( $out_401, $secret_pw ), trim( $out_401 ) );

// 3. A failing check still deletes the draft.
$curl_log         = $tmp_dir . '/curl-draft-log.txt';
$fake_curl_draft  = $tmp_dir . '/fake-curl-draft.sh';
file_put_contents(
	$fake_curl_draft,
	"#!/usr/bin/env bash\n"
	. "method='GET'\n"
	. "out=''\n"
	. "url=''\n"
	. "while [ \$# -gt 0 ]; do\n"
	. "  case \"\$1\" in\n"
	. "    --request|-X) method=\"\$2\"; shift 2 ;;\n"
	. "    --output|-o) out=\"\$2\"; shift 2 ;;\n"
	. "    --user|--header|--dump-header|--data-binary|--write-out) shift 2 ;;\n"
	. "    --silent|--show-error) shift ;;\n"
	. "    *) url=\"\$1\"; shift ;;\n"
	. "  esac\n"
	. "done\n"
	. "printf '%s %s\\n' \"\$method\" \"\$url\" >> '" . h02_bash_path( $curl_log ) . "'\n"
	. "if [ \"\$method\" = 'POST' ] && [[ \"\$url\" == */wp-json/wp/v2/pages ]]; then\n"
	. "  printf '{\"id\":9876,\"status\":\"draft\",\"modified_gmt\":\"2026-12-27T12:00:00\"}' > \"\$out\"\n"
	. "  printf '201'\n"
	. "elif [ \"\$method\" = 'DELETE' ] && [[ \"\$url\" == */wp-json/wp/v2/pages/9876?force=true ]]; then\n"
	. "  printf '{\"deleted\":true,\"previous\":{\"id\":9876}}' > \"\$out\"\n"
	. "  printf '200'\n"
	. "else\n"
	. "  printf '{}' > \"\$out\"\n"
	. "  printf '200'\n"
	. "fi\n"
);
@chmod( $fake_curl_draft, 0755 );

$res_fail_cleanup = h02_run_bash(
	array( 'bash', '-c', 'source "' . h02_bash_path( $lib_path ) . '" && PAGE_ID="$(p9_create_draft "H02 failing test")" && p9_fail "intentional failure"' ),
	array(
		'SITE_URL'        => 'https://staging.example.test',
		'STAGING_HOSTS'   => 'staging.example.test',
		'WP_USER'         => 'svc-user',
		'WP_APP_PASSWORD' => 'test-pass',
		'CURL_BIN'        => h02_bash_path( $fake_curl_draft ),
	),
	$root
);
$log_contents = is_file( $curl_log ) ? file_get_contents( $curl_log ) : '';
check( 'failing check exits non-zero', 0 !== $res_fail_cleanup['exit'], $res_fail_cleanup['exit'] );
check(
	'failing check still force-deletes the created draft',
	false !== strpos( $log_contents, 'DELETE https://staging.example.test/wp-json/wp/v2/pages/9876?force=true' ),
	trim( $log_contents )
);

// 4. run.sh with an unknown ID: exit 2.
$res_unknown = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'NOPE99' ),
	array(),
	$root
);
check( 'run.sh with unknown ID exits with code 2', 2 === $res_unknown['exit'], $res_unknown['exit'] );

// 5. Evidence file separates seen, refused, and absent.
$ev_data = is_file( $evidence ) ? json_decode( file_get_contents( $evidence ), true ) : null;
check( 'site-evidence.json is valid JSON', is_array( $ev_data ), json_last_error_msg() );
$has_buckets = is_array( $ev_data )
	&& isset( $ev_data['native_abilities']['service']['seen'] )
	&& isset( $ev_data['native_abilities']['service']['refused'] )
	&& isset( $ev_data['native_abilities']['service']['absent'] );
check( 'site-evidence.json separates seen, refused, and absent', $has_buckets, is_array( $ev_data ) ? array_keys( $ev_data ) : null );

finish();
