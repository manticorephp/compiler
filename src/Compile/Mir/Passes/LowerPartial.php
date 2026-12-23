<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Node;
use Parser\Ast\Block as AstBlock;
use Parser\Ast\ClosureUse;
use Parser\Ast\Expr;
use Parser\Ast\ExpressionStmt;
use Parser\Ast\NamedArg;
use Parser\Ast\Param as AstParam;
use Parser\Ast\ReturnStmt;
use Parser\Ast\Span;
use Parser\Ast\ThrowStmt;

/**
 * Partial function application (`f(?, 1)`, `f(1, ...)`), rewritten on the AST into closures the rest of lowering
 * already knows:
 *
 *     (function ($__pa0) { return function (int $x) use ($__pa0) { return f($__pa0, $x); }; })(<bound>)
 *
 * The outer call evaluates the callee / receiver and the bound arguments once, in source order; the inner closure
 * takes the callee's own parameters, so defaults, by-ref and Reflection come from the closure machinery.
 */
trait LowerPartial
{
    /**
     * `$template` is the partial call itself; `$params` the callee's parameters, null when lowering cannot know them
     * (the closure then has positional parameters only). `$label` names the callee in php's messages.
     * @param AstParam[]|null $params
     */
    private function lowerPartial(Expr $template, ?array $params, ?string $returnType, string $label): Node
    {
        $span = $template->span;
        $plan = new PartialPlan($span);
        $callee = null;
        if ($template instanceof \Parser\Ast\Invoke) { $callee = $plan->capture($template->callee); }
        if ($template instanceof \Parser\Ast\MethodCallExpr) { $callee = $plan->capture($template->object); }
        if ($params === null) {
            $this->partialUnknown($template->args, $plan);
        } else {
            $this->partialKnown($template->args, $params, $label, $plan);
        }

        if ($plan->errorClass !== '') {
            $message = new \Parser\Ast\StringLiteral($plan->errorMessage, $span);
            $body = [new ThrowStmt(Expr::new_($plan->errorClass, [$message], $span), $span)];
        } else {
            $call = $this->partialCall($template, $callee, $plan->forward);
            $uses = [];
            foreach ($plan->capNames as $n) { $uses[] = new ClosureUse($n, isset($plan->capByRef[$n]), $span); }
            $void = $returnType === 'void' || $returnType === 'never';
            $inner = Expr::closure(false, $plan->params, $uses, $returnType,
                new AstBlock([$void ? new ExpressionStmt($call, $span) : new ReturnStmt($call, $span)]), $span);
            if ($plan->capNames === []) { return $this->lowerExpr($inner); }
            $body = [new ReturnStmt($inner, $span)];
        }
        $outer = [];
        foreach ($plan->capNames as $n) { $outer[] = new AstParam($n, null, null, isset($plan->capByRef[$n]), false, '', false, [], $span); }
        $wrap = Expr::closure(false, $outer, [], null, new AstBlock($body), $span);
        return $this->lowerExpr(Expr::invoke($wrap, $plan->capValues, $span));
    }

    /**
     * No signature: one parameter per `?`, `...` as a variadic, everything forwarded in place.
     * @param Expr[] $args
     */
    private function partialUnknown(array $args, PartialPlan $plan): void
    {
        $span = $plan->span;
        foreach ($args as $a) {
            if ($a->kind === 'Placeholder') {
                $name = '__p' . (string)\count($plan->params);
                $plan->params[] = new AstParam($name, null, null, false, false, '', false, [], $span);
                $plan->forward[] = Expr::variable($name, $span);
            } elseif ($a->kind === 'Ellipsis') {
                $plan->params[] = new AstParam('__rest', null, null, false, true, '', false, [], $span);
                $plan->forward[] = Expr::spread(Expr::variable('__rest', $span), $span);
            } elseif ($a->kind === 'NamedArg' || $a->kind === 'Spread') {
                throw new \RuntimeException('line ' . (string)$span->line
                    . ': partial application of a callee unknown at compile time takes positional arguments only');
            } else {
                $plan->forward[] = $plan->capture($a);
            }
        }
    }

