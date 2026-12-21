<?php
/**
 * @template TValue of string|int|float
 */
class Expression
{
    /** @param TValue $value */
    public function __construct(protected $value) {}
    /** @return TValue */
    public function getValue() { return $this->value; }
}
var_dump((new Expression("a"))->getValue());
var_dump((new Expression(5))->getValue());
var_dump((new Expression(1.5))->getValue());
