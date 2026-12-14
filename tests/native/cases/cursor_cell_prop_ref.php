<?php
// end / reset / next on a nullable-array property (a cell slot) and on a local a callee fills by reference

final class Lines
{
    private ?array $lines = null;

    public function load(string $s): void
    {
        $this->lines = explode(',', $s);
    }

    public function trimLast(): int
    {
        if (\end($this->lines) === '') {
            \array_pop($this->lines);
        }
        return \count($this->lines);
    }

    public function second(): string
    {
        reset($this->lines);
        next($this->lines);
        return (string)current($this->lines);
    }
}

function fill(array &$r): void
{
    $r = ['a' => 1, 'b' => 2];
}

function lastOf(): mixed
{
    $result = [];
    fill($result);
    return end($result);
}

function gen(): iterable
{
    $result = [];
    fill($result);
    if (count($result) === 2) {
        yield end($result);
    }
}

$l = new Lines();
$l->load('x,y,');
echo $l->trimLast(), "\n";
echo $l->second(), "\n";
echo lastOf(), "\n";
foreach (gen() as $v) {
    echo $v, "\n";
}
