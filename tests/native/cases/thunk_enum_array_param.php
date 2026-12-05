<?php
// a constructor with an enum-array parameter reached through a dynamic `new $c(...)`, a callable array and call_user_func_array
enum Level: int { case Error = 1; case Warning = 2; case Debug = 3; }
final class Handler
{
    private array $map = [16 => Level::Error, 32 => Level::Warning];

    public function __construct(private int $n = 0, array $map = [])
    {
        if ($map) {
            $this->map = $map;
        }
    }

    public function show(): string
    {
        $o = [];
        foreach ($this->map as $k => $l) {
            $o[] = $k . '=' . $l->name;
        }
        return $this->n . ':' . implode(',', $o);
    }
}
$c = $argv[1] ?? 'Handler';
echo (new $c)->show(), "\n";
echo (new $c(5, [1 => Level::Debug, 2 => Level::Error]))->show(), "\n";
$args = ['map' => [7 => Level::Warning], 'n' => 2];
echo (new $c(...$args))->show(), "\n";
$h = (new ReflectionClass($c))->newInstanceArgs([9, [Level::Debug, Level::Debug]]);
echo $h->show(), "\n";
