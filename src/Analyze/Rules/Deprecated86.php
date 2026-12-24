<?php

namespace Analyze\Rules;

use Analyze\AstWalk;
use Analyze\Diagnostic;
use Analyze\FlowWalk;
use Analyze\Index;
use Analyze\Infer;
use Analyze\ParsedFile;
use Analyze\Ty;
use Analyze\Units;
use Parser\Ast\ArrayLit;
use Parser\Ast\BoolLiteral;
use Parser\Ast\CallExpr;
use Parser\Ast\ClassDecl;
use Parser\Ast\ClassStmt;
use Parser\Ast\Closure;
use Parser\Ast\DoWhileStmt;
use Parser\Ast\Expr;
use Parser\Ast\ForeachStmt;
use Parser\Ast\ForStmt;
use Parser\Ast\FunctionStmt;
use Parser\Ast\Identifier;
use Parser\Ast\IfStmt;
use Parser\Ast\MethodCallExpr;
use Parser\Ast\MethodDecl;
use Parser\Ast\NamespaceStmt;
use Parser\Ast\NewExpr;
use Parser\Ast\ReturnStmt;
use Parser\Ast\Span;
use Parser\Ast\Stmt;
use Parser\Ast\StaticAccess;
use Parser\Ast\StringLiteral;
use Parser\Ast\SwitchStmt;
use Parser\Ast\TryCatchStmt;
use Parser\Ast\UseDeclStmt;
use Parser\Ast\WhileStmt;
use Parser\Ast\YieldExpr;

/**
 * What Zend 8.6 reports as `E_DEPRECATED`, reported at analysis time with Zend's own wording. The program runs
 * unchanged, so every finding is a warning. A check that needs a value's type (an object handed to `array_walk`,
 * a method on an `ArrayIterator`) fires only where the type is statically known.
 */
final class Deprecated86
{
    private const FUNCTIONS = [
        'is_double' => ', use is_float() instead',
        'is_long' => ', use is_int() instead',
        'is_integer' => ', use is_int() instead',
        'doubleval' => ', use floatval() instead',
        'strcoll' => ', use Collator::compare() instead',
        'metaphone' => ', use a userland phonetic matching library instead',
        'spl_object_hash' => ', consider using spl_object_id() instead',
        'spl_classes' => ', use ReflectionExtension::getClassNames() instead',
    ];

    private const METHODS = [
        'ArrayIterator' => ['asort', 'ksort', 'natsort', 'natcasesort', 'uasort', 'uksort', 'getFlags', 'setFlags'],
        'SplFileObject' => ['fputcsv', 'fgetcsv', 'setCsvControl', 'getCsvControl'],
    ];

    /** @var Diagnostic[] */
    private array $diags = [];
    private string $path = '';

    /** @return Diagnostic[] */
    public function run(ParsedFile $pf, Index $idx): array
    {
        $this->path = $pf->path;
        $this->stmts($pf->program->statements, false);

        $walk = new AstWalk(false);
        $walk->stmts($pf->program->statements);
        foreach ($walk->exprs as $e) {
            if ($e instanceof Closure) { $this->stmts($e->body->statements, false); }
            elseif ($e instanceof Identifier && self::base($e->name) === 'SORT_LOCALE_STRING') {
                $this->warn($e->span, 'Constant SORT_LOCALE_STRING is deprecated since 8.6, use one of the Collator::*sort*() methods instead');
            }
        }

        $units = new Units();
        $units->collect($pf->program->statements);
        foreach ($units->units as $u) {
            $flow = new FlowWalk($idx);
            $flow->walkUnit($u);
            foreach ($flow->exprs as $k => $e) {
                if ($e instanceof CallExpr) {
                    $this->call($e, $idx, new Infer($idx, $flow->scopes[$k]));
                } elseif ($e instanceof MethodCallExpr) {
                    $this->method($e, $idx, new Infer($idx, $flow->scopes[$k]));
                }
            }
        }
        return $this->diags;
    }

