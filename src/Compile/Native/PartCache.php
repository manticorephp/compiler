<?php

namespace Compile\Native;

/**
 * The native compile cache (docs/design/native/cache.md): one entry per function. The key is the function's LIR as
 * the inliner receives it, the state of every callee it may inline (that callee's own key, Merkle-style), the knobs
 * that change optimization or selection, the target and the compiler's identity. The value is the optimized LIR
 * (what later callers inline) and the selected machine code. Correctness never rests on normalization: a key covers
 * every input of the function's output, so a hit is the bytes a miss would produce.
 */
final class PartCache
{
    private const FORMAT = 'npc5';
    /** other compiler identities whose entries survive a new identity's first open, most recently written first */
    private const KEEP = 3;
    /** The machine code of an entry whose function was inlined everywhere and never selected */
    public const UNSELECTED = "\x00";
    /** set by `compile --backend=native` unless `--no-cache` / `NBE_CACHE=0`; off for tools that call Program directly */
    public static bool $on = false;
    public int $hits = 0;
    public int $misses = 0;
    public int $bytesIn = 0;
    public int $bytesOut = 0;
    private string $dir = '';
    private string $env = '';

    /** null when the compiler has no stable identity (run under Zend) or the cache directory cannot be made */
    public static function open(): ?self
    {
        if (!self::$on) {
            return null;
        }
        try {
            $id = \Manticore\self_exe_id();
        } catch (\Throwable $e) {
            return null;
        }
        if ($id === '') {
            return null;
        }
        $c = new self();
        $tag = \sha1(self::FORMAT . "\0" . \Manticore\Version::STRING . "\0" . $id);
        $root = \dirname(\Manticore\obj_cache_dir()) . '/native-parts';
        $c->dir = $root . '/' . $tag;
        if (!\is_dir($c->dir)) {
            if (!@\mkdir($c->dir, 0777, true) && !\is_dir($c->dir)) {
                return null;
            }
            self::prune($root, $tag);
        }
        $off = \array_keys(Optimize::$off);
        \sort($off);
        $c->env = \implode("\x1f", [
            Target::$x64 ? 'x64' : 'arm64', Target::$linux ? 'linux' : 'darwin', \implode(',', $off),
            Arm64\Isel::$noLeaf ? 'noleaf' : '', Program::$check ? 'check' : '', ObjectRuntime::$poison ? 'poison' : '',
            CrashTrace::$on ? 'ct' : '', Debug::$full ? 'g' : '',
            (string)Inline::$always, (string)Inline::$loopPer, (string)Inline::$loopMax, (string)Inline::$single,
            (string)Inline::$callerMax, (string)Inline::$maxFrameSlots,
        ]) . "\x1e";
        return $c;
    }

    /**
     * A new compiler identity starts its own directory; of the other identities only the most recently written
     * {@see KEEP} stay (compilers of sibling worktrees in use at once), and none that nothing has written for a day.
     * Every rebuild of the compiler orphans its predecessor's entries for good, and a day of rebuilds over a corpus
     * once left 80 GB of them, so age alone is no bound.
     */
    private static function prune(string $root, string $keep): void
    {
        $ents = \scandir($root);
        if ($ents === false) {
            return;
        }
        /** @var array<string, int> $age */
        $age = [];
        foreach ($ents as $e) {
            $e = (string)$e;
            if (\strlen($e) === 40 && $e !== $keep && \preg_match('/^[0-9a-f]{40}$/', $e) === 1) {
                $m = \filemtime($root . '/' . $e);
                $age[$e] = $m === false ? 0 : $m;
            }
        }
        \arsort($age);
        $n = 0;
        foreach ($age as $e => $m) {
            $n++;
            if ($n > self::KEEP || $m < \time() - 86400) {
                \Manticore\system('rm -rf ' . \escapeshellarg($root . '/' . $e) . ' >/dev/null 2>&1 &');
            }
        }
    }

    public function key(string $lir, string $callees): string
    {
        return \sha1($this->env . $lir . "\x1e" . $callees);
    }

    /**
     * @return array{int, int, int, int, string, string}|null [budget the inliner spent, its valid range lo, hi, the
     *     optimized body's size (negative: the LIR is a stub, {@see encodeStub}), its LIR, machine code]
     */
    public function get(string $key): ?array
    {
        $p = $this->dir . '/' . $key;
        $s = @\file_get_contents($p);
        if (!\is_string($s)) {
            $this->misses++;
            return null;
        }
        $f = \explode("\x1d", $s, 7);
        if (\count($f) !== 7 || $f[0] !== self::FORMAT) {
            $this->misses++;
            return null;
        }
        $this->hits++;
        $this->bytesIn += \strlen($s);
        return [(int)$f[1], (int)$f[2], (int)$f[3], (int)$f[4], $f[5], $f[6]];
    }

