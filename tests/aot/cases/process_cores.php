<?php
// MANTICORE-ONLY (no php oracle). Process\cores(): a sane worker count for this host.
$n = \Process\cores();
echo $n >= 1 && $n <= 1024 ? "ok\n" : 'BAD ' . $n . "\n";
