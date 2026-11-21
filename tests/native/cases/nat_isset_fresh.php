<?php
final class D {
    private const BUILTIN = ['int' => true, 'string' => true];
    public static function is(string $t): bool { return isset(self::BUILTIN[\strtolower($t)]); }
}
function mk(): array { return ['a' => 1, 'b' => null]; }
echo D::is('INT') ? "y" : "n", D::is('Foo') ? "y" : "n", isset(mk()['a']) ? "y" : "n", isset(mk()['b']) ? "y" : "n", isset(mk()['z']) ? "y" : "n", "\n";
for ($i = 0; $i < 3; $i++) { echo isset(mk()[str_repeat('a', 1)]) ? 1 : 0; }
echo "\n";
