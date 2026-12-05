<?php
// print_r of an object with __debugInfo prints what it returns.
class D { private int $secret = 1; public function __debugInfo(): array { return ['shown' => 2, 3 => 'x']; } }
class P { public int $a = 1; }
print_r(new D());
echo "\n";
print_r([new P(), new D()]);
$q = new SplPriorityQueue();
$q->insert('high', 2);
print_r($q);
