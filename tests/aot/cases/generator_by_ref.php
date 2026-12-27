<?php
// a by-ref generator is a Generator, not a reference; foreach-by-ref inside it needs a frame slot
class L
{
    private array $list = [1, 2];
    public function &it(): Generator { foreach ($this->list as $item) { yield $item; } }
    public function &refs(): Generator { foreach ($this->list as &$item) { yield $item; } }
}
function &plain() { $a = 3; yield $a; }
foreach ((new L)->it() as $v) echo $v, " ";
foreach ((new L)->refs() as $v) echo $v, " ";
foreach (plain() as $v) echo $v, " ";
$c = function &() { $a = 4; yield $a; };
foreach ($c() as $v) echo $v, "\n";
