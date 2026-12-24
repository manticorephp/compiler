<?php
// ReflectionProperty on a dynamic property throws "does not exist"
// issue: #1083
$d = new stdClass;
$d->q = 1;
$r = new ReflectionProperty($d, 'q');
var_dump($r->isDynamic(), $r->isReadable(null, $d), $r->isWritable(null, $d));
