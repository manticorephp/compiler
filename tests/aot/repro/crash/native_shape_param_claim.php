<?php
// Native backend: a docblock shape parameter is not checked at the boundary: an int where the shape claims an object is dereferenced.
// issue: #783
// @native
final class Node { public function __construct(public int $kind) {} }
/** @param array{0:Node,1:bool} $p */
function first(array $p): Node { return $p[0]; }
$lying = json_decode('[5,true]', true);
try { echo first($lying)->kind, "\n"; } catch (TypeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
