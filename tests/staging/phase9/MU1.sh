#!/usr/bin/env bash
# MU1 staging check: a phone photo with GPS goes up by ticket and a small PNG by base64; EXIF, sizes and the file URL are checked.
#
#   PHOTO=/path/to/phone-photo.jpg bash tests/staging/phase9/run.sh MU1
#
# PHOTO: a JPEG with GPS data, over 256 KB and at most 10 MB. Both uploaded attachments are deleted at the end
# (the service user needs to be able to delete its own media; otherwise delete them in wp-admin).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

[[ -n "${PHOTO:-}" && -f "$PHOTO" ]] || { echo "FAIL: set PHOTO to a phone JPEG with GPS data." >&2; exit 2; }

META_SESSION="$(p9_initialize "$META_URL" "mu1-meta" service)"
ABILITY="grenada-wp-control/media-upload"
IDS=()

mu1_cleanup() {
	local status=$?
	set +e
	for id in "${IDS[@]}"; do
		p9_http_request DELETE "$BASE_URL/wp-json/wp/v2/media/$id?force=true" "$P9_TMP_DIR/del.body" "" "" "" service >/dev/null || echo "Delete attachment $id by hand." >&2
	done
	(exit "$status")
	p9_cleanup
}
trap mu1_cleanup EXIT

# arguments FILE NAME [inline]
arguments() {
	"$PYTHON" - "$@" <<'PY'
import base64, hashlib, json, sys
data = open(sys.argv[1], "rb").read()
args = {"filename": sys.argv[2], "sha256": hashlib.sha256(data).hexdigest(), "bytes": len(data), "alt_text": "MU1 اختبار \"q\" \\", "title": "MU1 staging"}
if len(sys.argv) > 3:
    args["data_base64"] = base64.b64encode(data).decode()
print(json.dumps(args))
PY
}
with() { "$PYTHON" -c 'import json,sys; a=json.loads(sys.argv[1]); a.update(json.loads(sys.argv[2])); print(json.dumps(a))' "$1" "$2"; }

# guarded REQUEST_ID ARGS OUT_FILE: dry run, then confirm
guarded() {
	p9_tools_execute "$META_SESSION" "$1" "$ABILITY" "$(with "$2" '{"dry_run":true}')" "$P9_TMP_DIR/dry.body" service
	p9_assert_exec_ok "$P9_TMP_DIR/dry.body" "media-upload dry_run"
	local hash
	hash="$(p9_json_read "$P9_TMP_DIR/dry.body" exec-first data.state_hash)"
	p9_tools_execute "$META_SESSION" "$(($1 + 1))" "$ABILITY" "$(with "$2" "{\"confirm\":true,\"expected_state_hash\":\"$hash\"}")" "$3" service
	p9_assert_exec_ok "$3" "media-upload confirm"
}

# stored ID: download the stored files of an attachment, check that they have no metadata, print the sizes
stored() {
	local body="$P9_TMP_DIR/media-$1.body" url n=0
	p9_get_wp_rest "/wp-json/wp/v2/media/$1?context=edit" "$body" service >/dev/null
	"$PYTHON" - "$body" > "$P9_TMP_DIR/urls" <<'PY'
import json, sys
m = json.load(open(sys.argv[1], encoding="utf-8"))
d = m["media_details"]
urls = [m["source_url"]] + [s["source_url"] for s in d.get("sizes", {}).values()]
if d.get("original_image"):
    urls.append(m["source_url"].rsplit("/", 1)[0] + "/" + d["original_image"])
print("\n".join(sorted(set(urls))))
print("SIZE %sx%s, sizes: %s, alt: %s" % (d["width"], d["height"], ",".join(sorted(d.get("sizes", {}))), m["alt_text"]), file=sys.stderr)
PY
	while IFS= read -r url; do
		url="${url%$'\r'}"
		n=$((n + 1))
		[[ "$("$CURL_BIN" --silent --output "$P9_TMP_DIR/file-$n" --write-out '%{http_code} %{content_type}' "$url")" == "200 image/"* ]] || p9_fail "The front end does not serve $url."
		"$PYTHON" - "$P9_TMP_DIR/file-$n" <<'PY' || p9_fail "Metadata is left in $url."
import sys
data = open(sys.argv[1], "rb").read()
sys.exit(1 if b"Exif\0\0" in data or b"http://ns.adobe.com/xap/" in data or b"eXIf" in data else 0)
PY
	done < "$P9_TMP_DIR/urls"
	echo "PASS: attachment $1: $n files served, none with EXIF or XMP"
}

grep -q "Exif" "$PHOTO" || p9_fail "PHOTO has no EXIF data, so the check would prove nothing."

ARGS="$(arguments "$PHOTO" "mu1-photo.jpg")"
guarded 10 "$ARGS" "$P9_TMP_DIR/ticket.body"
URL="$(p9_json_read "$P9_TMP_DIR/ticket.body" exec-first data.ticket.upload_url)"
printf 'X-WPCMCP-Upload: %s\n' "$(p9_json_read "$P9_TMP_DIR/ticket.body" exec-first data.ticket.token)" > "$P9_TMP_DIR/header"
post() { "$CURL_BIN" --silent --output "$1" --write-out '%{http_code}' --request POST --header "@$P9_TMP_DIR/header" --header 'Content-Type: application/octet-stream' --data-binary "@$PHOTO" "$URL"; }

CODE="$(post "$P9_TMP_DIR/upload.body")"
[[ "$CODE" == 200 ]] || p9_fail "Ticket upload returned HTTP $CODE: $(cat "$P9_TMP_DIR/upload.body")"
PHOTO_ID="$(p9_json_read "$P9_TMP_DIR/upload.body" raw-get attachment.id)"
IDS+=("$PHOTO_ID")
echo "PASS: ticket upload made attachment $PHOTO_ID"
[[ "$(post "$P9_TMP_DIR/again.body")" == 401 ]] || p9_fail "The ticket worked twice."
echo "PASS: the ticket works once"
stored "$PHOTO_ID"

"$PYTHON" - "$P9_TMP_DIR/small.png" <<'PY'
import os, struct, sys, zlib
def chunk(t, d): return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d))
rows = b"".join(b"\0" + os.urandom(3 * 64) for _ in range(64))
open(sys.argv[1], "wb").write(b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 64, 64, 8, 2, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b""))
PY
guarded 20 "$(arguments "$P9_TMP_DIR/small.png" "mu1-small.png" inline)" "$P9_TMP_DIR/png.body"
PNG_ID="$(p9_json_read "$P9_TMP_DIR/png.body" exec-first data.attachment.id)"
IDS+=("$PNG_ID")
echo "PASS: base64 upload made attachment $PNG_ID"
stored "$PNG_ID"
echo "PASS: MU1 staging check passed. Also look at both images in the media library: the photo must be upright."
