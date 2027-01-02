<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Node;
use Compile\Mir\Type;

/**
 * The property-name table (docs/design/native/name-tables.md, stage 2): `$o->$name` over a cell receiver inside a shared
 * dynamic-name helper (`__cellp_R` / `_Rq` / `_D`) reads one program table keyed by (class id, display name) instead of
 * switching over every class and name. The helper's calling scope is a compile-time constant of the helper (its class id,
 * 0 global code, {@see MemoryAbi::MTAB_SCOPE_ANY} a scope that sees every member); the errors name the object's class, as
 * the arms did. Classes whose rows the generic code cannot serve ({@see ptabResidual}) keep their arms in the helper.
 */
trait LowerPtab
{
    private const PTAB = 'nrt_ptab';

    /** @var array<string, bool> class → its accesses stay class arms ({@see ptabResidual}) */
    private static array $ptabResid = [];
    private static int $ptabCt = -1;
    /** @var array<string, string> declaring class → its protected related ids `[n, id*]` */
    private static array $ptabRelOf = [];
    /** @var array<string, string[]> class → its direct subclasses */
    private static array $ptabKids = [];
    /** classes in `nrt_ptab` (-1: not built in this lowering) */
    private int $ptabN = -1;
    /** @var ?string[] the classes a {@see cellObjSwitch} arms (a table-backed helper's residual), null all */
    private ?array $ptabOnly = null;
    /** @var ?array<string, array<string, bool>> per class, the only display names its {@see nameSwitch} arms (its code rows) */
    private ?array $ptabNameOnly = null;
    /** some row has a shadow chain */
    private bool $ptabShadows = false;

    private function ptabMemo(): void
    {
        if (self::$ptabCt !== \spl_object_id($this->ct)) {
            self::$ptabCt = \spl_object_id($this->ct);
            self::$ptabResid = [];
            self::$ptabRelOf = [];
            self::$ptabKids = [];
            foreach ($this->ct->classes as $cd) {
                if ($cd->parent !== '') {
                    self::$ptabKids[$cd->parent][] = $cd->name;
                }
            }
        }
    }

    /** Is the function being lowered a dynamic-name read / isset helper whose class switch the table replaces? */
    private function ptabOn(): bool
    {
        $sp = $this->inCellHelper ? (self::$cellHelpers[$this->fn] ?? null) : null;
        if ($sp === null || ($sp->kind !== 'R' && $sp->kind !== 'D') || \str_contains((string)\getenv('NBE_OFF'), 'ptab')) {
            return false;
        }
        $e = \getenv('NBE_PTAB_MIN');
        $min = $e !== false && $e !== '' ? (int)$e : MemoryAbi::PTAB_MIN_CLASSES;
        $n = 0;
        foreach ($this->ct->classes as $k => $_) {
            if ($this->cellArmClass((string)$k) && ++$n >= $min) {
                return true;
            }
        }
        return false;
    }

    /** The calling scope's class id as {@see visibleFrom} sees it: -1 every member, 0 global code. */
    private function ptabScope(): int
    {
        if ($this->anyVis || $this->fd->isPrelude || isset(self::$bound[$this->fn])) {
            return MemoryAbi::MTAB_SCOPE_ANY;
        }
        $cur = $this->fnClass();
        return $cur === '' ? 0 : $this->ct->classId($cur);
    }

    /**
     * The read type of slot `$k::$slot` the generic read serves (a cell, int, bool, float, string, array or object slot,
     * no hook), null when it stays code. {@see declSlotType}'s rules, without its refusal.
     */
    private function ptabSlotType(string $k, string $slot): ?Type
    {
        $cd = $this->ct->classes[$k];
        if (isset(Program::$tref[$k . '::' . $slot])) {
            return Type::cell();
        }
        $pt = $cd->propertyTypes[$slot] ?? null;
        if ($pt !== null && $pt->kind === Type::KIND_UNKNOWN && ($cd->propertyMeta[$slot]->typeHint ?? '') === 'array') {
            $pt = Type::vec(Type::unknown());
        }
        if ($pt === null || $pt->kind === Type::KIND_UNION || !\in_array(self::kind($pt), ['i', 'f', 's', 'a', 'o', 'c'], true)
            || (self::kind($pt) === 'c' && !\Compile\Mir\Ownership::cellPropBoxed($pt))) {
            return null;
        }
        return $pt;
    }

    /** The read code of slot `$k::$slot` (UC_*; UC_CODE: the class keeps its arms). */
    private function ptabReadCode(string $k, string $slot): int
    {
        $cd = $this->ct->classes[$k];
        if ($cd->propertyOffset($slot) < 0 || $cd->propertyWidth($slot) !== 8 || ($cd->propHooks[$slot] ?? []) !== [] || $this->isBindable($k, $slot)) {
            return self::UC_CODE;
        }
        $pt = $this->ptabSlotType($k, $slot);
        if ($pt === null) {
            return self::UC_CODE;
        }
        $pk = self::kind($pt);
        $cls = \ltrim($pt->class ?? '', '\\');
        if ($pk === 'c') {
            return self::UC_CELL;
        }
        if ($pk === 'i') {
            return self::enumOf($pt) !== null ? self::UC_CODE : ($pt->kind === Type::KIND_INT && $cls === '' ? self::UC_INT : ($pt->kind === Type::KIND_BOOL ? self::UC_BOOL : self::UC_CODE));
        }
        if ($pk === 'f') {
            return $pt->kind === Type::KIND_FLOAT ? self::UC_FLOAT : self::UC_CODE;
        }
        if ($pk === 's') {
            return $pt->kind === Type::KIND_STRING && $cls !== 'Ffi\\Ptr' ? self::UC_STR : self::UC_CODE;
        }
        if ($pk === 'a') {
            return $pt->kind === Type::KIND_ARRAY ? self::UC_ARR : self::UC_CODE;
        }
        return $pt->kind === Type::KIND_OBJ && self::enumOf($pt) === null && $cls !== 'Ffi\\Ptr' ? self::UC_OBJ : self::UC_CODE;
    }

