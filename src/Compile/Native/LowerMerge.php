<?php

namespace Compile\Native;

/**
 * What a `-j` lowering worker hands its parent besides the bodies (docs/design/native/parallel.md §8): the entries it
 * added to the program-wide sets the lowering fills (data symbols, used classes / enums / closures, raise and clone
 * demand, late helpers, trampolines, generator descriptors, typed-property sources, the runtime's data and flags),
 * against a copy taken at the fork. The parent unions them; {@see Lower::settle} then orders every set by key, so the
 * merged program is the serial one. An entry two processes made with different contents is an order dependence the
 * lowering must not have: it throws.
 */
trait LowerMerge
{
    /** The lowering as forked (a `-j` lowering worker): what {@see parDelta} compares against */
    private ?Lower $par0 = null;
    private ?Runtime $parRt0 = null;
    /** @var array<string, string> {@see Program::$tref} as forked */
    private array $parTref0 = [];

    public function parFork(Runtime $rt): void
    {
        $this->par0 = clone $this;
        $this->parRt0 = clone $rt;
        $this->parTref0 = Program::$tref;
    }

    /** This worker's additions since {@see parFork}, as one message for {@see parMerge}. */
    public function parDelta(Runtime $rt): string
    {
        $o = $this->par0;
        $r0 = $this->parRt0;
        if ($o === null || $r0 === null) {
            throw new \LogicException('native: lowering delta without a fork copy');
        }
        /** @var list<string> $f */
        $f = [
            self::dStr($this->data, $o->data), self::dStr($this->ptrData, $o->ptrData), self::dStr($this->rwData, $o->rwData),
            self::dStr($this->strNames, $o->strNames), self::dStr($this->cellStrInits, $o->cellStrInits),
            self::dSet($this->usedClasses, $o->usedClasses), self::dSet($this->usedEnums, $o->usedEnums),
            self::dSet($this->raiseUsed, $o->raiseUsed), self::dSet($this->cloneClasses, $o->cloneClasses),
            self::dSet($this->handlers, $o->handlers), self::dSet($this->ffiLibs, $o->ffiLibs), self::dSet($this->late, $o->late),
        ];
        $s = '';
        foreach ($this->usedClosures as $id => $_) {
            if (!isset($o->usedClosures[$id])) {
                $s .= Wire::pack([(string)$id]);
            }
        }
        $f[] = $s;
        $s = '';
        foreach ($this->relocs as $sym => $rel) {
            $old = $o->relocs[$sym] ?? null;
            if ($old === $rel) {
                continue;
            }
            $e = '';
            foreach ($rel as $off => $t) {
                if (($old[$off] ?? null) !== $t) {
                    $e .= Wire::pack([(string)$off, $t]);
                }
            }
            $s .= Wire::pack([$sym, $e]);
        }
        $f[] = $s;
        $s = '';
        foreach ($this->ccTramps as $name => $_) {
            if (!isset($o->ccTramps[$name])) {
                $s .= Wire::pack([$name]);
            }
        }
        $f[] = $s;
        $s = '';
        foreach ($this->genDescs as $res => [$size, $pins]) {
            if (!isset($o->genDescs[$res])) {
                $e = '';
                foreach ($pins as $w => $rel) {
                    $e .= Wire::pack([(string)$w, $rel]);
                }
                $s .= Wire::pack([$res, (string)$size, $e]);
            }
        }
        $f[] = $s;
        $f[] = ($this->tablesUsed ? '1' : '0') . ($this->cloViews ? '1' : '0') . ($this->cloRebinds ? '1' : '0');
        $f[] = self::dStr(Program::$tref, $this->parTref0);
        $f[] = self::dStr($rt->data, $r0->data);
        $s = '';
        foreach ($rt->bss as $sym => $n) {
            if (($r0->bss[$sym] ?? -1) !== $n) {
                $s .= Wire::pack([$sym, (string)$n]);
            }
        }
        $f[] = $s;
        $f[] = self::dSet($rt->raisedClasses, $r0->raisedClasses);
        $f[] = ($rt->needsCname ? '1' : '0') . ($rt->needsTostr ? '1' : '0') . ($rt->needsOcmp ? '1' : '0')
            . ($rt->exitUsed ? '1' : '0') . ($rt->fibers ? '1' : '0');
        $f[] = self::dSet($this->raisePartsUsed, $o->raisePartsUsed);
        return Wire::pack($f);
    }

