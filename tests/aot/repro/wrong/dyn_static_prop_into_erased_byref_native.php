<?php
// A static property of a run-time class name is refused at a by-reference position of an erased callable on the native backend
// issue: #994
// @native
class B { public static $p = 'ok'; public static function sm(): string { return 'called'; } }
function t(mixed $f, string $cls): void
{
    try { $f($cls::$p); } catch (Error $e) { echo get_class($e), "\n"; }
    try { $f($cls::sm()); } catch (Error $e) { echo get_class($e), "\n"; }
}
t(function (&$v) { echo $v, "\n"; }, 'B');
