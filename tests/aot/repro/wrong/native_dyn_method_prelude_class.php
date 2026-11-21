<?php
// Native: `$o->$m()` naming a prelude class method nothing calls directly raises "Call to undefined method"
// issue: #800
// @native
$m = new mysqli();
foreach (['dump_debug_info', 'get_connection_stats'] as $f) {
    try { var_dump($m->$f()); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
