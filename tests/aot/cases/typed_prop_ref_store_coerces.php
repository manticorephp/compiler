<?php
// A store through a reference to a typed scalar property takes the property's coercion and TypeError.
class P { public int $v = 1; public string $s = "a"; public float $f = 1.5; }
$o = new P;
$r = &$o->v;
$r = 5; var_dump($o->v);
$r = "7"; var_dump($o->v);
$r = 2.0; var_dump($o->v);
try { $r = "x"; echo "no error\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($o->v);
$q = &$o->s; $q = 12; var_dump($o->s);
$g = &$o->f; $g = 3; var_dump($o->f);
try { $g = "y"; echo "no error\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
