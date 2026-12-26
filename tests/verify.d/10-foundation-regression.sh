#!/usr/bin/env bash
set -euo pipefail
"${PHP:-php}" "$(cd "$(dirname "$0")" && pwd)/foundation-regression.php"
