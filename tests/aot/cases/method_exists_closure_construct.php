<?php
// issue: #892
function ask(mixed $value, string $method): string
{
    return method_exists($value, $method) ? 'Y' : 'n';
}

function askConstructor(mixed $value): string
{
    return method_exists($value, '__construct') ? 'Y' : 'n';
}

function acceptsCallable(mixed $value): bool
{
    return is_callable($value);
}

$closure = function () {};
echo ask($closure, '__construct'), ask($closure, '__invoke'), ask($closure, 'bind'), ask($closure, 'nope'), "\n";
echo askConstructor($closure), askConstructor(Closure::class), ask(Closure::class, '__CoNsTrUcT'), "\n";
echo method_exists('cLoSuRe', '__construct') ? 'Y' : 'n', "\n";
var_dump(in_array('__construct', get_class_methods($closure), true));
var_dump(acceptsCallable([$closure, '__construct']), acceptsCallable([Closure::class, '__construct']));
