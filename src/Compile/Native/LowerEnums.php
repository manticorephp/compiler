<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\EnumDef;
use Compile\Mir\IntConst;
use Compile\Mir\Node;
use Compile\Mir\StaticCall_;
use Compile\Mir\Type;

/**
 * Enums for {@see Lower} (docs/design/native/objects.md "M4"): a typed enum value (`obj<E>`) is its case
 * ORDINAL in an X vreg (value class `i`, never counted, as {@see \Compile\Mir\Ownership::isEnumClass} plans it).
 * In a cell it is an OBJ atom pointing at the case's singleton in `nrt_enum_<id>` (__DATA,__data): the object
 * header (descriptor `nrt_cd_<id>`, an rc word too big to reach 0, handle 0) and the ordinal, so `get_class`,
 * `instanceof`, `__mir_enum_name` and the printers read it as any object.
 */
trait LowerEnums
{
    /** @var array<string, EnumDef> every enum of the module (their typed values are ordinals: {@see kind}) */
    private static array $enumDefs = [];
    /** @var array<string, bool> enums whose singletons and descriptor this program emits */
    private array $usedEnums = [];
    /** Does the program print objects (var_dump's `#N`)? Then enum cases take handles as php's do. */
    private bool $enumHandles = false;

    public const ENUM_REC = 40;
    private const ENUM_ORD = 24;

    private static function enumOf(Type $t): ?EnumDef
    {
        if ($t->kind !== Type::KIND_OBJ) {
            return null;
        }
        return self::$enumDefs[\ltrim($t->class ?? '', '\\')] ?? null;
    }

    private static function enumNamed(string $c): ?EnumDef
    {
        return self::$enumDefs[\ltrim($c, '\\')] ?? null;
    }

    /** Does array type `$t` hold enum ordinals at any depth? */
    private static function enumElems(Type $t): bool
    {
        $el = $t->element;
        return $el !== null && (self::enumOf($el) !== null || ($el->kind === Type::KIND_ARRAY && self::enumElems($el)));
    }

    /** Is every value of enum `$e` an instance of `$target` (the enum, an interface it implements, `UnitEnum`, `BackedEnum`)? */
    private function enumIsA(EnumDef $e, string $target): bool
    {
        $t = \ltrim($target, '\\');
        return $t === \ltrim($e->name, '\\') || $t === 'UnitEnum' || ($t === 'BackedEnum' && $e->backing !== '')
            || ($this->ct->has($e->name) && $this->ct->isA($e->name, $t));
    }

    /**
     * php gives an enum case an object handle the first time the case is evaluated (`spl_object_id`, var_dump's
     * `#N` of every later object count it): mint the singleton's handle there, when the program prints objects.
     */
    private function enumTouch(Node $n): void
    {
        if (!$this->enumHandles || !($n instanceof IntConst)) {
            return;
        }
        $e = self::enumOf($n->type);
        if ($e !== null) {
            $this->enumTouchOrd($e, $this->kInt($n->value));
        }
    }

