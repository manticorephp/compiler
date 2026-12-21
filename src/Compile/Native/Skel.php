<?php

namespace Compile\Native;

/**
 * The skeleton of a parked body ({@see Program::park}) as one int list per function (docs/design/native/compact-ir.md):
 * what the whole-program passes at the start of {@see Program::link} read — every call, `adr`, `setexc` / `takeexc` and
 * terminator, the op after each call and before each `chkexc`, each block's full size. Per block
 * `[id | w << 32, n, op × n]`; an op is a terminator packed whole (`>= 0`: op, cond, both targets) or `-1 - k`, the k-th
 * shared op of {@see $ops} (one object per call shape program-wide: a call's symbol, argument count, variadic start,
 * an `adr`'s symbol — nothing per site). Readers get transient {@see LirBlock}s from {@see view}, one function at a
 * time: 8 M skeleton blocks as objects were 1.4 GB of the self-compile.
 */
final class Skel
{
    /** @var list<LirOp> the shared skeleton ops but terminators, for one link */
    private static array $ops = [];
    /** @var array<string, int> sharing key → index in {@see $ops} */
    private static array $index = [];
    private const TERMS = ['br' => 1, 'cbr' => 2, 'ret' => 3, 'trap' => 4, 'chkexc' => 5, 'ovf' => 6];
    private const TERM_OPS = [1 => 'br', 2 => 'cbr', 3 => 'ret', 4 => 'trap', 5 => 'chkexc', 6 => 'ovf'];
    private const CONDS = ['' => 0, 'eq' => 1, 'ne' => 2, 'hs' => 3, 'lo' => 4, 'mi' => 5, 'pl' => 6, 'vs' => 7, 'vc' => 8,
        'hi' => 9, 'ls' => 10, 'ge' => 11, 'lt' => 12, 'gt' => 13, 'le' => 14];
    private const COND_NAMES = ['', 'eq', 'ne', 'hs', 'lo', 'mi', 'pl', 'vs', 'vc', 'hi', 'ls', 'ge', 'lt', 'gt', 'le'];

    /**
     * Keep the skeleton of `$f`'s blocks and drop the blocks. `$full`: the blocks are the full body (each op is kept or
     * not, each block's size counted); otherwise they are a skeleton already ({@see view}, changed by EhVerify).
     */
    public static function park(LirFunc $f, bool $full): void
    {
        /** @var list<int> $s */
        $s = [];
        foreach ($f->blocks as $b) {
            $ops = $b->ops;
            $n = \count($ops);
            $s[] = $b->id | ($full ? 0 : $b->w << 32);
            $at = \count($s);
            $s[] = 0;
            $w = 0;
            $k = 0;
            for ($i = 0; $i < $n; $i++) {
                $o = $ops[$i];
                $term = $o->isTerminator();
                if ($full && $o->op !== 'param' && !$term && !$o->isTraceBook()) {
                    $w++;
                }
                if (!$full || $term || $o->isCall() || $o->op === 'adr' || $o->op === 'setexc' || $o->op === 'takeexc'
                    || ($i + 1 < $n && $ops[$i + 1]->op === 'chkexc') || ($i > 0 && $ops[$i - 1]->isCall())) {
                    $s[] = self::code($o);
                    $k++;
                }
            }
            $s[$at] = $k;
            if ($full) {
                $s[$at - 1] |= $w << 32;
            }
        }
        $f->skel = self::pack($s);
        $f->blocks = [];
    }

    /**
     * A skeleton list as varints (zigzagged: a shared op `-1 - k` is odd, a packed word even), one string per function instead of an int per word
     * @param int[] $s
     */
    public static function pack(array $s): string
    {
        $out = '';
        foreach ($s as $v) {
            $out .= PartCache::uv($v >= 0 ? $v << 1 : ((-1 - $v) << 1) | 1);
        }
        return $out;
    }

    /**
     * {@see pack}'s list; `$remap` (when given) maps a worker's shared-op index onto this process's
     * @param ?list<int> $remap
     * @return list<int>
     */
    public static function unpack(string $s, ?array $remap = null): array
    {
        $len = \strlen($s);
        /** @var list<int> $sk */
        $sk = [];
        $p = 0;
        while ($p < $len) {
            $v = 0;
            $sh = 0;
            do {
                $c = \ord($s[$p++]);
                $v |= ($c & 0x7F) << $sh;
                $sh += 7;
            } while ($c >= 0x80);
            $k = ($v >> 1) & 0x7FFFFFFFFFFFFFFF;
            $sk[] = ($v & 1) === 0 ? $k : -1 - ($remap === null ? $k : $remap[$k]);
        }
        return $sk;
    }

