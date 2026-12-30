<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\Foreach_;
use Compile\Mir\FunctionDef;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Node;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreProperty;
use Compile\Mir\Type;

/**
 * Member access on a CELL receiver (a `mixed` / untyped value): method calls, property reads / writes / isset /
 * unset, ArrayAccess element reads / writes and foreach over a Traversable. The cell's tag decides object or not
 * (php's Error for the rest); an object's class id picks one arm per group of classes that behave alike, and each
 * arm lowers the access on the payload narrowed to a representative class through the typed paths
 * ({@see LowerObjects}): the cell is bound to a synthetic local whose narrowed read is the borrowed payload.
 */
trait LowerCellObjects
{
    private int $nCellRecv = 0;
    /**
     * class-id vreg → the descriptor vreg it was loaded from ({@see cellCid}), in the function being lowered: a class
     * switch compares the descriptor's address (one per class in a native program) instead of the 64-bit class id
     * @var array<int, int>
     */
    private array $cidDesc = [];

    /**
     * `$base[$k]` whose cell base is a fresh temp: the site holds the base ({@see holdCellResult}) and the access reads it
     * through a synthetic local, so the element it answers stays a borrow; any other access is returned as it is.
     */
    private function heldBase(ArrayAccess_ $n): ArrayAccess_
    {
        if (!$this->cellOwned($n->array)) {
            return $n;
        }
        $c = $this->cellOf($n->array);
        $this->holdCellResult($c);
        $a = new ArrayAccess_(new LoadLocal($this->bindCellRecv($c), $n->array->type), $n->index, $n->type);
        $a->line = $n->line;
        $a->missThrows = $n->missThrows;
        $a->probe = $n->probe;
        $a->destructure = $n->destructure;
        return $a;
    }

    /** Bind cell vreg `$c` to a fresh synthetic cell local; its narrowed read is the payload ({@see Lower::exprOf}). */
    private function bindCellRecv(int $c): string
    {
        $name = "\0crecv" . (string)$this->nCellRecv++;
        $this->locals[$name] = $c;
        $this->localKind[$name] = 'c';
        return $name;
    }

    /** The next {@see cellObjSwitch} builds no arm for an enum class (a property store: already raised). */
    private bool $noEnumArms = false;

    /** A class that can be an instance at run time: concrete and laid out by this backend. */
    private function cellArmClass(string $k): bool
    {
        $cd = $this->ct->classes[$k];
        // only a class the program can make (a `new` the walk reached, a Throwable a raise makes)
        return !$cd->isAbstract && !$cd->isStruct && !$cd->isExternClass
            && ($this->isMade($k) || self::enumNamed($k) !== null);
    }

    /** Can an object of class `$c` itself exist: the program makes one, or a raise does (`$c` is a Throwable)? */
    private function isMade(string $c): bool
    {
        if (ClassTable::$open) {
            // (a final class of a library may be made by the program alone)
            ClassTable::closed('the class of an object of unknown type here (whether a ' . $c . ' is ever made)', $c);
            return true;
        }
        return isset(self::$newClasses[$c]) || $this->ct->isA($c, 'Throwable');
    }

    /**
     * The class id of the object payload of cell `$c` (an enum case's singleton carries its enum's descriptor).
     */
    private function cellCid(int $c): int
    {
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $desc = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
        $cid = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
        $this->cidDesc[$cid] = $desc;
        return $cid;
    }

    /** A fresh vreg of value class `$rk` ('' → an unused X vreg). */
    private function cellJoinVreg(string $rk): int
    {
        if ($rk === 'f') {
            return $this->f->newFvreg();
        }
        $d = $this->f->newVreg();
        return $rk === 'c' ? $this->cellMark($d) : $d;
    }

