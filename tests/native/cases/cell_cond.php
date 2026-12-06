<?php
function show(mixed $v): string {
    if ($v === null) return "null";
    if (is_bool($v)) return $v ? "true" : "false";
    if (is_string($v)) return "'" . $v . "'";
    if (is_int($v)) return "int(" . $v . ")";
    if (is_array($v)) return "array";
    return "float(" . $v . ")";
}
function elvis(mixed $x, mixed $y): mixed { return $x ?: $y; }
function coal(mixed $x, mixed $y): mixed { return $x ?? $y; }
function vals(int $i): mixed {
    if ($i === 0) return 0; if ($i === 1) return "0"; if ($i === 2) return ""; if ($i === 3) return null;
    if ($i === 4) return 0.0; if ($i === 5) return false; if ($i === 6) return "a"; if ($i === 7) return 5;
    if ($i === 8) return 2.5; if ($i === 9) return true; if ($i === 10) return [];
    if ($i === 11) return [0]; return PHP_INT_MAX + 1;
}
for ($i = 0; $i < 13; $i++) {
    echo $i, ": ", show(elvis(vals($i), "dflt")), " ", show(coal(vals($i), "dflt")), " ", show(vals($i) ?: 11), " ", show(vals($i) ?? 12), "\n";
}
function ne(?int $x): int { return $x ?? 5; }
function ee(?int $x): mixed { return $x ?: 9; }
echo ne(null), ne(3), ne(0), " ", show(ee(null)), show(ee(0)), show(ee(4)), "\n";
function s(string $a): mixed { return $a ?: 42; }
echo show(s("")), show(s("0")), show(s("x")), "\n";
function arrs(): void {
    $m = ["a" => 1, "b" => null];
    echo show($m["a"] ?? "no"), show($m["b"] ?? "no"), show($m["c"] ?? "no"), "\n";
    $c = ["a" => "x", "b" => null, "c" => 1.5, "d" => [1]];
    echo show($c["a"] ?? "no"), show($c["b"] ?? "no"), show($c["z"] ?? "no"), show($c["c"] ?? "no"), show($c["d"] ?? "no"), "\n";
    echo isset($c["a"]) ? "T" : "F", isset($c["b"]) ? "T" : "F", isset($c["z"]) ? "T" : "F", isset($m["a"], $m["b"]) ? "T" : "F", "\n";
    $i = [10, 20, 30];
    echo show($i[1] ?? "no"), show($i[7] ?? "no"), "\n";
}
arrs();
function isn(mixed $x): string { return isset($x) ? "set" : "unset"; }
echo isn(null), isn(0), isn("a"), "\n";