    private function call(CallExpr $e, Index $idx, Infer $infer): void
    {
        // a namespaced function of the program that shadows the builtin's name
        $written = \strtolower(\ltrim($e->function, '\\'));
        if (\str_contains($written, '\\') && $idx->declaringFile($written) !== null) { return; }
        $name = \strtolower(self::base($e->function));
        $args = $e->args;
        $n = \count($args);
        if (isset(self::FUNCTIONS[$name])) {
            $this->warn($e->span, 'Function ' . $name . '() is deprecated since 8.6' . self::FUNCTIONS[$name]);
        } elseif ($name === 'define') {
            // a top-level `const` is desugared to define()
            if ($n > 0 && $args[0] instanceof StringLiteral) { $this->constantName(self::base($args[0]->value), $e->span); }
            if ($n > 2) {
                $this->warn($e->span, 'define(): Argument #3 ($case_insensitive) is ignored and treated as false since declaration of case-insensitive constants is no longer supported, passing the argument explicitly is unnecessary');
            }
        } elseif ($name === 'class_alias') {
            if ($n > 1 && $args[1] instanceof StringLiteral) {
                $alias = self::base($args[1]->value);
                if (self::reserved($alias)) { $this->warn($e->span, 'Using "' . $alias . '" as a class alias is deprecated since 8.6'); }
            }
        } elseif ($name === 'is_a' || $name === 'is_subclass_of') {
            // is_a() defaults to $allow_string false, is_subclass_of() to true
            $off = $n > 2 ? ($args[2] instanceof BoolLiteral && !$args[2]->value) : ($name === 'is_a');
            if ($off && $n > 1 && $infer->of($args[0])->kind === Ty::KIND_STRING) {
                $this->warn($e->span, 'Calling ' . $name . '() with a string when $allow_string is false');
            }
        } elseif (($name === 'array_walk' || $name === 'array_walk_recursive' || $name === 'http_build_query') && $n > 0) {
            $arg = $name === 'http_build_query' ? '$data' : '$array';
            if ($infer->of($args[0])->kind === Ty::KIND_OBJECT) {
                $this->warn($e->span, $name . '(): Passing an object for argument #1 ' . $arg . ' to ' . $name . '() is deprecated, call get_object_vars() first instead');
            } elseif ($name === 'http_build_query' && $args[0] instanceof ArrayLit) {
                foreach ($args[0]->elements as $el) {
                    if ($infer->of($el->value)->kind !== Ty::KIND_OBJECT) { continue; }
                    $this->warn($e->span, 'http_build_query(): object values within argument #1 $data to http_build_query() being interpreted as arrays is deprecated, instead the $data argument should be preprocessed with get_object_vars()');
                    break;
                }
            }
        }
    }

    private function method(MethodCallExpr $e, Index $idx, Infer $infer): void
    {
        if ($e->object instanceof NewExpr) { $this->reflected($e, $e->object, $idx, $infer); }
        $recv = $infer->of($e->object);
        if ($recv->kind !== Ty::KIND_OBJECT || $recv->className === '') { return; }
        foreach (self::METHODS as $base => $methods) {
            foreach ($methods as $m) {
                if (\strcasecmp($m, $e->method) !== 0 || !$idx->isSubtype($recv->className, $base)) { continue; }
                $member = $idx->lookupMember($recv->className, $m, 'method');
                // a user override is not the deprecated method
                if ($member !== null && \strcasecmp(self::base($member->declClass), $base) !== 0
                    && $idx->findClass($member->declClass) !== null && $idx->declaringFile(\strtolower($member->declClass)) === $this->path) {
                    continue;
                }
                $this->warn($e->span, 'Method ' . $base . '::' . $m . '() is deprecated since 8.6');
            }
        }
    }

