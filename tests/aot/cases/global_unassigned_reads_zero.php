<?php
// A global read through `global $k` before anything assigns it reads NULL, whatever the type it later holds.
function f() { global $k; return "[" . $k . "]" . var_export($k, true); }
echo f(), "\n";
$k = 5;
echo f(), "\n";
function gs() { global $s; var_dump($s); }
function ga() { global $a; var_dump($a); }
function go() { global $o; var_dump($o, $o === null); }
function gd() { global $d; var_dump($d); }
function gb() { global $b; var_dump($b); }
function gn() { global $never; var_dump($never); }
class C {}
gs(); ga(); go(); gd(); gb(); gn();
$s = "x"; $a = [1]; $o = new C; $d = 1.5; $b = true;
gs(); ga(); go(); gd(); gb();
var_dump($later ?? "unset");
function set() { global $later; $later = 3; }
set(); echo $later, "\n";
