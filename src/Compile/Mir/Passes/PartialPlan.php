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
    /** @var \Parser\Ast\Param[] the resulting closure's parameters */
    public array $params = [];
    /** @var Expr[] the call's arguments inside the closure */
    public array $forward = [];
    /** @var array<string, bool> captures bound to a by-ref parameter: the caller's variable, not a copy */
    public array $capByRef = [];
    /** php's exception at creation instead of a closure; '' when the application is valid */
    public string $errorClass = '';
    public string $errorMessage = '';

    public function __construct(public Span $span, public bool $inline) {}

    public function capture(Expr $value, bool $byRef = false): Expr
    {
        if ($this->inline) {
            $k = $value->kind;
            if ($k === 'IntLiteral' || $k === 'FloatLiteral' || $k === 'StringLiteral' || $k === 'BoolLiteral' || $k === 'NullLiteral') {
                return $value;
            }
            // a `_` name may be a superglobal, which `use` refuses
            if (!$byRef && $value instanceof \Parser\Ast\Variable && !\str_starts_with($value->name, '_') && $value->name !== 'GLOBALS') {
                if (!\in_array($value->name, $this->capNames, true)) { $this->capNames[] = $value->name; }
                return $value;
            }
            $this->inline = false;
        }
        $name = '__pa' . (string)\count($this->capNames);
        if ($byRef) { $this->capByRef[$name] = true; }
        $this->capNames[] = $name;
        $this->capValues[] = $value;
        return Expr::variable($name, $this->span);
    }

    /** Whether the closure can be made where it stands: every bound value inlines and none is shadowed by a parameter. */
    public function directly(): bool
    {
        if ($this->errorClass !== '') { $this->inline = false; }
        foreach ($this->params as $param) {
            if (\in_array($param->name, $this->capNames, true)) { $this->inline = false; }
        }
        return $this->inline;
    }

    public function fail(string $class, string $message): void
    {
        if ($this->errorClass !== '') { return; }
        $this->errorClass = $class;
        $this->errorMessage = $message;
    }
}