    /**
     * @param Expr[]     $args
     * @param AstParam[] $params
     */
    private function partialKnown(array $args, array $params, string $label, PartialPlan $plan): void
    {
        $span = $plan->span;
        $n = \count($params);
        $variadic = $n > 0 && $params[$n - 1]->variadic;
        $fixed = $variadic ? $n - 1 : $n;
        /** @var array<int, Expr> $given  parameter index → forwarded expression */
        $given = [];
        /** @var array<int, int> $holes  parameter index → closure parameter position */
        $holes = [];
        /** @var Expr[] $extra */
        $extra = [];
        /** @var Expr[] $extraNamed */
        $extraNamed = [];
        $rest = false;
        $named = false;
        $positional = 0;
        foreach ($args as $a) {
            if ($a->kind === 'Ellipsis') { $rest = true; continue; }
            if ($a->kind === 'Spread') {
                throw new \RuntimeException('line ' . (string)$span->line . ': partial application cannot unpack arguments');
            }
            $value = $a instanceof NamedArg ? $a->value : $a;
            $hole = $value->kind === 'Placeholder';
            if ($a instanceof NamedArg) {
                $named = true;
                $i = -1;
                foreach ($params as $k => $p) { if (!$p->variadic && $p->name === $a->name) { $i = $k; } }
                if ($i < 0) {
                    if (!$variadic || $hole) {
                        $plan->fail('Error', 'Unknown named parameter $' . $a->name);
                        continue;
                    }
                    $extraNamed[] = new NamedArg($a->name, $plan->capture($value), $span);
                    continue;
                }
                if (isset($holes[$i])) { $plan->fail('Error', 'Named parameter $' . $a->name . ' overwrites previous placeholder'); }
                elseif (isset($given[$i])) { $plan->fail('Error', 'Named parameter $' . $a->name . ' overwrites previous argument'); }
            } else {
                $i = $positional;
                $positional = $positional + 1;
            }
            if ($i >= $fixed) {
                if (!$variadic) { continue; }
                $p = $params[$n - 1];
                if ($hole) {
                    $p = $this->partialParam($p, $p->name . (string)($i - $fixed), false);
                    $plan->params[] = $p;
                    $extra[] = Expr::variable($p->name, $span);
                } else {
                    $extra[] = $plan->capture($value);
                }
                continue;
            }
            if ($hole) {
                $p = $params[$i];
                $holes[$i] = true;
                $plan->params[] = $this->partialParam($p, $p->name, false);
                $given[$i] = Expr::variable($p->name, $span);
            } else {
                $given[$i] = $plan->capture($value, $params[$i]->byRef && $this->partialBindable($value));
            }
        }
        if (!$variadic && $positional > $n) {
            $plan->fail('ArgumentCountError', 'Partial application of ' . $label . '() expects at most ' . (string)$n
                . ' arguments, ' . (string)$positional . ' given');
        }
        if ($rest) {
            for ($i = 0; $i < $fixed; $i = $i + 1) {
                if (isset($given[$i])) { continue; }
                $p = $params[$i];
                $plan->params[] = $this->partialParam($p, $p->name, true);
                $given[$i] = Expr::variable($p->name, $span);
            }
            if ($variadic) {
                $p = $params[$n - 1];
                $plan->params[] = $p;
                $extra[] = Expr::spread(Expr::variable($p->name, $span), $span);
            }
        } elseif ($plan->errorClass === '') {
            $required = 0;
            for ($i = 0; $i < $fixed; $i = $i + 1) { if ($params[$i]->default === null) { $required = $i + 1; } }
            for ($i = 0; $i < $required; $i = $i + 1) {
                if (isset($given[$i])) { continue; }
                $plan->fail('ArgumentCountError', $named
                    ? $label . '(): Argument #' . (string)($i + 1) . ' ($' . $params[$i]->name . ') not passed'
                    : 'Partial application of ' . $label . '() expects at least ' . (string)$required
                        . ' arguments, ' . (string)$positional . ' given');
                break;
            }
        }
        // A gap before a given parameter takes that parameter's default, as php's named arguments do (and as its
        // func_num_args() counts them).
        $last = -1;
        for ($i = 0; $i < $fixed; $i = $i + 1) { if (isset($given[$i])) { $last = $i; } }
        for ($i = 0; $i <= $last; $i = $i + 1) {
            $value = $given[$i] ?? $params[$i]->default;
            if ($value !== null) { $plan->forward[] = $value; }
        }
        foreach ($extra as $e) { $plan->forward[] = $e; }
        foreach ($extraNamed as $e) { $plan->forward[] = $e; }
    }

    /** Whether an argument can be taken by reference. */
    private function partialBindable(Expr $e): bool
    {
        $k = $e->kind;
        return $k === 'Variable' || $k === 'ArrayAccess' || $k === 'PropertyAccess' || $k === 'StaticAccess';
    }

    /** The closure's copy of a callee parameter: a `?` is required, a `...` one keeps its default. */
    private function partialParam(AstParam $p, string $name, bool $keepDefault): AstParam
    {
        return new AstParam($name, $p->typeHint, $keepDefault ? $p->default : null, $p->byRef, false, '', false, [], $p->span);
    }

    /** `$template` again, over the forwarded arguments and the captured callee / receiver. @param Expr[] $args */
    private function partialCall(Expr $template, ?Expr $callee, array $args): Expr
    {
        if ($template instanceof \Parser\Ast\CallExpr) {
            return new \Parser\Ast\CallExpr($template->function, $args, $template->span, $template->qualified);
        }
        if ($template instanceof \Parser\Ast\StaticCall) {
            return new \Parser\Ast\StaticCall($template->class, $template->method, $args, $template->span);
        }
        if ($template instanceof \Parser\Ast\MethodCallExpr) {
            return Expr::methodCall($callee, $template->method, $args, false, $template->span);
        }
        return Expr::invoke($callee, $args, $template->span);
    }

    /** `f(?, 1)` on a function by name. */
    private function lowerPartialFunction(\Parser\Ast\CallExpr $expr): Node
    {
        $name = $expr->function;
        $decl = $this->fnDecls[$name] ?? null;
        if ($decl === null) {
            $decl = $this->fnDecls[$this->resolveCallName($name, $expr->qualified)] ?? null;
        }
        if ($decl === null) { return $this->lowerPartial($expr, null, null, $name); }
        return $this->lowerPartial($expr, $decl->params, $decl->returnType, $decl->name);
    }
}
