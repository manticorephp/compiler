<?php
// round 0 takes every function of a prelude file the program loads once a by-name construct can reach any of them
// (ReflectionFunction of a name chosen at run time: openssl_cms_sign's stdlib callee, though the program never names it)
function shout(string $s): int { return strlen($s) * 2; }
$name = $argc > 5 ? 'zzz' : 'shout';
if ($argc > 5) {
    var_dump(openssl_x509_read('x'));
}
$f = new ReflectionFunction($name);
echo $f->getName(), ' ', $f->invoke('abcd'), "\n";
