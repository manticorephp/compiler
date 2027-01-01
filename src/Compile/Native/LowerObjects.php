<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\FunctionDef;
use Compile\Mir\Instanceof_;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreProperty;
use Compile\Mir\Type;

/**
 * Objects for {@see Lower} (docs/design/native/objects.md): `new`, typed property
 * read / write at `ClassDef::propertyOffset`, method calls (direct when class-hierarchy
 * analysis finds one target, else a class-id compare chain or a sorted `{cid, fn}` table),
 * static calls, `instanceof`. Ownership is the plan's: the store retain
 * ({@see \Compile\Mir\Ownership::storeRetainFlavor}), the overwritten slot's drop
 * ({@see \Compile\Mir\Ownership::propSlotDropFlavor}), the temp rule
 * ({@see \Compile\Mir\Ownership::tempArgFlavor}); an object value is an X vreg holding
 * the object pointer (NULL = null).
 */
trait LowerObjects
{
    private ClassTable $ct;
    /** @var array<string, bool> classes a `new` instantiates: they get a descriptor */
    private array $usedClasses = [];
    /** @var array<string, string> pointer-bearing read-only data (descriptors, tables) → __DATA,__const */
    public array $ptrData = [];
    /** @var array<string, array<int, string>> data symbol → byte offset → symbol whose address goes there */
    public array $relocs = [];
    /** @var array<string, string> initialised writable data (static properties) → __DATA,__data */
    public array $rwData = [];
    /** @var array<string, Node> module global cell → its constant default */
    private array $globalDefault = [];
    /** @var array<string, bool> */
    private array $globalExtern = [];

    private bool $hasDtors = false;
    /** @var array<string, string> cell static slot → the literal whose tagged pointer `__main` stores into it first */
    private array $cellStrInits = [];

