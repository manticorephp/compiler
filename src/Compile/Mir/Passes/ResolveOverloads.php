<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\MethodCall_;
use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\Param;
use Compile\Mir\Pass;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * `#[Overload('f')]` — retarget a call to `f` onto a typed overload whose
 * parameters the call's arguments statically FIT ({@see \Manticore\Attr\Overload}).
 *
 * The canonical `f` keeps php's union signature and dispatches at runtime, so it
 * is always correct; an overload only makes the answer PRECISE — `preg_replace`
 * over three strings returns `string`, which the canonical
 * `array|string|null` cannot say. A call is retargeted only when every argument
 * is concretely typed and matches its parameter exactly; anything erased,
 * spread or named stays on the canonical function.
 *
 * Runs after argument types are inferred and before the InferTypes run that
 * follows it, which re-derives the call's type from the new callee.
 */
final class ResolveOverloads implements Pass
{
    public const NAME = 'resolve-overloads';

    /** @var array<string, FunctionDef[]> canonical name → its overloads, declaration order */
    private array $overloads = [];

    /** @var array<string, FunctionDef> spec method name → its def, for each one with claimed params */
    private array $claimed = [];

    /** @var array<string, \Compile\Mir\ClassDef> */
    private array $classes = [];

    /** @var array<string, true> method functions a subclass also declares while private in their class */
    private array $privates = [];

    /** The class of the method being visited, '' in a function or closure. */
    private string $scope = '';

