<?php
// Native refuses a by-value temporary in an erased dispatch when an unrelated same-named method takes array & there.
// issue: #1004
// @native
class A { public function parse(string $p, string $f, string $t): string { return "A $p $f $t"; } }
class N { public function parse(string $s, int $type = 3, &$offset = null): string { $offset = 1; return "N"; } }
class Y { public static function parse(string $v, int $flags = 0, array &$refs = []): string { $refs[] = 1; return "Y"; } }
function get(int $i) { return $i ? new A() : new N(); }
class P { public array $t = ["tok"]; public function tok(): mixed { return $this->t[0]; } }
$p = new P();
$a = [new A(), new N(), new Y(), 5]; $op = $a[mt_rand(0, 0)];
echo $op->parse("x", "y", $p->tok()), "\n";
