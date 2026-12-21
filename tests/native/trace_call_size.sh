#!/usr/bin/env bash
# Call-site size guard for a program that builds traces (the shadow stack is on): a call site writes the line into
# its frame's entry and nothing else (the file is stored once at frame entry; a frame whose named calls sit on raise
# paths only stores it beside each bracketed call): the callee names its own frame at entry (LowerExceptions::traceEntry; an
# inlined copy into the call site's entry, Inline::inlineAt), the depth word is stored once at entry and restored before
# each `ret` (traceExit), and a string literal's address is adrp + add with the header offset in the relocation's addend
# (no third `add #32`). 100 calls in g(); the output and the traces (functions, methods, static methods, an erased
# receiver, a generator) stay php's. f(), whose only named call is its throw's constructor, brackets that call instead
# (traceExit): its hot path stores its own name and nothing else before its first branch (an entry store of the depth
# word chained every inlined copy in a loop through the word).
#   [MC=compiler] bash tests/native/trace_call_size.sh
# Measured (instructions of g / adrp of the depth word in g / `add #0x20` after adrp+add in g): before 3535 / 101 / 500,
# 2739 / 3 / 0 (depth word at entry), 2445 / 3 / 0 (the callee names its own frame), 2046 / 3 / 0 (file once per frame).
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${TRACE_CALL_LIMIT:-2150}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'function f(int $x): int { if ($x < 0) { throw new RuntimeException("neg"); } return $x + 1; }'
  echo 'function g(int $n): int { $s = 0;'
  for i in $(seq 1 100); do echo "\$s += f(\$n + $i);"; done
  echo 'return $s; }'
  echo 'echo g(3), "\n";'
  echo 'try { g(-500); } catch (Exception $e) { foreach ($e->getTrace() as $t) { echo $t["function"], ":", $t["line"], "\n"; } }'
  echo 'function h(int $d): int { if ($d === 0) { $t = ""; foreach ((new Exception("e"))->getTrace() as $f) { $t .= $f["function"] . ":" . $f["line"] . " "; } echo $t, "\n"; return 0; } return h($d - 1) + f($d); }'
  echo 'echo h(3), "\n"; echo h(2), "\n";'
  # a callee names its own frame: methods, static methods, closures through a builtin, a call through an erased receiver, a generator
  echo 'function tr(Throwable $e): void { foreach ($e->getTrace() as $t) { echo ($t["class"] ?? ""), ($t["type"] ?? ""), $t["function"], ":", ($t["line"] ?? "-"), " "; } echo "\n"; }'
  echo 'class P { public function m(int $x): int { if ($x > 2) { throw new LogicException("m"); } return $x; } public static function s(int $x): int { return (new P())->m($x); } }'
  echo 'class Q { public function m(int $x): int { return P::s($x + 1); } }'
  echo 'function gen(int $x): Generator { yield P::s($x); }'
  echo 'try { P::s(5); } catch (Exception $e) { tr($e); }'
  echo '$objs = [new P(), new Q()]; foreach ($objs as $o) { try { $o->m(3); } catch (Exception $e) { tr($e); } }'
  echo 'try { foreach (gen(4) as $v) { echo $v; } } catch (Exception $e) { tr($e); }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL trace_call_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL trace_call_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/g.s"
n=$(/usr/bin/grep -c . "$tmp/g.s" | tr -d ' ')
bt=$(/usr/bin/grep -c "adrp.*nrt_bt" "$tmp/g.s" | tr -d " ")
hdr=$(awk '{ split($0, f, /[ \t,]+/); if (f[2] == "add" && $0 ~ /#0x20$/ && p1 == "add" && p2 == "adrp") c++; p2 = p1; p1 = f[2] } END { print c + 0 }' "$tmp/g.s")
[ "$hdr" -eq 0 ] || { echo "FAIL trace_call_size: $hdr string literal addresses take a third \`add #0x20\` (the addend is not folded)"; exit 1; }
[ "$bt" -le 6 ] || { echo "FAIL trace_call_size: $bt depth-word addresses in g for 100 calls (limit 6: stored at entry and before each ret, not per call)"; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_f>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/f.s"
fst=$(awk '{ split($0, f, /[ \t,]+/); if (f[2] ~ /^(b\.|cbz|cbnz|tbz|tbnz|b$)/) exit; if (f[2] == "str" && $0 !~ /\[sp/) c++ } END { print c + 0 }' "$tmp/f.s")
[ "$fst" -le 1 ] || { echo "FAIL trace_call_size: f stores $fst word(s) before its first branch (its own name only: its only named call is on the raise path, no depth-word store)"; exit 1; }
[ "$n" -le "$limit" ] || { echo "FAIL trace_call_size: g is $n instructions for 100 calls (limit $limit)"; exit 1; }
echo "trace_call_size: g $n instructions, $bt depth-word stores for 100 traced calls (limit $limit)"
