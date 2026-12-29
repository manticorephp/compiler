<?php

namespace Compile\Native;

/**
 * The native compile cache (docs/design/native/cache.md): one entry per function. The key is the function's LIR as
 * the inliner receives it, the state of every callee it may inline (that callee's own key, Merkle-style), the knobs
 * that change optimization or selection, the target and the identity of the compiler's code generation ({@see BackendId}). The value is the optimized LIR
 * (what later callers inline) and the selected machine code. Correctness never rests on normalization: a key covers
 * every input of the function's output, so a hit is the bytes a miss would produce.
 */
final class PartCache
{
    private const FORMAT = 'npc9';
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
        if (!self::$on || Program::$keepInsts) {
            // (--emit-asm keeps instructions; an entry holds encoded machine code)
            return null;
        }
        $id = BackendId::$code;
        if ($id[0] === '@') {
            // no digest of its own code (LLVM built it, or Zend runs it): the binary's identity, a new one every rebuild
            try {
                $id = \Manticore\self_exe_id();
            } catch (\Throwable $e) {
                return null;
            }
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
        \Compile\Stats::line('native cache id ' . $id);
        self::pruneSize($c->dir);
        $off = \array_keys(Optimize::$off);
        \sort($off);
        $c->env = \implode("\x1f", [
            Target::$x64 ? 'x64' : 'arm64', Target::$linux ? 'linux' : 'darwin', \implode(',', $off),
            Arm64\Isel::$noLeaf ? 'noleaf' : '', Program::$check ? 'check' : '', ObjectRuntime::$poison ? 'poison' : '',
            CrashTrace::$on ? 'ct' : '', Debug::$full ? 'g' : '',
            (string)Inline::$always, (string)Inline::$loopPer, (string)Inline::$loopMax, (string)Inline::$single,
            (string)Inline::$callerMax, (string)Inline::$maxFrameSlots, (string)Inline::$growPct, (string)Inline::$growAdd,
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

    /**
     * Entries outlive a rebuild of the compiler ({@see BackendId}), so one directory is bounded too: past
     * `NBE_CACHE_MAX_MB` (default 2048) the least recently used go, checked at most once an hour in a detached process,
     * and only what nothing has used since the check before (a compile links cached objects where they lie).
     * ponytail: a compile that takes an object during the check itself can lose it: its link fails, a rerun works.
     */
    private static function pruneSize(string $dir): void
    {
        $m = @\filemtime($dir . '/pruned');
        if ($m === false) {
            @\touch($dir . '/pruned');
            return;
        }
        if ($m > \time() - 3600) {
            return;
        }
        $e = \getenv('NBE_CACHE_MAX_MB');
        $cap = \max(1, \is_string($e) && $e !== '' ? (int)$e : 2048) * 1048576;
        \Manticore\system('(cd ' . \escapeshellarg($dir) . ' && ls -lt | awk -v cap=' . (string)$cap
            . " '\$9 == \"pruned\" { old = 1 } \$9 ~ /^(c-)?[0-9a-f]+(\\.o)?\$/ { s += \$5; if (old && s > cap) print \$9 }'"
            . ' | xargs rm -f; touch pruned) >/dev/null 2>&1 &');
    }

    public function key(string $lir, string $callees): string
    {
        return \sha1($this->env . $lir . "\x1e" . $callees);
    }

    /**
     * @return array{int, string, string}|null [the optimized body's size (negative: the LIR is a stub,
     *     {@see encodeStub}), its LIR, machine code]
     */
    public function get(string $key): ?array
    {
        $p = $this->dir . '/' . $key;
        $s = @\file_get_contents($p);
        if (!\is_string($s)) {
            $this->misses++;
            return null;
        }
        // FORMAT, size, the LIR's byte length, then the LIR (binary) and the machine code
        $f = \explode("\x1d", $s, 4);
        if (\count($f) !== 4 || $f[0] !== self::FORMAT || \strlen($f[3]) < (int)$f[2]) {
            $this->misses++;
            return null;
        }
        $this->hits++;
        @\touch($p);
        $this->bytesIn += \strlen($s);
        $n = (int)$f[2];
        return [(int)$f[1], \substr($f[3], 0, $n), \substr($f[3], $n)];
    }

    public function put(string $key, int $size, string $lir, string $insts): void
    {
        $s = self::FORMAT . "\x1d" . (string)$size . "\x1d" . (string)\strlen($lir) . "\x1d" . $lir . $insts;
        $p = $this->dir . '/' . $key;
        $tmp = $p . '.tmp' . (string)\getmypid();
        if (@\file_put_contents($tmp, $s) === \strlen($s)) {
            @\rename($tmp, $p);
            $this->bytesOut += \strlen($s);
        } else {
            @\unlink($tmp);
        }
    }

    /** A chunk object's bundle format (docs/design/native/object-chunks.md) */
    private const CHUNK_FORMAT = 'ncb2';

    /** Where the object of chunk key `$key` lives (beside its bundle) */
    public function chunkObject(string $key): string
    {
        return $this->dir . '/c-' . $key . '.o';
    }

    /** A chunk's bundle (`Program::chunkHits`), null when it or its object is missing */
    public function getChunk(string $key): ?string
    {
        $p = $this->dir . '/c-' . $key;
        $s = @\file_get_contents($p);
        if (!\is_string($s) || !\str_starts_with($s, self::CHUNK_FORMAT . "\x1d") || !\is_file($p . '.o')) {
            return null;
        }
        @\touch($p);
        @\touch($p . '.o');
        $this->bytesIn += \strlen($s);
        return \substr($s, \strlen(self::CHUNK_FORMAT) + 1);
    }

    /** Write a chunk's bundle; its object is already in place ({@see chunkObject}) */
    public function putChunk(string $key, string $bundle): void
    {
        $s = self::CHUNK_FORMAT . "\x1d" . $bundle;
        $p = $this->dir . '/c-' . $key;
        $tmp = $p . '.tmp' . (string)\getmypid();
        if (@\file_put_contents($tmp, $s) === \strlen($s)) {
            @\rename($tmp, $p);
            $this->bytesOut += \strlen($s);
        } else {
            @\unlink($tmp);
        }
    }

    /** op names and conditions as literals ({@see decodeLir} maps a decoded name to its literal) */
    private const NAMES = [
        'param' => 'param', 'const' => 'const', 'mov' => 'mov', 'add' => 'add', 'sub' => 'sub', 'mul' => 'mul',
        'and' => 'and', 'orr' => 'orr', 'eor' => 'eor', 'addi' => 'addi', 'subi' => 'subi', 'lsli' => 'lsli',
        'lsri' => 'lsri', 'asri' => 'asri', 'andi' => 'andi', 'orri' => 'orri', 'eori' => 'eori', 'smulh' => 'smulh',
        'umulh' => 'umulh', 'msub' => 'msub', 'shr' => 'shr', 'smod2' => 'smod2', 'shl' => 'shl', 'sar' => 'sar',
        'div' => 'div', 'mod' => 'mod', 'neg' => 'neg', 'not' => 'not', 'bnot' => 'bnot', 'cset' => 'cset', 'sel' => 'sel', 'eqany' => 'eqany',
        'veqw' => 'veqw', 'vfindb' => 'vfindb', 'vhighb' => 'vhighb', 'vcntb' => 'vcntb', 'vsetb' => 'vsetb', 'vrepb' => 'vrepb', 'vflipb' => 'vflipb', 'vrev16b' => 'vrev16b', 'vtbl64b' => 'vtbl64b',
        'vtbl128b' => 'vtbl128b', 'crc32' => 'crc32', 'addl' => 'addl', 'ldx' => 'ldx', 'stx' => 'stx', 'ldfx' => 'ldfx', 'stfx' => 'stfx', 'bfx' => 'bfx',
        'fconst' => 'fconst', 'fadd' => 'fadd', 'fsub' => 'fsub', 'fmul' => 'fmul', 'fdiv' => 'fdiv',
        'fneg' => 'fneg', 'fabs' => 'fabs', 'fsqrt' => 'fsqrt', 'frintm' => 'frintm', 'frintp' => 'frintp',
        'i2f' => 'i2f', 'f2i' => 'f2i', 'bitsf' => 'bitsf', 'fbits' => 'fbits', 'ld' => 'ld', 'st' => 'st',
        'ldb' => 'ldb', 'stb' => 'stb', 'ldf' => 'ldf', 'stf' => 'stf', 'ldh' => 'ldh', 'adr' => 'adr',
        'fslot' => 'fslot', 'fp' => 'fp', 'call' => 'call', 'calli' => 'calli', 'br' => 'br', 'cbr' => 'cbr',
        'ret' => 'ret', 'trap' => 'trap', 'ovf' => 'ovf', 'chkexc' => 'chkexc', 'setexc' => 'setexc',
        'takeexc' => 'takeexc', 'nop' => 'nop', 'eq' => 'eq', 'ne' => 'ne', 'hs' => 'hs', 'lo' => 'lo', 'mi' => 'mi',
        'pl' => 'pl', 'vs' => 'vs', 'vc' => 'vc', 'hi' => 'hi', 'ls' => 'ls', 'ge' => 'ge', 'lt' => 'lt',
        'gt' => 'gt', 'le' => 'le'];

    /** {@see encodeLir}'s op flags: the source count (3: a count follows), then which fields follow */
    private const F_NSRC = 3;
    private const F_DST = 4;
    private const F_HASIMM = 8;
    private const F_IMM = 16;
    private const F_SYM = 32;
    private const F_LINE = 64;
    private const F_EXT = 128;
    /** the second flag byte (present with F_EXT) */
    private const X_COND = 1;
    private const X_T1 = 2;
    private const X_T2 = 4;
    private const X_SCOPE = 8;

    /**
     * The function's LIR: a text header (name, symbol, counters, file, float / cell vregs, inline notes, scopes, the
     * symbol table, the name table of op names and conditions), `\x1e`, then the blocks in binary — per block its id
     * and op count, per op its name's index, a flag byte (source count, which fields follow; a second one for the rare
     * fields) and those fields, every number a LEB128 varint (an immediate zigzagged). An op's line and scope are
     * written only when they differ from the op before it. ~9 bytes an op: what parks every lowered body
     * ({@see Program::park}) and crosses a `-j` pipe, with no deflate and no number parsing.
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
        /** @var array<string, int> $st symbol → index */
        $st = [];
        /** @var array<string, int> $nt op name / condition → index */
        $nt = [];
        $line = 0;
        $scope = 0;
        // one string per block, joined once at the end (no body-sized string grown and moved append by append)
        /** @var list<string> $parts */
        $parts = [];
        foreach ($f->blocks as $b) {
            $body = '';
            $v = $b->id;
            $body .= $v >= 0 && $v < 0x80 ? \chr($v) : self::uv($v);
            $v = \count($b->ops);
            $body .= $v < 0x80 ? \chr($v) : self::uv($v);
            foreach ($b->ops as $o) {
                $name = $o->op;
                $v = $nt[$name] ?? -1;
                if ($v < 0) {
                    $v = \count($nt);
                    $nt[$name] = $v;
                }
                $body .= $v < 0x80 ? \chr($v) : self::uv($v);
                $srcs = $o->srcs;
                $ns = \count($srcs);
                $fl = $ns < 3 ? $ns : 3;
                $x = 0;
                if ($o->dst !== -1) {
                    $fl |= self::F_DST;
                }
                if ($o->hasImm) {
                    $fl |= self::F_HASIMM;
                }
                if ($o->imm !== 0) {
                    $fl |= self::F_IMM;
                }
                if ($o->sym !== '') {
                    $fl |= self::F_SYM;
                }
                if ($o->line !== $line) {
                    $fl |= self::F_LINE;
                }
                if ($o->cond !== '') {
                    $x |= self::X_COND;
                }
                if ($o->t1 !== -1) {
                    $x |= self::X_T1;
                }
                if ($o->t2 !== -1) {
                    $x |= self::X_T2;
                }
                if ($o->scope !== $scope) {
                    $x |= self::X_SCOPE;
                }
                if ($x !== 0) {
                    $body .= \chr($fl | self::F_EXT) . \chr($x);
                } else {
                    $body .= \chr($fl);
                }
                if ($ns >= 3) {
                    $body .= $ns < 0x80 ? \chr($ns) : self::uv($ns);
                }
                // (vregs: one or two bytes inline, with no temporary string)
                if ($o->dst !== -1) {
                    $v = $o->dst;
                    if ($v >= 0 && $v < 0x80) {
                        $body .= \chr($v);
                    } elseif ($v >= 0 && $v < 0x4000) {
                        $body .= \chr(($v & 0x7F) | 0x80);
                        $body .= \chr($v >> 7);
                    } else {
                        $body .= self::uv($v);
                    }
                }
                for ($i = 0; $i < $ns; $i++) {
                    $v = $srcs[$i];
                    if ($v >= 0 && $v < 0x80) {
                        $body .= \chr($v);
                    } elseif ($v >= 0 && $v < 0x4000) {
                        $body .= \chr(($v & 0x7F) | 0x80);
                        $body .= \chr($v >> 7);
                    } else {
                        $body .= self::uv($v);
                    }
                }
                if ($o->imm !== 0) {
                    $body .= self::uv(($o->imm << 1) ^ ($o->imm >> 63));
                }
                if ($o->sym !== '') {
                    $v = $st[$o->sym] ?? -1;
                    if ($v < 0) {
                        $v = \count($st);
                        $st[$o->sym] = $v;
                    }
                    $body .= $v < 0x80 ? \chr($v) : self::uv($v);
                }
                if ($o->line !== $line) {
                    $line = $o->line;
                    $body .= self::uv($line);
                }
                if ($x !== 0) {
                    if ($o->cond !== '') {
                        $v = $nt[$o->cond] ?? -1;
                        if ($v < 0) {
                            $v = \count($nt);
                            $nt[$o->cond] = $v;
                        }
                        $body .= $v < 0x80 ? \chr($v) : self::uv($v);
                    }
                    if ($o->t1 !== -1) {
                        $body .= self::uv($o->t1);
                    }
                    if ($o->t2 !== -1) {
                        $body .= self::uv($o->t2);
                    }
                    if ($o->scope !== $scope) {
                        $scope = $o->scope;
                        $body .= self::uv($scope);
                    }
                }
            }
            $parts[] = $body;
        }
        /** @var string[] $syms */
        $syms = [];
        foreach ($st as $sym => $_) {
            $syms[] = (string)$sym;
        }
        /** @var string[] $names */
        $names = [];
        foreach ($nt as $nm => $_) {
            $names[] = (string)$nm;
        }
        return $f->name . "\x1f" . $f->symbol . "\x1f" . (string)$f->nextVreg . "\x1f" . (string)$f->nextBlock . "\x1f"
            . (string)$f->frameSlots . "\x1f" . $f->file . "\x1f" . \implode(',', \array_keys($f->fpr)) . "\x1f"
            . \implode(',', \array_keys($f->cellVregs)) . "\x1f" . \implode("\x1b", $inl) . "\x1f" . \implode("\x1b", $sc)
            . "\x1f" . \implode("\x1b", $syms) . "\x1f" . \implode("\x1b", $names) . "\x1e" . \implode('', $parts);
    }

    /** `$v` as an unsigned LEB128 varint: a negative int (a zigzagged immediate's top bit) takes ten bytes, its bits exact */
    public static function uv(int $v): string
    {
        if ($v >= 0) {
            if ($v < 0x80) {
                return \chr($v);
            }
            if ($v < 0x4000) {
                return \chr(($v & 0x7F) | 0x80) . \chr($v >> 7);
            }
            if ($v < 0x200000) {
                return \chr(($v & 0x7F) | 0x80) . \chr((($v >> 7) & 0x7F) | 0x80) . \chr($v >> 14);
            }
        }
        $s = '';
        while ($v < 0 || $v >= 0x80) {
            $s .= \chr(($v & 0x7F) | 0x80);
            $v = ($v >> 7) & 0x01FFFFFFFFFFFFFF;
        }
        return $s . \chr($v);
    }

    /** The varint at {@see $at} of `$s` (its first byte, `$c`, already read and ≥ 0x80); {@see $at} moves past it */
    private static function uvRest(string $s, int $c): int
    {
        $v = $c & 0x7F;
        $sh = 7;
        $p = self::$at;
        do {
            $c = \ord($s[$p++]);
            $v |= ($c & 0x7F) << $sh;
            $sh += 7;
        } while ($c >= 0x80);
        self::$at = $p;
        return $v;
    }

    /** {@see decodeLir}'s read position, past the last varint {@see uvRest} read */
    private static int $at = 0;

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

    /**
     * The header fields of {@see encodeLir}'s form into `$f` (counters, file, float / cell vregs, inline notes, scopes),
     * the body left parked: what a body lowered in a `-j` worker carries before its turn ({@see Program::build}).
     * `$lean`: only the counters and the file; the float / cell vregs, inline notes and scopes are decoded from the
     * body when it is unparked, and nothing reads them before (3.3 M cell vregs of the symfony-demo build otherwise
     * sit in per-function hash tables until then).
     */
    public static function parkedHead(string $s, LirFunc $f, bool $lean = false): void
    {
        $cut = \strpos($s, "\x1e");
        if ($cut === false) {
            throw new \LogicException('native: LIR of `' . $f->symbol . '` has no body');
        }
        self::head(\explode("\x1f", \substr($s, 0, $cut)), $f, $lean);
    }

    /** @param list<string> $h */
    private static function head(array $h, LirFunc $f, bool $lean = false): void
    {
        $f->nextVreg = (int)$h[2];
        $f->nextBlock = (int)$h[3];
        $f->frameSlots = (int)$h[4];
        $f->file = $h[5];
        if ($lean) {
            return;
        }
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
    }

    /** Refill `$f` (same name and symbol) from {@see encodeLir}'s form. */
    public static function decodeLir(string $s, LirFunc $f): void
    {
        $len = \strlen($s);
        $cut = \strpos($s, "\x1e");
        if ($cut === false) {
            throw new \LogicException('native: LIR of `' . $f->symbol . '` has no body');
        }
        $h = \explode("\x1f", \substr($s, 0, $cut));
        self::head($h, $f);
        /** @var string[] $syms */
        $syms = $h[10] !== '' ? \explode("\x1b", $h[10]) : [];
        /** @var string[] $names */
        $names = [];
        if ($h[11] !== '') {
            foreach (\explode("\x1b", $h[11]) as $nm) {
                // the literal itself, so `$op->op === 'add'` downstream is a pointer compare
                $names[] = self::NAMES[$nm] ?? $nm;
            }
        }
        /** @var LirBlock[] $blocks */
        $blocks = [];
        $line = 0;
        $scope = 0;
        $p = $cut + 1;
        while ($p < $len) {
            // (each varint inline when it is one byte, the common case; uvRest otherwise)
            $c = \ord($s[$p++]);
            if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
            $b = new LirBlock($c);
            $c = \ord($s[$p++]);
            if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
            $m = $c;
            for ($j = 0; $j < $m; $j++) {
                $c = \ord($s[$p++]);
                if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
                $name = $names[$c];
                $fl = \ord($s[$p++]);
                $x = ($fl & self::F_EXT) !== 0 ? \ord($s[$p++]) : 0;
                $ns = $fl & self::F_NSRC;
                if ($ns === 3) {
                    $ns = \ord($s[$p++]);
                    if ($ns >= 0x80) { self::$at = $p; $ns = self::uvRest($s, $ns); $p = self::$at; }
                }
                $dst = -1;
                if (($fl & self::F_DST) !== 0) {
                    $dst = \ord($s[$p++]);
                    if ($dst >= 0x80) { self::$at = $p; $dst = self::uvRest($s, $dst); $p = self::$at; }
                }
                /** @var int[] $srcs */
                $srcs = [];
                for ($i = 0; $i < $ns; $i++) {
                    $c = \ord($s[$p++]);
                    if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
                    $srcs[] = $c;
                }
                $imm = 0;
                if (($fl & self::F_IMM) !== 0) {
                    $c = \ord($s[$p++]);
                    if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
                    $imm = (($c >> 1) & \PHP_INT_MAX) ^ -($c & 1);
                }
                $sym = '';
                if (($fl & self::F_SYM) !== 0) {
                    $c = \ord($s[$p++]);
                    if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
                    $sym = $syms[$c];
                }
                if (($fl & self::F_LINE) !== 0) {
                    $line = \ord($s[$p++]);
                    if ($line >= 0x80) { self::$at = $p; $line = self::uvRest($s, $line); $p = self::$at; }
                }
                $cond = '';
                $t1 = -1;
                $t2 = -1;
                if ($x !== 0) {
                    if (($x & self::X_COND) !== 0) {
                        $c = \ord($s[$p++]);
                        if ($c >= 0x80) { self::$at = $p; $c = self::uvRest($s, $c); $p = self::$at; }
                        $cond = $names[$c];
                    }
                    if (($x & self::X_T1) !== 0) {
                        $t1 = \ord($s[$p++]);
                        if ($t1 >= 0x80) { self::$at = $p; $t1 = self::uvRest($s, $t1); $p = self::$at; }
                    }
                    if (($x & self::X_T2) !== 0) {
                        $t2 = \ord($s[$p++]);
                        if ($t2 >= 0x80) { self::$at = $p; $t2 = self::uvRest($s, $t2); $p = self::$at; }
                    }
                    if (($x & self::X_SCOPE) !== 0) {
                        $scope = \ord($s[$p++]);
                        if ($scope >= 0x80) { self::$at = $p; $scope = self::uvRest($s, $scope); $p = self::$at; }
                    }
                }
                $op = new LirOp($name, $dst, $srcs, $imm, ($fl & self::F_HASIMM) !== 0, $sym, $cond, $t1, $t2);
                $op->line = $line;
                $op->scope = $scope;
                $b->ops[] = $op;
            }
            $blocks[] = $b;
        }
        $f->blocks = $blocks;
    }
}
