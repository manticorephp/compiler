<?php
// A typed scalar static with no default is uninitialized: isset() answers false until the first store (symfony QuestionHelper).
final class QH {
    private static bool $stty = true;
    private static bool $interactive;
    public function isInteractive(string $uri): bool
    {
        if ('php://stdin' !== $uri) { return false; }
        if (isset(self::$interactive)) { return self::$interactive; }
        return self::$interactive = @stream_isatty(fopen('php://memory', 'r'));
    }
}
$q = new QH();
var_dump($q->isInteractive('x'), $q->isInteractive('php://stdin'), $q->isInteractive('php://stdin'));