    /**
     * The slots of `$k` by display name, the class's own (non-shadow) slot first, then the ancestors' private ones it
     * shadows ({@see \Compile\Mir\ClassDef::shadowSlot}).
     * @return array<string, string[]>
     */
    private function ptabSlots(string $k): array
    {
        $cd = $this->ct->classes[$k];
        $out = [];
        foreach ($cd->propertyNames as $s) {
            if ($cd->propertyOffset($s) < 0 || (isset($cd->virtualProps[$s]) && ($cd->propHooks[$s] ?? []) === [])) {
                continue;
            }
            $dn = $cd->propDisplayName($s);
            if (\in_array($s, $out[$dn] ?? [], true)) {
                continue;
            }
            $out[$dn] = $cd->isShadowSlot($s) ? \array_merge($out[$dn] ?? [], [$s]) : \array_merge([$s], $out[$dn] ?? []);
        }
        return $out;
    }

    /**
     * Does class `$k` (an armable class) keep all its arms in a table-backed helper: an enum, a virtual property, or two
     * names of one hash? (A single slot the generic code does not serve keeps only its own
     * arm: {@see ptabCodeRow}.)
     */
    private function ptabResidual(string $k): bool
    {
        $this->ptabMemo();
        if (isset(self::$ptabResid[$k])) {
            return self::$ptabResid[$k];
        }
        $cd = $this->ct->classes[$k];
        $r = self::enumNamed($k) !== null || $cd->virtualProps !== [];
        /** @var array<int, bool> $seen */
        $seen = [];
        foreach ($r ? [] : $this->ptabSlots($k) as $dn => $ss) {
            $h = MemoryAbi::stringHash((string)$dn);
            if (isset($seen[$h])) {
                $r = true;
                break;
            }
            $seen[$h] = true;
        }
        self::$ptabResid[$k] = $r;
        return $r;
    }

    /** The symbol of `[n, id*]` (sorted): class `$decl`'s ancestors and descendants, php's protected rule ({@see visibleFrom}). */
    private function ptabRel(string $decl): string
    {
        $this->ptabMemo();
        if (!isset(self::$ptabRelOf[$decl])) {
            /** @var array<int, bool> $ids */
            $ids = [];
            for ($k = $decl; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
                $ids[$this->ct->classId($k)] = true;
            }
            $st = self::$ptabKids[$decl] ?? [];
            while ($st !== []) {
                $k = (string)\array_pop($st);
                $ids[$this->ct->classId($k)] = true;
                foreach (self::$ptabKids[$k] ?? [] as $kk) {
                    $st[] = $kk;
                }
            }
            \ksort($ids);
            self::$ptabRelOf[$decl] = \pack('P', \count($ids)) . \implode('', \array_map(static fn(int $i): string => \pack('P', $i), \array_keys($ids)));
        }
        $body = self::$ptabRelOf[$decl];
        $sym = 'nrt_mrel_' . \substr(\md5($body), 0, 16);
        $this->ptrData[$sym] = $body;
        return $sym;
    }

    /**
     * Does slot `$k::$s` read through its class's arms (read code UC_CODE: {@see ptabReadCode}; or an init-checked slot of
     * a class with `__get`, which php may answer through it)? Its row branches to them; the rest of the class stays in the table.
     */
    private function ptabCodeRow(string $k, string $s): bool
    {
        return $this->ptabReadCode($k, $s) === self::UC_CODE || ($this->ct->methodFn($k, '__get') !== '' && $this->ct->classes[$k]->initChecked($s));
    }

    /**
     * The table classes among `$tab` with code rows ({@see ptabCodeRow}): class => the display names whose shadow chain has one.
     * @param string[] $tab
     * @return array<string, array<string, bool>>
     */
    private function ptabCodeNames(array $tab): array
    {
        $r = [];
        foreach ($tab as $k) {
            foreach ($this->ptabSlots($k) as $dn => $ss) {
                foreach ($ss as $s) {
                    if ($this->ptabCodeRow($k, $s)) {
                        $r[$k][(string)$dn] = true;
                    }
                }
            }
        }
        return $r;
    }

