#!/usr/bin/env bash
# Run acceptance tests at the same time. Usage: tests/acceptance/run.sh [name ...]   e.g. run.sh F01 M01
# With no names it runs every test. Override the interpreter with PHP=C:/php/php.exe.
set -uo pipefail
PHP="${PHP:-php}"; DIR="$(cd "$(dirname "$0")" && pwd)"; OUT="$(mktemp -d)"; trap 'rm -rf "$OUT"' EXIT
names=("$@"); if [ ${#names[@]} -eq 0 ]; then for f in "$DIR"/*-test.php; do n="$(basename "$f")"; names+=("${n%%-*}"); done; fi
pids=(); for n in "${names[@]}"; do f="$(ls "$DIR/$n"-*-test.php 2>/dev/null | head -1)"; [ -n "$f" ] || { echo "No test for $n" >&2; exit 2; }; "$PHP" "$f" >"$OUT/$n" 2>&1 & pids+=($!); done
bad=0; i=0; for n in "${names[@]}"; do wait "${pids[$i]}" || bad=$((bad+1)); cat "$OUT/$n"; i=$((i+1)); done
echo "$((${#names[@]}-bad)) of ${#names[@]} test files passed"; [ "$bad" -eq 0 ]
