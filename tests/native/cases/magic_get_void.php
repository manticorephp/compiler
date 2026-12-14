<?php
final class V
{
    public function __get(string $n): void
    {
        echo "get $n\n";
    }
}
final class P
{
    public string $name = 'p';
}
function read(mixed $o): mixed
{
    return $o->name;
}
var_dump(read(new P()));
var_dump(read(new V()));
$v = new V();
var_dump($v->zzz);
final class T
{
    public function __get(string $n): void
    {
        throw new \BadMethodCallException("no $n");
    }
}
try {
    read(new T());
} catch (\BadMethodCallException $e) {
    echo $e->getMessage(), "\n";
}