    /**
     * `(new ReflectionMethod(A::class, 'st'))->invoke($o)` and the ReflectionProperty writes through a foreign
     * object. Only the inline `new` with literal names says which member is reflected.
     */
    private function reflected(MethodCallExpr $e, NewExpr $new, Index $idx, Infer $infer): void
    {
        $refl = self::base($new->class);
        $call = \strtolower($e->method);
        $isInvoke = \strcasecmp($refl, 'ReflectionMethod') === 0 && ($call === 'invoke' || $call === 'invokeargs');
        $isWrite = \strcasecmp($refl, 'ReflectionProperty') === 0 && ($call === 'setvalue' || $call === 'setrawvalue');
        if ((!$isInvoke && !$isWrite) || \count($new->args) < 2 || $e->args === []) { return; }
        [$classArg, $nameArg] = $new->args;
        if (!$nameArg instanceof StringLiteral) { return; }
        if ($classArg instanceof StringLiteral) {
            $class = \ltrim($classArg->value, '\\');
        } elseif ($classArg instanceof StaticAccess && \strcasecmp($classArg->name, 'class') === 0) {
            $class = \ltrim($classArg->class, '\\');
        } else {
            return;
        }
        $arg = $infer->of($e->args[0]);
        $member = $idx->lookupMember($class, $nameArg->value, $isInvoke ? 'method' : 'prop');
        if ($member === null) { return; }
        if ($isInvoke) {
            if ($member->isStatic && $arg->kind === Ty::KIND_OBJECT) {
                $this->warn($e->span, 'Calling ReflectionMethod::' . ($call === 'invoke' ? 'invoke' : 'invokeArgs')
                    . '() for static method ' . $class . '::' . $nameArg->value . '() does not need an object parameter');
            }
            return;
        }
        $write = 'Calling ReflectionProperty::' . ($call === 'setvalue' ? 'setValue' : 'setRawValue') . '() with a ';
        if ($member->isStatic) {
            if ($call === 'setvalue' && \count($e->args) > 1 && \in_array($arg->kind, [Ty::KIND_STRING, Ty::KIND_INT, Ty::KIND_FLOAT, Ty::KIND_BOOL, Ty::KIND_ARRAY_], true)) {
                $this->warn($e->span, $write . '1st argument which is not null or an object is deprecated');
            }
        } elseif ($arg->kind === Ty::KIND_OBJECT && $arg->className !== '' && $idx->findClass($arg->className) !== null
            && !$idx->isSubtype($arg->className, $member->declClass)) {
            $this->warn($e->span, $write . 'given object that is not an instance of the class this property was declared in is deprecated');
        }
    }

    /** @param Stmt[] $stmts */
    private function stmts(array $stmts, bool $inFinally): void
    {
        foreach ($stmts as $s) {
            if ($s instanceof ReturnStmt) {
                if ($inFinally) { $this->warn($s->span, 'Returning from a finally block is deprecated'); }
            } elseif ($s instanceof IfStmt) {
                $this->stmts($s->then->statements, $inFinally);
                foreach ($s->elseifs as $arm) { $this->stmts($arm->body->statements, $inFinally); }
                if ($s->else !== null) { $this->stmts($s->else->statements, $inFinally); }
            } elseif ($s instanceof WhileStmt || $s instanceof DoWhileStmt || $s instanceof ForStmt || $s instanceof ForeachStmt) {
                $this->stmts($s->body->statements, $inFinally);
            } elseif ($s instanceof SwitchStmt) {
                foreach ($s->cases as $arm) { $this->stmts($arm->body, $inFinally); }
            } elseif ($s instanceof TryCatchStmt) {
                $this->stmts($s->try->statements, $inFinally);
                foreach ($s->catches as $c) { $this->stmts($c->body->statements, $inFinally); }
                if ($s->finally !== null) { $this->stmts($s->finally->statements, true); }
            } elseif ($s instanceof NamespaceStmt) {
                if ($s->body !== null) { $this->stmts($s->body->statements, false); }
            } elseif ($s instanceof UseDeclStmt) {
                $this->useDecl($s);
            } elseif ($s instanceof FunctionStmt) {
                $name = self::base($s->decl->name);
                if (self::reserved($name) || \strcasecmp($name, 'readonly') === 0) {
                    $this->warn($s->decl->span, 'Calling a function "' . $name . '" is deprecated since 8.6');
                }
                if ($s->decl->body !== null) { $this->stmts($s->decl->body->statements, false); }
            } elseif ($s instanceof ClassStmt) {
                $this->classDecl($s->decl);
            }
        }
    }

    private function useDecl(UseDeclStmt $s): void
    {
        foreach ($s->items as $item) {
            $alias = $item->alias ?? self::base($item->fqn);
            if (!self::reserved($alias) && $alias !== '_') { continue; }
            $kind = $item->kind === 'function' || $item->kind === 'const' ? $item->kind : 'class';
            $this->warn($item->span ?? $s->span, 'Using "' . $alias . '" as a ' . ($kind === 'const' ? 'constant' : $kind)
                . ' name is deprecated' . ($kind === 'class' ? '' : ' since 8.6'));
        }
    }

