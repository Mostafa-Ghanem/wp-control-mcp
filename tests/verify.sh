#!/usr/bin/env bash
set -uo pipefail
PHP="${PHP:-php}"
PYTHON="${PYTHON:-python3}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/wp-control-mcp"
OUT="$(mktemp -d)"
trap 'rm -rf "$OUT"' EXIT

export PHP PYTHON ROOT PLUGIN
pids=()
labels=()
pending=0

run_job() {
	local label="$1"
	shift
	"$@" >"$OUT/$label.out" 2>&1 &
	pids+=("$!")
	labels+=("$label")
}

for verifier in "$ROOT"/tests/verify.d/*.sh; do
	[ -f "$verifier" ] || continue
	label="verify-$(basename "$verifier" .sh)"
	run_job "$label" bash "$verifier"
done

for test_file in "$ROOT"/tests/acceptance/*-test.php; do
	[ -f "$test_file" ] || continue
	label="acceptance-$(basename "$test_file" .php)"
	waiting=0
	# A test waits until every module it loads exists.
	for slug in $(grep -oE "load_module\( *'[a-z0-9-]+'" "$test_file" | sed -E "s/.*'([^']+)'/\1/"); do
		[ -d "$PLUGIN/modules/$slug" ] || waiting=1
	done
	# E01 has no module. It waits until the ability call that E01 removes is gone.
	case "$(basename "$test_file")" in
		E01-*) if grep -q 'elementor/get-page-structure' "$PLUGIN/includes/class-wpcmcp-elementor-support.php"; then waiting=1; fi ;;
	esac
	if [ "$waiting" -eq 1 ]; then
		printf 'PENDING %s\n' "${test_file#"$ROOT"/}"
		pending=$((pending + 1))
	else
		run_job "$label" "$PHP" "$test_file"
	fi
done

run_job phase7-test-seo-abilities "$PHP" "$ROOT/tests/test-seo-abilities.php"
for test_name in media-trash redirects user-enum; do
	run_job "phase7-$test_name" "$PHP" "$ROOT/tests/$test_name-test.php"
done
run_job phase7-media-trash-python "$PYTHON" "$ROOT/tests/phase7-media-trash-test.py"

bad=0
for index in "${!pids[@]}"; do
	if wait "${pids[$index]}"; then
		printf '%s\n' "--- ${labels[$index]}"
		cat "$OUT/${labels[$index]}.out"
	else
		status=$?
		bad=$((bad + 1))
		printf '%s\n' "--- ${labels[$index]} (exit $status)"
		cat "$OUT/${labels[$index]}.out"
	fi
done

passed=$((${#pids[@]} - bad))
printf '%s of %s verification jobs passed; %s pending acceptance tests\n' "$passed" "${#pids[@]}" "$pending"
[ "$bad" -eq 0 ]
