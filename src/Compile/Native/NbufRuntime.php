<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The native fixed-width buffers behind SplFixedArray and Manticore\Ds (`__mc_nbuf_*` builtins), generated as LIR on
 * demand next to {@see Runtime}. One block per buffer in {@see MemoryAbi}'s `BUF_*` layout (EmitLlvm's
 * `RuntimeLibrary::nbuf` is the other owner of the same rules): a handle is the block address, an op that may move it
 * returns the new handle, every slot past `len` inside `cap` is zero (a null cell for CELL). A CELL slot owns its word:
 * a store retains, a removal drops, a read hands out a +1. Narrow kinds are read and written as the 8-byte word at the
 * element (little-endian), so every block carries {@see SLACK} bytes past its data. The composite ops (find, fill, copy,
 * reduce, insert, remove, …) are the stdlib twins over these primitives (src/Runtime/Stdlib/Buf.php).
 */
final class NbufRuntime
{
    public const ALLOC = '__nrt_nbuf_alloc';
    public const FREE = '__nrt_nbuf_free';
    public const LEN = '__nrt_nbuf_len';
    public const CLONE = '__nrt_nbuf_clone';
    /** the builtins this runtime answers, as `__mc_nbuf_<op>` => `__nrt_nbuf_<op>` (shape: RuntimeLibrary::nbufSig) */
    public const OPS = ['alloc', 'free', 'len', 'resize', 'get_i', 'set_i', 'get_f', 'set_f', 'get_c', 'set_c', 'clone', 'kindof'];
    private const W = '__nrt_nbuf_w';
    private const BYTES = '__nrt_nbuf_bytes';
    private const GROW = '__nrt_nbuf_grow';
    private const CLEAR = '__nrt_nbuf_clear';
    /** `f2s(d)` → the binary32 image of double `d` rounded to nearest-even; `s2f(bits)` → that image as a double */
    private const F2S = '__nrt_nbuf_f2s';
    private const S2F = '__nrt_nbuf_s2f';
    private const SLACK = 8;
    private const D = MemoryAbi::BUF_DATA_OFFSET;
    private const NUL = MemoryAbi::CELL_NULL;

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_nbuf_');
    }

    /** The op of builtin `$fn` this runtime answers (`__mc_nbuf_get_c` → `get_c`), '' for any other name. */
    public static function op(string $fn): string
    {
        if (!\str_starts_with($fn, '__mc_nbuf_')) {
            return '';
        }
        $op = \substr($fn, 10);
        return \in_array($op, self::OPS, true) ? $op : '';
    }

    public function gen(LirBuilder $b, string $name): void
    {
        match (\substr($name, \strlen('__nrt_nbuf_'))) {
            'w' => $this->width($b),
            'bytes' => $this->bytes($b),
            'alloc' => $this->alloc($b),
            'free' => $this->free($b),
            'len' => $this->len($b),
            'kindof' => $b->ret(self::kind($b, $b->param())),
            'grow' => $this->grow($b),
            'resize' => $this->resize($b),
            'clear' => $this->clear($b),
            'get_i' => $this->getI($b),
            'set_i' => $this->setI($b),
            'get_f' => $this->getF($b),
            'set_f' => $this->setF($b),
            'get_c' => $this->getC($b),
            'set_c' => $this->setC($b),
            'clone' => $this->clone($b),
            'f2s' => $this->f2s($b),
            's2f' => $this->s2f($b),
        };
    }

    private static function kind(LirBuilder $b, int $h): int
    {
        return $b->op('and', $b->ld($h, MemoryAbi::BUF_KIND_OFFSET), $b->k(0xFFFFFFFF));
    }

    private static function lsl(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$v], $k));
        return $d;
    }

    private static function lsr(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $d, [$v], $k));
        return $d;
    }

    private static function asr(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('asri', $d, [$v], $k));
        return $d;
    }

    /** `$a <op> $n` by register, `$n` proven 0..63 */
    private static function shv(LirBuilder $b, string $op, int $a, int $n): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$a, $n], 1));
        return $d;
    }

    /** Address of slot `$i` of width `$w` (a vreg) in block `$h`. */
    private static function slot(LirBuilder $b, int $h, int $i, int $w): int
    {
        return $b->op('add', $b->addi($h, self::D), $b->op('mul', $i, $w));
    }

    private static function word(LirBuilder $b, int $h, int $i): int
    {
        return $b->op('add', $b->addi($h, self::D), self::lsl($b, $i, 3));
    }

    /** `w(kind)` → element bytes (BIT: 0). */
    private function width(LirBuilder $b): void
    {
        $k = $b->param();
        foreach ([[MemoryAbi::BUF_KIND_BIT, 0], [MemoryAbi::BUF_KIND_I8, 1], [MemoryAbi::BUF_KIND_U8, 1], [MemoryAbi::BUF_KIND_I16, 2],
            [MemoryAbi::BUF_KIND_U16, 2], [MemoryAbi::BUF_KIND_I32, 4], [MemoryAbi::BUF_KIND_U32, 4], [MemoryAbi::BUF_KIND_F32, 4]] as [$kk, $w]) {
            $hit = $b->block();
            $next = $b->block();
            $b->cbr('eq', $k, $kk, true, $hit, $next);
            $b->at($hit);
            $b->ret($b->k($w));
            $b->at($next);
        }
        $b->ret($b->k(8));
    }

    /** `bytes(kind, n)` → data bytes of `n` elements. */
    private function bytes(LirBuilder $b): void
    {
        $k = $b->param();
        $n = $b->param();
        $bit = $b->block();
        $raw = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_BIT, true, $bit, $raw);
        $b->at($bit);
        $b->ret(self::lsl($b, self::lsr($b, $b->addi($n, 63), 6), 3));
        $b->at($raw);
        $b->ret($b->op('mul', $n, $b->call(self::W, [$k])));
    }

    /** Null cells into word slots [from, to). */
    private static function nulls(LirBuilder $b, int $h, int $from, int $to): void
    {
        $i = $b->f->newVreg();
        $b->mov($i, $from);
        $test = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('lt', $i, $to, false, $body, $done);
        $b->at($body);
        $b->st($b->k(self::NUL), self::word($b, $h, $i), 0);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
    }

    private function alloc(LirBuilder $b): void
    {
        $k = $b->param();
        $len = $b->param();
        $cap = $b->f->newVreg();
        $b->mov($cap, $len);
        $small = $b->block();
        $go = $b->block();
        $b->cbr('lt', $len, 4, true, $small, $go);
        $b->at($small);
        $b->mov($cap, $b->k(4));
        $b->br($go);
        $b->at($go);
        $tot = $b->addi($b->call(self::BYTES, [$k, $cap]), self::D + self::SLACK);
        $h = $b->call('calloc', [$b->k(1), $tot]);
        $b->st($len, $h, MemoryAbi::BUF_LEN_OFFSET);
        $b->st($cap, $h, MemoryAbi::BUF_CAP_OFFSET);
        $b->st($k, $h, MemoryAbi::BUF_KIND_OFFSET);
        $cell = $b->block();
        $done = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_CELL, true, $cell, $done);
        $b->at($cell);
        self::nulls($b, $h, $b->k(0), $cap);
        $b->br($done);
        $b->at($done);
        $b->ret($h);
    }

    /** php's fixed array releases its elements last to first. */
    private function free(LirBuilder $b): void
    {
        $h = $b->param();
        $out = $b->block();
        $go = $b->block();
        $b->cbr('eq', $h, 0, true, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $cell = $b->block();
        $fr = $b->block();
        $b->cbr('eq', self::kind($b, $h), MemoryAbi::BUF_KIND_CELL, true, $cell, $fr);
        $b->at($cell);
        $i = $b->f->newVreg();
        $b->mov($i, $b->ld($h, MemoryAbi::BUF_LEN_OFFSET));
        $test = $b->block();
        $body = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('gt', $i, 0, true, $body, $fr);
        $b->at($body);
        $b->addi($i, -1, $i);
        $p = self::word($b, $h, $i);
        $old = $b->ld($p, 0);
        $b->st($b->k(self::NUL), $p, 0);
        $b->call(CellRuntime::DROP, [$old], false);
        $b->br($test);
        $b->at($fr);
        $b->call('free', [$h], false);
        $b->ret();
    }

    private function len(LirBuilder $b): void
    {
        $h = $b->param();
        $z = $b->block();
        $go = $b->block();
        $b->cbr('eq', $h, 0, true, $z, $go);
        $b->at($z);
        $b->ret($b->k(0));
        $b->at($go);
        $b->ret($b->ld($h, MemoryAbi::BUF_LEN_OFFSET));
    }

    /** `grow(h, need)` → h with room for `need` elements (doubling). */
    private function grow(LirBuilder $b): void
    {
        $h = $b->param();
        $need = $b->param();
        $cap = $b->ld($h, MemoryAbi::BUF_CAP_OFFSET);
        $keep = $b->block();
        $re = $b->block();
        $b->cbr('ge', $cap, $need, false, $keep, $re);
        $b->at($keep);
        $b->ret($h);
        $b->at($re);
        $nc = $b->f->newVreg();
        $b->mov($nc, $b->op('add', $cap, $cap));
        $big = $b->block();
        $go = $b->block();
        $b->cbr('gt', $need, $nc, false, $big, $go);
        $b->at($big);
        $b->mov($nc, $need);
        $b->br($go);
        $b->at($go);
        $k = self::kind($b, $h);
        $ob = $b->call(self::BYTES, [$k, $cap]);
        $nb = $b->call(self::BYTES, [$k, $nc]);
        $np = $b->call('realloc', [$h, $b->addi($nb, self::D + self::SLACK)]);
        $b->st($nc, $np, MemoryAbi::BUF_CAP_OFFSET);
        $b->call('memset', [$b->op('add', $b->addi($np, self::D), $ob), $b->k(0), $b->addi($b->op('sub', $nb, $ob), self::SLACK)], false);
        $cell = $b->block();
        $out = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_CELL, true, $cell, $out);
        $b->at($cell);
        self::nulls($b, $np, $cap, $nc);
        $b->br($out);
        $b->at($out);
        $b->ret($np);
    }

    /** `clear(h, from, to)`: slots [from, to) back to zero (CELL: dropped first to last). */
    private function clear(LirBuilder $b): void
    {
        $h = $b->param();
        $from = $b->param();
        $to = $b->param();
        $out = $b->block();
        $go = $b->block();
        $b->cbr('ge', $from, $to, false, $out, $go);
        $b->at($out);
        $b->ret();
        $b->at($go);
        $k = self::kind($b, $h);
        $i = $b->f->newVreg();
        $b->mov($i, $from);
        $cell = $b->block();
        $n1 = $b->block();
        $bit = $b->block();
        $raw = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_CELL, true, $cell, $n1);
        $b->at($n1);
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_BIT, true, $bit, $raw);
        $b->at($cell);
        $ct = $b->block();
        $cb = $b->block();
        $b->br($ct);
        $b->at($ct);
        $b->cbr('lt', $i, $to, false, $cb, $out);
        $b->at($cb);
        $p = self::word($b, $h, $i);
        $old = $b->ld($p, 0);
        $b->st($b->k(self::NUL), $p, 0);
        $b->call(CellRuntime::DROP, [$old], false);
        $b->addi($i, 1, $i);
        $b->br($ct);
        $b->at($bit);
        $bt = $b->block();
        $bb = $b->block();
        $b->br($bt);
        $b->at($bt);
        $b->cbr('lt', $i, $to, false, $bb, $out);
        $b->at($bb);
        $b->call('__nrt_nbuf_set_i', [$h, $i, $b->k(0)], false);
        $b->addi($i, 1, $i);
        $b->br($bt);
        $b->at($raw);
        $w = $b->call(self::W, [$k]);
        $b->call('memset', [self::slot($b, $h, $from, $w), $b->k(0), $b->op('mul', $b->op('sub', $to, $from), $w)], false);
        $b->ret();
    }

    private function resize(LirBuilder $b): void
    {
        $h = $b->param();
        $n = $b->param();
        $len = $b->ld($h, MemoryAbi::BUF_LEN_OFFSET);
        $grow = $b->block();
        $shrink = $b->block();
        $b->cbr('gt', $n, $len, false, $grow, $shrink);
        $b->at($grow);
        $nh = $b->call(self::GROW, [$h, $n]);
        $b->st($n, $nh, MemoryAbi::BUF_LEN_OFFSET);
        $b->ret($nh);
        $b->at($shrink);
        // the length first: a dropped element's destructor sees the buffer already shrunk
        $b->st($n, $h, MemoryAbi::BUF_LEN_OFFSET);
        $b->call(self::CLEAR, [$h, $n, $len], false);
        $b->ret($h);
    }

    /**
     * Branch on the kind of `$h` for a scalar slot op: `$arm(width, signed)` emits each narrow arm (1/2/4 bytes),
     * `$bit()` the BIT arm, `$wide()` the 8-byte arm.
     */
    private static function byKind(LirBuilder $b, int $h, callable $narrow, callable $bit, callable $wide): void
    {
        $k = self::kind($b, $h);
        foreach ([[MemoryAbi::BUF_KIND_I8, 1, true], [MemoryAbi::BUF_KIND_U8, 1, false], [MemoryAbi::BUF_KIND_I16, 2, true],
            [MemoryAbi::BUF_KIND_U16, 2, false], [MemoryAbi::BUF_KIND_I32, 4, true], [MemoryAbi::BUF_KIND_U32, 4, false]] as [$kk, $w, $s]) {
            $hit = $b->block();
            $next = $b->block();
            $b->cbr('eq', $k, $kk, true, $hit, $next);
            $b->at($hit);
            $narrow($w, $s);
            $b->at($next);
        }
        $hb = $b->block();
        $nw = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_BIT, true, $hb, $nw);
        $b->at($hb);
        $bit();
        $b->at($nw);
        $wide();
    }

    private function getI(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        self::byKind($b, $h, function (int $w, bool $s) use ($b, $h, $i): void {
            $v = $b->ld(self::slot($b, $h, $i, $b->k($w)), 0);
            $sh = 64 - 8 * $w;
            $b->ret($s ? self::asr($b, self::lsl($b, $v, $sh), $sh) : self::lsr($b, self::lsl($b, $v, $sh), $sh));
        }, function () use ($b, $h, $i): void {
            $wv = $b->ld(self::word($b, $h, self::lsr($b, $i, 6)), 0);
            $b->ret($b->op('and', self::shv($b, 'shr', $wv, $b->op('and', $i, $b->k(63))), $b->k(1)));
        }, function () use ($b, $h, $i): void {
            $b->ret($b->ld(self::word($b, $h, $i), 0));
        });
    }

    /** Store the low `$w` bytes of `$v` at `$p` (the 8-byte word read, merged, written back). */
    private static function stNarrow(LirBuilder $b, int $p, int $v, int $w): void
    {
        $mask = $b->k((1 << (8 * $w)) - 1);
        $old = $b->ld($p, 0);
        $keep = $b->op('and', $old, $b->op('eor', $mask, $b->k(-1)));
        $b->st($b->op('orr', $keep, $b->op('and', $v, $mask)), $p, 0);
    }

    private function setI(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        $v = $b->param();
        self::byKind($b, $h, function (int $w, bool $s) use ($b, $h, $i, $v): void {
            self::stNarrow($b, self::slot($b, $h, $i, $b->k($w)), $v, $w);
            $b->ret();
        }, function () use ($b, $h, $i, $v): void {
            $p = self::word($b, $h, self::lsr($b, $i, 6));
            $m = self::shv($b, 'shl', $b->k(1), $b->op('and', $i, $b->k(63)));
            $wv = $b->ld($p, 0);
            $on = $b->block();
            $off = $b->block();
            $b->cbr('ne', $v, 0, true, $on, $off);
            $b->at($on);
            $b->st($b->op('orr', $wv, $m), $p, 0);
            $b->ret();
            $b->at($off);
            $b->st($b->op('and', $wv, $b->op('eor', $m, $b->k(-1))), $p, 0);
            $b->ret();
        }, function () use ($b, $h, $i, $v): void {
            $b->st($v, self::word($b, $h, $i), 0);
            $b->ret();
        });
    }

    private function getF(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        $f32 = $b->block();
        $f64 = $b->block();
        $b->cbr('eq', self::kind($b, $h), MemoryAbi::BUF_KIND_F32, true, $f32, $f64);
        $b->at($f32);
        $v = $b->ld(self::slot($b, $h, $i, $b->k(4)), 0);
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('call', $d, [$b->op('and', $v, $b->k(0xFFFFFFFF))], 0, false, self::S2F));
        $b->ret($d);
        $b->at($f64);
        $r = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $r, [$b->ld(self::word($b, $h, $i), 0)]));
        $b->ret($r);
    }

    private function setF(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        $v = $b->fparam();
        $f32 = $b->block();
        $f64 = $b->block();
        $b->cbr('eq', self::kind($b, $h), MemoryAbi::BUF_KIND_F32, true, $f32, $f64);
        $b->at($f32);
        self::stNarrow($b, self::slot($b, $h, $i, $b->k(4)), $b->call(self::F2S, [$v]), 4);
        $b->ret();
        $b->at($f64);
        $bits = $b->f->newVreg();
        $b->emit(new LirOp('fbits', $bits, [$v]));
        $b->st($bits, self::word($b, $h, $i), 0);
        $b->ret();
    }

    private function getC(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        $v = $b->ld(self::word($b, $h, $i), 0);
        $b->call(CellRuntime::RETAIN, [$v], false);
        $b->ret($v);
    }

    private function setC(LirBuilder $b): void
    {
        $h = $b->param();
        $i = $b->param();
        $v = $b->param();
        $b->call(CellRuntime::RETAIN, [$v], false);
        $p = self::word($b, $h, $i);
        $old = $b->ld($p, 0);
        $b->st($v, $p, 0);
        $b->call(CellRuntime::DROP, [$old], false);
        $b->ret();
    }

    private function clone(LirBuilder $b): void
    {
        $h = $b->param();
        $z = $b->block();
        $go = $b->block();
        $b->cbr('eq', $h, 0, true, $z, $go);
        $b->at($z);
        $b->ret($b->k(0));
        $b->at($go);
        $len = $b->ld($h, MemoryAbi::BUF_LEN_OFFSET);
        $k = self::kind($b, $h);
        $n = $b->call(self::ALLOC, [$k, $len]);
        $b->call('memcpy', [$b->addi($n, self::D), $b->addi($h, self::D), $b->call(self::BYTES, [$k, $len])], false);
        $cell = $b->block();
        $done = $b->block();
        $b->cbr('eq', $k, MemoryAbi::BUF_KIND_CELL, true, $cell, $done);
        $b->at($cell);
        $i = $b->k(0);
        $test = $b->block();
        $body = $b->block();
        $b->br($test);
        $b->at($test);
        $b->cbr('lt', $i, $len, false, $body, $done);
        $b->at($body);
        $b->call(CellRuntime::RETAIN, [$b->ld(self::word($b, $n, $i), 0)], false);
        $b->addi($i, 1, $i);
        $b->br($test);
        $b->at($done);
        $b->ret($n);
    }

    /** {@see F2S}: IEEE-754 binary64 → binary32, round to nearest even (overflow → ±INF, NaN → the quiet NaN). */
    private function f2s(LirBuilder $b): void
    {
        $x = $b->fparam();
        $bits = $b->f->newVreg();
        $b->emit(new LirOp('fbits', $bits, [$x]));
        $sign = self::lsl($b, self::lsr($b, $bits, 63), 31);
        $exp = $b->op('and', self::lsr($b, $bits, 52), $b->k(0x7FF));
        $man = $b->op('and', $bits, $b->k((1 << 52) - 1));
        $r = $b->f->newVreg();
        $special = $b->block();
        $n1 = $b->block();
        $zero = $b->block();
        $n2 = $b->block();
        $done = $b->block();
        $b->cbr('eq', $exp, 0x7FF, true, $special, $n1);
        $b->at($special);
        $nan = $b->block();
        $inf = $b->block();
        $b->cbr('ne', $man, 0, true, $nan, $inf);
        $b->at($nan);
        $b->mov($r, $b->k(0x7FC00000));
        $b->br($done);
        $b->at($inf);
        $b->mov($r, $b->op('orr', $sign, $b->k(0x7F800000)));
        $b->ret($r);
        $b->at($n1);
        // a double subnormal or zero is below binary32's smallest subnormal: ±0
        $b->cbr('eq', $exp, 0, true, $zero, $n2);
        $b->at($zero);
        $b->ret($sign);
        $b->at($n2);
        $e = $b->addi($exp, -1023);
        $m = $b->op('orr', $man, $b->k(1 << 52));
        $shift = $b->f->newVreg();
        $b->mov($shift, $b->k(29));
        $sub = $b->block();
        $rnd = $b->block();
        $b->cbr('lt', $e, $b->k(-126), false, $sub, $rnd);
        $b->at($sub);
        $b->mov($shift, $b->op('sub', $b->k(29 - 126), $e));
        $tiny = $b->block();
        $b->cbr('gt', $shift, 53, true, $tiny, $rnd);
        $b->at($tiny);
        $b->ret($sign);
        $b->at($rnd);
        $q = $b->f->newVreg();
        $b->mov($q, self::shv($b, 'shr', $m, $shift));
        $half = self::shv($b, 'shl', $b->k(1), $b->addi($shift, -1));
        $rem = $b->op('and', $m, $b->addi(self::shv($b, 'shl', $b->k(1), $shift), -1));
        $up = $b->block();
        $tie = $b->block();
        $tie2 = $b->block();
        $packed = $b->block();
        $b->cbr('hi', $rem, $half, false, $up, $tie);
        $b->at($tie);
        $b->cbr('eq', $rem, $half, false, $tie2, $packed);
        $b->at($tie2);
        $b->cbr('ne', $b->op('and', $q, $b->k(1)), 0, true, $up, $packed);
        $b->at($up);
        $b->addi($q, 1, $q);
        $b->br($packed);
        $b->at($packed);
        $isSub = $b->block();
        $isNorm = $b->block();
        $b->cbr('lt', $e, $b->k(-126), false, $isSub, $isNorm);
        $b->at($isSub);
        // a rounded-up subnormal reaching 1 << 23 is the smallest normal: the same bits
        $b->ret($b->op('orr', $sign, $q));
        $b->at($isNorm);
        $ee = $b->f->newVreg();
        $b->mov($ee, $e);
        $carry = $b->block();
        $pack = $b->block();
        $b->cbr('eq', $q, $b->k(1 << 24), false, $carry, $pack);
        $b->at($carry);
        $b->mov($q, self::lsr($b, $q, 1));
        $b->addi($ee, 1, $ee);
        $b->br($pack);
        $b->at($pack);
        $ovf = $b->block();
        $fin = $b->block();
        $b->cbr('gt', $ee, 127, true, $ovf, $fin);
        $b->at($ovf);
        $b->ret($b->op('orr', $sign, $b->k(0x7F800000)));
        $b->at($fin);
        $b->ret($b->op('orr', $sign, $b->op('orr', self::lsl($b, $b->addi($ee, 127), 23), $b->op('and', $q, $b->k(0x7FFFFF)))));
        $b->at($done);
        $b->ret($r);
    }

    /** {@see S2F}: binary32 image → double (exact). */
    private function s2f(LirBuilder $b): void
    {
        $s = $b->param();
        $sign = self::lsl($b, self::lsr($b, $s, 31), 63);
        $exp = $b->op('and', self::lsr($b, $s, 23), $b->k(0xFF));
        $man = $b->op('and', $s, $b->k(0x7FFFFF));
        $special = $b->block();
        $n1 = $b->block();
        $sub = $b->block();
        $norm = $b->block();
        $b->cbr('eq', $exp, 0xFF, true, $special, $n1);
        $b->at($special);
        $r = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $r, [$b->op('orr', $sign, $b->op('orr', $b->k(0x7FF << 52), self::lsl($b, $man, 29)))]));
        $b->ret($r);
        $b->at($n1);
        $b->cbr('eq', $exp, 0, true, $sub, $norm);
        $b->at($sub);
        // man × 2^-149, exact in a double
        $mf = $b->f->newFvreg();
        $b->emit(new LirOp('i2f', $mf, [$man]));
        $scale = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $scale, [], (1023 - 149) << 52));
        $v = $b->f->newFvreg();
        $b->emit(new LirOp('fmul', $v, [$mf, $scale]));
        $neg = $b->block();
        $pos = $b->block();
        $b->cbr('ne', $sign, 0, true, $neg, $pos);
        $b->at($neg);
        $nv = $b->f->newFvreg();
        $b->emit(new LirOp('fneg', $nv, [$v]));
        $b->ret($nv);
        $b->at($pos);
        $b->ret($v);
        $b->at($norm);
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $d, [$b->op('orr', $sign, $b->op('orr', self::lsl($b, $b->addi($exp, 1023 - 127), 52), self::lsl($b, $man, 29)))]));
        $b->ret($d);
    }
}
