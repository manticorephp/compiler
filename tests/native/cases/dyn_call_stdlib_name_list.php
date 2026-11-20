<?php
// A list of callables naming stdlib functions (`['strrev', 'ucfirst']`) is callable through a variable
function apply($cb, $v) { return $cb($v); }
function viaVar(array $cbs, mixed $v): void { foreach ($cbs as $cb) { echo apply($cb, $v), "\n"; } }
viaVar(['strrev', 'ucfirst', 'strtoupper'], 'abc');
$map = ['rev' => 'strrev'];
echo $map['rev']('xyz'), "\n";