    /** Prepend to `__main` the stores of the tagged string pointers of cell static properties ({@see cellDefault}). */
    /** @param LirFunc[] $lirs */
    public function staticInits(array $lirs): void
    {
        if ($this->cellStrInits === []) {
            return;
        }
        foreach ($lirs as $f) {
            if ($f->name !== '__main') {
                continue;
            }
            $ops = [];
            foreach ($this->cellStrInits as $slot => $lit) {
                $p = $f->newVreg();
                $ops[] = new LirOp('adr', $p, [], MemoryAbi::STRING_HEADER_SIZE, false, $lit);
                $m = $f->newVreg();
                $ops[] = new LirOp('const', $m, [], MemoryAbi::CELL_PAYLOAD_MASK);
                $q = $f->newVreg();
                $ops[] = new LirOp('and', $q, [$p, $m]);
                $h = $f->newVreg();
                $ops[] = new LirOp('const', $h, [], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR));
                $w = $f->newVreg();
                $ops[] = new LirOp('orr', $w, [$q, $h]);
                $a = $f->newVreg();
                $ops[] = new LirOp('adr', $a, [], -MemoryAbi::REF_MAGIC_OFFSET, false, $slot);
                $ops[] = new LirOp('st', -1, [$w, $a], 0);
            }
            foreach ($f->blocks[0]->ops as $op) {
                $ops[] = $op;
            }
            $f->blocks[0]->ops = $ops;
            return;
        }
    }

    private function initObjects(\Compile\Mir\Module $m): void
    {
        $this->ct = new ClassTable($m);
        $this->enumHandles = isset($this->callees['__mir_dump_object']) && $m->enums !== [];
        foreach ($this->ct->classes as $cd) {
            if (!$cd->isPreludeClass && $this->ct->resolve($cd->name, '__destruct') !== '') {
                $this->hasDtors = true;
            }
        }
        foreach ($m->globalNames as $i => $g) {
            $this->globalDefault[$g] = $m->globalDefaults[$i];
            if ($m->globalIsExtern[$i] ?? false) {
                $this->globalExtern[$g] = true;
            }
        }
    }

    /**
     * The static box of a static property, emitted on first use in __DATA,__data: `[header, default,
     * REF_RC_STATIC]` (the {@see cellSym} layout, a value of kind `$kind`), so `&C::$p` and a by-ref return of it
     * hand out a box. The default is its constant (int / bool / float bits / a literal's data pointer, else 0 — `globalInit`); the
     * value word is at symbol − {@see MemoryAbi::REF_MAGIC_OFFSET}.
     */
    private function globalSym(string $g, string $kind): string
    {
        $cell = $kind === 'c';
        if (!isset($this->globalDefault[$g]) || isset($this->globalExtern[$g])) {
            $this->reject('static property cell ' . $g, '');
        }
        $sym = 'nrt_g_' . \substr(self::symbol(\ltrim($g, '@')), 4);
        if (isset($this->rwData[$sym])) {
            return $sym;
        }
        if (NativeLib::$building && \str_contains($g, '__sp_')) {
            // (one cell in the whole program, beside the class: the program linking the library has both)
            NativeLib::$uses["static\t" . $g . "\t" . $this->staticKind($this->globalUsed[$g] ?? Type::unknown(), $g)] = true;
            return $sym;
        }
        $def = $this->globalDefault[$g];
        $w = 0;
        if (!self::constDefault($def)) {
            // stored by `__main` first ({@see globalRuntimeInits})
            $w = $cell ? MemoryAbi::CELL_NULL : 0;
        } elseif ($cell) {
            $w = $this->cellDefault($def, $sym, $g);
        } elseif ($def instanceof \Compile\Mir\IntConst) {
            $w = $def->value;
        } elseif ($def instanceof \Compile\Mir\BoolConst) {
            $w = $def->value ? 1 : 0;
        } elseif ($def instanceof \Compile\Mir\FloatConst) {
            $w = \__float_bits($def->value);
        } elseif ($def instanceof \Compile\Mir\StringConst) {
            // (the literal's data only: an `adr` here would land, dead, in whichever body first named the slot)
            $this->relocs[$sym] = [-MemoryAbi::REF_MAGIC_OFFSET => $this->litSym($def->value)];
            $w = MemoryAbi::STRING_HEADER_SIZE;
        }
        $this->rwData[$sym] = \pack('P', RefRuntime::header($kind)) . \pack('P', $w) . \pack('P', MemoryAbi::REF_RC_STATIC)
            . (Program::typedBoxes() ? \pack('P', 0) : '');
        return $sym;
    }

    /**
     * The cell word of a cell static property's constant default (null, bool, int, float, string, empty
     * array); a string's tagged pointer is stored by {@see staticInits} when `__main` starts.
     */
    private function cellDefault(Node $def, string $sym, string $g): int
    {
        if ($def instanceof \Compile\Mir\Call && $def->function === '__mir_to_cell' && \count($def->args) === 1) {
            // the front end boxes a typed constant default through this call; the slot starts as the cell
            $def = $def->args[0];
        }
        if ($def instanceof \Compile\Mir\NullConst) {
            return MemoryAbi::CELL_NULL;
        }
        if ($def instanceof \Compile\Mir\BoolConst) {
            return MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL) | ($def->value ? 1 : 0);
        }
        if ($def instanceof \Compile\Mir\IntConst && $def->value >= -(1 << 52) && $def->value < -(1 << 47)) {
            // the front end already spelled the slot's start as a cell word (a boxed null)
            return $def->value;
        }
        if ($def instanceof \Compile\Mir\IntConst && self::fits48($def->value)) {
            return MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) | ($def->value & MemoryAbi::CELL_PAYLOAD_MASK);
        }
        if ($def instanceof \Compile\Mir\FloatConst) {
            return CellRuntime::floatWord($def->value);
        }
        if ($def instanceof \Compile\Mir\StringConst) {
            // a data reloc cannot carry the tag bits (chained fixups keep 8 high bits): `staticInits` stores the word at start
            $this->cellStrInits[$sym] = $this->litSym($def->value);
            return MemoryAbi::CELL_NULL;
        }
        if ($def instanceof \Compile\Mir\ArrayLit && \count($def->elements) === 0) {
            return MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY);
        }
        $this->reject('static property cell default of ' . $g, $def->kind);
    }

    /** Declared value class of a static property slot; a cell slot is `c`, a union / unknown one is refused. */
    private function staticKind(Type $t, string $g): string
    {
        $k = self::kind($t);
        if ($t->kind === Type::KIND_CELL) {
            return 'c';
        }
        if ($t->kind === Type::KIND_UNION || !\in_array($k, ['i', 'f', 's', 'a', 'o'], true)) {
            $this->reject('static property ' . $g, $t->toString());
        }
        return $k;
    }

    /** @var array<string, ?Type> module cell (`@g_x`) → the type every `global $x` binds it as (null: they disagree) */
    private array $globalBinding = [];

    private function scanGlobalBindings(Node $n): void
    {
        if ($n instanceof \Compile\Mir\StaticProp_) {
            $this->globalUsed[$n->global] ??= $n->type;
        } elseif ($n instanceof \Compile\Mir\StoreStaticProp_ && $n->declared !== null) {
            $this->globalUsed[$n->global] ??= $n->declared;
        }
        if ($n instanceof \Compile\Mir\StaticLocalDecl_ && \str_starts_with($n->cell, '@g_')) {
            $old = $this->globalBinding[$n->cell] ?? false;
            $this->globalBinding[$n->cell] = $old === false || ($old !== null && self::kind($old) === self::kind($n->type)) ? $n->type : null;
        }
        foreach ($n->children() as $c) {
            $this->scanGlobalBindings($c);
        }
    }

    /** @var array<string, Type> module cells some compiled body reads or writes → the slot type of the first use */
    private array $globalUsed = [];
    /** @var array<string, string> runtime-initialised static slot → its value class */
    private array $globalInitKind = [];

    /** A default {@see globalSym} / {@see cellDefault} renders as a data word. */
    private static function constDefault(Node $def): bool
    {
        if ($def instanceof \Compile\Mir\Call && $def->function === '__mir_to_cell' && \count($def->args) === 1) {
            $def = $def->args[0];
        }
        if ($def instanceof \Compile\Mir\IntConst && !self::fits48($def->value) && !($def->value >= -(1 << 52) && $def->value < -(1 << 47))) {
            // (a PHP_INT_MAX-sized default has no inline cell word: `__main` stores it boxed)
            return false;
        }
        return $def instanceof \Compile\Mir\IntConst || $def instanceof \Compile\Mir\BoolConst || $def instanceof \Compile\Mir\FloatConst
            || $def instanceof \Compile\Mir\StringConst || $def instanceof \Compile\Mir\NullConst
            || ($def instanceof \Compile\Mir\ArrayLit && \count($def->elements) === 0);
    }

    /**
     * `__main` starts by storing every used static property default that is no link-time constant (`emitGlobalRuntimeInits`:
     * a literal array, `X + 1` over folded constants): evaluated, the slot owning the value.
     */
    private function globalRuntimeInits(): void
    {
        foreach ($this->globalDefault as $g => $def) {
            if (!isset($this->globalUsed[$g]) || isset($this->globalExtern[$g]) || self::constDefault($def)) {
                continue;
            }
            $v0 = $def instanceof \Compile\Mir\Call && $def->function === '__mir_to_cell' && \count($def->args) === 1 ? $def->args[0] : $def;
            $k = $this->staticKind($this->globalUsed[$g], $g);
            if ($k === 'c') {
                $v = $this->cellElemWord($v0);
            } elseif ($k === 'o') {
                $this->reject('static property default of ' . $g, $def->type->toString());
            } else {
                $v = $this->argFor($k, $v0);
                $this->retainFlavor($this->own->storeRetainFlavor($v0, null), $v, $v0);
            }
            $this->boxStore($this->staticSlot($g, $k), $v, $k);
        }
    }

    /** `$GLOBALS['x']` read as class `$k` from a module cell the bindings hold as `$bt`. */
    private function globalReadAs(\Compile\Mir\StaticProp_ $n, Type $bt, string $k): int
    {
        $bk = self::kind($bt);
        $a = $this->staticSlot($n->global, $bk);
        if ($k !== 'c') {
            $this->reject('global ' . $n->global . ' read as ' . $n->type->toString() . ', bound as ' . $bt->toString(), '');
        }
        if ($bk === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $d, [$a], 0));
            return $this->call(CellRuntime::BOX_F, [$d], 'c');
        }
        $w = $this->ldw($a, 0);
        if ($bk === 'i') {
            return $bt->kind === Type::KIND_BOOL ? $this->boxPayload($w, MemoryAbi::CELL_TAG_BOOL) : $this->boxInt($w);
        }
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
        if (!isset($tags[$bk])) {
            $this->reject('global ' . $n->global . ' read as a cell', $bt->toString());
        }
        if ($bk === 's' || $bk === 'o') {
            // an unset string / object binding (the null string, address 0) reads as null (`isset($GLOBALS['x'])`)
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            $box = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, $bk === 's' ? [$w, $this->nullStr()] : [$w], 0, $bk === 'o', '', 'eq', $join->id, $box->id));
            $this->start($box);
            $this->emit(new LirOp('mov', $d, [$this->boxPayload($w, $tags[$bk])]));
            $this->br($join);
            $this->start($join);
            return $this->cellMark($d);
        }
        return $this->boxPayload($w, $tags[$bk]);
    }

    /**
     * The address of a static slot's value word. A global variable (`@g_x`, what `$GLOBALS['x']` names) is a
     * module cell, the static box `global $x` binds ({@see cellSym}); a static property its own static box
     * ({@see globalSym}). Either way the value word is at symbol + 8.
     */
    /** Does static property global `$g` (`C__sp_p`) declare a nullable type (`?array`)? */
    private function staticAllowsNull(string $g): bool
    {
        $at = \strrpos($g, '__sp_');
        if ($at === false) {
            return false;
        }
        // the symbol is `'@' . sanitizeSym($class . '__sp_' . $prop)`: `\` became `_` (ponytail: a class name with a byte
        // >= 0x80, escaped there, is not matched)
        $sym = \ltrim(\substr($g, 0, $at), '@');
        foreach ($this->ct->classes as $name => $cd) {
            if (\str_replace('\\', '_', (string)$name) === $sym) {
                $meta = $cd->propertyMeta[\substr($g, $at + 5)] ?? null;
                return $meta !== null && $meta->allowsNull();
            }
        }
        return false;
    }

    /**
     * The kind of the static box of module cell / static property `$g`, accessed as class `$k` (type `$t`): of the type
     * the whole program gives it, whichever body names it first.
     */
    private function staticBoxKind(string $g, string $k, ?Type $t = null): string
    {
        $pt = $this->globalBinding[$g] ?? $this->globalUsed[$g] ?? null;
        $pk = $pt === null ? '' : self::kind($pt);
        return $pk === '' ? RefRuntime::boxKind($k, $t) : RefRuntime::boxKind($pk, $pt);
    }

    private function staticSlot(string $g, string $k): int
    {
        if (\str_starts_with($g, '@g_')) {
            return $this->aluK('addi', $this->adrSym($this->cellSym($g, $this->staticBoxKind($g, $k))), -MemoryAbi::REF_MAGIC_OFFSET);
        }
        if (isset($this->globalDefault[$g]) && !self::constDefault($this->globalDefault[$g])) {
            // one representation for a runtime-initialised slot, whichever of its init and its uses comes first
            if (($this->globalInitKind[$g] ?? $k) !== $k) {
                $this->reject('static property ' . $g . ' as ' . $k . ', initialised as', $this->globalInitKind[$g]);
            }
            $this->globalInitKind[$g] = $k;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], -MemoryAbi::REF_MAGIC_OFFSET, false, $this->globalSym($g, $this->staticBoxKind($g, $k))));
        return $d;
    }

    private function staticProp(\Compile\Mir\StaticProp_ $n): int
    {
        $k = $this->staticKind($n->type, $n->global);
        $bt = $this->globalBinding[$n->global] ?? null;
        if ($bt !== null && self::kind($bt) !== $k) {
            return $this->globalReadAs($n, $bt, $k);
        }
        $a = $this->staticSlot($n->global, $k);
        if ($k === 'c') {
            return $this->cellElemRead($this->boxLoad($a, 'c'));
        }
        if ($k === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $d, [$a], 0));
            return $d;
        }
        return $this->ldw($a, 0);
    }

    /** `C::$p = v` (`emitStoreStaticProp`): retain the value, store, release the old word by the slot's flavor. */
    private function storeStaticProp(\Compile\Mir\StoreStaticProp_ $n): int
    {
        $dt = $n->declared;
        $gb = $this->globalBinding[$n->global] ?? null;
        if ($dt === null && self::isNull($n->value) && $gb !== null && \in_array(self::kind($gb), ['s', 'a', 'o', 'c'], true)) {
            // `unset($GLOBALS['x'])`: the module cell a `global $x` / main-scope `$x` binds takes its null
            $dt = $gb;
        }
        if ($dt === null) {
            $this->rejectNode($n);
        }
        $k = $this->staticKind($dt, $n->global);
        $bt = $this->globalBinding[$n->global] ?? null;
        if ($bt !== null && self::kind($bt) !== $k) {
            // `$GLOBALS['x'] = v` into the module cell `global $x` binds: the binding's representation wins
            // (a cell into a scalar binding converts below, as into a typed static: `$GLOBALS['n'] = $GLOBALS['n'] + 1`)
            $vk = self::kind(self::under($n->value)->type);
            if ($vk !== self::kind($bt) && !($vk === 'c' && \in_array(self::kind($bt), ['i', 'f', 's'], true) && $bt->class !== 'Ffi\\Ptr')) {
                $this->reject('global ' . $n->global . ' stored as ' . $n->value->type->toString() . ', bound as ' . $bt->toString(), '');
            }
            $dt = $bt;
            $k = self::kind($bt);
        }
        if ($k === 'c') {
            $v = $this->cellElemWord($n->value);
        } elseif (($k === 'i' || $k === 'f' || $k === 's') && self::kind(self::under($n->value)->type) === 'c' && $dt->class !== 'Ffi\\Ptr') {
            // a cell into a typed static (a reflection setter): php's coercion, else its TypeError; a string is the
            // boundary's +1, which the slot takes
            $val = self::under($n->value);
            $at = \strpos($n->global, '__sp_');
            $where = $at === false ? $n->global : \str_replace('__', '\\', \ltrim(\substr($n->global, 0, $at), '@')) . '::$' . \substr($n->global, $at + 5);
            $mark = \count($this->tmpV);
            $cv = $this->cellOf($val);
            $own = $this->cellOwned($val);
            if ($own) {
                $this->pushTmp($cv, 'c');
            }
            $v = $this->unboxTo($dt, $cv, 'Cannot assign ', ' to property ' . $where . ' of type ' . $dt->toString(),
                $dt->kind === Type::KIND_STRING && $this->staticAllowsNull($n->global));
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($cv);
            }
        } elseif (($k === 'a' || ($k === 'o' && self::enumOf($dt) === null && $dt->kind === Type::KIND_OBJ)) && self::kind(self::under($n->value)->type) === 'c'
            && ($k === 'o' || self::cellElems($dt) || self::typedElems($dt))) {
            // a cell into an array / object static (a reflection setter): checked against the declared type, the slot's +1
            $val = self::under($n->value);
            $at = \strpos($n->global, '__sp_');
            $where = $at === false ? $n->global : \str_replace('__', '\\', \ltrim(\substr($n->global, 0, $at), '@')) . '::$' . \substr($n->global, $at + 5);
            $mark = \count($this->tmpV);
            $cv = $this->cellOf($val);
            $own = $this->cellOwned($val);
            if ($own) {
                $this->pushTmp($cv, 'c');
            }
            // (php names the declared type: an array static's is `array`, not the element type inference gave it)
            $hint = $k === 'a' ? ($this->staticAllowsNull($n->global) ? '?array' : 'array') : $dt->toString();
            $suffix = ' to property ' . $where . ' of type ' . $hint;
            $nullArr = null;
            if ($k === 'a' && $this->staticAllowsNull($n->global)) {
                // a `?array` static: a null cell is the null buffer (native's empty array, as a `?array` local's null)
                $nullArr = [$this->f->newVreg(), $this->f->newBlock(), $this->f->newBlock()];
                $this->emit(new LirOp('const', $nullArr[0], [], 0));
                $this->emit(new LirOp('cbr', -1, [$cv, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $nullArr[2]->id, $nullArr[1]->id));
                $this->start($nullArr[1]);
            }
            $v = $this->unboxTo($k === 'a' ? Type::vec(Type::cell()) : $dt, $cv, 'Cannot assign ', $suffix, $k === 'o');
            if ($k === 'a' && self::typedElems($dt)) {
                $this->raiseUsed['TypeError'] = true;
                $v = $this->typedConv($v, $dt, $this->lit('Cannot assign '), $this->lit($suffix));
                $this->checkExc($this->stmtLive);
            } elseif ($k === 'a') {
                $this->call(ArrayRuntime::RETAIN, [$v], '');
            } else {
                $this->call(ObjectRuntime::RETAIN, [$v], '');
            }
            if ($nullArr !== null) {
                $this->emit(new LirOp('mov', $nullArr[0], [$v]));
                $this->br($nullArr[2]);
                $this->start($nullArr[2]);
                $v = $nullArr[0];
            }
            $this->truncTmp($mark);
            if ($own) {
                $this->cellDrop($cv);
            }
        } elseif ($k === 'a' && self::typedElems($dt) && self::kind(self::under($n->value)->type) === 'a' && self::cellsBelow(self::under($n->value)->type, $dt)
            && !(self::under($n->value) instanceof \Compile\Mir\ArrayLit && self::under($n->value)->elements === [])) {
            // a cell-element array into a typed-element static (`C::$names = array_keys($m)` into `string[]`): converted into
            // a fresh buffer of the slot's class (the slot's +1), as a typed local is
            $val = self::under($n->value);
            $r = $this->expr($val);
            $v = $this->typedConv($r, $dt, $this->convPre($dt), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            if ($this->freshArr($val)) {
                $this->arrRelease($r);
            }
        } elseif ($k === 'a' && self::kind(self::under($n->value)->type) === 'a' && self::enumCellsOf(self::under($n->value)->type, $dt) !== null) {
            // an enum array (ordinals under an INT hint) into an erased / cell-element static: the case singletons, a fresh
            // buffer (the slot's +1)
            $val = self::under($n->value);
            [$fn, $en] = self::enumCellsOf($val->type, $dt);
            $this->usedEnums[$en->name] = true;
            $r = $this->expr($val);
            if (!$this->freshArr($val)) {
                $this->call(ArrayRuntime::RETAIN, [$r], '');
            }
            $v = $this->call($fn, [$r, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
        } else {
            $val = self::under($n->value);
            $v = $this->argFor($k, $val);
            $this->retainFlavor($this->own->storeRetainFlavor($val, null), $v, $val);
        }
        $a = $this->staticSlot($n->global, $k);
        $drop = $this->own->staticSlotFlavor($dt);
        $old = $drop !== '' ? $this->boxLoad($a, $k) : -1;
        $this->boxStore($a, $v, $k);
        if ($old >= 0) {
            $this->releaseFlavor($drop, $old, $n->global);
        }
        if ($k !== 'c' && self::kind($n->type) === 'c') {
            // the assignment's value typed a cell (`self::$table ??= require …`, a cell into an array static): the slot's
            // word boxed again, borrowed as the slot is (a `?C` / `?string` slot's null is the null cell)
            $en = self::enumOf($dt);
            return $en !== null ? $this->boxPayload($this->enumCase($en, $v), MemoryAbi::CELL_TAG_OBJ) : ($this->boxTyped($v, $dt) ?? $this->rejectNode($n))[0];
        }
        return $k === 'c' ? $this->assignResult($n->value, $v) : $v;
    }

    /**
     * The functions an object node calls, for {@see reachable}: a `new`'s defaults and
     * constructor, every target class-hierarchy analysis gives a method call, a static call's.
     * @return string[]
     */
    private static function objCallees(Node $n, ClassTable $ct): array
    {
        /** @var string[] $out */
        $out = [];
        if ($n instanceof NewObj && $ct->has($n->class)) {
            $out = self::lateCallees($n->class, $ct);
            $out[] = $n->class . '____mc_defaults';
            if (!$n->bare) {
                $out[] = $ct->methodFn($n->class, '__construct');
            }
            $out[] = $ct->methodFn($n->class, '__destruct');
            $out[] = $ct->userToString($n->class);
            foreach (['__get', '__set', '__isset', '__unset', '__invoke', '__clone', '__call', 'current', 'key', 'next', 'rewind', 'valid',
                'getIterator', 'count', 'offsetGet', 'offsetSet', 'offsetExists', 'offsetUnset'] as $mm) {
                $out[] = $ct->methodFn($n->class, $mm);
            }
            for ($k = $n->class; $k !== '' && $ct->has($k); $k = $ct->classes[$k]->parent) {
                foreach ($ct->classes[$k]->propHooks as $hk) {
                    $out[] = (string)($hk['get'] ?? '');
                    $out[] = (string)($hk['set'] ?? '');
                }
            }
        } elseif ($n instanceof MethodCall_ && $n->direct === '' && $n->object->type->kind === Type::KIND_CELL) {
            // a cell receiver: every instantiated class's body of the method ({@see LowerCellObjects::cellMethodCall});
            // a class the walk finds instantiated later gets it then ({@see lateCallees})
            self::$lateCell[$n->method] = true;
            foreach (self::cellArms('c' . $n->method, $ct, true) as $c) {
                $out[] = $ct->methodFn($c, $n->method);
                $out[] = $ct->methodFn($c, '__call');
            }
        } elseif ($n instanceof MethodCall_) {
            if ($n->direct !== '') {
                $out[] = $n->direct;
            } else {
                $cands = $ct->concreteOf($n->object->type) ?? [];
                foreach ($cands as $c) {
                    if (\count($cands) === 1 || self::walkLive($c, $ct)) {
                        $out[] = $ct->methodFn($c, $n->method);
                        // a reified specialization behind its erased origin: its erased entry ({@see methodCall})
                        $out[] = $ct->methodFn($c, $n->method) . '$erased';
                    } else {
                        self::$lateIface[$c][$n->method] = true;
                    }
                }
            }
        } elseif ($n instanceof StaticCall_ && $n->class === '') {
            // `parent::m()` of a rebound closure ({@see boundParentCall}): every class's parent body of `m`
            foreach ($ct->classes as $cd) {
                if ($cd->parent !== '' && $ct->resolve($cd->parent, $n->method) !== '') {
                    $out[] = $ct->methodFn($cd->parent, $n->method);
                }
            }
        } elseif ($n instanceof StaticCall_ && $ct->has($n->class)) {
            $out[] = $ct->methodFn($n->class, $n->method, $n->staticClass);
            $out[] = $ct->methodFn($n->class, '__callStatic');
        } elseif ($n instanceof \Compile\Mir\Clone_ && $n->object->type->kind === Type::KIND_CELL) {
            // `clone` of a cell: every instantiated class's `__clone` / `__destruct` ({@see cloneCell}), later ones by lateCallees
            foreach (['__clone', '__destruct'] as $mm) {
                self::$lateCell[$mm] = true;
                foreach (self::cellArms('k' . $mm, $ct, false) as $c) {
                    $out[] = $ct->methodFn($c, $mm);
                }
            }
        } elseif ($n instanceof \Compile\Mir\Clone_) {
            foreach ($ct->concreteOf($n->object->type) ?? [] as $c) {
                $out[] = $ct->methodFn($c, '__clone');
                $out[] = $ct->methodFn($c, '__destruct');
            }
        }
        return $out;
    }

    /** @var array<string, int> a cell call's key → how many of {@see $newClasses} its last {@see cellArms} saw */
    private static array $cellSeen = [];
    /** @var string[] {@see $newClasses}' names in insertion order, as of {@see cellArms}' last look */
    private static array $newList = [];

    /**
     * The concrete classes a cell call keyed `$key` dispatches over: on its first occurrence in the walk every live
     * class (`$enums`: an enum named in the program too); after that only the classes instantiated since (the
     * Throwables and enums do not change), so a method called on a cell at N sites scans the class table once, not N times.
     * @return string[]
     */
    private static function cellArms(string $key, ClassTable $ct, bool $enums): array
    {
        /** @var string[] $out */
        $out = [];
        $n = \count(self::$newClasses);
        if (!isset(self::$cellSeen[$key])) {
            foreach ($ct->classes as $cd) {
                if (!$cd->isAbstract && (self::walkLive($cd->name, $ct) || ($enums && self::enumNamed($cd->name) !== null))) {
                    $out[] = $cd->name;
                }
            }
        } elseif (self::$cellSeen[$key] < $n) {
            if (\count(self::$newList) !== $n) {
                self::$newList = \array_keys(self::$newClasses);
            }
            for ($i = self::$cellSeen[$key]; $i < $n; $i++) {
                $c = self::$newList[$i];
                if ($ct->has($c) && !$ct->classes[$c]->isAbstract) {
                    $out[] = $c;
                }
            }
        }
        self::$cellSeen[$key] = $n;
        return $out;
    }

    /** @var array<string, bool> methods called on a cell receiver so far in the walk */
    private static array $lateCell = [];
    /** @var array<string, array<string, bool>> class → methods an interface-typed call names on it, while it is not instantiated */
    private static array $lateIface = [];

    /**
     * A class dispatch over cells and interfaces can reach: one the program instantiates, or a Throwable (raise sites);
     * the closed world the lowering's arms use ({@see LowerCellObjects::cellArmClass}).
     */
    private static function walkLive(string $c, ClassTable $ct): bool
    {
        return isset(self::$newClasses[$c]) || $ct->isA($c, 'Throwable');
    }

    /**
     * Class `$c` turns out instantiated: the bodies the cell and interface calls already walked name on it.
     * @return string[]
     */
    private static function lateCallees(string $c, ClassTable $ct): array
    {
        /** @var string[] $out */
        $out = [];
        if (isset(self::$newClasses[$c])) {
            return $out;
        }
        foreach (self::$lateCell as $m => $_) {
            $out[] = $ct->methodFn($c, (string)$m);
            $out[] = $ct->methodFn($c, '__call');
        }
        foreach (self::$lateIface[$c] ?? [] as $m => $_) {
            $out[] = $ct->methodFn($c, (string)$m);
            $out[] = $ct->methodFn($c, (string)$m) . '$erased';
        }
        return $out;
    }

    /** The class of an object operand this backend can lay out; rejects the rest. */
    private function objClass(Node $o): string
    {
        $c = $o->type->kind === Type::KIND_OBJ ? ($o->type->class ?? '') : '';
        if ($c !== '' && $this->ct->isInterface($c)) {
            return $c;
        }
        if ($c === '' || !$this->ct->has($c)) {
            $this->reject('object operand', $o->type->toString());
        }
        $cd = $this->ct->classes[$c];
        if ($cd->isStruct || $cd->isExternClass) {
            $this->reject('class layout of ' . $c, '');
        }
        return $c;
    }

    /**
     * A typed property stored as a cell ({@see Program::$tref}) read as its declared class `$t`: the borrowed cell `$c`
     * (its type sources keep the value of the declared type).
     */
    private function trefRead(Type $t, int $c): int
    {
        $k = self::kind($t);
        if ($k === 'c') {
            // a union-typed slot read as a cell
            return $c;
        }
        if (self::enumOf($t) !== null) {
            // an enum: the case singleton the cell points at
            return $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
        }
        if ($k === 'i') {
            return $this->call($t->kind === Type::KIND_BOOL ? CellRuntime::TRUTHY : CellRuntime::TO_INT, [$c], 'i');
        }
        if ($k === 'f') {
            return $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
        }
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        if ($k === 'a' && self::typedElems($t)) {
            // a write through a cell alias (a dynamic `$r = &$f()` of the slot) left a cell-element buffer: read as a
            // converted copy in the declared element class, held by the site
            $d = $this->f->newVreg();
            $this->emit(new LirOp('mov', $d, [$p]));
            $conv = $this->f->newBlock();
            $join = $this->f->newBlock();
            $chk = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $chk->id));
            $this->start($chk);
            $h = $this->aluK('andi', $this->ldw($p, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
            $this->emit(new LirOp('cbr', -1, [$h], MemoryAbi::ARRAY_ELEM_HINT_CELL, true, '', 'eq', $conv->id, $join->id));
            $this->start($conv);
            $this->raiseUsed['TypeError'] = true;
            $a = $this->typedConv($p, $t, $this->convPre($t), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            $this->holdCellResult($this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY));
            $this->emit(new LirOp('mov', $d, [$a]));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        return $p;
    }

    /**
     * The value of an assignment into a cell slot, in the class of the value assigned (php: the assignment
     * expression is the value, never the slot's boxed encoding): a borrow of the stored cell's payload.
     */
    private function assignResult(Node $value, int $c): int
    {
        $value = self::under($value);
        $k = self::kind($value->type);
        if ($k === 'c' || $k === '' || $value->kind === Node::KIND_NULL_CONST) {
            return $c;
        }
        $e = self::enumOf($value->type);
        if ($e !== null) {
            return $this->enumOrdinal($this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK));
        }
        if ($k === 'i') {
            return $this->call($value->type->kind === Type::KIND_BOOL ? CellRuntime::TRUTHY : CellRuntime::TO_INT, [$c], 'i');
        }
        if ($k === 'f') {
            return $this->call(CellRuntime::TO_FLOAT, [$c], 'f');
        }
        return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** @var array<string, string> {@see inSlotMode} */
    private array $slotModes = [];

    /** Offset of a plain word slot `$c::$prop`, rejecting hooked, narrow and unknown ones. */
    private function slotOf(string $c, string $prop): int
    {
        if (!$this->ct->has($c)) {
            $this->reject('property ' . $c . '::$' . $prop, '');
        }
        $cd = $this->ct->classes[$c];
        $off = $cd->propertyOffset($prop);
        if ($off < 0 || $cd->propertyWidth($prop) !== 8) {
            $this->reject('property ' . $c . '::$' . $prop, '');
        }
        $this->slotMode($c, $prop);
        return $off;
    }

    /** Storage type of `$c::$prop`: its declared type, a cell for a typed property a reference is taken to ({@see Program::$tref}). */
    private function slotType(string $c, string $prop): Type
    {
        if ($this->isBindable($c, $prop)) {
            return $this->slotMode($c, $prop) === 'box' ? Type::cell() : $this->rawType($c, $prop);
        }
        return isset(Program::$tref[$c . '::' . $prop]) ? Type::cell() : $this->declSlotType($c, $prop);
    }

    /** Is `$c::$prop` raw or boxed by its object's bound bit ({@see Program::$bindable})? */
    private function isBindable(string $c, string $prop): bool
    {
        return isset(Program::$bindable[$c . '::' . $prop]);
    }

    /** The type of bindable slot `$c::$prop` while unbound: its own, or the one it had before the `&` scan made it a cell. */
    private function rawType(string $c, string $prop): Type
    {
        $t = $this->declSlotType($c, $prop);
        if (self::kind($t) === 'c') {
            $decl = $this->ct->classes[$c]->propertyMeta[$prop]->declaringClass ?? '';
            $was = $this->module->refRetypedProps[($decl !== '' ? $decl : $c) . '::' . $this->ct->classes[$c]->propDisplayName($prop)] ?? null;
            $t = $was === null || $was->kind === Type::KIND_UNION ? $t : $this->declSlotType($c, $prop, $was);
        }
        return $t->isArray() ? NativeLib::rawArray($t) : $t;
    }

    /**
     * Run `$emit` with bindable slot `$c::$prop` seen as `$mode`: 'set' (init bit known set, so raw), 'raw' (unbound, init
     * bit unknown: {@see rawType}) or 'box' (bound, a cell).
     */
    private function inSlotMode(string $c, string $prop, string $mode, \Closure $emit): mixed
    {
        $k = $c . '::' . $prop;
        $was = $this->slotModes[$k] ?? '';
        $this->slotModes[$k] = $mode;
        try {
            return $emit();
        } finally {
            $this->slotModes[$k] = $was;
        }
    }

    /** The mode a bindable slot is accessed in ('' for any other); an access that chose none would misread the slot. */
    private function slotMode(string $c, string $prop): string
    {
        if (!$this->isBindable($c, $prop)) {
            return '';
        }
        $mode = $this->slotModes[$c . '::' . $prop] ?? '';
        if ($mode === '') {
            throw new \LogicException('native: ' . $this->fn . ': bindable slot ' . $c . '::$' . $prop . ' accessed outside a slot mode');
        }
        return $mode;
    }

    /** Is the init bit of bindable slot `$c::$prop` decided (set, or clear because bound)? Then no check and no mark. */
    private function slotSettled(string $c, string $prop): bool
    {
        $mode = $this->slotModes[$c . '::' . $prop] ?? '';
        return $mode === 'set' || $mode === 'box';
    }

    /** {@see slotType} of the slot as stored unbound: for a site that only asks what it is, or has arms of its own. */
    private function plainType(string $c, string $prop): Type
    {
        return $this->inSlotMode($c, $prop, 'raw', fn(): Type => $this->slotType($c, $prop));
    }

    /** {@see slotType} of the slot as a reference site sees it: a bindable one is bound first ({@see bindSlot}), so a cell. */
    private function refSlotType(string $c, string $prop): Type
    {
        return $this->inSlotMode($c, $prop, 'box', fn(): Type => $this->slotType($c, $prop));
    }

    /** {@see slotOf} for the same sites. */
    private function plainOf(string $c, string $prop): int
    {
        return $this->inSlotMode($c, $prop, 'raw', fn(): int => $this->slotOf($c, $prop));
    }

    /**
     * Access bindable slot `$c::$prop` of object `$o` ({@see Program::$bindable}): init bit set → `$raw` (mode 'set'); else
     * bound → `$box` (mode 'box'); else `$uninit`, `$raw` when null (mode 'raw': its init check / mark are live). The arms'
     * values join in a vreg of class `$kind` ('' none). The raw path costs the one test-and-branch of the init check. Run it
     * after all user code: that code may bind the slot.
     */
    private function slotArms(string $c, string $prop, int $o, \Closure $raw, \Closure $box, ?\Closure $uninit, string $kind): int
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        $d = $kind === '' ? -1 : ($kind === 'f' ? $this->f->newFvreg() : ($kind === 'c' ? $this->cellMark($this->f->newVreg()) : $this->f->newVreg()));
        $set = $this->f->newBlock();
        $clear = $this->f->newBlock();
        $bound = $this->f->newBlock();
        $unset = $this->f->newBlock();
        $join = $this->f->newBlock();
        $w = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS))], 0, true, '', 'eq', $clear->id, $set->id));
        $this->start($set);
        if (Program::$check) {
            // NBE_CHECK: a raw word under a set bound bit is a box pointer read as a value
            $this->trapIf('ne', $this->boundWord($c, $prop, $o), 0);
        }
        $this->slotArm($c, $prop, 'set', $raw, $d, $join);
        // (the other arms out of line: the raw one falls through)
        $n0 = \count($this->f->blocks);
        $this->start($clear);
        $this->emit(new LirOp('cbr', -1, [$this->boundWord($c, $prop, $o)], 0, true, '', 'eq', $unset->id, $bound->id));
        $this->start($bound);
        $this->slotArm($c, $prop, 'box', $box, $d, $join);
        $this->start($unset);
        $this->slotArm($c, $prop, 'raw', $uninit ?? $raw, $d, $join);
        $this->takeColdBlocks($n0);
        $this->start($join);
        return $d;
    }

    /**
     * {@see slotArms} of an access that reads the slot first: with neither bit set the init check runs, and the user code
     * in it (a lazy ghost's initializer, `__get`) may store or bind the slot, so both bits are asked again after it.
     */
    private function readArms(string $c, string $prop, int $o, \Closure $raw, \Closure $box, bool $fresh, string $kind): int
    {
        return $this->slotArms($c, $prop, $o, $raw, $box, function () use ($c, $prop, $o, $raw, $box, $fresh, $kind): int {
            $this->initCheck($c, $prop, $o, $fresh);
            // (past the check, a slot with neither bit is a quiet read's zero word: `??=` over an object)
            return $this->slotArms($c, $prop, $o, $raw, $box, fn(): int => $this->inSlotMode($c, $prop, 'set', $raw), $kind);
        }, $kind);
    }

    /** The word whose bit says slot `$c::$prop` of `$o` holds a value: the init word, with the bound word of a bindable one. */
    private function initedWord(string $c, string $prop, int $o): int
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        $w = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
        return $this->isBindable($c, $prop) ? $this->alu('orr', $w, $this->ldw($o, $cd->boundMapAt($bit))) : $w;
    }

    private function slotArm(string $c, string $prop, string $mode, \Closure $emit, int $d, LirBlock $join): void
    {
        $r = $this->inSlotMode($c, $prop, $mode, $emit);
        if ($d >= 0) {
            $this->emit(new LirOp('mov', $d, [$r]));
        }
        $this->br($join);
    }

    /** The bound bit of object `$o`'s slot `$c::$prop` (nonzero: bound). */
    private function boundWord(string $c, string $prop, int $o): int
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        return $this->aluK('andi', $this->ldw($o, $cd->boundMapAt($bit)), 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
    }

    /** Where the value of the bound slot at `$o + $off` lives: its REF box's value word, or the slot (a plain cell). */
    private function boundAddr(int $o, int $off): int
    {
        $sa = $this->f->newVreg();
        $this->emit(new LirOp('addi', $sa, [$o], $off, true));
        $w = $this->ldw($sa, 0);
        $ref = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->refTest($w, $ref, $done);
        $this->start($ref);
        $this->emit(new LirOp('mov', $sa, [$this->boxValueAt($this->refBoxOf($w), 'c')]));
        $this->start($done);
        return $sa;
    }

    /**
     * Bind bindable slot `$c::$prop` of object `$o`: its raw value moves into a cell (one count, the slot's), the bound bit is
     * set and the init bit cleared; a bound slot stays. An uninitialized one takes {@see refInit}'s rules, or its zero
     * word when `$init` is false (the site replaces the value). Run it after all user code.
     */
    private function bindSlot(string $c, string $prop, int $o, bool $init = true): void
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        $mask = 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS);
        $at = $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS);
        $conv = $this->f->newBlock();
        $clear = $this->f->newBlock();
        $unset = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($o, $at), $mask)], 0, true, '', 'ne', $conv->id, $clear->id));
        $this->start($clear);
        $this->emit(new LirOp('cbr', -1, [$this->boundWord($c, $prop, $o)], 0, true, '', 'ne', $done->id, $unset->id));
        $this->start($unset);
        if ($init) {
            $this->inSlotMode($c, $prop, 'raw', function () use ($c, $prop, $o): int {
                $this->refInit($c, $prop, $o);
                return -1;
            });
            // (a lazy ghost's initializer or `__get` may have bound it)
            $this->emit(new LirOp('cbr', -1, [$this->boundWord($c, $prop, $o)], 0, true, '', 'ne', $done->id, $conv->id));
        }
        $this->start($conv);
        $t = $this->rawType($c, $prop);
        $off = $this->plainOf($c, $prop);
        if (self::kind($t) === 'f') {
            $v = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $v, [$o], $off));
        } else {
            $v = $this->ldw($o, $off);
        }
        $w = $this->boxTyped($v, $t) ?? $this->reject('reference to property ' . $c . '::$' . $prop, $t->toString());
        $this->emit(new LirOp('st', -1, [$w[0], $o], $off));
        $this->emit(new LirOp('st', -1, [$this->aluK('andi', $this->ldw($o, $at), ~$mask), $o], $at));
        $b = $this->f->newVreg();
        $this->emit(new LirOp('orri', $b, [$this->ldw($o, $cd->boundMapAt($bit))], $mask));
        $this->emit(new LirOp('st', -1, [$b, $o], $cd->boundMapAt($bit)));
        $this->start($done);
    }

    /**
     * Does an element write through a cell view of bindable slot `$c::$prop` leave it raw? An array of cells: the write leaves
     * a cell buffer, which a slot of typed elements cannot hold unbound (ponytail: such a write binds the slot).
     */
    private function cellArraySlot(string $c, string $prop): bool
    {
        $t = $this->rawType($c, $prop);
        return self::kind($t) === 'a' && !self::typedElems($t);
    }

    /** The cell an element write separates out of bindable slot `$c::$prop` (its count moves); {@see boundArrayPut} puts it back. */
    private function boundArrayCell(string $c, string $prop, int $o): int
    {
        $off = $this->plainOf($c, $prop);
        $box = fn(): int => $this->cellMark($this->boxLoad($this->boundAddr($o, $off), 'c'));
        $this->lazyInit($c, $prop, $o, true);
        if (!$this->cellArraySlot($c, $prop)) {
            // (a write into an uninitialized array creates it, php)
            $this->bindSlot($c, $prop, $o, self::kind($this->rawType($c, $prop)) !== 'a');
            return $box();
        }
        return $this->slotArms($c, $prop, $o, fn(): int => $this->boxPayload($this->ldw($o, $off), MemoryAbi::CELL_TAG_ARRAY), $box, null, 'c');
    }

    private function boundArrayPut(string $c, string $prop, int $o, int $cell): void
    {
        $off = $this->plainOf($c, $prop);
        $box = function () use ($o, $off, $cell): int {
            $this->boxStore($this->boundAddr($o, $off), $cell, 'c');
            return -1;
        };
        if (!$this->cellArraySlot($c, $prop)) {
            $this->bindSlot($c, $prop, $o, false);
            $box();
            return;
        }
        $this->slotArms($c, $prop, $o, function () use ($c, $prop, $o, $off, $cell): int {
            $this->emit(new LirOp('st', -1, [$this->aluK('andi', $cell, MemoryAbi::CELL_PAYLOAD_MASK), $o], $off));
            $this->initMark($c, $prop, $o);
            return -1;
        }, $box, null, '');
    }

    /** {@see dropFlavorOf} of the word `$c::$prop` holds unbound. */
    private function slotFlavor(string $c, string $prop): string
    {
        return $this->inSlotMode($c, $prop, 'raw', fn(): string => $this->dropFlavorOf($c, $prop));
    }

    /** Rejects a class with a slot the drop or the clone cannot handle. */
    private function checkSlot(string $c, string $prop): void
    {
        $this->inSlotMode($c, $prop, 'raw', fn(): int => $this->slotOf($c, $prop));
        $this->slotFlavor($c, $prop);
    }

    /** Nonzero when object `$p`'s slot `$c::$prop` is bound. */
    private function boundBit(LirBuilder $b, int $p, string $c, string $prop): int
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        return $b->op('and', $b->ld($p, $cd->boundMapAt($bit)), $b->k(1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)));
    }

    /** Release word `$v` of slot `$c::$prop`, held in drop flavor `$fl`. */
    private function dropWord(LirBuilder $b, int $v, string $c, string $prop, string $fl): void
    {
        if ($fl === 'str') {
            $b->call(Runtime::RELEASE, [$v], false);
        } elseif ($fl === 'obj') {
            $b->call(ObjectRuntime::RELEASE, [$v], false);
        } elseif ($fl === 'cell' && isset(Program::$tref[$c . '::' . $prop])) {
            // a typed slot stored as a cell: a REF it holds loses the slot's type source
            $b->call(RefRuntime::T_DROP, [$v, $b->adr($this->trefSym($c, $prop))], false);
        } elseif ($fl === 'cell') {
            $b->call(CellRuntime::DROP, [$v], false);
        } else {
            $b->call(\str_contains($fl, 'buf') ? ArrayRuntime::RELEASE_BUF : ArrayRuntime::RELEASE, [$v], false);
        }
    }

    /** The copy `$q` of an object takes its own reference to word `$w` of slot `$c::$prop`, held in drop flavor `$fl`. */
    private function retainWord(LirBuilder $b, int $w, int $q, int $off, string $c, string $prop, string $fl): void
    {
        if ($fl === 'str') {
            $b->call(Runtime::RETAIN, [$w], false);
        } elseif ($fl === 'obj') {
            $b->call(ObjectRuntime::RETAIN, [$w], false);
        } elseif ($fl === 'cell') {
            if (Program::$refCells) {
                // php: a reference nobody else holds is a plain value again in the copy
                $w = $b->call(ArrayRuntime::ELEM_DUP, [$w, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)]);
                $b->st($w, $q, $off);
            } else {
                $b->call(CellRuntime::RETAIN, [$w], false);
            }
            if (isset(Program::$tref[$c . '::' . $prop])) {
                $b->call(RefRuntime::T_CLONE, [$w, $b->adr($this->trefSym($c, $prop))], false);
            }
        } elseif ($fl !== '') {
            $b->call(ArrayRuntime::RETAIN, [$w], false);
        }
    }

    /** Declared type of `$c::$prop` (`$pt`: the type to take for it) and its value class (one of i f s a o). */
    private function declSlotType(string $c, string $prop, ?Type $pt = null): Type
    {
        if (!isset($this->ct->classes[$c])) {
            // an interface receiver (`$f->styles[] = …` of `Fmt $f`): no slot to type
            $this->reject('property ' . $prop . ' of interface ' . $c, '');
        }
        $pt ??= $this->ct->classes[$c]->propertyTypes[$prop] ?? null;
        if ($pt !== null && $pt->kind === Type::KIND_UNKNOWN && ($this->ct->classes[$c]->propertyMeta[$prop]->typeHint ?? '') === 'array') {
            // ponytail: a bare `array` slot (the prelude Throwables' `$trace`) is an erased vec: native arrays release shallow.
            $pt = Type::vec(Type::unknown());
        }
        // ponytail: an all-object UNION slot is refused: its shared drop flavor is '' (the LLVM path leaves it undropped too).
        if ($pt === null || $pt->kind === Type::KIND_UNION || !\in_array(self::kind($pt), ['i', 'f', 's', 'a', 'o', 'c'], true)
            || (self::kind($pt) === 'c' && !\Compile\Mir\Ownership::cellPropBoxed($pt))) {
            $this->reject('property type ' . $c . '::$' . $prop, $pt === null ? '' : $pt->toString());
        }
        return $pt;
    }

    /** A cell into a `?array` slot (a cell natively, {@see LowerClosures::eraseUnknownParams}): an array or null, else php's TypeError. */
    private function nullArraySlotCheck(string $c, string $p, int $cv): void
    {
        $t = $this->aluK('asri', $cv, MemoryAbi::CELL_TAG_SHIFT);
        $bad = $this->f->newBlock();
        $nb = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ok->id, $nb->id));
        $this->start($nb);
        $this->emit(new LirOp('cbr', -1, [$cv, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $ok->id, $bad->id));
        $cd = $this->ct->classes[$c];
        $meta = $cd->propertyMeta[$p];
        $decl = $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $cd->display();
        $mark = \count($this->tmpV);
        $this->pushTmp($cv, 'c');
        $saved = $this->enterCold($bad);
        $this->raiseVal('TypeError', 'Cannot assign ', $cv, ' to property ' . \ltrim($decl, '\\') . '::$' . $p . ' of type ' . $meta->typeHint);
        $this->cur = $saved;
        $this->truncTmp($mark);
        $this->start($ok);
    }

    private function objRelease(int $v): void
    {
        $this->call(ObjectRuntime::RELEASE, [$v], '');
    }

    /** A fresh object temp this consumer must release ({@see \Compile\Mir\Ownership::tempArgFlavor}). */
    private function freshObj(Node $n): bool
    {
        if (self::kind($n->type) !== 'o') {
            return false;
        }
        $fl = $this->own->tempArgFlavor($n, false);
        return $fl === 'obj' || $fl === 'closure';
    }

    /** Retain a value at the rc flavor an ownership decision named ('' = nothing). */
    private function retainFlavor(string $fl, int $v, Node $at): void
    {
        if ($fl === '') {
            return;
        }
        if ($fl === 'str' && self::under($at)->type->isGenerator()) {
            // the plan's flavor of a Generator is the LLVM frame's string header; natively it is an object
            $fl = 'obj';
        }
        if ($fl === 'str') {
            $this->call(Runtime::RETAIN, [$v], '');
        } elseif ($fl === 'obj' || $fl === 'closure') {
            $this->call(ObjectRuntime::RETAIN, [$v], '');
        } elseif (\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) {
            $this->call(ArrayRuntime::RETAIN, [$v], '');
        } else {
            $this->reject('retain flavor ' . $fl, $at->type->toString());
        }
    }

    /** Release a value at an rc flavor ('' = nothing). */
    private function releaseFlavor(string $fl, int $v, string $what): void
    {
        if ($fl === '') {
            return;
        }
        if ($fl === 'str') {
            $this->release($v);
        } elseif ($fl === 'obj' || $fl === 'closure') {
            $this->objRelease($v);
        } elseif ($fl === 'cell') {
            $this->cellDrop($v);
        } elseif (\str_starts_with($fl, 'vec') || \str_starts_with($fl, 'assoc')) {
            $this->call(\str_contains($fl, 'buf') ? ArrayRuntime::RELEASE_BUF : ArrayRuntime::RELEASE, [$v], '');
        } else {
            $this->reject('release flavor ' . $fl, $what);
        }
    }

    /** Cell `$val` converted for class `$c`'s scalar slot `$p` of type `$pt` ({@see LowerCells::unboxTo}); the cell dropped when owned. */
    private function cellToSlot(string $c, string $p, Type $pt, Node $val): int
    {
        $cd = $this->ct->classes[$c];
        $meta = $cd->propertyMeta[$p] ?? null;
        $decl = $meta !== null && $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $cd->display();
        $hint = $meta !== null && $meta->typeHint !== '' ? $meta->typeHint : $pt->toString();
        $mark = \count($this->tmpV);
        $cv = $this->cellOf($val);
        $own = $this->cellOwned($val);
        if ($own) {
            $this->pushTmp($cv, 'c');
        }
        $v = $this->unboxTo($pt, $cv, 'Cannot assign ', ' to property ' . \ltrim($decl, '\\') . '::$' . $p . ' of type ' . $hint);
        $this->truncTmp($mark);
        if ($own) {
            $this->cellDrop($cv);
        }
        return $v;
    }

    /** `$a` evaluated for a parameter of value class `$pk` (an int converts to a float slot, null to an object one). */
    private function argFor(string $pk, Node $a): int
    {
        if ($pk === 'f') {
            return $this->asF($a);
        }
        if ($pk === 'o' && $a->kind === Node::KIND_NULL_CONST) {
            return $this->kInt(0);
        }
        if ($pk === 's' && $a->kind === Node::KIND_NULL_CONST) {
            return $this->nullStr();
        }
        if ($pk === 'c' && $a->kind === Node::KIND_NULL_CONST) {
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if ($pk === 'a' && $a->kind === Node::KIND_NULL_CONST) {
            // null into an array slot: native `[]` is the null buffer (cells.md lead decision 2)
            return $this->kInt(0);
        }
        if ($pk === 'i' && $a->kind === Node::KIND_NULL_CONST) {
            // only a `?Ffi\Ptr` slot is int-class and nullable (`?int` / `?bool` are cells): null is address 0
            return $this->kInt(0);
        }
        if (($a->type->kind === Type::KIND_NULL || $a->type->kind === Type::KIND_VOID) && $a->kind !== Node::KIND_NULL_CONST && $pk !== '' && $pk !== 'f') {
            // a null-typed expression with effects (`return $this->cache[$k] = null;`, a void call's value): evaluated, then null in the slot's class
            $this->expr($a);
            return $this->argFor($pk, new \Compile\Mir\NullConst(Type::null_()));
        }
        if (($pk === 'i' || $pk === 'f') && self::kind($a->type) === 'c') {
            // a cell the front end left at an int / float parameter (`$r` after `is_int($r)`): php's boundary coercion
            $c = $this->cellOf($a);
            $v = $this->unboxTo($pk === 'i' ? Type::int_() : Type::float_(), $c, 'Argument must be of type ' . ($pk === 'i' ? 'int' : 'float'), ' given');
            if ($this->cellOwned($a)) {
                $this->cellDrop($c);
            }
            return $v;
        }
        if ($pk === 'a' && self::kind($a->type) === 'c' && $a instanceof \Compile\Mir\LoadLocal) {
            // a cell local where an array goes (`isset($t[1]) ? [$t[0]] : $t` over a `null|array` local): its array,
            // borrowed as the local is; anything else php's TypeError
            $this->raiseUsed['TypeError'] = true;
            return $this->unboxPtr(Type::vec(Type::cell()), $this->cellOf($a), 'Argument must be of type array', ' given');
        }
        if ($pk === 'a' && $a instanceof \Compile\Mir\ArrayAccess_ && $a->type->kind === Type::KIND_UNKNOWN && self::kind($a->type) === '' && self::cellElems($a->array->type)) {
            // an element the front end left untyped (`$maps[$k]` of an erased-element array) where an array goes: the cell, its array
            // borrowed as the slot holds it; anything else php's TypeError
            $ac = clone $a;
            $ac->type = Type::cell();
            if (!$this->cellOwned($ac)) {
                $this->raiseUsed['TypeError'] = true;
                return $this->unboxPtr(Type::vec(Type::cell()), $this->cellOf($ac), 'Argument must be of type array', ' given');
            }
        }
        if (($pk === 's' || $pk === 'i' || $pk === 'f') && $a instanceof \Compile\Mir\ArrayAccess_ && $a->type->kind === Type::KIND_UNKNOWN && \in_array(self::kind($a->array->type), ['', 'c'], true)) {
            // `$row[0]` of a lookup the front end typed null (only ever returns null), read after its `throw` guard:
            // a cell element, coerced as one (the null base gives the null string)
            $ac = clone $a;
            $ac->type = Type::cell();
            $c = $this->cellOf($ac);
            return $this->unboxTo($pk === 's' ? Type::string_() : ($pk === 'i' ? Type::int_() : Type::float_()), $c, 'Argument must be of type ' . ['s' => 'string', 'i' => 'int', 'f' => 'float'][$pk], ' given', $pk === 's');
        }
        $ak = self::kind($a->type);
        if ((($pk === 'o' && ($ak === 'i' || $ak === 'f' || $ak === 's' || $ak === 'a')) || ($pk === 'a' && ($ak === 'i' || $ak === 'f' || $ak === 's' || $ak === 'o')) || ($pk === 's' && $ak === 'a')
            || (($pk === 'i' || $pk === 'f') && ($ak === 'a' || $ak === 'o'))
            || (($pk === 'i' || $pk === 'f') && $a instanceof \Compile\Mir\StringConst && !\is_numeric($a->value)))
            && !$a instanceof \Compile\Mir\NullConst) {
            if (!($a instanceof \Compile\Mir\LoadLocal || $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\StringConst)) {
                // (an argument with effects, `new X(...)` at the `__construct` of every class an erased receiver may be: evaluated, then the error)
                $this->expr($a);
            }
            // (a non-numeric string constant at a scalar parameter: a cell receiver's ArrayAccess arm `$st['mtime']` over a class whose
            // `offsetGet(int $o)` no run reaches)
            // a value php never coerces to the parameter's class (a monomorphized callback's arm no run reaches: `$cb($k)` of
            // a `fn(Location $l)`; a late-static `new static(…)` copy for a subclass whose constructor takes other
            // parameters): php's TypeError when it runs
            $this->raise('TypeError', $this->lit('Argument must be of type ' . ['o' => 'object', 'a' => 'array', 'i' => 'int', 'f' => 'float', 's' => 'string'][$pk]
                . ', ' . $a->type->toString() . ' given'), false);
            $this->start($this->f->newBlock());
            return $pk === 'f' ? $this->asF(new \Compile\Mir\FloatConst(0.0, Type::float_())) : $this->kInt(0);
        }
        if ($pk === 's' && $ak === 'i' && $a->type->kind === Type::KIND_BOOL) {
            // a bool at a string parameter: php's '1' / ''
            return $this->strOperand($a);
        }
        if ($pk === 's' && $ak === 'i' && $a->type->kind === Type::KIND_INT) {
            // an int at a string parameter (`$cb($k)` of a `fn(string $s)`): php's coercion, the string held by the site
            $str = $this->call(Runtime::ITOA, [$this->expr($a)], 's');
            $this->holdCellResult($this->boxPayload($str, MemoryAbi::CELL_TAG_PTR));
            return $str;
        }
        if ($pk === 'c' && \in_array($ak, ['i', 'f', 's', 'a', 'o'], true) && self::enumOf($a->type) === null
            && ($a instanceof \Compile\Mir\LoadLocal || $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\FloatConst
                || $a instanceof \Compile\Mir\StringConst || $a instanceof \Compile\Mir\BoolConst)) {
            // a typed constant / local at a cell parameter (a default the front end typed, `$flags = 0` of a cell slot):
            // boxed, borrowed as the local or literal is
            return $this->cellOf($a);
        }
        if ($ak === '' && $a instanceof StaticCall_ && $this->abstractMethod($a->class, $a->method) !== '') {
            // (\`static::abstractM()\` of a base body no run reaches: it raises, the value is never read)
            $this->expr($a);
            return $pk === 'f' ? $this->asF(new \Compile\Mir\FloatConst(0.0, Type::float_())) : ($pk === 's' ? $this->nullStr() : ($pk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0)));
        }
        if ($ak !== $pk) {
            $this->reject($a->kind . " into a '" . $pk . "' parameter", $a->type->toString());
        }
        return $this->expr($a);
    }

    /**
     * A default the front end left unfolded (`int $flags = C::A | C::B` reached through `new $cls()`): operators over
     * scalar literals or an array of them (`array $types = ['text/html']`), evaluated at the call as php evaluates it.
     */
    private static function pureConstExpr(Node $n): bool
    {
        if ($n instanceof \Compile\Mir\IntConst || $n instanceof \Compile\Mir\FloatConst || $n instanceof \Compile\Mir\StringConst
            || $n instanceof \Compile\Mir\BoolConst || $n instanceof \Compile\Mir\NullConst) {
            return true;
        }
        if (!\in_array($n->kind, [Node::KIND_BITOP, Node::KIND_BITNOT, Node::KIND_ADD, Node::KIND_SUB, Node::KIND_MUL, Node::KIND_DIV, Node::KIND_NEG, Node::KIND_CONCAT, Node::KIND_ARRAY_LIT], true)) {
            return false;
        }
        foreach ($n->children() as $c) {
            if (!self::pureConstExpr($c)) {
                return false;
            }
        }
        return true;
    }

    /** Are all of `$args` {@see pureConstExpr}? @param Node[] $args */
    private static function pureConstArgs(array $args): bool
    {
        foreach ($args as $a) {
            if (!self::pureConstExpr($a)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Evaluate `$args` against `$fd`'s parameters from index `$skip` on; a by-ref parameter takes an
     * address ({@see refArg}) where the call site copies back (`$refOk`, a plain user call).
     * @param Node[] $args
     * @return int[]
     */
    private function argVals(FunctionDef $fd, int $skip, array $args, int $line = 0, bool $refOk = false): array
    {
        $passed = \count($args);
        $req = 0;
        $opt = false;
        foreach ($fd->params as $i => $p) {
            if ($i < $skip) {
                continue;
            }
            if ($p->default === null && !$p->variadic) {
                $req = $i - $skip + 1;
            } else {
                $opt = true;
            }
        }
        $short = $passed < $req;
        for ($i = \count($args) + $skip; $i < \count($fd->params) && !$short; $i++) {
            if ($fd->params[$i]->variadic) {
                // an omitted variadic pack: empty
                $args[] = new \Compile\Mir\ArrayLit([], $fd->params[$i]->type);
                continue;
            }
            // an omitted trailing argument: the parameter's constant default (a method / constructor call)
            $dv = $fd->params[$i]->default;
            if (!($dv instanceof \Compile\Mir\IntConst || $dv instanceof \Compile\Mir\BoolConst || $dv instanceof \Compile\Mir\NullConst
                || $dv instanceof \Compile\Mir\FloatConst || $dv instanceof \Compile\Mir\StringConst
                || ($dv instanceof \Compile\Mir\ArrayLit && $dv->elements === [])
                || ($dv instanceof \Compile\Mir\Call && $dv->args === [] && \in_array($dv->function, ['__mir_stdin', '__mir_stdout', '__mir_stderr'], true))
                // `$in = STDIN`: the cached stream resource (LowerPrelude::stdStreamNode)
                || ($dv instanceof \Compile\Mir\Call && $dv->function === '__mc_std_res') || ($dv !== null && self::pureConstExpr($dv))
                // `private readonly Z $z = new Z()`: the omitted argument is a fresh object, evaluated at the call and given back after it
                || ($dv instanceof \Compile\Mir\NewObj && self::pureConstArgs($dv->args)))) {
                break;
            }
            $args[] = $dv;
        }
        if (\count($args) + $skip !== \count($fd->params) && !$short) {
            $miss = $fd->params[\count($args) + $skip] ?? null;
            $this->reject('call ' . $fd->name . ' with ' . (string)\count($args) . ' args', $miss === null ? '' : 'default of $' . $miss->name . ': ' . ($miss->default === null ? 'none' : $miss->default->kind));
        }
        /** @var int[] $vals */
        $vals = [];
        /** @var \Closure[] $late */
        $late = [];
        $outer = $this->refRest;
        $this->refRest = [];
        foreach ($args as $i => $a) {
            $p = $fd->params[$i + $skip];
            if ($p->byRef) {
                if (!$refOk) {
                    $this->reject('by-ref argument to ' . $fd->name . ' (a call that does not copy back)', '');
                }
                $this->refRest = \array_slice($args, $i + 1);
                $vals[] = $this->refArg($p, $a, $fd, $i, $line);
                $this->refRest = [];
                if ($this->refLate !== null) {
                    $late[] = $this->refLate;
                    $this->refLate = null;
                }
                $this->refArgV[$vals[\count($vals) - 1]] = true;
                continue;
            }
            $pk = self::kind($p->type);
            if ($p->type->kind === Type::KIND_BOOL && (self::kind($a->type) === 'f' || (self::kind($a->type) === 's' && !$this->freshStr($a)))) {
                // a string / float at a `bool` parameter (`explode()`'s piece into `bool $ignoreErrors`): php's coercion
                $a = new \Compile\Mir\Cast('bool', $a, Type::bool_());
            }
            $ca = $this->peelArgCast($a, $pk);
            $cak = self::kind($ca->type);
            if ($pk === 'c' || ($cak === 'c' && $ca->kind !== Node::KIND_NULL_CONST)
                || (self::enumOf($ca->type) === null && self::enumOf($p->type) === null && (($pk === 'a' && \in_array($cak, ['i', 'f', 's', 'o'], true))
                    || ($pk === 'o' && \in_array($cak, ['i', 'f', 's', 'a'], true)) || (($pk === 'i' || $pk === 'f') && ($cak === 'a' || $cak === 'o'))
                    // a string at an int / float parameter (a cell receiver's other-class arm): php's coercion or TypeError at the boundary
                    || (($p->type->kind === Type::KIND_INT || $p->type->kind === Type::KIND_FLOAT) && $cak === 's' && $ca->kind !== Node::KIND_NULL_CONST)))) {
                // (a value php never coerces to the parameter's class — a scalar at an array parameter, a string at an
                // object one in a late-static `new static(…)` copy for a subclass whose constructor differs — a call the
                // front end proved cannot succeed: boxed, so the boundary raises php's TypeError when it runs)
                $vals[] = $this->cellArg($fd, $i + $skip, $ca, $line);
                continue;
            }
            if ($pk === 'a' && self::typedElems($p->type) && self::kind($a->type) === 'a' && self::cellsBelow($a->type, $p->type)) {
                // a cell-element array into a typed-element parameter (`string[]`): a converted +1 copy, given back after
                $v = $this->expr($a);
                $mark = \count($this->tmpV);
                if ($this->freshArr($a)) {
                    $this->pushTmp($v, 'a');
                }
                $this->claimCheck($fd, $i + $skip, $v);
                $this->truncTmp($mark);
                $pre = $this->fnDisplay($fd) . '(): Argument #' . (string)($i + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, false);
                $this->raiseUsed['TypeError'] = true;
                $t = $this->typedConv($v, $p->type, $this->lit($pre), $this->sfx(' given'));
                $this->checkExc($this->stmtLive);
                if ($this->freshArr($a)) {
                    $this->arrRelease($v);
                }
                $this->holdArg($t, 'a', $t);
                $vals[] = $t;
                continue;
            }
            if ($pk === 'a' && self::kind($a->type) === 'a' && self::cellElems($a->type) && self::enumArrayParam($p->type) !== null) {
                // a cell-element array into an enum-array parameter (ordinals): its elements must be cases, converted in a +1 copy given back after
                $en = self::enumArrayParam($p->type);
                $v = $this->expr($a);
                $mark = \count($this->tmpV);
                if ($this->freshArr($a)) {
                    $this->pushTmp($v, 'a');
                }
                $this->truncTmp($mark);
                $pre = $this->fnDisplay($fd) . '(): Argument #' . (string)($i + 1) . ' ($' . $p->name . ') must be of type ' . self::hintText($p->type, false);
                $this->raiseUsed['TypeError'] = true;
                $cid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
                $t = $this->call(ArrayRuntime::ENUM_ORDS, [$v, $this->kInt($cid), $this->lit($pre), $this->sfx(' given')], 'i');
                $this->checkExc($this->stmtLive);
                if ($this->freshArr($a)) {
                    $this->arrRelease($v);
                }
                $this->holdArg($t, 'a', $t);
                $vals[] = $t;
                continue;
            }
            if ($pk === 'a' && self::kind($a->type) === 'a' && self::cellElems($a->type) && $p->type->isArray() && $p->type->element !== null
                && !self::cellElems($p->type) && $p->type->element->kind !== Type::KIND_UNKNOWN
                // (the empty literal, a default `= []`, has no element to misread: it fits any element class)
                && !($a instanceof \Compile\Mir\ArrayLit && $a->elements === [])) {
                // a cell-element array into a parameter the front end narrowed to raw elements of a class TYPED cannot
                // convert into (`vec[vec[int]]`): reading cells as raw words would be garbage
                $this->reject('cell-element array ' . $a->type->toString() . ' into ' . $fd->name . '($' . $p->name . ': ' . $p->type->toString() . ')', $a->kind);
            }
            $aec = $pk === 'a' && self::kind($a->type) === 'a' && $p->type->isArray() ? self::enumCellsOf($a->type, $p->type) : null;
            if ($aec !== null) {
                // an enum array (ordinals under an INT hint) into a parameter of erased / cell elements (`array_values`):
                // the case singletons, a converted +1 copy given back after the call
                [$fn, $aen] = $aec;
                $this->usedEnums[$aen->name] = true;
                $v = $this->expr($a);
                if (!$this->freshArr($a)) {
                    $this->call(ArrayRuntime::RETAIN, [$v], '');
                }
                $t = $this->call($fn, [$v, $this->adrSym('nrt_enum_' . (string)$aen->classId)], 'a');
                $this->holdArg($t, 'a', $t);
                $vals[] = $t;
                continue;
            }
            if ($pk === 's' && self::kind($a->type) === 'o' && self::enumOf($a->type) === null && !$p->byRef) {
                // an object at a string parameter the front end narrowed after its coercion pass (`$a instanceof Parameter ?
                // $c->hasParameter($a)`): php's coercive `__toString`
                $cast = new \Compile\Mir\Cast('string', $a, Type::string_());
                $cast->line = $a->line;
                $a = $cast;
            }
            $v = $this->argFor($pk, $a);
            if (!$this->holdIfFresh($a, $v)) {
                $this->holdPropArg($a, $v);
            }
            $vals[] = $v;
        }
        foreach ($late as $take) {
            $take();
        }
        $this->refRest = $outer;
        if ($short) {
            // a required parameter not passed: php's ArgumentCountError once the passed arguments are evaluated; the
            // call after it never runs (its missing words are zeros)
            $at = $this->fd->file !== '' && $line > 0 ? ' in ' . $this->fd->file . ' on line ' . (string)$line : '';
            $this->raise('ArgumentCountError', $this->lit('Too few arguments to function ' . $this->fnDisplay($fd) . '(), ' . (string)$passed
                . ' passed' . $at . ' and ' . ($opt ? 'at least ' : 'exactly ') . (string)$req . ' expected'), false);
            $this->start($this->f->newBlock());
            for ($i = \count($vals) + $skip; $i < \count($fd->params); $i++) {
                $vals[] = self::kind($fd->params[$i]->type) === 'f' ? $this->fconst(0.0) : $this->kInt(0);
            }
        }
        return $vals;
    }

    /**
     * An enum array `$a` (one or two levels down) going where `$want` holds no enum at that level: the runtime that turns
     * its ordinals into the case singletons, and the enum. Null for anything else.
     * @return array{0: string, 1: \Compile\Mir\EnumDef}|null
     */
    private static function enumCellsOf(Type $a, Type $want): ?array
    {
        $el = $a->element;
        if ($el === null) {
            return null;
        }
        $en = self::enumOf($el);
        if ($en !== null) {
            return $want->element === null || self::enumOf($want->element) === null ? [ArrayRuntime::ENUM_CELLS, $en] : null;
        }
        if ($el->kind === Type::KIND_ARRAY && $el->element !== null && ($en = self::enumOf($el->element)) !== null) {
            $we = $want->element;
            return $we === null || !$we->isArray() || $we->element === null || self::enumOf($we->element) === null ? [ArrayRuntime::ENUM_CELLS2, $en] : null;
        }
        return null;
    }

    /** Does array type `$a` hold cells at a level where `$p` names a class (`array<string, vec[cell]>` into `array<string, bool[]>`)? */
    private static function cellsBelow(Type $a, Type $p): bool
    {
        if (!$a->isArray() || !$p->isArray() || $p->element === null || self::cellElems($p)) {
            return false;
        }
        return $a->element === null || self::cellElems($a) || self::cellsBelow($a->element, $p->element);
    }

    /** Give back a receiver {@see holdPropArg} retained. */
    private function releaseHeldRecv(int $r): void
    {
        if (isset($this->propHeld[$r])) {
            unset($this->propHeld[$r]);
            $this->objRelease($r);
        }
    }

    /** @var array<int, string> argument vregs {@see holdPropArg} retained, by value class */
    private array $propHeld = [];

    /**
     * An argument read off a property / static slot is retained for the call (php's argument copy): the callee,
     * or a later argument, may overwrite the slot while the value is in use.
     */
    private function holdPropArg(Node $a, int $v): void
    {
        $k = self::kind($a->type);
        $root = $a;
        while ($root instanceof \Compile\Mir\ArrayAccess_) {
            $root = $root->array;
        }
        if (($k !== 's' && $k !== 'a' && $k !== 'o') || !($root instanceof PropertyAccess_ || $root instanceof \Compile\Mir\StaticProp_)
            || self::enumOf($a->type) !== null) {
            return;
        }
        if ($a instanceof PropertyAccess_ && $this->own->hookFreshRead($a)) {
            return;
        }
        $this->retainFlavor($k === 's' ? 'str' : ($k === 'o' ? 'obj' : 'vec'), $v, $a);
        $this->pushTmp($v, $k);
        $this->propHeld[$v] = $k;
    }

    /** @var array<int, bool> address vregs {@see argVals} passed at by-ref params, skipped by {@see releaseArgs} */
    private array $refArgV = [];

    /**
     * Give back the fresh temps a call borrowed.
     * @param Node[] $args
     * @param int[] $vals
     */
    private function releaseArgs(array $args, array $vals): void
    {
        foreach ($args as $i => $a) {
            if (isset($this->refArgV[$vals[$i]])) {
                // a by-ref argument's word is an address: what it binds is the post-call write-back's ({@see refCheck})
                unset($this->refArgV[$vals[$i]]);
                continue;
            }
            if ($this->cellArgDone($vals[$i])) {
                continue;
            }
            $held = $this->propHeld[$vals[$i]] ?? '';
            if ($held !== '') {
                unset($this->propHeld[$vals[$i]]);
                $this->releaseFlavor($held === 's' ? 'str' : ($held === 'o' ? 'obj' : 'vec'), $vals[$i], '');
            } elseif (self::kind($a->type) === 's' && $this->freshStr($a)) {
                $this->release($vals[$i]);
            } elseif ($this->freshArr($a)) {
                $this->arrRelease($vals[$i]);
            } elseif ($this->freshObj($a)) {
                $this->objRelease($vals[$i]);
            }
        }
    }

    private function callee(string $fn): FunctionDef
    {
        $fd = $this->callees[$fn] ?? null;
        if ($fd === null) {
            $this->reject('call ' . $fn, '');
        }
        return $fd;
    }

    /** Result class of a call to `$fd`: '' for void / a constructor's unknown. */
    private static function retKind(FunctionDef $fd): string
    {
        if (RefPlan::retBox($fd)) {
            throw new \RuntimeException('native: ' . $fd->name . ': unsupported by-ref method return');
        }
        $k = self::kind($fd->returnType);
        return $k === 'c' ? '' : $k;
    }

    /** {@see retKind} of a method / static call, which takes a by-ref body's box ({@see refResult}). */
    private static function methodRetKind(FunctionDef $fd): string
    {
        return RefPlan::retBox($fd) ? 'i' : self::retKind($fd);
    }

    /** {@see methodRetKind}, an enum's ordinal told apart from an int (a cell site boxes the two differently). */
    private static function methodRetSig(FunctionDef $fd): string
    {
        $e = RefPlan::retBox($fd) ? null : self::enumOf($fd->returnType);
        return self::methodRetKind($fd) . ($e !== null ? $e->name : '');
    }

    private function resultVreg(string $rk): int
    {
        return $rk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
    }

    /**
     * `$recv->fn(args)` to one known body: `$this` first, then the args.
     * @param Node[] $args
     * @param array<string, \Compile\Mir\MemoryOp_> $live drops if the call throws out of the frame
     */
    private function callMethod(string $fn, int $recv, array $args, array $live = [], int $line = 0, bool $raw = false): int
    {
        $fa = $this->faTake();
        $fd = $this->callee($fn);
        $self = self::takesThis($fd);
        [$args, $over] = $this->faSplit($fd, $self ? 1 : 0, $args);
        [$args, $drop] = $this->surplusSplit($fd, $self ? 1 : 0, $args);
        $mark = \count($this->tmpV);
        $post = \count($this->postName);
        $top = $this->slotTop;
        $vals = $this->argVals($fd, $self ? 1 : 0, $args, $line, true);
        $this->dropSurplus($drop);
        $this->faPush($fd, $fa, $over);
        $d = $this->call(self::symbol($fn), $self ? \array_merge([$recv], $vals) : $vals, self::methodRetKind($fd) === 'f' ? 'f' : 'i');
        $this->refCheck($post, $top, $live);
        $this->truncTmp($mark);
        $this->releaseArgs($args, $vals);
        return $this->refResult($fd, $d, $raw);
    }

    /**
     * A by-ref method's box (`$raw`: `$r = &$o->m()` keeps it). In value context its value is taken; the
     * call node's type is the declared return type.
     */
    private function refResult(FunctionDef $fd, int $d, bool $raw): int
    {
        if (!RefPlan::retBox($fd) || $raw) {
            return $d;
        }
        return $this->derefResult(new \Compile\Mir\NullConst($fd->returnType), $d, $fd);
    }

    /**
     * `==` / `!=` / `<` ... between two typed objects: identical pointers short-circuit, else
     * {@see CellRuntime::OCMP} (property-wise, same class only).
     */
    private function objCmpValue(\Compile\Mir\Cmp $n, string $dst, int $t1, int $t2): int
    {
        $op = $n->op;
        if (!isset(self::CELL_CONDS[$op]) || self::kind($n->left->type) !== 'o' || self::kind($n->right->type) !== 'o') {
            $this->reject('cmp ' . $op, $n->left->type->toString() . ', ' . $n->right->type->toString());
        }
        $mode = $op === '==' || $op === '!=' || $op === '<>' ? ArrayRuntime::CMP_EQ : ArrayRuntime::CMP_ORDER;
        $mark = \count($this->tmpV);
        /** @var int[] $fresh */
        $fresh = [];
        $a = $this->expr($n->left);
        if ($this->freshObj($n->left)) {
            $this->pushTmp($a, 'o');
            $fresh[] = $a;
        }
        $b = $this->expr($n->right);
        if ($this->freshObj($n->right)) {
            $this->pushTmp($b, 'o');
            $fresh[] = $b;
        }
        $this->rt->needsOcmp = true;
        $this->raiseUsed['Error'] = true;
        $ident = $this->f->newBlock();
        $call = $this->f->newBlock();
        $join = $this->f->newBlock();
        $c = $this->f->newVreg();
        $this->emit(new LirOp('cbr', -1, [$a, $b], 0, false, '', 'eq', $ident->id, $call->id));
        $this->start($ident);
        $this->emit(new LirOp('const', $c, [], $mode === ArrayRuntime::CMP_EQ ? 1 : 0));
        $this->br($join);
        $this->start($call);
        foreach (self::mayBeNull($n->left) || self::mayBeNull($n->right) ? [$a, $b] : [] as $i => $side) {
            // a null `?C` against an object: php compares them as bools (null is smaller, never equal)
            $isNull = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$side], 0, true, '', 'eq', $isNull->id, $next->id));
            $this->start($isNull);
            $this->emit(new LirOp('const', $c, [], $mode === ArrayRuntime::CMP_EQ ? 0 : ($i === 0 ? -1 : 1)));
            $this->br($join);
            $this->start($next);
        }
        $oc = $this->call(CellRuntime::OCMP, [$a, $b, $this->kInt($mode)], 'i');
        // a cycle raises php's nesting Error
        $this->checkExc($this->stmtLive);
        $this->emit(new LirOp('mov', $c, [$oc]));
        $this->start($join);
        $this->truncTmp($mark);
        foreach ($fresh as $v) {
            $this->objRelease($v);
        }
        $res = $this->f->newVreg();
        if ($mode === ArrayRuntime::CMP_EQ) {
            $this->emit(new LirOp('cset', $res, [$c], 0, true, '', $op === '==' ? 'ne' : 'eq'));
        } else {
            $conds = ['<' => 'eq', '<=' => 'le', '>' => 'eq', '>=' => 'ls'];
            $imms = ['<' => -1, '<=' => 0, '>' => 1, '>=' => 1];
            $this->emit(new LirOp('cset', $res, [$c], $imms[$op], true, '', $conds[$op]));
        }
        return $this->branchOn($res, $dst, $t1, $t2);
    }

    /** `===` / `!==` (and `==` / `!=` against null) on objects: pointer identity. */
    private function objCmp(\Compile\Mir\Cmp $n, string $dst, int $t1, int $t2): int
    {
        $l = $n->left;
        $r = $n->right;
        if ($l->kind === Node::KIND_NULL_CONST) {
            $l = $n->right;
            $r = $n->left;
        }
        $nullR = $r->kind === Node::KIND_NULL_CONST;
        $op = $n->op;
        if (($op === '===' || $op === '!==') && ($r instanceof \Compile\Mir\BoolConst || $l instanceof \Compile\Mir\BoolConst)) {
            // an object is never `=== false` / `=== true` (`$m !== false` of a docblock-only `X|false` the front end typed `X`): the
            // operand is evaluated for its effects, the answer is a constant
            $o = $r instanceof \Compile\Mir\BoolConst ? $l : $r;
            if (self::kind($o->type) === 'o' && !$this->freshObj($o)) {
                if (!($o instanceof \Compile\Mir\LoadLocal)) {
                    $this->expr($o);
                }
                return $this->branchOn($this->kInt($op === '!==' ? 1 : 0), $dst, $t1, $t2);
            }
        }
        $eq = $op === '===' || ($op === '==' && $nullR);
        $ne = $op === '!==' || (($op === '!=' || $op === '<>') && $nullR);
        if (!$eq && !$ne && !$nullR && self::kind($l->type) === 'o' && self::kind($r->type) === 'o') {
            return $this->objCmpValue($n, $dst, $t1, $t2);
        }
        if ((!$eq && !$ne) || self::kind($l->type) !== 'o' || (!$nullR && self::kind($r->type) !== 'o')) {
            $this->reject('cmp ' . $op, $n->left->type->toString() . ', ' . $n->right->type->toString());
        }
        $cond = $eq ? 'eq' : 'ne';
        $mark = \count($this->tmpV);
        /** @var int[] $fresh */
        $fresh = [];
        /** @var int[] $srcs */
        $srcs = [];
        foreach ($nullR ? [$l] : [$l, $r] as $side) {
            $v = $this->expr($side);
            $srcs[] = $v;
            if ($this->freshObj($side)) {
                $this->pushTmp($v, 'o');
                $fresh[] = $v;
            }
        }
        if ($fresh !== []) {
            // a fresh operand (`$o->m(...) === $f`) is released once compared
            $res = $this->f->newVreg();
            $this->emit(new LirOp('cset', $res, $srcs, 0, $nullR, '', $cond));
            $this->truncTmp($mark);
            foreach ($fresh as $v) {
                $this->objRelease($v);
            }
            return $this->branchOn($res, $dst, $t1, $t2);
        }
        if ($dst === '') {
            $this->emit(new LirOp('cbr', -1, $srcs, 0, $nullR, '', $cond, $t1, $t2));
            return -1;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('cset', $d, $srcs, 0, $nullR, '', $cond));
        return $d;
    }

    private function ifaceRecv(Node $o): bool
    {
        return self::kind($o->type) === 'o' && $o->type->kind === Type::KIND_OBJ && $this->ct->isInterface(\ltrim($o->type->class ?? '', '\\'));
    }

    /** `$c` (an interface, or a parent) has no slot for the property: only its implementors / subclasses declare it. */
    private function propBelow(string $c, PropertyAccess_ $base): bool
    {
        return self::kind($base->object->type) === 'o'
            && ($this->ct->isInterface($c) || $this->ct->has($c) && $this->ct->classes[$c]->propertyOffset($base->property) < 0);
    }

    /** @return \Closure(string): string  receiver classes grouped by the array slot they declare for `$prop` ('no': none) */
    private function belowKey(string $prop): \Closure
    {
        return function (string $cls) use ($prop): string {
            $cd = $this->ct->classes[$cls];
            return $cd->propertyOffset($prop) < 0 || $cd->propertyWidth($prop) !== 8 || self::kind($this->plainType($cls, $prop)) !== 'a' ? 'no' : 'slot:' . (string)$cd->propertyOffset($prop) . (isset(Program::$tref[$cls . '::' . $prop]) ? ':' . $cls : '') . $this->armInit($cls, $prop);
        };
    }

    /**
     * An array property made unique for an element write (`$o->a[k] = v`): COW the slot's
     * buffer when shared and store it back; NULL stays NULL until the store mints it.
     */
    private function separatedProp(PropertyAccess_ $base): int
    {
        for ($ob = $base->object; $ob instanceof PropertyAccess_; $ob = $ob->object) {
            // `$a->b->xs[] = v`: the chain is re-read for the write-back, so it must be loads only
        }
        // (`$classes[$k]->map[$p] = v`: an element of a pure base under a pure key reads the same object twice)
        if (!($ob instanceof \Compile\Mir\LoadLocal || ($ob instanceof \Compile\Mir\ArrayAccess_ && self::pureRecv($ob->array) && self::pureArith($ob->index)
            && self::kind($ob->type) === 'o'))) {
            $this->reject('array property write through a computed object', $base->object->kind);
        }
        $c = $this->objClass($base->object);
        if ($this->propBelow($c, $base)) {
            // declared by subclasses only (`reset($assoc->cols)` over an abstract parent): the arm of each receiver class
            $prop = $base->property;
            $key = $this->belowKey($prop);
            return $this->cellObjSwitch($this->cellOf($base->object), 'i', $key, function (string $cls, Node $recv, int $cid) use ($key, $prop): int {
                if ($key($cls) === 'no') {
                    $this->raiseClassMsg($cid, 'Cannot access property ', '::$' . $prop);
                    return $this->kInt(0);
                }
                return $this->separatedProp(new PropertyAccess_($recv, $prop, $this->plainType($cls, $prop)));
            }, null, 'Attempt to modify property "' . $prop . '" on ');
        }
        $off = $this->plainOf($c, $base->property);
        $pt = $this->plainType($c, $base->property);
        if (self::kind($pt) !== 'a') {
            $this->rejectNode($base);
        }
        $o = $this->expr($base->object);
        $this->lazyInit($c, $base->property, $o, true);
        if (!$this->isBindable($c, $base->property)) {
            return $this->separatedSlot($o, $off);
        }
        return $this->slotArms($c, $base->property, $o, fn(): int => $this->separatedSlot($o, $off), function () use ($pt, $o, $off): int {
            $sa = $this->boundAddr($o, $off);
            $w = $this->cellMark($this->boxLoad($sa, 'c'));
            $old = $this->aluK('andi', $w, MemoryAbi::CELL_PAYLOAD_MASK);
            $cur = $this->f->newVreg();
            $this->emit(new LirOp('mov', $cur, [$old]));
            if (self::typedElems($pt)) {
                // a write through the reference left a cell-element buffer: the raw store below needs the declared class
                $p = $this->trefRead($pt, $w);
                $conv = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$p, $old], 0, false, '', 'eq', $go->id, $conv->id));
                $this->start($conv);
                $this->call(ArrayRuntime::RETAIN, [$p], '');
                $this->call(ArrayRuntime::RELEASE, [$old], '');
                $this->emit(new LirOp('mov', $cur, [$p]));
                $this->start($go);
            }
            $do = $this->f->newBlock();
            $end = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$cur], 0, true, '', 'eq', $end->id, $do->id));
            $this->start($do);
            $this->emit(new LirOp('call', $cur, [$cur], 0, false, ArrayRuntime::COW));
            $av = $this->boxPayload($cur, MemoryAbi::CELL_TAG_ARRAY);
            $this->boxStore($sa, $av, 'c');
            $this->start($end);
            return $cur;
        }, null, 'a');
    }

    /** {@see separatedProp} of the raw (or cell) slot at `$o + $off`. */
    private function separatedSlot(int $o, int $off): int
    {
        $cur = $this->ldw($o, $off);
        $do = $this->f->newBlock();
        $end = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$cur], 0, true, '', 'eq', $end->id, $do->id));
        $this->start($do);
        $this->emit(new LirOp('call', $cur, [$cur], 0, false, ArrayRuntime::COW));
        $this->emit(new LirOp('st', -1, [$cur, $o], $off));
        $this->start($end);
        return $cur;
    }

    /** Store the (possibly moved) buffer back into its property slot: a raw set, no count moves. */
    private function propWriteBack(PropertyAccess_ $base, int $a): void
    {
        $c = $this->objClass($base->object);
        if ($this->propBelow($c, $base)) {
            $prop = $base->property;
            $key = $this->belowKey($prop);
            $this->cellObjSwitch($this->cellOf($base->object), '', $key, function (string $cls, Node $recv, int $cid) use ($key, $prop, $a): int {
                if ($key($cls) === 'no') {
                    $this->raiseClassMsg($cid, 'Cannot access property ', '::$' . $prop);
                    return 0;
                }
                $this->propWriteBack(new PropertyAccess_($recv, $prop, $this->plainType($cls, $prop)), $a);
                return 0;
            }, null, 'Attempt to modify property "' . $prop . '" on ');
            return;
        }
        $o = $this->expr($base->object);
        $prop = $base->property;
        $off = $this->plainOf($c, $prop);
        $set = function () use ($c, $prop, $o, $off, $a): int {
            // (a cell slot, `?array $lines` / `mixed`: the array goes in boxed)
            $w = self::kind($this->slotType($c, $prop)) === 'c' ? $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY) : $a;
            $this->emit(new LirOp('st', -1, [$w, $o], $off));
            // an element write initializes an uninitialized typed array property (php: `$o->a[] = 1` before any store)
            $this->initMark($c, $prop, $o);
            return -1;
        };
        if (!$this->isBindable($c, $prop)) {
            $set();
            return;
        }
        $this->slotArms($c, $prop, $o, $set, function () use ($o, $off, $a): int {
            $av = $this->boxPayload($a, MemoryAbi::CELL_TAG_ARRAY);
            $this->boxStore($this->boundAddr($o, $off), $av, 'c');
            return -1;
        }, null, '');
    }

    /**
     * A ternary over rc values (`emitTernary` + `armRetainPostBox`): an owned conditional
     * ({@see \Compile\Mir\Ownership::condOwnedTemp}) is +1 on every arm — a fresh arm moves
     * in, a borrowed one is retained. A borrowed conditional is refused.
     */
    private function rcTernary(\Compile\Mir\Ternary $n, string $fk): int
    {
        $fl = $this->own->condFlavor($n->type);
        $borrowed = !$this->own->condOwnedTemp($n);
        if ($borrowed) {
            // a borrowed conditional: a borrowed arm (a local, a property, an element) is selected as it is, a fresh one is
            // held by the site ({@see ternArm})
            foreach ([$n->then ?? $n->cond, $n->else_] as $arm) {
                if ($arm instanceof \Compile\Mir\Throw_ || self::isNull($arm) || $this->ternFresh($arm, $fl)) {
                    continue;
                }
                if (!($arm instanceof \Compile\Mir\LoadLocal || $arm instanceof \Compile\Mir\PropertyAccess_
                    || $arm instanceof \Compile\Mir\StaticProp_ || $arm instanceof \Compile\Mir\ArrayAccess_)) {
                    $this->rejectNode($n);
                }
            }
        }
        if ($fk === 'a') {
            foreach ([$n->then, $n->else_] as $arm) {
                // an empty literal arm is the null buffer, whatever its element shape
                if ($arm !== null && $arm->type->isArray() && self::cellElems($arm->type) !== self::cellElems($n->type)
                    && (self::cellElems($arm->type) || self::enumElems($arm->type))
                    && !($arm instanceof \Compile\Mir\ArrayLit && $arm->elements === [])
                    && !($borrowed === false && self::cellElems($arm->type) && self::typedElems($n->type))
                    && self::enumArmOf($arm, $n->type) === null) {
                    // ponytail: a cell-element arm of a typed-element conditional needs the LLVM path's de-cellify
                    // rebuild; its raw words would be read as the other shape (a typed arm of a cell one is boxed: ternArm)
                    $this->reject('array arm of another element shape', $arm->type->toString() . ' in ' . $n->type->toString());
                }
            }
        }
        $d = $this->f->newVreg();
        $join = $this->f->newBlock();
        $elseB = $this->f->newBlock();
        if ($n->then === null && ($fk === 's' || $fk === 'a') && !($borrowed && $this->ternFresh($n->cond, $fl))) {
            // `$x ?: $y` over a string / array: php's truthiness of the one evaluation; a fresh falsy value is released
            $this->emit(new LirOp('mov', $d, [$this->argFor($fk, $n->cond)]));
            $tmp = '__elv' . (string)$this->kfN++;
            $this->localKind[$tmp] = $fk;
            $this->locals[$tmp] = $d;
            $hold = $this->f->newBlock();
            $falsy = $this->f->newBlock();
            $this->cond(new \Compile\Mir\LoadLocal($tmp, $n->cond->type), $hold, $falsy);
            $this->start($falsy);
            if ($this->armIsFresh($n->cond, $fl)) {
                $this->releaseKind($fk, $d);
            }
            $this->br($elseB);
            $this->start($hold);
            if (!$borrowed && !$this->armIsFresh($n->cond, $fl)) {
                $this->retainFlavor($fl, $d, $n);
            }
            $this->br($join);
        } elseif ($n->then === null) {
            if ($fk !== 'o' || ($borrowed && $this->ternFresh($n->cond, $fl))) {
                $this->rejectNode($n);
            }
            $this->emit(new LirOp('mov', $d, [$this->argFor($fk, $n->cond)]));
            $hold = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$d], 0, true, '', 'ne', $hold->id, $elseB->id));
            $this->start($hold);
            if (!$borrowed && !$this->armIsFresh($n->cond, $fl)) {
                $this->retainFlavor($fl, $d, $n);
            }
            $this->br($join);
        } else {
            $thenB = $this->f->newBlock();
            $this->cond($n->cond, $thenB, $elseB);
            $this->start($thenB);
            $this->ternArm($n->then, $fk, $fl, $d, $n->type, $borrowed);
            $this->br($join);
        }
        $this->start($elseB);
        $this->ternArm($n->else_, $fk, $fl, $d, $n->type, $borrowed);
        $this->start($join);
        return $d;
    }

    /** Does array type `$t` hold cell elements (erased or declared cell)? */
    private static function cellElems(Type $t): bool
    {
        $el = $t->element;
        return $el === null || $el->kind === Type::KIND_UNKNOWN || $el->kind === Type::KIND_CELL;
    }

    private function ternArm(Node $arm, string $fk, string $fl, int $d, ?Type $rt = null, bool $borrowed = false): void
    {
        if ($arm instanceof \Compile\Mir\Throw_) {
            // `$c ? $o : throw …`: the arm never completes; lowering goes on in a dead block
            $this->expr($arm);
            return;
        }
        if ($fk === 'a' && $rt !== null && ($en = self::enumArmOf($arm, $rt)) !== null) {
            // an enum array arm of a cell-element conditional (`$c ? E::cases() : F::cases()`): its ordinals converted to
            // the case singletons, a fresh copy (held by the site when the conditional is borrowed)
            $this->usedEnums[$en->name] = true;
            $v = $this->argFor('a', $arm);
            if (!$this->armIsFresh($arm, $fl)) {
                $this->call(ArrayRuntime::RETAIN, [$v], '');
            }
            $v = $this->call(ArrayRuntime::ENUM_CELLS, [$v, $this->adrSym('nrt_enum_' . (string)$en->classId)], 'a');
            if ($borrowed) {
                $this->holdFrameResult($this->boxPayload($v, MemoryAbi::CELL_TAG_ARRAY));
            }
            $this->emit(new LirOp('mov', $d, [$v]));
            return;
        }
        if ($borrowed && $fk === 'a' && $rt !== null && $rt->isArray() && self::cellElems($rt) && $arm->type->isArray() && !self::cellElems($arm->type)) {
            // a typed-element array arm of a borrowed cell-element conditional (`$p ?: $last`): a boxed copy
            // ({@see ArrayRuntime::CELLIFY} consumes the +1), held by the site as the enum arm's is
            $v = $this->argFor('a', $arm);
            if (!$this->armIsFresh($arm, $fl)) {
                $this->call(ArrayRuntime::RETAIN, [$v], '');
            }
            $v = $this->call(ArrayRuntime::CELLIFY, [$v], 'a');
            $this->holdFrameResult($this->boxPayload($v, MemoryAbi::CELL_TAG_ARRAY));
            $this->emit(new LirOp('mov', $d, [$v]));
            return;
        }
        $v = $this->argFor($fk, $arm);
        if (!$borrowed && !$this->armIsFresh($arm, $fl)) {
            $this->retainFlavor($fl, $v, $arm);
        }
        if ($borrowed && $this->ternFresh($arm, $fl)) {
            // a fresh arm of a borrowed conditional: the site holds its +1 (released when it runs again or at return)
            $tag = ['a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ, 's' => MemoryAbi::CELL_TAG_PTR][$fk] ?? -1;
            if ($tag < 0) {
                $this->rejectNode($arm);
            }
            $this->holdFrameResult($this->boxPayload($v, $tag));
        }
        if ($rt !== null && $fk === 'a' && $rt->isArray() && self::cellElems($rt) && $arm->type->isArray() && !self::cellElems($arm->type)) {
            // a typed-element arm of a cell-element conditional: its +1 becomes a boxed copy
            $v = $this->call(ArrayRuntime::CELLIFY, [$v], 'a');
        } elseif ($rt !== null && $fk === 'a' && !$borrowed && self::typedElems($rt) && self::cellsBelow($arm->type, $rt)
            && !($arm instanceof \Compile\Mir\ArrayLit && $arm->elements === [])) {
            // a cell-element arm of a typed-element conditional (an untyped producer): converted, its +1 given back
            $this->raiseUsed['TypeError'] = true;
            $t = $this->typedConv($v, $rt, $this->lit('Return value must be of type ' . $rt->toString() . ', '), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            $this->arrRelease($v);
            $v = $t;
        }
        $this->emit(new LirOp('mov', $d, [$v]));
    }

    /** The enum of a one-level enum array arm `$arm` of a cell-element array conditional typed `$rt`, else null. */
    private static function enumArmOf(Node $arm, Type $rt): ?\Compile\Mir\EnumDef
    {
        if (!$rt->isArray() || !self::cellElems($rt) || !$arm->type->isArray() || $arm->type->element === null) {
            return null;
        }
        return self::enumOf($arm->type->element);
    }

    /** A fresh (+1) arm of a conditional, a closure literal too; never null. */
    private function ternFresh(Node $arm, string $fl): bool
    {
        return !self::isNull($arm) && $arm->type->kind !== Type::KIND_NULL && ($arm instanceof \Compile\Mir\Closure_ || $this->armIsFresh($arm, $fl));
    }

    /** `armIsFresh`: an arm that already hands over a +1 (literal, producer, user call, owned conditional). */
    private function armIsFresh(Node $arm, string $flavor): bool
    {
        if ($arm->type->kind === Type::KIND_NULL) {
            return true;
        }
        $k = $arm->kind;
        if ($k === Node::KIND_STRING_CONST || $k === Node::KIND_CONCAT || $k === Node::KIND_ARRAY_LIT
            || $k === Node::KIND_NEW_OBJ || $k === Node::KIND_CLONE || $k === Node::KIND_METHOD_CALL || $k === Node::KIND_STATIC_CALL
            || \Compile\Mir\BitOp::mintsFresh($arm)) {
            return true;
        }
        if ($arm instanceof \Compile\Mir\Call) {
            return $flavor === 'str' || isset($this->callees[$arm->function]) || $this->own->classifyTemp($arm) > 0;
        }
        if ($k === Node::KIND_CAST && $arm->type->kind === Type::KIND_STRING) {
            return $this->freshStr($arm);
        }
        if ($k === Node::KIND_ADD && $arm->type->isArray()) {
            // `$p + $a`: the union is a fresh +1 array ({@see arrayUnion})
            return true;
        }
        if ($k === Node::KIND_CAST && $arm->type->isArray()) {
            // `(array)$o`: a fresh view
            return $this->freshArr($arm);
        }
        return $this->own->condOwnedTemp($arm);
    }

    // ── nodes ─────────────────────────────────────────────────────────

    /** `new C(args)`: block + header, the class's declared defaults, the resolved constructor. */
    private function newObj(NewObj $n): int
    {
        $c = $n->class;
        if (NativeLib::$building && $this->ct->has($c)) {
            return $this->importNew($n);
        }
        if (!$this->ct->has($c)) {
            // a class this program does not have (prelude code behind a feature the program never enables: the lazy
            // ghosts' WeakMap): php's Error at the site, as an undeclared class is; an interface / enum: php's own Error
            $kind = $this->ct->isInterface($c) ? 'interface' : (self::enumOf(Type::obj($c)) !== null ? 'enum' : '');
            $this->raiseText($kind !== '' ? 'Cannot instantiate ' . $kind . ' ' . \ltrim($c, '\\') : 'Class "' . \ltrim($c, '\\') . '" not found');
            return $this->kInt(0);
        }
        $cd = $this->ct->classes[$c];
        if ($cd->isAbstract && !$cd->isStruct && !$cd->isExternClass) {
            // php's Error (a constructor-less allocation by name reaches it: newInstanceWithoutConstructor, unserialize)
            $this->raiseText('Cannot instantiate abstract class ' . \ltrim($cd->display(), '\\'));
            return $this->kInt(0);
        }
        if ($cd->isStruct || $cd->isExternClass) {
            $this->reject('new ' . $c, '');
        }
        foreach ($cd->propertyNames as $prop) {
            $this->checkSlot($c, $prop);
        }
        $this->usedClasses[$c] = true;
        if ($this->enumHandles && isset($this->callees[$c . '____mc_defaults'])) {
            // php evaluates the enum cases of the defaults before it allocates the object
            /** @var Node[] $st */
            $st = [$this->callees[$c . '____mc_defaults']->body];
            while ($st !== []) {
                $x = \array_pop($st);
                $this->enumTouch($x);
                foreach ($x->children() as $ch) {
                    $st[] = $ch;
                }
            }
        }
        $size = $cd->instanceSize();
        $new = ObjectRuntime::newSym($size);
        $desc = $this->adrSym($this->ct->descSym($c));
        $p = $this->call($new, $new === ObjectRuntime::NEW ? [$this->kInt($size), $desc] : [$desc], 'i');
        $dtor = $this->ct->resolve($c, '__destruct') !== '';
        if ($dtor) {
            $this->call(ObjectRuntime::DTOR_REG, [$p], '');
        }
        foreach ($cd->propertyNames as $prop) {
            if (!$this->isBindable($c, $prop) && self::kind($this->slotType($c, $prop)) === 'c') {
                // an untyped / mixed slot starts as the null cell (the pool hands out zeroed words: float 0.0)
                $this->emit(new LirOp('st', -1, [$this->cellConst(MemoryAbi::CELL_NULL), $p], $cd->propertyOffset($prop)));
            }
        }
        $mark = \count($this->tmpV);
        $this->pushTmp($p, $dtor ? 'n' : 'o');
        if (isset($this->callees[$c . '____mc_defaults'])) {
            $this->call(self::symbol($c . '____mc_defaults'), [$p], '');
            $this->checkExc($n->ownLive);
        }
        $ctor = $n->bare ? '' : $this->ct->methodFn($c, '__construct');
        if ($ctor !== '' && self::hasSpread($n->args)) {
            // `new C(...$xs)`: the constructor through its thunk, the arguments bound at run time ({@see spreadMethod})
            $tmp = '__nsp' . (string)$this->kfN++;
            $this->localKind[$tmp] = 'o';
            $this->locals[$tmp] = $p;
            $this->spreadMethod(new \Compile\Mir\LoadLocal($tmp, Type::obj($c)), '__construct', $n->args, Type::void(), $n->line, $n->ownLive);
        } elseif ($ctor !== '') {
            $this->faArgc = $n->srcArgc;
            $this->callMethod($ctor, $p, $n->args, $n->ownLive, $n->line);
        } else {
            // no constructor: php evaluates the arguments and drops them
            foreach ($n->args as $a) {
                // (a spread's operand too: nothing binds its elements)
                $this->stmt($a instanceof \Compile\Mir\Spread_ ? $a->operand : $a);
            }
        }
        $this->truncTmp($mark);
        if ($this->ct->isA($c, 'Throwable')) {
            $this->captureSite($c, $p);
        }
        return $p;
    }

    /** The written argument count the next call site pushes ({@see faPush}); taken (and reset) before its arguments. */
    private int $faArgc = -1;

    private function faTake(): int
    {
        $s = $this->faArgc;
        $this->faArgc = -1;
        return $s;
    }

    /**
     * `$args` split for func-args callee `$fd` (`$skip` leading parameters the list does not carry): the arguments
     * its parameters bind, and the surplus php passes on for func_get_args() to read.
     * @param Node[] $args
     * @return array{0: Node[], 1: Node[]}
     */
    private function faSplit(FunctionDef $fd, int $skip, array $args): array
    {
        $n = \count($fd->params) - $skip;
        if (!$fd->usesFuncArgs || \count($args) <= $n || ($fd->params !== [] && $fd->params[\count($fd->params) - 1]->variadic) || self::hasSpread($args)) {
            return [$args, []];
        }
        return [\array_slice($args, 0, \max(0, $n)), \array_slice($args, \max(0, $n))];
    }

    /**
     * Arguments as written (an invoke of an object, an erased receiver's site) for a variadic `$fd`: the trailing ones
     * become the pack the body reads. Unchanged for a non-variadic body, a spread, or too few to reach the pack.
     * @param Node[] $args
     * @return Node[]
     */
    private function packRaw(FunctionDef $fd, int $skip, array $args): array
    {
        $np = \count($fd->params) - $skip;
        if ($np < 1 || !$fd->params[\count($fd->params) - 1]->variadic || $fd->params[\count($fd->params) - 1]->byRef
            || self::hasSpread($args) || \count($args) < $np - 1) {
            return $args;
        }
        $vp = $fd->params[\count($fd->params) - 1];
        $pt = $vp->type->isArray() && $vp->type->element !== null && self::kind($vp->type->element) !== '' ? $vp->type : Type::vec(Type::cell());
        $el = $pt->element ?? Type::cell();
        foreach (\array_slice($args, $np - 1) as $a) {
            if (self::kind($a->type) !== self::kind($el) || (self::kind($el) === 'o' && $a->type->class !== $el->class)) {
                // a value of another type: a pack of cells, each checked and converted by the argument conversion
                $pt = Type::vec(Type::cell());
            }
        }
        $cells = self::kind($pt->element ?? Type::cell()) === 'c';
        /** @var \Compile\Mir\ArrayElement_[] $els */
        $els = [];
        foreach (\array_slice($args, $np - 1) as $a) {
            $els[] = new \Compile\Mir\ArrayElement_(null, $cells && self::kind($a->type) !== 'c' ? new \Compile\Mir\Box_($a, Type::cell()) : $a);
        }
        return \array_merge(\array_slice($args, 0, $np - 1), [new \Compile\Mir\ArrayLit($els, $pt)]);
    }

    /**
     * The arguments of `$n` as target `$fd` takes them: the front end packed them against one variadic signature
     * ({@see MethodCall_::$packedFixed}) or left them as written, and a target of another class may be variadic from another
     * position, or not at all.
     * @return Node[]
     */
    private function boundArgs(FunctionDef $fd, int $skip, MethodCall_ $n): array
    {
        $np = \count($fd->params) - $skip;
        $variadic = $np > 0 && $fd->params[\count($fd->params) - 1]->variadic;
        $args = $n->args;
        if ($n->packedFixed >= 0) {
            // omitted fixed parameters are filled, so the pack is always the last of `np`
            if ($variadic && \count($args) === $np) {
                return $args;
            }
            $args = [];
            foreach (self::callArgElements($n) as $e) {
                if ($e->key !== null || $e->value->kind === Node::KIND_SPREAD) {
                    return $n->args;
                }
                $args[] = $e->value;
            }
        } elseif (!$n->argsUnbound) {
            if ($n->srcArgc < 0) {
                // built by the backend for this very target
                return $args;
            }
            // as written, plus the defaults of the non-variadic signature the site is typed with: not this target's
            while ($variadic && \count($args) > $n->srcArgc) {
                $z = $args[\count($args) - 1];
                if (!self::pureConstExpr($z) && !($z instanceof \Compile\Mir\ArrayLit && $z->elements === [])) {
                    break;   // a spread's element, not a default
                }
                \array_pop($args);
            }
        }
        return $this->packRaw($fd, $skip, $args);
    }

    /**
     * `$args` past `$fd`'s parameters when nothing reads them (no func-args, no variadic): php evaluates such an
     * argument and drops it. A literal or a local needs no evaluation and is left out of the surplus.
     * @param Node[] $args
     * @return array{0: Node[], 1: Node[]}
     */
    private function surplusSplit(FunctionDef $fd, int $skip, array $args): array
    {
        $n = \count($fd->params) - $skip;
        if ($fd->usesFuncArgs || \count($args) <= $n || ($fd->params !== [] && $fd->params[\count($fd->params) - 1]->variadic) || self::hasSpread($args)) {
            return [$args, []];
        }
        $drop = [];
        foreach (\array_slice($args, \max(0, $n)) as $a) {
            if (!($a instanceof \Compile\Mir\LoadLocal || $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\StringConst
                || $a instanceof \Compile\Mir\FloatConst || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\NullConst)) {
                $drop[] = $a;
            }
        }
        return [\array_slice($args, 0, \max(0, $n)), $drop];
    }

    /**
     * Evaluate surplus arguments ({@see surplusSplit}) after the bound ones, and drop them.
     * @param Node[] $drop
     */
    private function dropSurplus(array $drop): void
    {
        if ($drop === []) {
            return;
        }
        /** @var \Compile\Mir\ArrayElement_[] $els */
        $els = [];
        foreach ($drop as $a) {
            $els[] = new \Compile\Mir\ArrayElement_(null, $a);
        }
        $this->arrRelease($this->expr(new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))));
    }

    /**
     * The func-args channel (the LLVM path's `EmitLlvm::faPush`): right before a call to `$fd`, the surplus
     * arguments as a fresh vec of cells into `nrt_fa_argx`, then the written count into `nrt_fa_argc`; the callee's
     * prologue takes both (`__mir_fa_take` / `__mir_fa_takex`). Nothing runs between the stores and the call, so one
     * word each suffices. A site that pushes nothing leaves -1: the callee answers its declared count.
     * @param Node[] $over
     */
    private function faPush(FunctionDef $fd, int $srcArgc, array $over, bool $armed = false): void
    {
        if ($srcArgc < 0 || !($fd->usesFuncArgs || $armed) || isset(self::$thunks[$this->fd->name])
            || ($this->fd->usesFuncArgs && \str_ends_with($this->fd->name, '$erased'))) {
            // a thunk pushed the run-time count itself (`__nat_fa_push`); a reified erased thunk leaves its caller's
            // (MirFixups::erasedFuncArgs)
            return;
        }
        $this->faData();
        if ($over !== []) {
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($over as $a) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            $v = $this->expr(new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell())));
            $this->emit(new LirOp('st', -1, [$v, $this->adrSym(self::FA_ARGX)], 0));
        }
        $this->emit(new LirOp('st', -1, [$this->kInt($srcArgc), $this->adrSym(self::FA_ARGC)], 0));
    }

    /**
     * A first-class-callable shim (`$o->m(...)`) whose target reads func-args: armed like a func-args callee, the
     * count passes the hop untouched (the shim's own call pushes nothing) and the target's prologue takes it.
     */
    private function fccArmed(FunctionDef $fd): bool
    {
        if ($fd->fccTarget === '' || $fd->usesFuncArgs) {
            return false;
        }
        $suffix = '__' . \strtolower($fd->fccTarget);
        foreach ($this->callees as $name => $t) {
            if ($t->usesFuncArgs && \str_ends_with(\strtolower((string)$name), $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** After a call to an armed shim: a count its target did not take is no other frame's. */
    private function faClear(): void
    {
        $this->emit(new LirOp('st', -1, [$this->kInt(-1), $this->adrSym(self::FA_ARGC)], 0));
    }

    /**
     * In a dispatch arm ({@see dispatch}) of reader `$tfd` whose list is shorter than the longest (`$fdA`): the
     * channel gets the arguments past its parameters, the ones `$vals` bound for the longer targets (boxed) and then
     * `$ov` (the arguments past every list, borrowed), and the written count `$fa`.
     * @param int[] $vals
     */
    private function faArmPush(FunctionDef $tfd, FunctionDef $fdA, int $skip, array $vals, int $ov, int $fa): void
    {
        $this->faData();
        $x = $this->f->newVreg();
        $this->emit(new LirOp('const', $x, [], 0));
        for ($j = \count($tfd->params) - $skip; $j < \count($vals); $j++) {
            $t = $fdA->params[$j + $skip]->type;
            $b = $fdA->params[$j + $skip]->byRef ? null : $this->boxTyped($vals[$j], $t);
            if ($b === null) {
                $this->reject('dispatch with arguments past a reader\'s parameters (' . $t->toString() . ')', '');
            }
            $this->cellRetain($b[0]);
            $this->emit(new LirOp('mov', $x, [$this->call(ArrayRuntime::APPEND, [$x, $b[0]], 'i')]));
        }
        $all = $this->call(ArrayRuntime::SPREAD_C, [$x, $ov], 'i');
        $this->arrRelease($x);
        $this->emit(new LirOp('st', -1, [$all, $this->adrSym(self::FA_ARGX)], 0));
        $this->emit(new LirOp('st', -1, [$this->kInt($fa), $this->adrSym(self::FA_ARGC)], 0));
    }

    private const FA_ARGC = 'nrt_fa_argc';
    private const FA_ARGX = 'nrt_fa_argx';

    /** After a dispatch some of whose targets do not read the channel: a surplus vec left is given back, the count cleared. */
    private function faDrop(): void
    {
        $a = $this->adrSym(self::FA_ARGX);
        $x = $this->ldw($a, 0);
        $rel = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$x], 0, true, '', 'ne', $rel->id, $join->id));
        $this->start($rel);
        $this->emit(new LirOp('st', -1, [$this->kInt(0), $a], 0));
        $this->arrRelease($x);
        $this->start($join);
        $this->faClear();
    }

    private function faData(): void
    {
        $this->rwData[self::FA_ARGC] ??= \pack('q', -1);
        $this->rwData[self::FA_ARGX] ??= \pack('P', 0);
    }

    /** `__mir_fa_take(declared)` → the pushed count (the slot reset to -1), else `declared`; `__mir_fa_takex()` → the surplus vec (0 = none), taken. */
    private function faBuiltin(\Compile\Mir\Call $n): int
    {
        $this->faData();
        if ($n->function === '__mir_fa_takex') {
            $a = $this->adrSym(self::FA_ARGX);
            $x = $this->ldw($a, 0);
            $this->emit(new LirOp('st', -1, [$this->kInt(0), $a], 0));
            return $x;
        }
        $a = $this->adrSym(self::FA_ARGC);
        $d = $this->f->newVreg();
        $this->emit(new LirOp('mov', $d, [$this->ldw($a, 0)]));
        $this->emit(new LirOp('st', -1, [$this->kInt(-1), $a], 0));
        $neg = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$d], 0, true, '', 'lt', $neg->id, $join->id));
        $this->start($neg);
        $this->emit(new LirOp('mov', $d, [$this->expr($n->args[0])]));
        $this->start($join);
        return $d;
    }

    private function adrSym(string $sym): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], 0, false, $sym));
        return $d;
    }

    /** The flavor a class's drop releases `$prop` with: the slot's declared type ({@see \Compile\Mir\Ownership::releaseFlavor}). */
    private function dropFlavorOf(string $c, string $prop): string
    {
        $fl = $this->own->releaseFlavor($this->slotType($c, $prop));
        if ($fl !== '' && $fl !== 'str' && $fl !== 'obj' && $fl !== 'cell' && !\str_starts_with($fl, 'vec') && !\str_starts_with($fl, 'assoc')) {
            $this->reject('property drop ' . $fl . ' of ' . $c . '::$' . $prop, '');
        }
        return $fl;
    }

    /**
     * php's Error for a member access on null (a read warns in php; Manticore throws). `$this` and a fresh object
     * are never null; the front end types `?C` as `C`, so every other receiver is tested.
     */
    private function nullGuard(Node $obj, int $o, string $msg): void
    {
        if (!self::mayBeNull($obj)) {
            return;
        }
        $this->raiseIf('eq', $o, 0, true, 'Error', $msg);
    }

    /** Can object operand `$obj` be null at run time (the front end types `?C` as `C`)? */
    private static function mayBeNull(Node $obj): bool
    {
        return !(($obj instanceof \Compile\Mir\LoadLocal && $obj->name === 'this') || $obj instanceof NewObj || $obj instanceof \Compile\Mir\Clone_
            || self::kind($obj->type) !== 'o');
    }

    /** `$o->p` read: a BORROW of the slot's word (a fresh scalar-yielding base is released after). */
    private function propertyAccess(PropertyAccess_ $n): int
    {
        $oc = $n->object->type->kind === Type::KIND_OBJ ? \ltrim((string)$n->object->type->class, '\\') : '';
        if ($oc !== '' && $oc !== 'Ffi\\Ptr' && !$this->ct->has($oc) && !$this->ct->isInterface($oc) && self::enumOf($n->object->type) === null) {
            // an object of a class nothing declares (`$r instanceof CliRequest && $r->command` of an uninstalled
            // symfony/console): no such object exists, the read never runs; what it would meet is php's Error
            $this->raise('Error', $this->lit('Class "' . $oc . '" not found'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($k === 'f' ? $this->asF(new \Compile\Mir\FloatConst(0.0, Type::float_())) : $this->kInt(0));
        }
        if ($n->property === 'address' && $n->object->type->kind === Type::KIND_OBJ && $n->object->type->class === 'Ffi\\Ptr' && !$this->ct->has('Ffi\\Ptr')) {
            // `$p->address`: the pointer word itself
            return $this->expr($n->object);
        }
        if (isset(MirFixups::$quietReads[\spl_object_id($n)]) && !$this->quietProp) {
            // the end of a nullsafe chain under `??` ({@see MirFixups::quietNullsafe})
            $this->quietProp = true;
            try {
                return $this->propertyAccess($n);
            } finally {
                $this->quietProp = false;
            }
        }
        $td = $n->object->type->typeDefClass();
        if ($td !== null && isset($this->typeDefs[$td]) && $n->property === $this->typeDefs[$td]->typeDefProp) {
            // `$email->address` on a `#[TypeDef]`: the value is the property
            return $this->exprOf($n->object);
        }
        if ($this->openProp($n->object, $n->property) || (ClassTable::$open && $this->freshObj($n->object))) {
            return $this->importProp($n);
        }
        if (self::kind($n->object->type) === 'c') {
            return $this->cellPropRead($n);
        }
        if ($this->reboundThis($n->object)) {
            return $this->reboundRead($n);
        }
        if (self::scalarRecv($n->object)) {
            return $this->scalarRecvError($n->object, 'Attempt to read property "' . $n->property . '" on ', $n->type);
        }
        $e = self::enumOf($n->object->type);
        if ($e !== null) {
            return $this->enumProp($e, $n->object, $n->property);
        }
        if ($this->polyProp($n->object->type, $n->property, '__get')) {
            return $this->polyPropRead($n);
        }
        $mg = $this->magicFn($n->object->type, $n->property, '__get');
        if ($mg !== '') {
            return $this->magicGet($n, $mg);
        }
        $hg = $this->hookFn($n->object->type, $n->property, 'get');
        if ($hg !== '') {
            return $this->magicGet($n, $hg, false);
        }
        if ($this->bagProp($n->object->type, $n->property)) {
            return $this->bagRead($n);
        }
        $c = $this->objClass($n->object);
        if ($this->memberDenied($c, $n->property, false) !== '' && $this->ct->methodFn($c, '__get') !== '') {
            // php reads an inaccessible property through `__get`
            return $this->magicGet($n, $this->ct->methodFn($c, '__get'));
        }
        $vg = $this->closureVisGuard($n->object, $c, $n->property, false, self::kind($n->type));
        if ($vg >= 0) {
            return $vg;
        }
        $off = $this->plainOf($c, $n->property);
        // (a bindable slot's arms each read their own representation and answer in the node's class)
        $bound = $this->isBindable($c, $n->property);
        $pk = self::kind($bound ? $n->type : $this->slotType($c, $n->property));
        $nk = self::kind($n->type);
        // (a `mixed` slot the front end narrowed, `$b->v instanceof A` then `$b->v->n`: the cell, read in the claimed class)
        $tref = $pk === 'c' && $nk !== 'c' && (isset(Program::$tref[$c . '::' . $n->property])
            || ($nk === 'o' && $n->type->kind === Type::KIND_OBJ) || $nk === 's' || ($nk === 'a' && self::cellElems($n->type)));
        if (self::kind($n->type) !== $pk && !$tref) {
            $this->rejectNode($n);
        }
        $o = $this->expr($n->object);
        $dq = -1;
        if ($this->quietProp && ($pk === 's' || $pk === 'c' || $pk === 'o') && self::mayBeNull($n->object)) {
            // the left of `??`: a null receiver reads as null
            $dq = $this->f->newVreg();
            $this->emit(new LirOp('mov', $dq, [$pk === 's' ? $this->nullStr() : ($pk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0))]));
            if ($pk === 'c') {
                $this->cellMark($dq);
            }
            $nz = $this->f->newBlock();
            $qj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $qj->id, $nz->id));
            $this->start($nz);
            $d = $bound ? $this->boundRead($n, $c, $off, $o) : $this->propertyRead($n, $c, $off, $pk, $o, $tref);
            $this->emit(new LirOp('mov', $dq, [$d]));
            $this->start($qj);
            return $dq;
        }
        $this->nullGuard($n->object, $o, 'Attempt to read property "' . $n->property . '" on null');
        return $bound ? $this->boundRead($n, $c, $off, $o) : $this->propertyRead($n, $c, $off, $pk, $o, $tref);
    }

    /** {@see propertyRead} of a bindable slot: raw, or through its box; a raw value a cell node asks for is boxed. */
    private function boundRead(PropertyAccess_ $n, string $c, int $off, int $o): int
    {
        $want = self::kind($n->type);
        return $this->readArms($c, $n->property, $o, function () use ($n, $c, $off, $o, $want): int {
            $pt = $this->rawType($c, $n->property);
            $pk = self::kind($pt);
            if ($want !== $pk && $want !== 'c') {
                $this->rejectNode($n);
            }
            $d = $this->propertyRead($n, $c, $off, $pk, $o);
            if ($want === $pk) {
                return $d;
            }
            $bx = $this->boxTyped($d, $pt) ?? $this->rejectNode($n);
            if ($pk === 'i') {
                // an int past 48 bits boxes into an allocation of its own
                $this->holdCellResult($bx[0]);
            }
            return $bx[0];
        }, fn(): int => $this->propertyRead($n, $c, $off, 'c', $o, $want !== 'c'), $this->freshObj($n->object), $want);
    }

    /** The slot read of {@see propertyAccess} on non-null receiver `$o`. */
    private function propertyRead(PropertyAccess_ $n, string $c, int $off, string $pk, int $o, bool $tref = false): int
    {
        $fresh = $this->freshObj($n->object);
        $bt = $this->slotType($c, $n->property);
        $held = false;
        if ($fresh && $pk !== 'i' && $pk !== 'f' && ($tref || self::kind($bt) !== $pk || self::enumOf($bt) !== null)) {
            // `f()->p` of a value the slot type cannot box: the site holds the temp (released when it runs again or at
            // return), so the slot read stays a borrow. Only when no class it can be has a destructor: php runs that at once
            foreach ($this->ct->concreteOf($n->object->type) ?? [$c] as $k) {
                if (!$this->ct->has($k) || $this->ct->methodFn($k, '__destruct') !== '') {
                    $this->reject('property read off a fresh object temp', '');
                }
            }
            $this->holdCellResult($this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ));
            $held = true;
        }
        $this->initCheck($c, $n->property, $o, $fresh && !$held);
        if ($pk === 'f') {
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('ldf', $d, [$o], $off));
        } elseif ($tref) {
            $d = $this->trefRead($n->type, $this->cellElemRead($this->ldw($o, $off)));
        } elseif ($pk === 'c') {
            $d = $this->cellElemRead($this->ldw($o, $off));
        } else {
            $d = $this->ldw($o, $off);
        }
        if ($fresh && !$held && $pk !== 'i' && $pk !== 'f') {
            // `f()->p`: the value outlives the temp object for the statement (a +1 held to its end, php's temporary)
            $bx = $this->boxTyped($d, $bt);
            if ($bx === null) {
                $this->reject('property read off a fresh object temp', $bt->toString());
            }
            $this->cellRetain($bx[0]);
            $this->holdCellResult($bx[0]);
        }
        if ($fresh && !$held) {
            $this->objRelease($o);
        }
        return $d;
    }

    /**
     * `$o->p = v` (`emitStoreProperty`): the value's co-owner retain, load the old word, store,
     * then release the old word (php's order: a destructor already sees the new value).
     */
    private function storeProperty(StoreProperty $n): int
    {
        if ($this->openProp($n->object, $n->property)) {
            return $this->importPropStore($n);
        }
        if (self::kind($n->object->type) === 'c') {
            return $this->cellPropStore($n);
        }
        if ($this->reboundThis($n->object)) {
            $this->anyVis = true;
            $r = $this->cellPropStore($n);
            $this->anyVis = false;
            return $r;
        }
        if (self::scalarRecv($n->object)) {
            return $this->scalarRecvError($n->object, 'Attempt to assign property "' . $n->property . '" on ', $n->type);
        }
        $sen = self::enumOf($n->object->type);
        if ($sen !== null && !$this->freshObj($n->object)) {
            // an enum case is immutable: its `name` / `value` are readonly, nothing else can be created (php's Error)
            $ro = $n->property === 'name' || ($n->property === 'value' && $sen->backing !== '');
            $this->raiseText(($ro ? 'Cannot modify readonly property ' : 'Cannot create dynamic property ') . \ltrim($sen->name, '\\') . '::$' . $n->property);
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($k === 's' ? $this->nullStr() : $this->kInt(0)));
        }
        $roc = ClassTable::$open ? [] : ($this->ct->concreteOf($n->object->type) ?? []);
        if (\count($roc) === 1 && $this->ct->has($roc[0]) && $this->ct->classes[$roc[0]]->isReadonlyClass
            && $this->ct->classes[$roc[0]]->propertyOffset($n->property) < 0 && $this->ct->methodFn($roc[0], '__set') === '') {
            // a readonly class holds no dynamic property (php's Error)
            $this->raiseText('Cannot create dynamic property ' . \ltrim($this->ct->classes[$roc[0]]->display(), '\\') . '::$' . $n->property);
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($k === 's' ? $this->nullStr() : $this->kInt(0)));
        }
        if ($this->polyProp($n->object->type, $n->property, '__set') && !$this->freshObj($n->object)) {
            // the object's class decides (a subclass's slot, its `__set`, …): the cell receiver's class switch
            return $this->cellPropStore($n);
        }
        $ms = $this->magicFn($n->object->type, $n->property, '__set');
        if ($ms !== '') {
            return $this->magicSet($n, $ms);
        }
        $hs = $n->bypassHook ? '' : $this->hookFn($n->object->type, $n->property, 'set');
        if ($hs !== '') {
            return $this->magicSet($n, $hs, false);
        }
        if ($this->bagProp($n->object->type, $n->property)) {
            return $this->bagStore($n);
        }
        $c = $this->objClass($n->object);
        if ($this->ct->has($c) && !$this->subDeclares($c, $n->property)) {
            return $this->dynStoreError($n, $c);
        }
        $decl = $this->memberDenied($c, $n->property, false);
        if ($decl !== '') {
            // an inaccessible property: php writes it through `__set`, else raises its Error
            if ($this->ct->methodFn($c, '__set') !== '') {
                return $this->magicSet($n, $this->ct->methodFn($c, '__set'));
            }
            $this->stmt($n->object);
            $this->stmt($n->value);
            $this->raiseText('Cannot access ' . $this->ct->classes[$c]->propertyMeta[$n->property]->visibility . ' property '
                . \ltrim($this->ct->classes[$c]->display(), '\\') . '::$' . $n->property);
            return $this->cellZero(self::kind($n->type) === '' ? 'i' : self::kind($n->type));
        }
        // (a reference stored into a bindable slot binds it: {@see trefBind})
        $bound = $this->isBindable($c, $n->property) && !($n->value instanceof \Compile\Mir\RefCell_);
        $off = $this->plainOf($c, $n->property);
        $pt = $bound ? $this->plainType($c, $n->property) : $this->refSlotType($c, $n->property);
        $pk = self::kind($pt);
        // the front end saw a reference and left the value as it is: php's check of the slot's own type is the cell path's
        $vk = self::kind(self::under($n->value)->type);
        $unfit = $bound && ($this->ct->classes[$c]->propertyTypes[$n->property] ?? null)?->kind === Type::KIND_CELL && $vk !== '' && $vk !== 'c'
            && ($vk !== $pk || ($pk === 'i' && ($pt->kind === Type::KIND_BOOL) !== (self::under($n->value)->type->kind === Type::KIND_BOOL)))
            && !($pk === 'f' && $vk === 'i') && self::under($n->value)->kind !== Node::KIND_NULL_CONST;
        // (a bare `array` slot too: TypeCheck's guard hands it a cell it checked)
        $bareArr = $pk === 'a' && (\in_array($pt->element?->kind ?? Type::KIND_CELL, [Type::KIND_CELL, Type::KIND_UNKNOWN], true) || self::typedElems($pt) || self::enumArrayParam($pt) !== null);
        if ($unfit || (($pk === 'o' || $bareArr || ($pk === 's' && $pt->class !== 'Ffi\\Ptr')) && $vk === 'c'
            && self::enumOf($pt) === null && !($n->value instanceof \Compile\Mir\RefCell_))) {
            // a cell into an object / array / string slot: the checks and coercions of the cell path (a raw
            // reflection setter's store too: it bypasses the hook, not the type)
            $this->inSlotMode($c, $n->property, 'raw', function () use ($c, $n): int {
                $this->coercedStore($c, $n->object, $n);
                return -1;
            });
            if ($n->object instanceof \Compile\Mir\LoadLocal && (self::kind($n->type) === 'c' || self::kind($n->type) === $pk)) {
                // the assignment's value (`$c = $this->p = f()`): the slot as stored, read back (borrowed)
                $back = new \Compile\Mir\PropertyAccess_($n->object, $n->property, $pt);
                return self::kind($n->type) === 'c' ? $this->boxNode($back)[0] : $this->expr($back);
            }
            // ponytail: the value of such an assignment through another receiver expression reads as null
            return $this->cellZero(self::kind($n->type) === '' ? 'i' : self::kind($n->type));
        }
        if ($this->freshObj($n->object)) {
            $this->reject('property store into a fresh object temp', '');
        }
        if ($pk === 's' && $pt->class !== 'Ffi\\Ptr') {
            $app = $this->propSelfAppend($n, $c, $off, $bound);
            if ($app >= 0) {
                return $app;
            }
        }
        $o = $this->expr($n->object);
        $this->nullGuard($n->object, $o, 'Attempt to assign property "' . $n->property . '" on null');
        $this->lazyInit($c, $n->property, $o, true);
        if ($bound && $this->slotStep($n, $pt)) {
            return $this->stepStore($n, $c, $off, $pt, $o);
        }
        if ($pk === 'c') {
            $v = $this->cellElemWord($n->value);
            if (self::kind(self::under($n->value)->type) === 'c' && self::nullableArrayHint($this->ct->classes[$c]->propertyMeta[$n->property]->typeHint ?? '')) {
                $this->nullArraySlotCheck($c, $n->property, $v);
            }
        } elseif (($pk === 'i' || $pk === 'f') && $pt->class !== 'Ffi\\Ptr' && self::kind(self::under($n->value)->type) === 'c') {
            // a cell into a typed int / float slot (`$s->rpos = $end`, `$end` from strpos): php's coercion, else
            // TypeError "Cannot assign string to property C::$p of type int"
            $v = $this->cellToSlot($c, $n->property, $pt, self::under($n->value));
        } elseif ($pk === 'i' && $pt->class === 'Ffi\\Ptr' && self::kind(self::under($n->value)->type) === 'c') {
            // a cell into a `?Ffi\Ptr` slot (a reflection setter): the address word, null the null pointer
            $v = $this->intVal(self::under($n->value));
        } elseif ($pk === 'a' && self::kind(self::under($n->value)->type) === 'a' && self::enumCellsOf(self::under($n->value)->type, $pt) !== null) {
            // an enum array (ordinals under an INT hint) into an erased / cell-element slot: the case singletons, a fresh
            // buffer (the slot's +1), as into a static
            $val = self::under($n->value);
            [$efn, $een] = self::enumCellsOf($val->type, $pt);
            $this->usedEnums[$een->name] = true;
            $r = $this->expr($val);
            if (!$this->freshArr($val)) {
                $this->call(ArrayRuntime::RETAIN, [$r], '');
            }
            $v = $this->call($efn, [$r, $this->adrSym('nrt_enum_' . (string)$een->classId)], 'a');
        } elseif ($pk === 'a' && self::typedElems($pt) && self::kind(self::under($n->value)->type) === 'a' && self::cellsBelow(self::under($n->value)->type, $pt)
            && !(self::under($n->value) instanceof \Compile\Mir\ArrayLit && self::under($n->value)->elements === [])) {
            // cells at some level of an array into a typed-element slot (`array<string, string[]>` from an erased producer):
            // converted into a fresh buffer of the slot's class (the slot's +1), as into a static
            $val = self::under($n->value);
            $r = $this->expr($val);
            $v = $this->typedConv($r, $pt, $this->convPre($pt), $this->lit(' given'));
            $this->checkExc($this->stmtLive);
            if ($this->freshArr($val)) {
                $this->arrRelease($r);
            }
        } else {
            $val = self::under($n->value);
            $v = $this->argFor($pk, $val);
            $this->retainFlavor($this->own->storeRetainFlavor($val, $this->own->propStoreRetainType($n)), $v, $val);
        }
        $this->readonlyGuard($c, $n->property, $o);
        $drop = $this->own->propSlotDropFlavor($n, $pt);
        if ($bound) {
            return $this->boundStore($n, $c, $off, $pt, $o, $v, $drop);
        }
        if ($pk === 'c' && Program::$refCells && !($n->value instanceof \Compile\Mir\RefCell_)) {
            return $this->assignResult($n->value, $this->cellSlotPut($n, $c, $o, $off, $v, $drop));
        }
        if ($pk === 'c' && isset(Program::$tref[$c . '::' . $n->property]) && $n->value instanceof \Compile\Mir\RefCell_) {
            // `$o->p = &$x` into a typed slot (§10): php's binding check, the old reference loses the slot's source, the new one gains it
            $this->trefBind($c, $n->property, $o, $off, $v);
            return $this->assignResult($n->value, $v);
        }
        $old = $drop !== '' ? $this->ldw($o, $off) : -1;
        $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$v, $o], $off));
        $this->initMark($c, $n->property, $o);
        if ($old >= 0) {
            $this->releaseFlavor($drop, $old, $c . '::$' . $n->property);
        }
        return $pk === 'c' ? $this->assignResult($n->value, $v) : $v;
    }

    /**
     * Store cell `$v` (owned) into the slot at `$o + $off` of `$c`, one that may hold a REF cell (`$r = &$o->p`): through
     * its box then (`$o->p = &$v` rebinds the slot, not here). Returns the cell stored.
     */
    private function cellSlotPut(StoreProperty $n, string $c, int $o, int $off, int $v, string $drop): int
    {
        $sa = $this->f->newVreg();
        $this->emit(new LirOp('addi', $sa, [$o], $off, true));
        $w0 = $this->ldw($sa, 0);
        $ref = $this->f->newBlock();
        $go = $this->f->newBlock();
        // a typed slot the front end retyped to a cell: php's check of its own type (the front end coerces only int / float / string)
        // (with libraries every typed slot may be one, whatever type the front end left it: a value it did not type is checked here)
        $retyped = isset(Program::$tref[$c . '::' . $n->property]) && (($this->ct->classes[$c]->propertyTypes[$n->property] ?? null)?->kind === Type::KIND_CELL
            || (NativeLib::general() && self::kind(self::under($n->value)->type) === 'c'));
        $plain = $retyped ? $this->f->newBlock() : $go;
        $v = $this->trefCopy($v);
        $this->refTest($w0, $ref, $plain);
        if ($retyped) {
            $this->start($plain);
            $this->trefCall(self::TREF_PROP, $v, $this->adrSym($this->trefSym($c, $n->property)));
            $this->br($go);
        }
        $this->start($ref);
        if ($retyped) {
            // php checks a direct store against the property's own type first ("Cannot assign float to property …"),
            // then the reference's other sources (zend_assign_to_typed_prop)
            $this->trefCall(self::TREF_PROP, $v, $this->adrSym($this->trefSym($c, $n->property)));
        }
        $this->emit(new LirOp('mov', $sa, [$this->boxValueAt($this->refBoxOf($w0), 'c')]));
        $this->trefCheck($sa, $v);
        $this->start($go);
        $old = $drop !== '' ? $this->cellMark($this->boxLoad($sa, 'c')) : -1;
        $this->boxStore($sa, $v, 'c');
        $this->initMark($c, $n->property, $o);
        if ($old >= 0) {
            $this->releaseFlavor($drop, $old, $c . '::$' . $n->property);
        }
        return $v;
    }

    /** Is `$n` a step of bindable int / float slot `$c::$prop` (`$o->n += $i`): `$o->n op x` whose `x` runs no code? */
    private function slotStep(StoreProperty $n, Type $pt): bool
    {
        $v = $n->value;
        if (!($v instanceof \Compile\Mir\Add || $v instanceof \Compile\Mir\Sub || $v instanceof \Compile\Mir\Mul) || ($pt->kind !== Type::KIND_INT && $pt->kind !== Type::KIND_FLOAT)
            || ($pt->class ?? '') !== '' || $v->type->kind !== $pt->kind || self::kind($n->type) === 'c' || !($n->object instanceof \Compile\Mir\LoadLocal) || $this->isRef($n->object->name)) {
            return false;
        }
        $l = $v->left;
        $r = $v->right;
        return $l instanceof \Compile\Mir\PropertyAccess_ && $l->object instanceof \Compile\Mir\LoadLocal && $l->object->name === $n->object->name && $l->property === $n->property
            && $l->type->kind === $pt->kind && $r->type->kind === $pt->kind
            && ($r instanceof \Compile\Mir\IntConst || $r instanceof \Compile\Mir\FloatConst || ($r instanceof \Compile\Mir\LoadLocal && !$this->isRef($r->name) && ($this->localKind[$r->name] ?? '') === self::kind($pt)));
    }

    /** The {@see slotStep} store: with the init bit set, one test covers the read and the write; else as any other store. */
    private function stepStore(StoreProperty $n, string $c, int $off, Type $pt, int $o): int
    {
        $pk = self::kind($pt);
        $d = $pk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
        $step = function () use ($n, $off, $pk, $pt, $o): int {
            $cur = $pk === 'f' ? $this->f->newFvreg() : $this->f->newVreg();
            $this->emit(new LirOp($pk === 'f' ? 'ldf' : 'ld', $cur, [$o], $off));
            $x = "\0step" . (string)$this->nCellRecv++;
            $this->locals[$x] = $cur;
            $this->localKind[$x] = $pk;
            $l = new \Compile\Mir\LoadLocal($x, $pt);
            $b = $n->value;
            $op = $b instanceof \Compile\Mir\Add ? new \Compile\Mir\Add($l, $b->right, $b->type)
                : ($b instanceof \Compile\Mir\Sub ? new \Compile\Mir\Sub($l, $b->right, $b->type) : new \Compile\Mir\Mul($l, $b->right, $b->type));
            $op->line = $b->line;
            $v = $this->expr($op);
            $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$v, $o], $off));
            return $v;
        };
        $set = $this->f->newBlock();
        $clear = $this->f->newBlock();
        $join = $this->f->newBlock();
        $bit = $this->ct->classes[$c]->initMapBit($n->property);
        $w = $this->ldw($o, $this->ct->classes[$c]->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS))], 0, true, '', 'eq', $clear->id, $set->id));
        $this->start($set);
        if (Program::$check) {
            $this->trapIf('ne', $this->boundWord($c, $n->property, $o), 0);
        }
        $this->slotArm($c, $n->property, 'set', $step, $d, $join);
        $n0 = \count($this->f->blocks);
        $this->start($clear);
        $r = $this->boundStore($n, $c, $off, $pt, $o, $this->argFor($pk, $n->value), '');
        $this->emit(new LirOp('mov', $d, [$r]));
        $this->br($join);
        $this->takeColdBlocks($n0);
        $this->start($join);
        return $d;
    }

    /**
     * {@see storeProperty} into a bindable slot, `$v` already evaluated in the slot's own type (+1): raw while unbound,
     * boxed into the reference once bound. The assignment's value answers in the node's class.
     */
    private function boundStore(StoreProperty $n, string $c, int $off, Type $pt, int $o, int $v, string $drop): int
    {
        $pk = self::kind($pt);
        $want = self::kind($n->type) === 'c' ? 'c' : $pk;
        return $this->slotArms($c, $n->property, $o, function () use ($n, $c, $off, $pt, $pk, $o, $v, $drop, $want): int {
            $old = $drop !== '' ? $this->ldw($o, $off) : -1;
            $this->emit(new LirOp($pk === 'f' ? 'stf' : 'st', -1, [$v, $o], $off));
            $this->initMark($c, $n->property, $o);
            if ($old >= 0) {
                $this->releaseFlavor($drop, $old, $c . '::$' . $n->property);
            }
            if ($want === $pk) {
                return $v;
            }
            $bx = $this->boxTyped($v, $pt)[0];
            if ($pk === 'i') {
                // an int past 48 bits boxes into an allocation of its own
                $this->holdCellResult($bx);
            }
            return $bx;
        }, function () use ($n, $c, $off, $pt, $pk, $o, $v, $want): int {
            $w = $this->cellSlotPut($n, $c, $o, $off, $this->boxTyped($v, $pt)[0], 'cell');
            return $want === $pk ? $this->trefRead($pt, $w) : $w;
        }, null, $want);
    }

    /**
     * A typed property that may still be unset (`ClassDef::initChecked`): test its bit in the
     * init bitmap and raise php's Error when it is clear.
     */
    /** {@see initCheck} lets an unset slot read as its zero word (an object `??`'s left) */
    private bool $quietInit = false;

    private function initCheck(string $c, string $prop, int $o, bool $fresh): void
    {
        $cd = $this->ct->classes[$c];
        if (!$cd->initChecked($prop) || $this->slotSettled($c, $prop)) {
            return;
        }
        $mark = \count($this->tmpV);
        if ($fresh) {
            $this->pushTmp($o, 'o');
        }
        $this->lazyInit($c, $prop, $o, false);
        if ($this->quietInit) {
            // `$this->p ??= new C()` over an object slot: unset holds the zero word, which `??` reads as not set
            $this->truncTmp($mark);
            return;
        }
        $bit = $cd->initMapBit($prop);
        if (ClassTable::$open) {
            $this->openInitCheck($c, $prop, $o);
            $this->truncTmp($mark);
            return;
        }
        /** @var array<string, int[]> $byFn */
        $byFn = [];
        foreach ($this->ct->concreteOf(Type::obj($c)) ?? [$c] as $k) {
            $gf = $this->ct->methodFn($k, '__get');
            if ($gf !== '' && ClassTable::mayUnset($k, $prop)) {
                $byFn[$gf][] = $this->ct->classId($k);
            }
        }
        if ($byFn !== []) {
            // a declared property that is unset (php: `unset($this->p)` in the constructor for lazy init) reads through `__get`, which may initialize it.
            // ponytail: a never-initialized property some `unset()` elsewhere names takes this path too (php: Error); the result of __get is not the read's value
            $gw = $this->aluK('andi', $this->initedWord($c, $prop, $o), 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
            $lz = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$gw], 0, true, '', 'eq', $lz->id, $ok->id));
            $saved = $this->enterCold($lz);
            $fd = $this->callee((string)\array_key_first($byFn));
            $r = $this->dispatch($byFn, $o, [new \Compile\Mir\StringConst($prop, Type::string_())], '__get', $this->stmtLive);
            $rk = self::kind($fd->returnType);
            if ($rk === 'c' || ($rk === '' && $fd->returnType->kind === Type::KIND_UNKNOWN)) {
                $this->cellDrop($this->cellMark($r));
            } elseif ($rk === 's' || $rk === 'a' || $rk === 'o') {
                $this->releaseKind($rk, $r);
            }
            $this->checkExc($this->stmtLive);
            $this->br($ok);
            $this->cur = $saved;
            $this->start($ok);
        }
        $w = $this->initedWord($c, $prop, $o);
        $t = $this->f->newVreg();
        $this->emit(new LirOp('andi', $t, [$w], 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)));
        $decl = $cd->propertyMeta[$prop]->declaringClass ?? '';
        $shown = $this->ct->has($decl) ? $this->ct->classes[$decl]->display() : $cd->display();
        $this->raiseIf('eq', $t, 0, true, 'Error', 'Typed property ' . \ltrim($shown, '\\') . '::$' . $prop . ' must not be accessed before initialization');
        $this->truncTmp($mark);
    }

    /**
     * `$o->s = $o->s . a . b …` (`.=` on a plain string slot of `$c` at `$off`) in place, as {@see selfAppend} does for
     * a local (without it each append copied the whole buffer: quadratic): the parts are evaluated first (php reads the
     * slot after the right-hand side), `reserve` consumes the slot's reference and grows the buffer while it is unique,
     * each part is written after the old bytes. A borrowed part that IS the slot's string (a caller's
     * `$w->put($w->buf)`) is counted for the append, so `reserve` copies it instead of moving it under the part.
     * -1 when the store is not that shape.
     */
    private function propSelfAppend(StoreProperty $n, string $c, int $off, bool $bound): int
    {
        $obj = $n->object;
        if (!($n->value instanceof \Compile\Mir\Concat) || !($obj instanceof \Compile\Mir\LoadLocal) || $this->isRef($obj->name) || self::kind($obj->type) !== 'o') {
            return -1;
        }
        /** @var Node[] $ops */
        $ops = [];
        $this->flatten($n->value, $ops);
        $ops = self::mergeLits($ops);
        $op0 = $ops[0];
        if (\count($ops) < 2 || !($op0 instanceof PropertyAccess_) || $op0->property !== $n->property || self::kind($op0->type) !== 's'
            || !($op0->object instanceof \Compile\Mir\LoadLocal) || $op0->object->name !== $obj->name) {
            return -1;
        }
        $cnt = \count($ops);
        for ($j = 1; $j < $cnt; $j++) {
            if ($ops[$j] instanceof PropertyAccess_ && $ops[$j]->property === $n->property) {
                // the slot itself (through any receiver) as a part: the general store
                return -1;
            }
        }
        $o = $this->expr($obj);
        $this->nullGuard($obj, $o, 'Attempt to assign property "' . $n->property . '" on null');
        $extra = $this->evalParts(\array_slice($ops, 1), false);
        $raw = function () use ($n, $c, $off, $o, $extra): int {
            $this->initCheck($c, $n->property, $o, false);
            $this->readonlyGuard($c, $n->property, $o);
            $s = $this->appendParts($this->ldw($o, $off), $extra);
            $this->emit(new LirOp('st', -1, [$s, $o], $off));
            $this->initMark($c, $n->property, $o);
            return $s;
        };
        if (!$bound) {
            return $raw();
        }
        return $this->readArms($c, $n->property, $o, $raw, function () use ($n, $c, $off, $o, $extra): int {
            // the box's string, counted once more so the append copies it; the store then drops the box's own count
            $w = $this->cellMark($this->boxLoad($this->boundAddr($o, $off), 'c'));
            $cur = $this->f->newVreg();
            $this->emit(new LirOp('mov', $cur, [$this->aluK('andi', $w, MemoryAbi::CELL_PAYLOAD_MASK)]));
            $nul = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$w, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $nul->id, $go->id));
            $this->start($nul);
            $this->emit(new LirOp('mov', $cur, [$this->nullStr()]));
            $this->start($go);
            $this->call(Runtime::RETAIN, [$cur], '');
            $v = $this->boxPayload($this->appendParts($cur, $extra), MemoryAbi::CELL_TAG_PTR);
            return $this->aluK('andi', $this->cellSlotPut($n, $c, $o, $off, $v, 'cell'), MemoryAbi::CELL_PAYLOAD_MASK);
        }, false, 's');
    }

    /** `$cur` (its reference consumed) with the evaluated parts ({@see propSelfAppend}) of `$extra` bytes appended. */
    private function appendParts(int $cur, int $extra): int
    {
        /** @var int[] $held */
        $held = [];
        foreach ($this->cpKind as $i => $kd) {
            if ($kd === 0 && !$this->cpFresh[$i] && $this->cpLit[$i] === '') {
                $yes = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->cpVal[$i], $cur], 0, false, '', 'eq', $yes->id, $go->id));
                $this->start($yes);
                $this->call(Runtime::RETAIN, [$cur], '');
                $this->start($go);
                $held[] = $i;
            }
        }
        $s = $this->call(Runtime::RESERVE, [$cur, $extra], 's');
        $ls = $this->ldw($s, MemoryAbi::STRING_LEN_OFFSET);
        $p = $this->f->newVreg();
        $this->emit(new LirOp('add', $p, [$s, $ls]));
        $this->emitParts($p);
        $nl = $this->alu('add', $ls, $extra);
        $this->emit(new LirOp('st', -1, [$nl, $s], MemoryAbi::STRING_LEN_OFFSET));
        $this->emit(new LirOp('stb', -1, [$this->kInt(0), $this->alu('add', $s, $nl)]));
        $this->emit(StrHdr::mutatedOp($this->kInt(0), $s));
        foreach ($held as $i) {
            $yes = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->cpVal[$i], $cur], 0, false, '', 'eq', $yes->id, $go->id));
            $this->start($yes);
            $this->release($this->cpVal[$i]);
            $this->start($go);
        }
        $this->releaseParts();
        return $s;
    }

    /**
     * php's readonly rules for a store into `$c::$prop`: from outside the declaring class it raises ("Cannot
     * initialize … from global scope" while unset, else "Cannot modify …"); inside it, a second write raises
     * "Cannot modify readonly property C::$p". `__clone` may reinitialize (php 8.3).
     */
    private function readonlyGuard(string $c, string $prop, int $o): void
    {
        $decl = '';
        for ($k = $c; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
            if ($this->ct->classes[$k]->propertyReadonly[$prop] ?? false) {
                $decl = $k;
                break;
            }
        }
        // unserialize restores the slot itself, a repeated key included: php raises nothing there
        if ($decl === '' || \str_ends_with($this->fn, '____clone') || \str_starts_with($this->fn, '__mc_unser_set')) {
            return;
        }
        $shown = \ltrim($this->ct->classes[$decl]->display(), '\\');
        $modify = 'Cannot modify readonly property ' . $shown . '::$' . $prop;
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        // readonly is protected(set): the declaring class and its subclasses may initialize (and php's internal
        // functions: the prelude's unserialize; a rebound closure, whose scope is the bind's)
        $cur = $this->fnClass();
        // (ReflectionProperty::setValue's setter writes from the declaring scope by definition)
        $inScope = ($cur !== '' && $this->ct->isA($cur, $decl)) || $this->fd->isPrelude || $this->anyVis || \str_starts_with($this->fn, '__mc_pset_');
        if ($bit < 0) {
            if (!$inScope) {
                $this->raise('Error', $this->lit($modify), false);
                $this->start($this->f->newBlock());
            }
            return;
        }
        $w = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
        $t = $this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
        $this->raiseIf('ne', $t, 0, true, 'Error', $modify);
        if (!$inScope) {
            $scope = $cur === '' ? 'global scope' : 'scope ' . \ltrim($this->ct->classes[$cur]->display(), '\\');
            $this->raise('Error', $this->lit('Cannot modify protected(set) readonly property ' . $shown . '::$' . $prop . ' from ' . $scope), false);
            $this->start($this->f->newBlock());
        }
    }

    /** The class whose method is being lowered ('' for a function / `__main`): the longest class `C__` prefix. */
    private function fnClass(): string
    {
        if (isset(NativeLib::$scope[$this->fn])) {
            // an adapter acts for the library function that calls it
            return NativeLib::$scope[$this->fn];
        }
        $best = '';
        for ($i = \strpos($this->fn, '__', 1); $i !== false; $i = \strpos($this->fn, '__', $i + 1)) {
            $c = \substr($this->fn, 0, $i);
            if ($this->ct->has($c)) {
                $best = $c;
            }
        }
        return $best;
    }

    /** A store into a tracked property sets its bit in the init bitmap (`emitInitMark`). */
    /**
     * A lazy ghost's clear slot of `$c` ({@see ClassTable::$lazyHolders}), neither written nor bound: its initializer runs first
     * (prelude/reflection.php `__mc_lazy_init`, a no-op for an ordinary object), as on the LLVM path: a read always, a
     * write / isset / `??` (`$gate`) outside internal code, which writes raw.
     */
    private function lazyInit(string $c, string $prop, int $o, bool $gate): void
    {
        $cd = $this->ct->classes[$c];
        if (!isset(ClassTable::$lazyHolders[$c]) || !$cd->initChecked($prop) || $this->slotSettled($c, $prop) || !isset($this->callees['__mc_lazy_init'])) {
            return;
        }
        if ($gate && ($this->fd->isPrelude || ((\str_starts_with($this->fn, '__mir_') || \str_starts_with($this->fn, '__mc_')) && !\str_starts_with($this->fn, '__mc_pget_')))) {
            return;
        }
        $bit = $cd->initMapBit($prop);
        $t = $this->aluK('andi', $this->initedWord($c, $prop, $o), 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
        $lz = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'eq', $lz->id, $ok->id));
        $saved = $this->enterCold($lz);
        // (`object $o`: a cell parameter, the object borrowed)
        $lp = $this->callees['__mc_lazy_init']->params[0] ?? null;
        $this->call(self::symbol('__mc_lazy_init'), [$lp !== null && self::kind($lp->type) === 'c' ? $this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ) : $o], '');
        $this->checkExc($this->stmtLive);
        $this->br($ok);
        $this->cur = $saved;
        $this->start($ok);
    }

    private function initMark(string $c, string $prop, int $o): void
    {
        $cd = $this->ct->classes[$c];
        $bit = $cd->initMapBit($prop);
        if ($bit < 0 || $this->slotSettled($c, $prop)) {
            return;
        }
        $off = $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS);
        $w = $this->ldw($o, $off);
        $w2 = $this->f->newVreg();
        $this->emit(new LirOp('orri', $w2, [$w], 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)));
        $this->emit(new LirOp('st', -1, [$w2, $o], $off));
    }

    private function methodCall(MethodCall_ $n): int
    {
        if (NativeLib::$building) {
            $own = $n->direct !== '' ? (isset(NativeLib::$own[$n->direct]) ? $n->direct : '')
                : (self::kind($n->object->type) === 'o' ? $this->closedMethod(\ltrim((string)$n->object->type->class, '\\'), $n->method) : '');
            if ($own === '') {
                return $this->importMethod($n);
            }
            $n->direct = $own;
        }
        if ($n->object->type->kind === Type::KIND_OBJ && $n->object->type->class === 'Ffi\\Ptr' && !$this->ct->has('Ffi\\Ptr')) {
            // a pointer is its address natively (no class linked): `isNull()` / `offset(n)` inline, as LLVM's isPtrReceiver
            if (\strcasecmp($n->method, 'isNull') === 0 && $n->args === []) {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('cset', $d, [$this->expr($n->object)], 0, true, '', 'eq'));
                return $d;
            }
            if (\strcasecmp($n->method, 'offset') === 0 && \count($n->args) === 1 && self::kind($n->args[0]->type) === 'i') {
                return $this->alu('add', $this->expr($n->object), $this->expr($n->args[0]));
            }
        }
        $td = $n->object->type->typeDefClass();
        if ($td !== null && isset($this->typeDefs[$td])) {
            // a method of a `#[TypeDef]` (final, no runtime identity): a direct call with the carrier as `$this`
            $call = new \Compile\Mir\Call($td . '__' . $n->method, [$n->object, ...$n->args], $n->type);
            $call->line = $n->line;
            $call->ownLive = $n->ownLive;
            return $this->exprOf($call);
        }
        if ($this->reboundThis($n->object)) {
            return $this->reboundCall($n);
        }
        $raw = $this->takeRefRaw();
        if ($n->object->type->kind === Type::KIND_OBJ) {
            $vg = $this->closureVisGuard($n->object, (string)$n->object->type->class, $n->method, true, self::kind($n->type), $n);
            if ($vg >= 0) {
                return $vg;
            }
        }
        if (\strcasecmp($n->method, '__invoke') === 0 && self::kind($n->object->type) === 'c' && self::kind($n->type) === 'c') {
            // `$cell->__invoke(args)`: a Closure is the call itself; anything else is an ordinary method call (an
            // invokable class's `__invoke`, php's "Call to undefined method X::__invoke()", "… on null / string")
            $c = $this->cellOf($n->object);
            $recv = new \Compile\Mir\LoadLocal($this->bindCellRecv($c), Type::cell());
            $isClo = $this->instanceOfCell(new Instanceof_($recv, 'Closure'));
            $d = $this->cellMark($this->f->newVreg());
            $cloB = $this->f->newBlock();
            $mB = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$isClo], 0, true, '', 'ne', $cloB->id, $mB->id));
            $this->start($cloB);
            $iv = new \Compile\Mir\Invoke_($recv, $n->args, $n->type);
            $iv->line = $n->line;
            $iv->ownLive = $n->ownLive;
            $this->emit(new LirOp('mov', $d, [$this->exprOf($iv)]));
            $this->br($join);
            $this->start($mB);
            $mc = new MethodCall_($recv, $n->method, $n->args, $n->type);
            $mc->line = $n->line;
            $mc->ownLive = $n->ownLive;
            $mc->srcArgc = $n->srcArgc;
            $mc->argsUnbound = $n->argsUnbound;
            $mc->packedFixed = $n->packedFixed;
            $this->emit(new LirOp('mov', $d, [$this->cellMethodCall($mc)]));
            $this->br($join);
            $this->start($join);
            if ($this->cellOwned($n->object)) {
                $this->cellDrop($c);
            }
            return $d;
        }
        if (\strcasecmp($n->method, '__invoke') === 0 && (self::kind($n->object->type) === 'c' || Type::isClosureLike($n->object->type))) {
            // `$f->__invoke(args)` on a closure value: the call itself
            $iv = new \Compile\Mir\Invoke_($n->object, $n->args, $n->type);
            $iv->line = $n->line;
            $iv->ownLive = $n->ownLive;
            return $this->exprOf($iv);
        }
        $mark = \count($this->tmpV);
        if ($n->direct !== '') {
            $r = $this->expr($n->object);
            $this->nullGuard($n->object, $r, 'Call to a member function ' . $n->method . '() on null');
            if (!$this->holdIfFresh($n->object, $r)) {
                $this->holdPropArg($n->object, $r);
            }
            $this->faArgc = $n->srcArgc;
            $d = $this->callMethod($n->direct, $r, $n->args, $n->ownLive, $n->line, $raw);
            $this->truncTmp($mark);
            if ($this->freshObj($n->object)) {
                $this->objRelease($r);
            }
            $this->releaseHeldRecv($r);
            return $d;
        }
        if (self::kind($n->object->type) === 'c') {
            return $this->cellMethodCall($n);
        }
        if (self::scalarRecv($n->object)) {
            return $this->scalarRecvError($n->object, 'Call to a member function ' . $n->method . '() on ', $n->type);
        }
        $cands = $this->ct->concreteOf($n->object->type);
        $rc = \ltrim((string)($n->object->type->class ?? ''), '\\');
        if ($cands === null && $n->object->type->kind === Type::KIND_OBJ && $rc !== '' && !$this->ct->has($rc) && !$this->ct->isInterface($rc)
            && !Type::isClosureLike($n->object->type) && !\str_starts_with($rc, '__closure_') && $rc !== 'Closure') {
            // a receiver of a class the program never declares (an `allowUndefined` package: symfony-console's
            // `Process`): no such object exists — the `new` raised php's "Class not found" — so the call is dead
            $this->stmt($n->object);
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        if ($cands === null) {
            $this->reject('method call receiver', $n->object->type->toString());
        }
        // closed world: only classes the program can make take an arm
        $live = \array_values(\array_filter($cands, fn(string $k): bool => $this->isMade($k) || self::enumNamed($k) !== null));
        $cands = $live;
        $viaCall = $cands !== [];
        foreach ($cands as $k) {
            if ($this->ct->methodFn($k, $n->method) !== '' || $this->ct->methodFn($k, '__call') === '') {
                $viaCall = false;
            }
        }
        if ($viaCall && $n->method !== '__call') {
            // `$o->undeclared(args)` → `$o->__call('undeclared', [args])`
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($n->args as $a) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            $mc = new MethodCall_($n->object, '__call', [new \Compile\Mir\StringConst($n->method, Type::string_()), new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], $n->type);
            $mc->line = $n->line;
            $mc->ownLive = $n->ownLive;
            return $this->methodCall($mc);
        }
        $c = $n->object->type->toString();
        /** @var array<string, int[]> $byFn target function → class ids */
        $byFn = [];
        /** @var int[] $missing class ids of candidates without the method (php's Error at run time) */
        $missing = [];
        foreach ($cands as $k) {
            if (self::enumNamed($k) !== null && self::enumOf($n->object->type) === null) {
                // ponytail: an enum value is an ordinal, an object a pointer: no receiver may be either
                $this->reject('method call on ' . $c . ' that an enum implements', '');
            }
            $fn = $this->ct->methodFn($k, $n->method);
            if ($fn === '') {
                if (self::enumNamed($k) === null && $this->ct->methodFn($k, '__call') !== '') {
                    // a candidate without the method answers it through its `__call` (symfony TraceableCommand beside
                    // HelpCommand::setCommand): the cell receiver's class switch routes each class
                    $bx = new MethodCall_(new \Compile\Mir\Box_($n->object, Type::cell()), $n->method, $n->args, $n->type);
                    $bx->line = $n->line;
                    $bx->ownLive = $n->ownLive;
                    $bx->srcArgc = $n->srcArgc;
                    $bx->argsUnbound = $n->argsUnbound;
                    $bx->packedFixed = $n->packedFixed;
                    return $this->cellMethodCall($bx);
                }
                if (self::enumNamed($k) !== null) {
                    $this->reject('method ' . $k . '::' . $n->method, '');
                }
                $missing[] = $this->ct->classId($k);
                continue;
            }
            if ($k !== ($n->object->type->class ?? '') && $this->ct->classes[$k]->originClass !== '' && isset($this->callees[$fn . '$erased'])) {
                // a reified specialization reached through its erased origin speaks cells: its erased entry (EmitLlvm's erasedEntry)
                $fn .= '$erased';
            }
            $byFn[$fn][] = $this->ct->classId($k);
        }
        if (\count($byFn) === 0 && $missing !== []) {
            // no class the receiver can be has the method (nor `__call`): php's Error, the arguments not evaluated
            $r = $this->expr($n->object);
            $this->nullGuard($n->object, $r, 'Call to a member function ' . $n->method . '() on null');
            $cid = $this->ldw($this->ldw($r, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            $this->raiseParts('Error', [[$this->lit('Call to undefined method '), 's'], [$cid, 'n'], [$this->lit('::' . $n->method . '()'), 's']]);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        if (\count($byFn) === 0) {
            // no class of the program is one: no instance exists (closed world), the receiver is null or the call is dead
            if (self::kind($n->object->type) === 'o') {
                $r = $this->expr($n->object);
                $this->nullGuard($n->object, $r, 'Call to a member function ' . $n->method . '() on null');
                if ($this->freshObj($n->object)) {
                    $this->objRelease($r);
                }
            } else {
                $this->stmt($n->object);
            }
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        $args = $n->args;
        if (\count($byFn) > 1) {
            /** @var array<int, FunctionDef> $packAt where each target's variadic starts (-1: none) → one such target */
            $packAt = [];
            foreach ($byFn as $fn => $_) {
                $tfd = $this->callee((string)$fn);
                $np = \count($tfd->params);
                $packAt[$np > 0 && $tfd->params[$np - 1]->variadic ? $np - 1 - (self::takesThis($tfd) ? 1 : 0) : -1] = $tfd;
            }
            if (\count($packAt) > 1) {
                // targets that take the trailing arguments differently (`info($m, array $c)` beside `info(...$a)`): the cell
                // receiver's class switch binds them per class
                $bx = $n->rebuilt(new \Compile\Mir\Box_($n->object, Type::cell()), $n->args, $n->type);
                $bx->ownLive = $n->ownLive;
                return $this->cellMethodCall($bx);
            }
            foreach ($packAt as $tfd) {
                $args = $this->boundArgs($tfd, self::takesThis($tfd) ? 1 : 0, $n);
            }
        }
        $r = $this->expr($n->object);
        $this->nullGuard($n->object, $r, 'Call to a member function ' . $n->method . '() on null');
        if (!$this->holdIfFresh($n->object, $r)) {
            $this->holdPropArg($n->object, $r);
        }
        if ($missing !== [] && $byFn !== []) {
            // a receiver type some of whose classes lack the method (`ReflectionNamedType|ReflectionUnionType`):
            // those raise php's "Call to undefined method" before the arguments are evaluated
            $cid = $this->ldw($this->ldw($r, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            $bad = $this->f->newBlock();
            foreach ($missing as $mid) {
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($mid)], 0, false, '', 'eq', $bad->id, $next->id));
                $this->start($next);
            }
            $saved = $this->enterCold($bad);
            $this->raiseParts('Error', [[$this->lit('Call to undefined method '), 's'], [$cid, 'n'], [$this->lit('::' . $n->method . '()'), 's']]);
            $this->cur = $saved;
        }
        if (\count($byFn) === 1) {
            $one = (string)\array_key_first($byFn);
            $this->faArgc = $n->srcArgc;
            $fd1 = $this->callee($one);
            $d = $this->callMethod($one, $r, $this->boundArgs($fd1, self::takesThis($fd1) ? 1 : 0, $n), $n->ownLive, $n->line, $raw);
            if (!$raw) {
                $d = $this->genResult($one, $n, $d);
            }
            if (!$raw && isset($this->callees[$one]) && self::kind($n->type) === 'c') {
                // the one target narrowed its result (`getIterator(): Iterator` behind a `Traversable` declaration)
                $d = $this->invokeResult($n, $this->callees[$one]->returnType, $d);
            }
        } else {
            $this->faArgc = $n->srcArgc;
            $d = $this->dispatch($byFn, $r, $args, $n->method, $n->ownLive, $n->line, self::kind($n->type) === 'c', $raw);
            $fd0 = $this->callees[(string)\array_key_first($byFn)] ?? null;
            $same = $fd0 !== null && !$raw;
            foreach ($byFn as $fn => $_) {
                $same = $same && isset($this->callees[$fn]) && self::methodRetSig($this->callees[$fn]) === self::methodRetSig($fd0);
            }
            if ($same && $fd0 !== null && self::kind($n->type) === 'c') {
                // every target narrowed its result alike: boxed for the cell site
                $d = $this->invokeResult($n, $fd0->returnType, $d);
            }
        }
        $this->truncTmp($mark);
        if ($this->freshObj($n->object)) {
            $this->objRelease($r);
        }
        $this->releaseHeldRecv($r);
        return $d;
    }

    /**
     * A call with several targets: the receiver's class id (two `ldh`), then a compare chain
     * with one direct-call arm per target when at most 4 classes are candidates, else
     * `find` over a sorted `{cid, fn}` table and an indirect call. Every target must take the
     * same value classes.
     * @param array<string, int[]> $byFn
     * @param Node[] $args
     * @param array<string, \Compile\Mir\MemoryOp_> $live drops if the call throws out of the frame
     */
    private function dispatch(array $byFn, int $recv, array $args, string $method, array $live = [], int $line = 0, bool $boxed = false, bool $raw = false): int
    {
        // taken first: no other call (an arm of dispatchBoxed, an argument) may read it
        $fa = $this->faTake();
        /** @var FunctionDef[] $fds */
        $fds = [];
        $ncand = 0;
        foreach ($byFn as $fn => $ids) {
            $fds[] = $this->callee((string)$fn);
            $ncand += \count($ids);
        }
        $fd0 = $fds[0];
        $self = self::takesThis($fd0);
        // targets may differ in trailing optional parameters (`RecursiveDirectoryIterator::hasChildren(bool
        // $allowLinks = false)` beside `hasChildren()`): the arguments are evaluated against the longest list
        // (an omitted one is a constant default all targets that have it agree on), each arm passes its own prefix
        $fdA = $fd0;
        foreach ($fds as $fd) {
            if (\count($fd->params) > \count($fdA->params)) {
                $fdA = $fd;
            }
        }
        // arguments past the longest list: func_get_args() of a reader reads them (every reader takes the longest
        // list), else they are evaluated and dropped
        $whole = $args;
        /** @var Node[] $over */
        $over = [];
        $nA = \count($fdA->params) - ($self ? 1 : 0);
        if (\count($args) > $nA && !($fdA->params !== [] && $fdA->params[\count($fdA->params) - 1]->variadic) && !self::hasSpread($args)) {
            $over = \array_slice($args, $nA);
            $args = \array_slice($args, 0, $nA);
        }
        $readers = 0;
        // a reader with a shorter list than the longest: each arm pushes its own surplus (its unbound arguments, then $over)
        $faArm = false;
        foreach ($fds as $fd) {
            if ($fd->usesFuncArgs) {
                $readers++;
                if ($over !== [] && \count($fd->params) !== \count($fdA->params)) {
                    $faArm = true;
                }
            }
        }
        $given = \count($args) + ($self ? 1 : 0);
        // an omitted trailing argument whose constant default differs between targets: each arm passes its own
        $diffAt = -1;
        foreach ($fds as $fd) {
            // (the arms may differ in trailing optional parameters: each arm's call binds the written arguments to its own list)
            if ((\count($fd->params) === \count($fd0->params) || (\count($whole) < \count($fd->params) && \count($whole) < \count($fd0->params))) && isset($fd->params[0]) && $fd->params[0]->name === 'this' && self::methodRetSig($fd) !== self::methodRetSig($fd0)
                && $boxed && !RefPlan::retBox($fd) && !RefPlan::retBox($fd0)) {
                // the targets answer different classes (a narrowed return): each arm boxes into the caller's cell
                return $this->dispatchBoxed($byFn, $recv, $whole, $live, $fa);
            }
            if (self::methodRetKind($fd) !== self::methodRetKind($fd0)
                || self::takesThis($fd) !== $self || RefPlan::retBox($fd) !== RefPlan::retBox($fd0)
                || isset(Program::$cellRet[$fd->name]) !== isset(Program::$cellRet[$fd0->name])) {
                $this->reject('dispatch of ' . $method . ' over differing signatures', $fd0->name . ' (' . self::methodRetKind($fd0) . (RefPlan::retBox($fd0) ? ' box' : '') . (isset(Program::$cellRet[$fd0->name]) ? ' cellRet' : '') . ') vs ' . $fd->name . ' ('
                    . self::methodRetKind($fd) . (RefPlan::retBox($fd) ? ' box' : '') . (isset(Program::$cellRet[$fd->name]) ? ' cellRet' : '') . (self::takesThis($fd) !== $self ? ' this' : '') . ')');
            }
            foreach ($fdA->params as $i => $pa) {
                $p = $fd->params[$i] ?? null;
                if ($p === null ? ($pa->byRef || ($i >= $given && self::defaultKey($pa->default) === null))
                    : (self::kind($p->type) !== self::kind($pa->type) || $p->byRef !== $pa->byRef
                        || ($i >= $given && (self::defaultKey($p->default) === null || self::defaultKey($pa->default) === null)))) {
                    // targets that agree on the result but not on the parameters (an override that widens or adds one):
                    // each arm calls its own target with the arguments converted to its own list
                    // (one result signature: the raw result, boxed once by the caller's invokeResult; boxed arms here box it twice,
                    // a `?C` null cell turned into an object cell over a null pointer)
                    $sig = true;
                    foreach ($fds as $fdS) {
                        $sig = $sig && self::methodRetSig($fdS) === self::methodRetSig($fd0);
                    }
                    // (retKind folds a cell result into '', which dispatchBoxed reads as no result: a cell stays 'c')
                    $rk0 = self::methodRetKind($fd0);
                    return $this->dispatchBoxed($byFn, $recv, $whole, $live, $fa, $boxed && !$sig ? null : ($rk0 === '' && self::kind($fd0->returnType) === 'c' ? 'c' : $rk0));
                }
                if ($p !== null && $i >= $given && self::defaultKey($p->default) !== self::defaultKey($pa->default) && ($diffAt < 0 || $i < $diffAt)) {
                    $diffAt = $i;
                }
            }
        }
        $mark = \count($this->tmpV);
        $post = \count($this->postName);
        $top = $this->slotTop;
        $vals = $this->argVals($fdA, $self ? 1 : 0, $args, $line, true);
        $ov = -1;
        if ($readers === 0 || $fa < 0) {
            $this->dropSurplus($over);
        } elseif ($faArm) {
            /** @var \Compile\Mir\ArrayElement_[] $oels */
            $oels = [];
            foreach ($over as $a) {
                $oels[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            $ov = $this->expr(new \Compile\Mir\ArrayLit($oels, Type::vec(Type::cell())));
        } else {
            foreach ($fds as $fd) {
                if ($fd->usesFuncArgs) {
                    $this->faPush($fd, $fa, $over);
                    break;
                }
            }
        }
        // a target that does not read the channel leaves what was pushed: cleared after the call
        $faLeft = $fa >= 0 && $readers > 0 && $readers < \count($fds) && $ov < 0;
        $all = $self ? \array_merge([$recv], $vals) : $vals;
        $rk = self::methodRetKind($fd0);
        $d = $this->resultVreg($rk);
        $desc = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $desc, [$recv], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
        $cid = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
        if ($ncand <= 4 || $diffAt >= 0 || $ov >= 0) {
            $join = $this->f->newBlock();
            $fns = \array_keys($byFn);
            $last = \count($fns) - 1;
            foreach ($fns as $j => $fn) {
                $arm = $this->f->newBlock();
                if ($j < $last) {
                    foreach ($byFn[$fn] as $id) {
                        $next = $this->f->newBlock();
                        $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($id)], 0, false, '', 'eq', $arm->id, $next->id));
                        $this->start($next);
                    }
                    $skip = $this->cur;
                    $this->f->blocks[] = $arm;
                    $this->cur = $arm;
                } else {
                    $skip = null;
                    $this->start($arm);
                }
                $tfd = $this->callee((string)$fn);
                $targs = \array_slice($all, 0, \count($tfd->params));
                if ($diffAt >= 0 && \count($tfd->params) > $diffAt) {
                    // this target's own defaults from the first differing one on (constants)
                    $targs = \array_merge(\array_slice($all, 0, $diffAt), $this->argVals($tfd, $diffAt, [], $line));
                }
                if ($ov >= 0 && $tfd->usesFuncArgs) {
                    $this->faArmPush($tfd, $fdA, $self ? 1 : 0, $vals, $ov, $fa);
                }
                $this->emit(new LirOp('call', $d, $targs, 0, false, self::symbol((string)$fn)));
                $this->refCheck($post, $top, $live, true);
                $this->br($join);
                if ($skip !== null) {
                    $this->cur = $skip;
                }
            }
            $this->start($join);
        } else {
            $fp = $this->dispatchFp($byFn, $ncand, $cid);
            /** @var string[] $targets */
            $targets = [];
            foreach ($byFn as $fn => $_) {
                $targets[] = self::symbol((string)$fn);
            }
            $this->emit(new LirOp('calli', $d, \array_merge([$fp], $all), 0, false, \implode(',', $targets)));
            $this->refCheck($post, $top, $live, true);
        }
        // every arm has given back what the call took: the drops below must not find it owed (a throwing destructor)
        $this->refCopyBack($post, $top, false);
        if ($faLeft) {
            $this->faDrop();
        }
        if ($ov >= 0) {
            $this->arrRelease($ov);
        }
        $this->truncTmp($mark);
        $this->releaseArgs($args, $vals);
        return $this->refResult($fd0, $d, $raw);
    }

    /** A constant parameter default as a comparable key, null for none / a non-constant one. */
    private static function defaultKey(?Node $dv): ?string
    {
        if ($dv instanceof \Compile\Mir\NullConst) {
            return 'n';
        }
        if ($dv instanceof \Compile\Mir\IntConst || $dv instanceof \Compile\Mir\BoolConst || $dv instanceof \Compile\Mir\FloatConst
            || $dv instanceof \Compile\Mir\StringConst) {
            return $dv::class . ':' . \var_export($dv->value, true);
        }
        return null;
    }

    /** An instance body (`$this` first); a static one called through an instance (`$o->sm()`) takes only the args. */
    private static function takesThis(FunctionDef $fd): bool
    {
        return \count($fd->params) > 0 && $fd->params[0]->name === 'this';
    }

    /**
     * A class-id table's name suffix: 16 hex digits of the sha1 of its bytes (content-named, so independent of lowering
     * order; from the packed words, not the ids as text: issue #820)
     * @param int[] $ids
     */
    private static function tabHash(array $ids): string
    {
        $k = '';
        foreach ($ids as $id) {
            $k .= \pack('P', $id);
        }
        return \substr(\sha1($k), 0, 16);
    }

    /** Class sets up to this size test inline (movz + 3 movk + cmp + b.eq per id); a larger one binary-searches its table. */
    private const CID_INLINE = 2;

    /**
     * Branch on class id `$cid` being one of `$ids` (an instanceof, a catch, a typed slot's object check): up to
     * {@see CID_INLINE} compares inline, else one `__nrt_cid_in` over the set's sorted table (content-named, shared program-wide).
     * A compare chain per id was 24 bytes each: a `\Throwable` parameter of a trampoline compared ~70 ids. The class a
     * site names (`$hot`: the catch type, the instanceof / parameter class) is compared inline first: the exact class is the
     * common case, and the search call cost a throw-and-catch loop 12 %.
     * @param int[] $ids
     * @param string[] $hot
     */
    private function cidIn(int $cid, array $ids, LirBlock $yes, LirBlock $no, array $hot = []): void
    {
        $this->closedWorld('a test of an object\'s class');
        $ids = \array_values(\array_unique($ids));
        \sort($ids);
        if (\count($ids) > self::CID_INLINE) {
            foreach ($hot as $h) {
                $h = \ltrim($h, '\\');
                if (!$this->ct->has($h) || $this->ct->isInterface($h) || !\in_array($this->ct->classId($h), $ids, true)) {
                    continue;
                }
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($this->ct->classId($h))], 0, false, '', 'eq', $yes->id, $next->id));
                $this->start($next);
            }
        }
        if (\count($ids) <= self::CID_INLINE) {
            foreach ($ids as $id) {
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($id)], 0, false, '', 'eq', $yes->id, $next->id));
                $this->start($next);
            }
            $this->br($no);
            return;
        }
        $sym = 'nrt_isa_' . self::tabHash($ids);
        if (!isset($this->data[$sym])) {
            $bytes = '';
            foreach ($ids as $id) {
                $bytes .= \pack('P', $id);
            }
            $this->data[$sym] = $bytes;
        }
        $hit = $this->call(ObjectRuntime::CID_IN, [$cid, $this->adrSym($sym), $this->kInt(\count($ids))], 'i');
        $this->emit(new LirOp('cbr', -1, [$hit], 0, true, '', 'ne', $yes->id, $no->id));
    }

    /**
     * The target of a dispatch over more than four classes: a load from a table indexed by `cid - min` when the ids
     * are dense enough (span <= 4n + 16 words; a hole holds 0, as a binary-search miss answers), else the binary
     * search of the sorted shape table (`__nrt_find`).
     * @param array<string, int[]> $byFn
     */
    private function dispatchFp(array $byFn, int $ncand, int $cid): int
    {
        $this->closedWorld('a method call by class');
        /** @var array<int, string> $rows */
        $rows = [];
        foreach ($byFn as $fn => $ids) {
            foreach ($ids as $id) {
                $rows[$id] = self::symbol((string)$fn);
            }
        }
        \ksort($rows);
        $lo = (int)\array_key_first($rows);
        $span = (int)\array_key_last($rows) - $lo + 1;
        if ($span > 4 * $ncand + 16) {
            return $this->call(ObjectRuntime::FIND, [$this->shapeTable($byFn), $this->kInt($ncand), $cid], 'i');
        }
        $bytes = \str_repeat("\0", 8 * $span);
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($rows as $id => $fsym) {
            $rel[8 * ($id - $lo)] = $fsym;
        }
        $sym = 'nrt_dshape_' . \substr(\sha1((string)$lo . "\x1e" . (string)$span . "\x1e" . \implode("\x1f", \array_map(
            static fn(int $o, string $s): string => (string)$o . '=' . $s, \array_keys($rel), $rel))), 0, 16);
        $this->ptrData[$sym] = $bytes;
        $this->relocs[$sym] = $rel;
        $fp = $this->f->newVreg();
        $idx = $this->alu('sub', $cid, $this->kInt($lo));
        $in = $this->f->newBlock();
        $out = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$idx, $this->kInt($span)], 0, false, '', 'lo', $in->id, $out->id));
        $this->start($in);
        $this->emit(new LirOp('ld', $fp, [$this->alu('add', $this->adrSym($sym), $this->aluK('lsli', $idx, 3))], 0));
        $this->br($join);
        $this->start($out);
        $this->emit(new LirOp('const', $fp, [], 0));
        $this->br($join);
        $this->start($join);
        return $fp;
    }

    /**
     * `{i64 cid, ptr fn}` rows sorted by class id, in __DATA,__const.
     * @param array<string, int[]> $byFn
     */
    private function shapeTable(array $byFn): int
    {
        /** @var array<int, string> $rows */
        $rows = [];
        foreach ($byFn as $fn => $ids) {
            foreach ($ids as $id) {
                $rows[$id] = self::symbol((string)$fn);
            }
        }
        \ksort($rows);
        $bytes = '';
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($rows as $id => $fsym) {
            $rel[\strlen($bytes) + 8] = $fsym;
            $bytes .= \pack('P', $id) . \str_repeat("\0", 8);
        }
        // named by content (the words and the functions they point at): equal tables share one symbol, and the name
        // does not depend on what was lowered before
        $sym = 'nrt_shape_' . \substr(\sha1($bytes . "\x1e" . \implode("\x1f", $rel)), 0, 16);
        $this->ptrData[$sym] = $bytes;
        $this->relocs[$sym] = $rel;
        return $this->adrSym($sym);
    }

    /**
     * `parent::m(args)` in a closure whose class has no parent, run after `bindTo($o, $o::class)`: the parent of the bound
     * object's class answers, by class id; an unbound one is php's Error. ponytail: the scope is taken to be the class of
     * the bound `$this`; a bind naming another scope class reads that object's parent instead.
     */
    private function boundParentCall(StaticCall_ $n): int
    {
        $m = $n->method;
        $parentFn = function (string $k) use ($m): string {
            $p = $this->ct->has($k) ? $this->ct->classes[$k]->parent : '';
            return $p !== '' && $this->ct->resolve($p, $m) !== '' ? $this->ct->methodFn($p, $m) : '';
        };
        $key = fn(string $k): string => $parentFn($k) !== '' ? $parentFn($k) : 'none';
        $arm = function (string $k, Node $recv, int $cid) use ($n, $m, $parentFn): int {
            $fn = $parentFn($k);
            if ($fn === '' || !isset($this->callees[$fn])) {
                $this->raise('Error', $this->lit('Cannot use "parent" when current class scope has no parent'), false);
                $this->start($this->f->newBlock());
                return $this->cellConst(MemoryAbi::CELL_NULL);
            }
            $fd = $this->callees[$fn];
            $args = $n->args;
            if (self::takesThis($fd)) {
                $args[0] = $recv;
            } else {
                \array_shift($args);
            }
            foreach ($args as $i => $a) {
                $p = $fd->params[$i] ?? null;
                $pk = $p === null ? '' : self::kind($p->type);
                $ak = self::kind($a->type);
                if ($p !== null && !$p->byRef && !$p->variadic && $pk !== $ak && $pk !== 'c' && $ak !== 'c' && !($pk === 'f' && $ak === 'i') && $i > (self::takesThis($fd) ? 0 : -1)) {
                    // a class whose parent's `m` takes another kind there (an arm no bind of this closure reaches): php's TypeError
                    $this->raise('TypeError', $this->lit($this->ct->classes[$k]->parent . '::' . $m . '(): Argument #' . (string)($i + (self::takesThis($fd) ? 0 : 1))
                        . ' must be of type ' . $p->type->toString() . ', ' . $a->type->toString() . ' given'), false);
                    $this->start($this->f->newBlock());
                    return $this->cellConst(MemoryAbi::CELL_NULL);
                }
            }
            $sc = new StaticCall_($this->ct->classes[$k]->parent, $m, $args, $fd->returnType);
            $sc->line = $n->line;
            $sc->ownLive = $n->ownLive;
            return $this->boxNode($sc)[0];
        };
        return $this->cellObjSwitch($this->cellOf($n->args[0]), 'c', $key, $arm, null, 'Call to a member function ' . $m . '() on ');
    }

    /** `Class::method` when `$method` resolves from `$class` to an abstract declaration (no body to call), else ''. */
    private function abstractMethod(string $class, string $method): string
    {
        $holder = $this->ct->resolve($class, $method);
        foreach ($this->ct->classes[$holder]->methodMeta ?? [] as $mn => $mm) {
            if ($mm->isAbstract && \strcasecmp((string)$mn, $method) === 0) {
                return \ltrim($this->ct->classes[$holder]->display(), '\\') . '::' . $mm->name;
            }
        }
        return '';
    }

    /** `C::m(args)` / `parent::m()` / `self::m()`: one resolved body (an instance one already has `$this` as its first arg). */
    private function staticCall(StaticCall_ $n): int
    {
        if (self::enumBuiltin($n)) {
            return $this->enumStatic($n);
        }
        if (NativeLib::$building && $this->ct->resolve($n->class, $n->method) !== '') {
            $own = $this->ct->methodFn($n->class, $n->method, $n->staticClass);
            if (!isset(NativeLib::$own[$own]) || isset(NativeLib::$late[$own])) {
                return $this->importStatic($n);
            }
        }
        if ($this->ct->has($n->class) && $this->ct->resolve($n->class, $n->method) === '' && $this->ct->resolve($n->class, '__callStatic') !== '') {
            // `C::undeclared(args)` → `C::__callStatic('undeclared', [args])`
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($n->args as $a) {
                $els[] = new \Compile\Mir\ArrayElement_(null, $a);
            }
            $sc = new StaticCall_($n->class, '__callStatic', [new \Compile\Mir\StringConst($n->method, Type::string_()), new \Compile\Mir\ArrayLit($els, Type::vec(Type::cell()))], $n->type);
            $sc->line = $n->line;
            $sc->ownLive = $n->ownLive;
            return $this->staticCall($sc);
        }
        if ($n->lateStatic && $this->ct->has($n->class) && $this->ct->resolve($n->class, $n->method) !== '') {
            // `static::m()` in a generic body: inside an instance body the class of `$this` picks the body (a virtual
            // call, an instance method handed `$this`); in a static one the lexical class (the front end's late-static
            // copies serve every other called class, as on LLVM)
            foreach ($this->fd->params as $p) {
                if ($p->name === 'this' && self::kind($p->type) === 'o' && isset($this->locals['this'])) {
                    $args = $n->args;
                    if (self::takesThis($this->callee($this->ct->methodFn($n->class, $n->method))) && $args !== []) {
                        $args = \array_slice($args, 1);
                    }
                    $mc = new \Compile\Mir\MethodCall_(new \Compile\Mir\LoadLocal('this', $p->type), $n->method, $args, $n->type);
                    $mc->line = $n->line;
                    $mc->ownLive = $n->ownLive;
                    $mc->srcArgc = $n->srcArgc;
                    return $this->methodCall($mc);
                }
            }
        }
        if ($n->class === '' && $n->args !== [] && $n->args[0] instanceof \Compile\Mir\LoadLocal && $n->args[0]->name === 'this' && isset($this->locals['this'])) {
            return $this->boundParentCall($n);
        }
        if (!$this->ct->has($n->class)) {
            if ($n->class === '' || $this->ct->isInterface($n->class) || self::enumOf(Type::obj($n->class)) !== null) {
                $this->reject('static call ' . $n->class . '::' . $n->method, '');
            }
            // a class of an uninstalled package (symfony/flex's `Composer\Util\ProcessExecutor`): php's Error at the site
            $this->raiseText('Class "' . \ltrim($n->class, '\\') . '" not found');
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        $fn = $this->ct->methodFn($n->class, $n->method, $n->staticClass);
        if ($fn === '' && !isset($this->callees[$fn])) {
            // no class in the chain declares it (`parent::__construct()` under a parent of an uninstalled package: php
            // never declares such a class, so this never runs): php's Error, as the LLVM build's trap
            $this->raise('Error', $this->lit('Call to undefined method ' . \ltrim($n->class, '\\') . '::' . $n->method . '()'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        if (!isset($this->callees[$fn]) && ($abs = $this->abstractMethod($n->class, $n->method)) !== '') {
            // `$class::m()` over a class set that holds the abstract declaration: php's Error at the site
            $this->raise('Error', $this->lit('Cannot call abstract method ' . $abs . '()'), false);
            $this->start($this->f->newBlock());
            $k = self::kind($n->type);
            return $k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0));
        }
        $fd = $this->callee($fn);
        $raw = $this->takeRefRaw();
        $mark = \count($this->tmpV);
        $post = \count($this->postName);
        $top = $this->slotTop;
        [$sargs, $over] = $this->faSplit($fd, 0, $n->args);
        [$sargs, $drop] = $this->surplusSplit($fd, 0, $sargs);
        $vals = $this->argVals($fd, 0, $sargs, $n->line, true);
        $this->dropSurplus($drop);
        $this->faPush($fd, $n->srcArgc, $over);
        $d = $this->call(self::symbol($fn), $vals, self::methodRetKind($fd) === 'f' ? 'f' : 'i');
        $this->refCheck($post, $top, $n->ownLive);
        $this->truncTmp($mark);
        $this->releaseArgs($sargs, $vals);
        return $this->refResult($fd, $d, $raw);
    }

    /**
     * `$x instanceof T` on a typed object: `$x !== null` when every class it can be is-a T,
     * else a class-id test against those that are. An object local the front end re-typed
     * `cell` at this read (T an interface outside its class) is tested against every class of T.
     */
    /** `$strict`: is_subclass_of, the class itself excluded. */
    /**
     * `$x instanceof C` of a class no package of the program declares (`\Predis\ClientInterface`, an optional cache backend; `\SoapFault` of an extension Manticore lacks):
     * false whatever `$x` is, so the branch it guards is dead and its body (typed against methods that class never had) is
     * not lowered. Only a pure operand: nothing is skipped that could throw or run.
     */
    private function neverInstance(Node $n): bool
    {
        if (!($n instanceof Instanceof_)) {
            return false;
        }
        $c = \ltrim($n->class, '\\');
        $op = $n->operand;
        return !ClassTable::$open && (\str_contains($c, '\\') || !\in_array(\strtolower($c), ['generator', 'fiber', 'weakreference', 'weakmap'], true)) && !$this->ct->has($c) && !$this->ct->isInterface($c) && \strcasecmp($c, 'Closure') !== 0
            && $this->ct->idsOf($c) === [] && $this->instanceIds($c) === []
            && ($op instanceof \Compile\Mir\LoadLocal || $op instanceof PropertyAccess_ && $op->object instanceof \Compile\Mir\LoadLocal)
            && !Type::isClosureLike($op->type) && self::enumOf($op->type) === null;
    }

    private function instanceOf(Instanceof_ $n, bool $strict = false): int
    {
        $op = $n->operand;
        $e = self::enumOf($op->type);
        if ($e !== null) {
            $this->expr($op);
            return $this->kInt($this->enumIsA($e, $n->class) ? 1 : 0);
        }
        if (($op instanceof \Compile\Mir\LoadLocal || $op instanceof \Compile\Mir\StringConst || $op instanceof \Compile\Mir\IntConst || $op instanceof \Compile\Mir\FloatConst)
            && \in_array(self::kind($op->type), ['i', 'f', 's', 'a'], true) && $op->type->class !== 'Ffi\\Ptr') {
            // a scalar / array local or literal (a Monomorphize clone's dead arm): never an instance
            return $this->kInt(0);
        }
        if ((self::kind($op->type) === 'i' || self::kind($op->type) === 'f') && $op->type->class !== 'Ffi\\Ptr' && self::enumOf($op->type) === null) {
            // a computed scalar (`!$x instanceof C` is `(!$x) instanceof C`): evaluated, never an instance
            $this->expr($op);
            return $this->kInt(0);
        }
        if (Type::isClosureLike($op->type)) {
            $o = $this->expr($op);
            if ($this->freshObj($op)) {
                $this->objRelease($o);
            }
            // a call-site shim of a callable literal (`cb('strlen')`, `cb([$o, 'm'])`) is a string / array in php (#806)
            $shim = isset($this->module->callableShims[(string)$op->type->class]);
            return $this->kInt(!$shim && \strcasecmp(\ltrim($n->class, '\\'), 'Closure') === 0 ? 1 : 0);
        }
        if (NativeLib::$building && !$strict) {
            return $this->importInstanceOf($n);
        }
        if ($op instanceof \Compile\Mir\LoadLocal && $op->type->kind === Type::KIND_CELL
            && ($this->localKind[$op->name] ?? '') === 'o' && isset($this->locals[$op->name])) {
            $cands = null;
            $o = $this->locals[$op->name];
        } else {
            $cands = $this->ct->concreteOf($op->type);
            if ($cands === null || $this->freshObj($op)) {
                $this->rejectNode($op);
            }
            $o = $this->expr($op);
        }
        $d = $this->f->newVreg();
        // the class-id test against every class that is-a T, never `$x !== null` from the operand's static type: a
        // loop-carried local is typed from its entry value at the loop head (`$b = $acc; while ($b instanceof Acc) {
        // $b = $b->array; }` reads `$b` as Acc), so the static claim may name a class the object is not
        $ids = $this->instanceIds($n->class, $strict);
        $this->emit(new LirOp('const', $d, [], 0));
        if (\count($ids) === 0) {
            return $d;
        }
        $test = $this->f->newBlock();
        $yes = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $join->id, $test->id));
        $this->start($test);
        $desc = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $desc, [$o], MemoryAbi::OBJECT_DESCRIPTOR_OFFSET));
        $cid = $this->f->newVreg();
        $this->emit(new LirOp('ldh', $cid, [$desc], MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET));
        $this->cidIn($cid, $ids, $yes, $join, [(string)$n->class]);
        $this->start($yes);
        $this->emit(new LirOp('const', $d, [], 1));
        $this->start($join);
        return $d;
    }

    /** php's shutdown destructors for objects still alive when `__main` returns. */
    private function mainExit(): void
    {
        if ($this->fn === '__main' && isset($this->callees[self::SHUTDOWN])) {
            // php runs the shutdown functions before it destroys what is left
            $this->userCall(new \Compile\Mir\Call(self::SHUTDOWN, [], Type::void()));
        }
        if ($this->fn === '__main' && $this->hasDtors) {
            // a destructor that throws here is uncaught: nothing else is destroyed (php bails out)
            $this->stmtLive = [];
            $this->call(ObjectRuntime::DTOR_SWEEP, [], '');
        }
    }

    /**
     * The destructor half of a drop fn (`EmitLlvmRuntime` 2579-2640): once per object
     * (`DTOR_CALLED_MASK`), unregistered, run with the count held +1; resurrected (rc still
     * > 0 after it) → return, and the release does not free. In the shutdown sweep's
     * destructor-only mode nothing past the destructor runs.
     */
    private function dropDtor(LirBuilder $b, int $p, string $dtor): void
    {
        $w = $b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $called = $b->op('and', $w, $b->k(MemoryAbi::DTOR_CALLED_MASK));
        $run = $b->block();
        $skip = $b->block();
        $out = $b->block();
        $members = $b->block();
        $b->cbr('ne', $called, 0, true, $skip, $run);
        $b->at($run);
        $b->call(ObjectRuntime::DTOR_UNREG, [$p], false);
        $b->st($b->addi($b->op('orr', $w, $b->k(MemoryAbi::DTOR_CALLED_MASK)), 1), $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $b->call(self::symbol($dtor), [$p], false);
        $w2 = $b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), -1);
        $b->st($w2, $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
        $s = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $s, [$w2], MemoryAbi::RC_SIGN_SHIFT));
        $rc = $b->f->newVreg();
        $b->emit(new LirOp('asri', $rc, [$s], MemoryAbi::RC_SIGN_SHIFT));
        $alive = $b->block();
        $b->cbr('gt', $rc, 0, true, $out, $alive);
        $b->at($alive);
        $b->br($skip);
        $b->at($skip);
        $b->cbr('ne', $b->ld($b->adr(ObjectRuntime::DTOR_ONLY), 0), 0, true, $out, $members);
        $b->at($out);
        $b->ret();
        $b->at($members);
    }

    /**
     * Descriptors of every instantiated class (`MemoryAbi` record: class id, drop fn, rest 0)
     * and the drop fns: the destructor first, then the class's rc-managed slots in
     * declaration order (php's order).
     * @return LirFunc[]
     */
    public function classFunctions(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        $this->enumData();
        foreach ($this->usedClasses as $c => $_) {
            $cd = $this->ct->classes[$c];
            $b = null;
            $p = -1;
            $dtor = $this->ct->methodFn($c, '__destruct');
            if ($dtor !== '') {
                $b = new LirBuilder($this->ct->dropSym($c));
                $p = $b->param();
                $this->dropDtor($b, $p, $dtor);
            }
            foreach ($cd->propertyNames as $prop) {
                if ($prop === '__mcbuf' && $this->ct->isA($c, 'SplFixedArray')) {
                    // the element buffer dies with the object (EmitLlvmRuntime's isBufSlot): its cells are released then
                    if ($b === null) {
                        $b = new LirBuilder($this->ct->dropSym($c));
                        $p = $b->param();
                    }
                    $b->call(NbufRuntime::FREE, [$b->ld($p, $cd->propertyOffset($prop))], false);
                    continue;
                }
                $bound = $this->isBindable($c, $prop);
                $fl = $this->slotFlavor($c, $prop);
                if ($fl === '' && !$bound) {
                    continue;
                }
                if ($b === null) {
                    $b = new LirBuilder($this->ct->dropSym($c));
                    $p = $b->param();
                }
                $v = $b->ld($p, $cd->propertyOffset($prop));
                if (!$bound) {
                    $this->dropWord($b, $v, $c, $prop, $fl);
                    continue;
                }
                // whatever its type, a bound slot holds a cell word
                $box = $b->block();
                $raw = $b->block();
                $next = $b->block();
                $b->cbr('ne', $this->boundBit($b, $p, $c, $prop), 0, true, $box, $raw);
                $b->at($box);
                $this->dropWord($b, $v, $c, $prop, 'cell');
                $b->br($next);
                $b->at($raw);
                if ($fl !== '') {
                    $this->dropWord($b, $v, $c, $prop, $fl);
                }
                $b->br($next);
                $b->at($next);
            }
            if ($cd->hasBag) {
                if ($b === null) {
                    $b = new LirBuilder($this->ct->dropSym($c));
                    $p = $b->param();
                }
                $b->call(ArrayRuntime::RELEASE, [$b->ld($p, $cd->bagOffset())], false);
            }
            $desc = \pack('P', $cd->classId) . \str_repeat("\0", ClassTable::descriptorSize() - 8)
                . \pack('P', ObjectRuntime::poolClass($cd->instanceSize())) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0);
            $sym = $this->ct->descSym($c);
            $this->ptrData[$sym] = $desc;
            if ($b !== null) {
                $b->ret();
                $out[] = $b->f;
                $this->relocs[$sym] = [MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET => $this->ct->dropSym($c)];
            }
            $inv = $this->invokeThunk($c);
            if ($inv !== '') {
                $this->relocs[$sym][self::thunkAt()] = $inv;
            }
            $cct = $this->ccTable($c, 'nrt_cct_' . (string)$cd->classId, $this->ccClassRows($c), $dtor !== '');
            if ($cct !== '') {
                $this->relocs[$sym][ClassTable::ccAt()] = $cct;
            }
        }
        foreach ($this->closureFunctions() as $cf) {
            $out[] = $cf;
        }
        foreach ($this->genDropFunctions() as $gf) {
            $out[] = $gf;
        }
        foreach ($this->reflRecords() as $rf) {
            $out[] = $rf;
        }
        return $out;
    }
    // ── object views: the printers' builtins (M4 slice 1) ─────────────

    /** @var array<string, bool> per-program helpers {@see lateFunctions} must emit */
    private array $late = [];

    private const OVIEW = 'nrt_oview';
    private const CARR = 'nrt_carr';
    /** `nrt_hview(p)`: {@see OVIEW} read through the get hooks (virtual hooked properties included): get_object_vars / foreach */
    private const HVIEW = 'nrt_hview';
    /** the json walker's object writer ({@see JsonRuntime::viewFunction}): asked for by `__mc_json_walk` */
    private const JVIEW = JsonRuntime::VIEW;
    /** The functions whose `(array)` of an object is php's get_object_vars / json walk: through the hooks */
    private const HOOKED_VIEWS = ['__mc_public_object_vars', '__mc_scoped_object_vars', '__nat_object_vars', '__mc_json_props'];
    /** The `(array)` cast {@see objPropsView} builds: php's walk reads it through the hooks */
    private ?\Compile\Mir\Cast $hookedCast = null;
    private const ENAME = 'nrt_ename';
    private const CLONE = 'nrt_clone';
    /** @var array<string, bool> classes a `clone` may copy ({@see cloneFunction}) */
    private array $cloneClasses = [];

    /**
     * Object builtins of the prelude printers and reflection-free helpers: `__mir_obj_bag` (no class here
     * has a bag: empty), `__mir_object_class_id`, `__mir_enum_name`, `__mir_prop_inited`, `get_class` /
     * `spl_object_id` of a cell; -1 when `$n` is none.
     */
    private function objBuiltin(\Compile\Mir\Call $n): int
    {
        $name = $n->function;
        $a = $n->args;
        if (\count($a) < 1) {
            return -1;
        }
        $k = self::kind($a[0]->type);
        if (($name === 'count' || $name === 'sizeof') && \count($a) === 1 && $k === 'o') {
            return $this->countObj($a[0]);
        }
        if (($name === '__mir_init_map_ptr' || $name === '__mir_init_map_words') && \count($a) === 1 && ($k === 'o' || $k === 'c')) {
            // the lazy-object primitives (prelude/reflection.php): the address / word count of the object's init map, 0 without
            // one; the count carries the bound words that follow them ({@see \Compile\Mir\ClassDef::boundMapAt}) from bit 8 up
            $p = $this->objOperand($a[0]);
            $cid = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            $d = $this->f->newVreg();
            $this->emit(new LirOp('const', $d, [], 0));
            $join = $this->f->newBlock();
            foreach ($this->ct->classes as $cd) {
                if ($cd->initMapWords <= 0) {
                    continue;
                }
                $y = $this->f->newBlock();
                $no = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($cd->classId)], 0, false, '', 'eq', $y->id, $no->id));
                $this->start($y);
                $this->emit(new LirOp('mov', $d, [$name === '__mir_init_map_ptr' ? $this->aluK('addi', $p, $cd->initMapOffset) : $this->kInt($cd->initMapWords | $cd->boundMapWords << 8)]));
                $this->br($join);
                $this->start($no);
            }
            $this->br($join);
            $this->start($join);
            $this->dropOperand($a[0], $p);
            return $d;
        }
        if ($name === '__mir_obj_bag') {
            return $this->objBag($a[0]);
        }
        if ($name === '__mir_enum_name') {
            $e = self::enumOf($a[0]->type);
            if ($e !== null) {
                $ord = $this->expr($a[0]);
                $tab = $this->adrSym($this->enumTable($e, 'fqn'));
                $at = $this->f->newVreg();
                $this->emit(new LirOp('add', $at, [$tab, $this->aluK('lsli', $ord, 3)]));
                return $this->ldw($at, 0);
            }
            if ($k !== 'c') {
                $this->dropOperand($a[0], $this->objOperand($a[0]));
                return $this->lit('');
            }
            $c = $this->cellOf($a[0]);
            $this->late[self::ENAME] = true;
            $d = $this->call(self::ENAME, [$c], 's');
            if ($this->cellOwned($a[0])) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $isCid = $name === '__mir_object_class_id';
        $isId = $name === 'spl_object_id' && $k === 'c';
        $isCls = $name === 'get_class' && ($k === 'c' || ($k === 'o' && !Type::isClosureLike($a[0]->type)));
        if ($isCid || $isId || $isCls) {
            $p = $this->objOperand($a[0]);
            if ($isId) {
                $d = $this->objHandle($p);
            } else {
                $d = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
                if ($isCls) {
                    $this->rt->needsCname = true;
                    $d = $this->call(CellRuntime::CNAME, [$d], 's');
                }
            }
            $this->dropOperand($a[0], $p);
            return $d;
        }
        if ($name === 'method_exists' && \count($a) === 2 && $a[1] instanceof \Compile\Mir\StringConst
            && !(self::kind($a[0]->type) === 's' && !($a[0] instanceof \Compile\Mir\StringConst) && isset($this->callees[self::METHOD_EXISTS_DYN]))) {
            return $this->methodExists($a[0], $a[1]->value, $n);
        }
        if ($name === 'method_exists' && \count($a) === 2 && !self::hasSpread($a) && isset($this->callees[self::METHOD_EXISTS_DYN])) {
            return $this->methodExistsDyn($n);
        }
        if ($name === '__mir_prop_inited' && \count($a) === 2 && $a[1] instanceof \Compile\Mir\StringConst && $k === 'o') {
            $c = $this->objClass($a[0]);
            $prop = $a[1]->value;
            $cd = $this->ct->classes[$c];
            $o = $this->expr($a[0]);
            $bit = $cd->initMapBit($prop);
            if ($bit < 0) {
                $d = $this->kInt(1);
            } else {
                $w = $this->initedWord($c, $prop, $o);
                $t = $this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS));
                $d = $this->f->newVreg();
                $this->emit(new LirOp('cset', $d, [$t], 0, true, '', 'ne'));
            }
            if ($this->freshObj($a[0])) {
                $this->objRelease($o);
            }
            return $d;
        }
        return -1;
    }

    /**
     * spl_object_id of object `$p`: its handle. An enum case's singleton gets one at its first observation
     * (static data carries 0; var_dump programs mint them as cases are touched, {@see enumTouchOrd}).
     */
    private function objHandle(int $p): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('ld', $d, [$p], MemoryAbi::OBJECT_HANDLE_OFFSET));
        $mint = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$d], 0, true, '', 'eq', $mint->id, $done->id));
        $saved = $this->enterCold($mint);
        $this->call(ObjectRuntime::HANDLE, [$p], '');
        $this->emit(new LirOp('ld', $d, [$p], MemoryAbi::OBJECT_HANDLE_OFFSET));
        $this->br($done);
        $this->cur = $saved;
        $this->start($done);
        return $d;
    }

    /** Does class `$c` (or enum) have method `$m` (php: case-insensitive)? */
    private function hasMethod(string $c, string $m): bool
    {
        $lm0 = \strtolower($m);
        if ((\strcasecmp($c, 'Closure') === 0 || \str_starts_with($c, '__closure_')) && \in_array($lm0, ['bind', 'bindto', 'call', 'fromcallable', '__invoke', '__construct'], true)) {
            return true;
        }
        $en = self::enumNamed($c);
        if ($en !== null && \in_array($lm0, $en->backing === '' ? ['cases'] : ['cases', 'from', 'tryfrom'], true)) {
            // an enum's built-ins
            return true;
        }
        if (!$this->ct->has($c)) {
            return false;
        }
        if ($this->ct->resolve($c, $m) !== '') {
            return true;
        }
        $lm = \strtolower($m);
        for ($k = $c; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
            foreach ($this->ct->classes[$k]->methodNames as $mn => $_) {
                if (\strtolower((string)$mn) === $lm) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * `method_exists($x, 'm')`: a class-name literal folds; an object is tested by class id against the classes
     * that have the method. ponytail: a cell that holds no object (a class name in a `mixed`) raises.
     */
    private function methodExists(Node $x, string $m, \Compile\Mir\Call $site): int
    {
        if ($x instanceof \Compile\Mir\StringConst) {
            return $this->kInt($this->hasMethod(\ltrim($x->value, '\\'), $m) ? 1 : 0);
        }
        $e = self::enumOf($x->type);
        if ($e !== null) {
            $this->expr($x);
            return $this->kInt($this->hasMethod($e->name, $m) || \in_array(\strtolower($m), $e->backing === '' ? ['cases'] : ['cases', 'from', 'tryfrom'], true) ? 1 : 0);
        }
        if (Type::isClosureLike($x->type)) {
            $o = $this->expr($x);
            if ($this->freshObj($x)) {
                $this->objRelease($o);
            }
            return $this->kInt($this->hasMethod('Closure', $m) ? 1 : 0);
        }
        $k = self::kind($x->type);
        if ($k !== 'o' && $k !== 'c') {
            $this->reject('method_exists of', $x->type->toString());
        }
        /** @var int[] $ids */
        $closureConstructor = \strcasecmp($m, '__construct') === 0;
        $ids = $closureConstructor && $this->ct->closureId > 0 ? [$this->ct->closureId] : [];
        foreach ($this->ct->classes as $c => $cd) {
            if ($this->hasMethod((string)$c, $m)) {
                $ids[] = $cd->classId;
            }
        }
        foreach (self::$enumDefs as $en) {
            if (!$this->ct->has($en->name) && \in_array(\strtolower($m), $en->backing === '' ? ['cases'] : ['cases', 'from', 'tryfrom'], true)) {
                $ids[] = $en->classId;
            }
        }
        $d = $this->f->newVreg();
        $fin = null;
        if ($k === 'c' && !isset($this->callees[self::METHOD_EXISTS_CLS])) {
            // (a body the demand did not reach for, internal code: an object is all it is handed)
            $c = $this->cellOf($x);
            $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'ne', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->raise('Error', $this->lit('method_exists() of a non-object mixed value is not supported natively'), false);
            $this->cur = $saved;
            $this->start($ok);
            $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        } elseif ($k === 'c') {
            $c = $this->cellOf($x);
            $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t, $this->kInt(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT)], 0, false, '', 'ne', $bad->id, $ok->id));
            $this->start($bad);
            // not an object: a class name (the classes that have the method, by name), else php's TypeError
            /** @var string[] $names */
            $names = $closureConstructor ? ['closure'] : [];
            foreach ($this->ct->classes as $cn => $cd) {
                if ($this->hasMethod((string)$cn, $m)) {
                    $names[] = \strtolower(\ltrim($cd->display(), '\\'));
                }
            }
            $tmp = '__me' . (string)$this->kfN++;
            $this->localKind[$tmp] = 'c';
            $this->locals[$tmp] = $c;
            $this->emit(new LirOp('mov', $d, [$this->userCall($this->synth(self::METHOD_EXISTS_CLS, [new \Compile\Mir\LoadLocal($tmp, Type::cell()),
                new \Compile\Mir\StringConst(\implode('|', $names), Type::string_())], Type::bool_(), $site))]));
            if ($this->cellOwned($x)) {
                $this->cellDrop($c);
            }
            $fin = $this->f->newBlock();
            $this->br($fin);
            $this->start($ok);
            $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        } else {
            $p = $this->expr($x);
        }
        $this->emit(new LirOp('const', $d, [], 0));
        if ($ids !== []) {
            $test = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $test->id));
            $this->start($test);
            $cid = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            \sort($ids);
            $sym = 'nrt_isa_' . self::tabHash($ids);
            $bytes = '';
            foreach ($ids as $id) {
                $bytes .= \pack('P', $id);
            }
            $this->data[$sym] = $bytes;
            $this->emit(new LirOp('mov', $d, [$this->call(ObjectRuntime::CID_IN, [$cid, $this->adrSym($sym), $this->kInt(\count($ids))], 'i')]));
            $this->start($join);
        }
        $this->dropOperand($x, $p);
        if ($fin !== null) {
            $this->start($fin);
        }
        return $d;
    }

    /** `method_exists($x, $m)` with a run-time method name (prelude/native/reflection.php). */
    public const METHOD_EXISTS_DYN = '__nat_method_exists_dyn';

    /**
     * `method_exists($x, $m)`, `$m` known at run time only: the prelude helper over a table of every class's methods
     * (`\n<class>|<method>|…|`, lower-cased, inherited ones and an enum's built-ins included).
     */
    private function methodExistsDyn(\Compile\Mir\Call $n): int
    {
        $tab = '';
        foreach ($this->ct->classes as $c => $cd) {
            /** @var array<string, bool> $ms */
            $ms = [];
            for ($k = (string)$c, $g = 0; $k !== '' && $this->ct->has($k) && $g < 64; $k = $this->ct->classes[$k]->parent, $g++) {
                foreach ($this->ct->classes[$k]->methodNames as $mn => $_) {
                    $ms[\strtolower((string)$mn)] = true;
                }
            }
            $en = self::$enumDefs[(string)$c] ?? null;
            foreach ($en === null ? [] : ($en->backing === '' ? ['cases'] : ['cases', 'from', 'tryfrom']) as $bm) {
                $ms[$bm] = true;
            }
            $tab .= "\n" . \strtolower(\ltrim($cd->display(), '\\')) . '|' . \implode('|', \array_keys($ms)) . '|';
        }
        foreach (self::$enumDefs as $en) {
            if ($this->ct->has($en->name)) {
                continue;
            }
            $tab .= "\n" . \strtolower(\ltrim($en->name, '\\')) . '|' . ($en->backing === '' ? 'cases|' : 'cases|from|tryfrom|');
        }
        $fd = $this->callees[self::METHOD_EXISTS_DYN];
        return $this->userCall($this->synth(self::METHOD_EXISTS_DYN, [$n->args[0], $n->args[1], new \Compile\Mir\StringConst($tab, Type::string_())], $fd->returnType, $n));
    }

    /** `method_exists($v, 'm')` of a mixed value that holds no object (prelude/native/reflection.php). */
    public const METHOD_EXISTS_CLS = '__nat_method_exists_cls';

    /** The object pointer under operand `$n` (an object, or a cell the caller knows holds one; an enum's singleton). */
    private function objOperand(Node $n): int
    {
        $e = self::enumOf($n->type);
        if ($e !== null) {
            return $this->enumCase($e, $this->expr($n));
        }
        $k = self::kind($n->type);
        if ($k === 'o') {
            return $this->expr($n);
        }
        if ($k !== 'c') {
            $this->reject('object operand', $n->type->toString());
        }
        return $this->aluK('andi', $this->cellOf($n), MemoryAbi::CELL_PAYLOAD_MASK);
    }

    /** Give back the +1 an {@see objOperand} temp carried (a fresh object, an owned cell). */
    private function dropOperand(Node $n, int $p): void
    {
        if (self::enumOf($n->type) !== null) {
            return;
        }
        if (self::kind($n->type) === 'o' && $this->freshObj($n)) {
            $this->objRelease($p);
        } elseif (self::kind($n->type) === 'c' && $this->cellOwned($n)) {
            $this->cellDrop($this->boxPayloadOf($p));
        }
    }

    /** The OBJ cell of object pointer `$p` (to drop an owned cell after its payload was used). */
    private function boxPayloadOf(int $p): int
    {
        return $this->boxPayload($p, MemoryAbi::CELL_TAG_OBJ);
    }

    /**
     * `(array)` of cell `$c` when a date class (one with `__mcJson`, its public state) may be in it: per such class the
     * state, anything else the generic view. null when no compiled class has the method.
     */
    private function jsonView(int $c): ?int
    {
        /** @var array<int, string> $fns class id → its __mcJson */
        $fns = [];
        foreach ($this->ct->classes as $cn => $cd) {
            $fn = $this->ct->resolve((string)$cn, '__mcJson') !== '' ? $this->ct->methodFn((string)$cn, '__mcJson') : '';
            if ($fn !== '' && isset($this->callees[$fn])) {
                $fns[$cd->classId] = $fn;
            }
        }
        if ($fns === []) {
            return null;
        }
        $d = $this->f->newVreg();
        $obj = $this->f->newBlock();
        $rest = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $obj->id, $rest->id));
        $this->start($obj);
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $cid = $this->ldw($this->ldw($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        foreach ($fns as $id => $fn) {
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($id)], 0, false, '', 'eq', $hit->id, $next->id));
            $this->start($hit);
            $this->emit(new LirOp('mov', $d, [$this->callMethod($fn, $p, [], $this->stmtLive)]));
            $this->br($join);
            $this->start($next);
        }
        $this->br($rest);
        $this->start($rest);
        $v = $this->call(self::CARR, [$c], 'i');
        $this->emit(new LirOp('mov', $d, [$v]));
        $this->start($join);
        return $d;
    }

    /** `(array)` of an object, an enum value or a cell: php's property view ({@see OVIEW}), a fresh array. */
    private function arrayView(\Compile\Mir\Cast $n): int
    {
        $op = $n->operand;
        $plain = $n !== $this->hookedCast && !\in_array($this->fd->name, self::HOOKED_VIEWS, true);
        if (NativeLib::$building && $plain) {
            // (a class may answer it its own way: a date)
            return $this->importCall('a', '', [$op], [], $n->type, $n);
        }
        if (self::kind($op->type) === 'c') {
            $c = $this->cellOf($op);
            $this->late[self::CARR] = true;
            $this->late[self::OVIEW] = true;
            if ($n === $this->hookedCast || \in_array($this->fd->name, self::HOOKED_VIEWS, true)) {
                // an object through the hooked view, anything else as `(array)`
                $this->late[self::HVIEW] = true;
                $d = $this->f->newVreg();
                $ob = $this->f->newBlock();
                $nb = $this->f->newBlock();
                $jn = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ob->id, $nb->id));
                $this->start($ob);
                $hv = $this->call(self::HVIEW, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)], 'i');
                $this->emit(new LirOp('mov', $d, [$hv]));
                $this->br($jn);
                $this->start($nb);
                $v = $this->call(self::CARR, [$c], 'i');
                $this->emit(new LirOp('mov', $d, [$v]));
                $this->start($jn);
            } else {
                $d = $this->jsonView($c);
                if ($d === null) {
                    $d = $this->call(self::CARR, [$c], 'i');
                }
            }
            if ($this->cellOwned($op)) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $cls = $op->type->class ?? '';
        $json = $cls !== '' && $this->ct->has($cls) && $this->ct->resolve($cls, '__mcJson') !== '' ? $this->ct->methodFn($cls, '__mcJson') : '';
        if ($json !== '' && isset($this->callees[$json])) {
            // `(array)` of a date is php's public state, not the slots that hold it (EmitLlvm emitDeclaredPropsArray).
            // ponytail: a date through a cell views its slots
            return $this->userCall(new \Compile\Mir\Call($json, [$op], $this->callees[$json]->returnType));
        }
        // get_object_vars (its stdlib / prelude bodies) and a plain object's foreach read through the get hooks
        $hooked = $n === $this->hookedCast || \in_array($this->fd->name, self::HOOKED_VIEWS, true);
        $p = $this->objOperand($op);
        $this->late[self::OVIEW] = true;
        if ($hooked) {
            $this->late[self::HVIEW] = true;
        }
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        $go = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $join->id, $go->id));
        $this->start($go);
        $v = $this->call($hooked ? self::HVIEW : self::OVIEW, [$p], 'i');
        $this->emit(new LirOp('mov', $d, [$v]));
        $this->start($join);
        $this->dropOperand($op, $p);
        return $d;
    }

    /** @return LirFunc[] the per-program helpers the lowered code asked for (before {@see classFunctions}) */
    public function lateFunctions(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        if (isset($this->late[self::CARR])) {
            $out[] = $this->carrFunction();
        }
        if (isset($this->late[self::OVIEW])) {
            $out[] = $this->oviewFunction();
        }
        if (isset($this->late[self::HVIEW])) {
            $out[] = $this->oviewFunction(true);
        }
        if (isset($this->late[self::JVIEW])) {
            $out[] = (new JsonRuntime($this->rt))->viewFunction($this->jviewClasses());
        }
        if (isset($this->late[self::ENAME])) {
            $out[] = $this->enameFunction();
        }
        if ($this->cloneClasses !== []) {
            $out[] = $this->cloneFunction();
        }
        foreach ($this->bagFunctions() as $bf) {
            $out[] = $bf;
        }
        foreach ($this->genResumes as $rf) {
            $out[] = $rf;
        }
        return $out;
    }

    /**
     * The classes the json walker writes from their slots ({@see JsonRuntime::viewFunction}): user classes whose json is
     * their public properties as stored — no JsonSerializable, enum, dynamic-property bag, property hook, virtual or
     * enum-typed property, at least one public property. Every other class takes `__mc_json_props`.
     * @return list<array{0: int, 1: list<array{0: string, 1: int, 2: int, 3: int, 4: int}>}>
     */
    private function jviewClasses(): array
    {
        $out = [];
        foreach ($this->usedClasses as $c => $_) {
            $cd = $this->ct->classes[$c];
            if ($cd->isPreludeClass || $cd->hasBag || $cd->propHooks !== [] || $cd->virtualProps !== [] || $this->ct->isA($c, 'JsonSerializable')
                || $this->ct->isA($c, 'UnitEnum') || $this->ct->isA($c, 'Throwable') || $this->ct->resolve($c, '__mcJson') !== '') {
                continue;
            }
            /** @var list<array{0: string, 1: int, 2: int, 3: int, 4: int}> $props */
            $props = [];
            $ok = true;
            foreach ($cd->propertyNames as $prop) {
                $pm = $cd->propertyMeta[$prop] ?? null;
                if ($pm !== null && $pm->visibility !== 'public' && $pm->visibility !== '') {
                    continue;
                }
                if ($this->isBindable($c, $prop)) {
                    // ponytail: a class of a library takes `__mc_json_props`; a bound test in JsonRuntime if json of one is slow
                    $ok = false;
                    break;
                }
                $pt = $this->slotType($c, $prop);
                $k = self::kind($pt);
                if (self::enumOf($pt) !== null || $cd->propertyOffset($prop) < 0 || $cd->propertyWidth($prop) !== 8) {
                    $ok = false;
                    break;
                }
                $hint = match ($k) {
                    'i' => $pt->kind === Type::KIND_BOOL ? MemoryAbi::ARRAY_ELEM_HINT_BOOL : MemoryAbi::ARRAY_ELEM_HINT_INT,
                    'f' => MemoryAbi::ARRAY_ELEM_HINT_FLOAT,
                    's' => MemoryAbi::ARRAY_ELEM_HINT_STR,
                    'a' => MemoryAbi::ARRAY_ELEM_HINT_ARR,
                    'o' => MemoryAbi::ARRAY_ELEM_HINT_OBJ,
                    default => MemoryAbi::ARRAY_ELEM_HINT_CELL,
                };
                $bit = $cd->initMapBit($prop);
                $props[] = [$cd->propDisplayName($prop), $cd->propertyOffset($prop), $hint,
                    $bit >= 0 ? $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS) : -1,
                    $bit >= 0 ? 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS) : 0];
            }
            if ($ok && $props !== []) {
                $out[] = [$cd->classId, $props];
            }
        }
        return $out;
    }

    /**
     * `nrt_carr(c)` → `(array)` of a cell, fresh: an object's view, an array (+1), null → [], a scalar → `[scalar]`.
     */
    private function carrFunction(): LirFunc
    {
        $b = new LirBuilder(self::CARR);
        $c = $b->param();
        $t = $b->f->newVreg();
        $b->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $p = $b->op('and', $c, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
        $isO = $b->block();
        $notO = $b->block();
        $b->cbr('eq', $t, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT), false, $isO, $notO);
        $b->at($isO);
        $b->ret($b->call(self::OVIEW, [$p]));
        $b->at($notO);
        $isA = $b->block();
        $notA = $b->block();
        $b->cbr('eq', $t, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT), false, $isA, $notA);
        $b->at($isA);
        $b->call(ArrayRuntime::RETAIN, [$p], false);
        $b->ret($p);
        $b->at($notA);
        $isN = $b->block();
        $one = $b->block();
        $b->cbr('eq', $c, $b->k(MemoryAbi::CELL_NULL), false, $isN, $one);
        $b->at($isN);
        $b->ret($b->k(0));
        $b->at($one);
        $b->call(CellRuntime::RETAIN, [$c], false);
        $a = $b->call(ArrayRuntime::APPEND, [$b->k(0), $c]);
        $this->stampB($b, $a, MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $b->ret($a);
        return $b->f;
    }

    private function stampB(LirBuilder $b, int $a, int $hint): void
    {
        $fl = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(~MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $b->st($b->op('orr', $fl, $b->k($hint)), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
    }

    /**
     * `nrt_oview(p)` → php's `(array)` of object `p`, fresh: its declared properties in order, initialized
     * ones only, keyed `p` / `"\0*\0p"` (protected) / `"\0Class\0p"` (private), every value a counted cell;
     * an enum case `['name' => …, 'value' => …]`. One arm per instantiated class and boxed enum.
     */
    private function oviewFunction(bool $hooked = false): LirFunc
    {
        $b = new LirBuilder($hooked ? self::HVIEW : self::OVIEW);
        $p = $b->param();
        $cid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $def = $b->block();
        $arms = [];
        foreach ($this->usedClasses as $c => $_) {
            $arms[$this->ct->classes[$c]->classId] = $b->block();
        }
        self::classTree($b, $cid, $arms, $def);
        foreach ($this->usedClasses as $c => $_) {
            $cd = $this->ct->classes[$c];
            $b->at($arms[$cd->classId]);
            /** @var string[] $props */
            $props = [];
            foreach ($cd->propertyNames as $prop) {
                // the prelude Throwables' backtrace columns are the runtime's, not php properties; a virtual property
                // is in the hooked view only (through its get hook)
                $get = $hooked ? ($cd->propHooks[$prop]['get'] ?? '') : '';
                if ((!isset($cd->virtualProps[$prop]) || $get !== '') && !($this->ct->isA($c, 'Throwable') && \in_array($prop, ['traceNames', 'traceLines', 'traceFiles', 'traceArgs'], true))) {
                    $props[] = $prop;
                }
            }
            if ($props === []) {
                if ($cd->hasBag) {
                    $bag = $b->ld($p, $cd->bagOffset());
                    $b->call(ArrayRuntime::RETAIN, [$bag], false);
                    $b->ret($bag);
                } else {
                    $b->ret($b->k(0));
                }
                continue;
            }
            $a = $b->f->newVreg();
            $b->mov($a, $b->call(ArrayRuntime::ALLOC, [$b->k(\count($props)), $b->k(1)]));
            // no key php reads as an int (`"0"`): each entry written in place, the next slot after the last one set (an
            // unset typed property is skipped), instead of a find-then-push per key; the keys are distinct immortal literals
            $direct = true;
            foreach ($props as $prop) {
                if (\Compile\Mir\Type::isIntKey($this->propKey($cd, $c, $prop))) {
                    $direct = false;
                }
            }
            $q = $b->f->newVreg();
            $b->mov($q, $b->addi($a, MemoryAbi::ARRAY_HEADER_SIZE));
            $j = $b->k(0);
            foreach ($props as $prop) {
                $skip = null;
                $bit = $cd->initMapBit($prop);
                if ($bit >= 0) {
                    $w = $b->ld($p, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
                    if ($this->isBindable($c, $prop)) {
                        $w = $b->op('orr', $w, $b->ld($p, $cd->boundMapAt($bit)));
                    }
                    $t = $b->op('and', $w, $b->k(1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)));
                    $set = $b->block();
                    $skip = $b->block();
                    $b->cbr('eq', $t, 0, true, $skip, $set);
                    $b->at($set);
                }
                $get = $hooked ? ($cd->propHooks[$prop]['get'] ?? '') : '';
                $v = $get !== '' ? $this->hookCell($b, $get, $p, $a) : $this->slotView($b, $p, $c, $prop);
                $key = $this->litB($b, $this->propKey($cd, $c, $prop));
                if ($direct) {
                    $b->st($b->k(MemoryAbi::ARRAY_KIND_STRING), $q, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET);
                    $b->st($key, $q, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET);
                    $b->st($v, $q, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET);
                    $b->addi($q, MemoryAbi::ARRAY_ENTRY_SIZE, $q);
                    $b->addi($j, 1, $j);
                    $b->st($j, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
                } else {
                    $b->mov($a, $b->call(ArrayRuntime::SET_S, [$a, $key, $v]));
                }
                if ($skip !== null) {
                    $b->br($skip);
                    $b->at($skip);
                }
            }
            $done = $b->block();
            $some = $b->block();
            $b->cbr('eq', $a, 0, true, $done, $some);
            $b->at($some);
            $this->stampB($b, $a, MemoryAbi::ARRAY_ELEM_HINT_CELL);
            $b->br($done);
            $b->at($done);
            if ($cd->hasBag) {
                // php lists the declared properties, then the dynamic ones
                $u = $b->call(ArrayRuntime::UNION, [$a, $b->ld($p, $cd->bagOffset())]);
                $b->call(ArrayRuntime::RELEASE, [$a], false);
                $b->mov($a, $u);
            }
            $b->ret($a);
        }
        $b->at($def);
        foreach ($this->usedEnums as $en => $_) {
            $e = self::$enumDefs[$en];
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $cid, $b->k($e->classId), false, $y, $n);
            $b->at($y);
            $ord = $b->ld($p, self::ENUM_ORD);
            $a = $b->f->newVreg();
            $b->mov($a, $b->call(ArrayRuntime::ALLOC, [$b->k(2), $b->k(1)]));
            $props = $e->backing === '' ? ['name'] : ['name', 'value'];
            foreach ($props as $prop) {
                $tab = $b->adr($this->enumTable($e, $prop));
                $off = $b->f->newVreg();
                $b->emit(new LirOp('lsli', $off, [$ord], 3));
                $w = $b->ld($b->op('add', $tab, $off), 0);
                $v = $prop === 'value' && $e->backing === 'int' ? $this->intCellB($b, $w)
                    : $b->op('orr', $w, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR)));
                $b->mov($a, $b->call(ArrayRuntime::SET_S, [$a, $this->litB($b, $prop), $v]));
            }
            $this->stampB($b, $a, MemoryAbi::ARRAY_ELEM_HINT_CELL);
            $b->ret($a);
            $b->at($n);
        }
        $b->ret($b->k(0));
        return $b->f;
    }

    /** php's `(array)` key of property `$prop` of class `$c`: bare when public, `\0*\0p` protected, `\0Decl\0p` private. */
    private function propKey(\Compile\Mir\ClassDef $cd, string $c, string $prop): string
    {
        $pm = $cd->propertyMeta[$prop] ?? null;
        $name = $cd->propDisplayName($prop);
        if ($pm === null || $pm->visibility === 'public' || $pm->visibility === '') {
            return $name;
        }
        if ($pm->visibility === 'protected') {
            return "\0*\0" . $name;
        }
        $decl = $pm->declaringClass !== '' ? $pm->declaringClass : $c;
        return "\0" . \ltrim($this->ct->has($decl) ? $this->ct->classes[$decl]->display() : $decl, '\\') . "\0" . $name;
    }

    /** An immortal literal's data pointer inside a generated helper. */
    private function litB(LirBuilder $b, string $s): int
    {
        return $b->adr($this->litSym($s), MemoryAbi::STRING_HEADER_SIZE);
    }

    /** Int `$w` as a cell (a BIGINT box past 48 bits). */
    private function intCellB(LirBuilder $b, int $w): int
    {
        $out = $b->f->newVreg();
        $s = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $s, [$w], 16));
        $x = $b->f->newVreg();
        $b->emit(new LirOp('asri', $x, [$s], 16));
        $fit = $b->block();
        $big = $b->block();
        $done = $b->block();
        $b->cbr('eq', $x, $w, false, $fit, $big);
        $b->at($fit);
        $b->mov($out, $b->op('orr', $b->op('and', $w, $b->k(MemoryAbi::CELL_PAYLOAD_MASK)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT))));
        $b->br($done);
        $b->at($big);
        $b->mov($out, $b->call(CellRuntime::BOX_BIG, [$w]));
        $b->at($done);
        return $out;
    }

    /**
     * The value get hook `$fn` answers for object `$p`, as an owned cell; an exception gives back the view being
     * built (`$a`) and returns 0 with it pending.
     */
    private function hookCell(LirBuilder $b, string $fn, int $p, int $a): int
    {
        $fd = $this->callees[$fn] ?? null;
        if ($fd === null) {
            throw new \RuntimeException('native: ' . $fn . ': unsupported get hook in an object view (not reached)');
        }
        $rt = $fd->returnType;
        $k = self::kind($rt);
        if ($k === 'f') {
            $fv = $b->f->newFvreg();
            $b->emit(new LirOp('call', $fv, [$p], 0, false, self::symbol($fn)));
        } else {
            $r = $b->call(self::symbol($fn), [$p]);
        }
        $land = $b->block();
        $cont = $b->block();
        $b->chkexc($land, $cont);
        $b->at($land);
        $b->call(ArrayRuntime::RELEASE, [$a], false);
        $b->ret($b->k(0));
        $b->at($cont);
        if ($k === 'f') {
            return $b->call(CellRuntime::BOX_F, [$fv]);
        }
        if ($k === 'c') {
            return $r;
        }
        if ($k === 'i' || self::enumOf($rt) !== null) {
            return $this->slotCell($b, $r, $rt);
        }
        if ($k === 'a') {
            return $this->tagB($b, $r, MemoryAbi::CELL_TAG_ARRAY);
        }
        if ($k !== 's' && $k !== 'o') {
            throw new \RuntimeException('native: ' . $fn . ': unsupported get hook result in an object view : ' . $rt->toString());
        }
        // a fresh string / object: moved into the cell; null (0, a `?string`'s Runtime::NULL_STR) is the null cell
        $out = $b->f->newVreg();
        $b->mov($out, $b->k(MemoryAbi::CELL_NULL));
        $yes = $b->block();
        $done = $b->block();
        $b->cbr('ne', $r, 0, true, $yes, $done);
        $b->at($yes);
        if ($k === 's') {
            $this->data[Runtime::NULL_STR] = Runtime::literal('');
            $str = $b->block();
            $b->cbr('ne', $r, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE), false, $str, $done);
            $b->at($str);
        }
        $b->mov($out, $this->tagB($b, $r, $k === 's' ? MemoryAbi::CELL_TAG_PTR : MemoryAbi::CELL_TAG_OBJ));
        $b->at($done);
        return $out;
    }

    /** Slot `$c::$prop` of object `$p`, which holds a value, as a counted cell. */
    private function slotView(LirBuilder $b, int $p, string $c, string $prop): int
    {
        if (!$this->isBindable($c, $prop)) {
            return $this->slotCell($b, $b->ld($p, $this->slotOf($c, $prop)), $this->slotType($c, $prop));
        }
        $w = $b->ld($p, $this->plainOf($c, $prop));
        $d = $b->f->newVreg();
        $box = $b->block();
        $raw = $b->block();
        $done = $b->block();
        $b->cbr('ne', $this->boundBit($b, $p, $c, $prop), 0, true, $box, $raw);
        $b->at($box);
        $b->mov($d, $this->slotCell($b, $w, Type::cell()));
        $b->br($done);
        $b->at($raw);
        $b->mov($d, $this->slotCell($b, $w, $this->plainType($c, $prop)));
        $b->br($done);
        $b->at($done);
        return $d;
    }

    /** Property word `$w` of declared type `$pt` as a counted cell (the slot keeps its own reference). */
    private function slotCell(LirBuilder $b, int $w, Type $pt): int
    {
        $pk = self::kind($pt);
        $e = self::enumOf($pt);
        if ($e !== null) {
            $this->usedEnums[$e->name] = true;
            $base = $b->adr('nrt_enum_' . (string)$e->classId);
            $off = $b->op('mul', $w, $b->k(self::ENUM_REC));
            return $this->tagB($b, $b->addi($b->op('add', $base, $off), 8), MemoryAbi::CELL_TAG_OBJ);
        }
        if ($pk === 'c') {
            if (Program::$refCells) {
                // php: a reference nobody else holds is a plain value in the view
                return $b->call(ArrayRuntime::ELEM_DUP, [$w, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)]);
            }
            $b->call(CellRuntime::RETAIN, [$w], false);
            return $w;
        }
        if ($pk === 'f') {
            $d = $b->f->newFvreg();
            $b->emit(new LirOp('bitsf', $d, [$w]));
            return $b->call(CellRuntime::BOX_F, [$d]);
        }
        if ($pk === 'i') {
            if ($pt->kind === Type::KIND_BOOL) {
                return $b->op('orr', $b->op('and', $w, $b->k(1)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL)));
            }
            return $this->intCellB($b, $w);
        }
        if ($pk === 'a') {
            // native `[]` is NULL: an ARRAY cell with payload 0 is the empty array
            $b->call(ArrayRuntime::RETAIN, [$w], false);
            $ec = self::enumCellsOf($pt, Type::vec(Type::cell()));
            if ($ec !== null) {
                // an enum array slot holds ordinals: the case singletons in a fresh copy (consumes the retain)
                $this->usedEnums[$ec[1]->name] = true;
                $w = $b->call($ec[0], [$w, $b->adr('nrt_enum_' . (string)$ec[1]->classId)]);
            }
            return $this->tagB($b, $w, MemoryAbi::CELL_TAG_ARRAY);
        }
        // a `?C` slot's null is 0, a `?string` slot's 0 or Runtime::NULL_STR: the null cell
        $out = $b->f->newVreg();
        $b->mov($out, $b->k(MemoryAbi::CELL_NULL));
        $yes = $b->block();
        $done = $b->block();
        $b->cbr('ne', $w, 0, true, $yes, $done);
        $b->at($yes);
        if ($pk === 's') {
            $this->data[Runtime::NULL_STR] = Runtime::literal('');
            $str = $b->block();
            $b->cbr('ne', $w, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE), false, $str, $done);
            $b->at($str);
        }
        $b->call($pk === 's' ? Runtime::RETAIN : ObjectRuntime::RETAIN, [$w], false);
        $b->mov($out, $this->tagB($b, $w, $pk === 's' ? MemoryAbi::CELL_TAG_PTR : MemoryAbi::CELL_TAG_OBJ));
        $b->at($done);
        return $out;
    }

    private function tagB(LirBuilder $b, int $v, int $t): int
    {
        return $b->op('orr', $b->op('and', $v, $b->k(MemoryAbi::CELL_PAYLOAD_MASK)), $b->k(MemoryAbi::cellHeader($t)));
    }

    /**
     * `clone $o` (`emitCloneOfClass`): a shallow copy of the object's dynamic class ({@see CLONE}: new block, slots
     * copied with a count taken on each counted value — an array is shared copy-on-write, a cell's payload
     * retained), then `__clone` on the copy (class-hierarchy analysis over the receiver's classes).
     * ponytail: receivers whose classes disagree on having `__clone` are refused.
     */
    private function cloneExpr(\Compile\Mir\Clone_ $n): int
    {
        $e = self::enumOf($n->object->type);
        if ($e !== null) {
            $this->expr($n->object);
            $this->raise('Error', $this->lit('Trying to clone an uncloneable object of class ' . \ltrim($e->name, '\\')), false);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if ($n->withProps !== [] && self::kind($n->object->type) === 'c') {
            $this->reject('clone with of an erased object', '');
        }
        if (self::kind($n->object->type) === 'c') {
            return NativeLib::$building ? $this->importCall('k', '', [$n->object], [], $n->type, $n) : $this->cloneCell($n);
        }
        $given = [Type::KIND_ARRAY => 'array', Type::KIND_STRING => 'string', Type::KIND_INT => 'int', Type::KIND_FLOAT => 'float', Type::KIND_NULL => 'null'][$n->object->type->kind] ?? '';
        if ($given !== '') {
            // a value no object can be (a union receiver's arm answering an array: `clone $redis->getOptions()`): php's TypeError
            $v = $this->expr($n->object);
            if ($n->object->type->kind === Type::KIND_ARRAY && $this->freshArr(self::under($n->object))) {
                $this->call(ArrayRuntime::RELEASE, [$v], '');
            } elseif ($n->object->type->kind === Type::KIND_STRING && $this->freshStr($n->object)) {
                $this->release($v);
            }
            $this->raise('TypeError', $this->lit('clone(): Argument #1 ($object) must be of type object, ' . $given . ' given'), false);
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if (NativeLib::$building) {
            $q = $this->importCall('k', '', [$n->object], [], $n->type, $n);
            $this->cloneWith($n, $q);
            return $q;
        }
        $cands = $this->ct->concreteOf($n->object->type);
        if ($cands === null || $cands === []) {
            $this->reject('clone of', $n->object->type->toString());
        }
        $dtor = false;
        /** @var array<string, int[]> $byFn */
        $byFn = [];
        $without = 0;
        foreach ($cands as $c) {
            if (self::enumNamed($c) !== null) {
                $this->reject('clone of', $n->object->type->toString());
            }
            $cd = $this->ct->classes[$c];
            if ($cd->isStruct || $cd->isExternClass) {
                $this->reject('clone of ' . $c, '');
            }
            foreach ($cd->propertyNames as $prop) {
                $this->checkSlot($c, $prop);
            }
            $this->usedClasses[$c] = true;
            $this->cloneClasses[$c] = true;
            $dtor = $dtor || $this->ct->resolve($c, '__destruct') !== '';
            $fn = $this->ct->methodFn($c, '__clone');
            if ($fn === '') {
                $without++;
            } else {
                $byFn[$fn][] = $this->ct->classId($c);
            }
        }
        $mark = \count($this->tmpV);
        $o = $this->expr($n->object);
        $this->holdIfFresh($n->object, $o);
        $this->raiseIf('eq', $o, 0, true, 'Error', '__clone method called on non-object');
        $q = $this->call(self::CLONE, [$o], 'i');
        $inner = \count($this->tmpV);
        $this->pushTmp($q, $dtor ? 'n' : 'o');
        if ($byFn !== [] && $without > 0) {
            // some candidates declare no `__clone`: an arm per declaring method by class id, the others fall through
            $this->cloneArms($byFn, $q);
        } elseif (\count($byFn) === 1) {
            $this->callMethod((string)\array_key_first($byFn), $q, [], $this->stmtLive);
        } elseif ($byFn !== []) {
            $this->dispatch($byFn, $q, [], '__clone', $this->stmtLive);
        }
        $this->cloneWith($n, $q);
        $this->truncTmp($inner);
        $this->truncTmp($mark);
        if ($this->freshObj($n->object)) {
            $this->objRelease($o);
        }
        return $q;
    }

    /** 8.5 clone-with: the overrides land last, each a property store on the copy `$q` (from the caller's scope). */
    private function cloneWith(\Compile\Mir\Clone_ $n, int $q): void
    {
        if ($n->withProps === []) {
            return;
        }
        $nm = "\0cw" . (string)$this->nCellRecv++;
        $this->locals[$nm] = $q;
        $this->localKind[$nm] = 'o';
        foreach ($n->withProps as $pair) {
            $this->stmt(new StoreProperty(new \Compile\Mir\LoadLocal($nm, $n->object->type), $pair->name, $pair->value, $pair->value->type));
        }
    }

    /**
     * `clone $c` of a cell (an erased receiver): php's TypeError for a non-object; else the copy of whichever class the
     * object is (every class the program has is a {@see CLONE} arm), its `__clone` run by class id, an enum case
     * raises php's "uncloneable" Error. The copy is a +1 cell (an object result: the raw object).
     */
    private function cloneCell(\Compile\Mir\Clone_ $n): int
    {
        /** @var array<string, int[]> $byFn */
        $byFn = [];
        $dtor = false;
        foreach ($this->ct->classes as $name => $cd) {
            $c = (string)$name;
            if (self::enumNamed($c) !== null || !$this->cellArmClass($c)) {
                continue;
            }
            foreach ($cd->propertyNames as $prop) {
                $this->checkSlot($c, $prop);
            }
            $this->usedClasses[$c] = true;
            $this->cloneClasses[$c] = true;
            $dtor = $dtor || $this->ct->resolve($c, '__destruct') !== '';
            $fn = $this->ct->methodFn($c, '__clone');
            if ($fn !== '') {
                $byFn[$fn][] = $this->ct->classId($c);
            }
        }
        $mark = \count($this->tmpV);
        $cv = $this->cellOf($n->object);
        if ($this->cellOwned($n->object)) {
            $this->pushTmp($cv, 'c');
        }
        $tg = $this->aluK('asri', $cv, MemoryAbi::CELL_TAG_SHIFT);
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$tg], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $tn = $this->call(CellRuntime::TYPENAME, [$cv, $this->kInt(CellRuntime::K_CELL)], 's');
        $m1 = $this->call(Runtime::CONCAT, [$this->lit('clone(): Argument #1 ($object) must be of type object, '), $tn], 's');
        $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit(' given')], 's');
        $this->release($m1);
        $this->raise('TypeError', $m2, true);
        $this->cur = $saved;
        $this->start($ok);
        $o = $this->aluK('andi', $cv, MemoryAbi::CELL_PAYLOAD_MASK);
        $cid = $this->ldw($this->ldw($o, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        foreach (self::$enumDefs as $en) {
            $eid = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
            $hit = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($eid)], 0, false, '', 'eq', $hit->id, $go->id));
            $saved = $this->enterCold($hit);
            $this->raise('Error', $this->lit('Trying to clone an uncloneable object of class ' . \ltrim($en->name, '\\')), false);
            $this->cur = $saved;
            $this->start($go);
        }
        $q = $this->call(self::CLONE, [$o], 'i');
        $inner = \count($this->tmpV);
        $this->pushTmp($q, $dtor ? 'n' : 'o');
        $this->cloneArms($byFn, $q, $cid);
        $this->truncTmp($inner);
        $this->truncTmp($mark);
        if ($this->cellOwned($n->object)) {
            $this->cellDrop($cv);
        }
        return self::kind($n->type) === 'c' ? $this->boxPayload($q, MemoryAbi::CELL_TAG_OBJ) : $q;
    }

    /**
     * The `__clone` of copy `$q` by its class id (`$cid`, read from it when -1): an arm per declaring method, a class
     * that declares none falls through.
     * @param array<string, int[]> $byFn
     */
    private function cloneArms(array $byFn, int $q, int $cid = -1): void
    {
        if ($cid < 0) {
            $cid = $this->ldw($this->ldw($q, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        }
        $join = $this->f->newBlock();
        foreach ($byFn as $fn => $ids) {
            $arm = $this->f->newBlock();
            foreach ($ids as $id) {
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($id)], 0, false, '', 'eq', $arm->id, $next->id));
                $this->start($next);
            }
            $skip = $this->cur;
            $this->f->blocks[] = $arm;
            $this->cur = $arm;
            $this->callMethod((string)$fn, $q, [], $this->stmtLive);
            $this->br($join);
            $this->cur = $skip;
        }
        $this->start($join);
    }

    /** {@see CLONE}`(p) → q`: one arm per class a `clone` may copy: block, slots and init bitmap copied, counts taken, handle. */
    private function cloneFunction(): LirFunc
    {
        $b = new LirBuilder(self::CLONE);
        $p = $b->param();
        $cid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $def = $b->block();
        $arms = [];
        foreach ($this->cloneClasses as $c => $_) {
            $arms[$this->ct->classes[$c]->classId] = $b->block();
        }
        self::classTree($b, $cid, $arms, $def);
        foreach ($this->cloneClasses as $c => $_) {
            $cd = $this->ct->classes[$c];
            $b->at($arms[$cd->classId]);
            $bc = -1;
            if (\in_array('__mcbuf', $cd->propertyNames, true) && $this->ct->isA($c, 'SplFixedArray')) {
                // the element buffer is the object's own: the copy gets a deep copy (EmitLlvm's `__mir_nbuf_clone`)
                $bc = $b->call(NbufRuntime::CLONE, [$b->ld($p, $this->slotOf($c, '__mcbuf'))]);
            }
            $size = $cd->instanceSize();
            $new = ObjectRuntime::newSym($size);
            $desc = $b->adr($this->ct->descSym($c));
            $q = $b->call($new, $new === ObjectRuntime::NEW ? [$b->k($size), $desc] : [$desc]);
            foreach ($cd->propertyNames as $prop) {
                $off = $this->inSlotMode($c, $prop, 'raw', fn(): int => $this->slotOf($c, $prop));
                $w = $b->ld($p, $off);
                if ($prop === '__mcbuf' && $bc >= 0) {
                    $b->st($bc, $q, $off);
                    continue;
                }
                $b->st($w, $q, $off);
                $fl = $this->slotFlavor($c, $prop);
                if (!$this->isBindable($c, $prop)) {
                    $this->retainWord($b, $w, $q, $off, $c, $prop, $fl);
                    continue;
                }
                $box = $b->block();
                $raw = $b->block();
                $next = $b->block();
                $b->cbr('ne', $this->boundBit($b, $p, $c, $prop), 0, true, $box, $raw);
                $b->at($box);
                // the copy's bit stays set even when its word became a plain cell: a box mode access reads either
                $this->retainWord($b, $w, $q, $off, $c, $prop, 'cell');
                $b->br($next);
                $b->at($raw);
                $this->retainWord($b, $w, $q, $off, $c, $prop, $fl);
                $b->br($next);
                $b->at($next);
            }
            // the init words, then the bound words
            for ($i = 0; $i < $cd->initMapWords + $cd->boundMapWords; $i++) {
                $b->st($b->ld($p, $cd->initMapOffset + 8 * $i), $q, $cd->initMapOffset + 8 * $i);
            }
            if ($cd->hasBag) {
                // the bag is shared copy-on-write
                $w = $b->ld($p, $cd->bagOffset());
                $b->st($w, $q, $cd->bagOffset());
                $b->call(ArrayRuntime::RETAIN, [$w], false);
            }
            if ($this->ct->resolve($c, '__destruct') !== '') {
                $b->call(ObjectRuntime::DTOR_REG, [$q], false);
            }
            $b->ret($q);
        }
        $b->at($def);
        $b->trap();
        $b->ret($b->k(0));
        return $b->f;
    }

    /**
     * A class-id dispatch as a balanced compare tree (log n compares, not n): `$arms` maps a class id to its entry
     * block, everything else goes to `$def`. Ids are name hashes, so a table index is out; every arm ends in a `ret`.
     * @param array<int, \Compile\Native\LirBlock> $arms
     */
    private static function classTree(LirBuilder $b, int $cid, array $arms, LirBlock $def): void
    {
        \ksort($arms);
        $ids = \array_keys($arms);
        self::classTreeRange($b, $cid, $ids, $arms, 0, \count($ids), $def);
    }

    /**
     * @param int[] $ids sorted class ids
     * @param array<int, \Compile\Native\LirBlock> $arms
     */
    private static function classTreeRange(LirBuilder $b, int $cid, array $ids, array $arms, int $lo, int $hi, LirBlock $def): void
    {
        if ($hi - $lo <= 3) {
            for ($i = $lo; $i < $hi; $i++) {
                $next = $b->block();
                $b->cbr('eq', $cid, $b->k($ids[$i]), false, $arms[$ids[$i]], $next);
                $b->at($next);
            }
            $b->br($def);
            return;
        }
        $mid = \intdiv($lo + $hi, 2);
        $left = $b->block();
        $right = $b->block();
        $b->cbr('lo', $cid, $b->k($ids[$mid]), false, $left, $right);
        $b->at($left);
        self::classTreeRange($b, $cid, $ids, $arms, $lo, $mid, $def);
        $b->at($right);
        self::classTreeRange($b, $cid, $ids, $arms, $mid, $hi, $def);
    }

    // ── magic methods (M4 slice 4) ────────────────────────────────────

    /** @var int[] vregs holding the last `__get` result of each site ({@see magicGet}), dropped at every exit */
    private array $magicHeld = [];
    /** @var array<int, bool> the {@see magicHeld} slots that live to the frame's exit, not the statement's end ({@see holdFrameResult}) */
    private array $frameHeld = [];

    /**
     * The hook function (8.4 `get` / `set`) of `$prop` on a receiver of static type `$t`, '' when the property
     * has none or this is that property's own hook (which reads / writes the backing slot).
     */
    private function hookFn(Type $t, string $prop, string $which): string
    {
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        if ($c === '' || !$this->ct->has($c) || ($which === 'set' && \str_starts_with($this->fn, '__mc_unser_set'))) {
            // (unserialize writes the backing store, as php: no set hook — EmitLlvm's frame rule)
            return '';
        }
        $hk = $this->ct->classes[$c]->propHooks[$prop] ?? null;
        if ($hk === null || ($hk[$which] ?? '') === '' || $this->fn === ($hk['get'] ?? '') || $this->fn === ($hk['set'] ?? '')) {
            return '';
        }
        foreach ($this->ct->concreteOf($t) ?? [] as $k) {
            if (($this->ct->classes[$k]->propHooks[$prop][$which] ?? '') !== $hk[$which]) {
                // ponytail: a subclass that redeclares the hook is refused
                $this->reject('property hook over differing classes of ' . $c, '');
            }
        }
        return (string)$hk[$which];
    }

    /**
     * Does `$prop` on a receiver of static type `$t` answer differently per concrete class: the static class declares
     * no such slot, but a subclass declares it or brings its own `$magic` (the front end types the read by the
     * declarations; php reads the slot of the object's class, else the magic method, else "Undefined property")?
     */
    private function polyProp(Type $t, string $prop, string $magic): bool
    {
        if ($t->kind === Type::KIND_UNION && self::kind($t) === 'o' && self::enumOf($t) === null) {
            // `A|B`: every member class answers by its own layout
            return $this->ct->concreteOf($t) !== null;
        }
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        if ($c !== '' && !$this->ct->has($c) && $this->ct->isInterface($c)) {
            // an interface declares no property: every implementer answers by its own layout (or raises)
            return $this->ct->concreteOf($t) !== null;
        }
        if ($c === '' || !$this->ct->has($c) || $this->ct->classes[$c]->propertyOffset($prop) >= 0) {
            return false;
        }
        $fn = $this->ct->methodFn($c, $magic);
        $bag = $this->ct->classes[$c]->hasBag;
        foreach ($this->ct->concreteOf($t) ?? [] as $k) {
            if ($this->ct->methodFn($k, $magic) !== $fn || $this->ct->classes[$k]->propertyOffset($prop) >= 0) {
                return true;
            }
            $bag = $bag || $this->ct->classes[$k]->hasBag;
        }
        // a read / isset nothing answers (no slot, no magic, no dynamic bag): the arms raise php's "Undefined property"
        // (null under `??` / isset)
        return $fn === '' && !$bag && ($magic === '__get' || $magic === '__isset') && $this->ct->concreteOf($t) !== null;
    }

    /**
     * `$o->p` over a receiver whose concrete classes disagree ({@see polyProp}): a switch on the object's class id
     * ({@see cellObjSwitch} over the object as a borrowed cell), each class read as its own (`cellReadArm` for a cell
     * result). A BORROW, as {@see propertyAccess}.
     */
    private function polyPropRead(PropertyAccess_ $n): int
    {
        $rk = self::kind($n->type);
        if ($rk === '' || ($this->quietProp && ($rk === 'i' || $rk === 'f')) || $this->freshObj($n->object)) {
            $this->rejectNode($n);
        }
        if ($rk === 'c') {
            return $this->cellPropRead($n);
        }
        // php's null (under `??` / isset: a null receiver, a class without the property) as the result's class
        $zero = fn(): int => $rk === 's' ? $this->nullStr() : $this->cellZero($rk);
        $quiet = $this->quietProp;
        $p = $n->property;
        $mark = \count($this->tmpV);
        $o = $this->expr($n->object);
        $this->holdIfFresh($n->object, $o);
        if ($this->quietProp && self::mayBeNull($n->object)) {
            $c = $this->objCell($o);
        } else {
            $this->nullGuard($n->object, $o, 'Attempt to read property "' . $p . '" on null');
            $c = $this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ);
        }
        // only the receiver's concrete classes can answer; every other class joins the (unreachable) 'none' arm
        $cands = \array_flip($this->ct->concreteOf($n->object->type) ?? []);
        $key = fn(string $k): string => isset($cands[$k]) ? $this->propKeyOf($k, $p, '__get') : 'none';
        $arm = function (string $k, Node $recv, int $cid) use ($rk, $p, $n, $key, $zero, $quiet): int {
            $g = $key($k);
            if (\str_starts_with($g, 'slot:') && $this->hookFn(Type::obj($k), $p, 'get') === '' && self::kind($this->plainType($k, $p)) === $rk) {
                return $this->propertyAccess(new PropertyAccess_($recv, $p, $n->type));
            }
            $cellish = $g === 'bag' || \str_starts_with($g, 'magic:')
                || (\str_starts_with($g, 'slot:') && self::kind($this->plainType($k, $p)) === 'c' && $this->hookFn(Type::obj($k), $p, 'get') === '');
            if ($cellish && ($rk === 'o' || $rk === 'i' || $rk === 'f')) {
                // this class answers a cell (its dynamic-property bag, `__get`, a `?T` slot) where the others hold the
                // value raw: the cell as the result's class, php's TypeError when it is not one (null passes as null)
                $cv = $this->cellReadArm($k, $recv, $cid, $p);
                return $this->unboxTo($n->type, $cv, 'Property ' . $p . ' read must be of type ' . $n->type->toString(), ' given', true);
            }
            if ($cellish && $rk === 'a') {
                // an array cell where the others hold the array raw: its payload; a typed-element result converts (a +1 copy
                // the site holds, so the read stays a borrow)
                $cv = $this->cellReadArm($k, $recv, $cid, $p);
                $pre = 'Property ' . $p . ' read must be of type ' . $n->type->toString();
                $arr = $this->unboxTo(Type::vec(Type::cell()), $cv, $pre, ' given');
                if (!self::typedElems($n->type)) {
                    return $arr;
                }
                $this->raiseUsed['TypeError'] = true;
                $conv = $this->typedConv($arr, $n->type, $this->lit($pre), $this->lit(' given'));
                $this->checkExc($this->stmtLive);
                $this->holdCellResult($this->boxPayload($conv, MemoryAbi::CELL_TAG_ARRAY));
                return $conv;
            }
            if ($cellish && $rk === 's') {
                // a string cell's payload is the (borrowed) string; null is the null string; anything else php's TypeError
                $cv = $this->cellReadArm($k, $recv, $cid, $p);
                $d = $this->f->newVreg();
                $isS = $this->f->newBlock();
                $notS = $this->f->newBlock();
                $isN = $this->f->newBlock();
                $bad = $this->f->newBlock();
                $jn = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $cv, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $isS->id, $notS->id));
                $this->start($isS);
                $this->emit(new LirOp('mov', $d, [$this->aluK('andi', $cv, MemoryAbi::CELL_PAYLOAD_MASK)]));
                $this->br($jn);
                $this->start($notS);
                $this->emit(new LirOp('cbr', -1, [$cv, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isN->id, $bad->id));
                $this->start($isN);
                $this->emit(new LirOp('mov', $d, [$this->nullStr()]));
                $this->br($jn);
                $this->start($bad);
                $this->raiseParts('TypeError', [[$this->lit('Property ' . $p . ' read must be of type string, '), 's'], [$cv, 'v']]);
                $this->start($this->f->newBlock());
                $this->emit(new LirOp('mov', $d, [$this->nullStr()]));
                $this->start($jn);
                return $d;
            }
            if ($g === 'none' && $quiet) {
                return $zero();
            }
            if ($g === 'none') {
                $this->raiseClassMsg($cid, 'Undefined property: ', '::$' . $p);
                return $this->cellZero($rk);
            }
            if (\str_starts_with($g, 'vis:')) {
                $this->visErr($g, $p, $cid);
                return $this->cellZero($rk);
            }
            $this->reject('property read over differing classes of ' . $k . ' (' . $g . ')', $n->type->toString());
        };
        $d = $this->cellObjSwitch($c, $rk, $key, $arm, $zero, '');
        $this->truncTmp($mark);
        return $d;
    }

    /** The class's `__get` / `__set` / … body for `$o` of static type `$t` when `$prop` is not a declared slot; '' otherwise. */
    private function magicFn(Type $t, string $prop, string $magic): string
    {
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        if ($c === '' || !$this->ct->has($c) || $this->ct->classes[$c]->propertyOffset($prop) >= 0) {
            return '';
        }
        $cands = $this->ct->concreteOf($t) ?? [];
        $fn = $this->ct->methodFn($c, $magic);
        foreach ($cands as $k) {
            if ($this->ct->methodFn($k, $magic) !== $fn || $this->ct->classes[$k]->propertyOffset($prop) >= 0 && $fn !== '') {
                // ponytail: subclasses that override the magic method or declare the property are refused
                $this->reject('magic ' . $magic . ' over differing classes of ' . $c, '');
            }
        }
        return $fn;
    }

    /**
     * `$o->undeclared` through `__get`: the method's result, held by this site until it runs again or the
     * function returns (a property read is a borrow to its consumer). ponytail: a throw out of the frame leaves
     * the last held value to leak.
     */
    private function magicGet(PropertyAccess_ $n, string $fn, bool $named = true, ?Node $name = null): int
    {
        $mark = \count($this->tmpV);
        $o = $this->expr($n->object);
        $this->holdIfFresh($n->object, $o);
        $fd = $this->callee($fn);
        $r = $this->callMethod($fn, $o, $named ? [$name ?? new \Compile\Mir\StringConst($n->property, Type::string_())] : [], $this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshObj($n->object)) {
            $this->objRelease($o);
        }
        $rk = self::kind($fd->returnType);
        $want = self::kind($n->type);
        if ($fd->returnType->kind === Type::KIND_VOID || $fd->returnType->kind === Type::KIND_NULL) {
            // `__get(): void` (FnStream, EasyHandle: it throws): the call, then php's null
            if ($want !== 'c' && $want !== '') {
                $this->rejectNode($n);
            }
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        if ($rk === 'i' || $rk === 'f') {
            if ($want === $rk) {
                return $r;
            }
            if ($want !== 'c') {
                $this->rejectNode($n);
            }
            return $rk === 'f' ? $this->boxFloat($r) : ($fd->returnType->kind === Type::KIND_BOOL ? $this->boxPayload($r, MemoryAbi::CELL_TAG_BOOL) : $this->boxInt($r));
        }
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
        if (!$named) {
            // a get hook's read is the reader's own +1 ({@see \Compile\Mir\Ownership::hookFreshRead}): nothing held
            if ($want === $rk) {
                return $r;
            }
            if ($want !== 'c' || !isset($tags[$rk])) {
                $this->rejectNode($n);
            }
            return $rk === 'o' ? $this->objCell($r) : $this->boxPayload($r, $tags[$rk]);
        }
        if ($rk === 'c' || ($rk === '' && $fd->returnType->kind === Type::KIND_UNKNOWN)) {
            $c = $this->cellMark($r);
        } elseif (isset($tags[$rk])) {
            $c = $rk === 'o' ? $this->objCell($r) : $this->boxPayload($r, $tags[$rk]);
        } else {
            $this->rejectNode($n);
        }
        if ($want !== 'c' && $want !== $rk) {
            $this->rejectNode($n);
        }
        $this->holdCellResult($c);
        return $want === 'c' ? $c : $r;
    }

    /** Drop the held `__get` results ({@see magicGet}) on the way out of the function. */
    private function releaseMagic(): void
    {
        foreach ($this->magicHeld as $h) {
            $this->cellDrop($h);
        }
    }

    /**
     * The `__get` / offsetGet results a statement held ({@see magicHeld} from `$from`) die with the statement, as php's
     * temporaries do (a destructor runs before the next statement); each slot stays null for its next hold and the exit.
     */
    private function dropHeldFrom(int $from): void
    {
        for ($i = $from; $i < \count($this->magicHeld); $i++) {
            $h = $this->magicHeld[$i];
            if (isset($this->frameHeld[$h])) {
                continue;
            }
            $this->cellDrop($h);
            $this->emit(new LirOp('const', $h, [], MemoryAbi::CELL_NULL));
        }
    }

    /**
     * {@see holdCellResult} to the frame's exit: a fresh arm of a borrowed conditional (`$q = $on ? fn() => 1 : null`, the
     * local a borrow) must outlive its statement; the slot drops it when the site runs again or at return.
     */
    private function holdFrameResult(int $c): void
    {
        $this->frameHeld[$this->holdCellResult($c, true)] = true;
    }

    /** Start every held `__get` slot as the null cell (prepended to the entry block once the body is lowered). */
    private function magicEntry(): void
    {
        /** @var LirOp[] $ops */
        $ops = [];
        foreach ($this->magicHeld as $h) {
            $ops[] = new LirOp('const', $h, [], MemoryAbi::CELL_NULL);
        }
        if ($ops !== []) {
            foreach ($this->f->blocks[0]->ops as $op) {
                $ops[] = $op;
            }
            $this->f->blocks[0]->ops = $ops;
        }
    }

    /** `$o->undeclared = v` through `__set(name, v)`. */
    private function magicSet(StoreProperty $n, string $fn, bool $named = true, ?Node $name = null): int
    {
        $mark = \count($this->tmpV);
        $o = $this->expr($n->object);
        $this->holdIfFresh($n->object, $o);
        $v = $n->value;
        $vp = $this->callee($fn)->params[$named ? 2 : 1] ?? null;
        if ($vp !== null && self::kind($vp->type) === 'c' && self::kind($v->type) !== 'c' && !($v instanceof \Compile\Mir\Box_)) {
            // a value the front end typed against no signature (a dynamic name, a cell receiver's arm): boxed for `mixed`
            $v = new \Compile\Mir\Box_($v, Type::cell());
        }
        $this->callMethod($fn, $o, $named ? [$name ?? new \Compile\Mir\StringConst($n->property, Type::string_()), $v] : [$v], $this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshObj($n->object)) {
            $this->objRelease($o);
        }
        return $this->kInt(0);
    }

    /** `isset($o->p)`: a declared slot by its null / init state, an undeclared one through `__isset` (false without one). */
    private function propIsset(PropertyAccess_ $t): int
    {
        if ($this->openProp($t->object, $t->property)) {
            return $this->importCall('px', $t->property, [$t->object], [], Type::bool_(), $t, $this->scopeClass());
        }
        if (self::kind($t->object->type) === 'c') {
            return $this->cellPropIsset($t);
        }
        if ($this->polyProp($t->object->type, $t->property, '__isset') && !$this->freshObj($t->object)) {
            return $this->cellPropIsset($t);
        }
        $fn = $this->magicFn($t->object->type, $t->property, '__isset');
        $c = $t->object->type->kind === Type::KIND_OBJ ? \ltrim($t->object->type->class ?? '', '\\') : '';
        if ($c !== '' && $this->ct->has($c) && $this->ct->classes[$c]->propertyOffset($t->property) < 0) {
            if ($fn === '' && $this->ct->classes[$c]->hasBag) {
                return $this->bagIsset($t);
            }
            if ($fn === '') {
                return $this->kInt(0);
            }
            $mark = \count($this->tmpV);
            $o = $this->expr($t->object);
            $this->holdIfFresh($t->object, $o);
            // a null receiver is not set, and `__isset` is not asked on it
            $join = null;
            $d = -1;
            if (self::mayBeNull($t->object)) {
                $d = $this->f->newVreg();
                $this->emit(new LirOp('const', $d, [], 0));
                $ask = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'ne', $ask->id, $join->id));
                $this->start($ask);
            }
            $r = $this->issetAnswer($fn, $o, [new \Compile\Mir\StringConst($t->property, Type::string_())]);
            if ($join !== null) {
                $this->emit(new LirOp('mov', $d, [$r]));
                $this->br($join);
                $this->start($join);
                $r = $d;
            }
            $this->truncTmp($mark);
            if ($this->freshObj($t->object)) {
                $this->objRelease($o);
            }
            return $r;
        }
        $c = $this->objClass($t->object);
        if ($this->hookFn($t->object->type, $t->property, 'get') !== '') {
            // php runs the get hook for isset(): set when it answers non-null
            if ($this->freshObj($t->object) || (self::mayBeNull($t->object) && !($t->object instanceof \Compile\Mir\LoadLocal))) {
                $this->rejectNode($t);
            }
            if (!self::mayBeNull($t->object)) {
                return $this->hookedIsset($t->object, $c, $t->property);
            }
            // a null receiver is not set (a plain local: read twice, no effect)
            $dz = $this->f->newVreg();
            $this->emit(new LirOp('const', $dz, [], 0));
            $nz = $this->f->newBlock();
            $zj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->expr($t->object)], 0, true, '', 'eq', $zj->id, $nz->id));
            $this->start($nz);
            $this->emit(new LirOp('mov', $dz, [$this->hookedIsset($t->object, $c, $t->property)]));
            $this->start($zj);
            return $dz;
        }
        $off = $this->plainOf($c, $t->property);
        $pk = self::kind($this->plainType($c, $t->property));
        if ($this->freshObj($t->object)) {
            $this->rejectNode($t);
        }
        $ea = $t->object;
        if ($ea instanceof \Compile\Mir\ArrayAccess_ && self::kind($ea->array->type) === 'a' && self::elemKind($ea->array->type) === 'o' && !$this->freshArr($ea->array)) {
            // `isset($a[$k]->p)`: a missing (or null) element is not set, no read of it
            $a = $this->arrBase($ea->array);
            $kk = $this->keyKind($ea->index);
            $key = $this->expr($ea->index);
            $p = $this->call($this->keyed($kk, ArrayRuntime::LOOKUP, ArrayRuntime::LOOKUP_S, ArrayRuntime::LOOKUP_C), [$a, $key], 'i');
            $this->freshKey($ea->index, $kk, $key);
            $dz = $this->f->newVreg();
            $this->emit(new LirOp('const', $dz, [], 0));
            $hit = $this->f->newBlock();
            $nz = $this->f->newBlock();
            $zj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$p], 0, true, '', 'eq', $zj->id, $hit->id));
            $this->start($hit);
            $o = $this->ldw($p, 0);
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $zj->id, $nz->id));
            $this->start($nz);
            $this->emit(new LirOp('mov', $dz, [$this->slotIsset($c, $t, $o, $off, $pk)]));
            $this->start($zj);
            return $dz;
        }
        $o = $this->expr($t->object);
        if (self::mayBeNull($t->object)) {
            // isset on a null receiver is false
            $dz = $this->f->newVreg();
            $this->emit(new LirOp('const', $dz, [], 0));
            $nz = $this->f->newBlock();
            $zj = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $zj->id, $nz->id));
            $this->start($nz);
            $this->emit(new LirOp('mov', $dz, [$this->slotIsset($c, $t, $o, $off, $pk)]));
            $this->start($zj);
            return $dz;
        }
        return $this->slotIsset($c, $t, $o, $off, $pk);
    }

    /** {@see propIsset} of a declared slot on non-null receiver `$o`. */
    private function slotIsset(string $c, PropertyAccess_ $t, int $o, int $off, string $pk): int
    {
        $this->lazyInit($c, $t->property, $o, true);
        $bit = $this->ct->classes[$c]->initMapBit($t->property);
        if (!$this->isBindable($c, $t->property)) {
            return $this->slotIssetWord($c, $o, $off, $pk, $bit);
        }
        // (bindable: the arm tested the init bit)
        return $this->slotArms($c, $t->property, $o, fn(): int => $this->slotIssetWord($c, $o, $off, $pk, -1),
            fn(): int => $this->slotIssetWord($c, $this->boundAddr($o, $off), 0, 'c', -1, true), fn(): int => $this->kInt(0), 'i');
    }

    /** {@see slotIsset} of the word at `$o + $off` of value class `$pk`; `$bit` the init bit to test (-1: none); `$box`: `$o` is a bound slot's value word ({@see boundAddr}). */
    private function slotIssetWord(string $c, int $o, int $off, string $pk, int $bit, bool $box = false): int
    {
        $cd = $this->ct->classes[$c];
        $d = $this->f->newVreg();
        if ($pk === 'o' || $pk === 'c') {
            $w = $box ? $this->boxLoad($o, 'c') : $this->ldw($o, $off);
            $this->emit(new LirOp('cset', $d, [$w, $this->kInt($pk === 'o' ? 0 : MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
        } elseif ($pk === 's') {
            // a `?string` slot holds null as Runtime::NULL_STR (or a never-written 0)
            $w = $this->ldw($o, $off);
            $a = $this->f->newVreg();
            $this->emit(new LirOp('cset', $a, [$w, $this->nullStr()], 0, false, '', 'ne'));
            $z = $this->f->newVreg();
            $this->emit(new LirOp('cset', $z, [$w], 0, true, '', 'ne'));
            $this->emit(new LirOp('and', $d, [$a, $z]));
            if ($bit >= 0) {
                $iw = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
                $ib = $this->f->newVreg();
                $this->emit(new LirOp('cset', $ib, [$this->aluK('andi', $iw, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS))], 0, true, '', 'ne'));
                $this->emit(new LirOp('and', $d, [$d, $ib]));
            }
        } elseif ($bit >= 0) {
            $w = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
            $this->emit(new LirOp('cset', $d, [$this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS))], 0, true, '', 'ne'));
        } else {
            $this->emit(new LirOp('const', $d, [], 1));
        }
        return $d;
    }

    /** `unset($o->undeclared)` through `__unset`. */
    private function propUnset(PropertyAccess_ $t): void
    {
        if (NativeLib::$building) {
            $this->importCall('pu', $t->property, [$t->object], [], Type::void(), $t, $this->scopeClass());
            return;
        }
        if (self::kind($t->object->type) === 'c') {
            $this->cellPropUnset($t);
            return;
        }
        if ($this->polyProp($t->object->type, $t->property, '__unset') && !$this->freshObj($t->object)) {
            $this->cellPropUnset($t);
            return;
        }
        $fn = $this->magicFn($t->object->type, $t->property, '__unset');
        if ($fn === '' && $this->bagProp($t->object->type, $t->property)) {
            $this->bagUnset($t);
            return;
        }
        if ($fn === '' && self::kind($t->object->type) === 'o' && !$this->freshObj($t->object)) {
            $c = $this->objClass($t->object);
            $cd = $this->ct->has($c) ? $this->ct->classes[$c] : null;
            $bit = $cd === null ? -1 : $cd->initMapBit($t->property);
            if ($cd !== null && $bit >= 0 && ($cd->propertyReadonly[$t->property] ?? false) && !\str_ends_with($this->fn, '____clone')) {
                // php: an initialized readonly property is never unset; an uninitialized one only from its class's scope
                $decl = $cd->propertyMeta[$t->property]->declaringClass ?? '';
                $decl = $decl !== '' && $this->ct->has($decl) ? $decl : $c;
                $shown = \ltrim($this->ct->classes[$decl]->display(), '\\') . '::$' . $t->property;
                $o = $this->expr($t->object);
                $skip = $this->f->newBlock();
                $go = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $skip->id, $go->id));
                $this->start($go);
                $w = $this->ldw($o, $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS));
                $this->raiseIf('ne', $this->aluK('andi', $w, 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)), 0, true, 'Error', 'Cannot unset readonly property ' . $shown);
                $cur = $this->fnClass();
                if (!(($cur !== '' && $this->ct->isA($cur, $decl)) || $this->fd->isPrelude || $this->anyVis)) {
                    $this->raise('Error', $this->lit('Cannot unset readonly property ' . $shown . ' from '
                        . ($cur === '' ? 'global scope' : 'scope ' . \ltrim($this->ct->classes[$cur]->display(), '\\'))), false);
                    $this->start($this->f->newBlock());
                }
                $this->br($skip);
                $this->start($skip);
                return;
            }
            if ($cd !== null && $bit >= 0 && !($cd->propertyReadonly[$t->property] ?? false)) {
                // a typed declared property: uninitialized again (its bit cleared, the slot's value released), so a read
                // raises php's "must not be accessed before initialization" and isset answers false
                $off = $this->plainOf($c, $t->property);
                $pk = self::kind($this->plainType($c, $t->property));
                $o = $this->expr($t->object);
                $skip = $this->f->newBlock();
                $go = $this->f->newBlock();
                // (unset through a null receiver does nothing)
                $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $skip->id, $go->id));
                $this->start($go);
                $clear = function () use ($cd, $bit, $pk, $o, $off): int {
                    $old = $this->ldw($o, $off);
                    $this->emit(new LirOp('st', -1, [$pk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0), $o], $off));
                    $boff = $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS);
                    $w = $this->aluK('andi', $this->ldw($o, $boff), ~(1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS)));
                    $this->emit(new LirOp('st', -1, [$w, $o], $boff));
                    if ($pk === 's' || $pk === 'a' || $pk === 'o' || $pk === 'c') {
                        $this->releaseKind($pk, $old);
                    }
                    return -1;
                };
                if (!$this->isBindable($c, $t->property)) {
                    $clear();
                } else {
                    // bound: the slot drops its reference (and the type source); the init bit is clear already
                    $this->slotArms($c, $t->property, $o, $clear, function () use ($c, $t, $cd, $bit, $o, $off): int {
                        $old = $this->cellMark($this->ldw($o, $off));
                        $this->emit(new LirOp('st', -1, [$this->kInt(0), $o], $off));
                        $at = $cd->boundMapAt($bit);
                        $this->emit(new LirOp('st', -1, [$this->aluK('andi', $this->ldw($o, $at), ~(1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS))), $o], $at));
                        $this->call(RefRuntime::T_DROP, [$old, $this->adrSym($this->trefSym($c, $t->property))], '');
                        return -1;
                    }, null, '');
                }
                $this->br($skip);
                $this->start($skip);
                return;
            }
        }
        $uc = $fn === '' && self::kind($t->object->type) === 'o' ? $this->objClass($t->object) : '';
        if ($uc !== '' && $this->ct->has($uc) && $this->ct->classes[$uc]->propertyOffset($t->property) < 0) {
            // an undeclared property no store of the program creates (`unset($this->getService)` of a name only generated
            // code assigns): php's unset of an undefined property does nothing
            if (!self::pureRecv($t->object)) {
                $this->stmt($t->object);
            }
            return;
        }
        if ($fn === '' && $uc !== '' && $this->ct->has($uc) && ($this->ct->classes[$uc]->propertyReadonly[$t->property] ?? false)
            && $this->ct->classes[$uc]->propertyOffset($t->property) >= 0) {
            // a readonly slot with no init bit (a prelude class's): taken as initialized, php's Error. ponytail: an uninitialized one
            // may be unset from its scope in php
            $decl = $this->ct->classes[$uc]->propertyMeta[$t->property]->declaringClass ?? '';
            $decl = $decl !== '' && $this->ct->has($decl) ? $decl : $uc;
            $this->stmt($t->object);
            $this->raiseText('Cannot unset readonly property ' . \ltrim($this->ct->classes[$decl]->display(), '\\') . '::$' . $t->property);
            return;
        }
        if ($fn === '' && $uc !== '' && $this->ct->has($uc)
            && !($this->ct->classes[$uc]->propertyReadonly[$t->property] ?? false)
            && $this->ct->classes[$uc]->propertyWidth($t->property) === 8) {
            // a declared slot with no init bit (untyped, or a prelude class's typed one): unset resets it to its kind's empty value (a cell:
            // null), so a re-assignment works and a cell slot's isset answers false.
            // ponytail: a read after the unset sees the empty value, not php's "Undefined property"; a non-cell slot's
            // isset stays true. Upgrade: an init bit for untyped slots (prelude classes have none).
            $off = $this->slotOf($uc, $t->property);
            $pk = self::kind($this->slotType($uc, $t->property));
            $o = $this->expr($t->object);
            $skip = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $skip->id, $go->id));
            $this->start($go);
            $old = $this->ldw($o, $off);
            $empty = $pk === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : ($pk === 's' ? $this->lit('') : $this->kInt(0));
            $this->emit(new LirOp('st', -1, [$empty, $o], $off));
            if ($pk === 's' || $pk === 'a' || $pk === 'o' || $pk === 'c') {
                $this->releaseKind($pk, $old);
            }
            $this->br($skip);
            $this->start($skip);
            return;
        }
        if ($fn === '') {
            $this->reject('unset of property', $t->object->type->toString() . '::$' . $t->property);
        }
        $o = $this->expr($t->object);
        $this->callMethod($fn, $o, [new \Compile\Mir\StringConst($t->property, Type::string_())], $this->stmtLive);
    }

    /** `$o(args)` on an object of a class with `__invoke`: a method call. */
    private function invokeObj(\Compile\Mir\Invoke_ $n): int
    {
        $closure = \strcasecmp(\ltrim((string)($n->callee->type->class ?? ''), '\\'), 'Closure') === 0;
        if (NativeLib::$building && !$closure) {
            return $this->importInvoke($n);
        }
        $cands = $closure && NativeLib::$building ? [] : $this->ct->concreteOf($n->callee->type);
        if (($cands === null || $cands === []) && \strcasecmp(\ltrim((string)($n->callee->type->class ?? ''), '\\'), 'Closure') === 0) {
            // a value narrowed to `Closure` (`$a instanceof Closure`): the dynamic call over the boxed object
            $mark = \count($this->tmpV);
            [$c, $raw] = $this->boxNode($n->callee);
            $this->cellCoOwn($n->callee, $c, $raw);
            $this->pushTmp($c, 'c');
            $tmp = '__ic' . (string)$this->kfN++;
            $this->localKind[$tmp] = 'c';
            $this->locals[$tmp] = $c;
            $inv = new \Compile\Mir\Invoke_(new \Compile\Mir\LoadLocal($tmp, Type::cell()), $n->args, $n->type);
            $inv->line = $n->line;
            $inv->ownLive = $n->ownLive;
            $d = $this->invokeDyn($inv);
            $this->truncTmp($mark);
            $this->cellDrop($c);
            return $d;
        }
        if ($cands === null || $cands === []) {
            $this->rejectNode($n);
        }
        /** @var array<string, int[]> $byFn */
        $byFn = [];
        foreach ($cands as $k) {
            $fn = $this->ct->methodFn($k, '__invoke');
            if ($fn === '') {
                $this->reject('invoke of ' . $k . ' without __invoke', '');
            }
            $byFn[$fn][] = $this->ct->classId($k);
        }
        $route = self::hasSpread($n->args) || \count($byFn) !== 1 ? '' : $this->claimRoute($n->callee->type, '__invoke', $n->args);
        if ($route !== '') {
            // a misfit of the reified claim: the origin's erased `__invoke` ({@see claimRoute})
            $byFn = [$route => $byFn[(string)\array_key_first($byFn)]];
        }
        $mark = \count($this->tmpV);
        $r = $this->expr($n->callee);
        $this->holdIfFresh($n->callee, $r);
        $this->faArgc = self::hasSpread($n->args) ? -1 : \count($n->args);
        $iargs = \count($byFn) === 1 ? $this->packRaw($this->callee((string)\array_key_first($byFn)), 1, $n->args) : $n->args;
        $d = \count($byFn) === 1 ? $this->callMethod((string)\array_key_first($byFn), $r, $iargs, $n->ownLive, $n->line)
            : $this->dispatch($byFn, $r, $n->args, '__invoke', $n->ownLive, $n->line);
        $this->truncTmp($mark);
        if ($this->freshObj($n->callee)) {
            $this->objRelease($r);
        }
        return $d;
    }

    // ── iterator protocol, Countable, ArrayAccess (M4 slice 7) ────────

    /**
     * `$recv->$m(args)` on a receiver of static type `$t` (class-hierarchy analysis: one target → direct, else the
     * class-id dispatch).
     * @param Node[] $args
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function protoCall(Type $t, int $recv, string $m, array $args, array $live): int
    {
        if (NativeLib::$building) {
            return $this->importProto($t, $recv, $m, $args, $live);
        }
        $route = $this->claimRoute($t, $m, $args);
        if ($route !== '') {
            // a reified receiver whose argument does not fit the binding's claim runs the origin's erased method
            // (EmitLlvmObjects::emitMethodCallInnerBody: the calls built from `$b[$k] = v`, `$b(v)`)
            return $this->callMethod($route, $recv, $args, $live);
        }
        /** @var array<string, int[]> $byFn */
        $byFn = [];
        $cands = $this->ct->concreteOf($t) ?? [];
        foreach ($cands as $k) {
            $fn = $this->ct->methodFn($k, $m);
            if ((\count($cands) > 1 || ($fn !== '' && !isset($this->callees[$fn]))) && !$this->isMade($k)) {
                // closed world, as the method-call arms: a class the program never makes has no instance here (one whose
                // method the walk never reached: a `?Map` subject that is only ever null)
                continue;
            }
            if ($fn === '' || self::enumNamed($k) !== null) {
                $this->reject('method ' . $k . '::' . $m, '');
            }
            $byFn[$fn][] = $this->ct->classId($k);
        }
        if ($byFn === [] && $cands !== []) {
            // no implementer is ever instantiated: the receiver cannot exist
            $this->emit(new LirOp('trap'));
            $this->start($this->f->newBlock());
            return $this->kInt(0);
        }
        if ($byFn === []) {
            $this->reject('method ' . $m . ' on', $t->toString());
        }
        if ($this->protoKind($t, $m) === 'c' && \count($byFn) > 1) {
            return $this->dispatchBoxed($byFn, $recv, $args, $live, $this->faTake());
        }
        return \count($byFn) === 1 ? $this->callMethod((string)\array_key_first($byFn), $recv, $args, $live)
            : $this->dispatch($byFn, $recv, $args, $m, $live);
    }

    /** @var ?array<string, FunctionDef> the reached spec methods that check a reified claim ({@see claimRoute}) */
    private ?array $claimed = null;

    /**
     * {@see \Compile\Mir\Passes\ResolveOverloads::claimRoute} of a protocol call built here (`offsetSet`, `__invoke`): the
     * origin's erased method when an argument misfits the receiver's claim, '' otherwise (a written call's route is the
     * front end's `MethodCall_::$direct`).
     * @param Node[] $args
     */
    private function claimRoute(Type $t, string $m, array $args): string
    {
        if ($this->claimed === null) {
            $this->claimed = [];
            foreach ($this->callees as $fd) {
                if ($fd->claimParams !== []) {
                    $this->claimed[$fd->name] = $fd;
                }
            }
        }
        if ($this->claimed === [] || \str_ends_with($this->fd->name, '$erased')) {
            return '';
        }
        $route = \Compile\Mir\Passes\ResolveOverloads::claimRoute(new MethodCall_(new \Compile\Mir\NullConst($t), $m, $args, Type::cell()), $this->claimed, $this->ct->classes);
        return isset($this->callees[$route]) ? $route : '';
    }

    /** The declared return type of protocol method `$m` on its first target for `$t` (the targets agree on its class). */
    private function protoRetType(Type $t, string $m): Type
    {
        if (NativeLib::$building) {
            return $this->openRetType($t, $m);
        }
        foreach ($this->ct->concreteOf($t) ?? [] as $k) {
            $fd = $this->callees[$this->ct->methodFn($k, $m)] ?? null;
            if ($fd !== null) {
                return $fd->returnType;
            }
        }
        return Type::cell();
    }

    /** Value class a protocol method of `$t` answers: 'c' for mixed / untyped, and when its targets disagree. */
    private function protoKind(Type $t, string $m): string
    {
        if (NativeLib::$building) {
            return self::kind($this->openRetType($t, $m));
        }
        $out = '';
        foreach ($this->ct->concreteOf($t) ?? [] as $k) {
            $fd = $this->callees[$this->ct->methodFn($k, $m)] ?? null;
            if ($fd !== null) {
                $rk = self::kind($fd->returnType);
                $rk = $rk === '' ? 'c' : $rk;
                if ($out !== '' && $out !== $rk) {
                    return 'c';
                }
                $out = $rk;
            }
        }
        return $out;
    }

    /**
     * An argument {@see dispatchBoxed} may lower once per arm (one arm runs): a local, a literal, or plain arithmetic /
     * a comparison over those (no call, no allocation, nothing owned).
     */
    private static function dupSafeArg(Node $a): bool
    {
        if ($a instanceof \Compile\Mir\LoadLocal || $a instanceof \Compile\Mir\IntConst || $a instanceof \Compile\Mir\StringConst
            || $a instanceof \Compile\Mir\NullConst || $a instanceof \Compile\Mir\BoolConst || $a instanceof \Compile\Mir\FloatConst) {
            return true;
        }
        if (($a instanceof \Compile\Mir\Add || $a instanceof \Compile\Mir\Sub || $a instanceof \Compile\Mir\Mul || $a instanceof \Compile\Mir\Cmp)
            && \in_array(self::kind($a->type), ['i', 'f'], true)) {
            return self::dupSafeArg($a->left) && self::dupSafeArg($a->right);
        }
        return false;
    }

    /**
     * Dispatch over targets whose results differ in class: each arm boxes its result (the method's +1) into the
     * cell the caller gets. The arguments must be {@see dupSafeArg} (each arm evaluates them).
     * @param array<string, int[]> $byFn
     * @param Node[] $args
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function dispatchBoxed(array $byFn, int $recv, array $args, array $live, int $fa = -1, ?string $raw = null): int
    {
        $mark = \count($this->tmpV);
        /** @var array<int, string> $held fresh pre-evaluated arguments, released after the dispatch: vreg → kind */
        $held = [];
        foreach ($args as $i => $a) {
            if (!self::dupSafeArg($a)) {
                // evaluated once, before the per-class arms, into a synthetic local each arm reads
                $k = self::kind($a->type);
                if ($k === '') {
                    $this->reject('mixed-result dispatch with a computed argument', $a->kind);
                }
                $v = $k === 'f' ? $this->asF($a) : ($k === 'c' ? $this->cellOf($a) : $this->expr($a));
                if ($k === 'c' ? $this->cellOwned($a) : $this->holdIfFresh($a, $v)) {
                    if ($k === 'c') {
                        $this->pushTmp($v, 'c');
                    }
                    $held[$v] = $k;
                }
                $name = "\0darg" . (string)$this->nCellRecv++;
                $this->locals[$name] = $v;
                $this->localKind[$name] = $k;
                $args[$i] = new \Compile\Mir\LoadLocal($name, $a->type);
            }
        }
        // (`$raw`: the result class every target answers, unboxed; '' for no result)
        $d = $raw === null || $raw === 'c' ? $this->cellMark($this->f->newVreg()) : $this->resultVreg($raw);
        if ($raw === '') {
            $this->emit(new LirOp('const', $d, [], 0));
        }
        $cid = $this->ldw($this->ldw($recv, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $join = $this->f->newBlock();
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
        foreach ($byFn as $fn => $ids) {
            $arm = $this->f->newBlock();
            foreach ($ids as $id) {
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($id)], 0, false, '', 'eq', $arm->id, $next->id));
                $this->start($next);
            }
            $skip = $this->cur;
            $this->f->blocks[] = $arm;
            $this->cur = $arm;
            $fd = $this->callee((string)$fn);
            // every arm passes the written count on (func_get_args() of a reader reads the surplus)
            $this->faArgc = $fa;
            $r = $this->callMethod((string)$fn, $recv, $args, $live);
            if ($raw !== null) {
                if ($raw !== '') {
                    $this->emit(new LirOp('mov', $d, [$raw === 'c' ? $this->cellMark($r) : $r]));
                }
                $this->br($join);
                $this->cur = $skip;
                continue;
            }
            $rk = self::kind($fd->returnType);
            if ($rk === 'c' || $rk === '') {
                $c = $this->cellMark($r);
            } elseif ($rk === 'f') {
                $c = $this->boxFloat($r);
            } elseif (self::enumOf($fd->returnType) !== null && !RefPlan::retBox($fd)) {
                $c = $this->boxPayload($this->enumCase(self::enumOf($fd->returnType), $r), MemoryAbi::CELL_TAG_OBJ);
            } elseif ($rk === 'i') {
                $c = $fd->returnType->kind === Type::KIND_BOOL ? $this->boxPayload($r, MemoryAbi::CELL_TAG_BOOL) : $this->boxInt($r);
            } else {
                // a `?C` arm answering NULL is the null cell, not an object cell over a null pointer
                $c = $rk === 'o' ? $this->objCell($r) : $this->boxPayload($r, $tags[$rk]);
            }
            $this->emit(new LirOp('mov', $d, [$c]));
            $this->br($join);
            $this->cur = $skip;
        }
        $this->emit(new LirOp('trap'));
        $this->start($join);
        $this->truncTmp($mark);
        foreach ($held as $v => $k) {
            $this->releaseKind($k, $v);
        }
        return $d;
    }

    /**
     * `foreach` over an Iterator (or the iterator an IteratorAggregate's `getIterator()` hands back, owned by the
     * loop): `rewind`, then `valid` / `current` / `key` / body / `next`. `current()` and `key()` are +1 like any
     * method result; the plan's drops of the previous binding run first.
     */
    /** @var int[] objects the enclosing object foreach loops own (a fresh subject, a `getIterator()` result), released by a `return` out of them */
    private array $iterObjOwned = [];

    private function foreachIter(\Compile\Mir\Foreach_ $fe, int $given = -1): void
    {
        if ($fe->byRef && $fe->iterClass !== 'Generator') {
            $c = (string)$fe->array->type->class;
            if ($this->ct->isA($c, 'ArrayObject') || $this->ct->isA($c, 'ArrayIterator') || \str_starts_with($c, 'Manticore\\Ds\\')) {
                $this->reject('by-ref foreach over an object', $fe->array->type->toString());
            }
            $gi = $this->callees[$this->ct->methodFn($c, 'getIterator')] ?? null;
            $gen = $gi !== null && $gi->returnType->kind === Type::KIND_OBJ && $gi->returnType->class === 'Generator';
            // php's Error for an Iterator walked by reference (EmitLlvm's emitForeachByRefIteratorThrow), the subject evaluated first
            $o = $this->expr($fe->array);
            $this->holdIfFresh($fe->array, $o);
            $this->raiseIf('ne', $o, 0, true, $gen ? 'Exception' : 'Error', $gen
                ? 'You can only iterate a generator by-reference if it declared that it yields by-reference' : 'An iterator cannot be used with foreach by reference');
            return;
        }
        $it = Type::obj($fe->iterClass);
        $live = $fe->ownLive;
        $mark = \count($this->tmpV);
        $owns = \count($this->iterObjOwned);
        if ($given >= 0) {
            // the Iterator is already the loop's (owned, run-time unwrapped: {@see LowerCellObjects::cellForeachObj})
            $subj = $given;
            $iter = $given;
        } else {
            $subj = $this->expr($fe->array);
        }
        if ($given >= 0) {
            // (nothing of the subject to hold)
        } elseif ($this->holdIfFresh($fe->array, $subj)) {
            $this->iterObjOwned[] = $subj;
        } else {
            // a null subject (a `?Map` parameter): php's warning text as the TypeError (warnings-are-exceptions)
            $bad = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$subj], 0, true, '', 'eq', $bad->id, $go->id));
            $saved = $this->enterCold($bad);
            $this->raise('TypeError', $this->lit('foreach() argument must be of type array|object, null given'), false);
            $this->cur = $saved;
            $this->start($go);
        }
        if ($given < 0) {
            $iter = $fe->iterAggregate ? $this->protoCall($fe->array->type, $subj, 'getIterator', [], $live) : $subj;
        }
        if ($given < 0 && $fe->iterAggregate && !self::iteratorClass($fe->iterClass, $this->ct)) {
            // getIterator(): Traversable (or another aggregate): getIterator() again until an Iterator, at run time
            if (!isset($this->callees[Routes::ITER_OF])) {
                $this->reject('foreach over an aggregate (no ' . Routes::ITER_OF . ')', $fe->iterClass);
            }
            $inner = $iter;
            $held = \count($this->tmpV);
            $this->pushTmp($inner, 'o');
            $iter = $this->call(self::symbol(Routes::ITER_OF), [$inner], 'o');
            $this->checkExc($live);
            $this->truncTmp($held);
            $this->objRelease($inner);
            $it = Type::obj('Iterator');
        }
        if ($fe->iterAggregate) {
            $this->pushTmp($iter, 'o');
            $this->iterObjOwned[] = $iter;
        }
        $feh = $this->genIterHandle($fe);
        $sh = $given >= 0 && self::genRewind($fe) === 'rewind' && $this->cellIterShared();
        if ($sh) {
            $this->cellIterCall('rewind', $iter, $live);
        } else {
            $this->protoCall($it, $iter, self::genRewind($fe), [], $live);
        }
        $test = $this->f->newBlock();
        $body = $this->f->newBlock();
        $step = $this->f->newBlock();
        $exit = $this->f->newBlock();
        $this->start($test);
        $gen = $fe->iterClass === 'Generator';
        if ($gen) {
            // rewind started it (its state is never 0 again): Generator::valid() is `state >= 0`
            $st = $this->ldw($iter, self::gw(self::G_STATE));
            $this->emit(new LirOp('cbr', -1, [$st], 0, true, '', 'ge', $body->id, $exit->id));
        } else {
            $v = $sh ? $this->cellIterCall('valid', $iter, $live) : $this->protoCall($it, $iter, 'valid', [], $live);
            $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'ne', $body->id, $exit->id));
        }
        $this->start($body);
        if (!$fe->byRef && self::genRewind($fe) === '__nat_fe') {
            // a generator `valid()` just found suspended at a yield (rewind started it): Generator::current() without the
            // call — its current word, +1 (prelude/native/generators.php; a by-ref generator's REF cell: its box's value)
            $c = $this->cellElemRead($this->ldw($iter, self::gw(3)));
            $this->cellRetain($c);
            $this->iterStore($fe->valueVar, $this->iterBind($it, 'current', $c, $fe->valueVar), $fe->ownDropValue);
        } elseif (!$fe->byRef) {
            $cur = $this->iterBind($it, 'current', $sh ? $this->cellIterCall('current', $iter, $live) : $this->protoCall($it, $iter, 'current', [], $live), $fe->valueVar, $sh ? 'c' : null);
            $this->iterStore($fe->valueVar, $cur, $fe->ownDropValue);
        } elseif (!$fe->bindRef) {
            $this->genBindRef($fe->valueVar, $iter);
        }
        if ($fe->keyVar !== null) {
            $k = $this->iterBind($it, 'key', $sh ? $this->cellIterCall('key', $iter, $live) : $this->protoCall($it, $iter, 'key', [], $live), $fe->keyVar, $sh ? 'c' : null);
            $this->iterStore($fe->keyVar, $k, $fe->ownDropKey);
        }
        $this->breakTo[] = $exit->id;
        $this->continueTo[] = $step->id;
        // -2: a loop that owns an object a `break N` past it would strand
        $this->pushLoop($fe->iterAggregate ? -2 : -1, -1, -1);
        if ($fe->iterAggregate) {
            // what a `break N` / `continue N` past this loop gives back ({@see Lower} Break_)
            $this->loopHeld[\count($this->loopCur) - 1] = $this->freshObj($fe->array) ? [$iter, $subj] : [$iter];
        }
        if ($fe->bindRef) {
            $this->genRefIter[] = $iter;
        }
        $this->loopBody($fe->body);
        if ($fe->bindRef) {
            \array_pop($this->genRefIter);
        }
        unset($this->loopHeld[\count($this->loopCur) - 1]);
        $this->popLoop();
        \array_pop($this->breakTo);
        \array_pop($this->continueTo);
        $this->start($step);
        if ($gen) {
            // Generator::next() past its (started) init: one resume step
            $this->call(self::symbol('__nat_gen_go'), [$iter], '');
            $this->checkExc($live);
        } elseif ($sh) {
            $this->cellIterCall('next', $iter, $live);
        } else {
            $this->protoCall($it, $iter, 'next', [], $live);
        }
        $this->br($test);
        $this->start($exit);
        $this->truncTmp($mark);
        $this->iterObjOwned = \array_slice($this->iterObjOwned, 0, $owns);
        if ($fe->iterAggregate) {
            $this->objRelease($iter);
        }
        if ($this->freshObj($fe->array)) {
            $this->objRelease($subj);
        }
        $this->feSubjectFree($fe);
        if ($feh >= 0) {
            // php's iterator lets go of the generator, then its own handle
            $this->objRelease($feh);
        }
    }


    /**
     * A protocol result `$v` (+1, the variable's class) into loop variable `$var`: the plan's drop of the previous
     * binding, then the store; a reference (`$v` bound by an earlier `&`) stores through its box.
     */
    private function iterStore(string $var, int $v, ?\Compile\Mir\MemoryOp_ $drop): void
    {
        if ($this->isRef($var)) {
            $this->refAssign($var, $v);
            $k = $this->localKind[$var];
            if ($k !== 'i' && $k !== 'f') {
                $this->releaseKind($k, $v);
            }
            return;
        }
        $this->ownOp($drop ?? $this->genYfDrop($var));
        $this->assign($this->local($var), $v);
    }

    /** The class a loop variable of an object foreach takes: the front end's (a cell when the iterator is an interface). */
    private function iterVarKind(\Compile\Mir\Foreach_ $fe, string $m): string
    {
        if ($m === 'current' && $fe->iterValueType !== null && self::kind($fe->iterValueType) !== '') {
            return self::kind($fe->iterValueType);
        }
        return $this->ct->isInterface($fe->iterClass) ? 'c' : $this->protoKind(Type::obj($fe->iterClass), $m);
    }

    /** A protocol result `$r` (the method's +1) in the class of loop variable `$var`: boxed into a cell local. */
    private function iterBind(Type $it, string $m, int $r, string $var, ?string $rkGiven = null): int
    {
        $rk = $rkGiven ?? $this->protoKind($it, $m);
        $vk = $this->localKind[$var] ?? '';
        if ($rk === $vk) {
            return $rk === 'c' ? $this->cellMark($r) : $r;
        }
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
        if ($vk === 'c' && $rk === 'i') {
            return $this->boxInt($r);
        }
        if ($vk === 'c' && $rk === 'f') {
            return $this->boxFloat($r);
        }
        if ($vk === 'c' && isset($tags[$rk])) {
            return $rk === 'o' ? $this->objCell($r) : $this->boxPayload($r, $tags[$rk]);
        }
        if ($rk === 'c' && ($it->class === 'Generator' || $vk === 'o' || $vk === 'a')) {
            // (an Iterator's mixed `current()` the front end typed by a generic claim, `SplFixedArray<Item>`: its payload, as a
            // generator's yield; ponytail: the claim is trusted, a class check when a wrong claim shows up)
            return $this->genUnbox($r, $vk);
        }
        if ($rk === 'c' && ($vk === 'i' || $vk === 'f' || $vk === 's')) {
            // an Iterator's mixed key / value into a variable the front end typed from the array the subject is at run time
            // (a cell `null|array` subject's Iterator arm: `foreach ($parameters as $j => $p) { $j++; }`): php's coercion of
            // the claim, the protocol's +1 given back (a string result is a fresh +1)
            $t = ['i' => Type::int_(), 'f' => Type::float_(), 's' => Type::string_()][$vk];
            $c = $this->cellMark($r);
            $v = $this->unboxTo($t, $c, 'foreach: Cannot assign', ' to $' . $var . ' of type ' . $t->toString());
            $this->cellDrop($c);
            return $v;
        }
        $this->reject('foreach variable $' . $var, $it->toString());
    }

    /** `count($o)` of a Countable object. */
    private function countObj(Node $a): int
    {
        if (NativeLib::$building) {
            return $this->importCall('m', 'count', [$a], [], Type::int_(), $a);
        }
        $mark = \count($this->tmpV);
        $o = $this->expr($a);
        $this->holdIfFresh($a, $o);
        $r = $this->protoCall($a->type, $o, 'count', [], $this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshObj($a)) {
            $this->objRelease($o);
        }
        return $r;
    }

    /** @param string[] $cands */
    private function anyArrayAccess(array $cands): bool
    {
        foreach ($cands as $c) {
            if ($this->ct->isA($c, 'ArrayAccess')) { return true; }
        }
        return false;
    }

    /**
     * `$o[$k]` (offsetGet, its result held by the site like a `__get`: an element read is a borrow), `isset`
     * (offsetExists), `$o[$k] = v` / `$o[] = v` (offsetSet, null key), `unset` (offsetUnset) on an ArrayAccess.
     */
    private function offsetCall(Node $obj, string $m, ?Node $key, ?Node $value, Type $want): int
    {
        if (NativeLib::$building) {
            return $this->importOffset($obj, $m, $key, $value, $want);
        }
        $mark = \count($this->tmpV);
        $o = $this->expr($obj);
        $this->holdIfFresh($obj, $o);
        $cands = $obj->type->kind === Type::KIND_OBJ ? $this->ct->concreteOf($obj->type) : null;
        if ($cands !== null && \count($cands) > 1 && !$this->anyArrayAccess($cands)) {
            // an interface none of whose implementors is an ArrayAccess (`$this->{$name}[] = v` past an expanded name that
            // holds a ConnectionInterface): php's Error, named by the class the object is
            $cid = $this->ldw($this->ldw($o, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
            $this->raiseClassMsg($cid, 'Cannot use object of type ', ' as array');
            $this->truncTmp($mark);
            $k = self::kind($want);
            return $m !== 'offsetGet' ? $this->kInt(0) : ($k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0)));
        }
        if ($cands !== null && \count($cands) === 1 && !$this->ct->isA($cands[0], 'ArrayAccess')) {
            // the one class the object can be does not implement ArrayAccess: php's Error (the key is not evaluated)
            $this->raise('Error', $this->lit('Cannot use object of type ' . $cands[0] . ' as array'), false);
            $this->start($this->f->newBlock());
            $this->truncTmp($mark);
            $k = self::kind($want);
            return $m !== 'offsetGet' ? $this->kInt(0) : ($k === 'f' ? $this->fconst(0.0) : ($k === 'c' ? $this->cellConst(MemoryAbi::CELL_NULL) : $this->kInt(0)));
        }
        // the offset as written: `$o["1"]` hands offsetGet the string, only an array canonicalises it
        /** @var Node[] $args */
        $args = [$key === null ? new \Compile\Mir\NullConst(Type::null_()) : \Compile\Mir\IntConst::asWritten($key)];
        if ($value !== null) {
            $args[] = $value;
        }
        if ($m === 'offsetExists' && $this->quietInit
            && ($obj instanceof PropertyAccess_ || ($obj instanceof \Compile\Mir\StoreLocal && $obj->value instanceof PropertyAccess_))) {
            // an unset typed object property holds the zero word: php's isset over it is false, no Error
            $res = $this->f->newVreg();
            $this->emit(new LirOp('const', $res, [], 0));
            $call = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $join->id, $call->id));
            $this->start($call);
            $r = $this->protoCall($obj->type, $o, $m, $args, $this->stmtLive);
            $this->emit(new LirOp('mov', $res, [$r]));
            $this->br($join);
            $this->start($join);
            $this->truncTmp($mark);
            return $res;
        }
        $r = $this->protoCall($obj->type, $o, $m, $args, $this->stmtLive);
        $this->truncTmp($mark);
        if ($this->freshObj($obj)) {
            $this->objRelease($o);
        }
        if ($m !== 'offsetGet') {
            return $r;
        }
        $rk = $this->protoKind($obj->type, 'offsetGet');
        $wk = self::kind($want);
        if (($rk === 'i' || $rk === 'f') && $wk === 'c') {
            // a scalar offsetGet (the front end narrowed its return) read as a cell: boxed, held (a BIGINT box is owned)
            $c = $this->ownedCell($r, $this->protoRetType($obj->type, 'offsetGet'));
            $this->holdCellResult($c);
            return $c;
        }
        if ($rk === 'i' || $rk === 'f') {
            if ($wk !== $rk) {
                $this->reject('offsetGet into', $want->toString());
            }
            return $r;
        }
        $tags = ['s' => MemoryAbi::CELL_TAG_PTR, 'a' => MemoryAbi::CELL_TAG_ARRAY, 'o' => MemoryAbi::CELL_TAG_OBJ];
        $c = $rk === 'c' ? $this->cellMark($r) : (isset($tags[$rk]) ? ($rk === 'o' ? $this->objCell($r) : $this->boxPayload($r, $tags[$rk])) : -1);
        // a mixed offsetGet the front end typed by a generic claim (`SplFixedArray<Box>`): the held cell's payload, checked
        $claim = $rk === 'c' && ($wk === 'o' || $wk === 'a') && $want->kind !== Type::KIND_UNION;
        if ($c < 0 || ($wk !== 'c' && $wk !== $rk && !$claim)) {
            $this->reject('offsetGet into', $want->toString());
        }
        $this->holdCellResult($c);
        if ($claim) {
            return $this->unboxTo($want, $c, 'offsetGet(): Return value must be of type ' . $want->toString() . ', ', ' returned', true);
        }
        return $wk === 'c' ? $c : $r;
    }

    /** `nrt_ename(c)` → `"Enum::Case"` for an enum case's cell, else "" (immortal literals). */
    private function enameFunction(): LirFunc
    {
        $b = new LirBuilder(self::ENAME);
        $c = $b->param();
        $t = $b->f->newVreg();
        $b->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $none = $b->block();
        $obj = $b->block();
        $b->cbr('eq', $t, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT), false, $obj, $none);
        $b->at($obj);
        $p = $b->op('and', $c, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
        $cid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        foreach ($this->usedEnums as $en => $_) {
            $e = self::$enumDefs[$en];
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $cid, $b->k($e->classId), false, $y, $n);
            $b->at($y);
            $off = $b->f->newVreg();
            $b->emit(new LirOp('lsli', $off, [$b->ld($p, self::ENUM_ORD)], 3));
            $b->ret($b->ld($b->op('add', $b->adr($this->enumTable($e, 'fqn')), $off), 0));
            $b->at($n);
        }
        $b->br($none);
        $b->at($none);
        $b->ret($this->litB($b, ''));
        return $b->f;
    }
}
