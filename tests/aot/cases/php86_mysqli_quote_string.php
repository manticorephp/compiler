<?php
var_dump(MYSQLI_OPT_COMPRESS);
$m = mysqli_init();
var_dump($m->options(MYSQLI_OPT_COMPRESS, true));
foreach ([fn() => $m->quote_string("a'b"), fn() => mysqli_quote_string($m, 'x')] as $f) {
    try { $f(); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
