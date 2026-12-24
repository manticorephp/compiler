<?php
// Native backend: a method of a Throwable called by a name built in place (`$e->{"get" . "Message"}()`) throws "Call to undefined method Exception::getMessage()".
// issue: #1080
// @native
class A { public function getName(): string { return 'a'; } }
function name(A $a): string { return $a->{"get" . "Name"}(); }
function msg(Throwable $e): string { return $e->{"get" . "Message"}(); }
echo name(new A()), "\n";
echo msg(new Exception('boom')), "\n";
