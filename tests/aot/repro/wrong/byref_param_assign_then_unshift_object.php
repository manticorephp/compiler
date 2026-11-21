<?php
// array_unshift on a by-ref array param reassigned to an object list in the callee stores a raw pointer that reads back as a float.
// issue: #776
final class N { public function __construct(public int $v) {} }
function site(array &$sib): void { $sib = [new N(1)]; \array_unshift($sib, new N(99)); }
$sib = [];
site($sib);
var_dump($sib);
