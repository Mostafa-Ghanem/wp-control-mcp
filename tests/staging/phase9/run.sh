#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

if [[ $# -lt 1 ]]; then
	echo "Usage: tests/staging/phase9/run.sh <ID> [args...]" >&2
	exit 2
fi

ID="$1"
shift

if [[ ! "$ID" =~ ^[A-Za-z0-9_-]+$ ]]; then
	echo "FAIL: invalid Phase 9 staging check ID: $ID" >&2
	exit 2
fi

TARGET="$SCRIPT_DIR/$ID.sh"
if [[ ! -f "$TARGET" ]]; then
	echo "FAIL: unknown Phase 9 staging check ID: $ID" >&2
	exit 2
fi

exec bash "$TARGET" "$@"
