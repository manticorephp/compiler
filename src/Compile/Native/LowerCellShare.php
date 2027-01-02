<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\DynProp_;
use Compile\Mir\FunctionDef;
use Compile\Mir\IntConst;
use Compile\Mir\Foreach_;
use Compile\Mir\Isset_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Spread_;
use Compile\Mir\Node;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Param;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\Type;
use Compile\Mir\Unset_;

/**
 * Out-of-line class switches for member access on a cell receiver (class-tables.md phase 3, stdlib.md §83). The inline
 * switch of {@see LowerCellObjects} holds one arm per group of classes at EVERY site; here an operation whose arms need
 * nothing of the site but its operands is cut into one helper per (operation, member, operand types, scope) of the whole
 * program, lowered once from the same code (the helper's body is the original node over its parameters, the object test of
 * an ArrayAccess fork stays at the site), and a site becomes a call: a site no longer depends on the program's class set.
 * The helper answers an OWNED cell (the site holds it, {@see holdCellResult}); an exception it raises or lets through is the
 * site's: a trace hop whose caller-written entry is renamed by the call it makes, an internal body for the caller's pad.
 * The names are hashes of the key (the shared-generics rule: no counters), the demand comes from a MIR scan before the
 * lowering workers fork, a site whose helper does not exist keeps the inline switch.
 * Kinds: `g` / `x` an ArrayAccess object's offsetGet / offsetExists over an offset type; `r` a property read (quiet under
 * `??` / isset), `i` isset and `u` unset of a property.
 */
trait LowerCellShare
{
    /** @var array<string, CellHelperSpec> helper name → [kind, property, quiet, offset type, the function it was first wanted by] */
    private static array $cellHelpers = [];

    /** @var array<string, CellHelperSpec> the demand {@see cellShareScan} collects during {@see outlineDynStores}'s walk */
    private static array $cellWant = [];

    /** @var array<string, bool> a property name some class declares non-public (a helper of it is per scope) */
    private static array $cellNonPublic = [];

    /** A dynamic-name receiver typed with more concrete descendants than this reads through the shared helper, as a cell receiver does. */
    private const DYN_WIDE_CLASSES = 8;

    /** @var array<string, int> class → the concrete classes that are it or extend it (parent chain; an interface has none here) */
    private static array $descCount = [];

    /** A dynamic-name receiver of type `$t`: an object cell, or an object of a class whose inline switch would hold an arm per descendant and name. */
    private static function dynWide(Type $t): bool
    {
        $k = self::kind($t);
        if ($k === 'c') {
            return true;
        }
        if ($k !== 'o') {
            return false;
        }
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        return !isset(self::$descCount[$c]) || self::$descCount[$c] > self::DYN_WIDE_CLASSES;
    }

    /** @var array<string, int> a property name → the concrete classes declaring it (a cell read of it has an arm per class) */
    private static array $propClasses = [];

    /** @var array<int, bool> `spl_object_id` of a property read under `??` / isset: lowered quietly */
    private static array $cellQuiet = [];

    /** @var array<int, string> `spl_object_id` of a property node that is an isset (`i`) or unset (`u`) target, not a read */
    private static array $cellProbe = [];

    /** @var array<string, int> lowercased method name → the most required arguments of any method of that name */
    private static array $cellMeth = [];

    /** @var array<string, int> lowercased method name → the first argument position some method of that name takes by reference or variadically: a site passing more arguments keeps the inline switch (a helper would pass a copy) */
    private static array $cellMethRef = [];

    /** @var array<string, bool> a lowercased method name some class declares non-public (a helper of it is per scope) */
    private static array $cellNonPublicM = [];

    /** @var list<MethodCall_> the five Iterator protocol calls a cell `foreach` makes through shared method helpers ({@see cellIterCalls}) */
    private static array $iterCalls = [];

    /** Lowering a cell helper's body: its parameter is already an object cell, and its arms stay inline. */
    private bool $inCellHelper = false;

    /** Lowering a method lookup helper (`k`): the arms only raise php's Error for an undefined / inaccessible method. */
    private bool $cellCheck = false;

