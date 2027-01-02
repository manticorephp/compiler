<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\LoadLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\Type;

/**
 * unserialize's property store as data (docs/design/native/unser-store-table.md): `__nat_unser_store($o, $k, $drop, $v)`
 * inside the generated `__mc_unser_set` looks the object's class and the property name up in one program table and runs
 * one generic store per row code; 1 sends the store to the generated PHP, which then lowers only the classes
 * {@see unserCode} names.
 */
trait LowerUnser
{
    public const UNSER_STORE = '__nat_unser_store';
    private const UNSER_TAB = 'nrt_unser_cls';
    private const UC_CODE = 0;
    private const UC_CELL = 1;
    private const UC_INT = 2;
    private const UC_BOOL = 3;
    private const UC_FLOAT = 4;
    private const UC_STR = 5;
    private const UC_ARR = 6;
    private const UC_OBJ = 7;
    private const UC_ENUM = 8;
    /** row flags above the code byte; the aux word (48) is the class ids (OBJ), the enum's class id (ENUM, ENUMS) or the element hint (TYPED) / hint string (DEEP) */
    private const UF_NULL = 0x100;
    private const UF_NULLARR = 0x200;
    private const UF_BUF = 0x400;
    private const UF_TYPED = 0x800;
    private const UF_DEEP = 0x1000;
    private const UF_ENUMS = 0x2000;
    /** class record flags */
    private const UK_BAG = 2;
    private const UK_RO = 4;

    /** @var array<string, ?array<string, mixed>> (class id table, `class|prop`) → the row ({@see unserRow}) */
    private static array $unserRows = [];
    /** @var array<string, ?int> class → its record flags, null = no record ({@see unserClass}) */
    private static array $unserClasses = [];
    private static int $unserCt = -1;
    /** the property of the generated leaf whose class switch is being built ({@see cellObjSwitch}), null otherwise */
    private ?string $unserOnly = null;

    private function unserMemo(): void
    {
        if (self::$unserCt !== \spl_object_id($this->ct)) {
            self::$unserCt = \spl_object_id($this->ct);
            self::$unserRows = [];
            self::$unserClasses = [];
        }
    }

    /** The record flags of class `$k`, null when the table leaves the class to the code (an enum, a virtual slot, a hash clash). */
    private function unserClass(string $k): ?int
    {
        $this->unserMemo();
        if (\array_key_exists($k, self::$unserClasses)) {
            return self::$unserClasses[$k];
        }
        $cd = $this->ct->classes[$k] ?? null;
        $fl = null;
        if ($cd !== null && $this->cellArmClass($k) && self::enumNamed($k) === null && $cd->virtualProps === []) {
            // (php's unserialize never calls __set: a class with one is no different here)
            $fl = ($cd->hasBag ? self::UK_BAG : 0) | ($this->readonlyChain($k) ? self::UK_RO : 0);
            /** @var array<int, bool> $seen */
            $seen = [];
            foreach ($this->unserSlots($k) as $p) {
                $h = MemoryAbi::stringHash($p);
                if (isset($seen[$h])) {
                    $fl = null;
                    break;
                }
                $seen[$h] = true;
            }
        }
        self::$unserClasses[$k] = $fl;
        return $fl;
    }