    /** A worker's {@see parDelta} into this (the parent's) lowering and runtime. */
    public function parMerge(string $msg, Runtime $rt): void
    {
        $f = Wire::unpack($msg);
        if (\count($f) !== 23) {
            throw new \LogicException('native: malformed lowering delta');
        }
        $this->data = self::mStr($this->data, $f[0], 'data');
        $this->ptrData = self::mStr($this->ptrData, $f[1], 'ptrData');
        $this->rwData = self::mStr($this->rwData, $f[2], 'rwData');
        $this->strNames = self::mStr($this->strNames, $f[3], 'strNames');
        $this->cellStrInits = self::mStr($this->cellStrInits, $f[4], 'cellStrInits');
        $this->usedClasses = self::mSet($this->usedClasses, $f[5]);
        $this->usedEnums = self::mSet($this->usedEnums, $f[6]);
        $this->raiseUsed = self::mSet($this->raiseUsed, $f[7]);
        $this->cloneClasses = self::mSet($this->cloneClasses, $f[8]);
        $this->handlers = self::mSet($this->handlers, $f[9]);
        $this->ffiLibs = self::mSet($this->ffiLibs, $f[10]);
        $this->late = self::mSet($this->late, $f[11]);
        foreach (Wire::unpack($f[12]) as $id) {
            $this->usedClosures[(int)$id] = true;
        }
        $e = Wire::unpack($f[13]);
        $n = \count($e);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $sym = $e[$i];
            $rel = $this->relocs[$sym] ?? [];
            $r = Wire::unpack($e[$i + 1]);
            $m = \count($r);
            for ($j = 0; $j + 1 < $m; $j += 2) {
                $off = (int)$r[$j];
                if (isset($rel[$off]) && $rel[$off] !== $r[$j + 1]) {
                    throw new \LogicException('native: parallel lowering: relocation ' . $sym . '+' . (string)$off . ' differs between workers');
                }
                $rel[$off] = $r[$j + 1];
            }
            $this->relocs[$sym] = $rel;
        }
        foreach (Wire::unpack($f[14]) as $name) {
            $fd = $this->callees[$name] ?? null;
            if ($fd === null) {
                throw new \LogicException('native: parallel lowering: trampoline of an unknown function ' . $name);
            }
            $this->ccTramps[$name] = $fd;
        }
        $e = Wire::unpack($f[15]);
        $n = \count($e);
        for ($i = 0; $i + 2 < $n; $i += 3) {
            /** @var array<int, string> $pins */
            $pins = [];
            $r = Wire::unpack($e[$i + 2]);
            $m = \count($r);
            for ($j = 0; $j + 1 < $m; $j += 2) {
                $pins[(int)$r[$j]] = $r[$j + 1];
            }
            $this->genDescs[$e[$i]] = [(int)$e[$i + 1], $pins];
        }
        $b = $f[16];
        $this->tablesUsed = $this->tablesUsed || $b[0] === '1';
        $this->cloViews = $this->cloViews || $b[1] === '1';
        $this->cloRebinds = $this->cloRebinds || $b[2] === '1';
        $e = Wire::unpack($f[17]);
        $n = \count($e);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $old = Program::$tref[$e[$i]] ?? '';
            if ($old !== '' && $old !== $e[$i + 1]) {
                throw new \LogicException('native: parallel lowering: typed-property source ' . $e[$i] . ' differs between workers');
            }
            Program::$tref[$e[$i]] = $e[$i + 1];
        }
        $rt->data = self::mStr($rt->data, $f[18], 'runtime data');
        $e = Wire::unpack($f[19]);
        $n = \count($e);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $v = (int)$e[$i + 1];
            if (isset($rt->bss[$e[$i]]) && $rt->bss[$e[$i]] !== $v) {
                throw new \LogicException('native: parallel lowering: runtime bss ' . $e[$i] . ' differs between workers');
            }
            $rt->bss[$e[$i]] = $v;
        }
        $rt->raisedClasses = self::mSet($rt->raisedClasses, $f[20]);
        $b = $f[21];
        $rt->needsCname = $rt->needsCname || $b[0] === '1';
        $rt->needsTostr = $rt->needsTostr || $b[1] === '1';
        $rt->needsOcmp = $rt->needsOcmp || $b[2] === '1';
        $rt->exitUsed = $rt->exitUsed || $b[3] === '1';
        $rt->fibers = $rt->fibers || $b[4] === '1';
        $this->raisePartsUsed = self::mSet($this->raisePartsUsed, $f[22]);
    }

    /**
     * @param array<string, string> $now
     * @param array<string, string> $was
     */
    private static function dStr(array $now, array $was): string
    {
        $s = '';
        foreach ($now as $k => $v) {
            if (($was[$k] ?? null) !== $v) {
                $s .= Wire::pack([(string)$k, $v]);
            }
        }
        return $s;
    }

    /**
     * @param array<string, bool> $now
     * @param array<string, bool> $was
     */
    private static function dSet(array $now, array $was): string
    {
        $s = '';
        foreach ($now as $k => $v) {
            if (($was[$k] ?? null) !== $v) {
                $s .= Wire::pack([(string)$k, $v ? '1' : '0']);
            }
        }
        return $s;
    }

    /**
     * @param array<string, string> $into
     * @return array<string, string>
     */
    private static function mStr(array $into, string $msg, string $what): array
    {
        $e = Wire::unpack($msg);
        $n = \count($e);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $k = $e[$i];
            if (isset($into[$k]) && $into[$k] !== $e[$i + 1]) {
                throw new \LogicException('native: parallel lowering: ' . $what . ' ' . $k . ' differs between workers (' . $into[$k] . ' vs ' . $e[$i + 1] . ')');
            }
            $into[$k] = $e[$i + 1];
        }
        return $into;
    }

    /**
     * @param array<string, bool> $into
     * @return array<string, bool>
     */
    private static function mSet(array $into, string $msg): array
    {
        $e = Wire::unpack($msg);
        $n = \count($e);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $into[$e[$i]] = ($into[$e[$i]] ?? false) || $e[$i + 1] === '1';
        }
        return $into;
    }
}
