<?php
/** H02: Phase 9 staging harness enforces host allowlist, protects credentials, cleans up drafts/sessions, and executes all check scripts cleanly. */
require __DIR__ . '/../lib/harness.php';

$root       = dirname( __DIR__, 2 );
$phase9_dir = $root . '/tests/staging/phase9';
$lib_path   = $phase9_dir . '/lib.sh';
$run_path   = $phase9_dir . '/run.sh';
$evidence   = $root . '/tests/staging/elementor/site-evidence.json';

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
	foreach ( array( 'SITE_URL', 'STAGING_HOSTS', 'WP_USER', 'WP_APP_PASSWORD', 'WP_ADMIN_USER', 'WP_ADMIN_APP_PASSWORD', 'CURL_BIN', 'EVIDENCE_OUT', 'FAKE_CURL_MODE', 'FAKE_CURL_STATE', 'FAKE_CURL_LOG', 'E03_SOURCE_PAGE_ID', 'C04_SOURCE_PAGE_ID', 'V03_SOURCE_PAGE_ID' ) as $clear_key ) {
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
$secret_pw     = 'S3cr3t-App-P4ss-DoNotPrint';
$fake_curl_401 = $tmp_dir . '/fake-curl-401.sh';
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
$curl_log        = $tmp_dir . '/curl-draft-log.txt';
$fake_curl_draft = $tmp_dir . '/fake-curl-draft.sh';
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

// 6. Full end-to-end mock-curl harness for H02, E03, C04, V03, SC1 and regression checks.
$mock_py = $tmp_dir . '/mock-curl.py';
file_put_contents(
	$mock_py,
	<<<'PY'
import json
import os
import sys

args = sys.argv[1:]
method = "GET"
out_file = ""
hdr_file = ""
data_str = ""
user_auth = ""
url = ""
i = 0
while i < len(args):
    a = args[i]
    if a in ("--request", "-X"):
        method = args[i + 1]; i += 2
    elif a in ("--output", "-o"):
        out_file = args[i + 1]; i += 2
    elif a == "--dump-header":
        hdr_file = args[i + 1]; i += 2
    elif a == "--data-binary":
        data_str = args[i + 1]; i += 2
    elif a == "--user":
        user_auth = args[i + 1]; i += 2
    elif a in ("--header", "--write-out"):
        i += 2
    elif a in ("--silent", "--show-error"):
        i += 1
    else:
        url = a; i += 1

mode = os.environ.get("FAKE_CURL_MODE", "ok")
state_path = os.environ.get("FAKE_CURL_STATE", "")
log_path = os.environ.get("FAKE_CURL_LOG", "")

if log_path:
    with open(log_path, "a", encoding="utf-8") as lf:
        lf.write(f"{method} {url}\n")

state = {}
if state_path and os.path.isfile(state_path):
    with open(state_path, encoding="utf-8") as sf:
        state = json.load(sf)

def save_state():
    if state_path:
        with open(state_path, "w", encoding="utf-8") as sf:
            json.dump(state, sf)

def write_out(obj, status=200, headers=""):
    if hdr_file:
        with open(hdr_file, "w", encoding="utf-8") as hf:
            hf.write(headers)
    if out_file and out_file != "/dev/null":
        with open(out_file, "w", encoding="utf-8") as of:
            if isinstance(obj, str):
                of.write(obj)
            else:
                json.dump(obj, of)
    sys.stdout.write(str(status))

is_admin = user_auth.startswith("admin-user:")

# Homepage GET for cache headers
if method == "GET" and url.rstrip("/") == "https://staging.example.test":
    write_out("<html>cached by WP Rocket</html>", 200, "HTTP/1.1 200 OK\r\nx-litespeed-cache: hit\r\n")
    sys.exit(0)

# Preview page GET
if method == "GET" and "preview=true" in url:
    write_out("<html><body>E03 preview</body></html>", 200)
    sys.exit(0)

# WP REST users/me
if method == "GET" and "/wp-json/wp/v2/users/me" in url:
    caps = {"edit_pages": True, "unfiltered_html": is_admin}
    write_out({"id": 1 if is_admin else 2, "capabilities": caps}, 200)
    sys.exit(0)

# WP REST plugins (NOTE: WordPress REST omits .php suffix!)
if method == "GET" and "/wp-json/wp/v2/plugins" in url:
    if not is_admin:
        write_out({"code": "rest_forbidden"}, 403)
    else:
        write_out([
            {"plugin": "elementor/elementor", "status": "active", "version": "4.1.4"},
            {"plugin": "elementor-pro/elementor-pro", "status": "active", "version": "4.1.1"},
            {"plugin": "wp-control-mcp/wp-control-mcp", "status": "active", "version": "1.0.0"},
            {"plugin": "litespeed-cache/litespeed-cache", "status": "active", "version": "6.5"},
        ], 200)
    sys.exit(0)

# WP Abilities API list & probe
if method == "GET" and "/wp-json/wp-abilities/v1/abilities" in url:
    tail = url.split("/wp-json/wp-abilities/v1/abilities", 1)[1]
    if tail == "":
        write_out([
            {"name": "elementor/get-structure"},
            {"name": "elementor/list-widget-schemas"},
            {"name": "elementor-pro/manage-form-submissions"},
        ], 200)
    elif tail.endswith("/elementor/get-structure") or tail.endswith("/elementor/list-widget-schemas"):
        write_out({"name": tail.lstrip("/")}, 200)
    elif tail.endswith("/elementor/publish-document"):
        write_out({"code": "rest_forbidden"}, 403)
    else:
        write_out({"code": "rest_ability_not_found"}, 404)
    sys.exit(0)

# WP REST create draft page
if method == "POST" and url.endswith("/wp-json/wp/v2/pages"):
    body = json.loads(data_str)
    next_id = state.get("next_id", 500) + 1
    state["next_id"] = next_id
    meta = body.get("meta", {}) if isinstance(body.get("meta"), dict) else {}
    pages = state.setdefault("pages", {})
    raw_el = meta.get("_elementor_data", "")
    pages[str(next_id)] = {
        "id": next_id,
        "title": body.get("title", ""),
        "content": body.get("content", ""),
        "status": "draft",
        "modified_gmt": "2026-12-27T12:00:00",
        "elementor_data": raw_el,
        "orig_elementor_data": raw_el,
    }
    save_state()
    write_out({"id": next_id, "status": "draft", "modified_gmt": "2026-12-27T12:00:00"}, 201)
    sys.exit(0)

# WP REST read page (?context=edit)
if method == "GET" and "/wp-json/wp/v2/pages/" in url:
    pid = url.split("/wp-json/wp/v2/pages/", 1)[1].split("?", 1)[0]
    page = state.get("pages", {}).get(pid, {})
    write_out({
        "id": int(pid),
        "status": "draft",
        "meta": {"_elementor_data": page.get("elementor_data", "")},
    }, 200)
    sys.exit(0)

# WP REST delete draft page
if method == "DELETE" and "/wp-json/wp/v2/pages/" in url:
    pid = url.split("/wp-json/wp/v2/pages/", 1)[1].split("?", 1)[0]
    write_out({"deleted": True, "previous": {"id": int(pid)}}, 200)
    sys.exit(0)

# MCP session close
if method == "DELETE":
    write_out("", 204)
    sys.exit(0)

# MCP POST endpoints
if method == "POST":
    req = json.loads(data_str) if data_str else {}
    rpc_method = req.get("method", "")
    req_id = req.get("id", 1)

    if rpc_method == "initialize":
        if "/elementor/v1/mcp" in url:
            write_out({"code": "rest_no_route"}, 404)
        else:
            write_out(
                {"jsonrpc": "2.0", "id": req_id, "result": {"protocolVersion": "2025-11-25"}},
                200,
                "HTTP/1.1 200 OK\r\nMcp-Session-Id: sess-mock-123\r\n",
            )
        sys.exit(0)

    if rpc_method == "notifications/initialized":
        write_out("", 202)
        sys.exit(0)

    if rpc_method == "tools/list":
        write_out({"jsonrpc": "2.0", "id": req_id, "result": {"tools": [{"name": "elementor-get-structure"}]}}, 200)
        sys.exit(0)

    if rpc_method == "tools/call":
        tool = req.get("params", {}).get("name", "")
        targs = req.get("params", {}).get("arguments", {})

        def ok_mcp(payload):
            write_out({"jsonrpc": "2.0", "id": req_id, "result": {"structuredContent": payload}}, 200)

        if tool == "grenada-wp-control-wordpress-get-site-info":
            ok_mcp({"wordpress_version": "6.9.1", "php_version": "8.2.15"})
            sys.exit(0)

        if tool == "grenada-wp-control-wordpress-get-page":
            pid = str(targs["page_id"])
            p = state["pages"][pid]
            ok_mcp({"id": p["id"], "status": "draft", "modified_gmt": p["modified_gmt"]})
            sys.exit(0)

        if tool == "grenada-wp-control-wordpress-update-page":
            if mode == "c04_false_pass":
                write_out({"jsonrpc": "2.0", "id": req_id, "result": {"isError": True, "content": [{"type": "text", "text": "simulated write error"}]}}, 200)
                sys.exit(0)
            ok_mcp({"updated": True, "page_id": targs["page_id"]})
            sys.exit(0)

        if tool == "grenada-wp-control-elementor-update-widget":
            pid = str(targs["page_id"])
            p = state["pages"][pid]
            p["elementor_data"] = p["elementor_data"].replace("Before Heading", "After Heading").replace("Original", "Updated")
            save_state()
            ok_mcp({
                "verified": True,
                "checkpoint_id": 777,
                "checkpoint": {"id": 777, "resource_type": "elementor", "resource_id": pid, "restorable": True},
            })
            sys.exit(0)

        if tool == "grenada-wp-control-tools-execute":
            call = targs["calls"][0]
            cname = call["name"]
            cargs = call["arguments"]

            if cname == "grenada-wp-control/wordpress-update-page":
                ok_mcp({"results": [{"name": cname, "status": "error", "error": {"code": "wpcmcp_use_elementor_tools", "message": "Use Elementor tools"}}]})
                sys.exit(0)

            if cname == "grenada-wp-control/page-duplicate":
                if "source_id" not in cargs:
                    ok_mcp({"results": [{"name": cname, "status": "error", "error": {"code": "wpcmcp_invalid_input", "message": "source_id required"}}]})
                    sys.exit(0)
                if cargs.get("dry_run") is True:
                    ok_mcp({"results": [{"name": cname, "status": "ok", "data": {"dry_run": True, "state_hash": "dup-hash-src-42"}}]})
                    sys.exit(0)
                if cargs.get("confirm") is True:
                    if cargs.get("expected_state_hash") != "dup-hash-src-42":
                        ok_mcp({"results": [{"name": cname, "status": "error", "error": {"code": "wpcmcp_state_hash_required", "message": "Missing expected_state_hash"}}]})
                        sys.exit(0)
                    new_id = state.get("next_id", 600) + 1
                    state["next_id"] = new_id
                    raw_el = '[{"id":"v03sec1","elType":"section","settings":{},"elements":[{"id":"v03col1","elType":"column","settings":{"_column_size":100},"elements":[{"id":"v03hdg1","elType":"widget","widgetType":"heading","settings":{"title":"V03 Original"}}]}]}]'
                    state.setdefault("pages", {})[str(new_id)] = {
                        "id": new_id,
                        "title": "Duplicated draft",
                        "content": "",
                        "status": "draft",
                        "modified_gmt": "2026-12-27T12:00:00",
                        "elementor_data": raw_el,
                        "orig_elementor_data": raw_el,
                    }
                    save_state()
                    ok_mcp({"results": [{"name": cname, "status": "ok", "data": {"applied": True, "new_post_id": new_id}}]})
                    sys.exit(0)

            if cname == "grenada-wp-control/checkpoint-restore":
                if cargs.get("dry_run") is True:
                    ok_mcp({"results": [{"name": cname, "status": "ok", "data": {"dry_run": True, "state_hash": "hash-after-edit-abc123", "resource_type": "elementor"}}]})
                    sys.exit(0)
                if cargs.get("confirm") is True:
                    if cargs.get("expected_state_hash") != "hash-after-edit-abc123":
                        ok_mcp({"results": [{"name": cname, "status": "error", "error": {"code": "wpcmcp_state_hash_required", "message": "Missing or wrong expected_state_hash"}}]})
                        sys.exit(0)
                    if mode == "e03_restore_fail":
                        ok_mcp({"results": [{"name": cname, "status": "error", "error": {"code": "wpcmcp_write_failed", "message": "Restore failed"}}]})
                        sys.exit(0)
                    # Restore raw _elementor_data on all pages
                    for pid, p in state.get("pages", {}).items():
                        if mode == "e03_byte_mismatch":
                            p["elementor_data"] = p["orig_elementor_data"] + " "
                        else:
                            p["elementor_data"] = p["orig_elementor_data"]
                    save_state()
                    ok_mcp({"results": [{"name": cname, "status": "ok", "data": {"applied": True, "restored_checkpoint_id": cargs["checkpoint_id"]}}]})
                    sys.exit(0)

            if cname == "grenada-wp-control/site-context-get":
                payload = {"site_name": "Staging", "wp": "6.9", "php": "8.2", "role": "admin" if is_admin else "service"}
                if mode == "sc1_oversize":
                    payload["pad"] = "x" * 2100
                elif is_admin:
                    payload["plugins"] = ["elementor", "wp-control-mcp"]
                else:
                    payload["hidden"] = ["plugins", "exact_versions"]
                ok_mcp({"results": [{"name": cname, "status": "ok", "data": payload}]})
                sys.exit(0)

write_out({}, 404)
PY
);

$mock_curl_bin = $tmp_dir . '/mock-curl.sh';
file_put_contents(
	$mock_curl_bin,
	"#!/usr/bin/env bash\n"
	. "exec \"\${PYTHON:-python}\" '" . h02_bash_path( $mock_py ) . "' \"\$@\"\n"
);
@chmod( $mock_curl_bin, 0755 );

$common_env = array(
	'SITE_URL'              => 'https://staging.example.test',
	'STAGING_HOSTS'         => 'staging.example.test',
	'WP_USER'               => 'svc-user',
	'WP_APP_PASSWORD'       => 'svc-pass',
	'WP_ADMIN_USER'         => 'admin-user',
	'WP_ADMIN_APP_PASSWORD' => 'admin-pass',
	'CURL_BIN'              => h02_bash_path( $mock_curl_bin ),
);

// 6a. H02.sh end-to-end: records Elementor 4.1.4 + Pro 4.1.1 without .php suffix, closes sessions cleanly (exit 0).
$h02_ev_out = $tmp_dir . '/h02-out-evidence.json';
$h02_log    = $tmp_dir . '/h02-log.txt';
$res_h02    = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'H02' ),
	array_merge(
		$common_env,
		array(
			'EVIDENCE_OUT'  => h02_bash_path( $h02_ev_out ),
			'FAKE_CURL_LOG' => h02_bash_path( $h02_log ),
		)
	),
	$root
);
check( 'H02.sh exits 0 cleanly (no cleanup unbound variable)', 0 === $res_h02['exit'], $res_h02['stderr'] );
$h02_ev = is_file( $h02_ev_out ) ? json_decode( file_get_contents( $h02_ev_out ), true ) : null;
check( 'H02.sh records Elementor core version from REST plugin ID without .php', is_array( $h02_ev ) && '4.1.4' === ( $h02_ev['versions']['elementor_core'] ?? null ), $h02_ev['versions'] ?? null );
check( 'H02.sh records Elementor Pro version from REST plugin ID without .php', is_array( $h02_ev ) && '4.1.1' === ( $h02_ev['versions']['elementor_pro'] ?? null ), $h02_ev['versions'] ?? null );
check( 'H02.sh records wp-control-mcp version', is_array( $h02_ev ) && '1.0.0' === ( $h02_ev['versions']['wp_control_mcp'] ?? null ), $h02_ev['versions'] ?? null );
check(
	'H02.sh separates seen, refused, and absent abilities',
	is_array( $h02_ev )
	&& in_array( 'elementor/get-structure', $h02_ev['native_abilities']['service']['seen'], true )
	&& in_array( 'elementor/publish-document', $h02_ev['native_abilities']['service']['refused'], true )
	&& in_array( 'elementor/manage-site-parts', $h02_ev['native_abilities']['service']['absent'], true ),
	$h02_ev['native_abilities']['service'] ?? null
);
$h02_log_text = is_file( $h02_log ) ? file_get_contents( $h02_log ) : '';
check( 'H02.sh closes MCP sessions during cleanup', false !== strpos( $h02_log_text, 'DELETE https://staging.example.test/wp-json/wp-control-mcp/mcp' ), $h02_log_text );

