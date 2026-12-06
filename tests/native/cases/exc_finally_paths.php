<?php
function ok(): string {
    try { echo "try\n"; } finally { echo "fin1\n"; }
    return "ok";
}
function thr(int $k): int {
    if ($k > 0) { throw new RuntimeException("t" . $k); }
    return $k;
}
function withCatch(int $k): string {
    try {
        thr($k);
        return "none";
    } catch (RuntimeException $e) {
        return "caught " . $e->getMessage();
    } finally {
        echo "fin2 ", $k, "\n";
    }
}
function retInTry(): int {
    $x = 1;
    try {
        return $x + 10;
    } finally {
        $x = 100;
        echo "fin3 ", $x, "\n";
    }
}
function retInFinally(): int {
    try {
        thr(5);
        return 1;
    } finally {
        return 2;
    }
}
function catchless(): void {
    try {
        try {
            thr(7);
        } finally {
            echo "fin4\n";
        }
    } catch (RuntimeException $e) {
        echo "outer ", $e->getMessage(), "\n";
    }
}
echo ok(), "\n";
echo withCatch(0), "\n";
echo withCatch(1), "\n";
echo retInTry(), "\n";
echo retInFinally(), "\n";
catchless();
for ($i = 0; $i < 4; $i++) {
    try {
        if ($i === 1) { continue; }
        if ($i === 3) { break; }
        echo "body ", $i, "\n";
    } finally {
        echo "loopfin ", $i, "\n";
    }
}
$n = 0;
while (true) {
    try {
        try {
            $n++;
            if ($n > 2) { break; }
        } finally {
            echo "inner ", $n, "\n";
        }
    } finally {
        echo "outerfin ", $n, "\n";
    }
}
echo "end ", $n, "\n";
