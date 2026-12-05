<?php
// LLVM: a by-ref target writing through the $this a dynamic call handed it aborts the program at exit.
// issue: #850
class R {
    public string $n = 'r';
    public function run(callable $cb): mixed { return $cb($this); }
}
function byRef(&$x) { $x = 5; return 'ref'; }
function byVal($x) { return 'val ' . $x->n; }
$r = new R();
echo $r->run('byVal'), "\n";
echo $r->run('byRef'), "\n";
var_dump($r instanceof R);
