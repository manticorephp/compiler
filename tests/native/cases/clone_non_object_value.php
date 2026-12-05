<?php
// `clone` of a value no object can be (a method answering an array): php's TypeError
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