    /** @return string[] the slot names a store key of class `$k` can name (not a shadowed private slot) */
    private function unserSlots(string $k): array
    {
        $cd = $this->ct->classes[$k];
        $out = [];
        foreach ($cd->propertyNames as $p) {
            if (!$cd->isShadowSlot($p) && $cd->propertyOffset($p) >= 0 && !\in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * The row of slot `$k::$p` the generic store serves, null when the store stays code: what {@see cellStoreArm},
     * {@see coercedStore} and {@see storeProperty} lower for it in the prelude frame, as data. `$lazy`: a lazy-ghost
     * holder's slot too (the property table runs the initializer before the store; unserialize does not).
     * @return ?array<string, mixed>
     */
    private function unserRow(string $k, string $p, bool $lazy = false): ?array
    {
        $this->unserMemo();
        $key = $k . '|' . $p . ($lazy ? '|z' : '');
        if (\array_key_exists($key, self::$unserRows)) {
            return self::$unserRows[$key];
        }
        self::$unserRows[$key] = null;
        $cd = $this->ct->classes[$k];
        $meta = $cd->propertyMeta[$p] ?? null;
        if ($meta === null || $cd->propertyWidth($p) !== 8 || isset(Program::$tref[$k . '::' . $p]) || ($cd->propHooks[$p] ?? []) !== []
            || isset($cd->virtualProps[$p]) || (!$lazy && isset(ClassTable::$lazyHolders[$k]))) {
            return null;
        }
        // (declSlotType's rules, without its refusal)
        $pt = $cd->propertyTypes[$p] ?? null;
        if ($pt !== null && $pt->kind === Type::KIND_UNKNOWN && $meta->typeHint === 'array') {
            $pt = Type::vec(Type::unknown());
        }
        if ($pt === null || $pt->kind === Type::KIND_UNION || !\in_array(self::kind($pt), ['i', 'f', 's', 'a', 'o', 'c'], true)
            || (self::kind($pt) === 'c' && !\Compile\Mir\Ownership::cellPropBoxed($pt))) {
            return null;
        }
        $pk = self::kind($pt);
        $sp = new StoreProperty(new LoadLocal("\0uo", Type::obj($k)), $p, new LoadLocal("\0uv", $pt), $pt);
        $drop = $this->own->propSlotDropFlavor($sp, $pt);
        $ret = $this->own->storeRetainFlavor($sp->value, $this->own->propStoreRetainType($sp));
        $cls = $pt->class ?? '';
        $code = self::UC_CODE;
        $flags = 0;
        $ids = [];
        $aux = 0;
        $auxStr = '';
        $en = self::enumOf($pt);
        if ($pk === 'c') {
            // a typed cell slot (`?int`, `?E`, a union) stays code: the generated PHP checks its hint ({@see LowerPrelude::unserHintCode})
            $h = \strtolower($meta->typeHint);
            $code = $drop === 'cell' && ($h === '' || $h === 'mixed' || self::nullableArrayHint($h)) ? self::UC_CELL : self::UC_CODE;
            $flags = self::nullableArrayHint($meta->typeHint) ? self::UF_NULLARR : 0;
        } elseif ($pk === 'i' && $en !== null && $drop === '') {
            // an enum slot holds the case's ordinal ({@see unboxTo})
            $code = self::UC_ENUM;
            $aux = $this->ct->has($en->name) ? $this->ct->classId($en->name) : $en->classId;
        } elseif ($pk === 'i' && $cls === '' && $drop === '' && ($pt->kind === Type::KIND_INT || $pt->kind === Type::KIND_BOOL)) {
            $code = $pt->kind === Type::KIND_BOOL ? self::UC_BOOL : self::UC_INT;
        } elseif ($pk === 'f' && $pt->kind === Type::KIND_FLOAT && $drop === '') {
            $code = self::UC_FLOAT;
        } elseif ($pk === 's' && $pt->kind === Type::KIND_STRING && $cls !== 'Ffi\\Ptr' && $drop === 'str' && $ret === 'str') {
            $code = self::UC_STR;
            $flags = $meta->allowsNull() ? self::UF_NULL : 0;
        } elseif ($pk === 'a' && $pt->kind === Type::KIND_ARRAY
            && (\str_starts_with($drop, 'vec') || \str_starts_with($drop, 'assoc')) && (\str_starts_with($ret, 'vec') || \str_starts_with($ret, 'assoc'))) {
            $code = self::UC_ARR;
            $flags = \str_contains($drop, 'buf') ? self::UF_BUF : 0;
            $ea = self::enumArrayParam($pt);
            if (self::typedElems($pt)) {
                // the elements converted ({@see typedConv}): one hint, or the level hints of a nested array
                /** @var int[] $hints */
                $hints = [];
                for ($el = $pt->element; $el !== null && $el->kind === Type::KIND_ARRAY && !self::cellElems($el); $el = $el->element) {
                    $hints[] = MemoryAbi::ARRAY_ELEM_HINT_ARR;
                }
                $hints[] = self::hintOf($el ?? Type::cell());
                if (\count($hints) === 1) {
                    $flags |= self::UF_TYPED;
                    $aux = $hints[0];
                } else {
                    $flags |= self::UF_DEEP;
                    $auxStr = \implode('', \array_map(static fn(int $h): string => \chr($h), $hints)) . "\xFF";
                }
            } elseif ($ea !== null) {
                $flags |= self::UF_ENUMS;
                $aux = $this->ct->has($ea->name) ? $this->ct->classId($ea->name) : $ea->classId;
            }
        } elseif ($pk === 'o' && $pt->kind === Type::KIND_OBJ && $cls !== '' && $en === null && $cls !== 'Generator'
            && ($drop === 'obj' || $drop === 'closure') && ($ret === 'obj' || $ret === 'closure')) {
            $code = self::UC_OBJ;
            $flags = $meta->allowsNull() ? self::UF_NULL : 0;
            $ids = $this->instanceIds(\ltrim($cls, '\\'));
            \sort($ids);
        }
        if ($code === self::UC_CODE) {
            return null;
        }
        $decl = $this->ct->has($meta->declaringClass) ? $this->ct->classes[$meta->declaringClass]->display() : $cd->display();
        $hint = $meta->typeHint !== '' ? $meta->typeHint : $pt->toString();
        $bit = $cd->initMapBit($p);
        $row = ['code' => $code | $flags, 'off' => $cd->propertyOffset($p),
            'init' => $bit < 0 ? 0 : $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS),
            'mask' => $bit < 0 ? 0 : 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS),
            'sfx' => ' to property ' . \ltrim($decl, '\\') . '::$' . $p . ' of type ' . $hint, 'ids' => $ids, 'aux' => $aux, 'auxStr' => $auxStr];
        self::$unserRows[$key] = $row;
        return $row;
    }

    /**
     * May `__nat_unser_store` answer 1 (the code path) for a store of name `$p` into class `$k` (`$p` null: a name no
     * table row names, the tail's dynamic store)? The generated leaves lower only these classes.
     */
    private function unserCode(string $k, ?string $p): bool
    {
        $fl = $this->unserClass($k);
        if ($fl === null) {
            return true;
        }
        if ($p === null) {
            // (the tail runs for a name `$ids` lacks: no slot of a class `__mc_unser_alloc` makes — every such name has an
            // id — so a CODE row is never what sends a store there)
            return false;
        }
        $cd = $this->ct->classes[$k];
        if (!$cd->isShadowSlot($p) && $cd->propertyOffset($p) >= 0) {
            return $this->unserRow($k, $p) === null;
        }
        return false;
    }

    /** Does any class a cell switch would arm need the code path for name `$p`? */
    private function unserAnyCode(string $p): bool
    {
        foreach ($this->ct->classes as $k => $_) {
            if ($this->cellArmClass((string)$k) && $this->unserCode((string)$k, $p)) {
                return true;
            }
        }
        return false;
    }

    /** The table's data ({@see UNSER_TAB}); rows and class records shared by content. Returns the slot mask. */
    private function unserTable(): int
    {
        /** @var array<int, string> $recs class id → record symbol */
        $recs = [];
        foreach ($this->ct->classes as $k => $cd) {
            $k = (string)$k;
            $fl = $this->unserClass($k);
            if ($fl === null) {
                continue;
            }
            /** @var array<int, string> $byHash */
            $byHash = [];
            foreach ($this->unserSlots($k) as $p) {
                $r = $this->unserRow($k, $p);
                $words = $r === null ? [0, self::UC_CODE, 0, 0, 0, 0, 0] : [0, $r['code'], $r['off'], $r['init'], $r['mask'], 0, $r['aux']];
                $key = $p . "\0" . \implode(',', $words) . "\0" . ($r === null ? '' : $r['sfx'] . "\0" . \implode(',', $r['ids']) . "\0" . $r['auxStr']);
                $rs = 'nrt_unser_r' . \substr(\md5($key), 0, 16);
                if (!isset($this->ptrData[$rs])) {
                    $words[0] = MemoryAbi::STRING_HEADER_SIZE;
                    $rel = [0 => $this->tabStr($p)];
                    if ($r !== null) {
                        $words[5] = MemoryAbi::STRING_HEADER_SIZE;
                        $rel[40] = $this->tabStr($r['sfx']);
                        if (($r['code'] & 0xFF) === self::UC_OBJ) {
                            $is = 'nrt_unser_i' . \substr(\md5(\implode(',', $r['ids'])), 0, 16);
                            $this->ptrData[$is] = \pack('P', \count($r['ids'])) . \implode('', \array_map(static fn(int $i): string => \pack('P', $i), $r['ids']));
                            $rel[48] = $is;
                        } elseif ($r['auxStr'] !== '') {
                            $words[6] = MemoryAbi::STRING_HEADER_SIZE;
                            $rel[48] = $this->tabStr($r['auxStr']);
                        }
                    }
                    $this->ptrData[$rs] = \implode('', \array_map(static fn(int $w): string => \pack('P', $w), $words));
                    $this->relocs[$rs] = $rel;
                }
                $byHash[MemoryAbi::stringHash($p)] = $rs;
            }
            \ksort($byHash);
            $body = \pack('P', $fl) . \pack('P', \count($byHash));
            $rel = [];
            foreach ($byHash as $h => $rs) {
                $rel[\strlen($body) + 8] = $rs;
                $body .= \pack('P', $h) . \pack('P', 0);
            }
            $cs = 'nrt_unser_c' . \substr(\md5($body . \implode(',', $rel)), 0, 16);
            $this->ptrData[$cs] = $body;
            $this->relocs[$cs] = $rel;
            $recs[$cd->classId] = $cs;
        }
        \ksort($recs);
        $slots = 2;
        while ($slots < 2 * \count($recs)) {
            $slots *= 2;
        }
        $mask = $slots - 1;
        /** @var array<int, int> $ids */
        $ids = [];
        /** @var array<int, string> $at */
        $at = [];
        foreach ($recs as $id => $cs) {
            $i = ObjectRuntime::hslot($id, $mask);
            while (isset($ids[$i])) {
                $i = ($i + 1) & $mask;
            }
            $ids[$i] = $id;
            $at[$i] = $cs;
        }
        $tab = '';
        $rel = [];
        for ($i = 0; $i < $slots; $i++) {
            if (isset($at[$i])) {
                $rel[16 * $i + 8] = $at[$i];
            }
            $tab .= \pack('P', $ids[$i] ?? 0) . \pack('P', 0);
        }
        $this->ptrData[self::UNSER_TAB] = $tab;
        $this->relocs[self::UNSER_TAB] = $rel;
        return $mask;
    }

    /**
     * `__nat_unser_store($o, $k, $drop, $v)`: 0 when the table did the store (or dropped the name, or raised php's
     * Error), 1 when the class or the row is left to the generated code.
     */
    private function unserStore(\Compile\Mir\Call $n): int
    {
        [$on, $kn, $dn, $vn] = $n->args;
        $c = $this->cellOf($on);
        $k = $this->expr($kn);
        $drop = $this->expr($dn);
        $v = $this->cellOf($vn);
        $mark = \count($this->tmpV);
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 1));
        $code = $this->f->newBlock();
        $done = $this->f->newBlock();
        $isObj = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $code->id, $isObj->id));
        $this->start($isObj);
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $cid = $this->cellCid($c);
        $mask = $this->unserTable();
        $rec = $this->call(ObjectRuntime::HFIND, [$this->adrSym(self::UNSER_TAB), $this->kInt($mask), $cid], 'i');
        $hasRec = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$rec], 0, true, '', 'eq', $code->id, $hasRec->id));
        $this->start($hasRec);
        $row = $this->call(ObjectRuntime::FIND, [$this->aluK('addi', $rec, 16), $this->ldw($rec, 8), $this->call(ArrayRuntime::HASH_STR, [$k], 'i')], 'i');
        $miss = $this->f->newBlock();
        $hasRow = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$row], 0, true, '', 'eq', $miss->id, $hasRow->id));
        $this->start($hasRow);
        $named = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->call(ArrayRuntime::STR_EQ, [$this->ldw($row, 0), $k], 'i')], 0, true, '', 'eq', $miss->id, $named->id));
        $this->start($named);
        $cw = $this->ldw($row, 8);
        $kind = $this->aluK('andi', $cw, 0xFF);
        $sfx = $this->ldw($row, 40);
        /** @var array<int, \Compile\Native\LirBlock> $arms */
        $arms = [];
        foreach ([self::UC_CELL, self::UC_INT, self::UC_BOOL, self::UC_FLOAT, self::UC_STR, self::UC_ARR, self::UC_OBJ, self::UC_ENUM] as $uc) {
            $arms[$uc] = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$kind], $uc, true, '', 'eq', $arms[$uc]->id, $next->id));
            $this->start($next);
        }
        $this->br($code);
        foreach ($arms as $uc => $b) {
            $this->start($b);
            $this->unserArm($uc, $o, $row, $cw, $sfx, $v, $code);
            $this->br($done);
        }
        // the class declares no slot of that name: what the old leaf / tail did for it
        $this->start($miss);
        $fl = $this->ldw($rec, 0);
        $keep = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$drop], 0, true, '', 'ne', $done->id, $keep->id));
        $this->start($keep);
        $bag = $this->f->newBlock();
        $err = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $fl, self::UK_BAG)], 0, true, '', 'ne', $bag->id, $err->id));
        $this->start($bag);
        if (Program::$tref !== [] && !isset($this->callees[self::TREF_ASSIGN])) {
            // no check to run here: a bound property goes to `$code`, as a declared slot holding a REF does
            $this->late[self::BAG_GET] = true;
            $plain = $this->f->newBlock();
            $this->refTest($this->call(self::BAG_GET, [$o, $k], 'i'), $code, $plain);
            $this->start($plain);
        }
        $w = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $w, [$v]));
        $this->cellRetain($w);
        $this->late[self::BAGSLOT] = true;
        $this->late[self::BAG_SET] = true;
        if (isset($this->callees[self::TREF_ASSIGN])) {
            $this->bagTrefCheck($o, $k, $w);
        }
        $this->call(self::BAG_SET, [$o, $k, $w], '');
        $this->checkExc($this->stmtLive);
        $this->br($done);
        $this->start($err);
        $ro = $this->f->newBlock();
        $dep = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $fl, self::UK_RO)], 0, true, '', 'ne', $ro->id, $dep->id));
        foreach ([[$ro, 'Cannot create dynamic property ', ''], [$dep, 'Creation of dynamic property ', ' is deprecated']] as [$b, $head, $tail]) {
            $this->start($b);
            $parts = [[$this->lit($head), 's'], [$cid, 'n'], [$this->lit('::$'), 's'], [$k, 's']];
            if ($tail !== '') {
                $parts[] = [$this->lit($tail), 's'];
            }
            $this->raiseParts('Error', $parts);
            $this->start($this->f->newBlock());
            $this->br($done);
        }
        $this->start($done);
        $this->emit(new LirOp('const', $d, [], 0));
        $this->start($code);
        $this->truncTmp($mark);
        if ($this->cellOwned($vn)) {
            $this->cellDrop($v);
        }
        if ($this->freshStr($kn)) {
            $this->release($k);
        }
        if ($this->cellOwned($on)) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * One row code's store of cell `$v` (borrowed) into object `$o` at row `$row` (code word `$cw`, TypeError suffix
     * `$sfx`): the conversion or php's TypeError, the value's count, the store, the init bit, the
     * old value released. A REF slot the program cannot check here goes to `$code` before any effect. `$strict`: php's
     * unserialize (only int widens to float); else a store's coercion ({@see LowerPtab}).
     */
    private function unserArm(int $uc, int $o, int $row, int $cw, int $sfx, int $v, \Compile\Native\LirBlock $code, bool $strict = true): void
    {
        $sa = $this->alu('add', $o, $this->ldw($row, 16));
        $this->addrBox[$sa] = self::PLAIN;
        $mark = \count($this->tmpV);
        if ($uc === self::UC_CELL) {
            if (Program::$refCells && Program::$tref !== [] && !isset($this->callees[self::TREF_ASSIGN])) {
                $go = $this->f->newBlock();
                $this->refTest($this->ldw($sa, 0), $code, $go);
                $this->start($go);
            }
            $w = $this->cellMark($this->f->newVreg());
            $this->emit(new LirOp('mov', $w, [$v]));
            $this->cellRetain($w);
            $this->pushTmp($w, 'c');
            $na = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, self::UF_NULLARR)], 0, true, '', 'ne', $na->id, $go->id));
            $this->start($na);
            $bad = $this->f->newBlock();
            $nb = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $w, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $go->id, $nb->id));
            $this->start($nb);
            $this->emit(new LirOp('cbr', -1, [$w, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $go->id, $bad->id));
            $this->unserTypeError($bad, $w, $sfx);
            $this->start($go);
            $this->truncTmp($mark);
            if (Program::$refCells) {
                $w0 = $this->ldw($sa, 0);
                $box = $this->addrBox[$sa] = $this->kInt(0);
                $ref = $this->f->newBlock();
                $st = $this->f->newBlock();
                $this->refTest($w0, $ref, $st);
                $this->start($ref);
                $bx = $this->refBoxOf($w0);
                $this->emit(new LirOp('mov', $box, [$bx]));
                $this->emit(new LirOp('mov', $sa, [$bx]));
                $this->trefCheck($bx, $w);
                $this->start($st);
            }
            $old = $this->cellMark($this->boxLoad($sa, 'c'));
            $this->boxStore($sa, $w, 'c');
            $this->unserInitMark($o, $row);
            $this->cellDrop($old);
            return;
        }
        if ($uc === self::UC_ENUM) {
            // an object cell of the enum: its case's ordinal, else the TypeError
            $bad = $this->f->newBlock();
            $obj = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $v, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $obj->id));
            $this->start($obj);
            $this->emit(new LirOp('cbr', -1, [$this->cellCid($v), $this->ldw($row, 48)], 0, false, '', 'ne', $bad->id, $ok->id));
            $this->unserTypeError($bad, $v, $sfx);
            $this->start($ok);
            $x = $this->enumOrdinal($this->aluK('andi', $v, MemoryAbi::CELL_PAYLOAD_MASK));
            $this->emit(new LirOp('st', -1, [$x, $sa], 0));
            $this->unserInitMark($o, $row);
            return;
        }
        if ($uc === self::UC_INT || $uc === self::UC_BOOL || $uc === self::UC_FLOAT) {
            $pre = $this->lit('Cannot assign ');
            if ($uc === self::UC_INT) {
                $x = $this->f->newVreg();
                $slow = $this->f->newBlock();
                $join = $this->f->newBlock();
                $this->emit(new LirOp('mov', $x, [$this->intPayloadOr($v, $slow)]));
                $this->br($join);
                $this->start($slow);
                if ($strict) {
                    $this->unserStrict($v, [MemoryAbi::CELL_TAG_BIGINT], $sfx);
                }
                $this->emit(new LirOp('mov', $x, [$this->call(CellRuntime::ARG_INT, [$v, $pre, $sfx], 'i')]));
                $this->start($join);
            } else {
                if ($strict) {
                    $this->unserStrict($v, $uc === self::UC_BOOL ? [MemoryAbi::CELL_TAG_BOOL] : [MemoryAbi::CELL_TAG_FLOAT, MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT], $sfx);
                }
                $x = $this->call($uc === self::UC_BOOL ? CellRuntime::ARG_BOOL : CellRuntime::ARG_FLOAT, [$v, $pre, $sfx], $uc === self::UC_BOOL ? 'i' : 'f');
            }
            $this->raiseUsed['TypeError'] = true;
            $this->emit(new LirOp($uc === self::UC_FLOAT ? 'stf' : 'st', -1, [$x, $sa], 0));
            $this->unserInitMark($o, $row);
            return;
        }
        if ($uc === self::UC_STR) {
            $x = $this->f->newVreg();
            $nul = $this->f->newBlock();
            $conv = $this->f->newBlock();
            $join = $this->f->newBlock();
            $isNull = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, self::UF_NULL)], 0, true, '', 'ne', $nul->id, $conv->id));
            $this->start($nul);
            $this->emit(new LirOp('cbr', -1, [$v, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $conv->id));
            $this->start($isNull);
            $this->emit(new LirOp('mov', $x, [$this->nullStr()]));
            $this->br($join);
            $this->start($conv);
            $this->raiseUsed['TypeError'] = true;
            if ($strict) {
                $this->unserStrict($v, [MemoryAbi::CELL_TAG_PTR], $sfx);
            }
            $this->emit(new LirOp('mov', $x, [$this->call(CellRuntime::ARG_STR, [$v, $this->lit('Cannot assign '), $sfx], 's')]));
            $this->start($join);
            // (the null string is immortal: a release of it is a no-op, as the old store's retain and release were)
            $this->pushTmp($x, 's');
            $this->truncTmp($mark);
            $old = $this->ldw($sa, 0);
            $this->emit(new LirOp('st', -1, [$x, $sa], 0));
            $this->unserInitMark($o, $row);
            $this->release($old);
            return;
        }
        // array / object: the payload when the tag (and the class) fits, else the TypeError; then retained
        $isArr = $uc === self::UC_ARR;
        $x = $this->f->newVreg();
        $this->emit(new LirOp('const', $x, [], 0));
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $tagOk = $this->f->newBlock();
        if (!$isArr) {
            $nul = $this->f->newBlock();
            $live = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $nul->id, $live->id));
            $this->start($nul);
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, self::UF_NULL)], 0, true, '', 'ne', $ok->id, $bad->id));
            $this->start($live);
        }
        $tag = MemoryAbi::cellHeader($isArr ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT;
        $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $v, MemoryAbi::CELL_TAG_SHIFT)], $tag, true, '', 'eq', $tagOk->id, $bad->id));
        $this->start($tagOk);
        $p = $this->aluK('andi', $v, MemoryAbi::CELL_PAYLOAD_MASK);
        if ($isArr) {
            $this->emit(new LirOp('mov', $x, [$p]));
            $this->br($ok);
        } else {
            $ids = $this->ldw($row, 48);
            $in = $this->call(ObjectRuntime::CID_IN, [$this->cellCid($v), $this->aluK('addi', $ids, 8), $this->ldw($ids, 0)], 'i');
            $fit = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$in], 0, true, '', 'eq', $bad->id, $fit->id));
            $this->start($fit);
            $this->emit(new LirOp('mov', $x, [$p]));
            $this->br($ok);
        }
        $this->unserTypeError($bad, $v, $sfx);
        $this->start($ok);
        if ($isArr) {
            // a typed-element / enum array slot: the elements converted into a +1 copy ({@see coercedStore}), else the array retained
            $cvt = $this->f->newBlock();
            $plain = $this->f->newBlock();
            $store = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, self::UF_TYPED | self::UF_DEEP | self::UF_ENUMS)], 0, true, '', 'ne', $cvt->id, $plain->id));
            $this->start($cvt);
            $this->raiseUsed['TypeError'] = true;
            $aux = $this->ldw($row, 48);
            $pre = $this->lit('Cannot assign ');
            $cj = $this->f->newBlock();
            foreach ([[self::UF_TYPED, ArrayRuntime::TYPED], [self::UF_DEEP, ArrayRuntime::TYPED_DEEP], [self::UF_ENUMS, ArrayRuntime::ENUM_ORDS]] as [$fl, $sym]) {
                $yes = $this->f->newBlock();
                $no = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, $fl)], 0, true, '', 'ne', $yes->id, $no->id));
                $this->start($yes);
                $this->emit(new LirOp('mov', $x, [$this->call($sym, [$x, $aux, $pre, $sfx], 'i')]));
                $this->br($cj);
                $this->start($no);
            }
            $this->br($cj);
            $this->start($cj);
            $this->checkExc($this->stmtLive);
            $this->pushTmp($x, 'a');
            $this->truncTmp($mark);
            $this->br($store);
            $this->start($plain);
            $this->call(ArrayRuntime::RETAIN, [$x], '');
            $this->start($store);
        } else {
            $nn = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$x], 0, true, '', 'eq', $go->id, $nn->id));
            $this->start($nn);
            $this->call(ObjectRuntime::RETAIN, [$x], '');
            $this->start($go);
        }
        $old = $this->ldw($sa, 0);
        $this->emit(new LirOp('st', -1, [$x, $sa], 0));
        $this->unserInitMark($o, $row);
        if ($isArr) {
            $buf = $this->f->newBlock();
            $plain = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $cw, self::UF_BUF)], 0, true, '', 'ne', $buf->id, $plain->id));
            $this->start($buf);
            $this->call(ArrayRuntime::RELEASE_BUF, [$old], '');
            $this->br($join);
            $this->start($plain);
            $this->call(ArrayRuntime::RELEASE, [$old], '');
            $this->start($join);
        } else {
            $this->objRelease($old);
        }
    }

    /** php's unserialize is strict: cell `$v` goes on only with one of `$tags` (only int widens to float), else the TypeError.
     *  @param int[] $tags */
    private function unserStrict(int $v, array $tags, int $sfx): void
    {
        $t = $this->aluK('asri', $v, MemoryAbi::CELL_TAG_SHIFT);
        $ok = $this->f->newBlock();
        if (\in_array(MemoryAbi::CELL_TAG_FLOAT, $tags, true)) {
            // (FLOAT is synthetic: any word at or below the tagged range)
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$v, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'ls', $ok->id, $next->id));
            $this->start($next);
        }
        foreach (\array_diff($tags, [MemoryAbi::CELL_TAG_FLOAT]) as $tag) {
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader($tag) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $ok->id, $next->id));
            $this->start($next);
        }
        $bad = $this->f->newBlock();
        $this->br($bad);
        $this->unserTypeError($bad, $v, $sfx);
        $this->start($ok);
    }

    /** php's TypeError "Cannot assign <type of $v><$sfx>" in cold block `$bad`. */
    private function unserTypeError(\Compile\Native\LirBlock $bad, int $v, int $sfx): void
    {
        $saved = $this->enterCold($bad);
        $this->raiseParts('TypeError', [[$this->lit('Cannot assign '), 's'], [$v, 'v'], [$sfx, 's']]);
        $this->cur = $saved;
    }

    /** Set the row's init bit (mask 0: none). */
    private function unserInitMark(int $o, int $row): void
    {
        $mask = $this->ldw($row, 32);
        $go = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$mask], 0, true, '', 'eq', $done->id, $go->id));
        $this->start($go);
        $at = $this->alu('add', $o, $this->ldw($row, 24));
        $this->emit(new LirOp('st', -1, [$this->alu('orr', $this->ldw($at, 0), $mask), $at], 0));
        $this->start($done);
    }
}
