<?php
// deflate_init()/inflate_init() reject a non-int option value with a TypeError
function t(callable $f): void { try { $r = $f(); echo get_debug_type($r), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; } }
foreach (['level', 'memory', 'window', 'strategy'] as $k) foreach (['', 'abc', [1], new stdClass] as $v) t(fn() => deflate_init(ZLIB_ENCODING_GZIP, [$k => $v]));
foreach (['', 'x', [], new stdClass] as $v) t(fn() => inflate_init(ZLIB_ENCODING_GZIP, ['window' => $v]));
t(fn() => deflate_init(ZLIB_ENCODING_GZIP, ['level' => '5', 'memory' => 8.0, 'window' => '9', 'strategy' => false]));
t(fn() => inflate_init(ZLIB_ENCODING_GZIP, ['window' => '9']));
t(fn() => deflate_init(ZLIB_ENCODING_GZIP, ['level' => 99, 'window' => 'a']));
t(fn() => deflate_init(ZLIB_ENCODING_GZIP, ['window' => 99, 'level' => 'a']));