    /** @param int[] $budget [spent, lo, hi] ({@see Inline::charge}) */
    public function put(string $key, array $budget, int $size, string $lir, string $insts): void
    {
        $s = self::FORMAT . "\x1d" . \implode("\x1d", $budget) . "\x1d" . (string)$size . "\x1d" . $lir . "\x1d" . $insts;
        $p = $this->dir . '/' . $key;
        $tmp = $p . '.tmp' . (string)\getmypid();
        if (@\file_put_contents($tmp, $s) === \strlen($s)) {
            @\rename($tmp, $p);
            $this->bytesOut += \strlen($s);
        } else {
            @\unlink($tmp);
        }
    }

    /**
     * The function's LIR as text: every field a pass or Isel reads, in order. An op's symbol is its index in the
     * function's symbol table (the header's last field): a call names one of a few hundred helpers, a third of the text
     * that parks every lowered body ({@see Program::park}) when spelled out per op.
     */
    public static function encodeLir(LirFunc $f): string
    {
        $inl = [];
        foreach ($f->inlined as $id => $sym) {
            $inl[] = (string)$id . "\x1c" . $sym;
        }
        $sc = [];
        foreach ($f->scopes as $id => $s) {
            $sc[] = (string)$id . "\x1c" . $s[0] . "\x1c" . (string)$s[1] . "\x1c" . (string)$s[2];
        }
        $out = $f->name . "\x1f" . $f->symbol . "\x1f" . (string)$f->nextVreg . "\x1f" . (string)$f->nextBlock . "\x1f"
            . (string)$f->frameSlots . "\x1f" . $f->file . "\x1f" . \implode(',', \array_keys($f->fpr)) . "\x1f"
            . \implode(',', \array_keys($f->cellVregs)) . "\x1f" . \implode("\x1b", $inl) . "\x1f" . \implode("\x1b", $sc);
        /** @var array<string, int> $st symbol → index */
        $st = [];
        $body = '';
        foreach ($f->blocks as $b) {
            $body .= "\x1e" . (string)$b->id;
            foreach ($b->ops as $o) {
                $sym = '';
                if ($o->sym !== '') {
                    if (!isset($st[$o->sym])) {
                        $st[$o->sym] = \count($st);
                    }
                    $sym = (string)$st[$o->sym];
                }
                // a default field is empty, trailing empty fields are dropped (−1 for dst / t1 / t2, 0 otherwise)
                $body .= "\n" . \rtrim($o->op . "\x1f" . ($o->dst === -1 ? '' : (string)$o->dst) . "\x1f" . \implode(',', $o->srcs)
                    . "\x1f" . ($o->imm === 0 ? '' : (string)$o->imm) . "\x1f" . ($o->hasImm ? '1' : '') . "\x1f" . $sym
                    . "\x1f" . $o->cond . "\x1f" . ($o->t1 === -1 ? '' : (string)$o->t1) . "\x1f" . ($o->t2 === -1 ? '' : (string)$o->t2)
                    . "\x1f" . ($o->line === 0 ? '' : (string)$o->line) . "\x1f" . ($o->scope === 0 ? '' : (string)$o->scope), "\x1f");
            }
        }
        /** @var string[] $syms */
        $syms = [];
        foreach ($st as $sym => $_) {
            $syms[] = (string)$sym;
        }
        return $out . "\x1f" . \implode("\x1b", $syms) . $body;
    }

    /**
     * What a hit of a body no caller can inline needs ({@see Inline::inlinable}): the header (debug file, inline
     * scopes) and one block naming every function and data symbol it references, for `Program::live`. Only with
     * its machine code: a stub is never selected.
     */
    public static function encodeStub(LirFunc $f): string
    {
        $g = new LirFunc($f->name, $f->symbol);
        $g->file = $f->file;
        $g->scopes = $f->scopes;
        $g->inlined = $f->inlined;
        $b = new LirBlock(0);
        /** @var array<string, bool> $seen */
        $seen = [];
        foreach ($f->blocks as $fb) {
            foreach ($fb->ops as $op) {
                $syms = $op->op === 'adr' ? [$op->sym] : Inline::callees($op);
                foreach ($syms as $sym) {
                    $k = ($op->op === 'adr' ? 'a' : 'c') . $sym;
                    if (!isset($seen[$k])) {
                        $seen[$k] = true;
                        $b->ops[] = new LirOp($op->op === 'adr' ? 'adr' : 'call', 0, [], 0, false, $sym);
                    }
                }
            }
        }
        $b->ops[] = new LirOp('ret');
        $g->blocks = [$b];
        return self::encodeLir($g);
    }