// 6b. C04.sh end-to-end: passes with 3rd arg JSON (no extra brace), and fails on MCP isError (no false PASS).
$c04_state = $tmp_dir . '/c04-state.json';
$res_c04   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'C04' ),
	array_merge( $common_env, array( 'FAKE_CURL_STATE' => h02_bash_path( $c04_state ) ) ),
	$root
);
check( 'C04.sh completes end-to-end with exit 0', 0 === $res_c04['exit'], $res_c04['stdout'] . "\n" . $res_c04['stderr'] );

$c04_err_state = $tmp_dir . '/c04-err-state.json';
$res_c04_err   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'C04' ),
	array_merge(
		$common_env,
		array(
			'FAKE_CURL_STATE' => h02_bash_path( $c04_err_state ),
			'FAKE_CURL_MODE'  => 'c04_false_pass',
		)
	),
	$root
);
check( 'C04.sh fails when wordpress-update-page returns MCP isError=true (no false PASS)', 0 !== $res_c04_err['exit'], $res_c04_err['stdout'] );

// 6c. E03.sh end-to-end: passes with expected_state_hash and exact _elementor_data byte hash; fails on restore error or 1-byte mismatch.
$e03_state = $tmp_dir . '/e03-state.json';
$res_e03   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'E03' ),
	array_merge( $common_env, array( 'FAKE_CURL_STATE' => h02_bash_path( $e03_state ) ) ),
	$root
);
check( 'E03.sh completes end-to-end with expected_state_hash and exact _elementor_data SHA-256', 0 === $res_e03['exit'], $res_e03['stdout'] . "\n" . $res_e03['stderr'] );

