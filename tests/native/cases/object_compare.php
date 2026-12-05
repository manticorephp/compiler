<?php
function b(bool $v): string { return $v ? "T" : "F"; }
class Pt { public function __construct(public int $x, public int $y) {} }
class Named { public function __construct(public string $name, public float $w, public array $tags) {} }
class Wrap { public function __construct(public Pt $p, public mixed $m) {} }
class Other { public function __construct(public int $x, public int $y) {} }
class Str { public function __construct(public string $s) {} public function __toString(): string { return $this->s; } }
function typed(): void {
    $a = new Pt(1, 2); $b = new Pt(1, 2); $c = new Pt(1, 3); $d = new Pt(2, 0);
    echo b($a == $b), b($a === $b), b($a == $c), b($a != $c), b($a == $a), b($a === $a), "\n";
    echo b($a < $c), b($c < $a), b($a <= $b), b($a >= $b), b($a < $d), b($d > $a), "\n";
    $o = new Other(1, 2);
    echo b($a == $o), b($a < $o), b($a > $o), "\n";
    $n1 = new Named("n", 1.5, ["a", "b"]); $n2 = new Named("n", 1.5, ["a", "b"]); $n3 = new Named("n", 1.5, ["a", "c"]);
    echo b($n1 == $n2), b($n1 == $n3), b($n1 < $n3), "\n";
    $w1 = new Wrap(new Pt(1, 1), 5); $w2 = new Wrap(new Pt(1, 1), 5); $w3 = new Wrap(new Pt(1, 2), "5");
    echo b($w1 == $w2), b($w1 == $w3), b($w1 < $w3), "\n";
    $w4 = new Wrap(new Pt(1, 1), "5");
    echo b($w1 == $w4), "\n";
}
function viaCells(mixed $p, mixed $q): void {
    echo b($p == $q), b($p === $q), $p <=> $q, b($p < $q), b($p >= $q), "\n";
}
function strs(): void {
    $s = new Str("abc");
    echo b($s == "abc"), b("abc" == $s), b($s == "abd"), b($s < "abd"), b("abd" > $s), ($s <=> "abb"), ("abb" <=> $s), "\n";
    $n = new Pt(1, 2);
    echo b($n == "x"), b("x" == $n), "\n";
    $num = new Str("12");
    echo b($num == "12.0"), b($num == "1e1"), "\n";
}
function viaMixedStr(mixed $o, mixed $s): void { echo b($o == $s), b($s == $o), $o <=> $s, $s <=> $o, "\n"; }
typed();
viaCells(new Pt(1, 2), new Pt(1, 2)); viaCells(new Pt(1, 2), new Pt(2, 1)); viaCells(new Pt(1, 2), new Other(1, 2));
$same = new Pt(5, 5); viaCells($same, $same);
viaCells(new Pt(1, 2), null); viaCells(new Pt(1, 2), "str");
strs();
viaMixedStr(new Str("a"), "a"); viaMixedStr(new Str("a"), "b"); viaMixedStr(new Pt(1, 1), "a");