    /** Branch to `$code` when `$row` reads through its class's arms ({@see ptabCodeRow}); else on. */
    private function ptabCodeTest(int $row, ?LirBlock $code): void
    {
        if ($code === null) {
            return;
        }
        $on = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_READ), 0xFF)], self::UC_CODE, true, '', 'eq', $code->id, $on->id));
        $this->start($on);
    }

    /** The row symbol of slot `$k::$s` (display name `$dn`, the next row of its shadow chain `$next`), built once. */
    private function ptabRow(string $k, string $s, string $dn, string $next): string
    {
        $cd = $this->ct->classes[$k];
        $meta = $cd->propertyMeta[$s] ?? null;
        $u = $this->unserRow($k, $s, true);
        $rc = $this->ptabCodeRow($k, $s) ? self::UC_CODE : $this->ptabReadCode($k, $s);
        if ($cd->initChecked($s)) {
            $rc |= MemoryAbi::PTAB_READ_INIT | (isset(ClassTable::$lazyHolders[$k]) ? MemoryAbi::PTAB_READ_LAZY : 0);
        }
        $bit = $cd->initMapBit($s);
        $vis = $meta === null || $meta->visibility === 'public' || $meta->visibility === '' || $meta->declaringClass === '' ? 0
            : ($meta->visibility === 'private' ? 2 : 1);
        $decl = $meta !== null && $meta->declaringClass !== '' && $this->ct->has($meta->declaringClass) ? $meta->declaringClass : $k;
        if ($vis === 2 && $decl !== $k) {
            $vis |= MemoryAbi::PTAB_VIS_UNDECL;
        }
        $ro = false;
        for ($x = $k; $x !== '' && $this->ct->has($x); $x = $this->ct->classes[$x]->parent) {
            $ro = $ro || ($this->ct->classes[$x]->propertyReadonly[$s] ?? false);
        }
        if ($ro) {
            $vis |= MemoryAbi::PTAB_VIS_RO;
        }
        $dname = \ltrim($this->ct->classes[$decl]->display(), '\\');
        $words = [MemoryAbi::STRING_HEADER_SIZE, $u === null ? self::UC_CODE : $u['code'], $cd->propertyOffset($s),
            $bit < 0 ? 0 : $cd->initMapOffset + 8 * \intdiv($bit, MemoryAbi::INIT_MAP_WORD_BITS), $bit < 0 ? 0 : 1 << ($bit % MemoryAbi::INIT_MAP_WORD_BITS),
            $u === null ? 0 : MemoryAbi::STRING_HEADER_SIZE, $u === null ? 0 : $u['aux'], $rc, $vis, $this->ct->classId($decl), 0, MemoryAbi::STRING_HEADER_SIZE, 0];
        $rel = [MemoryAbi::PTAB_ROW_NAME => $this->tabStr($dn), MemoryAbi::PTAB_ROW_DNAME => $this->tabStr($dname)];
        $hint = $meta !== null && $meta->typeHint !== '' ? $meta->typeHint : '';
        if ($u !== null) {
            $rel[MemoryAbi::PTAB_ROW_SFX] = $this->tabStr(' to property ' . $dname . '::$' . $dn . ' of type ' . ($hint !== '' ? $hint : 'mixed'));
            if (($u['code'] & 0xFF) === self::UC_OBJ) {
                $is = 'nrt_unser_i' . \substr(\md5(\implode(',', $u['ids'])), 0, 16);
                $this->ptrData[$is] = \pack('P', \count($u['ids'])) . \implode('', \array_map(static fn(int $i): string => \pack('P', $i), $u['ids']));
                $rel[MemoryAbi::PTAB_ROW_AUX] = $is;
            } elseif ($u['auxStr'] !== '') {
                $words[6] = MemoryAbi::STRING_HEADER_SIZE;
                $rel[MemoryAbi::PTAB_ROW_AUX] = $this->tabStr($u['auxStr']);
            }
        }
        if (($vis & 3) === 1) {
            $rel[MemoryAbi::PTAB_ROW_REL] = $this->ptabRel($decl);
        }
        if ($next !== '') {
            $rel[MemoryAbi::PTAB_ROW_SHADOW] = $next;
            $this->ptabShadows = true;
        }
        $key = \implode(',', $words) . "\0" . \implode(',', $rel) . "\0" . ($u === null ? '' : \implode(',', $u['ids']) . "\0" . $u['auxStr']);
        $rs = 'nrt_prow_' . \substr(\md5($key), 0, 16);
        if (!isset($this->ptrData[$rs])) {
            $this->ptrData[$rs] = \implode('', \array_map(static fn(int $w): string => \pack('P', $w), $words));
            $this->relocs[$rs] = $rel;
        }
        return $rs;
    }

    /** `nrt_ptab` ({@see MemoryAbi}::PTAB_*), built once per lowering: every armable class that is not {@see ptabResidual}. */
    private function ptabTable(): void
    {
        if ($this->ptabN >= 0 && isset($this->ptrData[self::PTAB])) {
            return;
        }
        /** @var array<int, string> $recs */
        $recs = [];
        foreach ($this->ct->classes as $k => $cd) {
            $k = (string)$k;
            if (!$this->cellArmClass($k) || $this->ptabResidual($k)) {
                continue;
            }
            $fl = ($cd->hasBag ? MemoryAbi::PTAB_CLS_BAG : 0) | ($this->readonlyChain($k) ? MemoryAbi::PTAB_CLS_RO : 0);
            foreach (['__get' => MemoryAbi::PTAB_CLS_GET, '__isset' => MemoryAbi::PTAB_CLS_ISSET, '__set' => MemoryAbi::PTAB_CLS_SET, '__unset' => MemoryAbi::PTAB_CLS_UNSET] as $mg => $bit) {
                if ($this->ct->methodFn($k, $mg) !== '') {
                    $fl |= $bit;
                }
            }
            /** @var array<int, string> $byHash */
            $byHash = [];
            foreach ($this->ptabSlots($k) as $dn => $ss) {
                $rs = '';
                foreach (\array_reverse($ss) as $s) {
                    $rs = $this->ptabRow($k, $s, (string)$dn, $rs);
                }
                $byHash[MemoryAbi::stringHash((string)$dn)] = $rs;
            }
            \ksort($byHash);
            $body = \pack('P', $fl) . \pack('P', \count($byHash));
            $rel = [];
            foreach ($byHash as $h => $rs) {
                $rel[\strlen($body) + 8] = $rs;
                $body .= \pack('P', $h) . \pack('P', 0);
            }
            $cs = 'nrt_pcls_' . \substr(\md5($body . \implode(',', $rel)), 0, 16);
            $this->ptrData[$cs] = $body;
            $this->relocs[$cs] = $rel;
            $recs[$cd->classId] = $cs;
        }
        \ksort($recs);
        $tab = \pack('P', \count($recs));
        $rel = [];
        foreach ($recs as $id => $cs) {
            $rel[\strlen($tab) + 8] = $cs;
            $tab .= \pack('P', $id) . \pack('P', 0);
        }
        $this->ptrData[self::PTAB] = $tab;
        $this->relocs[self::PTAB] = $rel;
        $this->ptabN = \count($recs);
    }

    /**
     * The symbol of the sorted class-id set `$ks` (`[n, id*]`, {@see ObjectRuntime::CID_IN}).
     * @param string[] $ks
     */
    private function ptabIds(array $ks): string
    {
        $ids = \array_map(fn(string $k): int => $this->ct->classId($k), $ks);
        \sort($ids);
        $body = \pack('P', \count($ids)) . \implode('', \array_map(static fn(int $i): string => \pack('P', $i), $ids));
        $sym = 'nrt_pres_' . \substr(\md5($body), 0, 16);
        $this->ptrData[$sym] = $body;
        return $sym;
    }

    /**
     * Branch to `$resid` when object cell `$c`'s class is one of `$ks` (the classes that keep their arms), else go on.
     * @param string[] $ks
     */
    private function ptabSplit(int $c, array $ks, LirBlock $resid): void
    {
        if ($ks === []) {
            return;
        }
        $go = $this->f->newBlock();
        $set = $this->adrSym($this->ptabIds($ks));
        $in = $this->call(ObjectRuntime::CID_IN, [$this->cellCid($c), $this->aluK('addi', $set, 8), $this->ldw($set, 0)], 'i');
        $this->emit(new LirOp('cbr', -1, [$in], 0, true, '', 'ne', $resid->id, $go->id));
        $this->start($go);
    }

    /**
     * The table row of class id `$cid` for name `$nm` (the scope's own private row of that name when the class shadows one):
     * [class record, row]; no record or no row branches to `$miss`.
     * @return array{int, int}
     */
    private function ptabLookup(int $cid, int $nm, LirBlock $miss): array
    {
        $this->ptabTable();
        $tab = $this->adrSym(self::PTAB);
        $rec = $this->call(ObjectRuntime::FIND, [$this->aluK('addi', $tab, 8), $this->ldw($tab, 0), $cid], 'i');
        $b1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$rec], 0, true, '', 'eq', $miss->id, $b1->id));
        $this->start($b1);
        $row = $this->call(ObjectRuntime::FIND, [$this->aluK('addi', $rec, 16), $this->ldw($rec, 8), $this->call(ArrayRuntime::HASH_STR, [$nm], 'i')], 'i');
        $b2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$row], 0, true, '', 'eq', $miss->id, $b2->id));
        $this->start($b2);
        $b3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->call(ArrayRuntime::STR_EQ, [$this->ldw($row, MemoryAbi::PTAB_ROW_NAME), $nm], 'i')], 0, true, '', 'eq', $miss->id, $b3->id));
        $this->start($b3);
        $s = $this->ptabScope();
        if ($s <= 0 || !$this->ptabShadows) {
            return [$rec, $row];
        }
        // php: the scope's own private property of that name wins over the object class's (zend_get_property_offset)
        $d = $this->f->newVreg();
        $r = $this->f->newVreg();
        $this->emit(new LirOp('mov', $d, [$row]));
        $this->emit(new LirOp('mov', $r, [$row]));
        $loop = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $priv = $this->f->newBlock();
        $found = $this->f->newBlock();
        $next = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->br($loop);
        $this->start($loop);
        $this->emit(new LirOp('cbr', -1, [$r], 0, true, '', 'eq', $done->id, $chk->id));
        $this->start($chk);
        $this->emit(new LirOp('cbr', -1, [$this->ldw($r, MemoryAbi::PTAB_ROW_DECL), $this->kInt($s)], 0, false, '', 'eq', $priv->id, $next->id));
        $this->start($priv);
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($r, MemoryAbi::PTAB_ROW_VIS), 3)], 2, true, '', 'eq', $found->id, $next->id));
        $this->start($found);
        $this->emit(new LirOp('mov', $d, [$r]));
        $this->br($done);
        $this->start($next);
        $this->emit(new LirOp('mov', $r, [$this->ldw($r, MemoryAbi::PTAB_ROW_SHADOW)]));
        $this->br($loop);
        $this->start($done);
        return [$rec, $d];
    }

    /** Branch on "row `$row` is visible from the helper's scope" ({@see visibleFrom}'s rule, the scope a constant). */
    private function ptabVisible(int $row, LirBlock $ok, LirBlock $hidden): void
    {
        $s = $this->ptabScope();
        if ($s === MemoryAbi::MTAB_SCOPE_ANY) {
            $this->br($ok);
            return;
        }
        $v = $this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_VIS), 3);
        $np = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 0, true, '', 'eq', $ok->id, $np->id));
        $this->start($np);
        if ($s === 0) {
            $this->br($hidden);
            return;
        }
        $priv = $this->f->newBlock();
        $prot = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$v], 2, true, '', 'eq', $priv->id, $prot->id));
        $this->start($priv);
        $this->emit(new LirOp('cbr', -1, [$this->ldw($row, MemoryAbi::PTAB_ROW_DECL), $this->kInt($s)], 0, false, '', 'eq', $ok->id, $hidden->id));
        $this->start($prot);
        $rs = $this->ldw($row, MemoryAbi::PTAB_ROW_REL);
        $in = $this->call(ObjectRuntime::CID_IN, [$this->kInt($s), $this->aluK('addi', $rs, 8), $this->ldw($rs, 0)], 'i');
        $this->emit(new LirOp('cbr', -1, [$in], 0, true, '', 'eq', $hidden->id, $ok->id));
    }

    /**
     * A hidden row: to `$magic` when the class answers through magic method flag `$mflag` or the row's name counts as
     * undeclared there ({@see MemoryAbi::PTAB_VIS_UNDECL}); else `$quiet` (when not null) or php's "Cannot access
     * private / protected property C::$p", C the object's class.
     */
    private function ptabHidden(int $rec, int $row, int $cid, int $nm, int $mflag, LirBlock $magic, ?LirBlock $quiet): void
    {
        $vw = $this->ldw($row, MemoryAbi::PTAB_ROW_VIS);
        $b1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($rec, 0), $mflag)], 0, true, '', 'ne', $magic->id, $b1->id));
        $this->start($b1);
        $b2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $vw, MemoryAbi::PTAB_VIS_UNDECL)], 0, true, '', 'ne', $magic->id, $b2->id));
        $this->start($b2);
        if ($quiet !== null) {
            $this->br($quiet);
            return;
        }
        $priv = $this->f->newBlock();
        $prot = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $vw, 3)], 2, true, '', 'eq', $priv->id, $prot->id));
        foreach ([[$priv, 'private'], [$prot, 'protected']] as [$b, $v]) {
            $this->start($b);
            $this->raiseOut($cid, $this->lit('Cannot access ' . $v . ' property '), $this->lit('::$'), $nm);
        }
    }

    /**
     * The init test of a visible row (when its read code carries {@see MemoryAbi::PTAB_READ_INIT}): a clear bit goes to
     * `$unset` (when not null), else raises php's "Typed property D::$p must not be accessed before initialization".
     */
    private function ptabInit(int $o, int $row, int $nm, ?LirBlock $unset): void
    {
        $chk = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_READ), MemoryAbi::PTAB_READ_INIT)], 0, true, '', 'eq', $go->id, $chk->id));
        $this->start($chk);
        $w = $this->ldw($this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_INIT)), 0);
        $bad = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->alu('and', $w, $this->ldw($row, MemoryAbi::PTAB_ROW_MASK))], 0, true, '', 'eq', $bad->id, $go->id));
        if ($unset !== null) {
            $this->start($bad);
            $this->br($unset);
        } else {
            $saved = $this->enterCold($bad);
            $this->raiseParts('Error', [[$this->lit('Typed property '), 's'], [$this->ldw($row, MemoryAbi::PTAB_ROW_DNAME), 's'], [$this->lit('::$'), 's'], [$nm, 's'],
                [$this->lit(' must not be accessed before initialization'), 's']]);
            $this->cur = $saved;
        }
        $this->start($go);
    }

    /**
     * A lazy ghost's clear slot (row flag `PTAB_READ_LAZY`): its initializer runs first, as {@see lazyInit} does for a
     * named property (`$gate`: a store / isset, which internal code does raw).
     */
    private function ptabLazy(int $o, int $row, bool $gate): void
    {
        if (ClassTable::$lazyHolders === [] || !isset($this->callees['__mc_lazy_init'])
            || ($gate && ($this->fd->isPrelude || ((\str_starts_with($this->fn, '__mir_') || \str_starts_with($this->fn, '__mc_')) && !\str_starts_with($this->fn, '__mc_pget_'))))) {
            return;
        }
        $chk = $this->f->newBlock();
        $lz = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_READ), MemoryAbi::PTAB_READ_LAZY)], 0, true, '', 'eq', $go->id, $chk->id));
        $this->start($chk);
        $w = $this->ldw($this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_INIT)), 0);
        $this->emit(new LirOp('cbr', -1, [$this->alu('and', $w, $this->ldw($row, MemoryAbi::PTAB_ROW_MASK))], 0, true, '', 'eq', $lz->id, $go->id));
        $saved = $this->enterCold($lz);
        $lp = $this->callees['__mc_lazy_init']->params[0] ?? null;
        $this->call(self::symbol('__mc_lazy_init'), [$lp !== null && self::kind($lp->type) === 'c' ? $this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ) : $o], '');
        $this->checkExc($this->stmtLive);
        $this->br($go);
        $this->cur = $saved;
        $this->start($go);
    }

    /** Entries of a table-backed helper's site cache: `(class id, name address, slot offset, kind: 0 cell, 1 int)`, direct-mapped. */
    private const PTAB_IC_SLOTS = 16;

    /**
     * The site cache probe of a table-backed helper: [entry address, hit block, miss block]; the entry of (`$cid`, `$nm`)
     * is the one a miss fills ({@see ptabIcFill}).
     * @return array{int, LirBlock, LirBlock}
     */
    private function ptabIcProbe(int $cid, int $nm): array
    {
        $ic = 'nrt_icq_' . $this->f->symbol . '_' . (string)$this->f->nextVreg;
        $this->rt->bss[$ic] = self::PTAB_IC_SLOTS * 32;
        $j = $this->aluK('andi', $this->alu('eor', $cid, $this->aluK('lsri', $nm, 5)), self::PTAB_IC_SLOTS - 1);
        $e = $this->alu('add', $this->adrSym($ic), $this->aluK('lsli', $j, 5));
        $k2 = $this->f->newBlock();
        $hit = $this->f->newBlock();
        $miss = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 0), $cid], 0, false, '', 'eq', $k2->id, $miss->id));
        $this->start($k2);
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 8), $nm], 0, false, '', 'eq', $hit->id, $miss->id));
        return [$e, $hit, $miss];
    }

    /**
     * Fill cache entry `$e` with (`$cid`, `$nm`, row `$row`'s offset, `$kind`) when the row reads a plain slot (no init test)
     * and the name is an immortal string (its address is never another name's); then on.
     */
    private function ptabIcFill(int $e, int $row, int $rc, int $cid, int $nm, int $kind): void
    {
        $plain = $this->f->newBlock();
        $fill = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $rc, MemoryAbi::PTAB_READ_INIT)], 0, true, '', 'eq', $plain->id, $go->id));
        $this->start($plain);
        $this->emit(new LirOp('cbr', -1, [$this->ldw($nm, MemoryAbi::STRING_RC_OFFSET), $this->kInt(MemoryAbi::STRING_RC_IMMORTAL)], 0, false, '', 'eq', $fill->id, $go->id));
        $this->start($fill);
        $this->emit(new LirOp('st', -1, [$cid, $e], 0));
        $this->emit(new LirOp('st', -1, [$nm, $e], 8));
        $this->emit(new LirOp('st', -1, [$this->ldw($row, MemoryAbi::PTAB_ROW_OFF), $e], 16));
        $this->emit(new LirOp('st', -1, [$this->kInt($kind), $e], 24));
        $this->br($go);
        $this->start($go);
    }

    /**
     * The table part of {@see dynReadByName} for object cell `$c` (class among `$tab`): the site cache, the row, its
     * visibility and init test, then the slot boxed by its read code (+1) into `$d` and on to `$join`; an undeclared name
     * (or a hidden one the class answers through `__get`) runs `$miss` over the table classes, grouped by `$missKey`.
     * @param string[] $tab
     */
    private function dynReadTab(int $c, int $nm, string $name, array $tab, callable $miss, callable $missKey, int $d, LirBlock $join, ?LirBlock $code): void
    {
        $cid = $this->cellCid($c);
        [$e, $hit, $icMiss] = $this->ptabIcProbe($cid, $nm);
        $this->start($hit);
        $w = $this->ldw($this->alu('add', $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK), $this->ldw($e, 16)), 0);
        $isInt = $this->f->newBlock();
        $isCell = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 24)], 0, true, '', 'ne', $isInt->id, $isCell->id));
        $this->start($isCell);
        $v = $this->cellElemRead($w);
        $this->cellRetain($v);
        $this->emit(new LirOp('mov', $d, [$v]));
        $this->br($join);
        $this->start($isInt);
        $this->emit(new LirOp('mov', $d, [$this->boxInt($w)]));
        $this->br($join);
        $this->start($icMiss);
        $missB = $this->f->newBlock();
        [$rec, $row] = $this->ptabLookup($cid, $nm, $missB);
        $vis = $this->f->newBlock();
        $hidden = $this->f->newBlock();
        $this->ptabVisible($row, $vis, $hidden);
        $this->start($hidden);
        $nullB = null;
        if ($this->quietProp) {
            $nullB = $this->f->newBlock();
        }
        $this->ptabHidden($rec, $row, $cid, $nm, MemoryAbi::PTAB_CLS_GET, $missB, $nullB);
        $this->start($vis);
        $this->ptabCodeTest($row, $code);
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $this->ptabLazy($o, $row, false);
        $this->ptabInit($o, $row, $nm, $nullB);
        $this->ptabReadArms($o, $row, $cid, $nm, $e, $d, $join);
        if ($nullB !== null) {
            $this->start($nullB);
            $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
            $this->br($join);
        }
        $this->start($missB);
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($tab as $k) {
            $groups[$missKey($k)][] = $k;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, 'c', $d, $join);
    }

    /**
     * The slot of visible row `$row` of object `$o` as a +1 cell into `$d` (then `$join`), by the row's read code; a plain
     * cell or int slot with no init test fills site cache `$ic` when the name is an immortal string.
     */
    private function ptabReadArms(int $o, int $row, int $cid, int $nm, int $e, int $d, LirBlock $join): void
    {
        $rc = $this->ldw($row, MemoryAbi::PTAB_ROW_READ);
        $kind = $this->aluK('andi', $rc, 0xFF);
        $sa = $this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_OFF));
        /** @var array<int, LirBlock> $arms */
        $arms = [];
        $codes = [self::UC_CELL, self::UC_INT, self::UC_BOOL, self::UC_FLOAT, self::UC_STR, self::UC_ARR, self::UC_OBJ];
        foreach ($codes as $i => $uc) {
            $arms[$uc] = $this->f->newBlock();
            if ($i + 1 < \count($codes)) {
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$kind], $uc, true, '', 'eq', $arms[$uc]->id, $next->id));
                $this->start($next);
            } else {
                $this->br($arms[$uc]);
            }
        }
        foreach ($arms as $uc => $b) {
            $this->start($b);
            if ($uc === self::UC_FLOAT) {
                $fv = $this->f->newFvreg();
                $this->emit(new LirOp('ldf', $fv, [$sa], 0));
                $this->emit(new LirOp('mov', $d, [$this->boxFloat($fv)]));
                $this->br($join);
                continue;
            }
            $w = $this->ldw($sa, 0);
            if ($uc === self::UC_CELL || $uc === self::UC_INT) {
                $this->ptabIcFill($e, $row, $rc, $cid, $nm, $uc === self::UC_INT ? 1 : 0);
            }
            if ($uc === self::UC_CELL) {
                $v = $this->cellElemRead($w);
                $this->cellRetain($v);
                $this->emit(new LirOp('mov', $d, [$v]));
            } elseif ($uc === self::UC_INT) {
                $this->emit(new LirOp('mov', $d, [$this->boxInt($w)]));
            } elseif ($uc === self::UC_BOOL) {
                $this->emit(new LirOp('mov', $d, [$this->boxPayload($w, MemoryAbi::CELL_TAG_BOOL)]));
            } else {
                // string / array / object: null (0, or the null string) is the null cell, else the payload boxed and retained
                $nul = $this->f->newBlock();
                $live = $this->f->newBlock();
                if ($uc === self::UC_ARR) {
                    $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $nul->id, $live->id));
                    $this->start($nul);
                    $this->emit(new LirOp('mov', $d, [$this->boxPayload($w, MemoryAbi::CELL_TAG_ARRAY)]));
                    $this->br($join);
                } else {
                    $chk = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $nul->id, $chk->id));
                    $this->start($chk);
                    if ($uc === self::UC_STR) {
                        $this->emit(new LirOp('cbr', -1, [$w, $this->nullStr()], 0, false, '', 'eq', $nul->id, $live->id));
                    } else {
                        $this->br($live);
                    }
                    $this->start($nul);
                    $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
                    $this->br($join);
                }
                $this->start($live);
                $tag = $uc === self::UC_STR ? MemoryAbi::CELL_TAG_PTR : ($uc === self::UC_ARR ? MemoryAbi::CELL_TAG_ARRAY : MemoryAbi::CELL_TAG_OBJ);
                $this->call($uc === self::UC_STR ? Runtime::RETAIN : ($uc === self::UC_ARR ? ArrayRuntime::RETAIN : ObjectRuntime::RETAIN), [$w], '');
                $this->emit(new LirOp('mov', $d, [$this->boxPayload($w, $tag, true)]));
            }
            $this->br($join);
        }
    }

    /**
     * The table part of {@see dynPropIsset} for object cell `$c` (class among `$tab`) into `$d`, then `$join`: a visible,
     * initialized slot that is not null is set; a hidden one is not (unless `__isset` answers it, or it counts as
     * undeclared); an undeclared name runs `$miss` over the table classes, grouped by `$missKey`.
     * @param string[] $tab
     */
    private function dynIssetTab(int $c, int $nm, string $name, array $tab, callable $miss, callable $missKey, int $d, LirBlock $join, ?LirBlock $code): void
    {
        $cid = $this->cellCid($c);
        $missB = $this->f->newBlock();
        $no = $this->f->newBlock();
        $yes = $this->f->newBlock();
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        [$e, $hit, $icMiss] = $this->ptabIcProbe($cid, $nm);
        $this->start($hit);
        $hc = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 24)], 0, true, '', 'ne', $yes->id, $hc->id));
        $this->start($hc);
        $hw = $this->ldw($this->alu('add', $o, $this->ldw($e, 16)), 0);
        $this->emit(new LirOp('cbr', -1, [$this->cellElemRead($hw), $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $yes->id));
        $this->start($icMiss);
        [$rec, $row] = $this->ptabLookup($cid, $nm, $missB);
        $vis = $this->f->newBlock();
        $hidden = $this->f->newBlock();
        $this->ptabVisible($row, $vis, $hidden);
        $this->start($hidden);
        $this->ptabHidden($rec, $row, $cid, $nm, MemoryAbi::PTAB_CLS_ISSET, $missB, $no);
        $this->start($vis);
        $this->ptabCodeTest($row, $code);
        $this->ptabLazy($o, $row, true);
        $this->ptabInit($o, $row, $nm, $no);
        $rc = $this->ldw($row, MemoryAbi::PTAB_ROW_READ);
        $kind = $this->aluK('andi', $rc, 0xFF);
        $w = $this->ldw($this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_OFF)), 0);
        $cell = $this->f->newBlock();
        $n1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_CELL, true, '', 'eq', $cell->id, $n1->id));
        $this->start($n1);
        $str = $this->f->newBlock();
        $n2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_STR, true, '', 'eq', $str->id, $n2->id));
        $this->start($n2);
        $obj = $this->f->newBlock();
        $n3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_OBJ, true, '', 'eq', $obj->id, $n3->id));
        $this->start($n3);
        $int = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_INT, true, '', 'eq', $int->id, $yes->id));
        $this->start($int);
        $this->ptabIcFill($e, $row, $rc, $cid, $nm, 1);
        $this->br($yes);
        $this->start($cell);
        $this->ptabIcFill($e, $row, $rc, $cid, $nm, 0);
        $this->emit(new LirOp('cbr', -1, [$this->cellElemRead($w), $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $no->id, $yes->id));
        $this->start($str);
        $s2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $no->id, $s2->id));
        $this->start($s2);
        $this->emit(new LirOp('cbr', -1, [$w, $this->nullStr()], 0, false, '', 'eq', $no->id, $yes->id));
        $this->start($obj);
        $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $no->id, $yes->id));
        $this->start($yes);
        $this->emit(new LirOp('const', $d, [], 1));
        $this->br($join);
        $this->start($no);
        $this->emit(new LirOp('const', $d, [], 0));
        $this->br($join);
        $this->start($missB);
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($tab as $k) {
            $groups[$missKey($k)][] = $k;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, 'i', $d, $join);
    }

    /** Is the function being lowered a dynamic-name store helper ({@see outlineDynStores}) whose class switch the table replaces? */
    private function ptabStoreOn(\Compile\Mir\StoreDynProp_ $n): bool
    {
        if (!isset(self::$dynHelpers[$this->fn]) || $n->value instanceof \Compile\Mir\RefCell_ || \str_contains((string)\getenv('NBE_OFF'), 'ptab')
            || (Program::$refCells && Program::$tref !== [] && !isset($this->callees[self::TREF_ASSIGN]))) {
            return false;
        }
        $e = \getenv('NBE_PTAB_MIN');
        $min = $e !== false && $e !== '' ? (int)$e : MemoryAbi::PTAB_MIN_CLASSES;
        $k = 0;
        foreach ($this->ct->classes as $c => $_) {
            if ($this->cellArmClass((string)$c) && ++$k >= $min) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does a store of class `$k`'s slots keep class arms for some name ({@see dynStoreTab}): a slot the generic store does not
     * serve (the unserialize row's code 0) or a readonly one.
     */
    private function ptabStoreCode(string $k): bool
    {
        foreach ($this->ptabSlots($k) as $ss) {
            foreach ($ss as $s) {
                if ($this->ptabStoreRowCode($k, $s)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Is the store of slot `$k::$s` code (class arms), not the table's? */
    private function ptabStoreRowCode(string $k, string $s): bool
    {
        $u = $this->unserRow($k, $s, true);
        if ($u === null || ((int)$u['code'] & 0xFF) === self::UC_ENUM) {
            return true;
        }
        for ($x = $k; $x !== '' && $this->ct->has($x); $x = $this->ct->classes[$x]->parent) {
            if ($this->ct->classes[$x]->propertyReadonly[$s] ?? false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The table part of {@see dynPropStore} for object cell `$c` (class among `$tab`): the row, its visibility, then the
     * generic store of the row's code ({@see unserArm}, php's coercion) and `$join`; a code or readonly row goes to `$code`
     * (the class arms of the code rows), an undeclared name (or a hidden one the class answers through `__set`) runs `$miss`
     * over the table classes, grouped by `$missKey`.
     * @param string[] $tab
     */
    private function dynStoreTab(\Compile\Mir\StoreDynProp_ $n, int $c, int $nm, string $name, array $tab, callable $miss, callable $missKey, string $rk, int $d, LirBlock $join, LirBlock $code): void
    {
        $cid = $this->cellCid($c);
        $missB = $this->f->newBlock();
        // the site cache keeps the visible row (class id, name) found (the scope is the helper's): a hit skips lookup and visibility
        [$e, $hit, $icMiss] = $this->ptabIcProbe($cid, $nm);
        $go = $this->f->newBlock();
        $rw = $this->f->newVreg();
        $this->start($hit);
        $this->emit(new LirOp('mov', $rw, [$this->ldw($e, 16)]));
        $this->br($go);
        $this->start($icMiss);
        [$rec, $row] = $this->ptabLookup($cid, $nm, $missB);
        $vis = $this->f->newBlock();
        $hidden = $this->f->newBlock();
        $this->ptabVisible($row, $vis, $hidden);
        $this->start($hidden);
        $this->ptabHidden($rec, $row, $cid, $nm, MemoryAbi::PTAB_CLS_SET, $missB, null);
        $this->start($vis);
        $this->emit(new LirOp('mov', $rw, [$row]));
        $fill = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($nm, MemoryAbi::STRING_RC_OFFSET), $this->kInt(MemoryAbi::STRING_RC_IMMORTAL)], 0, false, '', 'eq', $fill->id, $go->id));
        $this->start($fill);
        $this->emit(new LirOp('st', -1, [$cid, $e], 0));
        $this->emit(new LirOp('st', -1, [$nm, $e], 8));
        $this->emit(new LirOp('st', -1, [$row, $e], 16));
        $this->br($go);
        $this->start($go);
        $row = $rw;
        $cw = $this->ldw($row, MemoryAbi::PTAB_ROW_CODE);
        $kind = $this->aluK('andi', $cw, 0xFF);
        $b1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_CODE, true, '', 'eq', $code->id, $b1->id));
        $this->start($b1);
        $b2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_VIS), MemoryAbi::PTAB_VIS_RO)], 0, true, '', 'ne', $code->id, $b2->id));
        $this->start($b2);
        $val = $n->value;
        $mark = \count($this->tmpV);
        [$v, $raw] = $this->boxNode($val);
        $rel = self::kind($val->type) === 'c' || $val->type->kind === Type::KIND_INT ? ($this->cellOwned($val) ? 'c' : '') : $this->rawRel($val);
        $relV = $rel === 'c' ? $v : $raw;
        if ($rel !== '') {
            $this->pushTmp($relV, $rel);
        }
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $this->ptabLazy($o, $row, true);
        $sfx = $this->ldw($row, MemoryAbi::PTAB_ROW_SFX);
        $done = $this->f->newBlock();
        /** @var array<int, LirBlock> $arms */
        $arms = [];
        $codes = [self::UC_CELL, self::UC_INT, self::UC_BOOL, self::UC_FLOAT, self::UC_STR, self::UC_ARR, self::UC_OBJ];
        foreach ($codes as $uc) {
            $arms[$uc] = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$kind], $uc, true, '', 'eq', $arms[$uc]->id, $next->id));
            $this->start($next);
        }
        // any other code (an enum slot): the class arms
        $this->br($code);
        foreach ($arms as $uc => $b) {
            $this->start($b);
            $this->unserArm($uc, $o, $row, $cw, $sfx, $v, $code, false);
            $this->br($done);
        }
        $this->start($done);
        $this->truncTmp($mark);
        if ($rel !== '') {
            $this->releaseKind($rel, $relV);
        }
        $this->emit(new LirOp('mov', $d, [$this->cellZero($rk)]));
        $this->br($join);
        $this->start($missB);
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($tab as $k) {
            $groups[$missKey($k)][] = $k;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, $rk, $d, $join);
    }

    /**
     * The table part of {@see dynPropUnset} for object cell `$c` (class among `$tab`): a visible slot is emptied (a typed one
     * uninitialized again: its bit cleared) and its old value released; a readonly one raises php's Error unless it is
     * uninitialized and the scope is its declaring class; a hidden one raises (or goes to `__unset`); an undeclared name runs
     * `$miss` over the table classes, grouped by `$missKey`. Then `$join`.
     * @param string[] $tab
     */
    private function dynUnsetTab(int $c, int $nm, string $name, array $tab, callable $miss, callable $missKey, LirBlock $join, ?LirBlock $code): void
    {
        $cid = $this->cellCid($c);
        $missB = $this->f->newBlock();
        [$rec, $row] = $this->ptabLookup($cid, $nm, $missB);
        $vis = $this->f->newBlock();
        $hidden = $this->f->newBlock();
        $this->ptabVisible($row, $vis, $hidden);
        $this->start($hidden);
        $this->ptabHidden($rec, $row, $cid, $nm, MemoryAbi::PTAB_CLS_UNSET, $missB, null);
        $this->start($vis);
        $this->ptabCodeTest($row, $code);
        $o = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $mask = $this->ldw($row, MemoryAbi::PTAB_ROW_MASK);
        $iw = $this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_INIT));
        $ro = $this->f->newBlock();
        $rw = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_VIS), MemoryAbi::PTAB_VIS_RO)], 0, true, '', 'ne', $ro->id, $rw->id));
        $this->start($ro);
        // php: an initialized readonly property is never unset; an uninitialized one only from its class's scope
        $set = $this->f->newBlock();
        $unset = $this->f->newBlock();
        $chk = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$mask], 0, true, '', 'eq', $set->id, $chk->id));
        $this->start($chk);
        $this->emit(new LirOp('cbr', -1, [$this->alu('and', $this->ldw($iw, 0), $mask)], 0, true, '', 'ne', $set->id, $unset->id));
        $saved = $this->enterCold($set);
        $this->raiseParts('Error', [[$this->lit('Cannot unset readonly property '), 's'], [$this->ldw($row, MemoryAbi::PTAB_ROW_DNAME), 's'], [$this->lit('::$'), 's'], [$nm, 's']]);
        $this->cur = $saved;
        $this->start($unset);
        $s = $this->ptabScope();
        if ($s !== MemoryAbi::MTAB_SCOPE_ANY) {
            // ponytail: a subclass scope is refused too (php lets a class below the declaring one unset it)
            $bad = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->ldw($row, MemoryAbi::PTAB_ROW_DECL), $this->kInt($s)], 0, false, '', 'eq', $join->id, $bad->id));
            $saved = $this->enterCold($bad);
            $cur = $this->fnClass();
            $this->raiseParts('Error', [[$this->lit('Cannot unset readonly property '), 's'], [$this->ldw($row, MemoryAbi::PTAB_ROW_DNAME), 's'], [$this->lit('::$'), 's'], [$nm, 's'],
                [$this->lit(' from ' . ($s === 0 || $cur === '' ? 'global scope' : 'scope ' . \ltrim($this->ct->classes[$cur]->display(), '\\'))), 's']]);
            $this->cur = $saved;
        } else {
            $this->br($join);
        }
        $this->start($rw);
        $sa = $this->alu('add', $o, $this->ldw($row, MemoryAbi::PTAB_ROW_OFF));
        $kind = $this->aluK('andi', $this->ldw($row, MemoryAbi::PTAB_ROW_READ), 0xFF);
        $old = $this->ldw($sa, 0);
        $typed = $this->f->newBlock();
        $plain = $this->f->newBlock();
        $rel = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$mask], 0, true, '', 'ne', $typed->id, $plain->id));
        $this->start($typed);
        // uninitialized again: the bit cleared, the slot zeroed (a cell slot: null)
        $this->emit(new LirOp('st', -1, [$this->alu('and', $this->ldw($iw, 0), $this->alu('eor', $mask, $this->kInt(-1))), $iw], 0));
        $tc = $this->f->newBlock();
        $tz = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_CELL, true, '', 'eq', $tc->id, $tz->id));
        $this->start($tc);
        $this->emit(new LirOp('st', -1, [$this->cellConst(MemoryAbi::CELL_NULL), $sa], 0));
        $this->br($rel);
        $this->start($tz);
        $this->emit(new LirOp('st', -1, [$this->kInt(0), $sa], 0));
        $this->br($rel);
        $this->start($plain);
        // a slot with no init bit: its kind's empty value (php: undefined; a read after it sees the empty value)
        $pc = $this->f->newBlock();
        $pn = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_CELL, true, '', 'eq', $pc->id, $pn->id));
        $this->start($pc);
        $this->emit(new LirOp('st', -1, [$this->cellConst(MemoryAbi::CELL_NULL), $sa], 0));
        $this->br($rel);
        $this->start($pn);
        $ps = $this->f->newBlock();
        $pz = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$kind], self::UC_STR, true, '', 'eq', $ps->id, $pz->id));
        $this->start($ps);
        $this->emit(new LirOp('st', -1, [$this->lit(''), $sa], 0));
        $this->br($rel);
        $this->start($pz);
        $this->emit(new LirOp('st', -1, [$this->kInt(0), $sa], 0));
        $this->br($rel);
        $this->start($rel);
        foreach ([[self::UC_CELL, 'c'], [self::UC_STR, 's'], [self::UC_ARR, 'a'], [self::UC_OBJ, 'o']] as [$uc, $rk]) {
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$kind], $uc, true, '', 'eq', $yes->id, $no->id));
            $this->start($yes);
            if ($rk === 'c') {
                $this->cellDrop($this->cellMark($old));
                $this->checkExc($this->stmtLive);
            } else {
                $this->releaseKind($rk, $old);
            }
            $this->br($join);
            $this->start($no);
        }
        $this->br($join);
        $this->start($missB);
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($tab as $k) {
            $groups[$missKey($k)][] = $k;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, 'i', $this->f->newVreg(), $join);
    }

    /** Is the function being lowered a dynamic-name unset helper ({@see outlineDynStores}) whose class switch the table replaces? */
    private function ptabUnsetOn(): bool
    {
        if (!isset(self::$dynHelpers[$this->fn]) || \str_contains((string)\getenv('NBE_OFF'), 'ptab')) {
            return false;
        }
        $e = \getenv('NBE_PTAB_MIN');
        $min = $e !== false && $e !== '' ? (int)$e : MemoryAbi::PTAB_MIN_CLASSES;
        $k = 0;
        foreach ($this->ct->classes as $c => $_) {
            if ($this->cellArmClass((string)$c) && ++$k >= $min) {
                return true;
            }
        }
        return false;
    }
}
