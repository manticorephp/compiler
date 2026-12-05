<?php
function boom(string $m): void { throw new RuntimeException($m); }
try {
    try {
        boom("inner");
    } catch (LogicException $e) {
        echo "wrong\n";
    }
} catch (RuntimeException $e) {
    echo "outer got ", $e->getMessage(), "\n";
}
try {
    try {
        boom("first");
    } catch (RuntimeException $e) {
        echo "inner got ", $e->getMessage(), "\n";
        boom("second");
    }
} catch (RuntimeException $e) {
    echo "outer got ", $e->getMessage(), "\n";
}
try {
    try {
        boom("a");
    } catch (RuntimeException $e) {
        try {
            boom("b");
        } catch (RuntimeException $f) {
            echo "deep ", $f->getMessage(), " ", $e->getMessage(), "\n";
        }
        throw $e;
    }
} catch (Exception $e) {
    echo "rethrown ", $e->getMessage(), "\n";
}
