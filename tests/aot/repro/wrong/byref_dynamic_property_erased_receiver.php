<?php
// Passing a dynamic property of a mixed receiver by reference raises "Cannot pass property by reference"
// issue: #1183
#[AllowDynamicProperties]
class Q { public $a = 1; }
function d(mixed &$x): void { $x = 2; }
function e(mixed $q): void { d($q->dyn); echo $q->dyn, "\n"; }
$q = new Q; $q->dyn = 1; e($q);
