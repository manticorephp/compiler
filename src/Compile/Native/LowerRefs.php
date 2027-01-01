<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\IncDec;
use Compile\Mir\LoadLocal;
use Compile\Mir\Node;
use Compile\Mir\Param;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;
use Compile\Mir\VecCopyOnAssign;

/**
 * References for {@see Lower} (docs/design/native/references.md): the storage classes of {@see RefPlan}.
 *
 * An A name is `addr` (a vreg pointing at its value word) plus, when it can own its binding, `own` (the box
 * this frame holds a count on, 0 = none; invariant: own ≠ 0 ⇒ addr = own). Every read is a load through
 * `addr`, every store the container-slot store of §4 (retain the new value unless fresh, store, release the
 * old one by {@see \Compile\Mir\Ownership::refSlotDropFlavor}). An S name stays a vreg and is copied into a
 * frame slot (`fslot`) across the one call that takes its address, copied back right after the call and
 * before its exception check. Every exit, normal or exceptional, releases the `own` boxes.
 */
trait LowerRefs
{
    private RefPlan $rp;
    /** @var array<string, string> `__bk` temp → the release of the box it holds ({@see refArg}) */
    private array $bkRel = [];
    /** @var array<string, int> A name → address vreg */
    private array $refAddr = [];
    /** @var array<string, int> a scoped by-ref foreach variable's box vreg, 0 while its address is a plain element ({@see scopedToBox}) */
    private array $scopedBox = [];
    /**
     * What the word before a value-word address is, by address vreg: absent, a box header (or the guard word of a cell
     * frame slot); a vreg, the box the address lies in, 0 while it is a plain slot or element; {@see PLAIN}.
     * @var array<int, int>
     */
    private array $addrBox = [];
    /** {@see $addrBox}: a plain slot, element or frame slot, or a raw-class address whose origin only the caller knows: nothing is read before it. */
    private const PLAIN = -2;
    /** @var array<string, int> owning A name → box vreg (0 = none) */
    private array $refOwn = [];
    /** @var int[] cells a thunk evaluated for omitted defaults: dropped on every exit ({@see LowerClosures::thunkEntry}) */
    private array $thunkOwn = [];
    /** @var array<string, string> frame-boxed name → value class: its box is allocated at the first access that needs one ({@see boxAt}) */
    private array $lazyBox = [];
    /** frame slots in use by the call being lowered (a nested call allocates above) */
    private int $slotTop = 0;
    /**
     * In a generator's body, the frame slots in use that are written already → [vreg holding the same word, its class,
     * a guard word precedes it]: a `yield` in a later argument leaves the native frame, {@see refResume} writes them again.
     * @var array<int, array{int, string, bool}>
     */
    private array $yieldSlots = [];
    /** @var string[] copy-backs owed after the current call: local name */
    private array $postName = [];
    /** @var int[] the frame slot each copies back from */
    private array $postSlot = [];
    /** @var bool[] an element of it was handed out (its buffer is pinned for the call) */
    private array $postElem = [];
    /**
     * A conversion owed after the call (`postName` = ''): the cell slot's address vreg and the param's type; the
     * scratch is `postSlot`. {@see refConvert}
     * @var int[]
     */
    private array $postSrc = [];
    /** @var Type[] */
    private array $postPt = [];
    /** @var int[] a nullable `?array` conversion: vreg of the fresh buffer a null cell went in as (0 when not null; -1 none) */
    private array $postNull = [];

    /** {@see postNull} of an S local that went in converted from an array holding cells below its top level: converted back to its own type. */
    private const CELLS_BACK = -2;

    private function isRef(string $name): bool
    {
        return isset($this->rp->addressed[$name]);
    }

    private function resetRefs(FunctionDef $fd): void
    {
        RefPlan::$dynRef = self::dynRefPos($fd);
        RefPlan::$dynRefClosure = self::dynRefPos($fd, true);
        $this->rp = new RefPlan($fd, $this->calleeOf(...), $this->refTargets(...), \count(self::closureCaps($fd) ?? []));
        $this->refAddr = [];
        $this->scopedBox = [];
        $this->addrBox = [];
        $this->refOwn = [];
        $this->thunkOwn = [];
        $this->lazyBox = [];
        $this->slotTop = 0;
        $this->yieldSlots = [];
        $this->postName = [];
        $this->postSlot = [];
        $this->postElem = [];
        $this->postSrc = [];
        $this->postPt = [];
        $this->postNull = [];
        $this->owes = [];
        $this->postOpt = [];
        $this->paramBoxes = [];
    }

    private function calleeOf(string $name): ?FunctionDef
    {
        return $this->callees[$name] ?? null;
    }

    /**
     * @var array<int, bool> post entries that own a count (a held box or receiver, a temp, a conversion's scratch): a
     * throw edge before {@see refLoadBack} gives them back in its pad ({@see dropOwed})
     */
    private array $owes = [];

    /** Give the frame slots from `$top` up back. */
    private function slotsFree(int $top): void
    {
        $this->slotTop = $top;
        if ($this->yieldSlots !== []) {
            $this->yieldSlots = \array_filter($this->yieldSlots, static fn(int $i): bool => $i < $top, \ARRAY_FILTER_USE_KEY);
        }
    }

    /** Frame slot `$slot` holds the word of vreg `$v`, which follows it until the call ({@see $yieldSlots}); `$v` -1: nothing yet, it is written after the arguments. */
    private function slotHolds(int $slot, int $v, string $k, bool $guard = false): void
    {
        if ($this->genPhase === 1) {
            $this->yieldSlots[$slot] = [$v, $k, $guard];
        }
    }

    /** Before a `yield`: every frame slot in use is one {@see refResume} writes again; any other would be read back as garbage. */
    private function refSuspend(): void
    {
        for ($i = 0; $i < $this->slotTop; $i++) {
            if (!isset($this->yieldSlots[$i]) && !($this->yieldSlots[$i + 1][2] ?? false)) {
                $this->reject('frame slot in use across a yield', '');
            }
        }
    }

    /** A generator resumed inside a call's arguments, in a new native frame: its slots written again. */
    private function refResume(): void
    {
        foreach ($this->yieldSlots as $slot => [$v, $k, $guard]) {
            if ($v < 0) {
                continue;
            }
            $fs = $this->fslot($slot);
            if ($guard) {
                $this->emit(new LirOp('st', -1, [$this->kInt(0), $fs], MemoryAbi::REF_MAGIC_OFFSET));
            }
            $this->emit(new LirOp($k === 'f' ? 'stf' : 'st', -1, [$v, $fs], 0));
        }
    }

    /** One owed copy-back: an S local (`$name`) or a conversion (`$name` = '', {@see refConvert}). */
    private function postPush(string $name, int $slot, bool $elem, int $src = -1, ?Type $pt = null, int $null = -1): void
    {
        $this->postName[] = $name;
        $this->postSlot[] = $slot;
        $this->postElem[] = $elem;
        $this->postSrc[] = $src;
        $this->postPt[] = $pt ?? Type::unknown();
        $this->postNull[] = $null;
        if ($name === '' || $name === self::DYN_BACK || \str_starts_with($name, self::BOX_BACK) || \str_starts_with($name, '__bd') || \str_starts_with($name, '__bk')) {
            $this->owes[\count($this->postName) - 1] = true;
        }
    }

    /** Give back what post entry `$i` owns, writing nothing back. */
    private function dropOwed(int $i): void
    {
        $name = $this->postName[$i];
        if ($name === '') {
            $k = self::kind($this->postPt[$i]);
            if ($k !== 'i' && $k !== 'f') {
                $this->owed($i, fn() => $this->releaseKind($k, $this->ldw($this->fslot($this->postSlot[$i]), 0)));
            }
            return;
        }
        if (\str_starts_with($name, self::BOX_BACK)) {
            $this->call((string)RefRuntime::relFor('cell'), [$this->postSrc[$i]], '');
            return;
        }
        if ($name === self::DYN_BACK) {
            $this->call((string)RefRuntime::relFor('cell'), [$this->postSrc[$i]], '');
            return;
        }
        // (only a default the callee writes has a frame slot)
        $v = $this->postSlot[$i] < 0 ? $this->locals[$name] : $this->ldw($this->fslot($this->postSlot[$i]), 0);
        if (isset($this->bkRel[$name])) {
            $this->call($this->bkRel[$name], [$v], '');
        } else {
            $this->releaseKind($this->localKind[$name], $v);
        }
    }

    /**
     * The bodies a method / static / constructor call can reach (a superset of what {@see methodCall} arms):
     * {@see RefPlan} checks their by-ref parameters. A cell receiver's targets are {@see cellMethodCall}'s.
     * @return FunctionDef[]
     */
    private function refTargets(Node $n): array
    {
        /** @var string[] $fns */
        $fns = [];
        if ($n instanceof \Compile\Mir\NewObj) {
            if (!$n->bare && $this->ct->has($n->class)) {
                $fns[] = $this->ct->methodFn($n->class, '__construct');
            }
        } elseif ($n instanceof \Compile\Mir\MethodCall_) {
            if ($n->direct !== '') {
                $fns[] = $n->direct;
            } elseif (NativeLib::$building) {
                // (what a subclass may declare is php's to refuse: by-reference parameters are inherited)
                $fns[] = self::kind($n->object->type) === 'c' ? '' : $this->ct->methodFn(\ltrim((string)$n->object->type->class, '\\'), $n->method);
            } elseif (self::kind($n->object->type) !== 'c') {
                foreach ($this->ct->concreteOf($n->object->type) ?? [] as $c) {
                    $fns[] = $this->ct->methodFn($c, $n->method);
                }
            } else {
                // a cell receiver: the instantiated classes' methods {@see cellMethodCall} arms
                foreach (self::$newClasses as $c => $_) {
                    if ($this->ct->has((string)$c)) {
                        $fns[] = $this->ct->methodFn((string)$c, $n->method);
                    }
                }
            }
        } elseif ($n instanceof \Compile\Mir\StaticCall_ && $this->ct->has($n->class)) {
            $fns[] = $this->ct->methodFn($n->class, $n->method, $n->staticClass);
        }
        /** @var FunctionDef[] $out */
        $out = [];
        foreach (\array_unique($fns) as $fn) {
            if ($fn !== '' && isset($this->callees[$fn])) {
                $out[] = $this->callees[$fn];
            }
        }
        return $out;
    }

    /**
     * {@see Program::$tref}: the typed properties of `$fns` a reference is taken to (`$r = &$o->p`, `[&$o->p]`,
     * `$o->p = &$x`, a by-ref argument to an untyped / kept parameter), for every class sharing the slot. A transient
     * by-ref argument to a parameter of the slot's class keeps the raw slot (the parameter's type guards the kind).
     * @param FunctionDef[] $fns
     */
    private function trefScan(array $fns): void
    {
        Program::$tref = [];
        Program::$cellRet = [];
        /** @var Node[] $st */
        $st = [];
        foreach ($fns as $fd) {
            $st[] = $fd->body;
            $dyn = self::dynRefPos($fd);
            if ($dyn !== []) {
                // a dynamic call's property argument some target takes by reference: a reference to the slot
                /** @var Node[] $ds */
                $ds = [$fd->body];
                while ($ds !== []) {
                    $n = \array_pop($ds);
                    if ($n instanceof \Compile\Mir\Invoke_) {
                        foreach ($n->args as $i => $a) {
                            if (isset($dyn[$i]) && \count($n->args) >= $dyn[$i] && $a instanceof \Compile\Mir\PropertyAccess_) {
                                $this->trefMark($a);
                                $this->trefMarkErased($a);
                            }
                        }
                    }
                    foreach ($n->children() as $c) {
                        $ds[] = $c;
                    }
                }
            }
            if (!RefPlan::retBox($fd)) {
                continue;
            }
            // `return $o->p` / `return $a[k]` by reference hands out the slot's box (a cell slot)
            /** @var Node[] $rs */
            $rs = [$fd->body];
            while ($rs !== []) {
                $n = \array_pop($rs);
                if ($n instanceof \Compile\Mir\Return_ && $n->value !== null) {
                    $u = self::under($n->value);
                    if ($u instanceof \Compile\Mir\PropertyAccess_ || $u instanceof ArrayAccess_) {
                        Program::$cellRet[$fd->name] = true;
                        $this->trefMark($u);
                        if ($u instanceof \Compile\Mir\PropertyAccess_ && MirFixups::$rebinds && \str_starts_with($fd->name, '__closure_')
                            && $u->object instanceof LoadLocal && $u->object->name === 'this') {
                            // a closure a bind may hand another class's object (`fn &() => $this->p`): every class's `$p`
                            $this->trefMarkErased($u, true);
                        }
                    }
                }
                foreach ($n->children() as $c) {
                    $rs[] = $c;
                }
            }
        }
        $dynBound = false;
        while ($st !== []) {
            $n = \array_pop($st);
            if ($n instanceof \Compile\Mir\RefAddr_) {
                $dynBound = $dynBound || $n->lvalue instanceof \Compile\Mir\DynProp_;
                $this->trefMark($n->lvalue);
            } elseif ($n instanceof \Compile\Mir\RefCell_) {
                $this->trefMark($n->refSource);
            } elseif ($n instanceof \Compile\Mir\StoreProperty && $n->value instanceof \Compile\Mir\RefCell_) {
                $this->trefMark(new \Compile\Mir\PropertyAccess_($n->object, $n->property, $n->type));
            } elseif ($n instanceof Call || $n instanceof \Compile\Mir\MethodCall_ || $n instanceof \Compile\Mir\StaticCall_ || $n instanceof \Compile\Mir\NewObj) {
                $tfds = $n instanceof Call ? (isset($this->callees[$n->function]) ? [$this->callees[$n->function]] : []) : $this->refTargets($n);
                foreach ($tfds as $tfd) {
                    $skip = !($n instanceof Call) && \count($tfd->params) > 0 && $tfd->params[0]->name === 'this' ? 1 : 0;
                    foreach ($n->args as $i => $a) {
                        $p = $tfd->params[$i + $skip] ?? null;
                        if ($p !== null && $p->byRef && $a instanceof \Compile\Mir\PropertyAccess_ && (self::kind($p->type) === 'c' || RefPlan::keeps($tfd, $p))) {
                            $this->trefMark($a);
                        }
                    }
                }
            }
            foreach ($n->children() as $c) {
                $st[] = $c;
            }
        }
        foreach ($dynBound ? $this->module->dynRefProps : [] as $key => $_) {
            [$c, $p] = \explode('::', $key, 2);
            $this->trefMark(new \Compile\Mir\PropertyAccess_(new LoadLocal('this', Type::obj($c)), $p, Type::cell()));
        }
        $this->trefLibrary();
        if (Program::$tref !== []) {
            // a typed slot holds a REF cell once referenced: every cell read derefs
            Program::$refCells = true;
        }
    }

    private function trefMark(Node $pa): void
    {
        if (!($pa instanceof \Compile\Mir\PropertyAccess_) || $pa->object->type->kind !== Type::KIND_OBJ) {
            return;
        }
        $c = $pa->object->type->class ?? '';
        $p = $pa->property;
        if (!$this->ct->has($c) || !\in_array($p, $this->ct->classes[$c]->propertyNames, true)) {
            return;
        }
        if ($this->trefDeclType($c, $p) === null || ($this->ct->classes[$c]->propertyReadonly[$p] ?? false)) {
            return;
        }
        for ($a = $c; $a !== '' && $this->ct->has($a); $a = $this->ct->classes[$a]->parent) {
            $q = $this->sameSlot($a, $c, $p);
            if ($q === '') {
                break;
            }
            [$c, $p] = [$a, $q];
        }
        foreach ($this->slotSharers($c, $p) as $x => $q) {
            Program::$tref[$x . '::' . $q] ??= '';
        }
    }

    /**
     * Class `$x`'s name of slot `$c::$p`, one of the two classes extending the other: `$p`, or what a private property is
     * called where a subclass declares its name again ({@see \Compile\Mir\ClassDef::shadowSlot}); '' when `$x` lacks the slot.
     */
    private function sameSlot(string $x, string $c, string $p): string
    {
        $xd = $this->ct->classes[$x];
        $off = $this->ct->classes[$c]->propertyOffset($p);
        if ($off < 0 || $xd->propertyOffset($p) === $off) {
            return $off < 0 ? '' : $p;
        }
        $name = $this->ct->classes[$c]->propDisplayName($p);
        foreach ($xd->propertyNames as $q) {
            if ($xd->propDisplayName($q) === $name && $xd->propertyOffset($q) === $off) {
                return $q;
            }
        }
        return '';
    }

    /** @return array<string, string> `$c` and the classes extending it that have slot `$c::$p` → their name of it */
    private function slotSharers(string $c, string $p): array
    {
        /** @var array<string, string> $out */
        $out = [];
        foreach ($this->ct->classes as $x => $_) {
            $q = $this->ct->isA((string)$x, $c) ? $this->sameSlot((string)$x, $c, $p) : '';
            if ($q !== '') {
                $out[(string)$x] = $q;
            }
        }
        return $out;
    }

    /**
     * A reference to property `$p` of an erased receiver (`$f($o->p)` of a `mixed $o`, some target taking it by
     * reference): any class may be the receiver, so every class declaring a typed `$p` keeps that slot as a cell, the
     * box {@see erasedPropRef} hands out (references.md §10: a reference agrees with its target's representation).
     */
    private function trefMarkErased(\Compile\Mir\PropertyAccess_ $pa, bool $any = false): void
    {
        if (!$any && self::kind($pa->object->type) !== 'c') {
            return;
        }
        $p = $pa->property;
        foreach ($this->ct->classes as $x => $cd) {
            if (\in_array($p, $cd->propertyNames, true) && !($cd->propertyReadonly[$p] ?? false) && $this->trefDeclType((string)$x, $p) !== null) {
                Program::$tref[$x . '::' . $p] ??= '';
            }
        }
        foreach ($this->shadowSlots()[$p] ?? [] as [$x, $q]) {
            if (!($this->ct->classes[$x]->propertyReadonly[$q] ?? false) && $this->trefDeclType($x, $q) !== null) {
                Program::$tref[$x . '::' . $q] ??= '';
            }
        }
    }

    /** @var array<string, array<int, array{0: string, 1: string}>>|null {@see shadowSlots} */
    private ?array $shadowSlots = null;

    /** @return array<string, array<int, array{0: string, 1: string}>> property name → `[class, slot]` of each private one the class declares again */
    private function shadowSlots(): array
    {
        if ($this->shadowSlots === null) {
            /** @var array<string, array<int, array{0: string, 1: string}>> $out */
            $out = [];
            foreach ($this->ct->classes as $x => $cd) {
                foreach ($cd->propertyNames as $q) {
                    if ($cd->isShadowSlot($q)) {
                        $out[$cd->propDisplayName($q)][] = [(string)$x, $q];
                    }
                }
            }
            $this->shadowSlots = $out;
        }
        return $this->shadowSlots;
    }

    /**
     * The declared type of typed property `$c::$p` a reference may carry as a source: int, float, string, bool, array or
     * one class, nullable or not; null for any other (untyped, mixed, a union, an enum). The front end retypes a slot
     * that is the target of `= &` to a cell ({@see \Compile\Mir\Passes\InferScans}): its hint still declares the type.
     */
    private function trefDeclType(string $c, string $p): ?Type
    {
        $cd = $this->ct->classes[$c];
        $meta = $cd->propertyMeta[$p] ?? null;
        $t = $cd->propertyTypes[$p] ?? null;
        if ($meta === null || $t === null) {
            return null;
        }
        $lh = \strtolower(\ltrim($meta->typeHint, '?'));
        if ($lh === 'false' || $lh === 'true') {
            // `false` / `true` alone: the front end types the slot bool, the record takes only that value (an arm)
            return $this->trefArms($c, $p) !== null ? Type::cell() : null;
        }
        if ($t->kind === Type::KIND_CELL || ($t->kind === Type::KIND_UNKNOWN && \strtolower(\ltrim($meta->typeHint, '?')) === 'array')) {
            // (a bare `array` slot is an erased vec: its hint still declares the type)
            $h = \ltrim($meta->typeHint, '?');
            $t = match (\strtolower($h)) {
                'int' => Type::int_(), 'float' => Type::float_(), 'string' => Type::string_(), 'bool' => Type::bool_(),
                'array' => Type::vec(Type::cell()),
                default => $this->ct->has(\ltrim($h, '\\')) ? Type::obj(\ltrim($h, '\\')) : null,
            };
            if ($t === null) {
                return $this->trefArms($c, $p) !== null ? Type::cell() : null;
            }
        }
        $k = self::kind($t);
        if (\in_array($k, ['i', 'f', 's', 'a', 'o'], true) && $t->kind !== Type::KIND_UNION && self::enumOf($t) === null) {
            return $t;
        }
        // a union or an enum: a record of arms ({@see trefSym} code 7)
        return $this->trefArms($c, $p) !== null ? Type::cell() : null;
    }

    /**
     * The arms of union / enum typed property `$c::$p` (`int|string`, `?Suit`, `Foo|array|null`, `int|false`, `iterable`,
     * `(I&J)|null`): `[[code, class]…, php's display]`, code as {@see trefSym}'s, class an enum's / class's / interface's
     * name for code 6, the `&`-joined names of an intersection for code 11; null when an arm is none of int, float,
     * string, bool, false, true, array, iterable, null, a class, an interface, an enum or an intersection of those
     * (`mixed` takes every value: no source).
     * @return array{0: list<array{0: int, 1: string}>, 1: string}|null
     */
    private function trefArms(string $c, string $p): ?array
    {
        $meta = $this->ct->classes[$c]->propertyMeta[$p] ?? null;
        $hint = $meta === null ? '' : $meta->typeHint;
        if ($hint === '') {
            return null;
        }
        /** @var list<array{0: int, 1: string}> $arms */
        $arms = [];
        $classes = [];
        $scalars = [];
        foreach (\explode('|', \ltrim($hint, '?')) as $h) {
            $h = \ltrim(\trim($h), '\\');
            if (\str_contains($h, '&')) {
                // an intersection arm (DNF `(I&J)|null`, or the whole hint `I&J`): an object of every class
                $names = [];
                foreach (\explode('&', \trim($h, '()')) as $x) {
                    $nm = $this->trefNamed($x);
                    if ($nm === '' || self::enumNamed($nm) !== null) {
                        return null;
                    }
                    $names[] = $nm;
                }
                $arms[] = [11, \implode('&', $names)];
                $classes[] = \str_contains($hint, '|') ? '(' . \implode('&', $names) . ')' : \implode('&', $names);
                continue;
            }
            $lw = \strtolower($h);
            if ($lw === 'iterable') {
                // php 8.2: Traversable|array
                $arms[] = [5, ''];
                $scalars[5] = true;
                if ($this->ct->isInterface('Traversable')) {
                    $arms[] = [6, 'Traversable'];
                }
                $classes[] = 'Traversable';
                continue;
            }
            $code = ['int' => 1, 'float' => 2, 'string' => 3, 'bool' => 4, 'array' => 5, 'false' => 8, 'true' => 9, 'null' => 0][$lw] ?? 6;
            if ($code === 0) {
                continue;
            }
            if ($code === 6) {
                $nm = $this->trefNamed($h);
                if ($nm === '') {
                    return null;
                }
                $arms[] = [6, $nm];
                $classes[] = $nm;
                continue;
            }
            $arms[] = [$code, ''];
            $scalars[$code] = true;
        }
        // php's zend_type_to_string order: classes, array, string, int, float, bool (else false / true); null as `?T` or `|null`
        $parts = $classes;
        foreach ([5 => 'array', 3 => 'string', 1 => 'int', 2 => 'float', 4 => 'bool', 8 => 'false', 9 => 'true'] as $code => $w) {
            if (isset($scalars[$code]) && !($code > 4 && $code !== 5 && isset($scalars[4]))) {
                $parts[] = $w;
            }
        }
        if ($parts === []) {
            return null;
        }
        $disp = \implode('|', $parts);
        if ($meta->allowsNull()) {
            $disp = \count($parts) === 1 && !\str_contains($disp, '&') && !\str_contains($hint, 'iterable') ? '?' . $disp : $disp . '|null';
        }
        return [$arms, $disp];
    }
    /** A post-call entry ({@see postPush}) converting a typed property slot back ({@see cellHintBack}). */
    private const PROP_BACK = "\0prop";
    /** {@see PROP_BACK} of an erased receiver whose classes hold different slot types: the type {@see postSel} picks by the index its vreg holds. */
    private const PROP_SEL = "\0propsel";
    /** @var array<int, array{int, Type[]}> entry → [index vreg (0: none), types] */
    private array $postSel = [];
    /** {@see postPush} marker: a property copy to store back ({@see copyBox}) */
    private const DYN_BACK = "\0dynb";
    /** @var array<int, array{string, Node}> entry → [value local, store] */
    private array $postStore = [];
    /** {@see postPush} marker + local name: a typed local passed through a temp box ({@see refArg}) */
    private const BOX_BACK = "\0boxb:";
    public const TREF_ASSIGN = '__nat_tref_assign';
    /** `++` / `--` through a typed box: {@see TREF_ASSIGN} with php's message for an int stepped past its range */
    public const TREF_STEP = '__nat_tref_step';
    public const TREF_BIND = '__nat_tref_bind';
    public const TREF_PROP = '__nat_tref_prop';
    public const TREF_INIT = '__nat_tref_init';