    private function classDecl(ClassDecl $d): void
    {
        $name = self::base($d->name);
        if (self::reserved($name) || $name === '_') {
            $article = $d->kind === 'interface' || $d->kind === 'enum' ? 'an ' : 'a ';
            $this->warn($d->span, 'Using "' . $name . '" as ' . $article . $d->kind . ' name is deprecated since ' . ($name === '_' ? '8.4' : '8.6'));
        }
        $kind = $d->kind === 'interface' || $d->kind === 'enum' ? $d->kind : 'class';
        foreach ($d->consts as $c) {
            if (\strcasecmp($c->name, 'namespace') === 0) { $this->warn($c->span, "Declaring " . $kind . " constant called 'namespace' is deprecated"); }
        }
        foreach ($d->cases as $case) {
            if (\strcasecmp($case->name, 'namespace') === 0) { $this->warn($case->span ?? $d->span, "Declaring " . $kind . " constant called 'namespace' is deprecated"); }
        }
        foreach ($d->methods as $m) { $this->methodDecl($name, $m); }
    }

    private function methodDecl(string $class, MethodDecl $m): void
    {
        if ($m->body !== null) { $this->stmts($m->body->statements, false); }
        $lower = \strtolower($m->name);
        if ($lower === '__debuginfo') {
            $type = \strtolower($m->returnType ?? '');
            if (\str_starts_with($type, '?') || \in_array('null', \explode('|', $type), true)) {
                $this->warn($m->span, 'Returning null from ' . $class . '::__debugInfo() is deprecated, make the return type non-nullable and return an empty array instead');
            }
            return;
        }
        if (($lower !== '__construct' && $lower !== '__destruct') || $m->body === null) { return; }
        $what = $lower === '__construct' ? 'constructor' : 'destructor';
        $walk = new AstWalk(true);
        $walk->stmts($m->body->statements);
        foreach ($walk->exprs as $e) {
            if ($e instanceof YieldExpr) {
                $this->warn($e->span, 'Making a ' . $what . ' a Generator is deprecated');
                return;
            }
        }
        foreach (self::returns($m->body->statements) as $r) {
            if ($r->value !== null) { $this->warn($r->span, 'Returning a value from a ' . $what . ' is deprecated'); }
        }
    }

    /**
     * @param Stmt[] $stmts
     * @return ReturnStmt[]
     */
    private static function returns(array $stmts): array
    {
        $out = [];
        foreach ($stmts as $s) {
            /** @var Stmt[][] $blocks */
            $blocks = [];
            if ($s instanceof ReturnStmt) {
                $out[] = $s;
            } elseif ($s instanceof IfStmt) {
                $blocks[] = $s->then->statements;
                foreach ($s->elseifs as $arm) { $blocks[] = $arm->body->statements; }
                if ($s->else !== null) { $blocks[] = $s->else->statements; }
            } elseif ($s instanceof WhileStmt || $s instanceof DoWhileStmt || $s instanceof ForStmt || $s instanceof ForeachStmt) {
                $blocks[] = $s->body->statements;
            } elseif ($s instanceof SwitchStmt) {
                foreach ($s->cases as $arm) { $blocks[] = $arm->body; }
            } elseif ($s instanceof TryCatchStmt) {
                $blocks[] = $s->try->statements;
                foreach ($s->catches as $c) { $blocks[] = $c->body->statements; }
                if ($s->finally !== null) { $blocks[] = $s->finally->statements; }
            }
            foreach ($blocks as $b) {
                foreach (self::returns($b) as $r) { $out[] = $r; }
            }
        }
        return $out;
    }

    private function constantName(string $name, Span $span): void
    {
        if (self::reserved($name) || $name === '_') { $this->warn($span, 'Calling a constant "' . $name . '" is deprecated since 8.6'); }
    }

    /** `let` and `is` become keywords. */
    private static function reserved(string $name): bool
    {
        $l = \strtolower($name);
        return $l === 'let' || $l === 'is';
    }

    private static function base(string $fqn): string
    {
        $p = \strrpos($fqn, '\\');
        return $p === false ? $fqn : \substr($fqn, $p + 1);
    }

    private function warn(Span $span, string $message): void
    {
        $this->diags[] = Diagnostic::at($this->path, $span, Diagnostic::SEV_WARNING, 'deprecated', $message);
    }
}
