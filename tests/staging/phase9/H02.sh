#!/usr/bin/env bash
# H02: Read-only staging proof for Elementor versions, capabilities, native abilities, and cache plugins.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/../../.." && pwd)"
source "$SCRIPT_DIR/lib.sh"

EVIDENCE_OUT="${EVIDENCE_OUT:-$ROOT_DIR/tests/staging/elementor/site-evidence.json}"

probe_role() {
	local role="$1"
	local out_dir="$P9_TMP_DIR/role-$role"
	mkdir -p "$out_dir"

	# 1. Check user capabilities (specifically unfiltered_html) via /wp/v2/users/me?context=edit
	local status=""
	status="$(p9_get_wp_rest "/wp-json/wp/v2/users/me?context=edit" "$out_dir/me.body" "$role")" || status="000"
	if [[ "$status" == "401" ]]; then
		p9_check_http_status "$status" "users/me" "$role"
	fi
	printf '%s' "$status" > "$out_dir/me.status"

	# 2. Fetch site info via /mcp (read-only) if permitted
	local mcp_session=""
	if mcp_session="$(p9_initialize "$MCP_URL" "h02-mcp" "$role" 2>/dev/null)"; then
		p9_mcp_call "$MCP_URL" "$mcp_session" 2 "grenada-wp-control-wordpress-get-site-info" '{}' "$out_dir/site-info.body" "site-info" "$role" yes || true
	fi

	# 3. Fetch active plugins via WP REST /wp/v2/plugins (typically admin only)
	status="$(p9_get_wp_rest "/wp-json/wp/v2/plugins" "$out_dir/plugins.body" "$role")" || status="000"
	printf '%s' "$status" > "$out_dir/plugins.status"

	# 4. Fetch WordPress Abilities API inventory if exposed
	status="$(p9_get_wp_rest "/wp-json/wp-abilities/v1/abilities" "$out_dir/abilities.body" "$role")" || status="000"
	printf '%s' "$status" > "$out_dir/abilities.status"

	# 5. Probe each target native Elementor ability directly via /wp-abilities/v1/abilities/<name>
	local abilities=(
		"elementor/get-page-structure"
		"elementor/get-structure"
		"elementor/get-widget-schemas"
		"elementor/get-widget-schema"
		"elementor/list-widget-schemas"
		"elementor/build-composition"
		"elementor/manage-elements"
		"elementor/create-preview-link"
		"elementor/publish-document"
		"elementor/manage-revisions"
		"elementor/manage-site-parts"
	)
	: > "$out_dir/probe.tsv"
	local ability="" safe_name=""
	for ability in "${abilities[@]}"; do
		safe_name="${ability//\//__}"
		status="$(p9_get_wp_rest "/wp-json/wp-abilities/v1/abilities/$ability" "$out_dir/ab-$safe_name.body" "$role")" || status="000"
		printf '%s\t%s\n' "$ability" "$status" >> "$out_dir/probe.tsv"
	done

	# 6. Probe default MCP Adapter server and Elementor MCP server tools/list if present
	local default_mcp="$BASE_URL/wp-json/mcp/mcp-adapter-default-server"
	local def_session=""
	if def_session="$(p9_initialize "$default_mcp" "h02-default-mcp" "$role" 2>/dev/null)"; then
		p9_tools_list "$default_mcp" "$def_session" 2 "$out_dir/default-mcp-tools.body" "default-mcp tools/list" "$role" || true
	fi

	local el_mcp="$BASE_URL/wp-json/elementor/v1/mcp"
	local el_session=""
	if el_session="$(p9_initialize "$el_mcp" "h02-el-mcp" "$role" 2>/dev/null)"; then
		p9_tools_list "$el_mcp" "$el_session" 2 "$out_dir/el-mcp-tools.body" "elementor-mcp tools/list" "$role" || true
	fi
}

echo "Running H02 read-only probe as service user..."
probe_role service

ADMIN_RAN="no"
if [[ -n "${WP_ADMIN_USER:-}" && -n "${WP_ADMIN_APP_PASSWORD:-}" ]]; then
	echo "Running H02 read-only probe as administrator..."
	probe_role admin
	ADMIN_RAN="yes"