    /** A placeholder value of class `$rk` on a path that never completes (after a raise) or yields nothing. */
    private function cellZero(string $rk): int
    {
        if ($rk === 'f') {
            return $this->fconst(0.0);
        }
        return $rk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0);
    }

    /**
     * Branch on what cell `$c` holds. A non-object runs `$nonObj` (null: php's Error `$errPrefix` + its type name);
     * an object runs one arm per group of classes `$key` puts together (by the class id in its descriptor; the
     * largest group is the fallthrough, so a compare chain only covers the others). `$arm($class, $recv, $cid)`
     * lowers the access on `$recv`, the payload narrowed to `$class` (any class of its group), and returns a
     * value of class `$rk` ('' none). `$base` (a static receiver class): only it and its subclasses take arms. Returns the joined value.
     * @param callable(string): string $key
     * @param callable(string, Node, int): int $arm
     * @param ?callable(): int $nonObj
     */
    private function cellObjSwitch(int $c, string $rk, callable $key, callable $arm, ?callable $nonObj, string $errPrefix, string $base = ''): int
    {
        $d = $this->cellJoinVreg($rk);
        $join = $this->f->newBlock();
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
        if ($nonObj === null) {
            $saved = $this->enterCold($bad);
            $this->raiseParts('Error', [[$this->lit($errPrefix), 's'], [$c, 'v']]);
            $this->cur = $saved;
        } else {
            $this->start($bad);
            $r = $nonObj();
            if ($rk !== '') {
                $this->emit(new LirOp('mov', $d, [$r]));
            }
            $this->br($join);
        }
        $this->start($ok);
        $name = $this->bindCellRecv($c);
        $only = $this->unserOnly;
        $this->unserOnly = null;
        $po = $this->ptabOnly;
        $this->ptabOnly = null;
        $noEnum = $this->noEnumArms;
        $this->noEnumArms = false;
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($this->ct->classes as $k => $_) {
            $k = (string)$k;
            if ($this->cellArmClass($k) && ($base === '' || $this->ct->isA($k, $base)) && ($only === null || $this->unserCode($k, $only))
                && ($po === null || \in_array($k, $po, true)) && (!$noEnum || self::enumNamed($k) === null)) {
                $groups[$key($k)][] = $k;
            }
        }
        if ($groups === []) {
            $this->emit(new LirOp('trap'));
            $this->start($join);
            return $d;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $arm, $rk, $d, $join);
        $this->start($join);
        return $d;
    }

    /**
     * One arm per group of classes (`$groups`: key → classes) on class id `$cid`, the largest group the fallthrough (a
     * compare chain covers the others; one group: no compare at all). `$arm($class, $recv, $cid)` lowers the access on
     * the cell local `$name` narrowed to `$class`; its value (class `$rk`, '' none) moves into `$d`, then to `$join`.
     * `$default`: every group is compared, any other class goes there.
     * @param array<string, string[]> $groups
     * @param callable(string, Node, int): int $arm
     */
    private function cidSwitch(array $groups, int $cid, string $name, callable $arm, string $rk, int $d, LirBlock $join, ?LirBlock $default = null): void
    {
        $this->closedWorld('an operation on an object of any class');
        \uasort($groups, static fn(array $a, array $b): int => \count($a) <=> \count($b));
        $last = $default === null ? \count($groups) - 1 : \count($groups);
        $j = 0;
        $this->armSeq[] = 0;
        $this->armSlots[] = [];
        $np = \count($this->armSeq);
        // the descriptor's address against each class's descriptor symbol (adrp + add) costs less than its 64-bit class id
        // (movz + 3 movk); every object of a class carries that class's one descriptor
        $desc = $this->cidDesc[$cid] ?? -1;
        foreach ($groups as $ks) {
            $armB = $this->f->newBlock();
            $skip = null;
            if ($j < $last) {
                foreach ($ks as $k) {
                    $next = $this->f->newBlock();
                    if ($desc >= 0 && $k !== 'Closure' && $k !== 'Generator') {
                        // (Closure and Generator objects carry a descriptor per closure / generator body; a class no `new`
                        // reached has none: a bare one, which no object carries, keeps the symbol defined)
                        $sym = $this->ct->descSym($k);
                        $this->ptrData[$sym] ??= \pack('P', $this->ct->classId($k)) . \str_repeat("\0", ClassTable::descriptorSize() + 32);
                        $test = [$desc, $this->adrSym($sym)];
                    } else {
                        $test = [$cid, $this->kInt($this->ct->classId($k))];
                    }
                    $this->emit(new LirOp('cbr', -1, $test, 0, false, '', 'eq', $armB->id, $next->id));
                    $this->start($next);
                }
                $skip = $this->cur;
                $this->f->blocks[] = $armB;
                $this->cur = $armB;
            } else {
                $this->start($armB);
            }
            $this->armSeq[$np - 1] = 0;
            $r = $arm($ks[0], new LoadLocal($name, Type::obj($ks[0])), $cid);
            if ($rk !== '') {
                $this->emit(new LirOp('mov', $d, [$r]));
            }
            $this->br($join);
            if ($skip !== null) {
                $this->cur = $skip;
            }
            $j++;
        }
        \array_pop($this->armSeq);
        \array_pop($this->armSlots);
        if ($default !== null) {
            $this->br($default);
        }
    }

    /** Raise php's Error `$head` + the receiver's class name + `$tail` (cold); lowering goes on in a dead block. */
    private function raiseClassMsg(int $cid, string $head, string $tail): void
    {
        $this->raiseOut($cid, $this->lit($head), $this->lit($tail));
    }

    /** Raise php's Error `$msg` (a compile-time text); lowering goes on in a dead block. */
    private function raiseText(string $msg): void
    {
        $this->raise('Error', $this->lit($msg), false);
        $this->start($this->f->newBlock());
    }

    /** php's "from global scope" / "from scope S" of a visibility error raised in the function being lowered. */
    private function scopeText(): string
    {
        $cur = $this->fnClass();
        return $cur === '' ? 'global scope' : 'scope ' . \ltrim($this->ct->classes[$cur]->display(), '\\');
    }

    /**
     * May the function being lowered see a member `$vis` declared in `$decl`? php: private only from `$decl`
     * itself, protected from a class of the same tree.
     */
    private function visibleFrom(string $vis, string $decl): bool
    {
        // ponytail: a rebound closure's scope is the bind's run-time scope argument; its members are not checked
        // (php raises for a scope that may not see them) — a scope word in the closure object if a program needs it.
        // Prelude code is php's internal functions: it sees every member (unserialize, the printers)
        if ($vis === 'public' || $vis === '' || $decl === '' || $this->anyVis || $this->fd->isPrelude
            || isset(self::$bound[$this->fn])) {
            return true;
        }
        $cur = $this->fnClass();
        if ($cur === '') {
            return false;
        }
        if ($vis === 'private') {
            return $cur === $decl;
        }
        return $this->ct->isA($cur, $decl) || $this->ct->isA($decl, $cur);
    }

    /** An owned method result `$r` (class of `$t`) as the owned cell a cell-typed call site hands out. */
    private function ownedCell(int $r, Type $t): int
    {
        $rk = self::kind($t);
        if ($t->kind === Type::KIND_VOID || ($rk === '' && $t->kind !== Type::KIND_UNKNOWN)) {
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if ($rk === 'c' || $rk === '') {
            return $this->cellMark($r);
        }
        $en = self::enumOf($t);
        if ($en !== null) {
            return $this->boxPayload($this->enumCase($en, $r), MemoryAbi::CELL_TAG_OBJ);
        }
        if ($rk === 'f') {
            return $this->boxFloat($r);
        }
        if ($rk === 'i') {
            return $t->kind === Type::KIND_BOOL ? $this->boxPayload($r, MemoryAbi::CELL_TAG_BOOL) : $this->boxInt($r);
        }
        if ($rk === 'o') {
            return $this->objCell($r);
        }
        if ($rk === 's') {
            // a `?string` method answering null (0 or the NULL_STR word) is the null cell
            return $this->boxTyped($r, $t)[0];
        }
        return $this->boxPayload($r, MemoryAbi::CELL_TAG_ARRAY);
    }

    /** An object pointer as a cell: NULL (a `?C` result) is the null cell. */
    private function objCell(int $p): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $nb = $this->f->newBlock();
        $yb = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $nb->id, $yb->id));
        $this->start($yb);
        $this->emit(new LirOp('mov', $d, [$this->boxPayload($p, MemoryAbi::CELL_TAG_OBJ)]));
        $this->br($join);
        $this->start($nb);
        $this->emit(new LirOp('const', $d, [], MemoryAbi::CELL_NULL));
        $this->start($join);
        return $d;
    }

    /** Hold owned cell `$c` at this site until it runs again or the function returns (a borrow to the consumer). */
    private function holdCellResult(int $c, bool $frame = false): int
    {
        $h = $this->heldSlot($frame);
        $this->cellDrop($h);
        $this->emit(new LirOp('mov', $h, [$c]));
        return $h;
    }

    /** @var list<int> per enclosing arm switch ({@see cidSwitch}): the next hold ordinal inside the arm being lowered */
    private array $armSeq = [];
    /** @var list<array<string, int>> per enclosing arm switch: hold ordinal (+ f / n) → the slot every arm of that switch shares */
    private array $armSlots = [];

    /**
     * A `magicHeld` slot for a hold. The arms of one switch are alternatives (one runs), so the n-th hold of every arm
     * shares one slot: a slot per arm made a site cost (classes with the method) slots, each dropped at every exit.
     */
    private function heldSlot(bool $frame): int
    {
        $np = \count($this->armSeq);
        if ($np > 0) {
            $key = (string)$this->armSeq[$np - 1] . ($frame ? 'f' : 'n');
            $this->armSeq[$np - 1]++;
            if (isset($this->armSlots[$np - 1][$key])) {
                return $this->armSlots[$np - 1][$key];
            }
        }
        $h = $this->cellMark($this->f->newVreg());
        $this->magicHeld[] = $h;
        if ($np > 0) {
            $this->armSlots[$np - 1][$key] = $h;
        }
        return $h;
    }

    /**
     * Evaluate a cell receiver: [cell, owned]. A fresh cell (a call's result) is owned by the site; a borrowed one
     * that is not a local is retained, since the callee may overwrite the slot it was read from.
     * @param ?Node[] $after
     * @return array{int, bool}
     */
    private function cellRecv(Node $obj, ?array $after = null): array
    {
        $u = self::under($obj);
        // an object temporary (`f()->m()` with `f(): SomeInterface`) is a +1 the box hands on, not a borrow to retain
        $owned = $this->cellOwned($obj) || (self::kind($u->type) === 'o' && $this->own->classifyTemp($u) > 0);
        $c = $this->cellOf($obj);
        if (!$owned && !($obj instanceof LoadLocal) && !$this->stableElemRecv($obj, $after)) {
            $this->cellRetain($c);
            $owned = true;
        }
        if ($owned) {
            $this->pushTmp($c, 'c');
        }
        return [$c, $owned];
    }

    private const STABLE_ARG_KINDS = ['int_const' => true, 'float_const' => true, 'string_const' => true, 'bool_const' => true,
        'null_const' => true, 'load_local' => true, 'add' => true, 'sub' => true, 'mul' => true, 'div' => true, 'mod' => true, 'neg' => true,
        'not' => true, 'bitop' => true, 'bitnot' => true, 'concat' => true, 'cmp' => true, 'ternary' => true, 'cast' => true,
        'array_access' => true, 'box' => true];

    /**
     * `$a[k]` of a plain local array `$a` with the arguments `$after` evaluated after it: nothing can write `$a`'s slot
     * before the call is done (the callee cannot reach a local that is no reference; a shared buffer copies on write),
     * provided the key and the arguments only read and compute (no store, call, by-ref pass, `extract()`): the borrow holds.
     * @param ?Node[] $after
     */
    private function stableElemRecv(Node $obj, ?array $after): bool
    {
        if ($after === null || !($obj instanceof \Compile\Mir\ArrayAccess_) || !($obj->array instanceof LoadLocal) || $this->isRef($obj->array->name)
            || !isset($this->locals[$obj->array->name]) || self::kind($obj->array->type) !== 'a' || !self::stableArg($obj->index)) {
            return false;
        }
        foreach ($after as $a) {
            if (!self::stableArg($a)) {
                return false;
            }
        }
        return true;
    }

    private static function stableArg(Node $n): bool
    {
        if (!isset(self::STABLE_ARG_KINDS[$n->kind])) {
            return false;
        }
        foreach (\Compile\Mir\Walk::children($n) as $c) {
            if ($c !== null && !self::stableArg($c)) {
                return false;
            }
        }
        return true;
    }

    /** A receiver the front end typed as no object (int, float, bool, string, array, null). */
    private static function scalarRecv(Node $obj): bool
    {
        return \in_array($obj->type->kind, [Type::KIND_INT, Type::KIND_BOOL, Type::KIND_FLOAT, Type::KIND_STRING, Type::KIND_ARRAY, Type::KIND_NULL], true);
    }

    /**
     * A member access on a receiver typed as no object: evaluated, then php's Error `$prefix` + its type name
     * ("Call to a member function m() on int"). Yields a placeholder of the node's class on the dead path.
     */
    private function scalarRecvError(Node $obj, string $prefix, Type $t): int
    {
        [$c, $raw] = $this->boxNode($obj);
        $rel = $obj->type->kind === Type::KIND_INT ? 'c' : $this->rawRel($obj);
        $tn = $this->call(CellRuntime::VALNAME, [$c, $this->kInt(CellRuntime::K_CELL)], 's');
        if ($rel !== '') {
            $this->releaseKind($rel, $rel === 'c' ? $c : $raw);
        }
        $this->raise('Error', $this->call(Runtime::CONCAT, [$this->lit($prefix), $tn], 's'), true);
        $this->start($this->f->newBlock());
        $k = self::kind($t);
        return $this->cellZero($k === '' ? 'i' : $k);
    }

    // ── method calls ──────────────────────────────────────────────────

    /**
     * `$c->m(args)` on a cell: per class the method's body (its result boxed), `__call`, or php's Error (undefined,
     * private / protected from here); a non-object is "Call to a member function m() on <type>". The arguments are
     * evaluated inside each arm (php: after the method is found). The site gets an owned cell.
     */
    private function cellMethodCall(MethodCall_ $n, string $base = ''): int
    {
        if (NativeLib::$building) {
            return $this->importMethod($n);
        }
        // the site's class: a cell, or the one class every target answers (the front end typed it so); void → a dropped cell
        $want = self::kind($n->type);
        $rk = $want === '' ? 'c' : $want;
        $m = $n->method;
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($n->object, $n->args);
        $tsp = $this->inCellHelper ? (self::$cellHelpers[$this->fn] ?? null) : null;
        if ($tsp !== null && $tsp->tab) {
            // a table-backed helper's body: the lookup (`k`), or the lookup and the call (`m`)
            $d = $this->cellTabCall($n, $c, $tsp->kind === 'k');
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $shared = $this->cellShareMeth($n);
        if ($shared !== null) {
            // the arms are the shared helper's: the receiver and the arguments are the site's ({@see LowerCellShare})
            if ($shared[1] !== '') {
                $this->cellShareCall($shared[1], $c, $n->line);
            }
            $sargs = \array_merge([new LoadLocal($this->bindCellRecv($c), Type::cell())], $n->args);
            if (self::$cellHelpers[$shared[0]]->tab) {
                $sargs = \array_merge($sargs, $this->cellTabScope());
                $sargs[] = new \Compile\Mir\Call('__nat_dsite', [new \Compile\Mir\StringConst($this->dynSiteAt($n->line), Type::string_())], Type::int_());
            } elseif (self::cellMethShort($n)) {
                $sargs[] = new \Compile\Mir\StringConst($this->fd->file !== '' && $n->line > 0 ? ' in ' . $this->fd->file . ' on line ' . (string)$n->line : '', Type::string_());
            }
            $call = new \Compile\Mir\Call($shared[0], $sargs, $want === '' ? Type::void() : self::cellMethodResult($n->type));
            $call->line = $n->line;
            $call->ownLive = $n->ownLive;
            $d = $this->expr($call);
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return $want === '' ? $this->kInt(0) : $d;
        }
        /** @var array<string, string[]> $calls `call:<__call fn>` → its classes (the `__call` arms of this site) */
        $calls = [];
        $callEntry = null;
        $callArgs = '';
        $inner = false;
        $key = function (string $k) use ($m, &$calls): string {
            $fn = $this->ct->methodFn($k, $m);
            if ($fn === '') {
                $call = $this->ct->methodFn($k, '__call');
                if ($call !== '' && $m !== '__call' && !$this->cellCheck) {
                    $calls['call:' . $call][] = $k;
                }
                return $call !== '' && $m !== '__call' ? ($this->cellCheck ? 'ok' : 'call:' . $call) : 'undef';
            }
            $meta = $this->ct->classes[$k]->methodMeta[$m] ?? null;
            if ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass)) {
                // php hands an inaccessible method to `__call`, as an undefined one
                $call = $this->ct->methodFn($k, '__call');
                if ($call === '') {
                    return 'vis:' . $meta->visibility . ':' . $meta->declaringClass;
                }
                if (!$this->cellCheck) {
                    $calls['call:' . $call][] = $k;
                }
                return $this->cellCheck ? 'ok' : 'call:' . $call;
            }
            return $this->cellCheck ? 'ok' : 'fn:' . $fn;
        };
        $arm = function (string $k, Node $recv, int $cid) use ($n, $m, $key, $rk, &$arm, &$calls, &$callEntry, &$callArgs, &$inner): int {
            $g = $key($k);
            if (\str_starts_with($g, 'call:') && !$inner && \count($calls) > 1) {
                // several `__call` bodies: the first such arm builds `[$m, [args]]` once and switches over the bodies;
                // the others branch to it (an arm per class each built the argument array)
                if ($callEntry !== null) {
                    $this->br($callEntry);
                    $this->start($this->f->newBlock());
                    return $this->cellZero($rk);
                }
                $callEntry = $this->cur;
                $els = self::callArgElements($n);
                $mark = \count($this->tmpV);
                $arr = $this->expr(new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell())));
                $this->pushTmp($arr, 'a');
                $callArgs = "\0cargs" . (string)$this->nCellRecv++;
                $this->locals[$callArgs] = $arr;
                $this->localKind[$callArgs] = 'a';
                $d = $this->cellJoinVreg($rk);
                $join = $this->f->newBlock();
                $inner = true;
                $this->cidSwitch($calls, $cid, $recv instanceof LoadLocal ? $recv->name : '', $arm, $rk, $d, $join);
                $inner = false;
                $this->start($join);
                $this->truncTmp($mark);
                $this->arrRelease($arr);
                return $d;
            }
            if ($g === 'undef') {
                $this->raiseClassMsg($cid, 'Call to undefined method ', '::' . $m . '()');
                return $this->cellZero($rk);
            }
            if (\str_starts_with($g, 'vis:')) {
                [, $vis, $decl] = \explode(':', $g, 3);
                $this->raiseText('Call to ' . $vis . ' method ' . \ltrim($this->ct->classes[$decl]->display(), '\\') . '::' . $m . '() from ' . $this->scopeText());
                return $this->cellZero($rk);
            }
            if ($g === 'ok') {
                return $this->cellZero($rk);
            }
            $static = false;
            if (\str_starts_with($g, 'call:')) {
                $fn = \substr($g, 5);
                $els = self::callArgElements($n);
                $args = [new \Compile\Mir\StringConst($m, Type::string_()), $inner ? new LoadLocal($callArgs, Type::vec(Type::cell())) : new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))];
            } else {
                $fn = \substr($g, 3);
                $static = $this->ct->classes[$k]->methodMeta[$m]->isStatic ?? false;
                $args = $this->cellRecvArgs($this->callee($fn), $n, $static ? 0 : 1);
                if ($args === null) {
                    return $this->cellZero($rk);
                }
            }
            $rt = $this->callee($fn)->returnType;
            if ($rt->kind === Type::KIND_UNKNOWN && !$this->callee($fn)->isGenerator && !self::returnsValue($this->callee($fn)->body)) {
                // an untyped method that returns no value (`$o->__construct()`): php's null, not its return register
                $rt = Type::void();
            }
            if ($static) {
                // `$o->m()` of a static method: php calls it without the object (surplus pure arguments dropped, as php does)
                $sfd = $this->callee($fn);
                $np = \count($sfd->params);
                if (\count($args) > $np && ($np === 0 || !$sfd->params[$np - 1]->variadic)) {
                    // ponytail: a computed surplus runs before the bound arguments (php: after them)
                    $this->dropSurplus(\array_values(\array_filter(\array_slice($args, $np), static fn(Node $x): bool => !self::dupSafeArg($x))));
                    $args = \array_slice($args, 0, $np);
                }
                $sc = new \Compile\Mir\Call($fn, $args, $rt);
                $sc->line = $n->line;
                $sc->ownLive = $n->ownLive;
                $r = $this->expr($sc);
            } else {
                $mc = new MethodCall_($recv, $m, $args, $rt);
                $mc->direct = $fn;
                $mc->argsUnbound = $n->argsUnbound;
                $mc->line = $n->line;
                $mc->ownLive = $n->ownLive;
                $mc->srcArgc = $n->srcArgc;
                $r = $this->methodCall($mc);
            }
            if ($rk === 'c') {
                return $this->ownedCell($r, $rt);
            }
            $tk = self::kind($rt);
            if ($tk === 'c' && ($rk === 'i' || $rk === 'f')) {
                return $this->typedResult($n->type, $this->cellMark($r));
            }
            if ($tk !== $rk && ($rk === 'i' || $rk === 'f') && $tk !== '') {
                // a class whose method answers another class than the site reads (`count($c)` of a Countable whose
                // `count()` is untyped): boxed, then php's conversion to the site's class
                return $this->typedResult($n->type, $this->cellMark($this->ownedCell($r, $rt)));
            }
            if ($tk === 'c' && ($rk === 'a' || ($rk === 'o' && self::enumOf($n->type) === null && $n->type->class !== 'Ffi\\Ptr'))) {
                // a class answering a cell (a `__call` forwarder, an untyped method) where the site reads an array / object
                // (`$e->getTrace()` over a cell `$e` that may be a Doctrine repository): the cell's payload when its tag fits, else the TypeError
                return $this->unboxPtr($n->type, $this->ownedCell($r, $rt), $k . '::' . $m . '(): Return value must be of type ' . $n->type->toString(), ' returned');
            }
            if ($tk !== $rk && $tk !== '' && ($rk === 'a' || $rk === 'o')) {
                // a class whose method answers a string / int / float (a `__call` forwarder `return $this->stack[..] ?? 'x'`) where the
                // site reads an array / object: the value is released, php's TypeError when it runs
                $tn = $this->call(CellRuntime::VALNAME, [$this->ownedCell($r, $rt), $this->kInt(CellRuntime::K_CELL)], 's');
                $m1 = $this->call(Runtime::CONCAT, [$this->lit($k . '::' . $m . '(): Return value must be of type ' . $n->type->toString() . ', '), $tn], 's');
                $m2 = $this->call(Runtime::CONCAT, [$m1, $this->sfx(' returned')], 's');
                $this->release($m1);
                $this->raise('TypeError', $m2, true);
                $this->start($this->f->newBlock());
                return $this->cellZero($rk);
            }
            $void = $rt->kind === Type::KIND_VOID;
            if ($tk !== $rk && ($void || ($tk !== '' && $rk === 's'))) {
                // a `__call` forwarder (`: void`, or returning mixed / another class: Process\Pipe's PendingProcess where
                // the site reads Throwable::getMessage) where the site reads what the other classes of the name answer: its
                // cell (null when void) as that class, php's TypeError when it is not one
                $cv = $void ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->ownedCell($r, $rt);
                if ($rk === 'i' || $rk === 'f') {
                    return $this->typedResult($n->type, $cv);
                }
                return $this->unboxTo($n->type, $cv, $k . '::' . $m . '(): Return value must be of type ' . $n->type->toString() . ', ', ' returned', true);
            }
            if ($tk !== $rk) {
                $this->reject('method ' . $k . '::' . $m . ' into', $n->type->toString() . ' from ' . $rt->toString());
            }
            return $r;
        };
        $d = $this->cellObjSwitch($c, $rk, $key, $arm, null, 'Call to a member function ' . $m . '() on ', $base);
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
        if ($want === '') {
            $this->cellDrop($d);
            return $this->kInt(0);
        }
        return $d;
    }

    /**
     * `__call`'s `$arguments` for site `$n`: the arguments as written, a pack the front end made by the method's NAME
     * ({@see MethodCall_::$packedFixed}) spread back.
     * @return \Compile\Mir\ArrayElement_[]
     */
    private static function callArgElements(MethodCall_ $n): array
    {
        $args = $n->args;
        $pack = null;
        if ($n->packedFixed >= 0 && $args !== []) {
            $last = $args[\count($args) - 1];
            if ($last instanceof \Compile\Mir\ArrayLit) {
                $pack = $last;
                $args = \array_slice($args, 0, $n->packedFixed);
            }
        }
        /** @var \Compile\Mir\ArrayElement_[] $els */
        $els = [];
        foreach ($args as $a) {
            $els[] = new \Compile\Mir\ArrayElement_(null, $a);
        }
        if ($pack !== null) {
            foreach ($pack->elements as $e) {
                $els[] = $e;
            }
        }
        return $els;
    }

    /**
     * A table-backed method-call helper's scope operands for the function being lowered: its class id (0 global code,
     * {@see MemoryAbi::MTAB_SCOPE_ANY} for a bound closure, which sees every member as {@see visibleFrom} has it) and name.
     * @return Node[]
     */
    private function cellTabScope(): array
    {
        $cls = $this->fnClass();
        $scope = isset(self::$bound[$this->fn]) ? MemoryAbi::MTAB_SCOPE_ANY : ($cls === '' ? 0 : $this->ct->classId($cls));
        return [new IntConst($scope, Type::int_()), new \Compile\Mir\StringConst($cls === '' ? '' : \ltrim($this->ct->classes[$cls]->display(), '\\'), Type::string_())];
    }

    /**
     * The body of a table-backed method-call helper ({@see LowerCellShare::cellMethodHelpers}), `$c->m(args)` through the
     * method-name table: the helper's inline cache by (class id, calling scope); on a miss (or a non-object)
     * `__nat_meth_res` — the row's lookup and visibility from the scope operand, the cache fill, php's Error for a
     * non-object or an undefined / inaccessible method. A lookup helper (`$lookup`) stops there: its site runs the arguments
     * after it. Else the arguments (the helper's parameters) boxed into the frame's argument slots and one call of the
     * entry's thunk `(env, argc, argv, object, entry)` (a `__call` class's entry holds `__nat_magic_call`); the value is the
     * result cell converted to the helper's result type (owned).
     */
    private function cellTabCall(MethodCall_ $n, int $c, bool $lookup): int
    {
        $m = $n->method;
        $live = $n->ownLive !== [] ? $n->ownLive : $this->stmtLive;
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $scope = $this->expr(new LoadLocal('__scope', Type::int_()));
        $sym = 'nrt_mic_' . $this->f->symbol . '_' . (string)$this->f->nextVreg;
        $this->rt->bss[$sym] = MemoryAbi::MTAB_IC_SLOTS * MemoryAbi::MTAB_IC_ENTRY;
        $ic = $this->adrSym($sym);
        $e = $this->f->newVreg();
        $got = $this->f->newBlock();
        $miss = $this->f->newBlock();
        $obj = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $miss->id, $obj->id));
        $this->start($obj);
        $key = $this->icKey($this->cellCid($c), $scope);
        $this->emit(new LirOp('mov', $e, [$this->icSlot($ic, $key)]));
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 0), $key], 0, false, '', 'eq', $got->id, $miss->id));
        $this->start($miss);
        $r = $this->f->newVreg();
        $this->emit(new LirOp('call', $r, [$c, $this->lit($m), $this->lit(\strtolower($m)), $scope, $this->expr(new LoadLocal('__sname', Type::string_())), $ic], 0, false, self::symbol(self::MRES)));
        $this->checkExc($live);
        $this->emit(new LirOp('mov', $e, [$r]));
        $this->br($got);
        $this->start($got);
        if ($lookup) {
            return $this->kInt(0);
        }
        // (the arguments are the helper's parameters: nothing between the lookup and the call refills the cache)
        $th = $this->ldw($e, MemoryAbi::MTAB_IC_THUNK);
        $env = $this->alu('and', $p, $this->ldw($e, MemoryAbi::MTAB_IC_MASK));
        $mark = \count($this->tmpV);
        /** @var array<int, array{0: string, 1: int}> $rel */
        $rel = [];
        /** @var int[] $vals */
        $vals = [];
        foreach ($n->args as $a) {
            [$v, $raw] = $this->boxNode($a);
            if ($this->cellOwned($a)) {
                $this->pushTmp($v, 'c');
                $rel[] = ['c', $v];
            } elseif ($raw >= 0 && $this->rawRel($a) !== '') {
                $this->pushTmp($raw, $this->rawRel($a));
                $rel[] = [$this->rawRel($a), $raw];
            }
            $vals[] = $v;
        }
        $argc = \count($vals);
        $base = $this->slotTop;
        $argv = $this->kInt(0);
        if ($argc > 0) {
            $this->slotTop += $argc;
            $this->f->frameSlots = \max($this->f->frameSlots, $this->slotTop);
            $argv = $this->fslot($base);
            foreach ($vals as $i => $v) {
                $this->emit(new LirOp('st', -1, [$v, $argv], 8 * $i));
            }
        }
        $this->emit(new LirOp('st', -1, [$this->expr(new LoadLocal('__site', Type::int_())), $this->adrSym(self::DYN_SITE)], 0));
        $out = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('calli', $out, [$th, $env, $this->kInt($argc), $argv, $c, $e], 0, false, self::symbol(self::MMAGIC) . ',*'));
        $this->slotTop = $base;
        $this->checkExc($live);
        $this->truncTmp($mark);
        foreach ($rel as [$k, $v]) {
            $this->releaseKind($k, $v);
        }
        if (self::kind($n->type) === '') {
            $this->cellDrop($out);
            return $this->kInt(0);
        }
        return $this->cellResult($n->type, $out);
    }
    /**
     * The arguments of `$n` for target `$fd` (the front end typed them against no signature): an argument of
     * another type than its parameter goes through php's coercion as a cell ({@see LowerCells::cellArg}); too few
     * raise php's ArgumentCountError (null: the arm ends there).
     * @return ?Node[]
     */
    private function cellRecvArgs(FunctionDef $fd, MethodCall_ $n, int $skip = 1): ?array
    {
        $args = $this->boundArgs($fd, $skip, $n);
        $req = 0;
        $np = \count($fd->params) - $skip;
        foreach ($fd->params as $i => $p) {
            if ($i >= $skip && $p->default === null && !$p->variadic) {
                $req = $i - $skip + 1;
            }
        }
        if (\count($args) < $req) {
            $pre = 'Too few arguments to function ' . $this->fnDisplay($fd) . '(), ' . (string)\count($args) . ' passed';
            $post = ' and ' . ($req === $np ? 'exactly' : 'at least') . ' ' . (string)$req . ' expected';
            if ($this->inCellHelper && isset($this->localKind['__at'])) {
                // a shared helper: the site's position is its last parameter
                $this->raiseParts('ArgumentCountError', [[$this->lit($pre), 's'], [$this->expr(new LoadLocal('__at', Type::string_())), 's'], [$this->lit($post), 's']]);
            } else {
                $this->raise('ArgumentCountError', $this->lit($pre . ($this->fd->file !== '' && $n->line > 0 ? ' in ' . $this->fd->file . ' on line ' . (string)$n->line : '') . $post), false);
            }
            $this->start($this->f->newBlock());
            return null;
        }
        /** @var Node[] $out */
        $out = [];
        $variadic = $np > 0 && $fd->params[\count($fd->params) - 1]->variadic;
        foreach ($args as $i => $a) {
            $p = $fd->params[$i + $skip] ?? null;
            if ($p === null && !$variadic) {
                // a surplus argument: func_get_args() reads it, else it is evaluated and dropped ({@see callMethod})
                $out[] = $a;
                continue;
            }
            $out[] = $p !== null && !$p->byRef && !$p->variadic && $this->needsCoerce($p->type, $a) ? new \Compile\Mir\Box_($a, Type::cell()) : $a;
        }
        return $out;
    }

    // ── properties ────────────────────────────────────────────────────

    /**
     * How class `$k` answers an access to `$prop` (`$magic` = `__get` / `__set` / `__isset` / `__unset`): 'slot:…'
     * (a declared, visible slot; the rest of the key groups classes with one layout and hook), 'magic:<fn>',
     * 'vis:<visibility>' (no class: its Error names the object's class from the class id), or 'none'.
     */
    private function propKeyOf(string $k, string $prop, string $magic): string
    {
        $cd = $this->ct->classes[$k];
        $mg = $this->ct->methodFn($k, $magic);
        if ($cd->propertyOffset($prop) < 0) {
            return $mg !== '' ? 'magic:' . $mg : ($cd->hasBag ? 'bag' : 'none');
        }
        $meta = $cd->propertyMeta[$prop] ?? null;
        if ($meta !== null && !$this->visibleFrom($meta->visibility, $meta->declaringClass)) {
            if ($meta->visibility === 'private' && $meta->declaringClass !== $k) {
                // php: a parent's private property is invisible to the child (the name is undeclared: magic, dynamic, undefined)
                return $mg !== '' ? 'magic:' . $mg : ($cd->hasBag ? 'bag' : 'none');
            }
            // php: an inaccessible property goes to the magic method when there is one; its Error names the object's class
            return $mg !== '' ? 'magic:' . $mg : 'vis:' . $meta->visibility;
        }
        $hk = $cd->propHooks[$prop] ?? [];
        return 'slot:' . ($meta->declaringClass ?? $k) . ':' . (string)$cd->propertyOffset($prop) . ':' . (string)$cd->initMapOffset
            . ':' . (string)($hk['get'] ?? '') . ':' . (string)($hk['set'] ?? '') . ':' . $k;
    }

    /**
     * What a read of `$prop` through class `$k` lowers to ({@see cellReadArm}): equal for two classes when one arm serves
     * both — the same declared slot, hook, slot type and init test; a magic, inaccessible or undeclared name likewise.
     * A bag or a typed-reference slot keeps its class.
     */
    private function readSig(string $k, string $prop): string
    {
        $g = $this->propKeyOf($k, $prop, '__get');
        if (isset(Program::$tref[$k . '::' . $prop])) {
            return $g . ':' . $k;
        }
        if (!\str_starts_with($g, 'slot:')) {
            return $g;
        }
        // (not the declaring class: a subclass redeclaring a public slot reads it alike, unless the init test names it)
        $cd = $this->ct->classes[$k];
        $get = (string)(($cd->propHooks[$prop] ?? [])['get'] ?? '');
        $t = $this->hookFn(Type::obj($k), $prop, 'get') !== '' ? '' : $this->slotType($k, $prop)->toString();
        $init = $cd->initChecked($prop) ? (string)$cd->initMapBit($prop) . ':' . ($cd->propertyMeta[$prop]->declaringClass ?? $k) : '-';
        return 'slot:' . (string)$cd->propertyOffset($prop) . ':' . (string)$cd->initMapOffset . ':' . $get . ':' . $t . ':' . $init
            . ':' . $cd->propDisplayName($prop);
    }

    /**
     * The key of the arm of an ArrayAccess protocol call `$m` on class `$k`: the implementing method. The arm is a call
     * of it (a receiver typed `$k` dispatches over the concrete classes at or below `$k`: when they disagree on the
     * method the arm names their class ids, so it keeps the class).
     */
    private function aaKey(string $k, string $m): string
    {
        if (!$this->ct->isA($k, 'ArrayAccess')) {
            return 'no';
        }
        $fn = $this->ct->methodFn($k, $m);
        foreach ($this->ct->concrete($k) as $c) {
            if ($this->ct->methodFn($c, $m) !== $fn) {
                return 'aa:' . $k;
            }
        }
        return 'aa:fn:' . $fn;
    }

    /**
     * What an isset / unset of `$prop` through class `$k` lowers to ({@see propIsset}, {@see propUnset}): equal for two
     * classes when one arm serves both — the same slot (offset, slot kind, init bit and map) and, for an unset, the same
     * readonly state (own flag + the declaring class the Error names) and slot width. A typed-reference, hooked or lazy slot and an
     * enum keep their class; an inaccessible name is one arm per visibility, a magic one per method, a bag one arm (the
     * bag word is found from the class id at run time).
     */
    private function probeSig(string $k, string $prop, string $magic, bool $unset): string
    {
        if (self::enumOf(Type::obj($k)) !== null) {
            return 'enum:' . $k;
        }
        $g = $this->propKeyOf($k, $prop, $magic);
        if (!\str_starts_with($g, 'slot:')) {
            return $g;
        }
        $cd = $this->ct->classes[$k];
        if (isset(Program::$tref[$k . '::' . $prop]) || isset(ClassTable::$lazyHolders[$k]) || ($cd->propHooks[$prop] ?? []) !== []) {
            return $g;
        }
        $sig = 'slot:' . (string)$cd->propertyOffset($prop) . ':' . (string)$cd->initMapOffset . ':' . (string)$cd->initMapBit($prop)
            . ':' . self::kind($this->slotType($k, $prop));
        if ($unset) {
            $ro = $cd->propertyReadonly[$prop] ?? false;
            $sig .= ':' . (string)$cd->propertyWidth($prop) . ':' . ($ro ? 'ro:' . ($cd->propertyMeta[$prop]->declaringClass ?? $k) : 'rw');
        }
        return $sig;
    }
    /** php's "Cannot access private property C::$p", C the object's class (named from its class id: one arm per visibility). */
    private function visErr(string $g, string $prop, int $cid): void
    {
        $this->raiseClassMsg($cid, 'Cannot access ' . \substr($g, 4) . ' property ', '::$' . $prop);
    }

    /**
     * `$c->p` on a cell: a BORROWED cell. A declared slot boxed (an owned box, a BIGINT or a get hook's result, is
     * held by the site), `__get`, or php's Error: "Undefined property: C::$p" (a warning in php), an inaccessible
     * slot, and for a non-object "Attempt to read property "p" on <type>" (a warning in php).
     */
    private function cellPropRead(PropertyAccess_ $n): int
    {
        $rk = self::kind($n->type);
        if ($rk === 'o' || $rk === 's' || ($rk === 'i' && self::enumOf($n->type) === null) || $rk === 'f') {
            // a typed read off a cell receiver (the front end's claim of the slot's class): the cell read, then its payload
            // (a borrow, as the cell read is; null the null object / string)
            $c = $this->cellPropRead(new PropertyAccess_($n->object, $n->property, Type::cell()));
            return $this->unboxTo($n->type, $c, 'Cannot read property ' . $n->property . ' as ' . $n->type->toString(), '', true);
        }
        if ($rk !== 'c') {
            $this->rejectNode($n);
        }
        $p = $n->property;
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($n->object);
        $key = fn(string $k): string => $this->readSig($k, $p);
        // some class hooks the name: the read is the consumer's +1 on every arm (Ownership::hookFreshRead), as on LLVM
        $fresh = $this->own->hookFreshRead($n);
        $h = $this->cellShareFor('r', $p, $this->quietProp, null, $n->object instanceof LoadLocal && $this->reboundThis($n->object));
        if ($h !== '') {
            $r = $this->cellShareCall($h, $c, $n->line);
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return $fresh ? $r : $this->holdCellResult($r);
        }
        $arm = fn(string $k, Node $recv, int $cid): int => $this->cellReadArm($k, $recv, $cid, $p, $fresh);
        $quiet = $this->quietProp ? fn(): int => $this->cellConst(MemoryAbi::CELL_NULL) : null;
        $enumD = $this->cellEnumProp($c, $p);
        $d = $this->cellObjSwitch($c, 'c', $key, $arm, $quiet, 'Attempt to read property "' . $p . '" on ');
        if ($enumD !== null) {
            $this->emit(new LirOp('mov', $enumD[0], [$d]));
            $this->br($enumD[1]);
            $this->start($enumD[1]);
            $d = $enumD[0];
        }
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * `name` / `value` of an enum case in cell `$c` (an enum need not be a class of the table): per enum that has the
     * property, its case singleton's class id selects the table read by the singleton's ordinal, boxed; the code
     * after returns falls through to the class switch. [joined cell vreg, join block], or null when no enum has `$p`.
     * @return array{int, \Compile\Native\LirBlock}|null
     */
    private function cellEnumProp(int $c, string $p): ?array
    {
        /** @var \Compile\Mir\EnumDef[] $ens */
        $ens = [];
        foreach (self::$enumDefs as $en) {
            if ($p === 'name' || ($p === 'value' && $en->backing !== '')) {
                $ens[] = $en;
            }
        }
        if ($ens === []) {
            return null;
        }
        $d = $this->cellMark($this->f->newVreg());
        $join = $this->f->newBlock();
        $obj = $this->f->newBlock();
        $rest = $this->f->newBlock();
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $obj->id, $rest->id));
        $this->start($obj);
        $cid = $this->cellCid($c);
        foreach ($ens as $en) {
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($en->classId)], 0, false, '', 'eq', $hit->id, $next->id));
            $this->start($hit);
            $ord = $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
            $at = $this->f->newVreg();
            $this->emit(new LirOp('add', $at, [$this->adrSym($this->enumTable($en, $p)), $this->aluK('lsli', $ord, 3)]));
            $w = $this->ldw($at, 0);
            if ($p === 'value' && $en->backing === 'int') {
                // an int past the cell's 48-bit payload is an owned box: held by the site, the read stays a borrow
                $bx = $this->boxInt($w);
                $this->holdCellResult($bx);
                $this->emit(new LirOp('mov', $d, [$bx]));
            } else {
                $this->emit(new LirOp('mov', $d, [$this->boxPayload($w, MemoryAbi::CELL_TAG_PTR)]));
            }
            $this->br($join);
            $this->start($next);
        }
        $this->br($rest);
        $this->start($rest);
        return [$d, $join];
    }

    /** One class arm of a property read on a cell receiver ({@see cellPropRead}): `$recv` narrowed to class `$k`. */
    private function cellReadArm(string $k, Node $recv, int $cid, string $p, bool $fresh = false): int
    {
        $cd = $this->ct->classes[$k];
        if (!$this->quietProp || !$cd->initChecked($p) || isset(ClassTable::$lazyHolders[$k])
            || !\str_starts_with($this->propKeyOf($k, $p, '__get'), 'slot:') || $this->hookFn(Type::obj($k), $p, 'get') !== '') {
            return $this->cellReadArmSlot($k, $recv, $cid, $p, $fresh);
        }
        // `??` / isset over a typed slot that may be uninitialized (never assigned, or unset): not set, no Error
        $bit = $cd->initMapBit($p);
        $o = $this->expr($recv);
        $w = $this->initedWord($k, $p, $o);
        $t = $this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
        $d = $this->cellJoinVreg('c');
        $unset = $this->f->newBlock();
        $set = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'eq', $unset->id, $set->id));
        $this->start($unset);
        $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        $this->br($join);
        $this->start($set);
        $r = $this->cellReadArmSlot($k, $recv, $cid, $p, $fresh);
        $this->emit(new LirOp('mov', $d, [$r]));
        $this->br($join);
        $this->start($join);
        return $d;
    }

    private function cellReadArmSlot(string $k, Node $recv, int $cid, string $p, bool $fresh): int
    {
        $g = $this->propKeyOf($k, $p, '__get');
        if (($g === 'none' || \str_starts_with($g, 'vis:')) && $this->quietProp) {
            // (`??` / isset: an undefined or inaccessible property is not set)
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if ($g === 'none') {
            $this->raiseClassMsg($cid, 'Undefined property: ', '::$' . $p);
            return $this->cellZero('c');
        }
        if (\str_starts_with($g, 'vis:')) {
            $this->visErr($g, $p, $cid);
            return $this->cellZero('c');
        }
        if (\str_starts_with($g, 'magic:') && $this->quietProp) {
            return $this->quietMagicRead($k, $recv, $p, \substr($g, 6), $fresh);
        }
        if (\str_starts_with($g, 'magic:') || $g === 'bag') {
            $r = \str_starts_with($g, 'magic:') ? $this->magicGet(new PropertyAccess_($recv, $p, Type::cell()), \substr($g, 6))
                : $this->bagRead(new PropertyAccess_($recv, $p, Type::cell()), $cid);
            if ($fresh) {
                $this->cellRetain($r);
            }
            return $r;
        }
        $hook = $this->hookFn(Type::obj($k), $p, 'get');
        $pt = $hook !== '' ? $this->callee($hook)->returnType : $this->plainType($k, $p);
        $pa = new PropertyAccess_($recv, $p, $pt);
        [$v, $raw] = $this->boxNode($pa);
        if ($fresh) {
            // the consumer owns the read: a hook's +1 and an owned box as they are, a slot's value retained
            if ($hook === '' && !$this->cellOwned($pa)) {
                $this->cellRetain($v);
            }
        } elseif ($hook !== '' && self::kind($pt) !== 'c') {
            // a get hook's read is the reader's +1 ({@see \Compile\Mir\Ownership::hookFreshRead})
            $this->holdCellResult($v);
        } elseif ($hook === '' && $this->cellOwned($pa)) {
            $this->holdCellResult($v);
        }
        return $v;
    }

    /** `??` / isset over a name class `$k` leaves to `__get`: php asks `__isset` first, without it the name is not set. */
    private function quietMagicRead(string $k, Node $recv, string $p, string $get, bool $fresh): int
    {
        $isFn = $this->ct->methodFn($k, '__isset');
        if ($isFn === '') {
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        $t = $this->issetAnswer($isFn, $this->expr($recv), [new \Compile\Mir\StringConst($p, Type::string_())]);
        $d = $this->cellJoinVreg('c');
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'ne', $yes->id, $no->id));
        $this->start($no);
        $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        $this->br($join);
        $this->start($yes);
        $r = $this->magicGet(new PropertyAccess_($recv, $p, Type::cell()), $get);
        if ($fresh) {
            $this->cellRetain($r);
        }
        $this->emit(new LirOp('mov', $d, [$r]));
        $this->br($join);
        $this->start($join);
        return $d;
    }

    /**
     * `$c->p = v` on a cell: a declared slot (the typed store), `__set`, or php's Error: "Creation of dynamic
     * property C::$p is deprecated" (php creates it), an inaccessible slot, and for a non-object "Attempt to
     * assign property "p" on <type>". The value is evaluated first, as php does ({@see hoistStoreValue}).
     */
    private function cellPropStore(StoreProperty $n): int
    {
        $p = $n->property;
        $rk = self::kind($n->type);
        if ($rk === '') {
            $rk = 'i';
        }
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($n->object);
        [$hv, $vRel, $vk] = $this->hoistStoreValue($n->value);
        if ($hv !== $n->value) {
            $n = clone $n;
            $n->value = $hv;
        }
        // an enum case is immutable (it can declare no `__set`): php's Error from one class-set test, never an arm per
        // enum and property. `name`, and a backed enum's `value`, are readonly; anything else cannot be created.
        /** @var int[] $roIds */
        $roIds = [];
        /** @var int[] $noIds */
        $noIds = [];
        foreach (self::$enumDefs as $en) {
            $id = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            if ($p === 'name' || ($p === 'value' && $en->backing !== '')) {
                $roIds[] = $id;
            } else {
                $noIds[] = $id;
            }
        }
        if ($roIds !== [] || $noIds !== []) {
            $go = $this->f->newBlock();
            $isObj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $go->id, $isObj->id));
            $this->start($isObj);
            $cid = $this->cellCid($c);
            foreach ([[$roIds, 'Cannot modify readonly property '], [$noIds, 'Cannot create dynamic property ']] as [$ids, $head]) {
                if ($ids === []) {
                    continue;
                }
                $bad = $this->f->newBlock();
                $next = $this->f->newBlock();
                $this->cidIn($cid, $ids, $bad, $next);
                $saved = $this->enterCold($bad);
                $this->raiseParts('Error', [[$this->lit($head), 's'], [$cid, 'n'], [$this->lit('::$' . $p), 's']]);
                $this->cur = $saved;
                $this->start($next);
            }
            $this->br($go);
            $this->start($go);
        }
        $key = fn(string $k): string => $this->storeSig($k, $p);
        $arm = fn(string $k, Node $recv, int $cid): int => $this->cellStoreArm($k, $recv, $cid, $n, $p, $rk);
        // (unserialize's generated leaf: only the classes its store table leaves to code, {@see LowerUnser})
        $this->unserOnly = \str_starts_with($this->fn, '__mc_unser_set_named') ? $p : null;
        if ($this->unserOnly !== null && !$this->unserAnyCode($p)) {
            // every class's store of this name is in the table: the leaf is unreachable
            $this->unserOnly = null;
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            $this->truncTmp($mark);
            return $this->cellZero($rk);
        }
        $this->noEnumArms = true;
        $d = $this->cellObjSwitch($c, $rk, $key, $arm, null, 'Attempt to assign property "' . $p . '" on ');
        $this->truncTmp($mark);
        if ($vRel >= 0) {
            $this->releaseKind($vk, $vRel);
        }
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /** One class arm of a property store on a cell receiver ({@see cellPropStore}); `$p` names the property (`$n`'s, or a dynamic name's candidate). */
    private function cellStoreArm(string $k, Node $recv, int $cid, StoreProperty $n, string $p, string $rk): int
    {
        $sen = self::enumOf(Type::obj($k));
        if ($sen !== null) {
            // an enum case is immutable ({@see storeProperty})
            $ro = $p === 'name' || ($p === 'value' && $sen->backing !== '');
            $this->raiseText(($ro ? 'Cannot modify readonly property ' : 'Cannot create dynamic property ') . \ltrim($sen->name, '\\') . '::$' . $p);
            return $this->cellZero($rk);
        }
        $g = $this->propKeyOf($k, $p, '__set');
        if ($g === 'none') {
            $ro = $this->readonlyChain($k);
            $this->raiseClassMsg($cid, $ro ? 'Cannot create dynamic property ' : 'Creation of dynamic property ', '::$' . $p . ($ro ? '' : ' is deprecated'));
            return $this->cellZero($rk);
        }
        if (\str_starts_with($g, 'vis:')) {
            $this->visErr($g, $p, $cid);
            return $this->cellZero($rk);
        }
        if ($n->value instanceof \Compile\Mir\RefCell_ && \str_starts_with($g, 'slot:') && self::kind($this->plainType($k, $p)) !== 'c' && !$this->isBindable($k, $p)) {
            // `$o->$name = &$v` into a typed slot no static `= &` made a cell (the name is a run-time string): the value is stored,
            // not the reference (the REF cell would be read as a plain value). ponytail: no aliasing; a by-name tref set would need every typed slot a cell.
            $n = clone $n;
            $n->value = $n->value->refSource;
        }
        if (\str_starts_with($g, 'slot:') && $this->hookFn(Type::obj($k), $p, 'set') === '') {
            $nt = $this->nullableScalarSlot($k, $p, $n->value);
            // (a reference stored into a bindable slot binds it, {@see storeProperty}: nothing to coerce)
            $ref = $n->value instanceof \Compile\Mir\RefCell_ && $this->isBindable($k, $p);
            if (!$ref && ($nt !== null || $this->needsCoerce($this->plainType($k, $p), $n->value))) {
                // php refuses a readonly write before it looks at the value's type
                $this->readonlyGuard($k, $p, $this->expr($recv));
                if ($nt !== null) {
                    $this->nullableScalarStore($k, $recv, $n, $nt);
                } else {
                    $this->coercedStore($k, $recv, $n);
                }
                return $this->cellZero($rk);
            }
        }
        $sp = new StoreProperty($recv, $p, $n->value, $n->type, $n->bypassHook);
        $sp->line = $n->line;
        if (\str_starts_with($g, 'magic:')) {
            // a declared property this scope may not see: `__set` (the typed store would write the slot)
            $this->magicSet($sp, \substr($g, 6));
            return $this->cellZero($rk);
        }
        $r = $this->storeProperty($sp);
        if ($rk === 'c' && !isset($this->f->cellVregs[$r])) {
            // the typed slot's value of a cell-typed write: boxed (borrowed, as the slot holds it)
            $bx = $this->boxTyped($r, $this->plainType($k, $p));
            if ($bx !== null && isset($this->f->cellVregs[$bx[0]])) {
                return $bx[0];
            }
            // ponytail: a store that yields no word of the slot's class (a cell slot's hooked / magic store answers 0) reads
            // as null in the cell join; the expression value of `$c->$k = v` would need the stored word per arm
            return $this->cellZero($rk);
        }
        return \str_starts_with($g, 'magic:') || ($rk === 'f') !== $this->isFloatVreg($r) ? $this->cellZero($rk) : $r;
    }

    /**
     * The root property of an element chain over an erased receiver (`$r->multi->h[$id][]`, `multi` untyped): the
     * chain's levels outermost last, else null.
     * @return array{0: PropertyAccess_, 1: ArrayAccess_[]}|null
     */
    private function erasedChainRoot(Node $base): ?array
    {
        $levels = [];
        $root = $base;
        while ($root instanceof ArrayAccess_) {
            \array_unshift($levels, $root);
            $root = $root->array;
        }
        if ($levels === [] || !($root instanceof PropertyAccess_) || (self::kind($root->object->type) !== 'c' && !$this->ifaceRecv($root->object)) || $this->ct->classes === []) {
            return null;
        }
        return [$root, $levels];
    }

    /**
     * `$r->multi->h[..]… = v` / `unset(…)` over an erased receiver: one arm per group of classes with the property,
     * each `$lower` of the chain re-rooted on the receiver narrowed to that class (its slot's own type), as
     * {@see cellRecvStoreElement}. A class with no array slot raises.
     * @param array{0: PropertyAccess_, 1: ArrayAccess_[]} $ch
     * @param callable(Node): int $lower
     */
    private function erasedChainFork(array $ch, string $rk, callable $lower): int
    {
        [$root, $levels] = $ch;
        $p = $root->property;
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($root->object);
        $key = fn(string $k): string => $this->propKeyOf($k, $p, '__get');
        $arm = function (string $k, Node $recv, int $cid) use ($p, $key, $rk, $levels, $lower): int {
            if (!\str_starts_with($key($k), 'slot:')) {
                $this->raiseClassMsg($cid, 'Indirect modification of property ', '::$' . $p . ' is not supported here');
                return $this->cellZero($rk);
            }
            if (!\in_array(self::kind($this->plainType($k, $p)), ['a', 'c'], true)) {
                $this->raiseClassMsg($cid, 'Cannot use a scalar value as an array in ', '::$' . $p);
                return $this->cellZero($rk);
            }
            $cur = new PropertyAccess_($recv, $p, $this->plainType($k, $p));
            foreach ($levels as $l) {
                $cl = clone $l;
                $cl->array = $cur;
                if ($cur->type->kind === Type::KIND_ARRAY && $cur->type->element !== null) {
                    // the level answers what the class's own slot type holds, not what the erased receiver let the front end say
                    $cl->type = $cur->type->element;
                }
                $cur = $cl;
            }
            $r = $lower($cur);
            if ($rk === 'c' && !isset($this->f->cellVregs[$r])) {
                // the typed slot's value of a cell-typed write: boxed
                $et = $cur->type->element;
                if ($et === null || !\in_array(self::kind($et), ['i', 'f'], true)) {
                    return $this->cellZero($rk);
                }
                return $et->kind === Type::KIND_BOOL ? $this->boxPayload($r, MemoryAbi::CELL_TAG_BOOL) : (self::kind($et) === 'f' ? $this->boxFloat($r) : $this->boxInt($r));
            }
            return $rk === '' ? 0 : (($rk === 'f') !== $this->isFloatVreg($r) ? $this->cellZero($rk) : $r);
        };
        $d = $this->cellObjSwitch($c, $rk, $key, $arm, null, 'Attempt to modify property "' . $p . '" on ');
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * `$c->p[$k] = v` with `$c` a cell (an object from an erased `T|null` list): one arm per group of classes with
     * the property, each the typed element write through the payload narrowed to that class ({@see storeElement}).
     */
    private function cellRecvStoreElement(StoreElement $n): int
    {
        $base = $n->array;
        if (!($base instanceof PropertyAccess_)) {
            throw new \LogicException('native: cell receiver element write without a property base');
        }
        $p = $base->property;
        $rk = self::kind($n->type);
        if ($rk === '') {
            $rk = 'i';
        }
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($base->object);
        $key = fn(string $k): string => $this->propKeyOf($k, $p, '__get');
        $arm = function (string $k, Node $recv, int $cid) use ($n, $p, $key, $rk): int {
            $g = $key($k);
            if (!\str_starts_with($g, 'slot:')) {
                $this->raiseClassMsg($cid, 'Indirect modification of property ', '::$' . $p . ' is not supported here');
                return $this->cellZero($rk);
            }
            if (!\in_array(self::kind($this->plainType($k, $p)), ['a', 'c'], true)) {
                // the arm's class keeps a scalar / object / string under this name: no array to write an element into
                $this->raiseClassMsg($cid, 'Cannot use a scalar value as an array in ', '::$' . $p);
                return $this->cellZero($rk);
            }
            $se = clone $n;
            $se->array = new PropertyAccess_($recv, $p, $this->plainType($k, $p));
            // the front end boxed the value for a cell slot it could not see; the typed write boxes again if it must
            $se->value = self::under($n->value);
            $r = $this->storeElement($se);
            $et = $se->array->type->element;
            if ($rk === 'c' && !isset($this->f->cellVregs[$r]) && $et !== null && \in_array(self::kind($et), ['i', 'f'], true)) {
                // a scalar written into a typed slot (converted there), the value of a cell-typed write: boxed
                return $et->kind === Type::KIND_BOOL ? $this->boxPayload($r, MemoryAbi::CELL_TAG_BOOL) : (self::kind($et) === 'f' ? $this->boxFloat($r) : $this->boxInt($r));
            }
            return ($rk === 'f') !== $this->isFloatVreg($r) ? $this->cellZero($rk) : $r;
        };
        $d = $this->cellObjSwitch($c, $rk, $key, $arm, null, 'Attempt to modify property "' . $p . '" on ');
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * Does a store of `$v` into a slot of type `$pt` need php's typed-property coercion (the front end typed the
     * value against no slot: the receiver was a cell)?
     */
    private function needsCoerce(Type $pt, Node $v): bool
    {
        $sk = $pt->kind;
        $vk = $v->type->kind;
        if ($sk === Type::KIND_ARRAY && $vk === Type::KIND_ARRAY && self::typedElems($pt) && self::cellsBelow($v->type, $pt)
            && !(self::under($v) instanceof \Compile\Mir\ArrayLit && self::under($v)->elements === [])) {
            // a cell-element array into a typed-element slot (`$f->blocks[0]->ops = $ops` over an erased `$f`): converted
            return true;
        }
        if (self::kind($pt) === 'c' || $sk === $vk || ($sk === Type::KIND_FLOAT && $vk === Type::KIND_INT)) {
            return false;
        }
        return !(self::kind($pt) === 'o' && $v->kind === Node::KIND_NULL_CONST);
    }

    /**
     * The scalar of a `?int` / `?float` / `?bool` / `?string` slot (a cell natively) when `$v` may not be one: the store
     * needs php's check, which the cell slot alone does not make.
     */
    private function nullableScalarSlot(string $k, string $p, Node $v): ?Type
    {
        $meta = $this->ct->classes[$k]->propertyMeta[$p] ?? null;
        if ($meta === null || $v instanceof \Compile\Mir\RefCell_ || self::kind($this->plainType($k, $p)) !== 'c') {
            return null;
        }
        $t = match (\str_replace(['?', '|null', 'null|'], '', \strtolower($meta->typeHint))) {
            'int' => Type::int_(),
            'float' => Type::float_(),
            'bool' => Type::bool_(),
            'string' => Type::string_(),
            default => null,
        };
        $vk = $v->type->kind;
        if ($t === null || !$meta->allowsNull() || $vk === $t->kind || $vk === Type::KIND_NULL
            || ($t->kind === Type::KIND_FLOAT && $vk === Type::KIND_INT)) {
            return null;
        }
        return $t;
    }

    /** `$recv->p = v` into a {@see nullableScalarSlot}: null as it is, else `$v` coerced to `$t` or php's TypeError. */
    private function nullableScalarStore(string $k, Node $recv, StoreProperty $n, Type $t): void
    {
        $p = $n->property;
        $meta = $this->ct->classes[$k]->propertyMeta[$p];
        $decl = $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $this->ct->classes[$k]->display();
        $mark = \count($this->tmpV);
        [$cv, $raw] = $this->boxNode($n->value);
        $rel = self::kind($n->value->type) === 'c' || $n->value->type->kind === Type::KIND_INT ? ($this->cellOwned($n->value) ? 'c' : '') : $this->rawRel($n->value);
        $relV = $rel === 'c' ? $cv : $raw;
        if ($rel !== '') {
            $this->pushTmp($relV, $rel);
        }
        $isNull = $this->f->newBlock();
        $notNull = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$cv, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $notNull->id));
        $store = function (Node $v) use ($recv, $p, $t, $n): void {
            $sp = new StoreProperty($recv, $p, $v, $t, $n->bypassHook);
            $sp->line = $n->line;
            $this->storeProperty($sp);
        };
        $this->start($isNull);
        $store(new \Compile\Mir\NullConst(Type::null_()));
        $this->br($join);
        $this->start($notNull);
        $v = $this->unboxTo($t, $cv, 'Cannot assign ', ' to property ' . \ltrim($decl, '\\') . '::$' . $p . ' of type ' . $meta->typeHint);
        $this->checkExc($this->stmtLive);
        $tmp = "\0cval" . (string)$this->nCellRecv++;
        $this->localKind[$tmp] = self::kind($t);
        $this->locals[$tmp] = $v;
        $store(new LoadLocal($tmp, $t));
        if ($t->kind === Type::KIND_STRING) {
            // the coerced string is the boundary's +1; the store took its own count
            $this->release($v);
        }
        $this->br($join);
        $this->start($join);
        $this->truncTmp($mark);
        if ($rel !== '') {
            $this->releaseKind($rel, $relV);
        }
    }

    /**
     * `$recv->p = v` into `$k`'s typed slot of another type: the value as a cell through php's coercion
     * ({@see LowerCells::unboxTo}: "Cannot assign string to property C::$p of type int"), an array slot takes only an
     * array; then the typed store of the converted value.
     */
    private function coercedStore(string $k, Node $recv, StoreProperty $n): void
    {
        $p = $n->property;
        $pt = $this->plainType($k, $p);
        $pk = self::kind($pt);
        $cd = $this->ct->classes[$k];
        $meta = $cd->propertyMeta[$p] ?? null;
        $decl = $meta !== null && $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $cd->display();
        $hint = $meta !== null && $meta->typeHint !== '' ? $meta->typeHint : $pt->toString();
        $suffix = ' to property ' . \ltrim($decl, '\\') . '::$' . $p . ' of type ' . $hint;
        $val = $n->value;
        $typedCopy = false;
        $mark = \count($this->tmpV);
        [$cv, $raw] = $this->boxNode($val);
        $rel = self::kind($val->type) === 'c' || $val->type->kind === Type::KIND_INT ? ($this->cellOwned($val) ? 'c' : '') : $this->rawRel($val);
        $relV = $rel === 'c' ? $cv : $raw;
        if ($rel !== '') {
            $this->pushTmp($relV, $rel);
        }
        if ($pk === 'i' || $pk === 'f' || $pk === 's') {
            $v = $this->unboxTo($pt, $cv, 'Cannot assign ', $suffix, $meta !== null && $meta->allowsNull());
        } elseif ($pk === 'a') {
            $t = $this->aluK('asri', $cv, MemoryAbi::CELL_TAG_SHIFT);
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->raiseVal('TypeError', 'Cannot assign ', $cv, $suffix);
            $this->cur = $saved;
            $this->start($ok);
            $v = $this->aluK('andi', $cv, MemoryAbi::CELL_PAYLOAD_MASK);
            if (self::typedElems($pt)) {
                // a slot the front end typed `T[]` (from its stores): the elements converted to T, a +1 copy given back below
                $this->raiseUsed['TypeError'] = true;
                $v = $this->typedConv($v, $pt, $this->lit('Cannot assign '), $this->lit($suffix));
                $this->checkExc($this->stmtLive);
                $typedCopy = true;
            } elseif (self::enumArrayParam($pt) !== null) {
                // an enum-array slot (ordinals): the cases converted, a +1 copy given back below
                $en = self::enumArrayParam($pt);
                $this->raiseUsed['TypeError'] = true;
                $cid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
                $v = $this->call(ArrayRuntime::ENUM_ORDS, [$v, $this->kInt($cid), $this->lit('Cannot assign '), $this->lit($suffix)], 'i');
                $this->checkExc($this->stmtLive);
                $typedCopy = true;
            }
        } elseif ($pk === 'o' && self::kind($val->type) === 'c' && self::enumOf($pt) === null && ($pt->class ?? '') !== '') {
            // a cell into an object slot: an instance of the declared class (null when nullable), else php's TypeError
            $isNull = $this->f->newVreg();
            $this->emit(new LirOp('cset', $isNull, [$cv, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq'));
            $ok = $this->instanceOfCell(new \Compile\Mir\Instanceof_(new LoadLocal($this->bindCellRecv($cv), Type::cell()), \ltrim((string)$pt->class, '\\')));
            if ($meta !== null && $meta->allowsNull()) {
                $ok = $this->alu('orr', $ok, $isNull);
            }
            $bad = $this->f->newBlock();
            $good = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ok], 0, true, '', 'eq', $bad->id, $good->id));
            $saved = $this->enterCold($bad);
            $this->raiseVal('TypeError', 'Cannot assign ', $cv, $suffix);
            $this->cur = $saved;
            $this->start($good);
            $v = $this->f->newVreg();
            $this->emit(new LirOp('const', $v, [], 0));
            $obj = $this->f->newBlock();
            $vj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$isNull], 0, true, '', 'ne', $vj->id, $obj->id));
            $this->start($obj);
            $this->emit(new LirOp('mov', $v, [$this->aluK('andi', $cv, MemoryAbi::CELL_PAYLOAD_MASK)]));
            $this->start($vj);
        } elseif ($pk === 'o' && \in_array(self::kind($val->type), ['i', 'f', 's', 'a'], true) && $val->type->kind !== Type::KIND_NULL) {
            // a scalar or array into an object slot (a dynamic name picked it): php's TypeError
            $this->raiseVal('TypeError', 'Cannot assign ', $cv, $suffix);
            $this->start($this->f->newBlock());
            $this->truncTmp($mark);
            return;
        } else {
            // ponytail: an object slot from a value of another static type (class checks of a cell value)
            $this->reject('store of ' . $val->type->toString() . ' into ' . $k . '::$' . $p . ' through a cell receiver', '');
        }
        $tmp = "\0cval" . (string)$this->nCellRecv++;
        $this->localKind[$tmp] = $pk;
        $this->locals[$tmp] = $v;
        $sp = new StoreProperty($recv, $p, new LoadLocal($tmp, $pt), $pt, $n->bypassHook);
        $sp->line = $n->line;
        $this->storeProperty($sp);
        $this->truncTmp($mark);
        if ($pk === 's') {
            // the coerced string is the boundary's +1; the store took its own count
            $this->release($v);
        }
        if ($typedCopy) {
            $this->call(ArrayRuntime::RELEASE, [$v], '');
        }
        if ($rel !== '') {
            $this->releaseKind($rel, $relV);
        }
    }

    private function isFloatVreg(int $v): bool
    {
        return isset($this->f->fpr[$v]);
    }

    /** `isset($c->p)` on a cell: false for a non-object, an undeclared property without `__isset` or an inaccessible one. */
    private function cellPropIsset(PropertyAccess_ $t): int
    {
        $p = $t->property;
        $mark = \count($this->tmpV);
        $no = null;
        if ($t->object instanceof ArrayAccess_) {
            // `isset($a[$k]->p)`: a missing (or null) element is not set, no read of it
            $no = $this->f->newBlock();
            [$c] = $this->probeElem($t->object, $no);
            $owned = false;
        } else {
            // (`isset($o->a->b)`: an undefined or inaccessible `a` reads as not set, php raises nothing)
            $q0 = $this->quietProp;
            $this->quietProp = $q0 || $t->object instanceof PropertyAccess_;
            [$c, $owned] = $this->cellRecv($t->object);
            $this->quietProp = $q0;
        }
        if ($no === null && ($h = $this->cellShareFor('i', $p, false, null)) !== '') {
            $d = $this->cellShareCall($h, $c, $t->line);
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $key = fn(string $k): string => $this->probeSig($k, $p, '__isset', false);
        $arm = function (string $k, Node $recv, int $cid) use ($p): int {
            $g = $this->propKeyOf($k, $p, '__isset');
            if ($g === 'none' || \str_starts_with($g, 'vis:')) {
                return $this->kInt(0);
            }
            if (\str_starts_with($g, 'magic:') && isset($this->callees[\substr($g, 6)])) {
                // an inaccessible declared name asks `__isset`
                return $this->issetAnswer(\substr($g, 6), $this->expr($recv), [new \Compile\Mir\StringConst($p, Type::string_())]);
            }
            return $this->propIsset(new PropertyAccess_($recv, $p, Type::cell()));
        };
        $d = $this->cellObjSwitch($c, 'i', $key, $arm, fn(): int => $this->kInt(0), '');
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
        if ($no !== null) {
            $join = $this->f->newBlock();
            $this->br($join);
            $this->start($no);
            $this->emit(new LirOp('mov', $d, [$this->kInt(0)]));
            $this->start($join);
        }
        return $d;
    }

    /** `unset($c->p)` on a cell: `__unset` for an undeclared property; nothing for a non-object (php). */
    private function cellPropUnset(PropertyAccess_ $t): void
    {
        $p = $t->property;
        $mark = \count($this->tmpV);
        [$c, $owned] = $this->cellRecv($t->object);
        if (($h = $this->cellShareFor('u', $p, false, null)) !== '') {
            $this->cellShareCall($h, $c, $t->line);
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            return;
        }
        $key = fn(string $k): string => $this->probeSig($k, $p, '__unset', true);
        $arm = function (string $k, Node $recv, int $cid) use ($p): int {
            $g = $this->propKeyOf($k, $p, '__unset');
            if ($g === 'none') {
                return 0;
            }
            if (\str_starts_with($g, 'vis:')) {
                $this->visErr($g, $p, $cid);
                return 0;
            }
            if (\str_starts_with($g, 'magic:') && isset($this->callees[\substr($g, 6)])) {
                // an inaccessible declared name asks `__unset`
                $this->callMethod(\substr($g, 6), $this->expr($recv), [new \Compile\Mir\StringConst($p, Type::string_())], $this->stmtLive);
                return 0;
            }
            $this->propUnset(new PropertyAccess_($recv, $p, Type::cell()));
            return 0;
        };
        $this->cellObjSwitch($c, '', $key, $arm, fn(): int => 0, '');
        $this->truncTmp($mark);
        if ($owned) {
            $this->cellDrop($c);
        }
    }

    // ── ArrayAccess and Traversable through a cell ────────────────────

    /** An object type that is `Traversable`, or an interface extending it alone: neither Iterator nor IteratorAggregate statically. */
    private function travOnly(Type $t): bool
    {
        $c = \ltrim($t->class ?? '', '\\');
        return $c === 'Traversable' || ($this->ct->isInterface($c) && $this->ct->ifaceExtends($c, 'Traversable')
            && !$this->ct->ifaceExtends($c, 'Iterator') && !$this->ct->ifaceExtends($c, 'IteratorAggregate'));
    }

    /**
     * A loop over an object whose Iterator / IteratorAggregate is a run-time fact: a subject typed only `Traversable`,
     * or one the static type does not call Traversable (an intersection `Selectable&Collection` the front end keeps as its
     * first member) that a Traversable class can be.
     */
    private function travByCell(Foreach_ $n): bool
    {
        if ($n->iterClass !== '') {
            return $this->travOnly($n->array->type);
        }
        if ($n->array->type->isGenerator() || self::enumOf($n->array->type) !== null) {
            return false;
        }
        if (NativeLib::$building) {
            return true;
        }
        foreach ($this->ct->concreteOf($n->array->type) ?? [] as $c) {
            if ($this->ct->isA($c, 'Traversable')) {
                return true;
            }
        }
        return false;
    }

    /** Does any class of the program implement `$iface`? */
    private function anyClassIs(string $iface): bool
    {
        if (NativeLib::$building) {
            return true;
        }
        foreach ($this->ct->classes as $k => $_) {
            if ($this->cellArmClass((string)$k) && $this->ct->isA((string)$k, $iface)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Evaluate cell base `$base` once and fork: an object goes to `$obj($c)`, anything else to `$other` with the
     * base replaced by a synthetic local holding the same cell. Both yield class `$rk`.
     * A nested level under `$write` (`$m[$k][] = v`, `isset($m[$k][$j])`) is probed, not read: php's FETCH_DIM_W / IS
     * raise nothing for a missing level, so only an object found there takes the protocol call, and a missing / null /
     * array level goes to `$other` with the base itself (its walk vivifies or probes the level). ponytail: for a write,
     * an ArrayAccess object holding the level answers offsetExists before the offsetGet php alone calls.
     * @param callable(int): int $obj
     * @param callable(Node): int $other
     */
    /** Can `$l` be evaluated twice (a probe, then the walk) with no visible effect: every key and the root plain? */
    private static function pureChain(Node $l): bool
    {
        while ($l instanceof ArrayAccess_) {
            $ix = $l->index;
            if (!($ix instanceof LoadLocal || $ix instanceof \Compile\Mir\IntConst || $ix instanceof \Compile\Mir\StringConst)) {
                return false;
            }
            $l = $l->array;
        }
        if ($l instanceof \Compile\Mir\PropertyAccess_) {
            $l = $l->object;
        }
        return $l instanceof LoadLocal || $l instanceof \Compile\Mir\StaticProp_;
    }

    private function cellObjFork(Node $base, string $rk, callable $obj, callable $other, bool $write = false, bool $reread = false): int
    {
        if ($write && $base instanceof ArrayAccess_ && self::pureChain($base)) {
            $d = $this->cellJoinVreg($rk);
            $ob = $this->f->newBlock();
            $nb = $this->f->newBlock();
            $join = $this->f->newBlock();
            [$c] = $this->probeElem($base, $nb);
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
            $this->start($ob);
            $r = $obj($c);
            if ($rk !== '') {
                $this->emit(new LirOp('mov', $d, [$r]));
            }
            $this->br($join);
            $this->start($nb);
            $r = $other($base);
            if ($rk !== '') {
                $this->emit(new LirOp('mov', $d, [$r]));
            }
            $this->start($join);
            return $d;
        }
        if ($this->inCellHelper) {
            // a cell helper's parameter is the object cell the site already tested ({@see LowerCellShare})
            return $obj($this->cellOf($base));
        }
        $c = $this->cellOf($base);
        // a base read that is a +1 (a property some class hooks or keeps as a typed array: Ownership::hookFreshRead)
        $own = $this->cellOwned($base);
        if ($own && !$reread) {
            $this->holdCellResult($c);
        }
        $name = $this->bindCellRecv($c);
        $d = $this->cellJoinVreg($rk);
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $ob = $this->f->newBlock();
        $nb = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
        $this->start($ob);
        if ($own && $reread) {
            $this->holdCellResult($c);
        }
        $r = $obj($c);
        if ($rk !== '') {
            $this->emit(new LirOp('mov', $d, [$r]));
        }
        $this->br($join);
        $this->start($nb);
        if ($own && $reread) {
            // the write goes to the slot itself: this count would make it a copy
            $this->cellDrop($c);
        }
        $r = $other(new LoadLocal($name, $base->type));
        if ($rk !== '') {
            $this->emit(new LirOp('mov', $d, [$r]));
        }
        $this->start($join);
        return $d;
    }

    /**
     * The key of the array arm of a read / probe / unset on a cell base: php's `null` key is the empty string there, while
     * the object arm hands offsetGet the null itself; a boxed null is a cell key, which casts so (CellRuntime::keyOf).
     */
    private static function arrArmKey(Node $ix): Node
    {
        return $ix instanceof \Compile\Mir\NullConst ? new \Compile\Mir\Box_($ix, Type::cell()) : $ix;
    }

    /** `$c[$k]` on a cell holding an object: offsetGet (a borrowed cell), else "Cannot use object of type C as array". */
    private function cellOffsetGet(ArrayAccess_ $n): int
    {
        $n = $this->heldBase($n);
        return $this->cellObjFork($n->array, 'c', function (int $c) use ($n): int {
            return $this->cellOffsetCall($c, 'offsetGet', $n, 'c');
        }, function (Node $base) use ($n): int {
            $a = new ArrayAccess_($base, self::arrArmKey($n->index), $n->type);
            $a->line = $n->line;
            $a->missThrows = $n->missThrows;
            $a->probe = $n->probe;
            $a->destructure = $n->destructure;
            return $this->cellBaseGet($a);
        });
    }

    /** One ArrayAccess protocol call `$m` on the object cell `$c` (an object of another class: php's Error). */
    private function cellOffsetCall(int $c, string $m, ArrayAccess_ $n, string $rk): int
    {
        $h = $this->cellShareAa($m, $n->index);
        if ($h !== '') {
            $r = $this->cellShareCall($h, $c, $n->line, [IntConst::asWritten($n->index)]);
            return $m === 'offsetGet' ? $this->holdCellResult($r) : $r;
        }
        if (NativeLib::$building) {
            return $this->importOffset(new LoadLocal($this->bindCellRecv($c), Type::cell()), $m, $n->index, null, Type::cell());
        }
        return $this->cellObjSwitch($c, $rk, fn(string $k): string => $this->aaKey($k, $m),
            function (string $k, Node $recv, int $cid) use ($n, $m, $rk): int {
                if (!$this->ct->isA($k, 'ArrayAccess')) {
                    $this->raiseClassMsg($cid, 'Cannot use object of type ', ' as array');
                    return $this->cellZero($rk);
                }
                return $this->offsetCall($recv, $m, $n->index, null, $rk === 'c' ? Type::cell() : Type::bool_());
            }, null, '');
    }

    /** `isset($c[$k])` on a cell: offsetExists for an ArrayAccess object, else the element probe. */
    private function cellOffsetExists(ArrayAccess_ $t): int
    {
        if ($this->cellOwned($t->array)) {
            // a fresh base (`isset($ctx?->aliases[$k])`): the site holds it, the probe reads a borrow of it
            $name = $this->bindCellRecv($this->holdCellResult($this->cellOf($t->array)));
            $line = $t->line;
            $t = new ArrayAccess_(new LoadLocal($name, $t->array->type), $t->index, $t->type);
            $t->line = $line;
        }
        // the levels above the probed one are no reads: a missing key there answers null, not php's warning-as-throw
        for ($b = $t->array; $b instanceof ArrayAccess_; $b = $b->array) {
            $b->missThrows = false;
        }
        if ($t->array instanceof ArrayAccess_ && !self::pureChain($t->array)) {
            // a level whose key is no pure read (`isset($h['a'][$h['k']]['z'])`): the levels are probed once, in order, an
            // absent one answering false; a plain read of the level above would raise on a missing outer key
            $d = $this->cellJoinVreg('i');
            $miss = $this->f->newBlock();
            $ob = $this->f->newBlock();
            $nb = $this->f->newBlock();
            $join = $this->f->newBlock();
            [$c] = $this->probeElem($t->array, $miss);
            $name = $this->bindCellRecv($c);
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
            $this->start($ob);
            $this->emit(new LirOp('mov', $d, [$this->cellOffsetCall($c, 'offsetExists', $t, 'i')]));
            $this->br($join);
            $this->start($nb);
            $a = new ArrayAccess_(new LoadLocal($name, $t->array->type), self::arrArmKey($t->index), $t->type);
            $a->line = $t->line;
            $this->emit(new LirOp('mov', $d, [$this->cellElemSet($a)]));
            $this->br($join);
            $this->start($miss);
            $this->emit(new LirOp('const', $d, [], 0));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        return $this->cellObjFork($t->array, 'i', fn(int $c): int => $this->cellOffsetCall($c, 'offsetExists', $t, 'i'),
            function (Node $base) use ($t): int {
                $a = new ArrayAccess_($base, self::arrArmKey($t->index), $t->type);
                $a->line = $t->line;
                return $this->cellElemSet($a);
            }, true);
    }

    /**
     * `$c[$k]` as a probe (`??`) on a cell holding an ArrayAccess: offsetExists, then offsetGet (php's order); control
     * goes to `$no` when it does not exist or reads null. [borrowed element cell, -1] as {@see LowerCells::probeElem}.
     * @return int[]
     */
    private function cellOffsetProbe(ArrayAccess_ $l, LirBlock $no): array
    {
        $nested = $l->array instanceof ArrayAccess_;
        if ($nested) {
            // a nested probe (`isset($c['a']['b'])`, `$c['a']['b'] ?? d`): an absent / null outer level answers `$no`
            [$c] = $this->probeElem($l->array, $no);
        } else {
            $c = $this->cellOf($l->array);
        }
        if (!$nested && $this->cellOwned($l->array)) {
            // a fresh base (`($m[$k] ?? null)?->p[$i] ?? d`): the site holds it, so the element it answers stays a borrow
            $this->holdCellResult($c);
        }
        $name = $this->bindCellRecv($c);
        $d = $this->cellMark($this->f->newVreg());
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $ob = $this->f->newBlock();
        $nb = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
        $this->start($ob);
        $lc = \ltrim((string)($l->array->type->class ?? ''), '\\');
        // ArrayObject / ArrayIterator fetch a missing level of a nested unset quietly (php's handler, #718)
        $quiet = $this->unsetViaObj >= 0 && $l->array->type->kind === Type::KIND_OBJ && $this->ct->has($lc)
            && ($this->ct->isA($lc, 'ArrayObject') || $this->ct->isA($lc, 'ArrayIterator'));
        if ($this->unsetViaObj < 0 || $quiet) {
            $ex = $this->cellOffsetCall($c, 'offsetExists', $l, 'i');
            $get = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$ex], 0, true, '', 'eq', $no->id, $get->id));
            $this->start($get);
        }
        if ($this->unsetViaObj >= 0) {
            // a level of a nested unset (php's FETCH_DIM_UNSET: offsetGet alone); what it answers is a temporary
            $this->emit(new LirOp('const', $this->unsetViaObj, [], 1));
        }
        $g = $this->cellOffsetCall($c, 'offsetGet', $l, 'c');
        if ($this->unsetViaObj >= 0) {
            // php notices "Indirect modification of overloaded element" for anything but an object (our rule: it throws)
            $objR = $this->f->newBlock();
            $notObj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $g, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $objR->id, $notObj->id));
            $saved = $this->enterCold($notObj);
            $desc = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $desc, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
            $cid = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
            $this->raiseClassMsg($cid, 'Indirect modification of overloaded element of ', ' has no effect');
            $this->cur = $saved;
            $this->start($objR);
        }
        $hit = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$g, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $hit->id));
        $this->start($hit);
        $this->emit(new LirOp('mov', $d, [$g]));
        $this->br($join);
        $this->start($nb);
        $a = new ArrayAccess_(new LoadLocal($name, self::kind($l->array->type) === 'o' ? Type::cell() : $l->array->type), $l->index, $l->type);
        $a->line = $l->line;
        [$r] = $this->probeElem($a, $no);
        $this->emit(new LirOp('mov', $d, [$r]));
        $this->start($join);
        return [$d, -1];
    }

    /** `$c[$k] = v` / `$c[] = v` on a cell local holding an object: offsetSet, else "Cannot use object of type C as array". */
    private function cellOffsetSet(StoreElement $n): int
    {
        $base = $n->array;
        $value = self::under($n->value);
        $vk = self::kind($value->type);
        // the assignment's value in its own class ({@see assignResult}): what the array arm yields, and the object arm too
        $rk = self::kind($n->type) === 'c' ? 'c' : (\in_array($vk, ['s', 'i', 'f', 'a', 'o'], true) && $vk === self::kind($n->type)
            && $value->kind !== Node::KIND_NULL_CONST && self::enumOf($value->type) === null ? $vk : '');
        return $this->cellObjFork($base, $rk, function (int $c) use ($n, $rk): int {
            $ix = $n->index;
            if ($rk !== '' && ($ix instanceof LoadLocal || $ix instanceof \Compile\Mir\IntConst || $ix instanceof \Compile\Mir\StringConst || $ix->kind === Node::KIND_NULL_CONST)) {
                // the value (after a side-effect-free key, as php evaluates them) goes to offsetSet as a synthetic cell
                // local, held to the statement's end, and is the expression's result
                $w = $this->cellElemWord($n->value);
                $this->holdCellResult($w);
                $name = $this->bindCellRecv($w);
                $this->cellOffsetSetCall($c, $n, new LoadLocal($name, Type::cell()));
                return $this->assignResult($n->value, $w);
            }
            $this->cellOffsetSetCall($c, $n, $n->value);
            // ponytail: the assignment's value after an offsetSet reads as null
            return $rk === '' ? 0 : $this->cellZero('c');
        }, function (Node $_) use ($n): int {
            return $this->cellStoreElement($n);
        }, true, true);
    }

    /** The object arm of `$c[$k] = $value` on object cell `$c`: offsetSet through the shared helper, else the inline class switch. */
    private function cellOffsetSetCall(int $c, StoreElement $n, Node $value): void
    {
        $ix = $n->index->kind === Node::KIND_NULL_CONST ? null : $n->index;
        $h = $this->cellShareSet($ix, $value->type);
        if ($h !== '') {
            $this->cellShareCall($h, $c, $n->line, $ix === null ? [$value] : [IntConst::asWritten($ix), $value]);
            return;
        }
        if (NativeLib::$building) {
            $this->importOffset(new LoadLocal($this->bindCellRecv($c), Type::cell()), 'offsetSet', $ix, $value, Type::void());
            return;
        }
        $this->cellObjSwitch($c, '', fn(string $k): string => $this->aaKey($k, 'offsetSet'),
            function (string $k, Node $recv, int $cid) use ($ix, $value): int {
                if (!$this->ct->isA($k, 'ArrayAccess')) {
                    $this->raiseClassMsg($cid, 'Cannot use object of type ', ' as array');
                    return 0;
                }
                $this->offsetCall($recv, 'offsetSet', $ix, $value, Type::void());
                return 0;
            }, null, '');
    }

    /** `unset($c[$k])` on a cell: offsetUnset of an ArrayAccess object (php's Error for another), else the array's. */
    private function cellOffsetUnset(ArrayAccess_ $t): void
    {
        $this->cellObjFork($t->array, '', function (int $c) use ($t): int {
            $this->cellOffsetCall($c, 'offsetUnset', $t, '');
            return 0;
        }, function (Node $_) use ($t): int {
            if ($t->index instanceof \Compile\Mir\NullConst) {
                $t = clone $t;
                $t->index = self::arrArmKey($t->index);
            }
            $this->cellUnsetElement($t);
            return 0;
        }, false, true);
    }

    /**
     * `foreach ($c as …)` over a cell holding an object: an Iterator walked by its protocol, an IteratorAggregate
     * through the iterator `getIterator()` hands back (owned by the loop), else an Error (property iteration is
     * not built). The body is lowered once per arm.
     */
    private function cellForeachObj(Foreach_ $fe, int $c, ?LirBlock $plain = null): void
    {
        if (NativeLib::$building || isset($this->callees[Routes::TRAV_ITER])) {
            // one run-time unwrap (an Iterator is its own; an IteratorAggregate's getIterator() until an Iterator; null: not
            // Traversable) and ONE loop body over the Iterator protocol, where the arms of a class switch lowered it per
            // kind (iterator, aggregate, unwrapping aggregate): the body no longer depends on the program's classes
            if (NativeLib::$building) {
                $iter = $this->importIter($fe, $c);
            } else {
                $iter = $this->call(self::symbol(Routes::TRAV_ITER), [$c], 'o');
                $this->checkExc($fe->ownLive);
            }
            $go = $this->f->newBlock();
            $no = $plain ?? $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$iter], 0, true, '', 'eq', $no->id, $go->id));
            if ($plain === null) {
                $saved = $this->enterCold($no);
                $this->cellArrayOr($c, 'foreach() argument must be of type array|object');
                $this->emit(new LirOp('trap'));
                $this->cur = $saved;
            }
            $this->start($go);
            $sub = clone $fe;
            $sub->array = new LoadLocal($this->bindCellRecv($c), Type::obj('Iterator'));
            $sub->iterClass = 'Iterator';
            $sub->iterAggregate = true;
            $this->foreachIter($sub, $iter);
            return;
        }
        $key = function (string $k): string {
            if ($this->ct->isA($k, 'Iterator')) {
                return 'it';
            }
            if (!$this->ct->isA($k, 'IteratorAggregate')) {
                return 'plain';
            }
            // an aggregate whose getIterator() is not typed an Iterator (`: \Traversable`) is unwrapped at run time
            $gi = $this->callees[$this->ct->methodFn($k, 'getIterator')] ?? null;
            return $gi === null || ($gi->returnType->kind === Type::KIND_OBJ && self::iteratorClass((string)$gi->returnType->class, $this->ct)) ? 'agg' : 'aggx';
        };
        $arm = function (string $k, Node $recv, int $cid) use ($fe, $key): int {
            $g = $key($k);
            if ($g === 'plain') {
                // a plain object walks its properties: the `(array)` view (ponytail: non-public keys come mangled,
                // php's walk is scope-filtered; {@see LowerBags::objPropsView} refuses that statically)
                $sub = clone $fe;
                $sub->array = new \Compile\Mir\Cast('array', $recv, Type::assoc(Type::string_(), Type::cell()));
                $this->propWalkView = $sub->array;
                $this->foreachCell($sub);
                $this->propWalkView = null;
                return 0;
            }
            $sub = clone $fe;
            $sub->array = new LoadLocal($recv instanceof LoadLocal ? $recv->name : '', Type::obj($g === 'it' ? 'Iterator' : 'IteratorAggregate'));
            // an `aggx` aggregate's getIterator() may answer another aggregate ({@see foreachIter})
            $sub->iterClass = $g === 'aggx' ? 'Traversable' : 'Iterator';
            $sub->iterAggregate = $g !== 'it';
            $this->foreachIter($sub);
            return 0;
        };
        // a null subject (a `?IteratorAggregate` parameter): php's warning text as the TypeError
        $this->cellObjSwitch($c, '', $key, $arm, fn(): int => $this->cellArrayOr($c, 'foreach() argument must be of type array|object'), '');
    }
}
