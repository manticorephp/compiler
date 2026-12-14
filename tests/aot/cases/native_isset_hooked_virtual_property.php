<?php
// native: isset() and ?? on a virtual property with a get hook answer false (php runs the hook).
// @native
class A { public string $h { get => 'h'; } public ?string $n { get => null; } }
$o = new A;
echo isset($o->h) ? 'Y' : 'N', isset($o->n) ? 'Y' : 'N', ($o->h ?? 'd'), "\n";
