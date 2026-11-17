<?php
function thr(string $m): void { throw new RuntimeException($m); }
function a(): void {
    try {
        thr("pending");
    } finally {
        echo "finally runs\n";
    }
    echo "unreached\n";
}
try { a(); } catch (RuntimeException $e) { echo "got ", $e->getMessage(), "\n"; }
function b(): void {
    try {
        thr("first");
    } finally {
        thr("second");
    }
}
try { b(); } catch (RuntimeException $e) {
    echo "got ", $e->getMessage(), " prev ", $e->getPrevious() === null ? "none" : $e->getPrevious()->getMessage(), "\n";
}
function c(): int {
    try {
        thr("dropped");
    } finally {
        return 9;
    }
}
echo c(), "\n";
