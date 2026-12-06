<?php
// symfony ErrorHandler's probe: install a builtin's name to read back the previous handler, restore at once
class H { public static function handle(Throwable $e): void { echo 'handled ', $e->getMessage(), "\n"; } }
set_exception_handler([H::class, 'handle']);
$prev = set_exception_handler('is_int');
restore_exception_handler();
var_dump(is_array($prev) ? $prev[1] : $prev);
$again = set_exception_handler('is_int');
restore_exception_handler();
var_dump($again === $prev);
throw new RuntimeException('boom');
