<?php
// a by-ref generator consumed by value: the loop variable is a copy, whatever the yielded name is bound by
function &one() { $item = 1; yield $item; echo "[$item]\n"; }
function &loop() { foreach ([1, 2] as $item) { yield $item; echo "[$item]"; } }
function &keyed(array $in) { foreach ($in as $k => $v) { yield $k => $v; } }
function &keys() { foreach (['p' => 1, 'q' => 2] as $k => $v) { yield $k; } }
function &params(int $n, string $s) { yield $n; yield $s; }
function from() { yield 'pre' => 0; yield from loop(); }
class M
{
    private array $l = [3, 4];
    public int $n = 5;
    public function &vals() { foreach ($this->l as $k => $v) { yield $k => $v; } yield 'n' => $this->n; }
    public static function &st() { foreach (['s', 't'] as $v) { yield $v; } }
}
foreach (one() as $v) { echo $v; $v = 50; }
foreach (loop() as $k => $v) { echo $k, $v; $v += 10; }
echo "\n";
foreach (keyed(['a' => 1.5, 'b' => 'x', 'c' => null]) as $k => $v) { echo $k; var_dump($v); }
foreach (keys() as $v) { echo $v, strlen($v), ' '; }
foreach (params(4, 'str') as $v) { var_dump($v); }
foreach (from() as $k => $v) { echo "$k=>$v "; }
echo "\n";
$m = new M;
foreach ($m->vals() as $k => $v) { echo "$k:$v "; $v = 0; }
foreach (M::st() as $v) { echo $v; }
echo $m->n, "\n";
$c = function &(array $in) { foreach ($in as $k => $v) { yield $k => $v; } };
foreach ($c(['k' => 1, 'l' => 2]) as $k => $v) { echo $k, $v; }
$g = loop();
echo $g->current(), $g->key(), ' ';
$g->next();
echo $g->current(), $g->key(), "\n";
