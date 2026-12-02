<?php
// array_unshift on a by-ref array param reassigned to an object list in the
// callee must store a self-describing cell, not a raw pointer the caller
// reads back as a denormal float.
final class N { public function __construct(public int $v) {} }
function site(array &$sib): void { $sib = [new N(1)]; \array_unshift($sib, new N(99)); }
$sib = [];
site($sib);
var_dump($sib);
