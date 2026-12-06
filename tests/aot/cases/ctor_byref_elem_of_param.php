<?php
// An element of a by-value array param handed to a constructor's by-ref param copies the param on entry; the caller's array is untouched.
class Sec {
    public array $own;
    public function __construct(public string $name, array &$sections) { array_unshift($sections, $this); $this->own = &$sections; }
}
function t(array $a): Sec { return new Sec($a[0], $a[1]); }
$list = [];
$s = t(['a', $list]);
echo $s->name, ' ', count($s->own), ' ', count($list), "\n";
$secs = [];
$x = new Sec('x', $secs);
$y = new Sec('y', $secs);
echo count($secs), ' ', $secs[0]->name, ' ', count($x->own), "\n";