    /** The visited function's late-static-binding suffix (`__lsbC`), or ''. */
    private string $lsb = '';

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [InferTypes::NAME]; }

    public function run(Module $module): Module
    {
        $this->overloads = [];
        $this->claimed = [];
        foreach ($module->functions as $fn) {
            if ($fn->claimParams !== []) { $this->claimed[$fn->name] = $fn; }
            if ($fn->overloadOf === '') { continue; }
            $this->overloads[$fn->overloadOf][] = $fn;
        }
        $this->classes = $module->classes;
        $this->privates = $this->shadowedPrivates();
        if ($this->overloads !== [] || $this->claimed !== [] || $this->privates !== []) {
            foreach ($module->functions as $fn) {
                // The canonical body and the overloads themselves call each
                // other by name on purpose; leave their calls as written. An
                // erased thunk checks its claimed args itself.
                if ($fn->overloadOf !== '' || isset($this->overloads[$fn->name])) { continue; }
                if (\str_ends_with($fn->name, '$erased')) { continue; }
                $cut = (int)\strpos($fn->name, '__');
                $this->scope = $cut > 0 ? \substr($fn->name, 0, $cut) : '';
                $p = \strpos($fn->name, '__lsb');
                $this->lsb = $p === false ? '' : \substr($fn->name, $p);
                $this->visit($fn->body);
            }
        }
        $this->overloads = [];
        $this->claimed = [];
        $this->classes = [];
        $this->privates = [];
        $module->markPassApplied(self::NAME);
        return $module;
    }

    private function visit(Node $n): void
    {
        if ($n->kind === Node::KIND_CALL) { $this->resolve($n); }
        if ($n->kind === Node::KIND_METHOD_CALL) { $this->resolveClaim($n); }
        if ($n->kind === Node::KIND_NEW_OBJ) { $this->checkClaimedNew($n); }
        foreach (Walk::children($n) as $c) { $this->visit($c); }
    }

    private function resolveClaim(MethodCall_ $mc): void
    {
        $route = self::claimRoute($mc, $this->claimed, $this->classes);
        if ($route === '') { $route = $this->privateRoute($mc); }
        if ($route !== '') { $mc->direct = $route; }
    }

    /**
     * A call from class S on an object that is an S, where S declares the method private, runs S's method whatever the
     * object's class declares under that name: it is bound here, not dispatched.
     */
    private function privateRoute(MethodCall_ $mc): string
    {
        $fn = $this->scope . '__' . $mc->method;
        if (!isset($this->privates[$fn]) || $mc->object->type->kind !== Type::KIND_OBJ) { return ''; }
        $c = $mc->object->type->class ?? '';
        for ($g = 0; $g < 64 && $c !== '' && $c !== $this->scope; $g = $g + 1) {
            $c = isset($this->classes[$c]) ? $this->classes[$c]->parent : '';
        }
        if ($c === '') { return ''; }
        return isset($this->privates[$fn . $this->lsb]) ? $fn . $this->lsb : $fn;
    }

    /**
     * `S__m` (and its late-static-binding copies) for each private instance method `m` of S that a subclass declares too.
     *
     * @return array<string, true>
     */
    private function shadowedPrivates(): array
    {
        $out = [];
        foreach ($this->classes as $cd) {
            foreach ($cd->methodMeta as $name => $mm) {
                if ($mm->declaringClass !== $cd->name) { continue; }
                $c = $cd->parent;
                for ($g = 0; $g < 64 && $c !== '' && isset($this->classes[$c]); $g = $g + 1) {
                    $m = $this->classes[$c]->methodMeta[$name] ?? null;
                    if ($m !== null && $m->declaringClass === $c && $m->visibility === 'private' && !$m->isStatic) { $out[$c . '__' . $m->name] = true; }
                    $c = $this->classes[$c]->parent;
                }
            }
        }
        return $out;
    }

    /**
     * `new Box(5)` bound `Box<string>`: the specialization's constructor takes a
     * raw string, and no erased body can build the object, so an argument that
     * provably does not fit the binding's claim throws instead of being converted.
     * An argument of erased type is not provable here and keeps its coercion.
     */
    private function checkClaimedNew(\Compile\Mir\NewObj $no): void
    {
        $fn = self::claimedMethod($no->class, '__construct', $this->claimed, $this->classes);
        if ($fn === null) { return; }
        foreach ($fn->claimParams as $i => $ct) {
            $a = $no->args[$i - 1] ?? null;
            if ($a === null || $a->kind === Node::KIND_SPREAD || !self::claimMisfits($a->type, $ct, $this->classes)) { continue; }
            $origin = ($this->classes[$no->class]->originClass ?? '') ?: $no->class;
            $msg = 'Argument #' . (string)$i . ' ($' . $fn->params[$i]->name . ') of ' . $origin . '::__construct() does not fit the type its binding claims';
            $no->args[$i - 1] = new \Compile\Mir\Throw_(new \Compile\Mir\NewObj('TypeError', [
                new \Compile\Mir\StringConst($msg, Type::string_()),
            ], Type::obj('TypeError')), $ct);
        }
    }

    /**
     * `$given` is a concrete type that is certainly not what a `$want` claim holds.
     * @param array<string, \Compile\Mir\ClassDef> $classes
     */
    private static function claimMisfits(Type $given, Type $want, array $classes): bool
    {
        $gk = $given->kind;
        if ($gk === Type::KIND_CELL || $gk === Type::KIND_UNKNOWN || $gk === Type::KIND_UNION
            || $gk === Type::KIND_TYPEVAR) {
            return false;
        }
        return !self::claimFits($given, $want, $classes);
    }

    /**
     * A reified receiver (`Map<string,int>` → `Map__of__string__int`) runs its
     * spec method only when every argument provably fits what the binding
     * claimed for an erased param; otherwise the erased thunk checks it at run
     * time and throws a TypeError on a misfit — the claim never converts or
     * reinterprets. Returns that thunk, or '' for ordinary dispatch. Shared with EmitLlvm, which
     * builds `$x[...]` / `__invoke` method calls after this pass has run.
     *
     * @param array<string, FunctionDef> $claimed spec method name → its def, each with claimed params
     * @param array<string, \Compile\Mir\ClassDef> $classes
     */
    public static function claimRoute(MethodCall_ $mc, array $claimed, array $classes): string
    {
        if ($claimed === []) { return ''; }
        $t = $mc->object->type;
        if ($t->kind !== Type::KIND_OBJ) { return ''; }
        $fn = self::claimedMethod($t->class ?? '', $mc->method, $claimed, $classes);
        if ($fn === null) { return ''; }
        foreach ($fn->claimParams as $i => $ct) {
            // An omitted arg takes the default, which must fit the claim too.
            $a = $mc->args[$i - 1] ?? $fn->params[$i]->default;
            if ($a === null || $a->kind === Node::KIND_SPREAD || !self::claimFits($a->type, $ct, $classes)) {
                return $fn->claimOrigin;
            }
        }
        return '';
    }

    /**
     * The claimed spec method `$cls` resolves for `$method`, walking its parents.
     *
     * @param array<string, FunctionDef> $claimed
     * @param array<string, \Compile\Mir\ClassDef> $classes
     */
    private static function claimedMethod(string $cls, string $method, array $claimed, array $classes): ?FunctionDef
    {
        $guard = 0;
        while ($cls !== '' && $guard < 32) {
            $guard = $guard + 1;
            $fn = $claimed[$cls . '__' . $method] ?? null;
            if ($fn !== null) { return $fn; }
            $cd = $classes[$cls] ?? null;
            if ($cd === null || isset($cd->methodNames[$method])) { return null; }
            $cls = $cd->parent;
        }
        return null;
    }

    /** @param array<string, \Compile\Mir\ClassDef> $classes */
    private static function claimFits(Type $given, Type $want, array $classes): bool
    {
        if ($want->kind !== Type::KIND_OBJ) { return self::argFits($given, $want); }
        if ($given->kind !== Type::KIND_OBJ) { return false; }
        $c = $given->class ?? '';
        $w = $want->class ?? '';
        $guard = 0;
        while ($c !== '' && $guard < 32) {
            $guard = $guard + 1;
            if ($c === $w) { return true; }
            $cd = $classes[$c] ?? null;
            if ($cd === null) { return false; }
            $c = $cd->parent;
        }
        return false;
    }

    private function resolve(Call $call): void
    {
        $cands = $this->overloads[$call->function] ?? null;
        if ($cands === null) { return; }
        // The MOST SPECIFIC fitting overload: the one that pins the most
        // parameters to a concrete type. A list-taking helper whose params are
        // `array|string` fits a three-string call too, and must not shadow the
        // all-string body. Ties keep declaration order.
        $best = null;
        $bestScore = -1;
        foreach ($cands as $ov) {
            if (!$this->fits($call->args, $ov->params)) { continue; }
            $score = $this->specificity($ov->params);
            if ($score > $bestScore) { $best = $ov; $bestScore = $score; }
        }
        if ($best === null) { return; }
        $call->function = $best->name;
        $call->type = $best->returnType;
    }

    /** @param Param[] $params */
    private function specificity(array $params): int
    {
        $n = 0;
        foreach ($params as $p) {
            $k = $p->type->kind;
            if ($k !== Type::KIND_CELL && $k !== Type::KIND_UNKNOWN) { $n = $n + 1; }
        }
        return $n;
    }

    /**
     * @param Node[]  $args
     * @param Param[] $params
     */
    private function fits(array $args, array $params): bool
    {
        $argc = \count($args);
        if ($argc > \count($params)) { return false; }
        foreach ($params as $i => $p) {
            if ($p->variadic) { return false; }
            if ($i >= $argc) {
                if ($p->default === null) { return false; }
                continue;
            }
            $a = $args[$i];
            if ($a->kind === Node::KIND_SPREAD) { return false; }
            if (!self::argFits($a->type, $p->type)) { return false; }
        }
        return true;
    }

    /** `$given` is concrete and is exactly what a `$want` parameter holds. */
    private static function argFits(Type $given, Type $want): bool
    {
        $wk = $want->kind;
        if ($wk === Type::KIND_CELL || $wk === Type::KIND_UNKNOWN) { return true; }
        $gk = $given->kind;
        if ($gk === Type::KIND_CELL || $gk === Type::KIND_UNKNOWN || $gk === Type::KIND_UNION
            || $gk === Type::KIND_TYPEVAR) {
            return false;
        }
        if ($wk !== $gk) { return false; }
        if ($wk === Type::KIND_OBJ) { return ($given->class ?? '') === ($want->class ?? ''); }
        if ($wk !== Type::KIND_ARRAY) { return true; }
        // An array parameter whose elements the overload does not constrain
        // takes any array; a typed one wants the same element kind.
        $we = $want->element;
        if ($we === null || $we->kind === Type::KIND_CELL || $we->kind === Type::KIND_UNKNOWN) { return true; }
        $ge = $given->element;
        return $ge !== null && $ge->kind === $we->kind;
    }
}