    /** `$o` as the skeleton keeps it, packed ({@see park}) */
    private static function code(LirOp $o): int
    {
        if ($o->isTerminator()) {
            $c = self::CONDS[$o->cond] ?? -1;
            if ($c < 0 || $o->t1 + 1 >= (1 << 26) || $o->t2 + 1 >= (1 << 26)) {
                throw new \LogicException('native: skeleton: unpackable terminator ' . $o->op . ' ' . $o->cond);
            }
            return self::TERMS[$o->op] | ($c << 3) | (($o->t1 + 1) << 8) | (($o->t2 + 1) << 34);
        }
        $k = $o->op . "\x1f" . $o->sym . "\x1f" . $o->cond . "\x1f" . (string)($o->isCall() ? \count($o->srcs) : 0)
            . "\x1f" . ($o->hasImm ? (string)$o->imm : '');
        return -1 - (self::$index[$k] ?? self::intern($k));
    }

    /** The shared op of sharing key `$k` ({@see code}) added to {@see $ops}: its index */
    private static function intern(string $k): int
    {
        $p = \explode("\x1f", $k);
        $n = (int)$p[3];
        /** @var list<int> $srcs */
        $srcs = [];
        for ($i = 0; $i < $n; $i++) {
            $srcs[] = 0;
        }
        $at = \count(self::$ops);
        self::$index[$k] = $at;
        self::$keys[] = $k;
        self::$ops[] = new LirOp($p[0], -1, $srcs, $p[4] !== '' ? (int)$p[4] : 0, $p[4] !== '', $p[1], $p[2]);
        return $at;
    }

    /** @var list<string> sharing key of each op of {@see $ops}, in index order (what a `-j` lowering worker sends) */
    private static array $keys = [];
    /** How many of {@see $keys} this worker has sent ({@see wire}) */
    private static int $sent = 0;

    /**
     * A `-j` lowering worker's parked skeletons for its parent (parallel.md §8): the sharing keys of the shared ops
     * created since the last message, then per function its list as varints (zigzagged). The parent maps the worker's
     * op indices onto its own ({@see unwire}), so the shared table stays one per process.
     * @param list<LirFunc> $fns
     */
    public static function wire(array $fns): string
    {
        $n = \count(self::$keys);
        /** @var list<string> $fields */
        $fields = [\implode("\x1e", \array_slice(self::$keys, self::$sent))];
        self::$sent = $n;
        foreach ($fns as $f) {
            $fields[] = $f->skel ?? '';
        }
        return Wire::pack($fields);
    }

    /**
     * {@see wire}'s message back: each function's skeleton with the worker's shared-op indices mapped onto this
     * process's (worker `$w`'s index → index here, extended by the message's new keys).
     * @return list<string>
     */
    public static function unwire(string $msg, int $w): array
    {
        $remap = self::$remaps[$w] ?? [];
        $fields = Wire::unpack($msg);
        if ($fields[0] !== '') {
            foreach (\explode("\x1e", $fields[0]) as $k) {
                $remap[] = self::$index[$k] ?? self::intern($k);
            }
        }
        /** @var list<string> $out */
        $out = [];
        $nf = \count($fields);
        for ($i = 1; $i < $nf; $i++) {
            $out[] = self::pack(self::unpack($fields[$i], $remap));
        }
        self::$remaps[$w] = $remap;
        return $out;
    }

    /** @var array<int, list<int>> {@see unwire}: worker → its shared-op index → this process's */
    private static array $remaps = [];

    /**
     * `$f`'s blocks: the live ones, or a parked body's skeleton as transient blocks (a store into one changes nothing
     * kept: {@see park} it back).
     * @return list<LirBlock>
     */
    public static function view(LirFunc $f): array
    {
        if ($f->skel === null) {
            if ($f->parked !== null) {
                throw new \LogicException('native: skeleton of `' . $f->symbol . '` read after its release');
            }
            return $f->blocks;
        }
        $s = self::unpack($f->skel);
        $len = \count($s);
        /** @var list<LirBlock> $out */
        $out = [];
        $p = 0;
        while ($p < $len) {
            $b = new LirBlock($s[$p] & 0xFFFFFFFF);
            $b->w = $s[$p] >> 32;
            $n = $s[$p + 1];
            $p += 2;
            for ($i = 0; $i < $n; $i++) {
                $c = $s[$p++];
                if ($c < 0) {
                    $b->ops[] = self::$ops[-1 - $c];
                } else {
                    $b->ops[] = new LirOp(self::TERM_OPS[$c & 7], -1, [], 0, false, '', self::COND_NAMES[($c >> 3) & 31],
                        (($c >> 8) & 0x3FFFFFF) - 1, (($c >> 34) & 0x3FFFFFF) - 1);
                }
            }
            $out[] = $b;
        }
        return $out;
    }

    /** {@see Inline::size} of a parked body: its blocks' full sizes */
    public static function size(LirFunc $f): int
    {
        if ($f->skel === null) {
            throw new \LogicException('native: skeleton of `' . $f->symbol . '` read after its release');
        }
        $s = self::unpack($f->skel);
        $len = \count($s);
        $w = 0;
        for ($p = 0; $p < $len; $p += 2 + $s[$p + 1]) {
            $w += $s[$p] >> 32;
        }
        return $w;
    }

    /** Is `$f` parked, its skeleton not yet released? (a read through the typed parameter: see {@see Program::link}'s strip loop) */
    public static function has(LirFunc $f): bool
    {
        return $f->skel !== null;
    }