    /**
     * @param array<string, mixed> $classes
     * @param \Compile\Mir\FunctionDef[] $fns
     */
    private static function cellShareBegin(array $classes, array $fns = []): void
    {
        self::$cellMeth = [];
        self::$cellMethRef = [];
        self::$cellNonPublicM = [];
        self::$descCount = [];
        foreach ($classes as $cd) {
            if ($cd->isAbstract) {
                continue;
            }
            for ($p = $cd; $p !== null; $p = $p->parent !== '' ? ($classes[$p->parent] ?? null) : null) {
                self::$descCount[$p->name] = (self::$descCount[$p->name] ?? 0) + 1;
            }
        }
        foreach ($classes as $cd) {
            foreach ($cd->methodMeta as $mm) {
                $l = \strtolower($mm->name);
                $ref = \PHP_INT_MAX;
                foreach ($mm->params as $j => $pm) {
                    if ($pm->byRef || $pm->variadic) {
                        $ref = \min($ref, $j);
                    }
                }
                self::cellMethNote($l, $mm->requiredParams(), $ref);
                if ($mm->visibility !== 'public') {
                    self::$cellNonPublicM[$l] = true;
                }
            }
        }
        // (a body whose name ends in a method's: the by-reference / variadic ones and the required count, whatever meta says)
        foreach ($fns as $fd) {
            $ref = \PHP_INT_MAX;
            $req = 0;
            $open = true;
            $off = ($fd->params[0]->name ?? '') === 'this' ? 1 : 0;
            foreach ($fd->params as $i => $pp) {
                if ($pp->byRef || $pp->variadic) {
                    $ref = \min($ref, \max(0, $i - $off));
                }
                if ($open && $pp->default === null && !$pp->variadic) {
                    $req = $i;
                } else {
                    $open = false;
                }
            }
            if ($ref === \PHP_INT_MAX && $req <= 0) {
                continue;
            }
            $nm = $fd->name;
            for ($i = \strpos($nm, '__'); $i !== false; $i = \strpos($nm, '__', $i + 1)) {
                self::cellMethNote(\strtolower(\substr($nm, $i + 2)), $req, $ref);
            }
        }
        self::$cellWant = [];
        self::$cellQuiet = [];
        self::$cellProbe = [];
        self::$cellNonPublic = [];
        self::$propClasses = [];
        self::$npDecl = [];
        self::$npAnc = [];
        self::$parentOf = [];
        foreach ($classes as $cn => $cd) {
            if ($cd->parent !== '') {
                self::$parentOf[(string)$cn] = $cd->parent;
            }
        }
        foreach ($classes as $cn => $cd) {
            if (!$cd->isAbstract) {
                foreach ($cd->propertyMeta as $meta) {
                    self::$propClasses[$meta->name] = (self::$propClasses[$meta->name] ?? 0) + 1;
                }
            }
            foreach ($cd->propertyMeta as $slot => $meta) {
                if ($meta->visibility !== 'public') {
                    self::$cellNonPublic[(string)$slot] = true;
                    self::$cellNonPublic[$meta->name] = true;
                    $d = $meta->declaringClass !== '' ? $meta->declaringClass : (string)$cn;
                    foreach (['', (string)$slot, $meta->name] as $p) {
                        self::$npDecl[$p][$d] = true;
                        for ($k = $d; $k !== '' && !isset(self::$npAnc[$p][$k]); $k = self::$parentOf[$k] ?? '') {
                            self::$npAnc[$p][$k] = true;
                        }
                    }
                }
            }
        }
    }

    /** @var array<string, array<string, bool>> property name ('' any) → the classes declaring it non-public */
    private static array $npDecl = [];
    /** @var array<string, array<string, bool>> property name ('' any) → those classes and their ancestors */
    private static array $npAnc = [];
    /** @var array<string, string> class → parent */
    private static array $parentOf = [];

    /**
     * The scope key of a shared property read / isset helper (`$prop` null: a dynamic name): a method scope `m:C` whose class
     * can see no non-public property of that name — C neither declares one, nor extends or is extended by a class that
     * does ({@see visibleFrom}) — reads it as global code does, so it shares the global helper (''). A read's errors do
     * not name the scope; an unset's readonly errors do (it keeps its scope).
     */
    private static function readScopeKey(string $scope, ?string $prop): string
    {
        $p = $prop ?? '';
        if (!isset(self::$npDecl[$p])) {
            return '';
        }
        if (!\str_starts_with($scope, 'm:') || \str_contains(\substr($scope, 2), ':')) {
            return $scope;
        }
        $cls = \substr($scope, 2);
        if (isset(self::$npAnc[$p][$cls])) {
            return $scope;
        }
        for ($k = $cls; $k !== ''; $k = self::$parentOf[$k] ?? '') {
            if (isset(self::$npDecl[$p][$k])) {
                return $scope;
            }
        }
        return '';
    }