    /**
     * A store of owned cell `$v` through box `$bx` (a value-word address: a REF cell's box, or an A name's `addr`,
     * which may be a frame / element slot instead) in a program with typed references: a box carrying type sources
     * ({@see RefRuntime::typedTest}) sends `$v` through php's check (`__nat_tref_assign`: the coerced
     * value or the TypeError); `$v` is replaced in place by what to store, so it must be the caller's own vreg, never a
     * local's register (a borrowed cell read: {@see trefCopy} first).
     */
    private function trefCheck(int $bx, int $v, string $fn = self::TREF_ASSIGN): void
    {
        if (Program::$tref === [] || ($this->addrBox[$bx] ?? 0) === self::PLAIN) {
            return;
        }
        $slow = $this->f->newBlock();
        $go = $this->f->newBlock();
        $bx = $this->headerOf($bx, $go->id);
        $this->typedTest($bx, $slow->id, $go->id);
        $this->start($slow);
        $this->trefCall($fn, $v, $bx);
        $this->start($go);
    }

    /**
     * Before a nested write through box `$box` (a value-word address, as for {@see trefCheck}) turns a null value into an
     * array: php's auto-initialization check of the box's type sources. A non-null value needs none — it already is what
     * the sources accept.
     */
    private function trefInit(int $box): void
    {
        if (Program::$tref === [] || ($this->addrBox[$box] ?? 0) === self::PLAIN) {
            return;
        }
        $null = $this->f->newBlock();
        $slow = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->boxLoad($box, 'c'), $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $null->id, $go->id));
        $this->start($null);
        $box = $this->headerOf($box, $go->id);
        $this->typedTest($box, $slow->id, $go->id);
        $this->start($slow);
        if (!isset($this->callees[self::TREF_INIT])) {
            $this->reject('typed reference store (' . self::TREF_INIT . ' not loaded)', '');
        }
        $this->call(self::symbol(self::TREF_INIT), [$box], '');
        $this->checkExc($this->stmtLive);
        $this->br($go);
        $this->start($go);
    }

    /**
     * The address whose header says what `$bx` is ({@see $addrBox}; not one known {@see PLAIN}); jumps to `$none` when
     * it turns out a plain slot at run time: the word before that is no header.
     */
    private function headerOf(int $bx, int $none): int
    {
        $box = $this->addrBox[$bx] ?? -1;
        if ($box < 0) {
            return $bx;
        }
        $has = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$box], 0, true, '', 'eq', $none, $has->id));
        $this->start($has);
        return $box;
    }

    /** Branch on "the box at `$bx` carries type sources" ({@see RefRuntime::typedTest} in lowered code). */
    private function typedTest(int $bx, int $yes, int $no): void
    {
        $h = $this->aluK('andi', $this->ldw($bx, MemoryAbi::REF_MAGIC_OFFSET), RefRuntime::HDR_MASK);
        $this->emit(new LirOp('cbr', -1, [$h, $this->kInt(RefRuntime::TYPED_MAGIC)], 0, false, '', 'eq', $yes, $no));
    }

    /** `$v` in a fresh vreg (with typed references in the program), for {@see trefCheck} / {@see trefCall} to replace. */
    private function trefCopy(int $v): int
    {
        if (Program::$tref === []) {
            return $v;
        }
        $w = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $w, [$v]));
        return $w;
    }

    /** `$v = <fn>($v, $arg)` for owned cell `$v` (prelude/native/refs.php: the value to store, +1, or a TypeError). */
    private function trefCall(string $fn, int $v, int $arg): void
    {
        if (!isset($this->callees[$fn])) {
            $this->reject('typed reference store (' . $fn . ' not loaded)', '');
        }
        $mark = \count($this->tmpV);
        $this->pushTmp($v, 'c');
        $r = $this->cellMark($this->call(self::symbol($fn), [$v, $arg], 'i'));
        $this->checkExc($this->stmtLive);
        $this->truncTmp($mark);
        $this->cellDrop($v);
        $this->emit(new LirOp('mov', $v, [$r]));
    }

    /**
     * `$o->p = &$x` into typed slot `$c::$p` at `$o + $off` (§10): php's binding check of the reference's value
     * (`__nat_tref_bind`: coerced in place, or the TypeError), then the slot holds REF cell `$v` (owned), the new box
     * gains the slot's source, the old word loses it and is dropped.
     */
    private function trefBind(string $c, string $p, int $o, int $off, int $v): void
    {
        if (!isset($this->callees[self::TREF_BIND])) {
            $this->reject('typed reference binding (' . self::TREF_BIND . ' not loaded)', '');
        }
        $rec = $this->adrSym($this->trefSym($c, $p));
        $bx = $this->refBoxOf($v);
        $mark = \count($this->tmpV);
        $this->pushTmp($v, 'c');
        $this->call(self::symbol(self::TREF_BIND), [$bx, $rec], '');
        $this->checkExc($this->stmtLive);
        $this->truncTmp($mark);
        $bound = $this->isBindable($c, $p);
        if ($bound) {
            $this->bindSlot($c, $p, $o, false);
        }
        $old = $this->ldw($o, $off);
        $this->emit(new LirOp('st', -1, [$v, $o], $off));
        if (!$bound) {
            $this->initMark($c, $p, $o);
        }
        $this->call(RefRuntime::T_ADD, [$bx, $rec], '');
        $this->call(RefRuntime::T_DROP, [$old, $rec], '');
    }

    /** A class / interface / enum name as php displays it; '' when the program has none of that name. */
    private function trefNamed(string $h): string
    {
        $h = \ltrim(\trim($h), '\\');
        $e = self::enumNamed($h);
        if ($e !== null) {
            return \ltrim($e->name, '\\');
        }
        if ($this->ct->has($h)) {
            return \ltrim($this->ct->classes[$h]->display(), '\\');
        }
        return $this->ct->isInterface($h) ? $h : '';
    }

    /**
     * The static source record of typed slot `$c::$p` ({@see RefRuntime::T_ADD}): `[code, nullable, class ids, "C::$p",
     * type]`, code 1 int, 2 float, 3 string, 4 bool, 5 array, 6 object of class (ids: `[n, id…]` of it and its
     * subclasses); strings php's display.
     */
    private function trefSym(string $c, string $p): string
    {
        // one record per declaring class: a subclass object promoted through its parent's type drops the same source
        $dc = $this->ct->classes[$c]->propertyMeta[$p]->declaringClass ?? '';
        $dp = $this->ct->classes[$c]->propDisplayName($p);
        if ($this->ct->has($dc) && isset(Program::$tref[$dc . '::' . $dp])) {
            [$c, $p] = [$dc, $dp];
        }
        $key = $c . '::' . $p;
        if (NativeLib::$building) {
            NativeLib::$uses["tref\t" . $key] = true;
            return 'nrt_tref_' . \bin2hex($key);
        }
        if ((Program::$tref[$key] ?? '') === '') {
            $t = $this->trefDeclType($c, $p) ?? Type::cell();
            $cd = $this->ct->classes[$c];
            $meta = $cd->propertyMeta[$p];
            $decl = $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $cd->display();
            $k = self::kind($t);
            $sym = 'nrt_tref_' . \bin2hex($key);
            $arms = $k === 'c' ? $this->trefArms($c, $p) : null;
            if ($arms !== null) {
                // a union / enum: code 7, word 16 its arms [n, record…], each a record of one arm's code (its strings the union's)
                $name = $this->tabStr(\ltrim($decl, '\\') . '::$' . $p);
                $disp = $this->tabStr($arms[1]);
                $list = \pack('P', \count($arms[0]));
                $lrel = [];
                foreach ($arms[0] as $i => [$ac, $an]) {
                    $as = $sym . '_a' . (string)$i;
                    $e = $ac === 6 ? self::enumNamed($an) : null;
                    $ids = $ac !== 6 ? [] : ($e !== null ? [$e->classId] : $this->ct->idsOf($an));
                    $this->ptrData[$as] = \pack('P', $ac) . \pack('P', 0) . \pack('P', 0) . \str_repeat(\pack('P', MemoryAbi::STRING_HEADER_SIZE), 2);
                    if ($ac === 11) {
                        // an intersection: word 16 its classes [n, record…], each a code-6 record
                        $sub = \explode('&', $an);
                        $this->ptrData[$as . '_ids'] = \pack('P', \count($sub)) . \str_repeat(\pack('P', 0), \count($sub));
                        $this->relocs[$as . '_ids'] = [];
                        foreach ($sub as $j => $sn) {
                            $ss = $as . '_x' . (string)$j;
                            $sids = $this->ct->idsOf($sn);
                            $this->ptrData[$ss] = \pack('P', 6) . \pack('P', 0) . \pack('P', 0) . \str_repeat(\pack('P', MemoryAbi::STRING_HEADER_SIZE), 2);
                            $this->ptrData[$ss . '_ids'] = \pack('P', \count($sids)) . \implode('', \array_map(fn(int $id): string => \pack('P', $id), $sids));
                            $this->relocs[$ss] = [16 => $ss . '_ids', 24 => $name, 32 => $disp];
                            $this->relocs[$as . '_ids'][8 * ($j + 1)] = $ss;
                        }
                    } else {
                        $this->ptrData[$as . '_ids'] = \pack('P', \count($ids)) . \implode('', \array_map(fn(int $id): string => \pack('P', $id), $ids));
                    }
                    $this->relocs[$as] = [16 => $as . '_ids', 24 => $name, 32 => $disp];
                    $list .= \pack('P', 0);
                    $lrel[8 * ($i + 1)] = $as;
                }
                $this->ptrData[$sym . '_arms'] = $list;
                $this->relocs[$sym . '_arms'] = $lrel;
                $this->ptrData[$sym] = \pack('P', 7) . \pack('P', $meta->allowsNull() ? 1 : 0) . \pack('P', 0) . \str_repeat(\pack('P', MemoryAbi::STRING_HEADER_SIZE), 2);
                $this->relocs[$sym] = [16 => $sym . '_arms', 24 => $name, 32 => $disp];
                Program::$tref[$key] = $sym;
                return $sym;
            }
            $code = $t->kind === Type::KIND_BOOL ? 4 : ['i' => 1, 'f' => 2, 's' => 3, 'a' => 5, 'o' => 6][$k];
            $named = $code === 6 && ($this->ct->has($t->class ?? '') || $this->ct->isInterface(\ltrim($t->class ?? '', '\\')));
            $cls = !$named ? '' : \ltrim($this->ct->has((string)$t->class) ? $this->ct->classes[$t->class]->display() : (string)$t->class, '\\');
            $this->ptrData[$sym] = \pack('P', $code) . \pack('P', $meta->allowsNull() ? 1 : 0)
                . \str_repeat(\pack('P', MemoryAbi::STRING_HEADER_SIZE), 3);
            $ids = $named ? $this->ct->idsOf(\ltrim((string)$t->class, '\\')) : [];
            $this->ptrData[$sym . '_ids'] = \pack('P', \count($ids)) . \implode('', \array_map(fn(int $id): string => \pack('P', $id), $ids));
            $this->ptrData[$sym] = \substr($this->ptrData[$sym], 0, 16) . \pack('P', 0) . \substr($this->ptrData[$sym], 24);
            $this->relocs[$sym] = [16 => $sym . '_ids', 24 => $this->tabStr(\ltrim($decl, '\\') . '::$' . $p),
                32 => $this->tabStr(($meta->allowsNull() ? '?' : '') . ($code === 6 ? $cls : [1 => 'int', 2 => 'float', 3 => 'string', 4 => 'bool', 5 => 'array'][$code]))];
            Program::$tref[$key] = $sym;
        }
        return Program::$tref[$key];
    }

    /** `$x` ⇄ `$y` alias pairs agree on one value class (the box holds one representation, never converted). */
    /**
     * A reference to (or by-ref argument of) typed property `$prop`, maybe uninitialized: php binds a nullable one
     * (its null), refuses any other ({@see initCheck}). It reads the init bit alone: of a bindable slot only while unbound.
     */
    private function refInit(string $c, string $prop, int $o): void
    {
        if (!$this->ct->classes[$c]->initChecked($prop) || $this->slotSettled($c, $prop)) {
            return;
        }
        $cd = $this->ct->classes[$c];
        $this->lazyInit($c, $prop, $o, true);
        $bit = $cd->initMapBit($prop);
        $pm = $cd->propertyMeta[$prop] ?? null;
        if ($bit >= 0 && $pm !== null && ($pm->allowsNull() || \strtolower($pm->typeHint) === 'mixed')) {
            // the slot holds no value yet: its null, then the bit
            $t = $this->aluK('andi', $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS)), 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
            $set = $this->f->newBlock();
            $done = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'eq', $set->id, $done->id));
            $this->start($set);
            // (a typed slot a reference is taken to is stored as a cell: Program::$tref)
            // (a bindable slot not yet bound is raw, and its `?string` null is the null string)
            $raw = $this->isBindable($c, $prop);
            $k = !$raw && isset(Program::$tref[$c . '::' . $prop]) ? 'c' : self::kind($this->slotType($c, $prop));
            if ($k !== 'f') {
                $this->emit(new LirOp('st', -1, [$raw && $k === 's' ? $this->nullStr() : $this->nullOf($k), $o], $this->slotOf($c, $prop)));
            }
            $this->initMark($c, $prop, $o);
            $this->br($done);
            $this->start($done);
        } else {
            $this->initCheck($c, $prop, $o, false);
        }
    }

    private function widensToCell(string $name, string $k): bool
    {
        if (!\in_array($k, ['i', 'f', 's', 'o', 'a'], true) || isset($this->paramNames[$name]) || isset($this->rp->cell[$name])) {
            return false;
        }
        $this->rp->binding[$name] = Type::cell();
        $this->rp->cellBound[$name] = true;
        return true;
    }

    private function refKinds(): void
    {
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($this->rp->aliases as $pr) {
                $a = $this->localKind[$pr[0]] ?? '';
                $b = $this->localKind[$pr[1]] ?? '';
                if ($a === '' && $b !== '') {
                    $this->localKind[$pr[0]] = $b;
                    $grew = true;
                } elseif ($b === '' && $a !== '') {
                    $this->localKind[$pr[1]] = $a;
                    $grew = true;
                } elseif ($a !== $b && ($a === 'c' || $b === 'c') && isset($this->paramBoxes[$pr[$a === 'c' ? 1 : 0]])) {
                    // a by-value param aliased to a cell name (`$e = &$m; $e = &$e[$k];`): its box holds a cell
                    $this->rp->binding[$pr[$a === 'c' ? 1 : 0]] = Type::cell();
                    $this->localKind[$pr[$a === 'c' ? 1 : 0]] = 'c';
                    $grew = true;
                } elseif ($a !== $b && $b === 'c' && $this->widensToCell($pr[0], $a)) {
                    // a typed local aliased to a cell one: a cell local (its typed stores box, its typed reads unbox)
                    $this->localKind[$pr[0]] = 'c';
                    $grew = true;
                } elseif ($a !== $b && $a === 'c' && $this->widensToCell($pr[1], $b)) {
                    $this->localKind[$pr[1]] = 'c';
                    $grew = true;
                } elseif ($a !== $b) {
                    $this->reject('reference $' . $pr[0] . ' = &$' . $pr[1] . ' across value classes', $a . '/' . $b);
                }
            }
        }
        foreach ($this->rp->refCellLit + $this->rp->cellBound as $name => $_) {
            // a by-value param (or a typed local) `[&$a]` references, or one `=&` binds to a cell slot: its box holds a cell
            $k = $this->localKind[$name] ?? '';
            if ($k !== 'c' && isset($this->paramBoxes[$name])) {
                $this->rp->binding[$name] = Type::cell();
                $this->localKind[$name] = 'c';
            } elseif ($k !== 'c' && isset($this->rp->refCellLit[$name]) && $this->widensToCell((string)$name, $k)) {
                $this->localKind[$name] = 'c';
            }
        }
        foreach ($this->rp->addressed as $name => $_) {
            if (!isset($this->localKind[$name])) {
                $t = $this->rp->binding[$name] ?? null;
                $k = $t === null ? '' : self::kind($t);
                if ($k === '' && isset($this->rp->refCellSrc[$name])) {
                    // `[&$never]` of an undefined local: its box holds a cell (the REF cell's value), null until written
                    $k = 'c';
                }
                if ($k !== '') {
                    $this->localKind[$name] = $k;
                }
            }
            // a box of a cell is no REF cell: its value word holds a plain (non-REF) cell, dropped by `ref_rel_c`
            if (($this->localKind[$name] ?? '') === '') {
                $this->reject('reference $' . $name, ($this->rp->binding[$name] ?? Type::unknown())->toString());
            }
        }
    }

    /** Function entry, after the parameters: module cells, frame boxes, the `own` vregs. */
    /** @var array<string, int> a scalar / string / object reference the function unsets → its "unbound" flag vreg (1 after `unset`, 0 after a store) */
    private array $unboundFlag = [];

    private function refEntry(): void
    {
        $this->unboundFlag = [];
        foreach ($this->rp->addressed as $name => $_) {
            if (\in_array($this->localKind[$name] ?? '', ['i', 'f', 's', 'o'], true) && $this->unsetsLocal((string)$name)) {
                // `unset($n)` of a static / global int breaks the binding: isset answers false until the next store
                $fv = $this->f->newVreg();
                $this->emit(new LirOp('const', $fv, [], 0));
                $this->unboundFlag[(string)$name] = $fv;
            }
        }
        foreach ($this->rp->addressed as $name => $_) {
            if (isset($this->rp->kept[$name])) {
                // the box the caller handed (a kept by-ref param, a thunk's by-ref `__aN` bound in thunkEntry): never
                // a fresh / lazy one (a thunk calling a callee that keeps `__aN` gave it a box of null)
                if (isset($this->rp->owning[$name]) && !isset($this->refOwn[$name])) {
                    // (rebound by `=&`, `$array = &$array[$k]`: the binding that replaces the caller's box is the frame's to give back, none held yet)
                    $this->refOwn[$name] = $this->kInt(0);
                }
                continue;
            }
            $k = $this->localKind[$name];
            if (isset($this->rp->cell[$name])) {
                $a = $this->f->newVreg();
                $this->emit(new LirOp('adr', $a, [], -MemoryAbi::REF_MAGIC_OFFSET, false, $this->cellSym($this->rp->cell[$name], $this->staticBoxKind($this->rp->cell[$name], $k, $this->rp->binding[$name] ?? null))));
                $this->refAddr[$name] = $a;
                if (isset($this->rp->owning[$name])) {
                    $o = $this->f->newVreg();
                    $this->emit(new LirOp('mov', $o, [$a]));
                    $this->refOwn[$name] = $o;
                }
            } elseif (isset($this->paramBoxes[$name])) {
                $b = $this->paramBox($name);
                $a = $this->f->newVreg();
                $o = $this->f->newVreg();
                $this->emit(new LirOp('mov', $a, [$b]));
                $this->emit(new LirOp('mov', $o, [$b]));
                $this->refAddr[$name] = $a;
                $this->refOwn[$name] = $o;
            } elseif (isset($this->rp->boxed[$name])) {
                // lazy (references.md lead decision 4): a name bound by `=&` / `&f()` before any access never allocates
                $this->refAddr[$name] = $this->kInt(0);
                $this->refOwn[$name] = $this->kInt(0);
                $this->lazyBox[$name] = $k;
            } elseif (isset($this->rp->owning[$name])) {
                $this->refOwn[$name] = $this->kInt(0);
            }
            if (isset($this->rp->scopedVar[$name]) && !isset($this->refAddr[$name])) {
                $this->refAddr[$name] = $this->kInt(0);
            }
            if (isset($this->rp->scopedVar[$name])) {
                // (a module cell's static box is a box until the loop points `$v` at an element)
                $this->scopedBox[$name] = isset($this->rp->cell[$name]) ? $this->vregCopy($this->refAddr[$name]) : $this->kInt(0);
            }
        }
        foreach ($this->rp->addressed as $name => $_) {
            if (isset($this->scopedBox[$name])) {
                $this->addrBox[$this->refAddr[$name]] = $this->scopedBox[$name];
            } elseif (isset($this->rp->nonBox[$name], $this->refAddr[$name]) && (($this->localKind[$name] ?? '') !== 'c' || !Program::$refCells)) {
                // (an address a caller took: of a raw class, or with no REF cells in the program, nothing marks a plain one)
                $this->addrBox[$this->refAddr[$name]] = self::PLAIN;
            }
        }
    }

    /** `$v` in a fresh vreg. */
    private function vregCopy(int $v): int
    {
        $w = $this->f->newVreg();
        $this->emit(new LirOp('mov', $w, [$v]));
        return $w;
    }

    /**
     * A scoped by-ref foreach variable passed on: an element still plain is promoted to a box in place (a by-reference
     * argument is a box or carries a guard word), the variable's address and box following it.
     */
    private function scopedToBox(string $name): int
    {
        $box = $this->scopedBox[$name];
        $mk = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$box], 0, true, '', 'eq', $mk->id, $go->id));
        $this->start($mk);
        $b = $this->call(RefRuntime::SLOT_BOX, [$this->refAddr[$name]], 'i');
        $this->emit(new LirOp('mov', $box, [$b]));
        $this->emit(new LirOp('mov', $this->refAddr[$name], [$this->boxValueAt($b, 'c')]));
        $this->br($go);
        $this->start($go);
        return $box;
    }

    /** The box a by-value param `$name` lives in: its value as the name's class, co-owned by the box (the caller keeps its own count). */
    private function paramBox(string $name): int
    {
        [$tmp, $pt] = $this->paramBoxes[$name];
        $k = $this->localKind[$name];
        $tk = $this->localKind[$tmp];
        if ($k === 'c') {
            $v = $this->cellOf(new LoadLocal($tmp, $pt));
            $this->cellRetain($v);
        } elseif ($k === $tk) {
            $v = $this->locals[$tmp];
            if ($k === 's') {
                $this->call(Runtime::RETAIN, [$v], '');
            } elseif ($k === 'a') {
                $v = VecCopyOnAssign::paramCopiedOnEntry($this->fd, $this->paramOf($name), false)
                    ? $this->call(ArrayRuntime::COPY, [$v], 'i') : $v;
                if ($v === $this->locals[$tmp]) {
                    $this->call(ArrayRuntime::RETAIN, [$v], '');
                }
            } elseif ($k === 'o') {
                $this->call(ObjectRuntime::RETAIN, [$v], '');
            } elseif ($k === 'f') {
                $w = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $w, [$v]));
                $v = $w;
            } elseif ($k !== 'i') {
                $this->reject('reference to param $' . $name, $pt->toString());
            }
        } else {
            $this->reject('reference to param $' . $name . ' of another value class', $pt->toString());
        }
        return $this->call(RefRuntime::creator($k, $this->rp->binding[$name] ?? $pt), [$v], 'i');
    }

    /**
     * The address of `$name`'s value word. A lazily boxed name with no box yet (address 0) gets a fresh one
     * here, at run time: the first access before any binding.
     */
    private function boxAt(string $name): int
    {
        $a = $this->refAddr[$name];
        if (!isset($this->lazyBox[$name])) {
            return $a;
        }
        $alloc = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$a], 0, true, '', 'eq', $alloc->id, $join->id));
        $this->start($alloc);
        $b = $this->newBox($this->lazyBox[$name], $this->rp->binding[$name] ?? null);
        $this->emit(new LirOp('mov', $a, [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$name], [$b]));
        $this->start($join);
        return $a;
    }

    /**
     * THE owner of a box's value word (`$box` = the box's `data`, or an address {@see $addrBox} says may be plain): every read and write of
     * it goes through {@see boxLoad} / {@see boxStore} ({@see RefRuntime::load} / {@see RefRuntime::store} in runtime
     * helpers). `$k` is the value class of the access; an fvreg for `f`, '' the word of a box whose kind is a run-time code. `$into` takes the value in place of a fresh vreg.
     */
    private function boxLoad(int $box, string $k, int $into = -1): int
    {
        $this->boxCheck($box, $k);
        $d = $into >= 0 ? $into : ($k === 'f' ? $this->f->newFvreg() : $this->f->newVreg());
        $this->emit(new LirOp($k === 'f' ? 'ldf' : 'ld', $d, [$box], 0));
        return $d;
    }

    /** Store `$v` into the value word: no counts move, no check. */
    private function boxStore(int $box, int $v, string $k): void
    {
        $this->boxCheck($box, $k);
        $this->emit(new LirOp($k === 'f' ? 'stf' : 'st', -1, [$v, $box], 0));
    }

    /** The value word's address, as handed to a callee or a slot helper. */
    private function boxValueAt(int $box, string $k): int
    {
        $this->boxCheck($box, $k);
        return $box;
    }

    /**
     * NBE_CHECK: trap when `$box` is a box of another kind than class `$k` reads ('' : the reader tests a run-time kind
     * itself). Of an address that may be plain, its box is asked ({@see $addrBox}), never the word before it.
     */
    private function boxCheck(int $box, string $k): void
    {
        $of = $this->addrBox[$box] ?? $box;
        if (Program::$check && $k !== '' && $of !== self::PLAIN) {
            $this->emit(new LirOp('call', -1, [$of], 0, false, RefRuntime::CHK . $k));
        }
    }

    /** `$a + $off`, a slot that holds no box itself ({@see $addrBox}). */
    private function plainAddr(int $a, int $off): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('addi', $d, [$a], $off, true));
        $this->addrBox[$d] = self::PLAIN;
        return $d;
    }

    /** Cell slot address `$a` holding a REF cell becomes its box's value word; the box is kept aside ({@see $addrBox}). */
    private function derefSlot(int $a, bool $hold = false): void
    {
        $w = $this->ldw($a, 0);
        $box = $this->addrBox[$a] = $this->kInt(0);
        $ref = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->refTest($w, $ref, $go);
        $this->start($ref);
        $this->emit(new LirOp('mov', $box, [$this->refBoxOf($w)]));
        $this->emit(new LirOp('mov', $a, [$box]));
        if ($hold) {
            $this->holdBox($a);
        }
        $this->br($go);
        $this->start($go);
    }

    /** A fresh box holding the null of value class `$k`, type `$t` ('' for a string: the immortal empty literal). */
    private function newBox(string $k, ?Type $t): int
    {
        return $this->call(RefRuntime::creator($k, $t), [$this->nullOf($k)], 'i');
    }

    /** The word a fresh slot of value class `$k` starts as: '' for a string, `CELL_NULL` for a cell, else 0. */
    private function nullOf(string $k): int
    {
        return $k === 's' ? $this->lit('') : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
    }

    /**
     * A module cell as a static box in `__DATA,__data`: `[header, null, REF_RC_STATIC]` (§2.2, lead decision 1),
     * a value of kind `$kind` ({@see staticBoxKind}). `$cell` is the MIR global (`@g_x`, `@__sl_f__x`); the address of
     * its value word is the symbol + 8.
     */
    private function cellSym(string $cell, string $kind): string
    {
        $sym = 'nrt_g_' . \substr(self::symbol(\ltrim($cell, '@')), 4);
        if (NativeLib::$building && \str_starts_with($cell, '@g_')) {
            $this->importGlobal($cell);
            return $sym;
        }
        $this->rwData[$sym] ??= \pack('P', RefRuntime::header($kind)) . \pack('P', $kind === 'c' ? MemoryAbi::CELL_NULL : 0) . \pack('P', MemoryAbi::REF_RC_STATIC)
            // a program with typed references: the source-list word (RefRuntime::T_SRC_OFFSET) a global bound to a typed property fills
            . (Program::typedBoxes() ? \pack('P', 0) : '');
        return $sym;
    }

    private function boxRel(string $name): string
    {
        $t = $this->rp->binding[$name] ?? Type::unknown();
        $sym = $this->boxRelFor($t, $this->localKind[$name] ?? '');
        if ($sym === null) {
            $this->reject('reference box of $' . $name, $t->toString());
        }
        return $sym;
    }

    /** The release of a box holding a value of type `$t`, value class `$k` (a closure: an object or a cell). */
    private function boxRelFor(Type $t, string $k): ?string
    {
        $fl = $this->own->boxValueFlavor($t);
        if ($k === 'c') {
            $fl = 'cell';
        } elseif ($fl === 'closure') {
            $fl = $k === 'o' ? 'obj' : $fl;
        } elseif ($fl === 'cell') {
            // a binding with no type of its own (a by-value parameter the body only captures by reference) holds a raw word
            // of its class: a cell drop would read an int as a tagged pointer
            $fl = ['i' => '', 'f' => '', 's' => 'str', 'a' => 'vec', 'o' => 'obj'][$k] ?? $fl;
        }
        return RefRuntime::relFor($fl);
    }

    /** How many of {@see refExit}'s releases a normal exit has made already: a pad built now does the rest. */
    private int $refGiven = 0;

    /**
     * Every exit: give back the boxes this frame holds, and a closure body its env. A destructor run here throws out
     * of the frame, past its own trys, and the pad gives back only what comes after it.
     */
    private function refExit(): void
    {
        /** @var string[] $rel */
        $rel = [];
        /** @var int[] $of */
        $of = [];
        foreach ($this->refOwn as $name => $o) {
            $rel[] = $this->boxRel($name);
            $of[] = $o;
        }
        foreach ($this->thunkOwn as $o) {
            $rel[] = CellRuntime::DROP;
            $of[] = $o;
        }
        if ($this->envHeld) {
            $rel[] = ObjectRuntime::RELEASE;
            $of[] = $this->cloEnv;
        }
        $n = \count($rel);
        if ($this->mergeX >= 0) {
            for ($i = $this->refGiven; $i < $n; $i++) {
                $this->call($rel[$i], [$of[$i]], '');
            }
            return;
        }
        $hl = $this->hLanding;
        $live = $this->stmtLive;
        $lc = $this->loopCur;
        $this->hLanding = [];
        $this->stmtLive = [];
        // (the exit has released the loops' copies; the pad's tail leaves the arena)
        $this->loopCur = [];
        for ($i = 0; $i < $n; $i++) {
            $this->refGiven = $i + 1;
            $this->call($rel[$i], [$of[$i]], '');
        }
        $this->refGiven = 0;
        $this->hLanding = $hl;
        $this->stmtLive = $live;
        $this->loopCur = $lc;
    }

    // ── reads and stores ──────────────────────────────────────────────

    private function refLoad(string $name): int
    {
        $v = $this->boxLoad($this->boxAt($name), $this->localKind[$name]);
        return $this->localKind[$name] === 'c' ? $this->cellElemRead($v) : $v;
    }

    /** Raw store of `$v` into the value word (no counts move). */
    private function refPut(string $name, int $v): void
    {
        $this->boxStore($this->boxAt($name), $v, $this->localKind[$name]);
    }

    /**
     * A (possibly moved) array buffer back into `$name`'s box after an element write. A cell reference (a typed property
     * kept as a cell: Program::$tref) holds the array as a cell word, tagged; a raw buffer there reads as a float and the
     * box's release never frees it (#844).
     */
    private function refPutArr(string $name, int $a): void
    {
        $this->refPut($name, $this->localKind[$name] === 'c' ? $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY) : $a);
    }

    /** `$name = value` through `addr` (§4): the new value co-owned unless fresh, the displaced one released after the store. */
    private function refStore(StoreLocal $n): int
    {
        if (isset($this->unboundFlag[$n->name])) {
            $this->emit(new LirOp('const', $this->unboundFlag[$n->name], [], 0));
        }
        $name = $n->name;
        $k = $this->localKind[$name];
        $val = $n->value;
        if ($val instanceof LoadLocal && $val->name === $name) {
            return $this->refLoad($name);
        }
        if ($k === 's') {
            $app = $this->selfAppend($n);
            if ($app >= 0) {
                return $app;
            }
        }
        if ($k === 'f') {
            $v = $this->asF($val);
        } elseif ($k === 'o') {
            $v = $this->argFor('o', $val);
        } elseif ($k === 'c') {
            $v = $this->cellElemWord($val);
        } else {
            if (self::kind($val->type) !== $k) {
                $this->rejectNode($n);
            }
            $v = $this->expr($val);
        }
        if ($k !== 'c') {
            $this->refCoOwn($val, $v, $k);
            // a typed-element array into a by-ref slot the front end types cell-elemented (InferNodes::inferStoreLocal,
            // #776): its buffer becomes cells here, as LLVM's refStoreNeedsCellify builds it, so later writes agree
            if ($k === 'a' && $n->type->isArray() && self::cellElems($n->type) && $val->type->isArray() && !self::cellElems($val->type)) {
                $en = self::enumOf($val->type->element);
                if ($en !== null) {
                    $this->usedEnums[$en->name] = true;
                    $v = $this->call(ArrayRuntime::ENUM_CELLS, [$v, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
                } elseif (self::typedElems($val->type)) {
                    $v = $this->call(ArrayRuntime::CELLIFY, [$v], 'a');
                } else {
                    $this->reject('array into a cell-element reference', $val->type->toString());
                }
            }
        } else {
            $v = $this->trefCopy($v);
            $this->trefCheck($this->boxAt($name), $v);
        }
        $drop = $this->own->refSlotDropFlavor($this->rp->binding[$name] ?? $n->type, isset($this->rp->cell[$name]));
        if ($k === 'a' && ($drop === '' || $drop === 'cell') && isset($this->refOwn[$name]) && !isset($this->rp->cell[$name])) {
            $drop = 'vec';
        }
        $old = $drop !== '' ? $this->boxLoad($this->boxAt($name), $k) : -1;
        $this->refPut($name, $v);
        if ($old >= 0) {
            $this->releaseFlavor($drop, $old, '$' . $name);
        }
        return $v;
    }

    /** `$name = $v` through `addr` for a borrowed value `$v` of the name's class (a by-value foreach into a reference): co-owned, the old value released. */
    private function refAssign(string $name, int $v): void
    {
        $k = $this->localKind[$name];
        if ($k === 'c') {
            $this->cellRetain($v);
            if (Program::$tref !== []) {
                $w = $this->cellMark($this->f->newVreg());
                $this->emit(new LirOp('mov', $w, [$v]));
                $this->trefCheck($this->boxAt($name), $w);
                $v = $w;
            }
        } elseif ($k === 's') {
            $this->call(Runtime::RETAIN, [$v], '');
        } elseif ($k === 'a') {
            $this->call(ArrayRuntime::RETAIN, [$v], '');
        } elseif ($k === 'o') {
            $this->call(ObjectRuntime::RETAIN, [$v], '');
        }
        $old = $k === 'i' || $k === 'f' ? -1 : $this->boxLoad($this->boxAt($name), $k);
        if ($k === 'c') {
            $this->cellMark($old);
        }
        $this->refPut($name, $v);
        if ($old >= 0) {
            $this->releaseKind($k === 'o' ? 'o' : $k, $old);
        }
    }

    /**
     * A by-ref foreach bound per element (references.md §3.5 non-scoped; the front end's `$v = &$a[$k]` heads the
     * body): by position over the live buffer of the local, its length re-read every step (php sees appended
     * elements); after the body the position follows the element `$v` is bound to ({@see ArrayRuntime::REF_NEXT}),
     * so an unset of the current element or a shift does not skip one. `$v` keeps the last binding after the loop.
     */
    private function foreachBindRef(\Compile\Mir\Foreach_ $fe): void
    {
        $s = $fe->array;
        $first = $fe->body instanceof \Compile\Mir\Block ? ($fe->body->stmts[0] ?? null) : null;
        if ($fe->keyVar === null || !($first instanceof \Compile\Mir\RefAddr_) || $fe->iterClass !== ''
            || !($s instanceof LoadLocal || $s instanceof \Compile\Mir\PropertyAccess_ || $s instanceof \Compile\Mir\StaticProp_ || $s instanceof ArrayAccess_)
            || ($s instanceof LoadLocal && !\in_array($this->localKind[$s->name] ?? '', ['a', 'c'], true))) {
            $this->reject('by-ref foreach bound per element over ' . $s->kind, $s->type->toString());
        }
        if ($s instanceof LoadLocal && !$this->isRef($s->name) && (!isset($this->locals[$s->name])
            || ($this->localKind[$s->name] === 'a' ? !$this->ownsBuffer($s->name, false) : !isset($this->ownLocals[$s->name])))) {
            $this->reject('by-ref foreach over borrowed $' . $s->name, $s->type->toString());
        }
        $v = $first->target;
        $pos = $this->f->newVreg();
        $this->emit(new LirOp('const', $pos, [], 0));
        $test = $this->f->newBlock();
        $body = $this->f->newBlock();
        $step = $this->f->newBlock();
        $exit = $this->f->newBlock();
        // a cell subject holding a scalar / an object raises once, before the walk
        $this->bindRefSubject($s, $fe, true);
        $this->br($test);
        $this->start($test);
        $a = $this->bindRefSubject($s, $fe);
        $len = $this->call(ArrayRuntime::LIVE_LEN, [$a], 'i');
        $this->emit(new LirOp('cbr', -1, [$pos, $len], 0, false, '', 'ge', $exit->id, $body->id));
        $this->start($body);
        $this->ownOp($fe->ownDropKey);
        $this->assign($this->local((string)$fe->keyVar), $this->call(ArrayRuntime::KEY_CELL_AT, [$a, $pos], 'c'));
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $step->id;
        $this->pushLoop(-1, -1, -1);
        $this->loopBody($fe->body);
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($step);
        $a2 = $this->bindRefSubject($s, $fe);
        $this->emit(new LirOp('call', $pos, [$a2, $pos, $this->ownExpr($v), $len], 0, false, ArrayRuntime::REF_NEXT));
        $this->br($test);
        $this->start($exit);
    }

    /**
     * The live buffer (borrowed) of a bound-per-element by-ref foreach's subject: an array local / reference, a cell
     * local / reference, a property or static slot (a cell one's array; a null cell answers the empty buffer).
     */
    private function bindRefSubject(Node $s, Node $at, bool $check = false): int
    {
        if ($s instanceof LoadLocal) {
            $w = $this->isRef($s->name) ? $this->boxLoad($this->boxAt($s->name), $this->localKind[$s->name]) : $this->locals[$s->name];
            $cell = $this->localKind[$s->name] === 'c';
        } elseif ($s instanceof ArrayAccess_) {
            // an element: read (a borrow) at each test and step, so the buffer the body's `$v = &$s[$k]` separates or
            // grows is the one walked; a cell element's array is its payload, as below
            $w = $this->expr($s);
            if (self::kind($s->type) === 'c') {
                if ($check) {
                    $this->foreachRefCellCheck($w);
                }
                return $this->aluK('andi', $w, MemoryAbi::CELL_PAYLOAD_MASK);
            }
            $cell = false;
        } elseif ($s instanceof \Compile\Mir\PropertyAccess_) {
            $w = $this->boxLoad($this->propSlotAddr($s, $at), 'c');
            $cell = self::kind($this->refSlotType($this->objClass($s->object), $s->property)) === 'c';
        } else {
            $k = self::kind($s->type);
            $w = $this->boxLoad($this->staticBox($s, $k, $at), $k);
            $cell = $k === 'c';
        }
        if (!$cell) {
            return $w;
        }
        $c = $this->cellElemRead($w);
        if ($check) {
            $this->foreachRefCellCheck($c);
        }
        return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** A cell subject that holds no array raises ({@see foreachRefCellArray}). */
    private function foreachRefCellCheck(int $c): void
    {
        $this->foreachRefCellArray($c);
    }

    /** The co-owner retain of a value a reference slot now holds: a fresh string / array / object moves in. */
    private function refCoOwn(Node $v, int $r, string $k): void
    {
        if ($k === 's' || $k === 'a') {
            $this->coOwn($v, $r);
        } elseif ($k === 'o' && !$this->freshObj($v) && $v->kind !== Node::KIND_NULL_CONST) {
            $this->call(ObjectRuntime::RETAIN, [$r], '');
        }
    }

    private function refIncDec(IncDec $n, bool $value): int
    {
        if ($this->localKind[$n->name] === 'c') {
            // the step's result is fresh (+1 for a string / big step); the slot drops what it displaced — or, for a
            // postfix value (`$x++` of a by-ref untyped param in an arrow fn's return), the site holds it to the
            // statement's end as the expression's value
            $old = $this->refLoad($n->name);
            $this->raiseUsed['TypeError'] = true;
            $d = $this->call(CellRuntime::INCDEC, [$old, $this->kInt($n->op === '-' ? 1 : 0)], 'c');
            $this->trefCheck($this->boxAt($n->name), $d, self::TREF_STEP);
            $this->refPut($n->name, $d);
            if ($value && !$n->prefix) {
                $this->holdCellResult($old);
                return $old;
            }
            $this->cellDrop($old);
            return $d;
        }
        $old = $this->refLoad($n->name);
        $d = $this->checkedInt($n->op === '+' ? 'add' : 'sub', $old, $this->kInt(1));
        $this->refPut($n->name, $d);
        return $value && !$n->prefix ? $old : $d;
    }

    // ── bindings ──────────────────────────────────────────────────────

    /** The count `$name`'s binding can hand to a new holder: its `own`, a static box, or none (-1). */
    private function ownExpr(string $name): int
    {
        if (isset($this->refOwn[$name])) {
            $this->boxAt($name);
            return $this->refOwn[$name];
        }
        // a module cell's static box, or the box a kept by-ref param's caller handed in (this frame holds no count)
        return isset($this->rp->cell[$name]) || isset($this->rp->kept[$name]) ? $this->refAddr[$name] : -1;
    }

    /** `$y = &$x` (§3.3): retain the source's box, release the target's, share the address. */
    private function refAlias(RefAlias_ $n): void
    {
        $t = $n->target;
        $s = $n->source;
        if ($t === $s) {
            return;
        }
        $src = $this->ownExpr($s);
        if ($src >= 0) {
            $this->call(RefRuntime::RETAIN, [$src], '');
        }
        $this->call($this->boxRel($t), [$this->refOwn[$t]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$t], [$this->refAddr[$s]]));
        if ($src >= 0) {
            $this->emit(new LirOp('mov', $this->refOwn[$t], [$src]));
        } else {
            $this->emit(new LirOp('const', $this->refOwn[$t], [], 0));
        }
    }

    /**
     * The value-word address of `C::$p` / `$GLOBALS['x']` as a static box (count-free: `REF_RC_STATIC`), read as
     * value class `$k`; a slot of another class (a `global` binding of another representation) is refused.
     */
    private function staticBox(\Compile\Mir\StaticProp_ $sp, string $k, Node $at): int
    {
        $bt = $this->globalBinding[$sp->global] ?? null;
        if ($this->staticKind($sp->type, $sp->global) !== $k || ($bt !== null && self::kind($bt) !== $k)) {
            $this->rejectNode($at);
        }
        return $this->staticSlot($sp->global, $k);
    }

    /**
     * `$r = &C::$p` (`$r = &$GLOBALS['x']`): `$r` binds the static box (no count to take). `$r = &$a[k]`: the element
     * becomes a REF cell ({@see elemBox}) and `$r` takes a count on its box. Either way the old binding is released.
     */
    private function refAddr(\Compile\Mir\RefAddr_ $n): void
    {
        // (a computed level key, `&self::$cache[$this->resource]`, evaluated once: {@see hoistRefKeys})
        $lv = $n->lvalue instanceof ArrayAccess_ && !$n->lvalue->array->type->isGenerator() ? $this->hoistRefKeys($n->lvalue) : $n->lvalue;
        $t = $n->target;
        if ($lv instanceof ArrayAccess_ && $lv->array->type->isGenerator() && $this->genRefIter !== []) {
            // `foreach (gen() as $k => &$v)` bound per element: the box the by-ref generator yielded (+1)
            $a = $this->genCurBox($this->genRefIter[\count($this->genRefIter) - 1]);
        } elseif ($lv instanceof ArrayAccess_ || $lv instanceof \Compile\Mir\PropertyAccess_) {
            if ($this->localKind[$t] !== 'c') {
                $this->rejectNode($n);
            }
            if ($lv instanceof \Compile\Mir\PropertyAccess_ && self::kind($lv->object->type) === 'c' && $this->ct->classes !== []) {
                // `$r = &mo()->arr` of an erased receiver: the slot's box by class ({@see erasedPropRef}, +1 taken there)
                $a = $this->aluK('andi', $this->erasedPropRef($lv), MemoryAbi::CELL_PAYLOAD_MASK);
            } else {
                $a = $lv instanceof ArrayAccess_ ? $this->elemBox($lv, $n) : $this->propBox($lv, $n);
                $this->call(RefRuntime::RETAIN, [$a], '');
            }
        } elseif ($lv instanceof \Compile\Mir\DynProp_ && $this->localKind[$t] === 'c') {
            $a = $this->dynPropBox($lv);
        } elseif ($lv instanceof \Compile\Mir\StaticProp_) {
            $a = $this->staticBox($lv, $this->localKind[$t], $n);
        } else {
            $this->rejectNode($n);
        }
        $this->call($this->boxRel($t), [$this->refOwn[$t]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$t], [$a]));
        $this->emit(new LirOp('mov', $this->refOwn[$t], [$a]));
    }

    /**
     * The box of element `$lv` of a cell-element array (references.md §3.4): `a_ref_slot` per outer level, then
     * `a_ref_box` promotes the element in place to `cell(REF, box)` (an existing REF answers its box). The root is a
     * local that owns its buffer (a V / S local through a frame slot, reloaded after; an A name through its `addr`).
     * A level whose array is itself a cell element (`[[1, 2]]`: `$m[1][0]`) is separated out of its cell into a frame
     * slot ({@see CellRuntime::SEP}: cell-hinted, a null vivified) and boxed back into the cell after the last level.
     * The box is borrowed from the slot. A raw-channel array cannot hold a REF: refused (plan decision 6).
     * `$open`: walk `$lv` as an outer level too and answer its element slot's address (vivified, a REF deref'd), the
     * walk left open for a write through it; {@see elemChainClose} writes the levels back.
     */
    private function elemBox(ArrayAccess_ $lv, Node $at, bool $open = false, bool $init = true): int
    {
        $root = $lv;
        /** @var ArrayAccess_[] $levels */
        $levels = [];
        while ($root instanceof ArrayAccess_) {
            \array_unshift($levels, $root);
            $root = $root->array;
        }
        if (!$open && $root instanceof \Compile\Mir\PropertyAccess_ && ($root->object instanceof ArrayAccess_ || $root->object instanceof \Compile\Mir\PropertyAccess_)
            && self::kind($root->object->type) === 'c' && self::kind($root->type) === 'c' && $this->ct->classes !== []) {
            // an erased element's property (`$v->vars['prototype']->vars['k']`): the element cell, borrowed, bound as an erased receiver
            $rb = clone $root;
            $rb->object = new LoadLocal($this->bindCellRecv($this->cellOf($root->object)), Type::cell());
            $cur = $rb;
            foreach ($levels as $l) {
                $c = clone $l;
                $c->array = $cur;
                $cur = $c;
            }
            return $this->elemBox($cur, $at);
        }
        if (!$open && $root instanceof \Compile\Mir\PropertyAccess_ && $root->object instanceof LoadLocal && self::kind($root->object->type) === 'c'
            && self::kind($root->type) === 'c' && $this->ct->classes !== []) {
            return $this->erasedElemBox($levels, $root, $at);
        }
        if (self::kind($lv->array->type) === 'o' && self::enumOf($lv->array->type) === null && !$this->ct->isA(\ltrim((string)($lv->array->type->class ?? ''), '\\'), 'ArrayAccess')) {
            // `$this->$name[$k][] = v` of a name that, in this arm, is an object property (one arm per declared name): php's Error
            $cn = \ltrim((string)($lv->array->type->class ?? ''), '\\');
            $this->raiseText('Cannot use object of type ' . ($this->ct->has($cn) ? \ltrim($this->ct->classes[$cn]->display(), '\\') : $cn) . ' as array');
            return $this->kInt(0);
        }
        if ($lv->array instanceof \Compile\Mir\PropertyAccess_ && \in_array(self::kind($lv->array->type), ['i', 'f'], true) && $lv->array->type->class !== 'Ffi\\Ptr') {
            // the arm of a dynamic name whose slot is an int / float: php's Error
            $this->raiseText('Cannot use a scalar value as an array');
            return $this->kInt(0);
        }
        if (self::elemKind($lv->array->type) !== 'c' && self::kind($lv->array->type) !== 'c' && !self::erasedElems($lv->array->type) && !self::cellLevel($lv->array)) {
            // (an erased-element array stores no REF raw: its buffer is cellified in place, {@see refElemAny}, before the element is boxed)
            $this->reject('reference to an element of ' . $lv->array->kind . ' ' . $lv->array->type->toString() . ' (a raw-channel array holds no REF cell)', $at->kind);
        }
        $top = $this->slotTop;
        $fs = -1;
        $name = '';
        /** @var array{0: string, 1: string, 2: int, 3: int}|array{} $put */
        $put = [];
        if ($open && $root instanceof \Compile\Mir\PropertyAccess_ && self::kind($root->object->type) === 'o' && !$this->freshObj($root->object)
            && $this->isBindable($pc = $this->objClass($root->object), $root->property) && $this->hookFn($root->object->type, $root->property, 'get') === ''
            && $this->hookFn($root->object->type, $root->property, 'set') === '') {
            // a write takes no reference: the slot stays raw, its array rides in a frame slot as a cell until written back
            $po = $this->expr($root->object);
            $this->nullGuard($root->object, $po, 'Attempt to modify property "' . $root->property . '" on null');
            $put = [$pc, $root->property, $po, $this->cellFrameSlot()];
            $e = $this->fslot($put[3]);
            $this->emit(new LirOp('st', -1, [$this->boundArrayCell($pc, $root->property, $po), $e], 0));
        } elseif ($root instanceof \Compile\Mir\PropertyAccess_) {
            // a property: its slot (a cell slot holding a REF: the box's value word); a cell slot's array is separated below
            $e = $this->propSlotAddr($root, $at);
        } elseif ($root instanceof \Compile\Mir\StaticProp_) {
            $e = $this->staticBox($root, self::kind($root->type), $at);
        } elseif (!($root instanceof LoadLocal)) {
            $this->reject('reference to an element of ' . $root->kind, $at->kind);
        } elseif ($this->isRef($root->name)) {
            $name = $root->name;
            if (isset($this->rp->scopedVar[$name]) || ($this->localKind[$name] !== 'a' && $this->localKind[$name] !== 'c')) {
                $this->reject('reference to an element of reference $' . $name, $at->kind);
            }
            $e = $this->boxValueAt($this->boxAt($name), $this->localKind[$name]);
        } else {
            $name = $root->name;
            $lk = $this->localKind[$name] ?? '';
            // an array local that owns its buffer, or a cell local that owns its cell (separated below)
            if (!isset($this->locals[$name]) || !(($lk === 'a' && ($this->ownsBuffer($name, false) || $this->refPack($name))) || ($lk === 'c' && isset($this->ownLocals[$name])))) {
                $this->reject('reference to an element of $' . $name, $root->type->toString());
            }
            $fs = $this->fslot($this->cellFrameSlot());
            $this->emit(new LirOp('st', -1, [$this->locals[$name], $fs], 0));
            $e = $fs;
        }
        /** @var int[][] $backs cell slot address, frame slot of the array separated out of it */
        $backs = [];
        // a typed property stored as a cell (Program::$tref) holds a cell whatever the front end types it, a local retyped
        // later (`array $r … $r = 5`) whatever this read of it says
        $cellRoot = ($root instanceof LoadLocal && ($this->localKind[$root->name] ?? '') === 'c') || $root instanceof \Compile\Mir\PropertyAccess_ && isset(Program::$tref[($root->object->type->class ?? '') . '::' . $root->property]);
        foreach ($levels as $l) {
            if (self::kind($l->array->type) === 'c' || self::cellLevel($l->array) || ($cellRoot && $l === $levels[0])) {
                // the slot holds a cell: its array, separated and cell-hinted, rides in a frame slot until written back
                $this->raiseUsed['Error'] = true;
                if ($init) {
                    $this->trefInit($e);
                }
                $sa = $this->call(CellRuntime::SEP, [$this->cellMark($this->boxLoad($e, 'c'))], 'i');
                $s2 = $this->slotTop++;
                $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
                $f2 = $this->fslot($s2);
                $this->emit(new LirOp('st', -1, [$sa, $f2], 0));
                $backs[] = [$e, $s2];
                $e = $f2;
                // the separated array goes back at once: a later level (or its key) may throw past {@see elemChainClose}
                $moved = $this->f->newBlock();
                $kept = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$sa], 0, true, '', 'eq', $kept->id, $moved->id));
                $this->start($moved);
                $this->chainSync($backs, $fs, $name, $put);
                $this->br($kept);
                $this->start($kept);
            }
            if ($l !== $lv || $open) {
                $e = $this->refElemAny($e, $l);
                $this->chainSync($backs, $fs, $name, $put);
                continue;
            }
            [$kk, $key] = $this->refKey($e, $l->index);
            if (self::erasedElems($l->array->type) && self::kind($l->array->type) !== 'c') {
                $this->cellifyBuffer($e);
            }
            $box = $this->call($this->keyed($kk, RefRuntime::BOX, RefRuntime::BOX . '_s', RefRuntime::BOX . '_c'), [$e, $key], 'i');
            $this->freshKey($l->index, $kk, $key);
            $this->stamp($this->boxLoad($e, 'a'), MemoryAbi::ARRAY_ELEM_HINT_CELL);
        }
        if ($open) {
            $this->chainOpen = [$backs, $fs, $name, $top, $put];
            return $e;
        }
        $this->elemChainClose([$backs, $fs, $name, $top, []]);
        return $box;
    }

    /** An element of a cell (or of a cell-elemented array) the front end left typed `unknown` is a cell all the same. */
    private static function cellLevel(Node $a): bool
    {
        if (!($a instanceof ArrayAccess_) || $a->type->kind !== Type::KIND_UNKNOWN) {
            return false;
        }
        $p = $a->array;
        return self::kind($p->type) === 'c' || self::elemKind($p->type) === 'c' || self::cellLevel($p);
    }

    /** Part of an arm key: the init check reads the slot's nullability, its lazy holder and its declaring class off the arm's class. */
    private function armInit(string $cls, string $prop): string
    {
        return $this->ct->classes[$cls]->initChecked($prop) ? ':' . $cls : '';
    }

    /**
     * The element box of `$recv->p[k]…` of an erased receiver (`[$multi, &$rs]` of a destructuring foreach): a switch on
     * the receiver's class, each arm the typed walk of {@see elemBox} on that class's slot (its own type); a class with
     * no such slot raises php's Error.
     * @param ArrayAccess_[] $levels outermost last
     */
    private function erasedElemBox(array $levels, \Compile\Mir\PropertyAccess_ $root, Node $at): int
    {
        $prop = $root->property;
        $key = function (string $cls) use ($prop): string {
            $cd = $this->ct->classes[$cls];
            $meta = $cd->propertyMeta[$prop] ?? null;
            if ($cd->propertyOffset($prop) < 0 || $cd->propertyWidth($prop) !== 8 || ($cd->propertyReadonly[$prop] ?? false)
                || ($cd->propHooks[$prop] ?? null) !== null || ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass))) {
                return 'no';
            }
            return 'slot:' . (string)$cd->propertyOffset($prop) . ':' . $this->refSlotType($cls, $prop)->toString() . (isset(Program::$tref[$cls . '::' . $prop]) ? ':' . $cls : '') . $this->armInit($cls, $prop);
        };
        return $this->cellObjSwitch($this->cellOf($root->object), 'i', $key, function (string $cls, Node $recv, int $cid) use ($key, $prop, $levels, $at): int {
            if ($key($cls) === 'no') {
                $this->raiseClassMsg($cid, 'Cannot pass property ', '::$' . $prop . ' by reference');
                return $this->kInt(0);
            }
            $cur = new \Compile\Mir\PropertyAccess_($recv, $prop, $this->refSlotType($cls, $prop));
            foreach ($levels as $l) {
                $c = clone $l;
                $c->array = $cur;
                $cur = $c;
            }
            return $this->elemBox($cur, $at);
        }, null, 'Attempt to modify property "' . $prop . '" on ');
    }

    /** @var array{0: int[][], 1: int, 2: string, 3: int, 4: array}|null the walk {@see elemBox} left open for a write through its slot */
    private ?array $chainOpen = null;

    /**
     * Close an {@see elemBox} walk: every level separated out of a cell is boxed back into it (innermost first), a
     * V / S root local takes back its frame slot, a bindable property (`[class, property, object, frame slot]`) its array.
     * @param array{0: int[][], 1: int, 2: string, 3: int, 4: array} $st
     */
    private function elemChainClose(array $st): void
    {
        [$backs, $fs, $name, $top, $put] = $st;
        $this->chainSync($backs, $fs, $name, $put);
        $this->slotTop = $top;
    }

    /**
     * The write-back of an {@see elemBox} walk; plain stores, so it may run after every step that moves a buffer.
     * @param int[][] $backs
     * @param array{0: string, 1: string, 2: int, 3: int}|array{} $put
     */
    private function chainSync(array $backs, int $fs, string $name, array $put): void
    {
        for ($i = \count($backs) - 1; $i >= 0; $i--) {
            [$cs, $s2] = $backs[$i];
            $av = $this->boxPayload($this->ldw($this->fslot($s2), 0), MemoryAbi::CELL_TAG_ARRAY);
            $this->boxStore($cs, $av, 'c');
        }
        if ($fs >= 0) {
            $this->emit(new LirOp('ld', $this->locals[$name], [$fs], 0));
        }
        if ($put !== []) {
            $this->boundArrayPut($put[0], $put[1], $put[2], $this->cellMark($this->ldw($this->fslot($put[3]), 0)));
        }
    }

    /**
     * Is `$name` a by-ref pack (`&...$xs`)? Its buffer is the call's temp of REF cells, one per argument: an element
     * reference shares the argument's box and writes nothing the caller sees.
     */
    private function refPack(string $name): bool
    {
        foreach ($this->fd->params as $p) {
            if ($p->name === $name) {
                return $p->refPack || ($p->variadic && $p->byRef);
            }
        }
        return false;
    }

    /** 0: no class holds `$prop` in a cell slot; 1: a cell slot and none of value class `$k`; 2: both. */
    private function cellSlots(string $prop, string $k): int
    {
        $cell = false;
        $own = false;
        foreach ($this->ct->classes as $cls => $cd) {
            if ($cd->propertyOffset($prop) < 0) {
                continue;
            }
            $sk = self::kind($this->refSlotType((string)$cls, $prop));
            $own = $own || $sk === $k;
            $cell = $cell || $sk === 'c';
        }
        return !$cell ? 0 : ($own ? 2 : 1);
    }

    /**
     * A fresh box holding a copy of property read `$read` (the box's value word is the slot the callee writes); its
     * pointer goes to vreg `$held`, and after the call `$store` (its value the local `$tv`) takes it back
     * ({@see DYN_BACK}), so the property's own type and write rules apply.
     */
    private function copyBox(Node $read, int $held): int
    {
        [$c, $raw] = $this->boxNode($read);
        $this->cellCoOwn($read, $c, $raw);
        $box = $this->call(RefRuntime::NEW, [$c], 'i');
        $this->emit(new LirOp('mov', $held, [$box]));
        return $box;
    }

    /**
     * The vreg of {@see copyBox}'s box, 0 (no copy made), with its store back owed: the vreg and the entry whose
     * `postStore` the caller fills. Pushed before the captures, so it runs before they are released.
     * @return array{int, int}
     */
    private function pushCopyBack(): array
    {
        $held = $this->f->newVreg();
        $this->emit(new LirOp('const', $held, [], 0));
        $this->postPush(self::DYN_BACK, -1, false, $held);
        return [$held, \count($this->postName) - 1];
    }

    /**
     * `$x` evaluated once into a temp holding its own count until the call returns (a `__bd` entry). The count rides in a
     * vreg, not a frame slot: a `yield` among the later arguments leaves the native frame, and saves the live vregs.
     */
    private function captureArg(Node $x): LoadLocal
    {
        $k = self::kind($x->type);
        $outer = $this->boxHold;
        $this->boxHold = -1;
        $v = $this->expr($x);
        $this->boxHold = $outer;
        if ($k === 'o' ? !$this->freshObj($x) : ($k === 's' && !$this->freshStr($x))) {
            $this->call($k === 'o' ? ObjectRuntime::RETAIN : Runtime::RETAIN, [$v], '');
        } elseif ($k === 'c' && !$this->cellFresh($x)) {
            $this->cellRetain($v);
        }
        $tmp = '__bd' . (string)$this->biTmp++;
        $this->localKind[$tmp] = $k;
        $this->emit(new LirOp('mov', $this->local($tmp), [$v]));
        $this->postPush($tmp, -1, false);
        return new LoadLocal($tmp, $x->type);
    }

    /**
     * `$o->$name` passed by reference. A writable cell property of the class answers its slot (its box when the
     * callee keeps it), a bag name its element promoted to a box; readonly / hooked names raise, as php. Any other
     * name (typed, undeclared, erased receiver) goes through {@see copyBox}.
     */
    private function dynPropRefAddr(\Compile\Mir\DynProp_ $n, string $cls, bool $keeps): int
    {
        $tv = '__bv' . (string)$this->biTmp++;
        $this->localKind[$tv] = 'c';
        [$held, $at] = $this->pushCopyBack();
        // receiver and name once: the guards, the arms and the store back read the captures
        $n = new \Compile\Mir\DynProp_($this->captureArg($n->object), $this->captureArg($n->name), $n->type);
        $this->postStore[$at] = [$tv, new \Compile\Mir\StoreDynProp_($n->object, $n->name, new LoadLocal($tv, Type::cell()), Type::cell())];
        foreach (\Compile\Mir\Passes\VivifyRefArgs::dynRefGuards($this->ct->classes, $cls, $n->object, $n->name) as $guard) {
            $this->stmt($guard);
        }
        $mark = \count($this->tmpV);
        [$nm, $fresh] = $this->dynName($n->name);
        $d = $this->cellJoinVreg('i');
        // (without REF cells a slot goes in plain: its arm leaves this 0)
        $box = Program::$refCells ? $d : ($this->addrBox[$d] = $this->kInt(0));
        $join = $this->f->newBlock();
        $copy = $this->f->newBlock();
        $cd = $cls === '' ? null : $this->ct->classes[$cls];
        foreach ($cd === null ? [] : $cd->propertyNames as $prop) {
            $meta = $cd->propertyMeta[$prop] ?? null;
            $ro = (bool)($cd->propertyReadonly[$prop] ?? false);
            $hooked = ($cd->propHooks[$prop] ?? []) !== [];
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->strIsLitBytes($nm, $cd->propDisplayName($prop), $hit, $next);
            $this->start($hit);
            if ($ro || $hooked) {
                // (the guards raised for a receiver that has it)
                $this->br($copy);
            } elseif (self::kind($this->refSlotType($cls, $prop)) !== 'c'
                || ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass))) {
                // (a name not visible here raises in the copy's read)
                $this->br($copy);
            } else {
                $pa = new \Compile\Mir\PropertyAccess_($n->object, $prop, Type::cell());
                $this->emit(new LirOp('mov', $d, [$keeps || $this->isBindable($cls, $prop) ? $this->propBox($pa, $n) : $this->propSlotAddr($pa, $n, '', null, true)]));
                $this->br($join);
            }
            $this->start($next);
        }
        if ($cd !== null && $cd->hasBag) {
            $this->late[self::BAGSLOT] = true;
            $s = $this->call(self::BAGSLOT, [$this->expr($n->object)], 'i');
            $bag = $this->call(RefRuntime::BOX . '_s', [$s, $nm], 'i');
            $this->stamp($this->ldw($s, 0), MemoryAbi::ARRAY_ELEM_HINT_CELL);
            $this->holdBox($bag);
            $this->emit(new LirOp('mov', $d, [$bag]));
            if ($box !== $d) {
                $this->emit(new LirOp('mov', $box, [$bag]));
            }
            $this->br($join);
        } else {
            $this->br($copy);
        }
        $this->start($copy);
        $this->emit(new LirOp('mov', $d, [$this->copyBox(new \Compile\Mir\DynProp_($n->object, $n->name, Type::cell()), $held)]));
        if ($box !== $d) {
            $this->emit(new LirOp('mov', $box, [$held]));
        }
        $this->br($join);
        $this->start($join);
        $this->truncTmp($mark);
        if ($fresh) {
            $this->release($nm);
        }
        return $d;
    }

    /**
     * The address of property slot `$p` of a declared class (no hook, no magic, not readonly) on a local's object, read
     * as class `$k` ('' = the slot's own); a cell slot holding a REF answers its box's value word. Null receivers
     * raise php's Error. `$arg`: the address leaves as a by-reference argument, so a cell slot is promoted to its box.
     */
    private function propSlotAddr(\Compile\Mir\PropertyAccess_ $p, Node $at, string $k = '', ?Type $want = null, bool $arg = false): int
    {
        $obj = $p->object;
        if (($obj instanceof \Compile\Mir\ArrayAccess_ || $obj instanceof \Compile\Mir\PropertyAccess_) && self::kind($obj->type) === 'c') {
            // an erased element's property (`f($rs[$id]->prop)`): the element cell, borrowed, bound as an erased receiver
            $p = clone $p;
            $obj = $p->object = new LoadLocal($this->bindCellRecv($this->cellOf($obj)), Type::cell());
        }
        if ($obj instanceof LoadLocal && self::kind($obj->type) === 'c' && $k !== '' && $this->ct->classes !== []) {
            // an erased receiver (`$o->i` of a `mixed $o`): a switch on its class, each class whose slot is of the
            // parameter's class hands that slot's address; any other class raises (php would bind a dynamic / magic one)
            $prop = $p->property;
            $key = function (string $cls) use ($prop, $k): string {
                $cd = $this->ct->classes[$cls];
                $meta = $cd->propertyMeta[$prop] ?? null;
                $bound = $this->isBindable($cls, $prop);
                if ($cd->propertyOffset($prop) < 0 || $cd->propertyWidth($prop) !== 8 || ($cd->propertyReadonly[$prop] ?? false)
                    || ($cd->propHooks[$prop] ?? null) !== null || (isset(Program::$tref[$cls . '::' . $prop]) && !$bound)
                    || self::kind($this->refSlotType($cls, $prop)) !== $k
                    || ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass))) {
                    return 'no';
                }
                return 'slot:' . (string)$cd->propertyOffset($prop) . ($bound ? ':' . $this->trefSym($cls, $prop) : '') . $this->armInit($cls, $prop);
            };
            // a typed-element array slot into an erased array param: the buffer the callee leaves CELL-hinted is converted
            // back after the call (PROP_BACK, as for a typed receiver) — by one class, so every class answering the name
            // must hold that same slot type
            /** @var array<string, Type> $slotTypes */
            $slotTypes = [];
            foreach ($this->ct->classes as $cls => $_) {
                if ($k === 'a' && $key((string)$cls) !== 'no') {
                    $st = $this->slotType((string)$cls, $prop);
                    $slotTypes[$st->toString()] = $st;
                }
            }
            // several slot types: the arm of a class owing a conversion sets its index in a vreg, the post-call
            // entry converts by it (PROP_SEL)
            /** @var Type[] $backs */
            $backs = [];
            foreach ($slotTypes as $s => $st) {
                if (self::typedElems($st) && ($want === null || $want->toString() !== $st->toString())) {
                    $backs[$s] = $st;
                }
            }
            $multi = \count($slotTypes) > 1 && $backs !== [];
            $sel = -1;
            if ($multi) {
                $sel = $this->f->newVreg();
                $this->emit(new LirOp('const', $sel, [], 0));
                $inner = $key;
                $key = fn(string $cls): string => ($g = $inner($cls)) === 'no' ? 'no' : $g . ':' . $this->slotType($cls, $prop)->toString();
            }
            $backIdx = \array_flip(\array_keys($backs));
            $addr = $this->cellObjSwitch($this->cellOf($obj), 'i', $key, function (string $cls, Node $recv, int $cid) use ($key, $prop, $k, $multi, $backIdx, $sel, $arg): int {
                if ($key($cls) === 'no') {
                    $this->raiseClassMsg($cid, 'Cannot pass property ', '::$' . $prop . ' by reference');
                    return $this->kInt(0);
                }
                if ($multi && isset($backIdx[$this->slotType($cls, $prop)->toString()])) {
                    $this->emit(new LirOp('const', $sel, [], $backIdx[$this->slotType($cls, $prop)->toString()] + 1));
                }
                $o = $this->expr($recv);
                if ($k === 'c' && Program::$refCells) {
                    // (the callee may keep it, or bind the slot itself: its box)
                    return $this->slotBox($cls, $prop, $o);
                }
                $this->refInit($cls, $prop, $o);
                return $this->plainAddr($o, $this->slotOf($cls, $prop));
            }, null, 'Attempt to modify property "' . $prop . '" on ');
            if ($k !== 'c' || !Program::$refCells) {
                $this->addrBox[$addr] = self::PLAIN;
            }
            if ($multi) {
                $this->postPush(self::PROP_SEL, -1, false, $addr);
                $this->postSel[\count($this->postName) - 1] = [$sel, \array_values($backs)];
            } elseif ($backs !== []) {
                $this->postPush(self::PROP_BACK, -1, false, $addr, \reset($backs));
            }
            return $addr;
        }
        if ($obj instanceof LoadLocal && ($k === '' || $k === 'c') && $this->refBagProp($p)) {
            // (its box's value word is the slot)
            return $this->boxValueAt($this->bagBox($p), 'c');
        }
        if (!($obj instanceof LoadLocal || $obj instanceof \Compile\Mir\ArrayAccess_ || $obj instanceof \Compile\Mir\PropertyAccess_) || self::kind($obj->type) !== 'o' || $this->freshObj($obj)
            || $this->magicFn($obj->type, $p->property, '__get') !== '' || $this->hookFn($obj->type, $p->property, 'get') !== ''
            || $this->hookFn($obj->type, $p->property, 'set') !== '') {
            $this->reject('reference to property ' . $p->property . ' of ' . $obj->kind, $at->kind);
        }
        $c = $this->objClass($obj);
        $pk = self::kind($this->refSlotType($c, $p->property));
        for ($x = $c; $x !== '' && $this->ct->has($x); $x = $this->ct->classes[$x]->parent) {
            if ($this->ct->classes[$x]->propertyReadonly[$p->property] ?? false) {
                $this->reject('reference to readonly property ' . $p->property, $at->kind);
            }
        }
        if ($k !== '' && $pk !== $k) {
            $this->reject('reference to property ' . $c . '::$' . $p->property . ' of another value class', $pk . '/' . $k);
        }
        $o = $this->expr($obj);
        $this->nullGuard($obj, $o, 'Attempt to modify property "' . $p->property . '" on null');
        if ($pk === 'c' && $arg && Program::$refCells) {
            return $this->slotBox($c, $p->property, $o);
        }
        $a = $this->slotRef($c, $p->property, $o);
        if ($pk === 'c') {
            $this->slotDeref($a);
        }
        return $a;
    }

    /** Is `$p` a dynamic property ({@see LowerBags::bagProp}) a reference can bind (no `__get`)? */
    private function refBagProp(\Compile\Mir\PropertyAccess_ $p): bool
    {
        return $this->bagProp($p->object->type, $p->property) && $this->magicFn($p->object->type, $p->property, '__get') === '' && !$this->freshObj($p->object);
    }

    /** The box of dynamic property `$p` ({@see refBagProp}): its bag element promoted to a REF cell. */
    private function bagBox(\Compile\Mir\PropertyAccess_ $p): int
    {
        $o = $this->expr($p->object);
        $this->nullGuard($p->object, $o, 'Attempt to modify property "' . $p->property . '" on null');
        $this->late[self::BAGSLOT] = true;
        $s = $this->call(self::BAGSLOT, [$o], 'i');
        $box = $this->call(RefRuntime::BOX . '_s', [$s, $this->lit($p->property)], 'i');
        $this->stamp($this->ldw($s, 0), MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $this->holdBox($box);
        return $box;
    }

    /** A cell slot address `$a` holding a REF becomes its box's value word. */
    private function slotDeref(int $a): void
    {
        if (!Program::$refCells) {
            return;
        }
        $this->derefSlot($a, true);
    }

    /**
     * The box of cell property `$p` (references.md §3.4): the slot promoted in place to `cell(REF, box)`. A typed
     * property a reference is taken to is stored as a cell ({@see Program::$tref}); its new box carries a type source.
     */
    private function propBox(\Compile\Mir\PropertyAccess_ $p, Node $at): int
    {
        $obj = $p->object;
        if (!($obj instanceof LoadLocal || $obj instanceof \Compile\Mir\PropertyAccess_ || $obj instanceof \Compile\Mir\ArrayAccess_) || self::kind($obj->type) !== 'o' || $this->freshObj($obj)
            || $this->magicFn($obj->type, $p->property, '__get') !== '' || $this->hookFn($obj->type, $p->property, 'get') !== ''
            || $this->hookFn($obj->type, $p->property, 'set') !== '') {
            $this->reject('reference to property ' . $p->property . ' of ' . $obj->kind, $at->kind);
        }
        if ($this->refBagProp($p)) {
            return $this->bagBox($p);
        }
        $c = $this->objClass($obj);
        if (self::kind($this->refSlotType($c, $p->property)) !== 'c') {
            $this->reject('reference to typed property ' . $c . '::$' . $p->property, $this->slotType($c, $p->property)->toString());
        }
        $o = $this->expr($obj);
        $this->nullGuard($obj, $o, 'Attempt to modify property "' . $p->property . '" on null');
        return $this->slotBox($c, $p->property, $o);
    }

    /** The address of slot `$c::$prop` of `$o` for a reference to it; a bindable one is bound: a cell from here on. */
    private function slotRef(string $c, string $prop, int $o): int
    {
        if ($this->isBindable($c, $prop)) {
            $this->bindSlot($c, $prop, $o);
        } else {
            $this->refInit($c, $prop, $o);
        }
        return $this->plainAddr($o, $this->plainOf($c, $prop));
    }

    /** The box of cell slot `$c::$prop` of `$o`, promoted in place; a typed slot's new box carries its type source (§10). */
    private function slotBox(string $c, string $prop, int $o): int
    {
        $a = $this->slotRef($c, $prop, $o);
        $box = isset(Program::$tref[$c . '::' . $prop])
            ? $this->call(RefRuntime::T_SLOT, [$a, $this->adrSym($this->trefSym($c, $prop))], 'i')
            : $this->call(RefRuntime::SLOT_BOX, [$a], 'i');
        $this->holdBox($box);
        return $box;
    }

    /**
     * `$t = &$o->$name` of a by-ref foreach (`$o` a local): the box (+1) of the array property the name picks in the
     * receiver's class ({@see \Compile\Mir\Module::$dynRefProps}: a cell slot), or of its bag element. Any other name (a
     * scalar or invisible property, `__get`, undefined) gives a fresh box of what reading it answers, as php binds a
     * temporary: the loop then raises for what is no array.
     */
    private function dynPropBox(\Compile\Mir\DynProp_ $n): int
    {
        $obj = $n->object;
        $mark = \count($this->tmpV);
        $cls = $obj->type->kind === Type::KIND_OBJ && !$this->reboundThis($obj) ? \ltrim($obj->type->class ?? '', '\\') : '';
        $c = $this->cellOf($obj);
        [$nm, $fresh] = $this->dynName($n->name);
        /** @var array<string, array<string, string>> $slots class → prop → its arm: 's' the slot, 'v' a read, else php's Error text */
        $slots = [];
        $key = function (string $k) use (&$slots): string {
            $cd = $this->ct->classes[$k];
            $sig = $cd->hasBag && $this->ct->methodFn($k, '__get') === '' ? 'bag' : '';
            $slots[$k] = [];
            foreach ($cd->propertyNames as $p) {
                $meta = $cd->propertyMeta[$p] ?? null;
                $arm = 'v';
                if (($meta === null || $this->visibleFrom($meta->visibility, $meta->declaringClass)) && !isset($cd->virtualProps[$p])) {
                    $at = $cd->display() . '::$' . $cd->propDisplayName($p);
                    if ($cd->propertyReadonly[$p] ?? false) {
                        $arm = 'Cannot indirectly modify readonly property ' . $at;
                    } elseif (($cd->propHooks[$p] ?? []) !== []) {
                        $arm = 'Indirect modification of ' . $at . ' is not allowed';
                    } elseif (\Compile\Mir\Passes\VivifyRefArgs::bindsArray($this->ct->classes, $cd, (string)$p)) {
                        $arm = 's';
                        if ($cd->propertyWidth($p) !== 8 || self::kind($this->refSlotType($k, $p)) !== 'c') {
                            $this->reject('reference to property ' . $at . ' by a computed name', $this->slotType($k, $p)->toString());
                        }
                    }
                }
                $slots[$k][$p] = $arm;
                if ($arm !== 'v' || $sig !== '') {
                    $sig .= '|' . $cd->propDisplayName($p) . ':' . $arm;
                    $sig .= $arm !== 's' ? '' : (string)$cd->propertyOffset($p)
                        . (isset(Program::$tref[$k . '::' . $p]) ? $this->trefSym($k, $p) : '') . ($cd->initChecked($p) ? $k : '');
                }
            }
            return $sig;
        };
        $box = $this->cellObjSwitch($c, 'i', $key, function (string $k, Node $recv, int $cid) use (&$slots, $nm): int {
            $cd = $this->ct->classes[$k];
            $bag = $cd->hasBag && $this->ct->methodFn($k, '__get') === '';
            $d = $this->f->newVreg();
            $join = $this->f->newBlock();
            $o = $this->expr($recv);
            foreach ($slots[$k] as $p => $arm) {
                $p = (string)$p;
                if ($arm === 'v' && !$bag) {
                    continue;
                }
                $hit = $this->f->newBlock();
                $next = $this->f->newBlock();
                $this->strIsLit($nm, $cd->propDisplayName($p), $hit, $next);
                $this->start($hit);
                if ($arm === 's') {
                    $b = $this->slotBox($k, $p, $o);
                    $this->call(RefRuntime::RETAIN, [$b], '');
                    $this->emit(new LirOp('mov', $d, [$b]));
                } else {
                    if ($arm !== 'v') {
                        $this->raiseText($arm);
                    }
                    $this->emit(new LirOp('const', $d, [], 0));
                }
                $this->br($join);
                $this->start($next);
            }
            if ($bag) {
                $this->late[self::BAGSLOT] = true;
                $s = $this->call(self::BAGSLOT, [$o], 'i');
                $b = $this->call(RefRuntime::BOX . '_s', [$s, $nm], 'i');
                $this->stamp($this->ldw($s, 0), MemoryAbi::ARRAY_ELEM_HINT_CELL);
                $this->call(RefRuntime::RETAIN, [$b], '');
                $this->emit(new LirOp('mov', $d, [$b]));
            } else {
                $this->emit(new LirOp('const', $d, [], 0));
            }
            $this->br($join);
            $this->start($join);
            return $d;
        }, function () use ($c, $nm): int {
            $this->raiseParts('Error', [[$this->lit('Attempt to modify property "'), 's'], [$nm, 's'], [$this->lit('" on '), 's'], [$c, 'v']]);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }, '', $this->ct->has($cls) ? $cls : '');
        $copy = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$box], 0, true, '', 'eq', $copy->id, $go->id));
        $this->start($copy);
        $read = new \Compile\Mir\DynProp_($obj, $this->strLocal($nm), Type::cell());
        [$v, $raw] = $this->boxNode($read);
        $this->cellCoOwn($read, $v, $raw);
        $this->emit(new LirOp('mov', $box, [$this->call(RefRuntime::NEW, [$v], 'i')]));
        $this->br($go);
        $this->start($go);
        $this->truncTmp($mark);
        if ($fresh) {
            $this->release($nm);
        }
        return $box;
    }

    /**
     * A REF cell (`RefCell_`: `[&$x]`, `$a[] = &$x`, `$a[k] = &$x`), fresh (+1 on its box): a local's frame box or
     * module cell, an element promoted by {@see elemBox}, a static property's static box.
     */
    private function refCellExpr(\Compile\Mir\RefCell_ $n): int
    {
        $src = $n->refSource;
        if ($src instanceof LoadLocal) {
            $name = $src->name;
            $box = !$this->isRef($name) || isset($this->rp->nonBox[$name]) ? -1 : $this->ownExpr($name);
            if ($box < 0 || $this->localKind[$name] !== 'c') {
                $this->reject('ref_cell of $' . $name . ' (a by-ref param / element binding, or not a cell)', $src->type->toString());
            }
        } elseif ($src instanceof ArrayAccess_) {
            $box = $this->elemBox($this->hoistRefKeys($src), $n);
        } elseif ($src instanceof \Compile\Mir\PropertyAccess_ && self::kind($src->object->type) === 'c' && $this->ct->classes !== []) {
            return $this->erasedPropRef($src);
        } elseif ($src instanceof \Compile\Mir\PropertyAccess_) {
            $box = $this->propBox($src, $n);
        } elseif ($src instanceof \Compile\Mir\StaticProp_) {
            $box = $this->staticBox($src, 'c', $n);
        } else {
            $this->rejectNode($n);
        }
        $this->call(RefRuntime::RETAIN, [$box], '');
        return $this->boxPayload($box, MemoryAbi::CELL_TAG_REF);
    }

    /**
     * A fresh REF cell of property `$p` of an erased receiver: a switch on its class. A class whose `$p` is a cell slot
     * (untyped, or typed and kept as a cell: {@see trefMarkErased}) hands that slot's box; any other (readonly, hooked,
     * invisible, dynamic / magic) a box of the property's value, which a by-ref target writes to no one.
     */
    private function erasedPropRef(\Compile\Mir\PropertyAccess_ $p): int
    {
        $prop = $p->property;
        $key = function (string $cls) use ($prop): string {
            $cd = $this->ct->classes[$cls];
            $meta = $cd->propertyMeta[$prop] ?? null;
            if ($cd->propertyOffset($prop) < 0 || $cd->propertyWidth($prop) !== 8 || ($cd->propertyReadonly[$prop] ?? false)
                || ($cd->propHooks[$prop] ?? null) !== null || self::kind($this->refSlotType($cls, $prop)) !== 'c'
                || ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass))) {
                return 'no';
            }
            return 'slot:' . (string)$cd->propertyOffset($prop) . (isset(Program::$tref[$cls . '::' . $prop]) ? ':' . $this->trefSym($cls, $prop) : '') . $this->armInit($cls, $prop);
        };
        return $this->cellObjSwitch($this->cellOf($p->object), 'i', $key, function (string $cls, Node $recv, int $cid) use ($key, $prop, $p): int {
            if ($key($cls) === 'no') {
                [$c, $raw] = $this->boxNode(new \Compile\Mir\PropertyAccess_($p->object, $prop, Type::cell()));
                $this->cellCoOwn($p, $c, $raw);
                return $this->boxPayload($this->call(RefRuntime::NEW, [$c], 'i'), MemoryAbi::CELL_TAG_REF);
            }
            $o = $this->expr($recv);
            $box = $this->slotBox($cls, $prop, $o);
            $this->call(RefRuntime::RETAIN, [$box], '');
            return $this->boxPayload($box, MemoryAbi::CELL_TAG_REF);
        }, null, 'Attempt to modify property "' . $prop . '" on ');
    }

    /** `$r = &f()`: the callee hands back an owned box (+1), which becomes `$r`'s binding. */
    private function refBind(RefBind_ $n): void
    {
        $call = $n->call;
        if (self::kind($call->type) !== $this->localKind[$n->target] && !isset($this->rp->cellRetBound[$n->target])) {
            $this->rejectNode($n);
        }
        if ($call instanceof Call) {
            $b = $this->userCall($call, true);
        } elseif ($call instanceof \Compile\Mir\MethodCall_ || $call instanceof \Compile\Mir\StaticCall_) {
            $this->refRaw = true;
            $b = $this->exprOf($call);
            if ($this->refRaw) {
                $this->rejectNode($n);
            }
        } elseif ($call instanceof \Compile\Mir\Invoke_ && $call->argNames === [] && !self::hasSpread($call->args)) {
            // `$r = &$f()` (MemoryAbi::THUNK_REF_ARGC): a REF cell's box is bound; any other value goes into a fresh box
            $cfn = (string)($call->callee->type->class ?? '');
            $cfd = $this->callees[$cfn] ?? null;
            if ($call->callee->type->kind === Type::KIND_OBJ && $cfd !== null && \str_starts_with($cfn, '__closure_') && RefPlan::retBox($cfd)
                && self::retBoxKind($cfd) === 'c') {
                // a known by-ref closure whose box holds a cell (a slot's): called directly, its box bound
                $b = $this->invokeClosure($call, true);
                $this->call($this->boxRel($n->target), [$this->refOwn[$n->target]], '');
                $this->emit(new LirOp('mov', $this->refAddr[$n->target], [$b]));
                $this->emit(new LirOp('mov', $this->refOwn[$n->target], [$b]));
                return;
            }
            $this->dynRefRet = true;
            $c = $call->callee->type->kind === Type::KIND_OBJ ? $this->cellOf($call) : $this->invokeDyn($call);
            $this->dynRefRet = false;
            $b = $this->f->newVreg();
            $isRef = $this->f->newBlock();
            $plain = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->refTest($c, $isRef, $plain);
            $this->start($isRef);
            $this->emit(new LirOp('mov', $b, [$this->refBoxOf($c)]));
            $this->br($join);
            $this->start($plain);
            $this->emit(new LirOp('mov', $b, [$this->call(RefRuntime::NEW, [$c], 'i')]));
            $this->br($join);
            $this->start($join);
        } else {
            $this->rejectNode($n);
        }
        $this->call($this->boxRel($n->target), [$this->refOwn[$n->target]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$n->target], [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$n->target], [$b]));
    }

    /**
     * The by-ref method call being lowered for `$r = &$o->m()` keeps its box: set by {@see refBind}, taken (and
     * cleared) by the first method / static call lowered after it ({@see takeRefRaw}).
     */
    private bool $refRaw = false;

    private function takeRefRaw(): bool
    {
        $r = $this->refRaw;
        $this->refRaw = false;
        return $r;
    }

    /** The value class of the box by-ref function `$fd` hands out: a cell for a slot's box ({@see Program::$cellRet}). */
    private static function retBoxKind(FunctionDef $fd): string
    {
        return isset(Program::$cellRet[$fd->name]) ? 'c' : self::kind($fd->returnType);
    }

    /** A by-ref function's box in value context: borrow the value, take a count on it, give the box back. */
    private function derefResult(Node $n, int $box, ?FunctionDef $fd = null): int
    {
        if ($fd !== null && isset(Program::$cellRet[$fd->name])) {
            // a slot's box holds a cell: the value converted to the call's class
            $c = $this->cellElemRead($this->boxLoad($box, 'c'));
            $this->cellRetain($c);
            $this->call(RefRuntime::REL . '_c', [$box], '');
            return $this->cellResult($n->type, $c);
        }
        $k = self::kind($n->type);
        $d = $this->boxLoad($box, $k);
        if ($k !== 'f') {
            if ($k === 's') {
                $this->call(Runtime::RETAIN, [$d], '');
            } elseif ($k === 'a') {
                $this->call(ArrayRuntime::RETAIN, [$d], '');
            } elseif ($k === 'o') {
                $this->call(ObjectRuntime::RETAIN, [$d], '');
            } elseif ($k === 'c') {
                $d = $this->cellElemRead($d);
                $this->call(CellRuntime::RETAIN, [$d], '');
            } elseif ($k !== 'i') {
                $this->rejectNode($n);
            }
        }
        $sym = $this->boxRelFor($n->type, $k);
        if ($sym === null) {
            $this->rejectNode($n);
        }
        $this->call($sym, [$box], '');
        return $d;
    }

    /**
     * `return $x` from a by-ref function: an owned box (+1). A module cell or a frame box is handed out
     * with a count; any other value goes into a fresh box (php: a reference to a dying local is a copy).
     */
    private function refReturnBox(Node $v): int
    {
        $k = self::retBoxKind($this->fd);
        if ($v instanceof LoadLocal && $this->isRef($v->name)) {
            $src = isset($this->rp->nonBox[$v->name]) ? -1 : $this->ownExpr($v->name);
            if ($src < 0) {
                $this->reject('return by reference of $' . $v->name . ' (a by-ref param / element binding: needs REF cells, step 7)', '');
            }
            if ($k === 'c' && $this->localKind[$v->name] !== 'c') {
                // the function also returns a slot's box (a cell): every box it hands out must hold one
                $this->reject('return by reference of $' . $v->name . ' beside a property / element slot', $v->type->toString());
            }
            $this->call(RefRuntime::RETAIN, [$src], '');
            return $src;
        }
        $u = self::under($v);
        if ($u instanceof \Compile\Mir\StaticProp_) {
            // the static box itself (its count is static: nothing to take)
            return $this->staticBox($u, $k, $v);
        }
        if ($u instanceof \Compile\Mir\PropertyAccess_ && $k === 'c' && $this->reboundThis($u->object) && $this->ct->classes !== []) {
            // `fn &() => $this->p` a bind may hand another class's object: the slot of the bound object's class, by its
            // class id (an owned REF cell: its box keeps the count), as an erased receiver's reference
            $this->anyVis = true;
            $r = $this->erasedPropRef($u);
            $this->anyVis = false;
            return $this->refBoxOf($r);
        }
        if ($u instanceof \Compile\Mir\PropertyAccess_ || $u instanceof ArrayAccess_) {
            // php hands out a reference to the slot itself: its box (borrowed from the slot), with a count
            $box = $u instanceof ArrayAccess_ ? $this->elemBox($u, $v) : $this->propBox($u, $v);
            $this->call(RefRuntime::RETAIN, [$box], '');
            return $box;
        }
        if ($k === 'c') {
            // php: a reference to a dying local / temporary is a copy; the box co-owns the cell
            return $this->call(RefRuntime::NEW, [$this->cellElemWord($v)], 'i');
        }
        if ($k === '' || self::kind($v->type) !== $k) {
            $this->rejectNode($v);
        }
        $r = $k === 'f' ? $this->asF($v) : $this->expr($v);
        $this->refCoOwn($v, $r, $k);
        if ($k === 'f') {
            $w = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $w, [$r]));
            $r = $w;
        }
        return $this->call(RefRuntime::creator($k, $this->fd->returnType), [$r], 'i');
    }

    /** `unset($x)` of an A name: the binding is broken, the name is a fresh variable (a scoped foreach var: nothing). */
    private function refUnset(string $name): void
    {
        if (isset($this->unboundFlag[$name])) {
            $this->emit(new LirOp('const', $this->unboundFlag[$name], [], 1));
        }
        if (isset($this->rp->scopedVar[$name]) && !isset($this->refOwn[$name])) {
            return;
        }
        if (isset($this->rp->cell[$name]) && $this->fn === '__main') {
            // the main scope's name IS the global: no frame holds it while main runs, so dropping the value is
            // the unset (a later `global $x` sees null). An alias in main would keep the value: refused
            if (isset($this->rp->mainAliased[$name])) {
                $this->reject('unset of module cell $' . $name . ' aliased in the main scope', '');
            }
            $k = $this->localKind[$name];
            // (an object's null is the null pointer: a null constant, not the int 0 an object slot refuses)
            $this->refStore(new StoreLocal($name, $k === 'c' || $k === 'o' ? new \Compile\Mir\NullConst(Type::null_())
                : ($k === 's' ? new \Compile\Mir\StringConst('', Type::string_()) : new \Compile\Mir\IntConst(0, Type::int_())), $this->rp->binding[$name] ?? Type::unknown()));
            return;
        }
        $this->call($this->boxRel($name), [$this->refOwn[$name]], '');
        if (isset($this->lazyBox[$name])) {
            $this->emit(new LirOp('const', $this->refAddr[$name], [], 0));
            $this->emit(new LirOp('const', $this->refOwn[$name], [], 0));
            return;
        }
        $b = $this->newBox($this->localKind[$name], $this->rp->binding[$name] ?? null);
        $this->emit(new LirOp('mov', $this->refAddr[$name], [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$name], [$b]));
    }

    /** `static $x = init;`: once, guarded by a writable word; a `global` decl binds at entry and emits nothing. */
    private function staticDecl(StaticLocalDecl_ $n): void
    {
        if ($n->guard === '' || $n->init === null) {
            return;
        }
        $g = $this->adrSym($this->cellSym($n->guard, 'i'));
        $flag = $this->ldw($g, -MemoryAbi::REF_MAGIC_OFFSET);
        $init = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$flag], 0, true, '', 'ne', $done->id, $init->id));
        $this->start($init);
        $this->refStore(new StoreLocal($n->name, $n->init, $n->type));
        $this->emit(new LirOp('st', -1, [$this->kInt(1), $g], -MemoryAbi::REF_MAGIC_OFFSET));
        $this->start($done);
    }

    // ── by-ref arguments ──────────────────────────────────────────────

    /**
     * The address a by-ref parameter `$p` receives for argument `$a` (§3.3): an A name's `addr`; an S
     * local copied into a frame slot (copied back by {@see refCopyBack}); an element of a V/S local through
     * `a_ref_slot` chained per level, the base in a frame slot (pinned-base rule: nothing the callee can
     * reach relocates that buffer during the call).
     */
    /**
     * An element argument by reference whose level keys are computed (`f($b[$x . 'trace'])`): each such key evaluated
     * once, outermost first as php does, into a synthetic local the binding's walk reads again; a fresh string key is
     * held by the site (until the statement runs again or the frame ends), past any write-back after the call.
     */
    private function hoistRefKeys(Node $a): Node
    {
        if (!($a instanceof ArrayAccess_)) {
            return $a;
        }
        /** @var ArrayAccess_[] $chain innermost level last */
        $chain = [];
        for ($b = $a; $b instanceof ArrayAccess_; $b = $b->array) {
            $chain[] = $b;
        }
        $impure = false;
        foreach ($chain as $lv) {
            $ix = $lv->index;
            if (!($ix instanceof LoadLocal || $ix instanceof \Compile\Mir\IntConst || $ix instanceof \Compile\Mir\StringConst || $ix->kind === Node::KIND_NULL_CONST
                || self::pureKeyExpr($ix))) {
                $impure = true;
            }
        }
        if (!$impure) {
            return $a;
        }
        $inner = $chain[\count($chain) - 1]->array;
        for ($i = \count($chain) - 1; $i >= 0; $i--) {
            $c = clone $chain[$i];
            $c->array = $inner;
            $ix = $c->index;
            if (!($ix instanceof LoadLocal || $ix instanceof \Compile\Mir\IntConst || $ix instanceof \Compile\Mir\StringConst || $ix->kind === Node::KIND_NULL_CONST
                || self::pureKeyExpr($ix))) {
                $kk = $this->keyKind($ix);
                $kv = $this->expr($ix);
                if ($kk === 's' && $this->freshStr($ix)) {
                    $this->holdCellResult($this->boxPayload($kv, MemoryAbi::CELL_TAG_PTR));
                } elseif ($kk === 'c' && $this->cellOwned($ix)) {
                    $this->holdCellResult($kv);
                }
                $kn = "\0rkey" . (string)$this->nCellRecv++;
                $this->locals[$kn] = $kv;
                $this->localKind[$kn] = $kk;
                $c->index = new LoadLocal($kn, $ix->type);
            }
            $inner = $c;
        }
        return $inner;
    }

    private function refArg(Param $p, Node $a, ?FunctionDef $ctx = null, int $pi = 0, int $line = 0): int
    {
        // (a by-reference argument nested in another's receiver or name holds its own box only)
        $outer = $this->boxHold;
        $this->boxHold = -1;
        $addr = $this->refArgAddr($p, $a, $ctx, $pi, $line);
        $this->boxHold = $outer;
        if ($ctx === null || self::kind($a->type) !== 'c' || !isset(self::$cellArrayRef[$ctx->name . ':' . $p->name])) {
            return $addr;
        }
        // an `array` parameter natively a cell ({@see LowerClosures::cellAliased}): php's TypeError for another value
        $c = $this->cellElemRead($this->boxLoad($addr, 'c'));
        $ok = $this->f->newBlock();
        $bad = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ok->id, $bad->id));
        $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
        if ($nul) {
            $this->start($bad);
            $bad = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $ok->id, $bad->id));
        }
        $saved = $this->enterCold($bad);
        $this->raiseVal('TypeError', $this->fnDisplay($ctx) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type ' . ($nul ? '?' : '') . 'array, ', $c,
            ' given' . (!$ctx->isPrelude && $this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : ''));
        $this->cur = $saved;
        $this->start($ok);
        return $addr;
    }

    /** Builtins with an array by reference that run no user code and keep no reference: an unbound slot goes in as it is. */
    private const IN_PLACE = ['array_push'];
    /** @var array<int, bool> a {@see postSrc} vreg that is 0 when the entry owes nothing ({@see inPlaceArg}) */
    private array $postOpt = [];
    /** @var Node[] the arguments after the by-reference one being lowered */
    private array $refRest = [];
    /** What {@see inPlaceArg} or {@see refConvert} leaves to run once those are evaluated */
    private ?\Closure $refLate = null;

    /**
     * Array property `$root` of bindable slot `$c::$prop` handed to an {@see IN_PLACE} builtin: the slot's address while it is
     * raw, once bound a scratch converted from and back into its box. Each arm's conversion after the call tests its source.
     * Taken after the other arguments ({@see $refLate}): their code may bind the slot or write the array.
     * ponytail: so php's Error for an uninitialized slot comes after they ran, not before.
     * ponytail: an argument that binds the slot to another reference has the builtin write that one, php the array it held (#1179).
     */
    private function inPlaceArg(\Compile\Mir\PropertyAccess_ $root, string $c, Param $p, FunctionDef $ctx, int $pi, int $line): int
    {
        $prop = $root->property;
        $o = $this->expr($root->object);
        $this->nullGuard($root->object, $o, 'Attempt to modify property "' . $prop . '" on null');
        $addr = $this->f->newVreg();
        $this->refLate = function () use ($addr, $o, $c, $prop, $p, $ctx, $pi, $line): void {
            $this->emit(new LirOp('mov', $addr, [$this->inPlaceAddr($o, $c, $prop, $p, $ctx, $pi, $line)]));
        };
        return $addr;
    }

    /** Are `$args` literals, locals and lists of them: nothing of the program runs when they are evaluated? @param Node[] $args */
    private static function plainArgs(array $args): bool
    {
        foreach ($args as $a) {
            if ($a instanceof \Compile\Mir\ArrayLit) {
                foreach (\Compile\Mir\Walk::children($a) as $e) {
                    if (!self::plainArgs([$e])) {
                        return false;
                    }
                }
                continue;
            }
            if (!($a instanceof LoadLocal || $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\StringConst || $a instanceof \Compile\Mir\FloatConst
                || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\NullConst)) {
                return false;
            }
        }
        return true;
    }

    /** The word {@see inPlaceArg} passes, for object `$o`. */
    private function inPlaceAddr(int $o, string $c, string $prop, Param $p, FunctionDef $ctx, int $pi, int $line): int
    {
        $off = $this->plainOf($c, $prop);
        $raw = $this->f->newVreg();
        $src = $this->f->newVreg();
        $this->emit(new LirOp('const', $raw, [], 0));
        $this->emit(new LirOp('const', $src, [], 0));
        $this->postOpt[$raw] = $this->postOpt[$src] = true;
        $this->addrBox[$raw] = self::PLAIN;
        $pt = $this->rawType($c, $prop);
        if (self::typedElems($pt) && !self::typedElems($p->type)) {
            $this->postPush(self::PROP_BACK, -1, false, $raw, $pt);
        }
        $mask = 1 << ($this->ct->classes[$c]->initMapBit($prop) % MemoryAbi::INIT_MAP_WORD_BITS);
        $unset = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->initedWord($c, $prop, $o), $mask)], 0, true, '', 'eq', $unset->id, $ok->id));
        $this->start($unset);
        // (before the arms: a lazy ghost's initializer or `__get` may bind it)
        $this->inSlotMode($c, $prop, 'raw', function () use ($c, $prop, $o): int {
            $this->refInit($c, $prop, $o);
            return -1;
        });
        $this->br($ok);
        $this->start($ok);
        return $this->slotArms($c, $prop, $o, function () use ($o, $off, $raw): int {
            $this->emit(new LirOp('addi', $raw, [$o], $off, true));
            return $raw;
        }, function () use ($o, $off, $src, $p, $ctx, $pi, $line): int {
            $this->emit(new LirOp('mov', $src, [$this->boundAddr($o, $off)]));
            return $this->refConvert($src, $p, $ctx, $pi, $line);
        }, null, 'i');
    }

    /** Box `$box`, one count of it the call's: given back by `$rel` after the call. */
    private function callBox(int $box, string $rel): int
    {
        $tmp = '__bk' . (string)$this->biTmp++;
        $this->localKind[$tmp] = 'i';
        $this->bkRel[$tmp] = $rel;
        $this->emit(new LirOp('mov', $this->local($tmp), [$box]));
        $this->postPush($tmp, -1, false);
        return $box;
    }

    /** The vreg taking the count of the box the address being lowered lies in ({@see heldAddr}); -1: none */
    private int $boxHold = -1;

    /** The box of a property or an element handed by reference, held by the call: a later argument or the callee may unset the slot. */
    private function heldBox(int $box): int
    {
        $this->call(RefRuntime::RETAIN, [$box], '');
        return $this->callBox($box, (string)RefRuntime::relFor('cell'));
    }

    /**
     * Property address `$addr` for a by-reference argument: when it lies in a box (a slot holding a reference, a bag
     * element) the call holds that box, as {@see heldBox}. The count's vreg is 0 on a path through no box.
     */
    private function heldAddr(\Closure $addr): int
    {
        $tmp = '__bk' . (string)$this->biTmp++;
        $this->localKind[$tmp] = 'i';
        $held = $this->local($tmp);
        $this->emit(new LirOp('const', $held, [], 0));
        $this->bkRel[$tmp] = (string)RefRuntime::relFor('cell');
        $this->postPush($tmp, -1, false);
        $outer = $this->boxHold;
        $this->boxHold = $held;
        $a = $addr();
        $this->boxHold = $outer;
        return $a;
    }

    /** {@see heldAddr}: take the call's count of `$box`. */
    private function holdBox(int $box): void
    {
        if ($this->boxHold >= 0) {
            $this->call(RefRuntime::RETAIN, [$box], '');
            $this->emit(new LirOp('mov', $this->boxHold, [$box]));
        }
    }

    private function refArgAddr(Param $p, Node $a, ?FunctionDef $ctx, int $pi, int $line): int
    {
        $pk = self::kind($p->type);
        $a = $this->hoistRefKeys($a);
        $root = $a;
        /** @var ArrayAccess_[] $levels */
        $levels = [];
        while ($root instanceof ArrayAccess_) {
            \array_unshift($levels, $root);
            $root = $root->array;
        }
        if ($root instanceof \Compile\Mir\StaticProp_ && $levels === [] && $pk !== 'c' && $pk !== ''
            && $this->staticKind($root->type, $root->global) === 'c' && !isset($this->globalBinding[$root->global])) {
            // a cell static (`static::$stack`) into a typed param (`array_pop`'s array): converted through a scratch,
            // written back as a cell ({@see refConvert})
            return $this->refConvert($this->staticBox($root, 'c', $a), $p, $ctx, $pi, $line);
        }
        if ($root instanceof \Compile\Mir\StaticProp_ && $levels === [] && $pk === 'c' && $this->staticKind($root->type, $root->global) !== 'c'
            && !isset($this->globalBinding[$root->global]) && ($ctx === null || !RefPlan::keeps($ctx, $p))) {
            // a typed static (`self::$list`) into a cell param: a box of its value, stored back under the static's own type
            $tv = '__bv' . (string)$this->biTmp++;
            $this->localKind[$tv] = 'c';
            [$held, $at] = $this->pushCopyBack();
            $this->postStore[$at] = [$tv, new \Compile\Mir\StoreStaticProp_($root->global, new LoadLocal($tv, Type::cell()), Type::void(), $root->type)];
            return $this->copyBox($root, $held);
        }
        if ($root instanceof \Compile\Mir\StaticProp_ && $levels === []) {
            $addr = $this->staticBox($root, $pk, $a);
            if ($pk === 'a' && self::typedElems($root->type) && !self::typedElems($p->type)) {
                // a typed-element static into an erased array param (`array_splice(self::$a, …)`): converted back, as
                // a property ({@see PROP_BACK})
                $this->postPush(self::PROP_BACK, -1, false, $addr, $root->type);
            }
            return $addr;
        }
        if ($root instanceof \Compile\Mir\PropertyAccess_ && (($ok = self::kind($root->object->type)) === 'o' || $ok === 'c')
            && !($root->object instanceof LoadLocal && $root->object->name === 'this')) {
            // the receiver rides a temp holding a count until the call returns: the callee may replace `$l->a`, or the
            // local itself (passed by reference too, a global), and must not free the slot it writes through
            // (`$this` gets no count, here or from its caller: one that loses its last variable meanwhile is freed, #1043)
            $obj = $this->captureArg($root->object);
            $root = new \Compile\Mir\PropertyAccess_($obj, $root->property, $root->type);
            $a = $root;
            foreach ($levels as $i => $l) {
                $a = new ArrayAccess_($a, $l->index, $l->type);
                $levels[$i] = $a;
            }
        }
        $scalar = $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\FloatConst;
        if ($levels === [] && $pk !== '' && $ctx !== null && RefPlan::keeps($ctx, $p) && ($scalar || self::constDefault($a))) {
            // an omitted optional by-ref the callee keeps (a generator, a capture): a fresh box of the default, the
            // caller's count given back after the call
            $rel = $this->boxRelFor($p->type, $pk);
            if ($rel === null) {
                $this->reject('omitted by-ref default of kept $' . $p->name, $p->type->toString());
            }
            if ($pk === 'f') {
                $v = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $v, [$this->asF($a)]));
            } else {
                $v = $pk === 'i' ? $this->expr($a) : ($pk === 'c' ? $this->cellElemWord($a) : ($pk === 's' ? $this->argFor('s', $a) : $this->kInt(0)));
            }
            return $this->callBox($this->call(RefRuntime::creator($pk, $p->type), [$v], 'i'), $rel);
        }
        if (($pk === 'i' || $pk === 'f') && $levels === []
            && ($a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\FloatConst)) {
            // an omitted optional by-ref scalar (a constant default): a scratch slot nobody reads back
            $slot = $this->slotTop++;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
            $fs = $this->fslot($slot);
            $v = $pk === 'f' ? $this->asF($a) : $this->expr($a);
            $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$v, $fs], 0));
            $this->slotHolds($slot, $v, $pk);
            return $fs;
        }
        if ($levels === [] && $pk !== 'i' && $pk !== 'f' && $pk !== '' && self::constDefault($a)) {
            // an omitted optional by-ref (a constant default: `&$m = []`): a temp the call writes and drops after it
            $tmp = '__bd' . (string)$this->biTmp++;
            $this->localKind[$tmp] = $pk;
            $v = $pk === 'c' ? $this->cellElemWord($a) : ($pk === 's' ? $this->argFor('s', $a) : $this->kInt(0));
            $this->emit(new LirOp('mov', $this->local($tmp), [$v]));
            $root = new LoadLocal($tmp, $p->type);
        }
        if ($root instanceof \Compile\Mir\DynProp_ && $levels === []
            && (($dk = self::kind($root->object->type)) === 'o' || $dk === 'c')) {
            $dc = $dk === 'o' ? $this->objClass($root->object) : '';
            $addr = $this->heldAddr(fn(): int => $this->dynPropRefAddr($root, $this->ct->has($dc) ? $dc : '', $ctx !== null && RefPlan::keeps($ctx, $p)));
            return $pk === 'c' || $pk === '' ? $addr : $this->refConvert($addr, $p, $ctx, $pi, $line);
        }
        if ($root instanceof \Compile\Mir\PropertyAccess_ && $levels === []) {
            // a property: its slot's address (the callee keeps it: the cell slot's box)
            if ($ctx !== null && RefPlan::keeps($ctx, $p)) {
                if ($pk !== 'c') {
                    $this->reject('by-ref argument ' . $root->property . ' to kept $' . $p->name, $p->type->toString());
                }
                return $this->heldBox($this->propBox($root, $a));
            }
            $cs = $pk !== 'c' && $pk !== '' && self::kind($root->object->type) === 'c' ? $this->cellSlots($root->property, $pk) : 0;
            if ($cs === 2) {
                // classes of an erased receiver disagree on the slot (cell / the param's class): a copy, converted
                // through the box and stored back by the receiver's class
                $tv = '__bv' . (string)$this->biTmp++;
                $this->localKind[$tv] = 'c';
                [$held, $at] = $this->pushCopyBack();
                $obj = $this->captureArg($root->object);
                $this->postStore[$at] = [$tv, new \Compile\Mir\StoreProperty($obj, $root->property, new LoadLocal($tv, Type::cell()), Type::cell())];
                foreach (\Compile\Mir\Passes\VivifyRefArgs::dynRefGuards($this->ct->classes, '', $obj, new \Compile\Mir\StringConst($root->property, Type::string_())) as $guard) {
                    $this->stmt($guard);
                }
                return $this->refConvert($this->copyBox(new \Compile\Mir\PropertyAccess_($obj, $root->property, $root->type), $held), $p, $ctx, $pi, $line);
            }
            if ($cs === 1) {
                // an erased receiver: the cell slot of whichever class it holds, converted as a typed receiver's is
                return $this->refConvert($this->heldAddr(fn(): int => $this->propSlotAddr($root, $a, 'c', null, true)), $p, $ctx, $pi, $line);
            }
            $rc = $root->object->type->class ?? '';
            $pt = $this->ct->has($rc) && isset($this->ct->classes[$rc]->propertyTypes[$root->property]) ? ($this->trefDeclType($rc, $root->property) ?? $root->type) : $root->type;
            $scalar = [Type::KIND_INT, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_BOOL];
            if (\in_array($pt->kind, $scalar, true) && \in_array($p->type->kind, $scalar, true) && $pt->kind !== $p->type->kind) {
                // a typed scalar property bound by reference to a param of another scalar type: php refuses the
                // binding (no coercion through a typed reference), the boundary's TypeError naming the value's type
                return $this->refTypeRefused($root, $p, $ctx, $pi, $line);
            }
            if ($pk === 'a' && $ctx !== null && $ctx->isPrelude && \in_array(\explode('$', $ctx->name)[0], self::IN_PLACE, true) && self::kind($root->object->type) === 'o'
                && $this->isBindable($bc = $this->objClass($root->object), $root->property)) {
                return $this->inPlaceArg($root, $bc, $p, $ctx, $pi, $line);
            }
            if (isset(Program::$tref[($root->object->type->class ?? '') . '::' . $root->property])) {
                // a typed slot stored as a cell (§10): its box, whose type sources check the callee's stores; a typed
                // param converts through a scratch (its write-back is of the param's class: unchecked, ponytail)
                $bx = $this->heldBox($this->propBox($root, $a));
                return $pk === 'c' ? $bx : $this->refConvert($bx, $p, $ctx, $pi, $line);
            }
            if ($pk !== 'c' && $pk !== '' && self::kind($root->object->type) === 'o'
                && ($bc = $this->objClass($root->object)) !== '' && $this->ct->has($bc) && $this->ct->classes[$bc]->propertyOffset($root->property) < 0 && $this->ct->classes[$bc]->hasBag) {
                // a dynamic property (`array_unshift($std->list, …)`): its bag element is a cell, converted through a scratch as above
                return $this->refConvert($this->heldAddr(fn(): int => $this->propSlotAddr($root, $a, 'c', null, true)), $p, $ctx, $pi, $line);
            }
            if ($pk !== 'c' && $pk !== '' && self::kind($root->object->type) === 'o'
                && self::kind($this->slotType($this->objClass($root->object), $root->property)) === 'c') {
                // a cell slot (an untyped / `mixed` property) into a typed param (`sort($this->v)`): converted through a
                // scratch, written back as a cell, as for a cell local ({@see refConvert})
                return $this->refConvert($this->heldAddr(fn(): int => $this->propSlotAddr($root, $a, '', null, true)), $p, $ctx, $pi, $line);
            }
            $addr = $this->heldAddr(fn(): int => $this->propSlotAddr($root, $a, $pk, $p->type, true));
            if ($pk === 'a' && self::typedElems($pt) && !self::typedElems($p->type)) {
                // a typed-element property into an erased array param (`array_splice($this->a, …)`): a buffer the
                // callee leaves CELL-hinted is converted back to the slot's class after the call, as for a local
                $this->postPush(self::PROP_BACK, -1, false, $addr, $pt);
            }
            return $addr;
        }
        if (($root instanceof \Compile\Mir\PropertyAccess_ || $root instanceof \Compile\Mir\StaticProp_) && $a instanceof ArrayAccess_) {
            // an element of a property / static array (cell elements: Module::$refElemProps): its box, so the callee
            // writes through it whatever happens to the buffer meanwhile; a typed param converts through a scratch
            $bx = $this->heldBox($this->elemBox($a, $a));
            return $pk === 'c' ? $bx : $this->refConvert($bx, $p, $ctx, $pi, $line);
        }
        if (!($root instanceof LoadLocal)) {
            if ($levels === [] && $pk !== '' && !($a instanceof \Compile\Mir\StaticProp_) && !($a instanceof StoreLocal)
                && ($rel = $this->boxRelFor($p->type, $pk)) !== null && (self::kind($a->type) === $pk || $pk === 'c' && \in_array(self::kind($a->type), ['a', 'o', 's', 'i', 'f'], true))) {
                // a temporary (`f(g())` of `function f(&$x)`; php: a Notice, bound by value): a fresh box owning its value
                return $this->tempBox($a, $p->type, $rel, self::kind($a->type));
            }
            if ($levels === [] && $pk !== '' && $pk !== 'c' && self::kind($a->type) === 'c' && !($a instanceof \Compile\Mir\StaticProp_) && !($a instanceof StoreLocal)) {
                // a cell temporary (`$op->parse($p, $e, $this->token())`, an arm of another class's `parse(…, array &$refs)`): its
                // fresh box converted through a scratch, php's TypeError when its value does not fit
                return $this->refConvert($this->tempBox($a, Type::cell(), (string)RefRuntime::relFor('cell'), 'c'), $p, $ctx, $pi, $line);
            }
            if ($a instanceof StoreLocal && $levels === [] && $ctx !== null) {
                // `f($t = g())` into a by-ref param: the assignment runs, then php's Error (an assignment is no variable)
                $this->expr($a);
                $this->raise('Error', $this->lit($this->fnDisplay($ctx) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') could not be passed by reference'), false);
                $this->start($this->f->newBlock());
                $slot = $this->slotTop++;
                $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
                $this->slotHolds($slot, -1, '');
                return $this->fslot($slot);
            }
            $this->reject('by-ref argument ' . $a->kind . ' (temporary)', $a->type->toString());
        }
        $name = $root->name;
        if ($levels === [] && \str_starts_with($name, '__fb_') && (($lk0 = $this->localKind[$name] ?? '') === $pk
            ? $ctx !== null && RefPlan::keeps($ctx, $p) && (!$this->isRef($name) || $this->ownExpr($name) < 0)
            : $pk === 'c' && \in_array($lk0, ['a', 'o', 's', 'i', 'f'], true))
            && ($rel = $this->boxRelFor($p->type, $pk)) !== null && \in_array($pk, ['c', 'a', 'o', 's', 'i', 'f'], true)) {
            // a spilled temporary (`new C($u->changeSet())`; php: a Notice, bound by value) into a parameter the callee
            // keeps, or of the erased class: a fresh box co-owning its value, nothing read back (the temp is dead after)
            return $this->tempBox($a, $p->type, $rel, $lk0);
        }
        if ($ctx !== null && RefPlan::keeps($ctx, $p)) {
            // the callee keeps the address: it must be a box of the param's class
            if ($levels !== []) {
                if (\count($levels) === 1 && \str_starts_with($this->fn, '__mc_rtramp_') && !$this->isRef($name)
                    && self::elemKind($levels[0]->array->type) === 'c' && !$this->ownsBuffer($name, false)) {
                    return $this->borrowedElemKeptBox($levels[0], $p, $ctx, $pi, $line);
                }
                if ($pk !== 'c') {
                    $this->reject('element by-ref argument to kept $' . $p->name, $p->type->toString());
                }
                return $this->heldBox($this->elemBox($a, $a));
            }
            $box = $this->isRef($name) && $this->localKind[$name] === $pk ? $this->ownExpr($name) : -1;
            $lk = $this->localKind[$name] ?? '';
            if ($box < 0 && $pk === 'c' && !$this->isRef($name) && isset($this->locals[$name]) && $name !== 'this'
                && \in_array($lk, ['i', 'f', 's', 'a', 'o', 'c'], true) && ($lk === 'i' || $lk === 'f' || isset($this->ownLocals[$name]))) {
                // an owned local the plan did not box (an arm of a call the reach analysis never saw) into a kept cell param: a temp
                // box of its value, written back after the call. ponytail: a reference the callee stores past the call stops seeing
                // later writes of the local (as LLVM's __mir_ref_fresh)
                [$c, $raw] = $this->boxNode($a);
                $this->cellCoOwn($a, $c, $raw);
                $box = $this->call(RefRuntime::NEW, [$c], 'i');
                $this->postPush(self::BOX_BACK . $name, -1, false, $box, $a->type);
                return $box;
            }
            if ($box < 0) {
                $this->reject('by-ref argument $' . $name . ' to kept $' . $p->name . ' (no box of its class)', $a->type->toString());
            }
            return $box;
        }
        if ($levels === [] && $this->isRef($name)) {
            $sk = $this->localKind[$name];
            if ($sk === 'c' && isset($this->scopedBox[$name]) && Program::$refCells) {
                $this->scopedToBox($name);
            }
            if ($sk === 'c' && $pk !== 'c') {
                return $this->refConvert($this->boxValueAt($this->boxAt($name), $sk), $p, $ctx, $pi, $line);
            }
            if ($pk === 'c' && \in_array($sk, ['i', 'f', 's', 'a', 'o'], true)) {
                // a typed reference (`?array &$read` narrowed to an array) into a cell by-ref param: as a typed local, a temp box
                // of its value, read back through the reference after the call
                [$c, $raw] = $this->boxNode($a);
                $this->cellCoOwn($a, $c, $raw);
                $box = $this->call(RefRuntime::NEW, [$c], 'i');
                $this->postPush(self::BOX_BACK . $name, -1, false, $box, $a->type);
                return $box;
            }
            if ($sk !== $pk) {
                $this->reject('by-ref argument $' . $name . ' of another value class than $' . $p->name, $a->type->toString());
            }
            return $this->boxValueAt($this->boxAt($name), $sk);
        }
        if ($this->isRef($name)) {
            $rk = $this->localKind[$name] ?? '';
            $last = $levels[\count($levels) - 1];
            if (isset($this->rp->scopedVar[$name]) || ($rk !== 'a' && $rk !== 'c')) {
                $this->reject('by-ref element of reference $' . $name, $rk);
            }
            if (self::elemKind($last->array->type) === 'c' || self::kind($last->array->type) === 'c') {
                // a cell element: promoted to a REF cell through the reference's box, the callee binds the element's box
                $bx = $this->heldBox($this->elemBox($a, $a));
                return $pk === 'c' ? $bx : $this->refConvert($bx, $p, $ctx, $pi, $line);
            }
            if ($rk !== 'a') {
                $this->reject('by-ref typed element of cell reference $' . $name, $last->array->type->toString());
            }
            // a typed element of an array reference: its address, walked from the box's value word (separated / grown
            // in place by `a_ref_slot`, so the reference keeps the live buffer)
            $e = $this->boxValueAt($this->boxAt($name), $rk);
            foreach ($levels as $lv) {
                $e = $this->refElem($e, $lv, $lv === $last ? $pk : 'a', $lv === $last ? $this->missingElemText($p, $ctx, $pi, $line) : '');
            }
            return $e;
        }
        $lk = $this->localKind[$name] ?? '';
        // a whole cell local into a typed param: S-copied as the cell, converted ({@see refConvert})
        $conv = $levels === [] && $lk === 'c' && $pk !== 'c' && $pk !== '';
        $bk = $levels === [] && !$conv ? $pk : ($conv ? 'c' : 'a');
        if ($levels === [] && $pk === 'c' && \in_array($lk, ['i', 'f', 's', 'a', 'o'], true) && isset($this->locals[$name])
            && ($lk === 'i' || $lk === 'f' || isset($this->ownLocals[$name])) && $name !== 'this') {
            // a typed local into a cell by-ref param (`$inc($s)` of `function (&$v)`): a temp box of its value, read back
            // after the call in the local's class (a callee that wrote another type raises TypeError: the front end typed
            // the name), as a dynamic call's by-ref argument ({@see dynWriteBack})
            [$c, $raw] = $this->boxNode($a);
            $this->cellCoOwn($a, $c, $raw);
            $box = $this->call(RefRuntime::NEW, [$c], 'i');
            $this->postPush(self::BOX_BACK . $name, -1, false, $box, $a->type);
            return $box;
        }
        if ($levels !== [] && $lk === 'c' && isset($this->locals[$name], $this->ownLocals[$name])) {
            // an element of a cell local (`w($decoded['a'])`): the cell is separated and the element promoted to a REF
            // cell, the callee binds its box (a typed param converts through a scratch)
            $bx = $this->heldBox($this->elemBox($a, $a));
            return $pk === 'c' ? $bx : $this->refConvert($bx, $p, $ctx, $pi, $line);
        }
        if ($levels === [] && $lk !== $bk && isset($this->locals[$name]) && \in_array($lk, ['i', 'f', 's', 'a', 'o'], true)
            && \in_array($bk, ['i', 'f', 's', 'a', 'o'], true) && ($lk === 'a' || $bk === 'a' || $lk === 'o' || $bk === 'o')
            && $p->type->kind !== Type::KIND_UNION && $root->type->kind !== Type::KIND_BOOL) {
            // a typed local of another class than a typed by-ref param (an arm of a dynamic dispatch no run reaches:
            // `$o->asort($flags)` over a cell receiver meets `Collator::asort(array &$array)`): php's TypeError there
            $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
            $msg = ($ctx === null ? '' : $this->fnDisplay($ctx)) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type '
                . self::hintText($p->type, $nul) . ', ' . self::hintText($root->type, false) . ' given';
            $this->raise('TypeError', $this->lit($msg), false);
            $this->start($this->f->newBlock());
            $slot = $this->slotTop++;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
            $this->slotHolds($slot, -1, '');
            return $this->fslot($slot);
        }
        if ($lk !== $bk || !isset($this->locals[$name])) {
            $this->reject('by-ref argument $' . $name . ' for $' . $p->name, $root->type->toString());
        }
        if ($bk === 'a' && \count($levels) === 1 && self::elemKind($levels[0]->array->type) === 'c' && !$this->ownsBuffer($name, false) && \str_starts_with($this->fn, '__mc_rtramp_')
            && ($pk === 'c' || $pk === 'a' || $pk === 'o' || $pk === 's' || $pk === 'i' || $pk === 'f')) {
            return $this->borrowedElemRef($levels[0], $p, $ctx, $pi, $line);
        }
        if ($bk !== 'i' && $bk !== 'f' && !$this->ownsBuffer($name, $levels === [])) {
            $this->reject('by-ref argument of borrowed $' . $name, $root->type->toString());
        }
        foreach ($this->postName as $i => $pn) {
            if ($pn === $name) {
                $lv = $levels[0] ?? null;
                if ($lv !== null && \count($levels) === 1 && $this->postElem[$i] && !$conv && self::elemKind($lv->array->type) === $pk
                    && ($missing = $this->missingElemText($p, $ctx, $pi, $line)) !== '') {
                    // another element of the same array (`swap($xs[0], $xs[2])`): through the slot the first one separated;
                    // a missing key raises (no growth), so the first element's address stays good
                    $e = $this->refElem($this->fslot($this->postSlot[$i]), $lv, $pk, $missing);
                    $this->emit(new LirOp('ld', $this->locals[$name], [$this->fslot($this->postSlot[$i])], 0));
                    return $e;
                }
                if ($lv !== null && \count($levels) === 1 && $this->postElem[$i] && !$conv && self::elemKind($lv->array->type) === 'c' && $pk !== 'c'
                    && ($missing = $this->missingElemText($p, $ctx, $pi, $line)) !== '') {
                    // the same for a cell element (converted through its box): a missing key raises before the element
                    // is promoted, so nothing grows under the first one
                    $this->pureKey($lv->index);
                    $kk = $this->keyKind($lv->index);
                    $key = $this->expr($lv->index);
                    $has = $this->call($this->keyed($kk, ArrayRuntime::HAS, ArrayRuntime::HAS_S, ArrayRuntime::HAS_C), [$this->locals[$name], $key], 'i');
                    $this->freshKey($lv->index, $kk, $key);
                    $bad = $this->f->newBlock();
                    $ok = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$has], 0, true, '', 'eq', $bad->id, $ok->id));
                    $saved = $this->enterCold($bad);
                    $this->raise('TypeError', $this->lit($missing), false);
                    $this->cur = $saved;
                    $this->start($ok);
                    return $this->refConvert($this->heldBox($this->elemBox($lv, $a)), $p, $ctx, $pi, $line);
                }
                if ($levels !== [] || $this->postElem[$i] || $conv) {
                    $this->reject('array $' . $name . ' and its element (or a conversion of it) by reference in one call', '');
                }
                return $this->fslot($this->postSlot[$i]);
            }
        }
        if ($levels !== [] && !$conv && (\count($levels) > 1 && self::elemKind($levels[0]->array->type) === 'c'
            || Program::$refCells && $pk !== '' && self::elemKind($levels[\count($levels) - 1]->array->type) === 'c')) {
            // a cell element (`w($a['k'])`, `w($config['form']['csrf'])`): its address has no header before it, so the
            // walk promotes the element to a REF cell ({@see elemBox}); a typed param converts through a scratch
            $bx = $this->heldBox($this->elemBox($a, $a));
            return $pk === 'c' ? $bx : $this->refConvert($bx, $p, $ctx, $pi, $line);
        }
        if ($bk === 'c') {
            $slot = $this->cellFrameSlot();
        } else {
            $slot = $this->slotTop++;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
        }
        // a typed scalar / object / string / array list (`usort($pairs)` of rows the erased body writes back as cells) into a by-ref array param may come back cells (InferNodes types an object list
        // stored into it cell-elemented, and the callee cellifies, as LLVM's refStoreNeedsCellify): a CELL-hinted
        // buffer is converted back to the caller's class after the call
        $el = $a->type->isArray() ? $a->type->element : null;
        $back = $levels === [] && $bk === 'a' && $el !== null
            && (($el->kind === Type::KIND_OBJ && self::enumOf($el) === null) || $el->kind === Type::KIND_STRING || $el->kind === Type::KIND_ARRAY
                || $el->kind === Type::KIND_INT || $el->kind === Type::KIND_FLOAT || $el->kind === Type::KIND_BOOL) ? $a->type : null;
        $cells = false;
        if ($levels === [] && $bk === 'a' && !$conv && self::typedElems($p->type) && self::cellsBelow($a->type, $p->type)) {
            // a cell-element local into a typed-element by-ref param (`uksort($order, …)` bound to a specialization for
            // `Type[]` while the local erased to cells): the callee reads words of its class, so the local's buffer is
            // converted first and boxed back after the call (a cell-element marker in the post list)
            $orig = $this->locals[$name];
            $tv = $this->typedConv($orig, $p->type, $this->convPre($p->type), $this->lit(' given'));
            $this->arrRelease($orig);
            $this->emit(new LirOp('mov', $orig, [$tv]));
            // (cells below the top level, `array<string, vec[cell]>`: the local's own type, converted level by level)
            $cells = !self::cellElems($a->type);
            $back = $cells ? $a->type : Type::vec(Type::cell());
        }
        $this->postPush($name, $slot, $levels !== [] || $conv, -1, $back, $cells ? self::CELLS_BACK : -1);
        $fs = $this->fslot($slot);
        $this->emit(new LirOp($bk === 'f' ? 'stf' : 'st', -1, [$this->locals[$name], $fs], 0));
        $this->slotHolds($slot, $this->locals[$name], $bk, $bk === 'c' && Program::$refCells);
        if ($levels === []) {
            return $conv ? $this->refConvert($fs, $p, $ctx, $pi, $line) : $fs;
        }
        $e = $this->fslot($slot);
        $last = $levels[\count($levels) - 1];
        // a cell element into a typed param is converted
        $ek = self::elemKind($last->array->type) === 'c' && $pk !== 'c' && $pk !== '' ? 'c' : $pk;
        foreach ($levels as $lv) {
            $e = $this->refElem($e, $lv, $lv === $last ? $ek : 'a', $lv === $last && $ek === $pk ? $this->missingElemText($p, $ctx, $pi, $line) : '');
            // `a_ref_slot` may have separated / grown the buffer: the local follows its slot, so a throw before the
            // call (a later argument, a boundary check) drops the live buffer and keeps the vivified key (php)
            $this->emit(new LirOp('ld', $this->locals[$name], [$this->fslot($slot)], 0));
        }
        return $ek !== $pk ? $this->refConvert($e, $p, $ctx, $pi, $line) : $e;
    }

    /**
     * {@see refArg}: an element of a reflection trampoline's borrowed cell-element args (`$a[0]`) into a by-ref
     * param. A REF element (`invokeArgs($o, [&$x])`) binds its box, the buffer untouched; any other element is a
     * value (php: "must be passed by reference, value given"): the callee works on a copy in a temp, dropped after.
     */
    private function borrowedElemRef(ArrayAccess_ $lv, Param $p, ?FunctionDef $ctx, int $pi, int $line): int
    {
        $pk = self::kind($p->type);
        $kk = $this->keyKind($lv->index);
        $arr = $this->arrBase($lv->array);
        $key = $this->expr($lv->index);
        $ptr = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$arr, $key], 'i');
        $this->freshKey($lv->index, $kk, $key);
        $tmp = '__bd' . (string)$this->biTmp++;
        $this->localKind[$tmp] = 'c';
        $t = $this->local($tmp);
        $this->emit(new LirOp('mov', $t, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        $slot = $this->cellFrameSlot();
        $fs = $this->fslot($slot);
        $box = $this->f->newVreg();
        $this->emit(new LirOp('mov', $box, [$fs]));
        $hit = $this->f->newBlock();
        $ref = $this->f->newBlock();
        $copy = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$ptr], 0, true, '', 'eq', $done->id, $hit->id));
        $this->start($hit);
        $w = $this->cellMark($this->ldw($ptr, 0));
        $this->refTest($w, $ref, $copy);
        $this->start($ref);
        $this->emit(new LirOp('mov', $box, [$this->boxValueAt($this->refBoxOf($w), 'c')]));
        $this->br($done);
        $this->start($copy);
        $this->cellRetain($w);
        $this->emit(new LirOp('mov', $t, [$w]));
        $this->br($done);
        $this->start($done);
        $this->emit(new LirOp('st', -1, [$t, $this->fslot($slot)], 0));
        $this->postPush($tmp, $slot, false);
        return $pk === 'c' ? $box : $this->refConvert($box, $p, $ctx, $pi, $line);
    }

    /**
     * {@see borrowedElemRef} for a by-ref param the callee KEEPS (`$this->sections = &$sections` in a constructor the
     * reflection trampoline calls): a fresh box of the param's class holding the element's value (php's "must be
     * passed by reference, value given": the callee binds a temporary), the caller's count given back after the call.
     * ponytail: a REF element (`newInstanceArgs([&$x])`) is bound by value too — sharing it needs the param's box to be
     * a cell box; add when a program passes a reference through reflection into a kept typed by-ref param.
     */
    private function borrowedElemKeptBox(ArrayAccess_ $lv, Param $p, ?FunctionDef $ctx, int $pi, int $line): int
    {
        $pk = self::kind($p->type);
        $rel = $this->boxRelFor($p->type, $pk);
        if ($rel === null || !\in_array($pk, ['c', 'a', 'o', 's', 'i', 'f'], true)) {
            $this->reject('element by-ref argument to kept $' . $p->name, $p->type->toString());
        }
        $kk = $this->keyKind($lv->index);
        $arr = $this->arrBase($lv->array);
        $key = $this->expr($lv->index);
        $ptr = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$arr, $key], 'i');
        $this->freshKey($lv->index, $kk, $key);
        $c = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $c, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        $hit = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$ptr], 0, true, '', 'eq', $done->id, $hit->id));
        $this->start($hit);
        $this->emit(new LirOp('mov', $c, [$this->cellElemRead($this->ldw($ptr, 0))]));
        $this->br($done);
        $this->start($done);
        if ($pk === 'c') {
            $this->cellRetain($c);
            $v = $c;
        } else {
            $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
            $pre = ($ctx === null ? '' : $this->fnDisplay($ctx)) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, $nul);
            $sfx = ' given' . ($ctx !== null && !$ctx->isPrelude && $this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : '');
            $v = $this->refUnboxIn($p->type, $c, $pre, $sfx, $nul);
            if ($pk === 'f') {
                $bits = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $bits, [$v]));
                $v = $bits;
            }
        }
        return $this->callBox($this->call(RefRuntime::creator($pk, $p->type), [$v], 'i'), $rel);
    }

    /**
     * {@see refArg}: a by-ref parameter bound to a temporary (php: a Notice, the callee writes a value nobody reads): a
     * fresh box of the parameter's class holding the value, which it owns (retained unless the producer's +1 moves in);
     * the caller's count of the box is given back after the call, so a callee that keeps the reference shares the box.
     */
    private function tempBox(Node $a, Type $pt, string $rel, string $lk): int
    {
        $pk = self::kind($pt);
        if ($lk !== $pk) {
            // a typed temp into an erased (cell) parameter: boxed, the box co-owning the value
            [$c, $raw] = $this->boxNode($a);
            $this->cellCoOwn($a, $c, $raw);
            $v = $c;
        } else {
            $v = $pk === 'f' ? $this->asF($a) : $this->expr($a);
            if ($pk === 's') {
                if (!$this->own->tempStrOwned($a) && !($a instanceof \Compile\Mir\StringConst)) {
                    $this->call(Runtime::RETAIN, [$v], '');
                }
            } elseif ($pk === 'o') {
                if (!$this->freshObj($a)) {
                    $this->call(ObjectRuntime::RETAIN, [$v], '');
                }
            } elseif ($pk === 'a') {
                if (!$this->freshArr($a)) {
                    $this->call(ArrayRuntime::RETAIN, [$v], '');
                }
            } elseif ($pk === 'c') {
                if (!$this->cellFresh($a)) {
                    $this->cellRetain($v);
                }
            } elseif ($pk === 'f') {
                $bits = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $bits, [$v]));
                $v = $bits;
            } elseif ($pt->kind === Type::KIND_BOOL && $a->type->kind !== Type::KIND_BOOL) {
                $w = $this->f->newVreg();
                $this->emit(new LirOp('cset', $w, [$v], 0, true, '', 'ne'));
                $v = $w;
            }
        }
        return $this->callBox($this->call(RefRuntime::creator($pk, $pt), [$v], 'i'), $rel);
    }

    /** {@see refArg}: raise `f(): Argument #N ($p) must be of type T, <type of $prop's value> given`; answers a dead address. */
    private function refTypeRefused(\Compile\Mir\PropertyAccess_ $prop, Param $p, ?FunctionDef $fd, int $pi, int $line): int
    {
        $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
        $pre = ($fd === null ? '' : $this->fnDisplay($fd)) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, $nul) . ', ';
        $sfx = ' given' . ($fd !== null && !$fd->isPrelude && $this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : '');
        [$cv] = $this->boxNode($prop);
        $this->raiseVal('TypeError', $pre, $cv, $sfx);
        $this->start($this->f->newBlock());
        return $this->kInt(0);
    }

    /**
     * A cell slot `$src` (a cell local, a cell reference, a cell element) handed to a typed by-ref param
     * (references-m6-plan M6.10; LLVM's `emitByRefCellUnboxArg`): the callee gets a scratch frame slot in its
     * param's class, written back into `$src` on both edges of the call's check ({@see refConvertBack}). In:
     * php's boundary coercion with its `TypeError` (an `#[RefOut]` param starts at its class's null; a nullable
     * param takes a null cell as that null), the scratch owning what it holds (+1). The other direction (a typed
     * slot into a cell param) does not arise: the front end widens such a slot to a cell.
     */
    private function refConvert(int $src, Param $p, ?FunctionDef $fd, int $pi, int $line): int
    {
        $slot = $this->slotTop++;
        $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
        $fs = $this->fslot($slot);
        if (self::plainArgs($this->refRest)) {
            $this->refConvertIn($src, $slot, $fs, $p, $fd, $pi, $line);
        } else {
            // the code of a later argument may write `$src`
            $this->slotHolds($slot, -1, '');
            $this->refLate = function () use ($src, $slot, $fs, $p, $fd, $pi, $line): void {
                $this->refConvertIn($src, $slot, $fs, $p, $fd, $pi, $line);
            };
        }
        return $fs;
    }

    /** {@see refConvert}: the value into scratch `$slot` at `$fs`, the write-back owed after the call. */
    private function refConvertIn(int $src, int $slot, int $fs, Param $p, ?FunctionDef $fd, int $pi, int $line): void
    {
        $pk = self::kind($p->type);
        $null = -1;
        $c = $this->cellElemRead($this->boxLoad($src, 'c'));
        $nul = $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst;
        if ($p->refOut) {
            if ($pk === 'a' && !self::cellElems($p->type)) {
                // a typed-element out array (`openssl_cms_read(…, $certs)`): a fresh empty buffer the write-back
                // recognises untouched (the slot keeps what it held, a null after `unset`), as for a null `?array`
                $null = $this->call(ArrayRuntime::ALLOC, [$this->kInt(0), $this->kInt(0)], 'i');
                $v = $this->f->newVreg();
                $this->emit(new LirOp('mov', $v, [$null]));
            } else {
                $v = $this->nullOf($pk);
            }
        } else {
            $pre = ($fd === null ? '' : $this->fnDisplay($fd)) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, $nul);
            $sfx = ' given' . ($fd !== null && !$fd->isPrelude && $this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : '');
            if ($nul && $pk !== 's') {
                $v = $pk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
                if ($pk === 'a') {
                    $null = $this->f->newVreg();
                    $this->emit(new LirOp('const', $null, [], 0));
                }
                $isNull = $this->f->newBlock();
                $notNull = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $notNull->id));
                $this->start($isNull);
                if ($pk === 'a') {
                    // native's `[]` is the null buffer, and so would be a null `?array`: a fresh empty buffer instead,
                    // which the write-back recognises untouched (the cell stays null)
                    $z = $this->call(ArrayRuntime::ALLOC, [$this->kInt(0), $this->kInt(0)], 'i');
                    $this->emit(new LirOp('mov', $null, [$z]));
                    $this->emit(new LirOp('mov', $v, [$z]));
                } else {
                    $this->emit(new LirOp('mov', $v, [$pk === 'f' ? $this->asF(new \Compile\Mir\FloatConst(0.0, Type::float_())) : $this->kInt(0)]));
                }
                $this->br($join);
                $this->start($notNull);
                $this->emit(new LirOp('mov', $v, [$this->refUnboxIn($p->type, $c, $pre, $sfx)]));
                $this->start($join);
            } else {
                $v = $this->refUnboxIn($p->type, $c, $pre, $sfx, $nul);
            }
        }
        $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$v, $fs], 0));
        $this->slotHolds($slot, $v, $pk);
        $this->postPush('', $slot, false, $src, $p->type, $null);
    }

    /** A cell into typed param `$t` on the way in: coerced (php's boundary rule), owned by the scratch (+1). */
    private function refUnboxIn(Type $t, int $c, string $pre, string $sfx, bool $nullable = false): int
    {
        if ($t->kind === Type::KIND_ARRAY && self::typedElems($t)) {
            // a typed-element array parameter: the cell's array converted ({@see typedConv}), already the scratch's +1
            $this->raiseUsed['TypeError'] = true;
            $v = $this->typedConv($this->unboxTo(Type::vec(Type::cell()), $c, $pre, $sfx), $t, $this->lit($pre), $this->sfx($sfx));
            $this->checkExc($this->stmtLive);
            return $v;
        }
        $v = $this->unboxTo($t, $c, $pre, $sfx, $nullable);
        if ($t->kind === Type::KIND_ARRAY) {
            $this->call(ArrayRuntime::RETAIN, [$v], '');
        } elseif ($t->kind === Type::KIND_OBJ || $t->kind === Type::KIND_UNION) {
            $this->call(ObjectRuntime::RETAIN, [$v], '');
        }
        return $v;
    }

    /** Write conversion `$i`'s scratch back into its cell slot ({@see refConvert}): boxed (the scratch's count moves in), the old cell dropped. */
    private function refConvertBack(int $i): void
    {
        $src = $this->postSrc[$i];
        $pt = $this->postPt[$i];
        $pk = self::kind($pt);
        $tmp = '__rb' . (string)$this->biTmp++;
        $this->localKind[$tmp] = $pk;
        $this->locals[$tmp] = $pk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
        $w = $this->locals[$tmp];
        $this->emit(new LirOp($pk === 'f' ? 'ldf' : 'ld', $w, [$this->fslot($this->postSlot[$i])], 0));
        $done = $this->f->newBlock();
        $nv = $this->postNull[$i];
        if ($nv >= 0) {
            // the null-in buffer, still the scratch's and still empty: the callee never wrote, the cell stays null
            $put = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $chk2 = $this->f->newBlock();
            $keep = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$nv], 0, true, '', 'eq', $put->id, $chk->id));
            $this->start($chk);
            $this->emit(new LirOp('cbr', -1, [$w, $nv], 0, false, '', 'eq', $chk2->id, $put->id));
            $this->start($chk2);
            $this->emit(new LirOp('cbr', -1, [$this->ldw($w, MemoryAbi::ARRAY_LENGTH_OFFSET)], 0, true, '', 'eq', $keep->id, $put->id));
            $this->start($keep);
            unset($this->owes[$i]);
            $this->arrRelease($w);
            $this->br($done);
            $this->start($put);
            $this->owes[$i] = true;
        }
        // (the scratch is owed until its count moves into the cell: boxing it may throw)
        $c = $this->cellOf(new LoadLocal($tmp, $pt));
        unset($this->owes[$i]);
        $old = $this->boxLoad($src, 'c');
        $this->boxStore($src, $c, 'c');
        $this->cellDrop($old);
        $this->br($done);
        $this->start($done);
    }

    /**
     * May `$name`'s buffer be separated in place (COW, §4)? A local: as for an element store into it. A
     * by-value parameter is the caller's buffer: a whole-value S copy (`$whole`) is legal once the flow's
     * by-ref-arg retain made it owned; an element or a scoped foreach only when it was copied on entry.
     */
    private function ownsBuffer(string $name, bool $whole): bool
    {
        if (!isset($this->paramNames[$name])) {
            return true;
        }
        if (VecCopyOnAssign::paramCopiedOnEntry($this->fd, $this->paramOf($name), false)) {
            return true;
        }
        if ($this->genPhase === 1 && isset($this->fd->ownGenParams[$name])) {
            // a generator's parameter the frame owns (its +1 is given back by the drop fn): a write separates it
            return true;
        }
        return $whole && isset($this->ownLocals[$name]);
    }

    /**
     * A frame slot for a cell-class address that leaves as a by-reference argument: the word before it is zero (a second
     * slot), so nothing reads it as a box header. Without REF cells in the program, a plain slot.
     */
    private function cellFrameSlot(): int
    {
        if (!Program::$refCells) {
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop + 1);
            return $this->slotTop++;
        }
        $slot = $this->slotTop + 1;
        $this->slotTop += 2;
        $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
        // (through the value's address: a `fslot` of the guard itself would be promoted alone and the store lost)
        $this->emit(new LirOp('st', -1, [$this->kInt(0), $this->fslot($slot)], MemoryAbi::REF_MAGIC_OFFSET));
        return $slot;
    }

    private function fslot(int $i): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('fslot', $d, [], $i));
        $this->addrBox[$d] = self::PLAIN;
        return $d;
    }

    /** One level of an element by-ref argument: separate the array at `*$slot`, vivify, the element's address; stamp the element hint. */
    /**
     * The `TypeError` php raises when a missing element (vivified null) reaches a user function's non-nullable
     * int / float / bool / string by-ref param; '' when none applies. A typed-element array cannot hold that null:
     * native raises without vivifying (the front end's typing of such an array is the r24b repro).
     */
    private function missingElemText(Param $p, ?FunctionDef $fd, int $pi, int $line): string
    {
        $pk = self::kind($p->type);
        if ($fd === null || $p->refOut || $p->nullHinted || $p->default instanceof \Compile\Mir\NullConst
            || ($pk !== 'i' && $pk !== 'f' && $pk !== 's') || self::enumOf($p->type) !== null) {
            return '';
        }
        $cut = \strpos($fd->name, '__');
        if ($fd->isPrelude || isset(StdlibSource::$internal['f:' . \strtolower($fd->name)])
            || ($cut > 0 && isset(StdlibSource::$internal['c:' . \strtolower(\substr($fd->name, 0, $cut))]))) {
            return '';
        }
        return $this->fnDisplay($fd) . '(): Argument #' . (string)($pi + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, false)
            . ', null given' . ($this->fd->file !== '' && $line > 0 ? ', called in ' . $this->fd->file . ' on line ' . (string)$line : '');
    }

    /**
     * Key class and value of a reference level's index: a pure key, or the append `[]` (php binds the element appended
     * at the array's next integer key; an empty array's null buffer starts at 0).
     * @return array{0: string, 1: int}
     */
    private function refKey(int $slot, Node $idx): array
    {
        if ($idx->kind !== Node::KIND_NULL_CONST) {
            $this->pureKey($idx);
            return [$this->keyKind($idx), $this->expr($idx)];
        }
        $buf = $this->boxLoad($slot, 'a');
        $d = $this->f->newVreg();
        $has = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('const', $d, [], 0));
        $this->emit(new LirOp('cbr', -1, [$buf], 0, true, '', 'eq', $join->id, $has->id));
        $this->start($has);
        $this->emit(new LirOp('mov', $d, [$this->ldw($buf, MemoryAbi::ARRAY_NEXT_INT_OFFSET)]));
        $this->br($join);
        $this->start($join);
        return ['i', $d];
    }

    /** An outer level of {@see elemBox}: its element is an array ('a') or a cell holding one ('c', REF-deref'd by the slot helper). */
    private function refElemAny(int $slot, ArrayAccess_ $lv): int
    {
        if (self::kind($lv->array->type) === 'c') {
            return $this->refElemRaw($slot, $lv, 'c', MemoryAbi::ARRAY_ELEM_HINT_CELL);
        }
        if (self::erasedElems($lv->array->type)) {
            // an erased-element array (`vec[unknown]`): its words are read by the buffer's hint, so a cell-hinted buffer is one
            return $this->refElemRaw($slot, $lv, 'c', MemoryAbi::ARRAY_ELEM_HINT_CELL);
        }
        $ek = self::elemKind($lv->array->type);
        if ($ek !== 'a' && $ek !== 'c') {
            $this->reject('reference through an element of ' . $lv->array->type->toString(), $lv->type->toString());
        }
        return $this->refElemRaw($slot, $lv, $ek, $this->storeHint($lv->array->type, $lv->type));
    }

    /** An array whose element type the front end erased (`vec[unknown]`, `assoc[string, unknown]`). */
    private static function erasedElems(Type $t): bool
    {
        return $t->isArray() && !$t->isShape() && ($t->element === null || $t->element->kind === Type::KIND_UNKNOWN);
    }

    /** `a_ref_slot` of one level with the element's null word `$ek`, the buffer stamped `$hint`. */
    private function refElemRaw(int $slot, ArrayAccess_ $lv, string $ek, int $hint): int
    {
        [$kk, $key] = $this->refKey($slot, $lv->index);
        $null = $this->nullOf($ek);
        if ($ek === 'c' && Program::$refCells) {
            // a REF element answers its box's value word, bit 0 set: only then is there a header before the address
            $t = $this->call($this->keyed($kk, RefRuntime::SLOT_REF, RefRuntime::SLOT_REF . '_s', RefRuntime::SLOT_REF . '_c'), [$slot, $key, $null], 'i');
            $ref = $this->aluK('andi', $t, 1);
            $e = $this->alu('sub', $t, $ref);
            $this->addrBox[$e] = $this->alu('and', $e, $this->alu('sub', $this->kInt(0), $ref));
        } else {
            $e = $this->call($this->keyed($kk, RefRuntime::SLOT, RefRuntime::SLOT . '_s', RefRuntime::SLOT . '_c'), [$slot, $key, $null], 'i');
            $this->addrBox[$e] = self::PLAIN;
        }
        $this->freshKey($lv->index, $kk, $key);
        if ($hint === MemoryAbi::ARRAY_ELEM_HINT_CELL) {
            $this->cellifyBuffer($slot);
        }
        $this->stamp($this->boxLoad($slot, 'a'), $hint);
        return $e;
    }

    /**
     * A cell-typed array may still hold a typed buffer (a raw-element array stored into a `vec[cell]` local): its words
     * boxed in place first (the slot address stays), so the CELL hint stamped after is true.
     */
    private function cellifyBuffer(int $slot): void
    {
        $buf = $this->boxLoad($slot, 'a');
        $raw = $this->f->newBlock();
        $done = $this->f->newBlock();
        $h = $this->aluK('andi', $this->ldw($buf, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $this->emit(new LirOp('cbr', -1, [$h, $this->kInt(MemoryAbi::ARRAY_ELEM_HINT_CELL)], 0, false, '', 'eq', $done->id, $raw->id));
        $this->start($raw);
        $this->call(StdRuntime::CELLIFY, [$buf], '');
        $this->start($done);
    }

    private function refElem(int $slot, ArrayAccess_ $lv, string $ek, string $missing = ''): int
    {
        $this->pureKey($lv->index);
        $kk = $this->keyKind($lv->index);
        if (self::elemKind($lv->array->type) !== $ek) {
            $this->reject('by-ref element of ' . $lv->array->type->toString(), $lv->type->toString());
        }
        $key = $this->expr($lv->index);
        if ($missing !== '') {
            $has = $this->call($this->keyed($kk, ArrayRuntime::HAS, ArrayRuntime::HAS_S, ArrayRuntime::HAS_C), [$this->boxLoad($slot, 'a'), $key], 'i');
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$has], 0, true, '', 'eq', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->freshKey($lv->index, $kk, $key);
            $this->raise('TypeError', $this->lit($missing), false);
            $this->cur = $saved;
            $this->start($ok);
        }
        $null = $this->nullOf($ek);
        $e = $this->call($this->keyed($kk, RefRuntime::SLOT, RefRuntime::SLOT . '_s', RefRuntime::SLOT . '_c'), [$slot, $key, $null], 'i');
        // (a raw-channel element, or a program without REF cells)
        $this->addrBox[$e] = self::PLAIN;
        $this->freshKey($lv->index, $kk, $key);
        $this->stamp($this->boxLoad($slot, 'a'), $this->storeHint($lv->array->type, $lv->type));
        return $e;
    }

    /**
     * The exception check of a call that took S addresses: every S local takes back what its slot holds on
     * BOTH edges — php keeps a write the callee made before throwing, and the pad's drops see the new value
     * (§5). The call stays directly before its `chkexc` (EhVerify, strip, Retarget rely on it): the landing
     * edge copies back in a cold block, then enters the pad. `$keep`: one arm of a dispatch, whose join
     * ends the copy-backs ({@see refCopyBack} with `$load = false`).
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function refCheck(int $mark, int $top, array $live, bool $keep = false): void
    {
        if (\count($this->postName) === $mark) {
            if (!$keep) {
                $this->slotsFree($top);
            }
            $this->checkExc($live);
            return;
        }
        $land = $this->f->newBlock();
        $cont = $this->f->newBlock();
        // (the landing gives this call's counts back itself: its pad holds the outer calls' alone)
        $owes = $this->owes;
        $this->owes = \array_filter($owes, static fn(int $i): bool => $i < $mark, \ARRAY_FILTER_USE_KEY);
        $pad = $this->pad($live);
        $this->owes = $owes;
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $land->id, $cont->id));
        $saved = $this->enterCold($land);
        if ($this->helperMayThrow(CellRuntime::DROP)) {
            // a displaced value's release tests the exception register: the pending one steps aside, as in a pad's drops
            $x = $this->f->newVreg();
            $this->emit(new LirOp('takeexc', $x));
            $merge = $this->mergeX;
            $this->mergeX = $x;
            $this->refLoadBack($mark);
            $this->mergeX = $merge;
            if ($this->cur === $land) {
                // plain loads: nothing here tests the register
                $land->ops = \array_values(\array_filter($land->ops, static fn(LirOp $op): bool => $op->op !== 'takeexc'));
            } else {
                $this->emit(new LirOp('setexc', -1, [$x]));
            }
        } else {
            $this->refLoadBack($mark);
        }
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
        $this->cur = $saved;
        $this->start($cont);
        if ($keep) {
            $this->refLoadBack($mark);
            return;
        }
        $this->refCopyBack($mark, $top);
    }

    /** Emit post-call entry `$i`'s conversion, under a test of its source when that may be 0 ({@see postOpt}). */
    private function owed(int $i, \Closure $emit): void
    {
        if (!isset($this->postOpt[$this->postSrc[$i]])) {
            $emit();
            return;
        }
        $do = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->postSrc[$i]], 0, true, '', 'eq', $done->id, $do->id));
        $this->start($do);
        $emit();
        $this->br($done);
        $this->start($done);
    }

    private function refLoadBack(int $mark, bool $normal = false): void
    {
        $n = \count($this->postName);
        // (restored below: a multi-arm call emits this once an arm; an entry leaves the set where its count is given back)
        $owes = $this->owes;
        // conversions first: they write into an S local's slot, which the copy-backs below then read
        for ($i = $n - 1; $i >= $mark; $i--) {
            if ($this->postName[$i] === '') {
                $this->owed($i, fn() => $this->refConvertBack($i));
            }
        }
        for ($i = $mark; $i < $n; $i++) {
            $name = $this->postName[$i];
            if ($name === '') {
                continue;
            }
            if (\str_starts_with($name, self::BOX_BACK)) {
                // ({@see refArg}: a typed local through a temp box) its value back, the box given back
                $ll = new LoadLocal(\substr($name, \strlen(self::BOX_BACK)), $this->postPt[$i]);
                $this->dynWriteBack([[$ll, $this->postSrc[$i], $this->isRef($ll->name) ? -2 : -1]], !$normal);
                unset($this->owes[$i]);
                $this->call((string)RefRuntime::relFor('cell'), [$this->postSrc[$i]], '');
                continue;
            }
            if ($name === self::DYN_BACK) {
                [$tv, $store] = $this->postStore[$i];
                $box = $this->postSrc[$i];
                $do = $this->f->newBlock();
                $done = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$box], 0, true, '', 'eq', $done->id, $do->id));
                $this->start($do);
                // on the throw edge the pending exception steps aside, or the store's own checks would skip it
                $x = $normal ? -1 : $this->f->newVreg();
                if ($x >= 0) { $this->emit(new LirOp('takeexc', $x)); }
                $this->emit(new LirOp('mov', $this->local($tv), [$this->cellElemRead($this->boxLoad($box, 'c'))]));
                $this->expr($store);
                unset($this->owes[$i]);
                $this->call((string)RefRuntime::relFor('cell'), [$box], '');
                if ($x >= 0) { $this->emit(new LirOp('setexc', -1, [$x])); }
                $this->br($done);
                $this->start($done);
                continue;
            }
            if ($name === self::PROP_BACK) {
                if ($normal) {
                    $this->owed($i, fn() => $this->cellHintBack($this->postSrc[$i], $this->postPt[$i]));
                }
                continue;
            }
            if ($name === self::PROP_SEL) {
                if ($normal) {
                    [$sel, $backs] = $this->postSel[$i];
                    foreach ($backs as $j => $t) {
                        $hit = $this->f->newBlock();
                        $next = $this->f->newBlock();
                        $this->emit(new LirOp('cbr', -1, [$sel], $j + 1, true, '', 'eq', $hit->id, $next->id));
                        $this->start($hit);
                        $this->cellHintBack($this->postSrc[$i], $t);
                        $this->br($next);
                        $this->start($next);
                    }
                }
                continue;
            }
            if (isset($this->owes[$i])) {
                continue;
            }
            $fs = $this->fslot($this->postSlot[$i]);
            $this->emit(new LirOp($this->localKind[$name] === 'f' ? 'ldf' : 'ld', $this->locals[$name], [$fs], 0));
            $pt = $this->postPt[$i];
            if ($pt->isArray() && $pt->element !== null && $pt->element->kind === Type::KIND_CELL) {
                // ({@see refArg}: a cell-element local that went in converted) boxed back, a fresh buffer of cells
                $l = $this->locals[$name];
                $this->emit(new LirOp('mov', $l, [$this->call(ArrayRuntime::CELLIFY, [$l], 'i')]));
                $this->emit(new LirOp('st', -1, [$l, $fs], 0));
            } elseif ($this->postNull[$i] === self::CELLS_BACK) {
                $l = $this->locals[$name];
                $t = $this->typedConv($l, $pt, $this->convPre($pt), $this->lit(' given'), true);
                $this->arrRelease($l);
                $this->emit(new LirOp('mov', $l, [$t]));
                $this->emit(new LirOp('st', -1, [$l, $fs], 0));
            } elseif ($normal && $pt->isArray() && $pt->element !== null) {
                $this->cellHintBack($fs, $pt, $this->locals[$name]);
            }
        }
        // held boxes, receivers and temps last: the write-backs above go into them
        for ($i = $mark; $i < $n; $i++) {
            if (isset($this->owes[$i])) {
                $name = $this->postName[$i];
                if (\str_starts_with($name, '__bd') || \str_starts_with($name, '__bk')) {
                    unset($this->owes[$i]);
                    $this->dropOwed($i);
                }
            }
        }
        $this->owes = $owes;
    }

    /** The array at `*$addr` (in `$l` when the caller already loaded it): CELL-hinted → converted to `$t`, stored back. */
    private function cellHintBack(int $addr, Type $t, int $l = -1): void
    {
        if ($l < 0) {
            $l = $this->boxLoad($addr, 'a');
        }
        $conv = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$l], 0, true, '', 'eq', $done->id, $chk->id));
        $this->start($chk);
        $h = $this->aluK('andi', $this->ldw($l, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $conv->id, $done->id));
        $this->start($conv);
        $tv = $this->typedConv($l, $t, $this->convPre($t), $this->lit(' given'));
        $this->arrRelease($l);
        $this->emit(new LirOp('mov', $l, [$tv]));
        $this->boxStore($addr, $tv, 'a');
        $this->br($done);
        $this->start($done);
    }

    private function refCopyBack(int $mark, int $top, bool $load = true): void
    {
        if ($load) {
            $this->refLoadBack($mark, true);
        }
        \array_splice($this->postName, $mark);
        \array_splice($this->postSlot, $mark);
        \array_splice($this->postElem, $mark);
        \array_splice($this->postSrc, $mark);
        \array_splice($this->postPt, $mark);
        \array_splice($this->postNull, $mark);
        $this->owes = \array_filter($this->owes, static fn(int $i): bool => $i < $mark, \ARRAY_FILTER_USE_KEY);
        $this->slotsFree($top);
    }
}