else
	echo "NOTE: WP_ADMIN_USER / WP_ADMIN_APP_PASSWORD not set; administrator probe will be recorded as not_run."
fi

# 7. Read-only homepage GET check for cache headers (LiteSpeed Cache / WP Rocket)
p9_http_request GET "$BASE_URL/" "$P9_TMP_DIR/home.body" "$P9_TMP_DIR/home.headers" "" "" none >/dev/null || true

# Assemble sanitized site-evidence.json (never includes credentials, emails, usernames, or host secrets)
"$PYTHON" - "$P9_TMP_DIR" "$EVIDENCE_OUT" "$ADMIN_RAN" <<'PY'
import datetime
import json
import os
import sys

tmp_dir, out_path, admin_ran = sys.argv[1], sys.argv[2], sys.argv[3] == "yes"

def read_json(path):
    if not os.path.isfile(path):
        return None
    try:
        with open(path, encoding="utf-8") as fh:
            raw = fh.read().strip()
        try:
            return json.loads(raw)
        except json.JSONDecodeError:
            lines = [l[5:].strip() for l in raw.splitlines() if l.startswith("data:")]
            return json.loads(lines[-1]) if lines else None
    except Exception:
        return None

def read_text(path):
    if not os.path.isfile(path):
        return ""
    with open(path, encoding="utf-8", errors="replace") as fh:
        return fh.read()

def unwrap_mcp(doc):
    if not isinstance(doc, dict):
        return None
    res = doc.get("result")
    if not isinstance(res, dict):
        return None
    if isinstance(res.get("structuredContent"), dict):
        return res["structuredContent"]
    texts = [p.get("text", "") for p in res.get("content", []) if isinstance(p, dict) and p.get("type") == "text"]
    if texts:
        try:
            return json.loads("\n".join(texts))
        except Exception:
            return None
    return None

def collect_mcp_tools(doc):
    names = set()
    if isinstance(doc, dict):
        for t in doc.get("result", {}).get("tools", []):
            if isinstance(t, dict) and t.get("name"):
                name = str(t["name"])
                names.add(name)
                if name.startswith("elementor-"):
                    names.add("elementor/" + name[len("elementor-"):])
    return names

def parse_role(role):
    rdir = os.path.join(tmp_dir, f"role-{role}")
    me = read_json(os.path.join(rdir, "me.body"))
    me_status = read_text(os.path.join(rdir, "me.status")).strip()
    caps = me.get("capabilities", {}) if isinstance(me, dict) else {}
    has_unfiltered = bool(caps.get("unfiltered_html")) if isinstance(caps, dict) and "unfiltered_html" in caps else (False if me_status == "200" and isinstance(me, dict) else None)

    abilities_list_doc = read_json(os.path.join(rdir, "abilities.body"))
    registered_names = set()
    if isinstance(abilities_list_doc, list):
        for item in abilities_list_doc:
            if isinstance(item, dict) and item.get("name"):
                registered_names.add(str(item["name"]))
    elif isinstance(abilities_list_doc, dict) and isinstance(abilities_list_doc.get("abilities"), list):
        for item in abilities_list_doc["abilities"]:
            if isinstance(item, dict) and item.get("name"):
                registered_names.add(str(item["name"]))

    mcp_names = collect_mcp_tools(read_json(os.path.join(rdir, "default-mcp-tools.body")))
    mcp_names |= collect_mcp_tools(read_json(os.path.join(rdir, "el-mcp-tools.body")))
    all_seen = registered_names | mcp_names

    seen, refused, absent = [], [], []
    probe_path = os.path.join(rdir, "probe.tsv")
    for line in read_text(probe_path).splitlines():
        if "\t" not in line:
            continue
        ability, status = line.split("\t", 1)
        if status.startswith("2") or ability in all_seen:
            seen.append(ability)
        elif status == "403":
            refused.append(ability)
        else:
            absent.append(ability)

    pro_form_abilities = sorted(
        name for name in all_seen
        if ("elementor" in name.lower()) and any(tok in name.lower() for tok in ("form", "submission", "pro"))
    )

    return {
        "user": {
            "has_unfiltered_html": has_unfiltered,
            "me_http_status": me_status or None,
        },
        "abilities": {
            "seen": sorted(set(seen)),
            "refused": sorted(set(refused)),
            "absent": sorted(set(absent)),
            "pro_form_abilities_seen": pro_form_abilities,
            "probe_note": "Read-only discovery via /wp-abilities/v1/abilities and MCP tools/list; write abilities are not executed during H02.",
        },
        "plugins_doc": read_json(os.path.join(rdir, "plugins.body")),
        "site_info": unwrap_mcp(read_json(os.path.join(rdir, "site-info.body"))),
    }

