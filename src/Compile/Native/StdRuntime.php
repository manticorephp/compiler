<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Helpers behind the native lowering of stdlib primitives ({@see LowerBuiltins}), generated as LIR on
 * demand next to {@see Runtime}: byte-string primitives that php implements in C and the stdlib leaves
 * to codegen builtins (no PHP body to compile), and the bridge from a typed array element to a cell.
 */
final class StdRuntime
{
    /** `substr(s, start, len, hasLen)` → a fresh string (php 8 clamping; `hasLen` 0 = `null` length). */
    public const SUBSTR = '__nrt_x_substr';
    /** `pop(a)`: remove the last element of a non-empty unshared buffer and hand back its word (its +1 moves); php's next-index rule. */
    public const POP = '__nrt_x_pop';
    /** `key_end(a, last)`: the first / last key as a +1 cell, CELL_NULL for an empty array. */
    public const KEY_END = '__nrt_x_key_end';
    /** `word_at(a, i)`: the value word at live position `i` (compacted). */
    public const WORD_AT = '__nrt_x_word_at';
    /** `cursor(a, mode)`: php's internal-pointer family on array `a` (separated by the caller when the mode moves), an owned cell; mode {@see CURSOR_MODES} */
    public const CURSOR = '__nrt_x_cursor';
    /** @var array<string, int> */
    public const CURSOR_MODES = ['current' => 0, 'pos' => 0, 'key' => 1, 'next' => 2, 'prev' => 3, 'reset' => 4, 'end' => 5];
    /** `reindex(old, new, from)`: append old's elements from live position `from` to `new` (int keys renumbered, string keys kept, each retained); → new. */
    public const REINDEX = '__nrt_x_reindex';
    /** `shift_packed(a)`: drop slot 0 of an unshared packed array without tombstones in place (the word moves to the caller, keys renumber, the pointer resets) → 1; 0 for any other array (the caller rebuilds it). */
    public const SHIFT_PACKED = '__nrt_x_shift_packed';
    /** `str_from(p, n)`: a fresh string of the `n` bytes at C pointer `p` (`n` < 0: up to the NUL; p 0: ""). */
    public const STR_FROM = '__nrt_x_str_from';
    /** `fmt_*(cfmt, v)`: one C printf conversion of an int / double / string into a fresh string (`__mc_fmt_*`). */
    public const FMT_I = '__nrt_x_fmt_i';
    public const FMT_F = '__nrt_x_fmt_f';
    public const FMT_S = '__nrt_x_fmt_s';
    /** `str_at(s, i)` → the immortal one-byte string at offset `i` (negative from the end); 0 when out of range. */
    public const STR_AT = '__nrt_x_str_at';
    /** `str_set(s, i, c)` → `s` with byte `c` at offset `i` (php: past the end pads with spaces), in place when `s` is unshared, else a copy (`s` released); -1 offset out of range on the left. */
    public const STR_SET = '__nrt_x_str_set';
    /** `elem_cell(w, flags)`: element word `w` of an array whose flags are `flags`, as a cell (a borrow). */
    public const ELEM_CELL = '__nrt_x_elem_cell';
    /** `elem_at(a, i)`: element `i` of array `a` (NULL allowed) as a cell, a borrow ({@see ELEM_CELL}); {@see ELEM_MISS} when absent. */
    public const ELEM_AT = '__nrt_x_elem_at';
    /** {@see ELEM_AT}'s answer for a missing key: a REF word with no box, which no slot holds and no element read answers. */
    public const ELEM_MISS = MemoryAbi::CELL_REF_TAG_BITS;
    /** `cellify(a)`: a buffer (unshared, or NULL) whose hint is not CELL gets every element boxed by its hint and the CELL hint. */
    public const CELLIFY = '__nrt_x_cellify';
    /** 256 immortal one-byte strings, {@see CHR_STRIDE} apart: `chr($n)` is an address, never an allocation. */
    public const CHR_TABLE = 'nrt_chr';
    public const CHR_STRIDE = 40;

    /** `ryu_msp(m, idx, j, inv)`: Ryu's mulShift64 of `m` by the (inverse) pow5 entry `idx`, shifted by `j` ({@see \Compile\Mir\RuntimeLibrary::ryuMsp}). */
    public const RYU_MSP = '__nrt_x_ryu_msp';

    /**
     * `stdio(which)` → libc's own `FILE *` stdin / stdout / stderr (0 / 1 / 2: `STDIN` …), read through the pointer words of
     * {@see STDIO_PTRS} (the lowering defines them, relocated to the libc globals). For stdout / stderr the echo buffer is
     * flushed first and the stream made unbuffered once, so `fwrite(STDOUT, …)` lands in program order with `echo`
     * (php writes both straight to fd 1); every libc stdio write flushes the echo buffer too ({@see LowerBuiltins::ffiCall}),
     * so a handle kept in a variable keeps the order as well.
     */
    public const STDIO = '__nrt_x_stdio';
    public const STDIO_PTRS = 'nrt_stdio_p';

    /**
     * `start(argc, argv)`: what `main` runs before the script: the arguments saved, — php's CLI ignores SIGPIPE (sapi/cli `signal(SIGPIPE, SIG_IGN)`: a
     * write to a closed peer is an error return, not a kill; 13 and SIG_IGN 1 on Darwin and Linux), then the crash
     * handler ({@see CrashTrace::INIT}) when it is on.
     */
    public const START = '__nrt_x_start';
    /** `environ()` → libc's `char **environ` (Darwin `*_NSGetEnviron()`, Linux through the relocated word {@see ENVIRON_PTR}) */
    public const ENVIRON = '__nrt_x_environ';
    public const ENVIRON_PTR = 'nrt_environ_p';
    /** the process argc / argv words {@see START} saves */
    public const ARGC = 'nrt_argc';
    public const ARGV = 'nrt_argv';
    /** `clock_ns(logical)` → nanoseconds of the wall clock (0) or the monotonic one (else: {@see Target::clockMonotonic}). */
    public const CLOCK_NS = '__nrt_x_clock_ns';
    /** `find_byte(p, n, c)` → offset of the first byte c in [p, p + n), -1 when none (Runtime\Unsafe\find_byte: 16 bytes per vector test, libc memchr past 64) */
    public const FIND_BYTE = '__nrt_x_find_byte';
    /** `count_byte(p, n, c)` → how many bytes of [p, p + n) are c (Runtime\Unsafe\count_byte) */
    public const COUNT_BYTE = '__nrt_x_count_byte';
    /** `replace_byte(d, s, n, c, r)`: [d, d + n) := [s, s + n) with every byte c as r; the ranges do not overlap (Runtime\Unsafe\replace_byte) */
    public const REPLACE_BYTE = '__nrt_x_replace_byte';
    /** `crc32(p, n)` → php's crc32() of [p, p + n) (zlib's reflected CRC-32): arm64 `crc32x` / `crc32b`, x86_64 zlib's crc32() */
    public const CRC32 = '__nrt_x_crc32';
    /** `str_cmp(a, b, limit, fold)` → strcmp & co. in php's terms (`__mir_str_cmp_bytes`): the byte difference at the first mismatch, -1 / 1 for a prefix; `limit` < 0 = whole strings, `fold` != 0 folds ASCII case */
    public const STR_CMP = '__nrt_x_str_cmp';