    /** Blocks of a parked body (statistics) */
    public static function blockCount(LirFunc $f): int
    {
        $s = self::unpack($f->skel ?? '');
        $len = \count($s);
        $n = 0;
        for ($p = 0; $p < $len; $p += 2 + $s[$p + 1]) {
            $n++;
        }
        return $n;
    }

    /**
     * `$f`'s ops but its terminators, in order: the shared skeleton ops of a parked body (no transient blocks), or the
     * live body's. What the inliner's call graph reads.
     * @return list<LirOp>
     */
    public static function ops(LirFunc $f): array
    {
        /** @var list<LirOp> $out */
        $out = [];
        if ($f->skel === null) {
            foreach (self::view($f) as $b) {
                foreach ($b->ops as $op) {
                    $out[] = $op;
                }
            }
            return $out;
        }
        $s = self::unpack($f->skel);
        $len = \count($s);
        $p = 0;
        while ($p < $len) {
            $n = $s[$p + 1];
            for ($i = $p + 2; $i < $p + 2 + $n; $i++) {
                if ($s[$i] < 0) {
                    $out[] = self::$ops[-1 - $s[$i]];
                }
            }
            $p += 2 + $n;
        }
        return $out;
    }

    /**
     * {@see EhVerify::strip} of a parked body, on its skeleton in place: a `chkexc` after a call that cannot leave an
     * exception pending becomes `br` to the continuation, and the blocks that are no longer reached go. The same list
     * as a {@see view}, the strip and a {@see park} back produce, without a transient block or op.
     * @param array<string, bool> $leaves
     */
    public static function strip(LirFunc $f, array $leaves): void
    {
        if ($f->skel === null) {
            throw new \LogicException('native: skeleton of `' . $f->symbol . '` read after its release');
        }
        $s = self::unpack($f->skel);
        $len = \count($s);
        $nb = $f->nextBlock;
        /** @var list<int> $at block id → its header's index in the list, -1 none */
        $at = [];
        for ($i = 0; $i < $nb; $i++) {
            $at[] = -1;
        }
        $first = -1;
        $blocks = 0;
        $p = 0;
        while ($p < $len) {
            $id = $s[$p] & 0xFFFFFFFF;
            $at[$id] = $p;
            $first = $first < 0 ? $id : $first;
            $blocks++;
            $n = $s[$p + 1];
            if ($n >= 2) {
                $t = $s[$p + 1 + $n];
                $c = $s[$p + $n];
                if ($t >= 0 && ($t & 7) === self::TERMS['chkexc'] && $c < 0 && self::$ops[-1 - $c]->isCall()
                    && EhVerify::callLeaves(self::$ops[-1 - $c], $leaves) === false) {
                    // br to the old second target: its `t2 + 1` field becomes the `t1 + 1` field
                    $s[$p + 1 + $n] = self::TERMS['br'] | ((($t >> 34) & 0x3FFFFFF) << 8);
                }
            }
            $p += 2 + $n;
        }
        if ($first < 0) {
            $f->skel = self::pack($s);
            return;
        }
        /** @var list<int> $live (ints, not bools: see {@see exits}) */
        $live = [];
        for ($i = 0; $i < $nb; $i++) {
            $live[] = 0;
        }
        $reached = 0;
        // (a queue read front to back: the set reached is what counts, not the order. Not `[$first]` and array_pop:
        // that pair read the first element back as a null word in this program, which appended to `$live`)
        /** @var list<int> $work */
        $work = [];
        $work[] = $first;
        for ($h = 0; $h < \count($work); $h++) {
            $id = $work[$h];
            if ($live[$id] === 1) {
                continue;
            }
            $live[$id] = 1;
            $reached++;
            $q = $at[$id];
            $n = $s[$q + 1];
            $t = $n > 0 ? $s[$q + 1 + $n] : -1;
            if ($t < 0) {
                continue;
            }
            $k = $t & 7;
            if ($k === self::TERMS['br'] || $k === self::TERMS['cbr'] || $k === self::TERMS['chkexc'] || $k === self::TERMS['ovf']) {
                $work[] = (($t >> 8) & 0x3FFFFFF) - 1;
                if ($k !== self::TERMS['br']) {
                    $work[] = (($t >> 34) & 0x3FFFFFF) - 1;
                }
            }
        }
        if ($reached === $blocks) {
            $f->skel = self::pack($s);
            return;
        }
        /** @var list<int> $kept */
        $kept = [];
        $p = 0;
        while ($p < $len) {
            $n = $s[$p + 1];
            if ($live[$s[$p] & 0xFFFFFFFF] === 1) {
                for ($i = $p; $i < $p + 2 + $n; $i++) {
                    $kept[] = $s[$i];
                }
            }
            $p += 2 + $n;
        }
        $f->skel = self::pack($kept);
    }

    /** Every skeleton is read: release them and the shared ops (a parked body is next read whole, from its text). @param LirFunc[] $fns */
    public static function release(array $fns): void
    {
        foreach ($fns as $f) {
            $f->skel = null;
        }
        self::$ops = [];
        self::$index = [];
        self::$keys = [];
        self::$sent = 0;
        self::$remaps = [];
    }
}
