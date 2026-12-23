<?php

namespace Compile\Mir\Passes;

use Parser\Ast\Expr;
use Parser\Ast\Param;
use Parser\Ast\Span;

/** What one partial application turns into ({@see LowerPartial}). */
final class PartialPlan
{
    /** @var string[] outer closure's parameters, holding the values evaluated at creation */
    public array $capNames = [];
    /** @var Expr[] those values, in evaluation order */
    public array $capValues = [];
    /** @var Param[] the resulting closure's parameters */
    public array $params = [];
    /** @var Expr[] the call's arguments inside the closure */
    public array $forward = [];
    /** @var array<string, bool> captures bound to a by-ref parameter: the caller's variable, not a copy */
    public array $capByRef = [];
    /** php's exception at creation instead of a closure; '' when the application is valid */
    public string $errorClass = '';
    public string $errorMessage = '';

    public function __construct(public Span $span) {}

    public function capture(Expr $value, bool $byRef = false): Expr
    {
        $name = '__pa' . (string)\count($this->capNames);
        if ($byRef) { $this->capByRef[$name] = true; }
        $this->capNames[] = $name;
        $this->capValues[] = $value;
        return Expr::variable($name, $this->span);
    }

    public function fail(string $class, string $message): void
    {
        if ($this->errorClass !== '') { return; }
        $this->errorClass = $class;
        $this->errorMessage = $message;
    }
}
