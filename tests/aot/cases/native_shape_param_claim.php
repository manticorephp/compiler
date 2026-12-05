<?php
// A docblock shape claim is checked where its field is read: an int where it claims an object is a TypeError, never dereferenced (superset: php checks only the return type).
final class Node { public function __construct(public int $kind) {} }
/** @param array{0:Node,1:bool} $p */
function first(array $p): Node { return $p[0]; }
$lying = json_decode('[5,true]', true);
try { echo first($lying)->kind, "\n"; } catch (TypeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
