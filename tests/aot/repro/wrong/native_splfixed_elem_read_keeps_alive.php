<?php
// Native: an SplFixedArray element read into a local stays alive after its slot is overwritten and the local unset
// issue: #796
// @native
class Tok { public function __construct(public string $s) {} public function __destruct() { echo "tok ", $this->s, "\n"; } }
$f = new SplFixedArray(1);
$f[0] = new Tok("e");
$v = $f[0];
$f[0] = new Tok("z");
unset($v);
echo "after unset\n";
