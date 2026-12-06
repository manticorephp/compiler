<?php
// $this handed to a dynamic call whose target takes the parameter by reference binds a temporary.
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
