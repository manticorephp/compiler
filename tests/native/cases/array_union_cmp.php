<?php
function b(bool $v): string { return $v ? "T" : "F"; }
function dump(array $a): string { $s = ""; foreach ($a as $k => $v) { $s .= $k . "=" . $v . ","; } return $s; }
function unions(): void {
    $a = [1, 2]; $b = [5, 6, 7];
    echo dump($a + $b), " ", dump($b + $a), " ", dump($a + []), " ", dump([] + $b), "\n";
    $x = ["x" => 1, "y" => 2]; $y = ["y" => 20, "z" => 30];
    echo dump($x + $y), " ", dump($y + $x), "\n";
    $s = ["a" => "one"]; $t = ["a" => "uno", "b" => "dos"];
    echo dump($s + $t), " ", dump($t + $s), "\n";
    $f = [1.5, 2.5]; $g = [9.5, 8.5, 7.5];
    echo dump($f + $g), "\n";
    $c = [3 => 10, 5 => 20]; $d = [3 => 99, 4 => 98];
    echo dump($c + $d), "\n";
    $r = $a + $a; echo dump($r), count($a + [9 => 1]), "\n";
}
function cmps(): void {
    $a = [1, 2]; $b = [1, 2]; $c = [1, 3]; $d = [1, 2, 3];
    echo b($a == $b), b($a === $b), b($a == $c), b($a != $c), b($a == $d), b($a !== $b), "\n";
    echo $a <=> $b, $a <=> $c, $c <=> $a, $a <=> $d, $d <=> $a, b($a < $c), b($a <= $b), b($c > $a), b($a >= $d), "\n";
    $s1 = ["1", "2"]; $i1 = [1, 2];
    echo b($i1 == $s1), b($i1 === $s1), "\n";
    $m1 = ["a" => 1, "b" => 2]; $m2 = ["b" => 2, "a" => 1];
    echo b($m1 == $m2), b($m1 === $m2), $m1 <=> $m2, "\n";
    $u1 = ["a" => 1]; $u2 = ["b" => 1];
    echo b($u1 == $u2), $u1 <=> $u2, b($u1 < $u2), b($u1 > $u2), "\n";
    $f1 = [1.5, 2.0]; $f2 = [1.5, 2.0]; $f3 = [1.5, 2];
    echo b($f1 == $f2), b($f1 === $f2), b($f1 == $f3), "\n";
    $n1 = [[1, 2], [3]]; $n2 = [[1, 2], [3]]; $n3 = [[1, 2], [4]];
    echo b($n1 == $n2), b($n1 === $n2), b($n1 == $n3), $n1 <=> $n3, "\n";
    $e1 = []; $e2 = [];
    echo b($e1 == $e2), b($e1 === $e2), $e1 <=> $e2, b($e1 == $a), "\n";
    $st = ["x", "y"]; $su = ["x", "y"];
    echo b($st == $su), b($st === $su), b(["a"] == ["b"]), "\n";
}
function viaCells(mixed $p, mixed $q): void {
    echo b($p == $q), b($p === $q), $p <=> $q, b($p < $q), "\n";
}
unions(); cmps();
viaCells([1, 2], [1, 2]); viaCells([1, 2], [1, 3]); viaCells(["a" => 1], ["a" => "1"]); viaCells([[1]], [[1]]); viaCells([], []);
viaCells([1], 5); viaCells(5, [1]); viaCells([1], "a"); viaCells([], null); viaCells([], false); viaCells([0], true);
