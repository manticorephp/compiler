<?php
// Rebinding a static property passed by reference keeps the old value alive until the call returns.
// issue: #1187
class D
{
    public function __destruct()
    {
        echo "destruct\n";
    }
}

class H
{
    public static mixed $p = null;
}

function f(mixed &$x): void
{
    $z = 1;
    H::$p = &$z;
    echo "in f: ", get_class($x), "\n";
}

function run(): void
{
    H::$p = new D();
    f(H::$p);
    echo "after f\n";
}

run();