$e03_fail_state = $tmp_dir . '/e03-fail-state.json';
$res_e03_fail   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'E03' ),
	array_merge(
		$common_env,
		array(
			'FAKE_CURL_STATE' => h02_bash_path( $e03_fail_state ),
			'FAKE_CURL_MODE'  => 'e03_restore_fail',
		)
	),
	$root
);
check( 'E03.sh fails when checkpoint-restore returns an error', 0 !== $res_e03_fail['exit'], $res_e03_fail['stdout'] );

$e03_mm_state = $tmp_dir . '/e03-mm-state.json';
$res_e03_mm   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'E03' ),
	array_merge(
		$common_env,
		array(
			'FAKE_CURL_STATE' => h02_bash_path( $e03_mm_state ),
			'FAKE_CURL_MODE'  => 'e03_byte_mismatch',
		)
	),
	$root
);
check( 'E03.sh fails when raw _elementor_data differs by 1 byte after restore', 0 !== $res_e03_mm['exit'], $res_e03_mm['stdout'] );

// 6d. V03.sh end-to-end: restores with checkpoint_id only + expected_state_hash from dry_run (both direct draft and page-duplicate path).
$v03_state = $tmp_dir . '/v03-state.json';
$res_v03   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'V03' ),
	array_merge( $common_env, array( 'FAKE_CURL_STATE' => h02_bash_path( $v03_state ) ) ),
	$root
);
check( 'V03.sh completes end-to-end with expected_state_hash and checkpoint_id only', 0 === $res_v03['exit'], $res_v03['stdout'] . "\n" . $res_v03['stderr'] );

