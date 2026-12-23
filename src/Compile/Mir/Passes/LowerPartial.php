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
    private function lowerPartial(Expr $template, ?array $params, ?string $returnType, string $label, bool $lateBound = false): Node
    {
        $span = $template->span;
        $plan = new PartialPlan($span);
        $callee = null;
        $member = null;
        if ($template instanceof \Parser\Ast\Invoke) {
            // `$o->$name(?)`: the callee is the object and the method name, not a property read
            if ($template->callee instanceof \Parser\Ast\DynProp) {
                $callee = $plan->capture($template->callee->object);
                $member = $plan->capture($template->callee->name);
            } else {
                $callee = $plan->capture($template->callee);
            }
        }
        if ($template instanceof \Parser\Ast\DynamicStaticCall) { $callee = $plan->capture($template->receiver); }
        if ($template instanceof \Parser\Ast\DynamicStaticMethodCall) { $member = $plan->capture($template->nameExpr); }
        // `static::s(?)` binds the called class NOW (a `static::` inside the closure would not, #LSB)
        if ($template instanceof \Parser\Ast\StaticCall && $lateBound) {
            $callee = $plan->capture(new \Parser\Ast\StaticAccess('static', 'class', $span));
        }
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
            $call = $this->partialCall($template, $callee, $member, $plan->forward);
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
    private function partialCall(Expr $template, ?Expr $callee, ?Expr $member, array $args): Expr
    {
        if ($template instanceof \Parser\Ast\DynamicStaticCall) {
            return new \Parser\Ast\DynamicStaticCall($callee, $template->method, $args, $template->span);
        }
        if ($template instanceof \Parser\Ast\DynamicStaticMethodCall) {
            return new \Parser\Ast\DynamicStaticMethodCall($template->class, $member, $args, $template->span);
        }
        if ($member !== null) { $callee = Expr::dynProp($callee, $member, false, $template->span); }
        if ($template instanceof \Parser\Ast\CallExpr) {
            return new \Parser\Ast\CallExpr($template->function, $args, $template->span, $template->qualified);
        }
        if ($template instanceof \Parser\Ast\StaticCall && $callee !== null) {
            return new \Parser\Ast\DynamicStaticCall($callee, $template->method, $args, $template->span);
        }
        if ($template instanceof \Parser\Ast\StaticCall) {
            return new \Parser\Ast\StaticCall($template->class, $template->method, $args, $template->span);
        }
        if ($template instanceof \Parser\Ast\MethodCallExpr) {
            return Expr::methodCall($callee, $template->method, $args, false, $template->span);
        }
        return Expr::invoke($callee, $args, $template->span);
    }

    /** `$o->m(?)`: the receiver's signature when its class is known and no subclass changes it. */
    private function lowerPartialMethod(\Parser\Ast\MethodCallExpr $expr): Node
    {
        $obj = $expr->object;
        $class = $this->receiverClassHint($obj);
        // at top level the parameter hints are the last function's, not this scope's
        if ($class === '' && $obj->kind === 'Variable' && !$this->lowerInMain) { $class = $this->paramClassHint($this->varName($obj)); }
        if ($class === '' && $obj->kind === 'Call') {
            $fn = $this->fnDecls[$obj->function] ?? null;
            $ret = $fn === null ? '' : \ltrim((string)$fn->returnType, '?\\');
            if (isset($this->classDecls[$ret])) { $class = $ret; }
        }
        return $this->lowerPartialMember($expr, $class, $expr->method);
    }

    private function lowerPartialStatic(\Parser\Ast\StaticCall $expr): Node
    {
        $low = \strtolower($expr->class);
        $class = \ltrim($expr->class, '\\');
        if ($low === 'static') {
            $class = $this->currentStaticClass !== '' ? $this->currentStaticClass : $this->currentLowerClass;
            $this->sawStaticUse = true;
            $this->readStaticScope = true;
        } elseif ($low === 'self') {
            $class = $this->currentLowerClass;
        } elseif ($low === 'parent') {
            $cd = $this->classTable[$this->currentLowerClass] ?? null;
            $class = $cd !== null ? $cd->parent : '';
        }
        $decl = $class === '' ? null : $this->partialMethodDecl($class, $expr->method);
        return $this->lowerPartialMember($expr, $class, $expr->method, $low === 'static' && $decl !== null && $decl->isStatic);
    }

    private function lowerPartialMember(Expr $expr, string $class, string $method, bool $lateBound = false): Node
    {
        $decl = $class === '' ? null : $this->partialMethodDecl($class, $method);
        if ($decl === null || $this->partialOverrideDiffers($class, $method, $decl)) {
            return $this->lowerPartial($expr, null, null, '', $lateBound);
        }
        $params = [];
        foreach ($decl->params as $p) { $params[] = $this->partialOwnParam($p, $class); }
        return $this->lowerPartial($expr, $params, $this->partialOwnType($decl->returnType, $class), $class . '::' . $decl->name, $lateBound);
    }

    private function partialMethodDecl(string $class, string $method): ?\Parser\Ast\MethodDecl
    {
        $c = $class;
        while ($c !== '' && isset($this->classDecls[$c])) {
            $cd = $this->classDecls[$c];
            foreach ($this->classDeclMethods($cd) as $m) {
                if (\strcasecmp($this->methodDeclName($m), $method) === 0) { return $m; }
            }
            foreach ($this->usedTraitsFlat($cd) as $tname) {
                $td = $this->traitTable[\ltrim($tname, '\\')] ?? null;
                if ($td === null) { continue; }
                foreach ($this->classDeclMethods($td) as $m) {
                    if (\strcasecmp($this->methodDeclName($m), $method) === 0) { return $m; }
                }
            }
            $ext = $this->classDeclExtends($cd);
            $c = ($ext !== []) ? $ext[0] : '';
        }
        return null;
    }

    /** Whether some subclass or implementer declares `$method` with other parameters: the runtime method decides then. */
    private function partialOverrideDiffers(string $class, string $method, \Parser\Ast\MethodDecl $base): bool
    {
        $want = $this->partialSignature($base);
        foreach ($this->classDecls as $name => $cd) {
            if ($name === $class || !$this->partialDescends($name, $class, 0)) { continue; }
            $m = $this->partialMethodDecl($name, $method);
            if ($m !== null && $this->partialSignature($m) !== $want) { return true; }
        }
        return false;
    }

    private function partialDescends(string $name, string $ancestor, int $depth): bool
    {
        if ($name === $ancestor) { return true; }
        if ($depth > 50 || !isset($this->classDecls[$name])) { return false; }
        $cd = $this->classDecls[$name];
        foreach ($this->classDeclExtends($cd) as $p) {
            if ($this->partialDescends(\ltrim($p, '\\'), $ancestor, $depth + 1)) { return true; }
        }
        foreach ($this->classDeclImplements($cd) as $i) {
            if ($this->partialDescends(\ltrim($i, '\\'), $ancestor, $depth + 1)) { return true; }
        }
        return false;
    }

    private function partialSignature(\Parser\Ast\MethodDecl $m): string
    {
        $sig = '';
        foreach ($this->methodDeclParams($m) as $p) {
            $sig .= ($p->typeHint ?? '') . ($p->byRef ? '&' : '') . ($p->variadic ? '...' : '') . $p->name
                . ($p->default === null ? '' : '=' . $this->partialDefaultKey($p->default)) . ',';
        }
        return $sig;
    }

    private function partialDefaultKey(Expr $e): string
    {
        if ($e instanceof \Parser\Ast\IntLiteral || $e instanceof \Parser\Ast\StringLiteral) { return (string)$e->value; }
        return $e->kind;
    }

    /** `self` / `static` in a parameter's type or default name the callee's class, not the caller's. */
    private function partialOwnParam(AstParam $p, string $class): AstParam
    {
        $default = $p->default;
        if ($default instanceof \Parser\Ast\StaticAccess) {
            $low = \strtolower($default->class);
            if ($low === 'self' || $low === 'static') {
                $default = new \Parser\Ast\StaticAccess($class, $default->name, $default->span);
            }
        }
        return new AstParam($p->name, $this->partialOwnType($p->typeHint, $class), $default, $p->byRef, $p->variadic, '', false, [], $p->span);
    }

    private function partialOwnType(?string $type, string $class): ?string
    {
        if ($type === null) { return null; }
        $low = \strtolower(\ltrim($type, '?'));
        if ($low !== 'self' && $low !== 'static') { return $type; }
        return (\str_starts_with($type, '?') ? '?' : '') . $class;
    }

    private function partialBuiltinDecl(string $signature): \Parser\Ast\FunctionDecl
    {
        $program = \Parser\Parser::parseSource("<?php\nfunction __partial(" . $signature . " {}\n");
        foreach ($program->statements as $stmt) {
            if ($stmt->kind === 'Function') { return $stmt->decl; }
        }
        throw new \RuntimeException('bad builtin signature: ' . $signature);
    }

    /** `f(?, 1)` on a function by name. */
    private function lowerPartialFunction(\Parser\Ast\CallExpr $expr): Node
    {
        $name = $expr->function;
        $decl = $this->fnDecls[$name] ?? null;
        if ($decl === null) {
            $decl = $this->fnDecls[$this->resolveCallName($name, $expr->qualified)] ?? null;
        }
        if ($decl === null) {
            $bare = \strtolower(\ltrim($name, '\\'));
            if (!$expr->qualified && \str_contains($bare, '\\')) { $bare = \substr($bare, (int)\strrpos($bare, '\\') + 1); }
            $sig = PartialBuiltins::SIGNATURES[$bare] ?? '';
            if ($sig === '') { return $this->lowerPartial($expr, null, null, $name); }
            $decl = $this->partialBuiltinDecl($sig);
            return $this->lowerPartial($expr, $decl->params, $decl->returnType, $bare);
        }
        return $this->lowerPartial($expr, $decl->params, $decl->returnType, $decl->name);
    }
}
