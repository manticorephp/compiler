<?php
function show(array $t): void {
    echo count($t), ':';
    foreach ($t as $f) echo ' ', $f['class'] ?? '', $f['type'] ?? '', $f['function'], '@', $f['line'], isset($f['object']) ? '+' . get_class($f['object']) : '';
    echo "\n";
}
class A {
    public function run(int $d): void {
        if ($d > 0) { $this->run($d - 1); return; }
        leaf();
    }
}
function leaf(): void {
    foreach ([0, 1, 2, 3, 50] as $limit) {
        show(debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, $limit));
        show(debug_backtrace(0, $limit));
    }
}
(new A)->run(3);
