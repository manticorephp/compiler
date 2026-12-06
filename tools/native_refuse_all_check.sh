#!/usr/bin/env bash
# NBE_REFUSE_ALL under the parallel lowering: a manifest build of three source files (three lowering chunks) whose
# functions NBE_REFUSE_FN refuses must report every refusal in one run (NBE_REFUSE_ALL=all lists each) and fail once.
#   [MC=compiler] bash tools/native_refuse_all_check.sh
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
mc=${MC:-$root/bin/manticore}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/src" "$tmp/bin"
for f in a b c; do
  printf '<?php\nfunction refuse_me_%s(int $n): int { return $n + 1; }\nfunction keep_%s(int $n): int { return $n * 2; }\n' "$f" "$f" > "$tmp/src/$f.php"
done
printf '<?php\nrequire __DIR__ . "/src/a.php"; require __DIR__ . "/src/b.php"; require __DIR__ . "/src/c.php";\necho refuse_me_a(1) + refuse_me_b(2) + refuse_me_c(3) + keep_a(1) + keep_b(2) + keep_c(3), "\\n";\n' > "$tmp/main.php"
printf '{"applications":[{"name":"t","src":"src","entry":"main.php","output":"bin/t"}]}\n' > "$tmp/manticore.json"
out=$(cd "$tmp" && MANTICORE_PHASE_TRACE=1 NBE_REFUSE_ALL=all NBE_REFUSE_FN=refuse_me_ NBE_PAR_MIN=0 NBE_CACHE=0 "$mc" build --backend=native -j 4 manticore.json 2>&1)
rc=$?
fail=0
[ $rc -ne 0 ] || { echo "FAIL: the build succeeded"; fail=1; }
echo "$out" | grep -q "native lowering: jobs=4 (forked)" || { echo "FAIL: the lowering did not fork"; fail=1; }
echo "$out" | grep -qE "[0-9]+ functions refused \(NBE_REFUSE_ALL\)" || { echo "FAIL: no refusal report"; fail=1; }
for f in a b c; do
  echo "$out" | grep -q "native: refuse_me_$f: unsupported" || { echo "FAIL: refuse_me_$f not reported"; fail=1; }
done
out1=$(cd "$tmp" && NBE_REFUSE_ALL=all NBE_REFUSE_FN=refuse_me_ NBE_PAR_MIN=0 NBE_CACHE=0 "$mc" build --backend=native -j 1 manticore.json 2>&1)
outn=$(cd "$tmp" && NBE_REFUSE_ALL=all NBE_REFUSE_FN=refuse_me_ NBE_PAR_MIN=0 NBE_CACHE=0 "$mc" build --backend=native -j 4 manticore.json 2>&1)
[ "$out1" = "$outn" ] || { echo "FAIL: -j 1 and -j 4 reports differ"; diff <(echo "$out1") <(echo "$outn") | head; fail=1; }
if [ $fail -ne 0 ]; then echo "$out" | tail -20; exit 1; fi
echo "native_refuse_all_check: ok"
