<?php
// clone of an array (a method answering an array) copies it instead of raising php's TypeError
// issue: #869
final class A { /** @return array<string, mixed> */ public function getOptions(): array { return ['a' => 1]; } }
function opts(A $r): void {
    try {
        $o = clone $r->getOptions();
        var_dump($o);
    } catch (\Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
opts(new A());
