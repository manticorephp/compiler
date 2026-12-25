#!/usr/bin/env bash
# The string header word at hash@-32 (the hash and what is known of the bytes) has one set of accessors per backend:
# src/Compile/Native/StrHdr.php and src/Compile/Mir/StrHdr.php. Fail on a raw access anywhere else. A closure env keeps
# its magic at the same offset: those accesses are counted per file below.
set -euo pipefail
cd "$(dirname "$0")/.."
bad="$(/usr/bin/grep -rnE 'STRING_HASH_(OFFSET|AT)|i8, ptr %[a-z0-9]+, i64 -32\b' src/Compile --include='*.php' \
    | /usr/bin/grep -vE '^src/Compile/(MemoryAbi|Native/StrHdr|Mir/StrHdr)\.php:' \
    | /usr/bin/grep -vE '^[^:]+:[0-9]+: *(\*|//)' || true)"
# number of closure-env accesses per file; a new one is reviewed and counted here
allow="src/Compile/Mir/Passes/EmitLlvmBuiltins.php 4
src/Compile/Mir/Passes/EmitLlvmCalls.php 1
src/Compile/Mir/Passes/EmitLlvmExpr.php 1
src/Compile/Mir/Passes/EmitLlvmObjects.php 4
src/Compile/Mir/Passes/EmitLlvmRuntime.php 3
src/Compile/Native/Runtime.php 1"
rc=0
while read -r n f; do
    [ -n "$f" ] || continue
    want="$(printf '%s\n' "$allow" | awk -v f="$f" '$1 == f { print $2 }')"
    if [ "$n" != "${want:-0}" ]; then
        echo "check_string_header: $f names the string hash word $n time(s), expected ${want:-0}; use StrHdr:" >&2
        printf '%s\n' "$bad" | /usr/bin/grep "^$f:" >&2
        rc=1
    fi
done < <(printf '%s\n' "$bad" | cut -d: -f1 | sort | uniq -c)
[ $rc = 0 ] && echo "ok: string hash word only behind StrHdr"
exit $rc
