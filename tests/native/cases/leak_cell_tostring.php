<?php
// __toString results (echo, concat, string params, string compare) of object cells are released.
class P { public function __construct(public string $n) {} public function __toString(): string { return "P(" . $this->n . ")"; } }
function takes(string $s): int { return strlen($s); }
function mk(int $i): mixed { return $i % 2 === 0 ? new P("n" . $i) : "s" . $i; }
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $v = mk($i);
        $s = "<" . $v . ">";
        $t = $t + strlen($s) + takes($v) + strlen("" . $v);
        if ($v == "P(n" . $i . ")") { $t = $t + 1; }
        if (new P("x") == "P(x)") { $t = $t + 1; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(100000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