    /**
     * Record the cell-share demand of node `$n` (of function `$fd`, scope `$scope` / name stem `$pre` from
     * {@see dynScope}) into {@see $cellWant}: the ArrayAccess object arm of an element read / isset / `??` over a cell base,
     * and the property reads / isset / unset over a cell receiver.
     */
    private static function cellShareScan(Node $n, FunctionDef $fd, string $scope, string $pre): void
    {
        if ($n instanceof NullCoalesce_) {
            self::cellQuietChain($n->left);
        } elseif ($n instanceof Isset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof PropertyAccess_ || $t instanceof DynProp_) {
                    self::$cellProbe[MirFixups::note($t)] = 'i';
                    self::cellQuietChain($t->object);
                } elseif ($t instanceof ArrayAccess_) {
                    self::cellQuietChain($t->array);
                }
            }
        }
        if ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof PropertyAccess_ || $t instanceof DynProp_) {
                    self::$cellProbe[MirFixups::note($t)] = 'u';
                } elseif ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'c') {
                    $ix = IntConst::asWritten($t->index);
                    if ($ix->kind !== Node::KIND_NULL_CONST && self::kind($ix->type) !== '') {
                        self::$cellWant[self::cellHelperName('n', '', false, $ix->type, '')] = new CellHelperSpec('n', '', false, $ix->type, $fd->name, null);
                    }
                }
            }
        }
        if ($n instanceof ArrayAccess_ && self::kind($n->array->type) === 'c') {
            $ix = IntConst::asWritten($n->index);
            if ($ix->kind !== Node::KIND_NULL_CONST && self::kind($ix->type) !== '') {
                foreach (['g', 'x'] as $k) {
                    self::$cellWant[self::cellHelperName($k, '', false, $ix->type, '')] = new CellHelperSpec($k, '', false, $ix->type, $fd->name, null);
                }
            }
            return;
        }
        if ($n instanceof Call && ($n->function === 'count' || $n->function === 'sizeof') && \count($n->args) === 1 && self::kind($n->args[0]->type) === 'c') {
            self::$cellWant[self::cellHelperName('c', 'count', false, null, '')] = new CellHelperSpec('c', 'count', false, null, $fd->name, null);
            return;
        }
        if ($n instanceof StoreElement && self::kind($n->array->type) === 'c') {
            $ix = IntConst::asWritten($n->index);
            $it = $ix->kind === Node::KIND_NULL_CONST ? null : $ix->type;
            if ($it === null || self::kind($it) !== '') {
                foreach ([Type::cell(), $n->value->type] as $vt) {
                    if (self::kind($vt) !== '') {
                        self::$cellWant[self::cellHelperName('o', $vt->toString(), false, $it, '')] = new CellHelperSpec('o', '', false, $it, $fd->name, $vt);
                    }
                }
            }
            return;
        }
        if ($n instanceof Foreach_ && $scope !== '' && !$n->byRef && $n->iterClass === '' && self::kind($n->array->type) === 'c') {
            // (the Iterator protocol of the one loop body: {@see LowerCellObjects::cellForeachObj})
            foreach (self::cellIterCalls() as $mc) {
                $hs = self::cellMethodHelpers($mc, $scope, $pre, $fd->name);
                if ($hs !== null) {
                    self::$cellWant[$hs[0]] = $hs[2];
                }
            }
            return;
        }
        $rbm = $n instanceof MethodCall_ && $n->object instanceof LoadLocal && $n->object->name === 'this' && isset(self::$rebound[$fd->name]);
        if ($n instanceof MethodCall_ && $scope !== '' && (self::kind($n->object->type) === 'c' || $rbm)) {
            // (`$this->m()` of a rebound closure too: its own helper, whose `$this` is the bound object, every member visible;
            // inline, every class's arm re-lowered the arguments, and a nested call multiplied them: Connection::select's
            // closure exceeded the block limit)
            $hs = self::cellMethodHelpers($n, $scope, $pre, $fd->name, $rbm);
            if ($hs !== null) {
                self::$cellWant[$hs[0]] = $hs[2];
                if ($hs[1] !== '') {
                    self::$cellWant[$hs[1]] = $hs[3];
                }
            }
            return;
        }
        // (a rebound closure's `$this->$k`: the bound object's class is known at run time only, so its helper is the bound
        // scope's, which sees every member)
        if ($n instanceof DynProp_ && $scope !== '' && self::kind($n->name->type) !== ''
            && (self::dynWide($n->object->type) || ($n->object instanceof LoadLocal && $n->object->name === 'this' && isset(self::$rebound[$fd->name])))) {
            $k = self::$cellProbe[\spl_object_id($n)] ?? 'R';
            if ($k !== 'u') {
                $q = $k === 'R' && isset(self::$cellQuiet[\spl_object_id($n)]);
                $key = self::readScopeKey($scope, null);
                $stem = $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell';
                $k = $k === 'i' ? 'D' : 'R';
                self::$cellWant[self::cellHelperName($k, '', $q, Type::string_(), $key, $stem)] = new CellHelperSpec($k, '', $q, Type::string_(), $fd->name, null);
            }
            return;
        }
        if (!($n instanceof PropertyAccess_) || $scope === '') {
            return;
        }
        $rb = $n->object instanceof LoadLocal && $n->object->name === 'this' && isset(self::$rebound[$fd->name]);
        if (self::kind($n->object->type) !== 'c' && !$rb) {
            return;
        }
        $k = self::$cellProbe[\spl_object_id($n)] ?? 'r';
        $key = $k === 'u' ? (isset(self::$cellNonPublic[$n->property]) ? $scope : '') : self::readScopeKey($scope, $n->property);
        $stem = $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell';
        if ($k === 'r') {
            // a read keeps its inline switch while few classes declare the name: the owned result a helper hands back is a
            // frame-held slot, which a fiber abandoned while suspended never drops (leak_fiber), where the inline string
            // read is a borrow. A wide name (an arm per class at every site) reads through the helper, quiet or not.
            if ((self::$propClasses[$n->property] ?? 0) > self::DYN_WIDE_CLASSES) {
                foreach ([false, true] as $q) {
                    self::$cellWant[self::cellHelperName('r', $n->property, $q, null, $key . ($rb ? '|this' : ''), $stem)] = new CellHelperSpec('r', $n->property, $q, null, $fd->name, null, [], null, -1, false, $rb);
                }
            }
            return;
        }
        if ($rb) {
            return;
        }
        $q = false;
        self::$cellWant[self::cellHelperName($k, $n->property, $q, null, $key, $stem)] = new CellHelperSpec($k, $n->property, $q, null, $fd->name, null);
    }

    private static function cellMethNote(string $l, int $req, int $ref): void
    {
        $old = self::$cellMeth[$l] ?? 0;
        self::$cellMeth[$l] = $req > $old ? $req : $old;
        if ($ref < (self::$cellMethRef[$l] ?? \PHP_INT_MAX)) {
            self::$cellMethRef[$l] = $ref;
        }
    }

    /**
     * Can the method call `$n` on a cell receiver go through a shared helper: 0 no, 1 yes (the arguments only read, so the
     * helper may take them before php finds the method), 2 yes after a lookup helper has found the method (the arguments run
     * after php's lookup, which raises for an undefined / inaccessible method before any argument runs).
     */
    private static function cellMethodMode(MethodCall_ $n): int
    {
        $l = \strtolower($n->method);
        if (($l === 'bindto' || $l === 'call') && !isset(self::$cellMeth[$l])) {
            // Closure's own ({@see isClosureBind}), lowered at the site
            return 0;
        }
        $need = self::$cellMeth[$l] ?? 0;
        $why = \getenv('NBE_SHARE_WHY') === '1';
        $ref = self::$cellMethRef[\strtolower($n->method)] ?? \PHP_INT_MAX;
        if (\count($n->args) > $ref) {
            if ($why) {
                \fwrite(\STDERR, 'share-skip ' . $n->method . (' argc ' . (string)\count($n->args) . ' reaches a by-ref/variadic parameter at ' . (string)$ref) . "\n");
            }
            return 0;
        }
        $mode = 1;
        foreach ($n->args as $a) {
            if ($a instanceof Spread_ || self::kind($a->type) === '') {
                if ($why) {
                    \fwrite(\STDERR, 'share-skip ' . $n->method . ($a instanceof Spread_ ? ' spread arg' : ' untyped arg ' . $a->kind) . "\n");
                }
                return 0;
            }
            if (!self::dupSafeArg($a)) {
                $mode = 2;
            }
        }
        return $mode;
    }

    /**
     * Does the site pass fewer arguments than some method of that name requires: its helper takes the site's " in FILE on line N" as a
     * last parameter, for the ArgumentCountError an arm of such a class raises ({@see LowerCellObjects::cellRecvArgs}).
     */
    private static function cellMethShort(MethodCall_ $n): bool
    {
        return \count($n->args) < (self::$cellMeth[\strtolower($n->method)] ?? 0);
    }

    /** The result type a method-call helper answers for a site of type `$t`: a cell for any boxed class, void for none. */
    private static function cellMethodResult(Type $t): Type
    {
        $k = self::kind($t);
        return $k === '' ? Type::void() : ($k === 'c' ? Type::cell() : $t);
    }

    /**
     * The helpers of method call `$n` (scope `$scope` / name stem `$pre` of its function): [call, lookup] names, the lookup one
     * '' when the arguments only read.
     * @return array{0: string, 1: string, 2: CellHelperSpec, 3: CellHelperSpec}|null
     */
    private static function cellMethodHelpers(MethodCall_ $n, string $scope, string $pre, string $owner, bool $rb = false): ?array
    {
        $mode = self::cellMethodMode($n);
        if ($mode === 0) {
            return null;
        }
        $l = \strtolower($n->method);
        // the method-name table serves the name (docs/design/native/name-tables.md): one helper for every scope, the scope
        // a run-time operand; php's ArgumentCountError is the thunk's
        $tab = !$rb && (self::$cellTabMemo[$l] ?? false) && !\str_contains($scope, ':r') && !\str_contains($scope, ':u');
        $key = isset(self::$cellNonPublicM[$l]) && !$tab ? $scope : '';
        $stem = $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell';
        $args = [];
        foreach ($n->args as $a) {
            $args[] = $a->type;
        }
        // (a rebound `$this->m()` site asks a cell, or nothing: {@see reboundCall})
        $res = self::cellMethodResult($rb && self::kind($n->type) !== '' ? Type::cell() : $n->type);
        $short = !$tab && self::cellMethShort($n);
        $sig = $n->method . '|' . \implode(',', \array_map(static fn(Type $t): string => $t->toString(), $args)) . '|' . $res->toString() . '|' . (string)$n->srcArgc . ($short ? '|short' : '') . ($tab ? '|tab' : '');
        $tk = $key . ($rb ? '|this' : '') . ($tab ? '|tab' : '');
        $hm = self::cellHelperName('m', $sig, false, null, $tk, $stem);
        $hk = $mode === 2 ? self::cellHelperName('k', $n->method, false, null, $tk, $stem) : '';
        return [$hm, $hk, new CellHelperSpec('m', $n->method, false, null, $owner, null, $args, $res, $n->srcArgc, $short, $rb, $tab),
            new CellHelperSpec('k', $n->method, false, null, $owner, null, [], null, -1, false, $rb, $tab)];
    }

    /**
     * `rewind` / `valid` / `current` / `key` / `next` over a cell receiver, as the loop body of a cell `foreach` calls them:
     * one shared method helper each (a cell answers, as the arms box any class's result).
     * @return list<MethodCall_>
     */
    private static function cellIterCalls(): array
    {
        if (self::$iterCalls === []) {
            foreach (['rewind' => Type::void(), 'valid' => Type::cell(), 'current' => Type::cell(), 'key' => Type::cell(), 'next' => Type::void()] as $m => $t) {
                self::$iterCalls[] = new MethodCall_(new LoadLocal('o', Type::cell()), (string)$m, [], $t);
            }
        }
        return self::$iterCalls;
    }

    /** Mark the property reads of a `??` left / isset target chain: they are lowered with {@see $quietProp}. */
    private static function cellQuietChain(Node $n): void
    {
        while ($n instanceof PropertyAccess_ || $n instanceof ArrayAccess_ || $n instanceof DynProp_) {
            self::$cellQuiet[MirFixups::note($n)] = true;
            $n = $n instanceof ArrayAccess_ ? $n->array : $n->object;
        }
    }

    private static function cellHelperName(string $k, string $prop, bool $quiet, ?Type $ix, string $scope, string $stem = '__cell'): string
    {
        return $stem . ($k === 'g' || $k === 'x' || $k === 'n' || $k === 'o' ? 'aa' : ($k === 'c' ? 'mc' : ($k === 'm' || $k === 'k' ? 'mm' : 'p'))) . '_' . $k . ($quiet ? 'q' : '') . '_'
            . \substr(\md5($prop . '|' . ($ix === null ? '' : $ix->toString()) . '|' . $scope), 0, 12);
    }

    /**
     * Build the helpers {@see $cellWant} asks for; they ride with the user functions.
     * @param FunctionDef[] $fns
     * @return FunctionDef[]
     */
    private static function cellShareBuild(array $fns): array
    {
        self::$cellHelpers = [];
        $want = self::$cellWant;
        \ksort($want);
        foreach ($want as $h => $sp) {
            $k = $sp->kind;
            $t = $sp->ix;
            $cell = Type::cell();
            $p = [new Param($sp->thisRecv ? 'this' : 'o', $cell)];
            if ($t !== null) {
                $p[] = new Param('x', $t);
            }
            if ($k === 'o') {
                $p[] = new Param('v', $sp->value ?? $cell);
            }
            foreach ($p as $pp) {
                $pp->nullHinted = true;
            }
            if ($k === 'm' || $k === 'k') {
                $la = [];
                $p = [new Param($sp->thisRecv ? 'this' : 'o', $cell)];
                foreach ($sp->args as $i => $at) {
                    $p[] = new Param('a' . (string)$i, $at);
                    $la[] = new LoadLocal('a' . (string)$i, $at);
                }
                if ($sp->short) {
                    $p[] = new Param('__at', Type::string_());
                }
                if ($sp->tab) {
                    // the calling scope: its class id (0 global, -1 every member visible) and name ({@see LowerCellObjects::cellTabCall})
                    $p[] = new Param('__scope', Type::int_());
                    $p[] = new Param('__sname', Type::string_());
                    if ($k === 'm') {
                        // the site's record for the thunk's ArgumentCountError text ({@see dynSite})
                        $p[] = new Param('__site', Type::int_());
                    }
                }
                foreach ($p as $pp) {
                    $pp->nullHinted = true;
                }
                $rt = $k === 'k' ? Type::void() : ($sp->result ?? Type::void());
                $mc = new MethodCall_(new LoadLocal($sp->thisRecv ? 'this' : 'o', $cell), $sp->prop, $la, $k === 'k' ? Type::void() : $rt);
                $mc->srcArgc = $sp->srcArgc;
                $fns[] = new FunctionDef($h, $p, $rt, new Block([$rt->kind === Type::KIND_VOID ? $mc : new Return_($mc, Type::void())], Type::void()));
                self::cellRegister($h, $sp);
                continue;
            }
            if ($k === 'c') {
                $cn = new Call('count', [new LoadLocal('o', $cell)], Type::int_());
                $fns[] = new FunctionDef($h, $p, Type::int_(), new Block([new Return_($cn, Type::void())], Type::void()));
                self::cellRegister($h, $sp);
                continue;
            }
            if ($k === 'o') {
                $st = new StoreElement(new LoadLocal('o', $cell), $t === null ? new \Compile\Mir\NullConst(Type::null_()) : new LoadLocal('x', $t), new LoadLocal('v', $sp->value ?? $cell), Type::void());
                $hd = new FunctionDef($h, $p, Type::void(), new Block([$st], Type::void()));
                $fns[] = $hd;
                self::cellRegister($h, $sp);
                continue;
            }
            if ($k === 'R' || $k === 'D') {
                $a = new DynProp_(new LoadLocal('o', $cell), new LoadLocal('x', $t), $cell);
                $rt = $k === 'R' ? $cell : Type::bool_();
                $hd = new FunctionDef($h, $p, $rt, new Block([new Return_($k === 'R' ? $a : new Isset_([$a], Type::bool_()), Type::void())], Type::void()));
                $fns[] = $hd;
                self::cellRegister($h, $sp);
                continue;
            }
            if ($t !== null) {
                $a = new ArrayAccess_(new LoadLocal('o', $cell), new LoadLocal('x', $t), $cell);
            } else {
                $a = new PropertyAccess_(new LoadLocal($sp->thisRecv ? 'this' : 'o', $cell), $sp->prop, $cell);
            }
            if ($k === 'u' || $k === 'n') {
                $body = new Unset_([$a], Type::void());
                $rt = Type::void();
            } else {
                $rt = $k === 'g' || $k === 'r' ? $cell : Type::bool_();
                $body = new Return_($k === 'g' || $k === 'r' ? $a : new Isset_([$a], Type::bool_()), Type::void());
            }
            $hd = new FunctionDef($h, $p, $rt, new Block([$body], Type::void()));
            $fns[] = $hd;
            self::cellRegister($h, $sp);
        }
        \Compile\Stats::line('native cell helpers: ' . (string)\count($want));
        return $fns;
    }

    private static function cellRegister(string $h, CellHelperSpec $sp): void
    {
        self::$cellHelpers[$h] = $sp;
        if ($sp->tab) {
            // (shared by every scope: the scope is an operand)
            return;
        }
        // (the scope is the name's prefix; the bind flags are read by name, the key made owners of one scope agree on them)
        if (isset(self::$bound[$sp->owner])) {
            self::$bound[$h] = self::$bound[$sp->owner];
        }
        if (isset(self::$rebound[$sp->owner])) {
            self::$rebound[$h] = self::$rebound[$sp->owner];
        }
        if (isset(self::$unscoped[$sp->owner])) {
            self::$unscoped[$h] = self::$unscoped[$sp->owner];
        }
    }

    /** Can a site of helper kind `$k` run: does any class of the program implement what it calls? */
    private function cellHelperLive(string $k): bool
    {
        if ($k === 'g' || $k === 'x' || $k === 'n' || $k === 'o') {
            return $this->anyClassIs('ArrayAccess');
        }
        return $k === 'm' || $k === 'k' || $k !== 'c' || $this->anyClassIs('Countable');
    }

    /** The helper for kind `$k` the current site calls ('' = lower the switch inline here). */
    private function cellShareFor(string $k, string $prop, bool $quiet, ?Type $ix, bool $thisRecv = false): string
    {
        if ($this->inCellHelper || $this->fd->isPrelude || StdlibSource::owns($this->fn)) {
            return '';
        }
        if ($ix !== null || $k === 'c') {
            $h = self::cellHelperName($k, $k === 'c' ? 'count' : '', false, $ix, '');
        } else {
            [$scope, $pre] = self::dynScope($this->fd, $this->ct->classes);
            if ($scope === '') {
                return '';
            }
            $key = $k === 'u' ? (isset(self::$cellNonPublic[$prop]) ? $scope : '') : self::readScopeKey($scope, $prop);
            $h = self::cellHelperName($k, $prop, $quiet, null, $key . ($thisRecv ? '|this' : ''), $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell');
        }
        return isset($this->callees[$h]) && isset(self::$cellHelpers[$h]) ? $h : '';
    }

    /** The helper for a dynamic-name read (`R`) / isset (`D`) of a cell receiver at the current site ('' = the inline switch). */
    private function cellShareDyn(string $k, bool $quiet): string
    {
        // (every member visible: a bound closure's helper is its bound scope's, which sees them all)
        if ($this->inCellHelper || ($this->anyVis && !isset(self::$bound[$this->fn])) || $this->fd->isPrelude || StdlibSource::owns($this->fn)) {
            return '';
        }
        [$scope, $pre] = self::dynScope($this->fd, $this->ct->classes);
        if ($scope === '') {
            return '';
        }
        $key = self::readScopeKey($scope, null);
        $h = self::cellHelperName($k, '', $quiet, Type::string_(), $key, $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell');
        return isset($this->callees[$h]) && isset(self::$cellHelpers[$h]) ? $h : '';
    }

    /**
     * The helpers a method call site `$n` goes through: [call, lookup] ('' lookup: none needed), or null (keep the inline switch).
     * @return array{0: string, 1: string}|null
     */
    private function cellShareMeth(MethodCall_ $n): ?array
    {
        // (a rebound closure's `$this->m()` comes with every member visible: {@see reboundCall})
        $rb = $n->object instanceof LoadLocal && $n->object->name === 'this' && isset(self::$rebound[$this->fd->name]);
        if ($this->inCellHelper || ($this->anyVis && !$rb) || $this->fd->isPrelude || (StdlibSource::owns($this->fn) && !\str_starts_with($this->fn, NativeLib::PREFIX))) {
            return null;
        }
        [$scope, $pre] = self::dynScope($this->fd, $this->ct->classes);
        if ($scope === '') {
            return null;
        }
        $hs = self::cellMethodHelpers($n, $scope, $pre, $this->fd->name, $rb);
        if ($hs === null || !isset($this->callees[$hs[0]]) || !isset(self::$cellHelpers[$hs[0]])
            || ($hs[1] !== '' && (!isset($this->callees[$hs[1]]) || !isset(self::$cellHelpers[$hs[1]])))) {
            return null;
        }
        return [$hs[0], $hs[1]];
    }

    /** Do the five Iterator protocol calls of a cell `foreach` have shared helpers here? */
    private function cellIterShared(): bool
    {
        if (NativeLib::$building) {
            return false;
        }
        foreach (self::cellIterCalls() as $mc) {
            if ($this->cellShareMeth($mc) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Protocol method `$m` of the Iterator in `$iter`, through its shared helper: the receiver is a borrowed object cell,
     * `current` / `key` answer an owned cell, `valid` php's truth of its answer, `rewind` / `next` nothing.
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function cellIterCall(string $m, int $iter, array $live): int
    {
        foreach (self::cellIterCalls() as $t) {
            if ($t->method === $m) {
                $mc = new MethodCall_(new LoadLocal($this->bindCellRecv($this->boxPayload($iter, MemoryAbi::CELL_TAG_OBJ)), Type::cell()), $m, [], $t->type);
                $mc->line = $this->curLine;
                $mc->ownLive = $live;
                $r = $this->cellMethodCall($mc);
                if ($m === 'valid') {
                    // (php's truth of whatever `valid()` answers; a bool-typed one is boxed by its arm)
                    $b = $this->call(CellRuntime::TRUTHY, [$r], 'i');
                    $this->cellDrop($r);
                    return $b;
                }
                return $r;
            }
        }
        throw new \LogicException('cellIterCall ' . $m);
    }

    /** The helper for an ArrayAccess method (`offsetGet` / `offsetExists`) over offset `$ix`. */
    private function cellShareAa(string $m, Node $ix): string
    {
        $ix = IntConst::asWritten($ix);
        if ($ix->kind === Node::KIND_NULL_CONST || self::kind($ix->type) === '') {
            return '';
        }
        $k = $m === 'offsetGet' ? 'g' : ($m === 'offsetExists' ? 'x' : ($m === 'offsetUnset' ? 'n' : ''));
        return $k === '' ? '' : $this->cellShareFor($k, '', false, $ix->type);
    }

    /** The helper for `offsetSet` of value type `$vt` at offset `$ix` (null: an append). */
    private function cellShareSet(?Node $ix, Type $vt): string
    {
        if (self::kind($vt) === '') {
            return '';
        }
        $it = null;
        if ($ix !== null) {
            $ix = IntConst::asWritten($ix);
            if ($ix->kind === Node::KIND_NULL_CONST || self::kind($ix->type) === '') {
                return '';
            }
            $it = $ix->type;
        }
        if ($this->inCellHelper || $this->fd->isPrelude || StdlibSource::owns($this->fn)) {
            return '';
        }
        $h = self::cellHelperName('o', $vt->toString(), false, $it, '');
        return isset($this->callees[$h]) && isset(self::$cellHelpers[$h]) ? $h : '';
    }

    /**
     * The call of cell helper `$h` on cell `$c` and the operands `$extra` (the offset, the value): an owned cell (kinds `g`, `r`),
     * a bool (`x`, `i`) or nothing.
     * @param Node[] $extra
     */
    private function cellShareCall(string $h, int $c, int $line, array $extra = []): int
    {
        $k = self::$cellHelpers[$h]->kind;
        $args = [new LoadLocal($this->bindCellRecv($c), Type::cell())];
        foreach ($extra as $e) {
            $args[] = $e;
        }
        if (self::$cellHelpers[$h]->tab) {
            $args = \array_merge($args, $this->cellTabScope());
        }
        $call = new Call($h, $args, $k === 'g' || $k === 'r' || $k === 'R' ? Type::cell() : ($k === 'c' ? Type::int_() : ($k === 'u' || $k === 'n' || $k === 'o' || $k === 'k' ? Type::void() : Type::bool_())));
        $call->line = $line;
        return $this->expr($call);
    }
}