    /** Refill `$f` (same name and symbol) from {@see encodeLir}'s text. */
    public static function decodeLir(string $s, LirFunc $f): void
    {
        // block by block (an exploded array of every block was a giant body's text again, in small strings the pool keeps)
        $len = \strlen($s);
        $cut = \strpos($s, "\x1e");
        if ($cut === false) {
            $cut = $len;
        }
        $h = \explode("\x1f", \substr($s, 0, $cut));
        $f->nextVreg = (int)$h[2];
        $f->nextBlock = (int)$h[3];
        $f->frameSlots = (int)$h[4];
        $f->file = $h[5];
        $f->fpr = [];
        if ($h[6] !== '') {
            foreach (\explode(',', $h[6]) as $v) {
                $f->fpr[(int)$v] = true;
            }
        }
        $f->cellVregs = [];
        if ($h[7] !== '') {
            foreach (\explode(',', $h[7]) as $v) {
                $f->cellVregs[(int)$v] = true;
            }
        }
        $f->inlined = [];
        if ($h[8] !== '') {
            foreach (\explode("\x1b", $h[8]) as $e) {
                $p = \explode("\x1c", $e);
                $f->inlined[(int)$p[0]] = $p[1];
            }
        }
        $f->scopes = [];
        if ($h[9] !== '') {
            foreach (\explode("\x1b", $h[9]) as $e) {
                $p = \explode("\x1c", $e);
                $f->scopes[(int)$p[0]] = [$p[1], (int)$p[2], (int)$p[3]];
            }
        }
        /** @var string[] $syms */
        $syms = $h[10] !== '' ? \explode("\x1b", $h[10]) : [];
        /** @var LirBlock[] $blocks */
        $blocks = [];
        // op names and conditions shared, one string each: an exploded field is its own allocation per op
        /** @var array<string, string> $names */
        $names = [];
        for ($q = $cut + 1; $q <= $len; $q = $cut + 1) {
            $cut = \strpos($s, "\x1e", $q);
            if ($cut === false) {
                $cut = $len;
            }
            $lines = \explode("\n", \substr($s, $q, $cut - $q));
            $b = new LirBlock((int)$lines[0]);
            $m = \count($lines);
            for ($j = 1; $j < $m; $j++) {
                $x = \explode("\x1f", $lines[$j]);
                $k = \count($x);
                /** @var int[] $srcs */
                $srcs = [];
                if ($k > 2 && $x[2] !== '') {
                    foreach (\explode(',', $x[2]) as $v) {
                        $srcs[] = (int)$v;
                    }
                }
                $name = $names[$x[0]] ??= $x[0];
                $cond = $k > 6 ? ($names[$x[6]] ??= $x[6]) : '';
                $op = new LirOp(
                    $name,
                    $k > 1 && $x[1] !== '' ? (int)$x[1] : -1,
                    $srcs,
                    $k > 3 ? (int)$x[3] : 0,
                    $k > 4 && $x[4] === '1',
                    $k > 5 && $x[5] !== '' ? $syms[(int)$x[5]] : '',
                    $cond,
                    $k > 7 && $x[7] !== '' ? (int)$x[7] : -1,
                    $k > 8 && $x[8] !== '' ? (int)$x[8] : -1,
                );
                $op->line = $k > 9 ? (int)$x[9] : 0;
                $op->scope = $k > 10 ? (int)$x[10] : 0;
                $b->ops[] = $op;
            }
            $blocks[] = $b;
        }
        $f->blocks = $blocks;
    }

    /** (one string grown in place: a line string each was a giant function's ~1 M small blocks, kept by the pool) */
    public static function encodeInsts(InstList $insts): string
    {
        $out = '';
        $c = $insts->count();
        for ($i = 0; $i < $c; $i++) {
            $imm = $insts->imm[$i];
            $out .= ($i > 0 ? "\n" : '') . \rtrim($insts->op[$i] . "\x1f" . \implode(',', $insts->regs($i)) . "\x1f" . ($imm === 0 ? '' : (string)$imm) . "\x1f" . $insts->sym[$i], "\x1f");
        }
        return $out;
    }

    public static function decodeInsts(string $s): InstList
    {
        $out = new InstList();
        if ($s === '') {
            return $out;
        }
        // line by line, not one exploded array of every line; op names shared
        /** @var array<string, string> $names */
        $names = [];
        $len = \strlen($s);
        for ($p = 0; $p <= $len; $p = $e + 1) {
            $e = \strpos($s, "\n", $p);
            if ($e === false) {
                $e = $len;
            }
            $x = \explode("\x1f", \substr($s, $p, $e - $p), 4);
            $k = \count($x);
            /** @var list<int> $r */
            $r = [];
            if ($k > 1 && $x[1] !== '') {
                foreach (\explode(',', $x[1]) as $v) {
                    $r[] = (int)$v;
                }
            }
            $out->add($names[$x[0]] ??= $x[0], $r, $k > 2 ? (int)$x[2] : 0, $k > 3 ? $x[3] : '');
        }
        return $out;
    }
}
