<?php

final class Mine
{
    public function cb(int $n): int
    {
        $r = Crash\boom($n);
        return $r + 1;
    }
}

$m = new Mine();
echo Crash\run([$m, 'cb']), "\n";
