#!/usr/bin/env bash
# PV1 staging check: check one draft and one published Elementor page via elementor-preview-check,
# confirm draft refuses check_live, and print edit_url/preview_url for browser comparison.
# Needs: SITE_URL, STAGING_HOSTS, WP_USER, WP_APP_PASSWORD, PV1_PUBLISHED_ID (and optional PV1_DRAFT_ID).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

: "${PV1_PUBLISHED_ID:?Set PV1_PUBLISHED_ID to a published Elementor page ID}"
case "$PV1_PUBLISHED_ID" in *[!0-9]*) p9_fail "PV1_PUBLISHED_ID must be a number." ;; esac

meta_session="$(p9_initialize "$META_URL" "pv1-meta" service)"

draft_id="${PV1_DRAFT_ID:-}"
if [[ -z "$draft_id" ]]; then
	draft_id="$(p9_duplicate_source_draft "$meta_session" "$PV1_PUBLISHED_ID" 10 service)"
	echo "PASS: created temporary Elementor draft $draft_id from published page $PV1_PUBLISHED_ID"
else
	case "$draft_id" in *[!0-9]*) p9_fail "PV1_DRAFT_ID must be a number." ;; esac
fi

# 1. Check draft without check_live.
draft_body="$P9_TMP_DIR/pv1-draft.body"
p9_tools_execute "$meta_session" 20 "grenada-wp-control/elementor-preview-check" "$(printf '{"post_id":%s}' "$draft_id")" "$draft_body" service
p9_assert_exec_ok "$draft_body" "elementor-preview-check draft"

# 2. Check draft with check_live=true must be refused.
draft_live_body="$P9_TMP_DIR/pv1-draft-live.body"
p9_tools_execute "$meta_session" 21 "grenada-wp-control/elementor-preview-check" "$(printf '{"post_id":%s,"check_live":true}' "$draft_id")" "$draft_live_body" service yes

# 3. Check published page with check_live=true.
pub_body="$P9_TMP_DIR/pv1-published.body"
p9_tools_execute "$meta_session" 22 "grenada-wp-control/elementor-preview-check" "$(printf '{"post_id":%s,"check_live":true}' "$PV1_PUBLISHED_ID")" "$pub_body" service
p9_assert_exec_ok "$pub_body" "elementor-preview-check published"

"$PYTHON" - "$draft_body" "$draft_live_body" "$pub_body" <<'PY'
import json
import sys

def load_first(path):
    with open(path, encoding="utf-8") as fh:
        doc = json.load(fh)
    res = doc.get("result", {})
    data = res.get("structuredContent") or json.loads("\n".join(p.get("text", "") for p in res.get("content", []) if p.get("type") == "text"))
    return data["results"][0]

draft_res = load_first(sys.argv[1])
draft_live_res = load_first(sys.argv[2])
pub_res = load_first(sys.argv[3])

draft_data = draft_res.get("data", {})
pub_data = pub_res.get("data", {})

for label, payload in (("draft", draft_data), ("published", pub_data)):
    encoded = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
    if len(encoded) >= 8192:
        print(f"FAIL: {label} response exceeded 8 KB ({len(encoded)} bytes)", file=sys.stderr)
        sys.exit(1)
    text = encoded.decode("utf-8")
    if "<div" in text or "<html" in text:
        print(f"FAIL: {label} response appears to contain HTML", file=sys.stderr)
        sys.exit(1)
    if payload.get("rendered") is not True:
        print(f"FAIL: {label} rendered={payload.get('rendered')} error_code={payload.get('error_code')}", file=sys.stderr)
        sys.exit(1)
    print(f"PASS: {label} rendered=true, html_bytes={payload.get('html_bytes')}, elements_in_tree={payload.get('elements_in_tree')}, elements_in_html={payload.get('elements_in_html')}, missing={len(payload.get('missing', []))}, response_bytes={len(encoded)}")
    print(f"  edit_url: {payload.get('edit_url')}")
    print(f"  preview_url: {payload.get('preview_url')}")

if draft_live_res.get("status") != "error":
    print("FAIL: draft with check_live=true was not refused", file=sys.stderr)
    sys.exit(1)
print("PASS: draft with check_live=true was refused")

live = pub_data.get("live")
if not isinstance(live, dict) or not isinstance(live.get("status"), int):
    print("FAIL: published check_live did not return live status object", file=sys.stderr)
    sys.exit(1)
print(f"PASS: published live check status={live.get('status')} ok={live.get('ok')} redirected={live.get('redirected')} cache_headers={live.get('cache_headers')}")
PY

echo "PASS: PV1 staging check completed (compare edit_url/preview_url in browser)"
