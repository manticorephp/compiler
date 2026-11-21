<?php
namespace Parser;
final class ParseError extends \RuntimeException { public int $errLine; public function __construct(string $m, int $l) { parent::__construct($m); $this->errLine = $l; } }
final class P {
    /** @var ParseError[] */
    public array $errors = [];
    public function record(ParseError $e): void { foreach ($this->errors as $x) { if ($x->errLine === $e->errLine) { return; } } $this->errors[] = $e; }
}
$p = new P(); $p->record(new ParseError('a', 3)); $p->record(new ParseError('b', 3)); $p->record(new ParseError('c', 4));
echo \count($p->errors), $p->errors[1]->errLine, "\n";
