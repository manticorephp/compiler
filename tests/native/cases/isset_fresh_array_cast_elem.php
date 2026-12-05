<?php
// isset(((array) $obj)['k']): the probed array is a fresh temp
class C { public $groups = ['a']; protected $hid = 1; public $nul = null; }
function has(object $o, string $k): string { return isset(((array) $o)[$k]) ? 'y' : 'n'; }
$o = new C();
echo has($o, 'groups'), has($o, 'nul'), has($o, 'zz'), has($o, "\0*\0hid"), "\n";
