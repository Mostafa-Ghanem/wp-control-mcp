#!/usr/bin/env bash
# Run acceptance tests at the same time. Usage: tests/acceptance/run.sh [name ...]   e.g. run.sh F01 M01
# With no names it runs every test. Override the interpreter with PHP=C:/php/php.exe.
set -uo pipefail
PHP="${PHP:-php}"; DIR="$(cd "$(dirname "$0")" && pwd)"; OUT="$(mktemp -d)"; trap 'rm -rf "$OUT"' EXIT
names=("$@")
if [ ${#names[@]} -eq 0 ]; then
	seen=''
	for f in "$DIR"/*-test.php; do
		n="$(basename "$f")"; n="${n%%-*}"
		case " $seen " in *" $n "*) ;; *) names+=("$n"); seen="$seen $n" ;; esac
	done
fi
pids=(); labels=()
for n in "${names[@]}"; do
	files=("$DIR/$n"-*-test.php)
	[ -f "${files[0]}" ] || { echo "No test for $n" >&2; exit 2; }
	for f in "${files[@]}"; do
		label="$(basename "$f" .php)"
		"$PHP" "$f" >"$OUT/$label" 2>&1 & pids+=($!); labels+=("$label")
	done
done
bad=0
for i in "${!pids[@]}"; do
	if wait "${pids[$i]}"; then cat "$OUT/${labels[$i]}"; else status=$?; bad=$((bad+1)); cat "$OUT/${labels[$i]}"; fi
done
echo "$((${#pids[@]}-bad)) of ${#pids[@]} test files passed"; [ "$bad" -eq 0 ]