    private function enumTouchOrd(EnumDef $e, int $ord): void
    {
        if (!$this->enumHandles) {
            return;
        }
        $p = $this->enumCase($e, $ord);
        $h = $this->ldw($p, MemoryAbi::OBJECT_HANDLE_OFFSET);
        $mint = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$h], 0, true, '', 'eq', $mint->id, $done->id));
        $saved = $this->enterCold($mint);
        $this->call(ObjectRuntime::HANDLE, [$p], '');
        $this->br($done);
        $this->cur = $saved;
        $this->start($done);
    }

    /** Address of the singleton of case `$ord` (a vreg) of `$e`: what an OBJ cell of the case points at. */
    private function enumCase(EnumDef $e, int $ord): int
    {
        $this->usedEnums[$e->name] = true;
        $base = $this->adrSym('nrt_enum_' . (string)$e->classId);
        $off = $this->f->newVreg();
        $this->emit(new LirOp('mul', $off, [$ord, $this->kInt(self::ENUM_REC)]));
        $p = $this->f->newVreg();
        $this->emit(new LirOp('add', $p, [$base, $off]));
        return $this->aluK('addi', $p, 8);
    }

    /** The ordinal of the case singleton `$p` points at. */
    private function enumOrdinal(int $p): int
    {
        return $this->ldw($p, self::ENUM_ORD);
    }

    /** `$e->name` / `$e->value` of an enum value: a constant ordinal folds, else a table indexed by it. */
    private function enumProp(EnumDef $e, Node $obj, string $prop): int
    {
        if ($prop !== 'name' && ($prop !== 'value' || $e->backing === '')) {
            $this->reject('enum property ' . $e->name . '::$' . $prop, '');
        }
        $str = $prop === 'name' || $e->backing === 'string';
        if ($obj instanceof IntConst) {
            $i = $obj->value;
            if ($prop === 'name') {
                return $this->lit((string)($e->caseNames[$i] ?? ''));
            }
            return $str ? $this->lit((string)($e->strValues[$i] ?? '')) : $this->kInt((int)($e->intValues[$i] ?? 0));
        }
        $ord = $this->expr($obj);
        $off = $this->aluK('lsli', $ord, 3);
        $tab = $this->adrSym($this->enumTable($e, $prop));
        $at = $this->f->newVreg();
        $this->emit(new LirOp('add', $at, [$tab, $off]));
        return $this->ldw($at, 0);
    }

    /**
     * `nrt_en_<id>_<prop>`: one word per case — a literal's data pointer for `name` and string values
     * (__DATA,__const, relocated; the addend is in the word), the int for int values (__TEXT,__const).
     */
    private function enumTable(EnumDef $e, string $prop): string
    {
        $sym = 'nrt_en_' . (string)$e->classId . '_' . $prop;
        if (isset($this->ptrData[$sym]) || isset($this->data[$sym])) {
            return $sym;
        }
        if ($prop === 'value' && $e->backing === 'int') {
            $bytes = '';
            foreach ($e->caseNames as $i => $_) {
                $bytes .= \pack('P', (int)($e->intValues[$i] ?? 0));
            }
            $this->data[$sym] = $bytes;
            return $sym;
        }
        $bytes = '';
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($e->caseNames as $i => $cn) {
            $s = $prop === 'name' ? (string)$cn : ($prop === 'fqn' ? \ltrim($e->name, '\\') . '::' . (string)$cn : (string)($e->strValues[$i] ?? ''));
            $rel[\strlen($bytes)] = $this->litSym($s);
            $bytes .= \pack('P', MemoryAbi::STRING_HEADER_SIZE);
        }
        $this->ptrData[$sym] = $bytes;
        $this->relocs[$sym] = $rel;
        return $sym;
    }

    /** Is `$n` a static call to an enum's built-in `cases` / `from` / `tryFrom`? */
    private static function enumBuiltin(Node $n): bool
    {
        return $n instanceof StaticCall_ && self::enumNamed($n->class) !== null
            && ($n->method === 'cases' || $n->method === 'from' || $n->method === 'tryFrom');
    }

    /**
     * `E::cases()` (a vec of the ordinals), `E::from($v)` (the ordinal, or php's ValueError) and
     * `E::tryFrom($v)` (the case's OBJ cell, or null): a compare chain over the backing values.
     */
    private function enumStatic(StaticCall_ $n): int
    {
        $e = self::enumNamed($n->class);
        if ($e === null) {
            $this->rejectNode($n);
        }
        if ($n->method === 'cases') {
            /** @var \Compile\Mir\ArrayElement_[] $els */
            $els = [];
            foreach ($e->caseNames as $i => $_) {
                $this->enumTouchOrd($e, $this->kInt((int)$i));
                $els[] = new \Compile\Mir\ArrayElement_(null, new IntConst((int)$i, Type::int_()));
            }
            return $this->arrayLit(new \Compile\Mir\ArrayLit($els, Type::vec(Type::int_())));
        }
        if (\count($n->args) !== 1 || $e->backing === '') {
            $this->rejectNode($n);
        }
        $str = $e->backing === 'string';
        $a = $n->args[0];
        $cellArg = self::kind($a->type) !== ($str ? 's' : 'i') && \in_array(self::kind($a->type), ['c', 'i', 's', 'f'], true);
        if ((self::kind($a->type) !== ($str ? 's' : 'i') && !$cellArg) || $a->type->kind === Type::KIND_BOOL) {
            $this->reject('enum ' . $n->method . ' argument', $a->type->toString());
        }
        $try = $n->method === 'tryFrom';
        $mark = \count($this->tmpV);
        if ($cellArg) {
            // an erased argument (evaluated once): coerced to the backing type as php's `int|string $value` parameter takes it
            $c = $this->cellOf($a);
            $owned = $this->cellOwned($a);
            if ($owned) {
                $this->pushTmp($c, 'c');
            }
            $v = $this->unboxTo($str ? Type::string_() : Type::int_(), $c,
                \ltrim($e->name, '\\') . '::' . $n->method . '(): Argument #1 ($value) must be of type ' . ($str ? 'string' : 'int'), ' given');
            $this->truncTmp($mark);
            if ($owned) {
                $this->cellDrop($c);
            }
            if ($str) {
                // (the string conversion is +1)
                $this->pushTmp($v, 's');
            }
        } else {
            $v = $this->expr($a);
            $this->holdIfFresh($a, $v);
        }
        $d = $this->f->newVreg();
        $join = $this->f->newBlock();
        foreach ($e->caseNames as $i => $_) {
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            if ($str) {
                $eq = $this->call(ArrayRuntime::STR_EQ, [$v, $this->lit((string)($e->strValues[$i] ?? ''))], 'i');
                $this->emit(new LirOp('cbr', -1, [$eq], 0, true, '', 'ne', $hit->id, $next->id));
            } else {
                $this->emit(new LirOp('cbr', -1, [$v, $this->kInt((int)($e->intValues[$i] ?? 0))], 0, false, '', 'eq', $hit->id, $next->id));
            }
            $this->start($hit);
            $ord = $this->kInt((int)$i);
            $this->enumTouchOrd($e, $ord);
            $this->emit(new LirOp('mov', $d, [$try ? $this->boxPayload($this->enumCase($e, $ord), MemoryAbi::CELL_TAG_OBJ) : $ord]));
            $this->br($join);
            $this->start($next);
        }
        if ($try) {
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
        } else {
            $tail = $this->lit(' is not a valid backing value for enum ' . \ltrim($e->name, '\\'));
            if ($str) {
                $m1 = $this->call(Runtime::CONCAT, [$this->lit('"'), $v], 's');
                $m2 = $this->call(Runtime::CONCAT, [$m1, $this->lit('"')], 's');
                $this->release($m1);
            } else {
                $m2 = $this->call(Runtime::ITOA, [$v], 's');
            }
            $m3 = $this->call(Runtime::CONCAT, [$m2, $tail], 's');
            $this->release($m2);
            $saved = $this->stmtLive;
            $this->stmtLive = $n->ownLive;
            $this->raise('ValueError', $m3, true);
            $this->stmtLive = $saved;
        }
        $this->start($join);
        $this->truncTmp($mark);
        if ($str && ($cellArg || $this->freshStr($a))) {
            $this->release($v);
        }
        return $d;
    }

    /** Descriptors and case singletons of the enums this program boxed (or named in a printer). */
    private function enumData(): void
    {
        foreach ($this->usedEnums as $en => $_) {
            $e = self::$enumDefs[$en];
            $desc = 'nrt_cd_' . (string)$e->classId;
            if (!isset($this->ptrData[$desc])) {
                $this->ptrData[$desc] = \pack('P', $e->classId) . \str_repeat("\0", ClassTable::descriptorSize() + 32);
            }
            $sym = 'nrt_enum_' . (string)$e->classId;
            $bytes = '';
            /** @var array<int, string> $rel */
            $rel = [];
            foreach ($e->caseNames as $i => $_) {
                $rel[\strlen($bytes) + 8] = $desc;
                $bytes .= \pack('P', MemoryAbi::ENUM_TAG_MAGIC) . \pack('P', 0) . \pack('P', ObjectRuntime::ENUM_RC) . \pack('P', 0) . \pack('P', (int)$i);
            }
            $this->rwData[$sym] = $bytes;
            $this->relocs[$sym] = $rel;
        }
    }
}
