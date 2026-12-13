#!/usr/bin/env bash
# unserialize's property store is a table (docs/design/native/unser-store-table.md): the `__mc_unser*` code of a program
# with many classes sharing typed property names stays flat; without the table it was an arm per (name, class).
#   [MC=compiler] bash tests/native/unser_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${UNSER_SIZE_LIMIT:-160000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/gen.php" <<'PHP'
<?php
$types = ['int', 'string', 'float', 'bool', 'array', '?string', 'mixed', '?Ref', 'Lv', '?array'];
$vals = ['1', '"s"', '1.5', 'true', '[1, 2]', 'null', '["m" => 1]', 'new Ref()', 'Lv::B', '[3]'];
$o = "<?php\nenum Lv: int { case A = 1; case B = 2; }\nclass Ref { public int \$n = 0; }\n";
for ($c = 0; $c < 30; $c++) {
    $o .= "final class C$c {\n";
    for ($p = 0; $p < 10; $p++) {
        $o .= '    public ' . $types[($p + $c) % 10] . " \$p$p;\n";
    }
    $o .= "    public int \$own$c = $c;\n    public function fill(): static {\n";
    for ($p = 0; $p < 10; $p++) {
        $o .= "        \$this->p$p = " . $vals[($p + $c) % 10] . ";\n";
    }
    $o .= "        return \$this;\n    }\n}\n";
}
$o .= <<<'SRC'
$all = [];
for ($i = 0; $i < 30; $i++) { $n = "C$i"; $all[] = (new $n())->fill(); }
$back = unserialize(serialize($all));
echo serialize($back) === serialize($all) ? "same" : "differs", "\n";
try { unserialize('O:2:"C0":1:{s:2:"p0";a:0:{}}'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }

SRC;
echo $o;
PHP
php -d xdebug.mode=off "$tmp/gen.php" > "$tmp/u.php"
php -d xdebug.mode=off "$tmp/u.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/u.php" -o "$tmp/u" > "$tmp/log" 2>&1 || { echo "FAIL unser_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/u" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL unser_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
b=$(nm -n "$tmp/u" | php -r '
$rows = [];
foreach (explode("\n", stream_get_contents(STDIN)) as $l) {
    $p = preg_split("/\s+/", trim($l));
    if (count($p) === 3 && ($p[1] === "t" || $p[1] === "T")) { $rows[] = [hexdec($p[0]), preg_replace("/^_?php_/", "", $p[2])]; }
}
$t = 0;
for ($i = 0; $i + 1 < count($rows); $i++) { if (str_starts_with($rows[$i][1], "__mc_unser")) { $t += $rows[$i + 1][0] - $rows[$i][0]; } }
echo $t;')
[ -n "$b" ] && [ "$b" -gt 0 ] || { echo "FAIL unser_size: no __mc_unser code found"; exit 1; }
[ "$b" -le "$limit" ] || { echo "FAIL unser_size: __mc_unser* is $b bytes (limit $limit): the stores are inline arms, not the table"; exit 1; }
echo "unser_size: __mc_unser* $b bytes (limit $limit)"
