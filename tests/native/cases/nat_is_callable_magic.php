<?php
// is_callable of an array callable whose method the class lacks: `__call` / `__callStatic` answer it
class M { public function __call(string $n, array $a): mixed { return $n; } }
class S { public static function __callStatic(string $n, array $a): mixed { return $n; } }
class P { public function own(): int { return 1; } }
function ids(mixed $v): mixed { return $v; }
var_dump(is_callable(ids([new M(), 'anything'])), is_callable(ids(['S', 'whatever'])), is_callable(ids([new P(), 'nope'])),
    is_callable(ids(['P', 'nope'])), is_callable(ids([new P(), 'own'])));
$c = ids([new M(), 'hello']);
var_dump($c(1, 2), call_user_func_array(ids(['S', 'there']), [3]));