$v03_dup_state = $tmp_dir . '/v03-dup-state.json';
$v03_dup_log   = $tmp_dir . '/v03-dup-log.txt';
$res_v03_dup   = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'V03' ),
	array_merge(
		$common_env,
		array(
			'FAKE_CURL_STATE'    => h02_bash_path( $v03_dup_state ),
			'FAKE_CURL_LOG'      => h02_bash_path( $v03_dup_log ),
			'V03_SOURCE_PAGE_ID' => '42',
		)
	),
	$root
);
$v03_dup_log_txt = is_file( $v03_dup_log ) ? file_get_contents( $v03_dup_log ) : '';
check(
	'V03.sh with V03_SOURCE_PAGE_ID duplicates via guarded page-duplicate (data.new_post_id) and deletes draft on exit',
	0 === $res_v03_dup['exit'] && false !== strpos( $v03_dup_log_txt, 'DELETE https://staging.example.test/wp-json/wp/v2/pages/601?force=true' ),
	$res_v03_dup['stdout'] . "\n" . $res_v03_dup['stderr']
);

// 6e. SC1.sh end-to-end: checks both service and admin real byte sizes <= 2048 and fails when > 2048.
$res_sc1 = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'SC1' ),
	$common_env,
	$root
);
$sc1_svc_bytes = 0;
if ( preg_match( '/site-context-get \(service\) returned (\d+) bytes/', $res_sc1['stdout'], $m ) ) {
	$sc1_svc_bytes = (int) $m[1];
}
check(
	'SC1.sh completes end-to-end for both service and admin roles and measures real data bytes',
	0 === $res_sc1['exit']
	&& $sc1_svc_bytes > 50
	&& false !== strpos( $res_sc1['stdout'], 'site-context-get (admin)' ),
	$res_sc1['stdout'] . "\n" . $res_sc1['stderr']
);

$res_sc1_over = h02_run_bash(
	array( 'bash', h02_bash_path( $run_path ), 'SC1' ),
	array_merge( $common_env, array( 'FAKE_CURL_MODE' => 'sc1_oversize' ) ),
	$root
);
check( 'SC1.sh fails when site-context-get data exceeds 2048 bytes', 0 !== $res_sc1_over['exit'], $res_sc1_over['stdout'] );

finish();