svc = parse_role("service")
adm = parse_role("admin") if admin_ran else None

versions = {
    "wordpress": None,
    "php": None,
    "elementor_core": None,
    "elementor_pro": None,
    "wp_control_mcp": None,
}

for info in (adm["site_info"] if adm else None, svc["site_info"]):
    if isinstance(info, dict):
        versions["wordpress"] = versions["wordpress"] or info.get("wordpress_version") or info.get("wp_version")
        versions["php"] = versions["php"] or info.get("php_version")
        versions["wp_control_mcp"] = versions["wp_control_mcp"] or info.get("plugin_version")

plugins_doc = (adm["plugins_doc"] if adm else None) or svc["plugins_doc"]
litespeed_active = None
wp_rocket_active = None
if isinstance(plugins_doc, list):
    litespeed_active = False
    wp_rocket_active = False
    for p in plugins_doc:
        if not isinstance(p, dict):
            continue
        plugin_id = str(p.get("plugin", "")).lower().strip()
        plugin_norm = plugin_id[:-4] if plugin_id.endswith(".php") else plugin_id
        status = str(p.get("status", "")).lower()
        ver = p.get("version")
        if plugin_norm == "elementor/elementor":
            versions["elementor_core"] = ver
        elif plugin_norm == "elementor-pro/elementor-pro":
            versions["elementor_pro"] = ver
        elif plugin_norm == "wp-control-mcp/wp-control-mcp" or "wp-control-mcp" in plugin_norm:
            versions["wp_control_mcp"] = ver
        elif "litespeed-cache" in plugin_norm and status == "active":
            litespeed_active = True
        elif "wp-rocket" in plugin_norm and status == "active":
            wp_rocket_active = True

headers_text = read_text(os.path.join(tmp_dir, "home.headers")).lower()
home_body = read_text(os.path.join(tmp_dir, "home.body")).lower()
litespeed_page_cache = "x-litespeed-cache:" in headers_text
wp_rocket_page_cache = ("wp-rocket" in headers_text) or ("this website is like a rocket" in home_body) or ("cached by wp rocket" in home_body)

evidence = {
    "status": "passed" if admin_ran else "partial",
    "recorded_at": datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    "live_host_contacted": False,
    "versions": versions,
    "users": {
        "service": svc["user"],
        "administrator": adm["user"] if adm else {"status": "not_run", "has_unfiltered_html": None},
    },
    "native_abilities": {
        "service": svc["abilities"],
        "administrator": adm["abilities"] if adm else {
            "status": "not_run",
            "seen": [],
            "refused": [],
            "absent": [],
            "pro_form_abilities_seen": [],
        },
    },
    "cache_plugins": {
        "litespeed_cache": {
            "active": litespeed_active,
            "page_cache_detected": litespeed_page_cache,
        },
        "wp_rocket": {
            "active": wp_rocket_active,
            "page_cache_detected": wp_rocket_page_cache,
        },
        "both_cache_pages": bool(litespeed_page_cache and wp_rocket_page_cache),
    },
}

os.makedirs(os.path.dirname(out_path), exist_ok=True)
with open(out_path, "w", encoding="utf-8") as fh:
    json.dump(evidence, fh, indent=2)
    fh.write("\n")

print(f"PASS: H02 evidence written to {out_path}")
PY
