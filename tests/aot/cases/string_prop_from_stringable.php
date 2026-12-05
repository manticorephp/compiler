<?php
// An object stored into a typed string property, or returned from a string function, is converted by __toString (coercive mode).
abstract class AStr implements Stringable {
    public function __construct(protected string $s = '') {}
    abstract public function snake(): static;
    public function kebab(): static { $c = clone $this->snake(); $c->s = str_replace('_', '-', $c->s); return $c; }
    public function __toString(): string { return $this->s; }
}
class UStr extends AStr { public function snake(): static { $c = clone $this; $c->s = strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $this->s)); return $c; } }
class BStr extends AStr { public function snake(): static { return new static(strtolower($this->s)); } }
final class Arg {
    public string $name = '';
    public static function make(string $n): self { $a = new self(); if (!$a->name) { $a->name = (new UStr($n))->kebab(); } return $a; }
}
echo Arg::make('fooBarBaz')->name, ' ', (new BStr('X'))->kebab(), "\n";
function sub(string $s): string { return (new UStr($s))->kebab(); }
echo sub('helloWorld'), "\n";