    private const PM = MemoryAbi::CELL_PAYLOAD_MASK;

    // Ryu's small tables (RuntimeLibrary::ryuMsp), as signed 64-bit words.
    private const P5TAB = [1, 5, 25, 125, 625, 3125, 15625, 78125, 390625, 1953125, 9765625, 48828125, 244140625, 1220703125, 6103515625, 30517578125, 152587890625, 762939453125, 3814697265625, 19073486328125, 95367431640625, 476837158203125, 2384185791015625, 11920928955078125, 59604644775390625, 298023223876953125];
    private const S2 = [0, 1152921504606846976, 0, 1490116119384765625, 1032610780636961552, 1925929944387235853, 7910200175544436838, 1244603055572228341, -1504838264676837686, 1608611746708759036, -5421850118411349444, 2079081953128979843, 6607496772837067824, 1343575221513417750, -1113817083813899013, 1736530273035216783, -5409364890226003632, 2244412773384604712, 1605989338741628675, 1450417759929778918, -8816519005292960336, 1874621017369538693, 665883850346957067, 1211445438634777304, -3514853404985837908, 1565756531257009982];
    private const IS2 = [1, 2305843009213693952, 5955668970331000884, 1784059615882449851, 8982663654677661702, 1380349269358112757, 7286864317269821294, 2135987035920910082, 7005857020398200553, 1652639921975621497, -481418970354774919, 1278668206209430417, 8928596168509315048, 1978643211784836272, -8371072500651252758, 1530901034580419511, 597001226353042382, 1184477304306571148, 1527430471115325346, 1832889850782397517, -5913534206540532074, 1418129833677084982, 5577825024675947042, 2194449627517475473, -7439769533505684065, 1697873161311732311, -8133250842069730034, 1313665730009899186, -5745727253942878843, 2032799256770390445];
    private const OFF = [0, 0, 0, 0, 1073741824, 1500076437, 1431590229, 1448432917, 1091896580, 1079333904, 1146442053, 1146111296, 1163220304, 1073758208, 2521039936, 1431721317, 1413824581, 1075134801, 1431671125, 1363170645, 261];
    private const IOFF = [1414808916, 67458373, 268701696, 4195348, 1073807360, 1091917141, 1108, 65604, 1073741824, 1140850753, 1346716752, 1431634004, 1365595476, 1073758208, 16777217, 66816, 1364284433, 89478484, 1346442496, 1074003968, 84148496, 0];

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_x_');
    }

    /** The data blob of {@see CHR_TABLE}. */
    public static function chrTable(): string
    {
        $out = '';
        for ($i = 0; $i < 256; $i++) {
            $out .= \str_pad(Runtime::literal(\chr($i)), self::CHR_STRIDE, "\0");
        }
        return $out;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if (OffloadRuntime::owns($name)) {
            (new OffloadRuntime())->gen($b, $name);
            return;
        }
        if ($name === self::SUBSTR) {
            $this->substr($b);
        } elseif ($name === self::POP) {
            $this->pop($b);
        } elseif ($name === self::KEY_END) {
            $a = $b->param();
            $last = $b->param();
            $n = $b->call(ArrayRuntime::LIVE_LEN, [$a]);
            $none = $b->block();
            $some = $b->block();
            $b->cbr('eq', $n, 0, true, $none, $some);
            $b->at($none);
            $b->ret($b->k(MemoryAbi::CELL_NULL));
            $b->at($some);
            $i = $b->op('and', $b->addi($n, -1), $b->op('sub', $b->k(0), $last));
            $k = $b->call(ArrayRuntime::KEY_CELL_AT, [$a, $i]);
            // a string key is borrowed from the array (retained here); a big int key is already a fresh box
            $tg = $b->f->newVreg();
            $b->emit(new LirOp('asri', $tg, [$k], MemoryAbi::CELL_TAG_SHIFT));
            $own = $b->block();
            $done = $b->block();
            $b->cbr('eq', $tg, MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BIGINT) >> MemoryAbi::CELL_TAG_SHIFT, true, $done, $own);
            $b->at($own);
            $b->call(CellRuntime::RETAIN, [$k], false);
            $b->at($done);
            $b->ret($k);
        } elseif ($name === self::CURSOR) {
            $this->cursor($b);
        } elseif ($name === self::WORD_AT) {
            $a = $b->param();
            $i = $b->param();
            $b->ret($b->ld(self::slotAddr($b, $a, $i), 0));
        } elseif ($name === self::REINDEX) {
            $this->reindex($b);
        } elseif ($name === self::SHIFT_PACKED) {
            $a = $b->param();
            $fl = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
            $no = $b->block();
            $go = $b->block();
            $b->cbr('ne', $b->op('and', $fl, $b->k(MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_TOMB_FIELD_MASK)), 0, true, $no, $go);
            $b->at($no);
            $b->ret($b->k(0));
            $b->at($go);
            $m = $b->addi($b->ld($a, MemoryAbi::ARRAY_LENGTH_OFFSET), -1);
            $base = $b->addi($a, MemoryAbi::ARRAY_HEADER_SIZE);
            $b->call('memmove', [$base, $b->addi($base, 8), $b->op('mul', $m, $b->k(8))], false);
            $b->st($m, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
            $b->st($m, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
            $b->st($b->op('and', $fl, $b->k(~MemoryAbi::ARRAY_PTR_FIELD_MASK)), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
            $b->ret($b->k(1));
        } elseif ($name === self::STR_FROM) {
            $p = $b->param();
            $n = $b->param();
            $null = $b->block();
            $some = $b->block();
            $b->cbr('eq', $p, 0, true, $null, $some);
            $b->at($null);
            $b->ret($b->call(Runtime::ALLOC, [$b->k(0)]));
            $b->at($some);
            $cnt = $b->block();
            $go = $b->block();
            $b->cbr('lt', $n, 0, true, $cnt, $go);
            $b->at($cnt);
            $b->mov($n, $b->call('strlen', [$p]));
            $b->at($go);
            $d = $b->call(Runtime::ALLOC, [$n]);
            $b->call('memcpy', [$d, $p, $n], false);
            $b->ret($d);
        } elseif ($name === self::FMT_I || $name === self::FMT_F || $name === self::FMT_S) {
            $this->fmt($b, $name === self::FMT_F);
        } elseif ($name === self::STR_AT) {
            $this->strAt($b);
        } elseif ($name === self::FIND_BYTE || $name === self::COUNT_BYTE || $name === self::REPLACE_BYTE) {
            $this->byteScan($b, $name);
        } elseif ($name === self::CRC32) {
            $this->crc32($b);
        } elseif ($name === self::STR_CMP) {
            $this->strCmp($b);
        } elseif ($name === self::STR_SET) {
            $this->strSet($b);
        } elseif ($name === self::ELEM_CELL) {
            $this->elemCell($b);
        } elseif ($name === self::ELEM_AT) {
            $a = $b->param();
            $i = $b->param();
            $p = $b->call(ArrayRuntime::LOOKUP, [$a, $i]);
            $miss = $b->block();
            $hit = $b->block();
            $b->cbr('eq', $p, 0, true, $miss, $hit);
            $b->at($miss);
            $b->ret($b->k(self::ELEM_MISS));
            $b->at($hit);
            $b->ret($b->call(self::ELEM_CELL, [$b->ld($p, 0), $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET)]));
        } elseif ($name === self::CELLIFY) {
            $this->cellify($b);
        } elseif ($name === self::RYU_MSP) {
            $this->ryuMsp($b);
        } elseif ($name === self::CLOCK_NS) {
            // a 16-byte timespec in bss: single-threaded callers only (the offload workers never read the clock)
            $this->rt->bss['nrt_ts'] = 16;
            $wall = $b->block();
            $mono = $b->block();
            $read = $b->block();
            $l = $b->param();
            $b->cbr('eq', $l, 0, true, $wall, $mono);
            $b->at($wall);
            $b->call('clock_gettime', [$b->k(0), $b->adr('nrt_ts')], false);
            $b->br($read);
            $b->at($mono);
            $b->call('clock_gettime', [$b->k(Target::clockMonotonic()), $b->adr('nrt_ts')], false);
            $b->at($read);
            $ts = $b->adr('nrt_ts');
            $b->ret($b->op('add', $b->op('mul', $b->ld($ts, 0), $b->k(1000000000)), $b->ld($ts, 8)));
        } elseif ($name === self::ENVIRON) {
            $p = Target::$linux ? $b->ld($b->adr(self::ENVIRON_PTR), 0) : $b->call('_NSGetEnviron', []);
            $b->ret($b->ld($p, 0));
        } elseif ($name === self::START) {
            // main's (argc, argv), untouched by its prologue: `$argc` / `$argv` read them (__mir_argc / __mir_argv_at)
            $this->rt->bss[self::ARGC] = 8;
            $this->rt->bss[self::ARGV] = 8;
            $b->st($b->param(), $b->adr(self::ARGC), 0);
            $b->st($b->param(), $b->adr(self::ARGV), 0);
            $b->call('signal', [$b->k(13), $b->k(1)], false);
            if (CrashTrace::$on) {
                $b->call(CrashTrace::INIT, [], false);
            }
            $b->ret();
        } elseif ($name === self::STDIO) {
            $this->stdio($b);
        } else {
            throw new \RuntimeException('native: unknown helper ' . $name);
        }
    }

    private function stdio(LirBuilder $b): void
    {
        $w = $b->param();
        $this->rt->bss['nrt_stdio_nb'] = 24;
        $at = $b->op('shl', $w, $b->k(3));
        $f = $b->ld($b->ld($b->op('add', $b->adr(self::STDIO_PTRS), $at), 0), 0);
        $out = $b->block();
        $once = $b->block();
        $done = $b->block();
        $b->cbr('eq', $w, 0, true, $done, $out);
        $b->at($out);
        $b->call(Runtime::FLUSH, [], false);
        $flag = $b->op('add', $b->adr('nrt_stdio_nb'), $at);
        $b->cbr('ne', $b->ld($flag, 0), 0, true, $done, $once);
        $b->at($once);
        $b->st($b->k(1), $flag, 0);
        // _IONBF is 2 on Darwin and glibc
        $b->call('setvbuf', [$f, $b->k(0), $b->k(2), $b->k(0)], false);
        $b->at($done);
        $b->ret($f);
    }

    private function substr(LirBuilder $b): void
    {
        $s = $b->param();
        $st = $b->param();
        $ln = $b->param();
        $has = $b->param();
        $l = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $neg = $b->block();
        $clampLo = $b->block();
        $chkHi = $b->block();
        $over = $b->block();
        $lenB = $b->block();
        $b->cbr('lt', $st, 0, true, $neg, $chkHi);
        $b->at($neg);
        $b->op('add', $st, $l, $st);
        $b->cbr('lt', $st, 0, true, $clampLo, $chkHi);
        $b->at($clampLo);
        $b->mov($st, $b->k(0));
        $b->br($chkHi);
        $b->at($chkHi);
        $b->cbr('gt', $st, $l, false, $over, $lenB);
        $b->at($over);
        $b->mov($st, $l);
        $b->br($lenB);
        $b->at($lenB);
        $rest = $b->op('sub', $l, $st);
        $n = $b->f->newVreg();
        $b->mov($n, $rest);
        $given = $b->block();
        $negLen = $b->block();
        $zero = $b->block();
        $posLen = $b->block();
        $cap = $b->block();
        $copy = $b->block();
        $b->cbr('eq', $has, 0, true, $copy, $given);
        $b->at($given);
        $b->cbr('lt', $ln, 0, true, $negLen, $posLen);
        $b->at($negLen);
        $b->op('add', $rest, $ln, $n);
        $b->cbr('lt', $n, 0, true, $zero, $copy);
        $b->at($zero);
        $b->mov($n, $b->k(0));
        $b->br($copy);
        $b->at($posLen);
        $b->mov($n, $ln);
        $b->cbr('gt', $n, $rest, false, $cap, $copy);
        $b->at($cap);
        $b->mov($n, $rest);
        $b->br($copy);
        $b->at($copy);
        $d = $b->call(Runtime::ALLOC, [$n]);
        $b->call('memcpy', [$d, $b->op('add', $s, $st), $n], false);
        $b->ret($d);
    }

    /** {@see FIND_BYTE} / {@see COUNT_BYTE} / {@see REPLACE_BYTE}: whole 16-byte blocks through the vector ops, then byte by byte. */
    private function byteScan(LirBuilder $b, string $name): void
    {
        $rep = $name === self::REPLACE_BYTE;
        $d = $rep ? $b->param() : -1;
        $p = $b->param();
        $n = $b->param();
        $c = $b->f->newVreg();
        $b->emit(new LirOp('andi', $c, [$b->param()], 0xFF, true));
        $r = $rep ? $b->param() : -1;
        $i = $b->k(0);
        $acc = $b->k(0);
        $vhead = $b->block();
        $vbody = $b->block();
        $tail = $b->block();
        $tbody = $b->block();
        $end = $b->block();
        $b->br($vhead);
        $b->at($vhead);
        $b->cbr('gt', $b->addi($i, 16), $n, false, $tail, $vbody);
        $b->at($vbody);
        $at = $b->op('add', $p, $i);
        if ($name === self::FIND_BYTE) {
            // past 64 bytes without a hit the rest goes to libc (wider loops than one vector per trip)
            $far = $b->block();
            $test = $b->block();
            $b->cbr('ge', $i, 64, true, $far, $test);
            $b->at($far);
            $q = $b->call('memchr', [$at, $c, $b->op('sub', $n, $i)]);
            $none = $b->block();
            $hit = $b->block();
            $b->cbr('eq', $q, 0, true, $none, $hit);
            $b->at($none);
            $b->ret($b->k(-1));
            $b->at($hit);
            $b->ret($b->op('sub', $q, $p));
            $b->at($test);
            $k = $b->f->newVreg();
            $b->emit(new LirOp('vfindb', $k, [$at, $c]));
            $found = $b->block();
            $next = $b->block();
            $b->cbr('ne', $k, 16, true, $found, $next);
            $b->at($found);
            $b->ret($b->op('add', $i, $k));
            $b->at($next);
        } elseif ($name === self::COUNT_BYTE) {
            $k = $b->f->newVreg();
            $b->emit(new LirOp('vcntb', $k, [$at, $c]));
            $b->op('add', $acc, $k, $acc);
        } else {
            $b->emit(new LirOp('vrepb', -1, [$b->op('add', $d, $i), $at, $c, $r]));
        }
        $b->addi($i, 16, $i);
        $b->br($vhead);
        $b->at($tail);
        if ($rep) {
            // n >= 16: the last 16 bytes once more, overlapping (the source is unchanged, so the bytes rewritten agree)
            $short = $b->block();
            $last = $b->block();
            $b->cbr('lt', $n, 16, true, $short, $last);
            $b->at($last);
            $o = $b->addi($n, -16);
            $b->emit(new LirOp('vrepb', -1, [$b->op('add', $d, $o), $b->op('add', $p, $o), $c, $r]));
            $b->br($end);
            $b->at($short);
        }
        $th = $b->block();
        $b->br($th);
        $b->at($th);
        $b->cbr('ge', $i, $n, false, $end, $tbody);
        $b->at($tbody);
        $x = $b->ldb($b->op('add', $p, $i));
        $eq = $b->block();
        $ne = $b->block();
        $b->cbr('eq', $x, $c, false, $eq, $ne);
        $b->at($eq);
        if ($name === self::FIND_BYTE) {
            $b->ret($i);
        } elseif ($name === self::COUNT_BYTE) {
            $b->addi($acc, 1, $acc);
        } else {
            $b->mov($x, $r);
        }
        $b->at($ne);
        if ($rep) {
            $b->stb($x, $b->op('add', $d, $i));
        }
        $b->addi($i, 1, $i);
        $b->br($th);
        $b->at($end);
        if ($name === self::FIND_BYTE) {
            $b->ret($b->k(-1));
        } elseif ($name === self::COUNT_BYTE) {
            $b->ret($acc);
        } else {
            $b->ret();
        }
    }

    /** {@see STR_CMP}: a byte loop; the case fold only runs on a mismatching pair. */
    private function strCmp(LirBuilder $b): void
    {
        $a = $b->param();
        $c = $b->param();
        $lim = $b->param();
        $fold = $b->param();
        $la = $b->f->newVreg();
        $lb = $b->f->newVreg();
        $b->mov($la, $b->ld($a, MemoryAbi::STRING_LEN_OFFSET));
        $b->mov($lb, $b->ld($c, MemoryAbi::STRING_LEN_OFFSET));
        $cap = $b->block();
        $go = $b->block();
        $b->cbr('ge', $lim, 0, true, $cap, $go);
        $b->at($cap);
        $ca = $b->block();
        $cb = $b->block();
        $cb2 = $b->block();
        $b->cbr('gt', $la, $lim, false, $ca, $cb);
        $b->at($ca);
        $b->mov($la, $lim);
        $b->br($cb);
        $b->at($cb);
        $b->cbr('gt', $lb, $lim, false, $cb2, $go);
        $b->at($cb2);
        $b->mov($lb, $lim);
        $b->br($go);
        $b->at($go);
        $n = $b->f->newVreg();
        $b->mov($n, $la);
        $ml = $b->block();
        $mk = $b->block();
        $b->cbr('lt', $lb, $la, false, $ml, $mk);
        $b->at($ml);
        $b->mov($n, $lb);
        $b->br($mk);
        $b->at($mk);
        $i = $b->k(0);
        $head = $b->block();
        $body = $b->block();
        $tie = $b->block();
        $next = $b->block();
        $b->br($head);
        $b->at($head);
        $b->cbr('ge', $i, $n, false, $tie, $body);
        $b->at($body);
        $xa = $b->ldb($b->op('add', $a, $i));
        $xb = $b->ldb($b->op('add', $c, $i));
        $diff = $b->block();
        $b->cbr('eq', $xa, $xb, false, $next, $diff);
        $b->at($diff);
        $fo = $b->block();
        $cmp = $b->block();
        $b->cbr('ne', $fold, 0, true, $fo, $cmp);
        $b->at($fo);
        foreach ([$xa, $xb] as $x) {
            $up = $b->block();
            $skip = $b->block();
            $b->cbr('lo', $b->addi($x, -65), 26, true, $up, $skip);
            $b->at($up);
            $b->addi($x, 32, $x);
            $b->br($skip);
            $b->at($skip);
        }
        $b->br($cmp);
        $b->at($cmp);
        $same = $b->block();
        $ret = $b->block();
        $b->cbr('eq', $xa, $xb, false, $same, $ret);
        $b->at($ret);
        $b->ret($b->op('sub', $xa, $xb));
        $b->at($same);
        $b->br($next);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($head);
        $b->at($tie);
        $z = $b->block();
        $nz = $b->block();
        $b->cbr('eq', $la, $lb, false, $z, $nz);
        $b->at($z);
        $b->ret($b->k(0));
        $b->at($nz);
        $lt = $b->block();
        $gt = $b->block();
        $b->cbr('lt', $la, $lb, false, $lt, $gt);
        $b->at($lt);
        $b->ret($b->k(-1));
        $b->at($gt);
        $b->ret($b->k(1));
    }

    /** {@see CRC32}: arm64 folds 8 bytes per `crc32x`, the tail per `crc32b`; x86_64 hands zlib chunks under its 32-bit length. */
    private function crc32(LirBuilder $b): void
    {
        $p = $b->param();
        $n = $b->param();
        $head = $b->block();
        $body = $b->block();
        $end = $b->block();
        if (Target::$x64) {
            $crc = $b->k(0);
            $b->br($head);
            $b->at($head);
            $b->cbr('le', $n, 0, true, $end, $body);
            $b->at($body);
            $m = $b->k(1 << 30);
            $small = $b->block();
            $go = $b->block();
            $b->cbr('lt', $n, 1 << 30, true, $small, $go);
            $b->at($small);
            $b->mov($m, $n);
            $b->br($go);
            $b->at($go);
            $b->mov($crc, $b->call('crc32', [$crc, $p, $m]));
            $b->op('add', $p, $m, $p);
            $b->op('sub', $n, $m, $n);
            $b->br($head);
            $b->at($end);
            $b->ret($crc);
            return;
        }
        $crc = $b->k(0xFFFFFFFF);
        $b->br($head);
        $b->at($head);
        $b->cbr('lt', $n, 8, true, $end, $body);
        $b->at($body);
        $c8 = $b->f->newVreg();
        $b->emit(new LirOp('crc32', $c8, [$crc, $b->ld($p, 0)], 8));
        $b->mov($crc, $c8);
        $b->addi($p, 8, $p);
        $b->addi($n, -8, $n);
        $b->br($head);
        $b->at($end);
        $th = $b->block();
        $tb = $b->block();
        $done = $b->block();
        $b->br($th);
        $b->at($th);
        $b->cbr('le', $n, 0, true, $done, $tb);
        $b->at($tb);
        $c1 = $b->f->newVreg();
        $b->emit(new LirOp('crc32', $c1, [$crc, $b->ldb($p)], 1));
        $b->mov($crc, $c1);
        $b->addi($p, 1, $p);
        $b->addi($n, -1, $n);
        $b->br($th);
        $b->at($done);
        $b->ret($b->op('eor', $crc, $b->k(0xFFFFFFFF)));
    }

    private function strAt(LirBuilder $b): void
    {
        $s = $b->param();
        $i = $b->param();
        $l = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $neg = $b->block();
        $chk = $b->block();
        $bad = $b->block();
        $ok = $b->block();
        $b->cbr('lt', $i, 0, true, $neg, $chk);
        $b->at($neg);
        $b->op('add', $i, $l, $i);
        $b->at($chk);
        $b->cbr('hs', $i, $l, false, $bad, $ok);
        $b->at($bad);
        $b->ret($b->k(0));
        $b->at($ok);
        $this->rt->data[self::CHR_TABLE] = self::chrTable();
        $c = $b->ldb($b->op('add', $s, $i));
        $b->ret($b->addi($b->op('add', $b->adr(self::CHR_TABLE), $b->op('mul', $c, $b->k(self::CHR_STRIDE))), MemoryAbi::STRING_HEADER_SIZE));
    }

    private function strSet(LirBuilder $b): void
    {
        $s = $b->param();
        $i = $b->param();
        $c = $b->param();
        $l = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $neg = $b->block();
        $chk = $b->block();
        $bad = $b->block();
        $go = $b->block();
        $b->cbr('lt', $i, 0, true, $neg, $go);
        $b->at($neg);
        $b->op('add', $i, $l, $i);
        $b->cbr('lt', $i, 0, true, $bad, $go);
        $b->at($bad);
        $b->ret($b->k(-1));
        $b->at($go);
        // new length: max(len, i + 1); unshared and wide enough → in place
        $nl = $b->f->newVreg();
        $b->mov($nl, $l);
        $grow = $b->block();
        $sized = $b->block();
        $b->cbr('ge', $i, $l, false, $grow, $sized);
        $b->at($grow);
        $b->mov($nl, $b->addi($i, 1));
        $b->at($sized);
        $d = $b->f->newVreg();
        $b->mov($d, $s);
        $copy = $b->block();
        $write = $b->block();
        $rcOk = $b->block();
        $b->cbr('ne', $b->ld($s, MemoryAbi::STRING_RC_OFFSET), 1, true, $copy, $rcOk);
        $b->at($rcOk);
        $b->cbr('gt', $nl, $l, false, $copy, $write);
        $b->at($copy);
        $b->mov($d, $b->call(Runtime::ALLOC, [$nl]));
        $b->call('memcpy', [$d, $s, $l], false);
        $pad = $b->block();
        $padded = $b->block();
        $b->cbr('gt', $nl, $l, false, $pad, $padded);
        $b->at($pad);
        $b->call('memset', [$b->op('add', $d, $l), $b->k(32), $b->op('sub', $nl, $l)], false);
        $b->at($padded);
        $b->call(Runtime::RELEASE, [$s], false);
        $b->at($write);
        $b->stb($c, $b->op('add', $d, $i));
        $b->st($b->k(0), $d, MemoryAbi::STRING_HASH_OFFSET);
        $b->ret($d);
    }

    /**
     * snprintf twice: the length, then into a fresh string of exactly that length. The value is the variadic
     * argument (`variadicFrom` 3): Darwin arm64 passes it on the stack (Isel's outgoing area), Linux arm64 and both
     * x86_64 targets in a register (x86_64 also sets `al`); `Isel::call` follows `Target::variadicOnStack()`.
     */
    private function fmt(LirBuilder $b, bool $float): void
    {
        $cf = $b->param();
        $v = $float ? $b->fparam() : $b->param();
        $n = $b->call('snprintf', [$b->k(0), $b->k(0), $cf, $v], true, 3);
        $n32 = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $n32, [$n], 32));
        $b->emit(new LirOp('asri', $n32, [$n32], 32));
        $d = $b->call(Runtime::ALLOC, [$n32]);
        $b->call('snprintf', [$d, $b->addi($n32, 1), $cf, $v], false, 3);
        $b->ret($d);
    }

    /** The address of the value word at live position `i` (packed slot, or a hashed entry's value). */
    private static function slotAddr(LirBuilder $b, int $a, int $i): int
    {
        $hs = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_FLAG_HASHED));
        $sh = self::sh($b, 'lsli', $hs, 4);
        $stride = $b->addi($sh, 8);
        return $b->op('add', $b->addi($b->op('add', $a, $sh), MemoryAbi::ARRAY_HEADER_SIZE), $b->op('mul', $i, $stride));
    }

    /**
     * php's current / key / next / prev / reset / end over the internal pointer ({@see ArrayRuntime::ptrGet}): the
     * element (or key) the pointer lands on, retained; off either end false (key: null). next / prev from past the end
     * stay there (php's move_forward / move_backwards fail), running off either end parks the pointer at the end.
     */
    private function cursor(LirBuilder $b): void
    {
        $a = $b->param();
        $mode = $b->param();
        $off = $b->block();
        $go = $b->block();
        $b->cbr('eq', $a, 0, true, $off, $go);
        $b->at($go);
        $len = $b->call(ArrayRuntime::LIVE_LEN, [$a]);
        $pos = $b->f->newVreg();
        $take = $b->block();
        $mv = $b->block();
        $rd = $b->block();
        $b->cbr('ge', $mode, 2, true, $mv, $rd);
        $b->at($rd);
        $b->mov($pos, ArrayRuntime::ptrGet($b, $a));
        $b->br($take);
        $b->at($mv);
        $step = $b->block();
        $ends = $b->block();
        $b->cbr('ge', $mode, 4, true, $ends, $step);
        $b->at($step);
        $cur = ArrayRuntime::ptrGet($b, $a);
        $live = $b->block();
        $b->cbr('ge', $cur, $len, false, $off, $live);
        $b->at($live);
        $fw = $b->block();
        $bw = $b->block();
        $moved = $b->block();
        $b->cbr('eq', $mode, 2, true, $fw, $bw);
        $b->at($fw);
        $b->addi($cur, 1, $pos);
        $b->br($moved);
        $b->at($bw);
        $b->addi($cur, -1, $pos);
        $b->at($moved);
        $in = $b->block();
        $park = $b->block();
        $b->cbr('hs', $pos, $len, false, $park, $in);
        $b->at($park);
        ArrayRuntime::ptrSet($b, $a, $len);
        $b->br($off);
        $b->at($in);
        ArrayRuntime::ptrSet($b, $a, $pos);
        $b->br($take);
        $b->at($ends);
        $first = $b->block();
        $last = $b->block();
        $b->cbr('eq', $mode, 4, true, $first, $last);
        $b->at($first);
        $b->mov($pos, $b->k(0));
        ArrayRuntime::ptrSet($b, $a, $pos);
        $b->br($take);
        $b->at($last);
        $b->mov($pos, $b->addi($len, -1));
        ArrayRuntime::ptrSet($b, $a, $pos);
        $b->at($take);
        $ok = $b->block();
        $b->cbr('hs', $pos, $len, false, $off, $ok);
        $b->at($ok);
        $kb = $b->block();
        $vb = $b->block();
        $b->cbr('eq', $mode, 1, true, $kb, $vb);
        $b->at($kb);
        $k = $b->call(ArrayRuntime::KEY_CELL_AT, [$a, $pos]);
        $b->call(CellRuntime::RETAIN, [$k], false);
        $b->ret($k);
        $b->at($vb);
        $c = $b->call(self::ELEM_CELL, [$b->ld(self::slotAddr($b, $a, $pos), 0), $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET)]);
        $b->call(CellRuntime::RETAIN, [$c], false);
        $b->ret($c);
        $b->at($off);
        $nk = $b->block();
        $fk = $b->block();
        $b->cbr('eq', $mode, 1, true, $nk, $fk);
        $b->at($nk);
        $b->ret($b->k(MemoryAbi::CELL_NULL));
        $b->at($fk);
        $b->ret($b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL)));
    }

    private function pop(LirBuilder $b): void
    {
        $a = $b->param();
        $n = $b->call(ArrayRuntime::LIVE_LEN, [$a]);
        $j = $b->addi($n, -1);
        $p = self::slotAddr($b, $a, $j);
        $w = $b->ld($p, 0);
        $hashed = $b->block();
        $packed = $b->block();
        $b->cbr('ne', $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_FLAG_HASHED)), 0, true, $hashed, $packed);
        $b->at($packed);
        $b->st($j, $a, MemoryAbi::ARRAY_LENGTH_OFFSET);
        $dec = $b->block();
        $out = $b->block();
        $b->cbr('eq', $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), $n, false, $dec, $out);
        $b->at($dec);
        $b->st($j, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->at($out);
        $b->ret($w);
        $b->at($hashed);
        // the entry's key: ARRAY_ENTRY_* offsets relative to the value word
        $kind = $b->ld($p, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET);
        $key = $b->ld($p, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET);
        $sk = $b->block();
        $ik = $b->block();
        $b->cbr('eq', $kind, MemoryAbi::ARRAY_KIND_STRING, true, $sk, $ik);
        $b->at($sk);
        $b->call(ArrayRuntime::UNSET_S, [$a, $key]);
        $b->ret($w);
        $b->at($ik);
        $b->call(ArrayRuntime::UNSET, [$a, $key]);
        // php: the next free index steps back only when the popped key was the last one handed out
        $dec2 = $b->block();
        $out2 = $b->block();
        $b->cbr('eq', $b->addi($key, 1), $b->ld($a, MemoryAbi::ARRAY_NEXT_INT_OFFSET), false, $dec2, $out2);
        $b->at($dec2);
        $b->st($key, $a, MemoryAbi::ARRAY_NEXT_INT_OFFSET);
        $b->at($out2);
        $b->ret($w);
    }

    private function reindex(LirBuilder $b): void
    {
        $old = $b->param();
        $new = $b->param();
        $from = $b->param();
        $go = $b->block();
        $done = $b->block();
        $b->cbr('eq', $old, 0, true, $done, $go);
        $b->at($go);
        $n = $b->call(ArrayRuntime::LIVE_LEN, [$old]);
        $fl = $b->ld($old, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $hs = $b->op('and', $fl, $b->k(MemoryAbi::ARRAY_FLAG_HASHED));
        $i = $b->f->newVreg();
        $b->mov($i, $from);
        $loop = $b->block();
        $body = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $n, false, $done, $body);
        $b->at($body);
        $p = self::slotAddr($b, $old, $i);
        $w = $b->ld($p, 0);
        $b->call('__nrt_a_elem_retain', [$w, $fl], false);
        $byKey = $b->block();
        $app = $b->block();
        $next = $b->block();
        $chk = $b->block();
        $b->cbr('ne', $hs, 0, true, $chk, $app);
        $b->at($chk);
        $b->cbr('eq', $b->ld($p, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), MemoryAbi::ARRAY_KIND_STRING, true, $byKey, $app);
        $b->at($byKey);
        $b->mov($new, $b->call(ArrayRuntime::SET_S, [$new, $b->ld($p, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET - MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET), $w]));
        $b->br($next);
        $b->at($app);
        $b->mov($new, $b->call(ArrayRuntime::APPEND, [$new, $w]));
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($done);
        $b->ret($new);
    }

    private function cellify(LirBuilder $b): void
    {
        $a = $b->param();
        $go = $b->block();
        $done = $b->block();
        $b->cbr('eq', $a, 0, true, $done, $go);
        $b->at($go);
        $fl = $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $h = $b->op('and', $fl, $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $conv = $b->block();
        $known = $b->block();
        $b->cbr('eq', $h, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $done, $known);
        $b->at($known);
        // ponytail: an unstamped buffer (hint 0) is left as it is — its words' class is not recorded
        $b->cbr('eq', $h, 0, true, $done, $conv);
        $b->at($conv);
        $len = $b->call(ArrayRuntime::LIVE_LEN, [$a]);
        $hs = $b->op('and', $fl, $b->k(MemoryAbi::ARRAY_FLAG_HASHED));
        $sh = self::sh($b, 'lsli', $hs, 4);
        $stride = $b->addi($sh, 8);
        $base = $b->addi($b->op('add', $a, $sh), MemoryAbi::ARRAY_HEADER_SIZE);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $stamp = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $stamp, $body);
        $b->at($body);
        $p = $b->op('add', $base, $b->op('mul', $i, $stride));
        $b->st($b->call(self::ELEM_CELL, [$b->ld($p, 0), $fl]), $p, 0);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($stamp);
        $b->st($b->op('orr', $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(~MemoryAbi::ARRAY_ELEM_HINT_MASK)), $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL)), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $b->at($done);
        $b->ret();
    }

    /**
     * By the element hint: CELL as is (a REF cell deref'd), STR / ARR / OBJ boxed by pointer, BOOL by its bit, FLOAT through
     * the float box, INT (and an unstamped buffer) inline when it fits 48 bits.
     */
    private function elemCell(LirBuilder $b): void
    {
        $w = $b->param();
        $fl = $b->param();
        $h = $b->op('and', $fl, $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $cases = [
            MemoryAbi::ARRAY_ELEM_HINT_CELL => -1,
            MemoryAbi::ARRAY_ELEM_HINT_STR => MemoryAbi::CELL_TAG_PTR,
            MemoryAbi::ARRAY_ELEM_HINT_ARR => MemoryAbi::CELL_TAG_ARRAY,
            MemoryAbi::ARRAY_ELEM_HINT_OBJ => MemoryAbi::CELL_TAG_OBJ,
            MemoryAbi::ARRAY_ELEM_HINT_BOOL => MemoryAbi::CELL_TAG_BOOL,
            MemoryAbi::ARRAY_ELEM_HINT_FLOAT => -2,
        ];
        foreach ($cases as $hint => $tag) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $h, $hint, true, $y, $n);
            $b->at($y);
            if ($tag === -1) {
                if (Program::$refCells) {
                    // a REF cell reads its box's value (a borrow, as the element is)
                    $ref = $b->block();
                    $plain = $b->block();
                    RefRuntime::isRef($b, $w, $ref, $plain);
                    $b->at($ref);
                    $b->ret($b->ld(RefRuntime::boxOf($b, $w), 0));
                    $b->at($plain);
                }
                $b->ret($w);
            } elseif ($tag === -2) {
                $d = $b->f->newFvreg();
                $b->emit(new LirOp('bitsf', $d, [$w]));
                $b->ret($b->call(CellRuntime::BOX_F, [$d]));
            } else {
                if ($tag === MemoryAbi::CELL_TAG_OBJ) {
                    // a null element of an object array is the null cell
                    $nul = $b->block();
                    $obj = $b->block();
                    $b->cbr('eq', $w, 0, true, $nul, $obj);
                    $b->at($nul);
                    $b->ret($b->k(MemoryAbi::CELL_NULL));
                    $b->at($obj);
                }
                if ($tag === MemoryAbi::CELL_TAG_PTR) {
                    // a `?string` element holding null (the null pointer)
                    $nn = $b->block();
                    $isN = $b->block();
                    $chk = $b->block();
                    $b->cbr('eq', $w, 0, true, $isN, $chk);
                    $b->at($chk);
                    $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
                    $b->cbr('eq', $w, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE), false, $isN, $nn);
                    $b->at($isN);
                    $b->ret($b->k(MemoryAbi::CELL_NULL));
                    $b->at($nn);
                }
                $p = $tag === MemoryAbi::CELL_TAG_BOOL ? $w : $b->op('and', $w, $b->k(self::PM));
                $b->ret($b->op('orr', $p, $b->k(MemoryAbi::cellHeader($tag))));
            }
            $b->at($n);
        }
        $s = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $s, [$w], 16));
        $b->emit(new LirOp('asri', $s, [$s], 16));
        $big = $b->block();
        $fit = $b->block();
        $b->cbr('ne', $s, $w, false, $big, $fit);
        $b->at($fit);
        $b->ret($b->op('orr', $b->op('and', $w, $b->k(self::PM)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT))));
        $b->at($big);
        // ponytail: a fresh BIGINT box for an int past 48 bits; the reader treats the result as a borrow, so it leaks.
        $b->ret($b->call(CellRuntime::BOX_BIG, [$w]));
    }

    /** A table of 64-bit words in read-only data. */
    /** @param int[] $words */
    private function table(LirBuilder $b, string $sym, array $words): int
    {
        if (!isset($this->rt->data[$sym])) {
            $bytes = '';
            foreach ($words as $w) {
                $bytes .= \pack('P', $w);
            }
            $this->rt->data[$sym] = $bytes;
        }
        return $b->adr($sym);
    }

    /** Word `i` of a table of 64-bit words. */
    private static function at(LirBuilder $b, int $tab, int $i): int
    {
        return $b->ld($b->op('add', $tab, self::sh($b, 'lsli', $i, 3)), 0);
    }

    /** A shift by a register amount known to be 0..63 (`imm` 1: no range check). */
    private static function shv(LirBuilder $b, string $op, int $a, int $n): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$a, $n], 1));
        return $d;
    }

    private static function sh(LirBuilder $b, string $op, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$a], $k));
        return $d;
    }

    private static function pow5bits(LirBuilder $b, int $e): int
    {
        return $b->addi(self::sh($b, 'lsri', $b->op('mul', $e, $b->k(1217359)), 19), 1);
    }

    /**
     * The pow5 entry `[lo, hi]` for `idx` (`inv`: the inverse table): an exact small-table entry, or one
     * rebuilt from its base entry times 5^off, shifted by the bit-length difference, plus the stored
     * rounding offset (and +1 for the inverse) — RuntimeLibrary::ryuMsp's computePow5 / computeInvPow5.
     */
    private function ryuMsp(LirBuilder $b): void
    {
        $m = $b->param();
        $idx = $b->param();
        $j = $b->param();
        $inv = $b->param();
        $p5 = $this->table($b, 'nrt_ryu_p5', self::P5TAB);
        $lo = $b->f->newVreg();
        $hi = $b->f->newVreg();
        $merge = $b->block();
        $powB = $b->block();
        $invB = $b->block();
        $b->cbr('ne', $inv, 0, true, $invB, $powB);
        foreach ([false, true] as $isInv) {
            $b->at($isInv ? $invB : $powB);
            $tab = $isInv ? $this->table($b, 'nrt_ryu_is2', self::IS2) : $this->table($b, 'nrt_ryu_s2', self::S2);
            $offs = $isInv ? $this->table($b, 'nrt_ryu_ioff', self::IOFF) : $this->table($b, 'nrt_ryu_off', self::OFF);
            $base = $b->f->newVreg();
            $b->emit(new LirOp('div', $base, [$isInv ? $b->addi($idx, 25) : $idx, $b->k(26)], 1));
            $base2 = $b->op('mul', $base, $b->k(26));
            $off = $isInv ? $b->op('sub', $base2, $idx) : $b->op('sub', $idx, $base2);
            $bi = self::sh($b, 'lsli', $base, 1);
            $mlo = self::at($b, $tab, $bi);
            $mhi = self::at($b, $tab, $b->addi($bi, 1));
            $exact = $b->block();
            $comp = $b->block();
            $b->cbr('eq', $off, 0, true, $exact, $comp);
            $b->at($exact);
            $b->mov($lo, $mlo);
            $b->mov($hi, $mhi);
            $b->br($merge);
            $b->at($comp);
            $m5 = self::at($b, $p5, $off);
            $ml = $isInv ? $b->addi($mlo, -1) : $mlo;
            // b0 = m5 * ml, b2 = m5 * mhi (128-bit)
            $b0l = $b->op('mul', $m5, $ml);
            $b0h = $b->op('umulh', $m5, $ml);
            $b2l = $b->op('mul', $m5, $mhi);
            $b2h = $b->op('umulh', $m5, $mhi);
            $delta = $isInv ? $b->op('sub', self::pow5bits($b, $base2), self::pow5bits($b, $idx))
                : $b->op('sub', self::pow5bits($b, $idx), self::pow5bits($b, $base2));
            $rd = $b->op('sub', $b->k(64), $delta);
            // b0 >> delta (0 < delta < 64)
            $sl = $b->op('orr', self::shv($b, 'shr', $b0l, $delta), self::shv($b, 'shl', $b0h, $rd));
            $sh = self::shv($b, 'shr', $b0h, $delta);
            // b2 << (64 - delta)
            $tl = self::shv($b, 'shl', $b2l, $rd);
            $th = $b->op('orr', self::shv($b, 'shl', $b2h, $rd), self::shv($b, 'shr', $b2l, $delta));
            $w = self::at($b, $offs, self::sh($b, 'lsri', $idx, 4));
            $ov = $b->op('and', self::shv($b, 'shr', $w, self::sh($b, 'lsli', $b->op('and', $idx, $b->k(15)), 1)), $b->k(3));
            if ($isInv) {
                $ov = $b->addi($ov, 1);
            }
            // sum = (sl, sh) + (tl, th) + ov
            $s1 = $b->op('add', $sl, $tl);
            $c1 = self::ult($b, $s1, $sl);
            $s2 = $b->op('add', $s1, $ov);
            $c2 = self::ult($b, $s2, $s1);
            $b->mov($lo, $s2);
            $b->mov($hi, $b->op('add', $b->op('add', $sh, $th), $b->op('add', $c1, $c2)));
            $b->br($merge);
        }
        $b->at($merge);
        // mulShift64: ((m * lo) >> 64 + m * hi) >> (j - 64)
        $b0h = $b->op('umulh', $m, $lo);
        $b2l = $b->op('mul', $m, $hi);
        $b2h = $b->op('umulh', $m, $hi);
        $sl = $b->op('add', $b0h, $b2l);
        $sh = $b->op('add', $b2h, self::ult($b, $sl, $b0h));
        $s = $b->addi($j, -64);
        $wide = $b->block();
        $mid = $b->block();
        $zero = $b->block();
        $b->cbr('ge', $s, 64, true, $wide, $mid);
        $b->at($wide);
        $b->ret(self::shv($b, 'shr', $sh, $b->addi($s, -64)));
        $b->at($mid);
        $nz = $b->block();
        $b->cbr('eq', $s, 0, true, $zero, $nz);
        $b->at($nz);
        $b->ret($b->op('orr', self::shv($b, 'shr', $sl, $s), self::shv($b, 'shl', $sh, $b->op('sub', $b->k(64), $s))));
        $b->at($zero);
        $b->ret($sl);
    }

    /** `a <u b` as 0 / 1. */
    private static function ult(LirBuilder $b, int $a, int $c): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('cset', $d, [$a, $c], 0, false, '', 'lo'));
        return $d;
    }
}
