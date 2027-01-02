<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The native json_encode walker, generated as LIR next to {@see Runtime} (stdlib.md §46): the `__mc_json_walk` builtin
 * encodes an ARRAY and everything under it by tag / element hint, appending into one string buffer `s` that every
 * helper takes and hands back (it moves when it grows; its length lives in its header). It writes ints, bools, null,
 * short-decimal floats, strings (escapes and well-formed UTF-8 included), the array structure itself (lists, objects,
 * JSON_PRETTY_PRINT, JSON_FORCE_OBJECT) and a plain object's members (its `(array)` view from `__mc_json_props`, the
 * non-public keys skipped). It calls the stdlib for the rest: `__mc_json_escape` under a JSON_HEX_* flag or on malformed
 * UTF-8, `__mc_json_float` for any other float, `__mc_json_props` for what an object encodes as (a JsonSerializable's
 * result, `Ds\JsonNumber`), `__mc_json_enc` for a big int or a container at depth 32 (where the stdlib's recursion check
 * starts) — so php's answers and error codes are the stdlib's.
 * The walk does not start (an empty string back: the stdlib walks) under JSON_NUMERIC_CHECK, JSON_PARTIAL_OUTPUT_ON_ERROR
 * or a depth limit <= 64, the cases where the stdlib's recursion / depth bookkeeping can change the answer.
 */
final class JsonRuntime
{
    /** `walk(c, flags, maxDepth, depth)` → the JSON text of array cell `c` (fresh), or "" when the stdlib walks. */
    public const WALK = '__nrt_json_walk';
    /** `dec(json, assoc, maxDepth)` → the decoded value (an owned cell) when {@see DOK} reads 1 after it ({@see dec}). */
    public const DEC = '__nrt_json_dec';
    /** bss word: 1 when the last {@see DEC} decoded, 0 when the stdlib parser must */
    public const DOK = 'nrt_json_dok';
    /** bss word: the decoder's position after the value a helper read */
    private const DPOS = 'nrt_json_dpos';
    private const DVAL = '__nrt_json_dval';
    private const DSTR = '__nrt_json_dstr';
    private const DNUM = '__nrt_json_dnum';
    private const DARR = '__nrt_json_darr';
    private const DOBJ = '__nrt_json_dobj';
    private const DKEY = '__nrt_json_dkey';
    /** bss: {@see KEYS_N} interned object keys ({@see dkey}) */
    private const KEYS = 'nrt_json_keys';
    private const KEYS_N = 1024;
    /** `(s, c, flags, maxDepth, depth)` → s: cell `c`. */
    private const CELL = '__nrt_json_cell';
    /** `(s, a, flags, maxDepth, depth)` → s: raw array `a` (NULL = empty). */
    private const ARR = '__nrt_json_arr';
    /** `(s, w, hint, flags, maxDepth, depth)` → s: element word `w` of an array whose element hint is `hint`. */
    private const WORD = '__nrt_json_word';
    /** `(s, str, flags)` → s: `"…"`, escaped. */
    private const STR = '__nrt_json_str';
    /** `(s, v)` → s: the decimal int. */
    private const INT = '__nrt_json_int';
    /** `(s, bits, flags)` → s: the float with raw bits `bits`. */
    private const FLT = '__nrt_json_flt';
    /** `(s, str)` → s: the bytes of `str` appended. */
    private const CAT = '__nrt_json_cat';
    /** `(s, c, flags, maxDepth, depth)` → s: object cell `c` — its public properties through the walk, or the stdlib's text for it. */
    private const OBJ = '__nrt_json_obj';
    /**
     * `(s, p, flags, maxDepth, depth)` → s with `{…}` of object `p` written from its class's slots, or 0 (nothing written)
     * for a class it does not cover: a late function of the lowering ({@see viewFunction}, LowerObjects::jviewClasses).
     */
    public const VIEW = 'nrt_jview';
    /** A flags bit of the walk's own: the array at this level is an object's property view (always `{…}`). */
    private const OBJ_VIEW = 1 << 40;
    private const EMPTY = 'nrt_json_empty';
    /** `(s, c, flags, maxDepth, depth)` → s: the stdlib's `__mc_json_enc(c, …)` appended. */
    private const ENC = '__nrt_json_enc';
    /** `(s, depth)` → s: `"\n"` and 4 × depth spaces. */
    private const NL = '__nrt_json_nl';
    /** 256 bytes: 1 for a byte a JSON string copies as itself under the default flags. */
    private const TAB = 'nrt_json_tab';
    /** 256 bytes: the escape class of a byte (1 copied, 6 `\u00xx`, 0 non-ASCII, else the letter of `\x`); `_SL` under JSON_UNESCAPED_SLASHES */
    private const ETAB = 'nrt_json_etab';
    private const ETAB_SL = 'nrt_json_etab_sl';
    private const HEX = 'nrt_json_hex';

    /** where the stdlib's recursion check starts ({@see \__mc_json_track}) */
    private const TRACK_DEPTH = 32;
    private const TAGGED = MemoryAbi::CELL_TAGGED_MIN;
    private const PM = MemoryAbi::CELL_PAYLOAD_MASK;
    private const LEN = MemoryAbi::STRING_LEN_OFFSET;
    private const CAP = MemoryAbi::STRING_CAP_OFFSET;
    private const H = MemoryAbi::ARRAY_HEADER_SIZE;
    private const ESZ = MemoryAbi::ARRAY_ENTRY_SIZE;

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_json_');
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::WALK) {
            $this->walk($b);
        } elseif ($name === self::CELL) {
            $this->cell($b);
        } elseif ($name === self::ARR) {
            $this->arr($b);
        } elseif ($name === self::WORD) {
            $this->word($b);
        } elseif ($name === self::STR) {
            $this->str($b);
        } elseif ($name === self::INT) {
            $this->int($b);
        } elseif ($name === self::FLT) {
            $this->flt($b);
        } elseif ($name === self::CAT) {
            $this->cat($b);
        } elseif ($name === self::DEC) {
            $this->dec($b);
        } elseif ($name === self::DVAL) {
            $this->dval($b);
        } elseif ($name === self::DSTR) {
            $this->dstr($b);
        } elseif ($name === self::DNUM) {
            $this->dnum($b);
        } elseif ($name === self::DARR) {
            $this->darr($b);
        } elseif ($name === self::DKEY) {
            $this->dkey($b);
        } elseif ($name === self::DOBJ) {
            $this->dobj($b);
        } elseif ($name === self::OBJ) {
            $this->obj($b);
        } elseif ($name === self::ENC) {
            $this->enc($b);
        } else {
            $this->nl($b);
        }
    }

    private function walk(LirBuilder $b): void
    {
        $c = $b->param();
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        $no = $b->block();
        $go = $b->block();
        $t1 = $b->block();
        $t2 = $b->block();
        $t3 = $b->block();
        // JSON_NUMERIC_CHECK 32 | JSON_PARTIAL_OUTPUT_ON_ERROR 512
        $b->cbr('ne', $b->op('and', $flags, $b->k(544)), 0, true, $no, $t1);
        $b->at($t1);
        $b->cbr('le', $maxd, 64, true, $no, $t2);
        $b->at($t2);
        $b->cbr('ge', $depth, self::TRACK_DEPTH, true, $no, $t3);
        $b->at($t3);
        $b->cbr('eq', self::lsr($b, $c, MemoryAbi::CELL_TAG_SHIFT), $b->k((MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> 48) & 0xFFFF), false, $go, $no);
        $b->at($no);
        $this->rt->data[self::EMPTY] = Runtime::literal('');
        $b->ret($b->adr(self::EMPTY, MemoryAbi::STRING_HEADER_SIZE));
        $b->at($go);
        $s = $b->f->newVreg();
        $b->mov($s, $b->call(Runtime::ALLOC, [$b->k(240)]));
        $b->st($b->k(0), $s, self::LEN);
        $b->mov($s, $b->call(self::ARR, [$s, $b->op('and', $c, $b->k(self::PM)), $flags, $maxd, $depth]));
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->call(Runtime::RELEASE, [$s], false);
        $b->ret($b->k(0));
        $b->at($ok);
        $len = $b->ld($s, self::LEN);
        $b->stb($b->k(0), $b->op('add', $s, $len));
        StrHdr::mutated($b, $s);
        $b->ret($s);
    }

    private function cell(LirBuilder $b): void
    {
        $s = $b->param();
        $c = $b->f->newVreg();
        $b->mov($c, $b->param());
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        if (Program::$refCells) {
            // an element bound by reference: what it refers to ({@see StdRuntime::elemCell})
            $ref = $b->block();
            $plain = $b->block();
            RefRuntime::isRef($b, $c, $ref, $plain);
            $b->at($ref);
            $b->mov($c, RefRuntime::load($b, RefRuntime::boxOf($b, $c)));
            $b->at($plain);
        }
        $tagged = $b->block();
        $flt = $b->block();
        $b->cbr('hi', $c, $b->k(self::TAGGED), false, $tagged, $flt);
        $b->at($flt);
        $b->ret($b->call(self::FLT, [$s, CellRuntime::floatBits($b, $c), $flags]));
        $b->at($tagged);
        $tag = self::andk($b, self::lsr($b, $c, MemoryAbi::CELL_TAG_SHIFT), MemoryAbi::CELL_TAG_MASK);
        $arms = [
            MemoryAbi::CELL_TAG_INT => function () use ($b, $s, $c): int {
                $v = $b->f->newVreg();
                $b->emit(new LirOp('lsli', $v, [$c], 16));
                $b->emit(new LirOp('asri', $v, [$v], 16));
                return $b->call(self::INT, [$s, $v]);
            },
            MemoryAbi::CELL_TAG_BOOL => function () use ($b, $s, $c): int {
                $t = $b->block();
                $f = $b->block();
                $b->cbr('ne', self::andk($b, $c, 1), 0, true, $t, $f);
                $b->at($t);
                $b->ret($this->lit($b, $s, 'true'));
                $b->at($f);
                return $this->lit($b, $s, 'false');
            },
            MemoryAbi::CELL_TAG_NULL => fn(): int => $this->lit($b, $s, 'null'),
            MemoryAbi::CELL_TAG_PTR => fn(): int => $b->call(self::STR, [$s, $b->op('and', $c, $b->k(self::PM)), $flags, $b->k(0)]),
            MemoryAbi::CELL_TAG_OBJ => fn(): int => $b->call(self::OBJ, [$s, $c, $flags, $maxd, $depth]),
            MemoryAbi::CELL_TAG_ARRAY => fn(): int => $b->call(self::ARR, [$s, $b->op('and', $c, $b->k(self::PM)), $flags, $maxd, $depth]),
        ];
        foreach ($arms as $t => $arm) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $tag, $t, true, $y, $n);
            $b->at($y);
            $b->ret($arm());
            $b->at($n);
        }
        $b->ret($b->call(self::ENC, [$s, $c, $flags, $maxd, $depth]));
    }

    private function word(LirBuilder $b): void
    {
        $s = $b->param();
        $w = $b->param();
        $hint = $b->param();
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        $nul = $b->block();
        $arms = [
            MemoryAbi::ARRAY_ELEM_HINT_CELL => fn(): int => $b->call(self::CELL, [$s, $w, $flags, $maxd, $depth]),
            MemoryAbi::ARRAY_ELEM_HINT_STR => function () use ($b, $s, $w, $flags, $nul): int {
                // a `?string` element holding null: the null pointer or the null-string sentinel
                $some = $b->block();
                $str = $b->block();
                $b->cbr('eq', $w, 0, true, $nul, $some);
                $b->at($some);
                $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
                $b->cbr('eq', $w, $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE), false, $nul, $str);
                $b->at($str);
                return $b->call(self::STR, [$s, $w, $flags, $b->k(0)]);
            },
            MemoryAbi::ARRAY_ELEM_HINT_ARR => fn(): int => $b->call(self::ARR, [$s, $w, $flags, $maxd, $depth]),
            MemoryAbi::ARRAY_ELEM_HINT_OBJ => function () use ($b, $s, $w, $flags, $maxd, $depth, $nul): int {
                $obj = $b->block();
                $b->cbr('eq', $w, 0, true, $nul, $obj);
                $b->at($obj);
                $c = $b->op('orr', $w, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ)));
                return $b->call(self::OBJ, [$s, $c, $flags, $maxd, $depth]);
            },
            MemoryAbi::ARRAY_ELEM_HINT_BOOL => function () use ($b, $s, $w): int {
                $t = $b->block();
                $f = $b->block();
                $b->cbr('ne', $w, 0, true, $t, $f);
                $b->at($t);
                $b->ret($this->lit($b, $s, 'true'));
                $b->at($f);
                return $this->lit($b, $s, 'false');
            },
            MemoryAbi::ARRAY_ELEM_HINT_FLOAT => fn(): int => $b->call(self::FLT, [$s, $w, $flags]),
        ];
        foreach ($arms as $h => $arm) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $hint, $h, true, $y, $n);
            $b->at($y);
            $b->ret($arm());
            $b->at($n);
        }
        // ARRAY_ELEM_HINT_INT and the hint-less buffer: raw ints ({@see StdRuntime::elemCell})
        $b->ret($b->call(self::INT, [$s, $w]));
        $b->at($nul);
        $b->ret($this->lit($b, $s, 'null'));
    }

    /**
     * `[…]` / `{…}`: a list when the buffer is packed or its keys are 0..n-1 in order (php's array_is_list) and
     * JSON_FORCE_OBJECT is off; past depth 32 the stdlib takes the whole container (its recursion check).
     */
    private function arr(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $a = $b->param();
        $fl0 = $b->param();
        $flags = self::andk($b, $fl0, ~self::OBJ_VIEW);
        $maxd = $b->param();
        $depth = $b->param();
        $deep = $b->block();
        $go = $b->block();
        $b->cbr('ge', $depth, self::TRACK_DEPTH, true, $deep, $go);
        $b->at($deep);
        $b->ret($b->call(self::ENC, [$s, $b->op('orr', $a, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))), $flags, $maxd, $depth]));
        $b->at($go);
        $len = $b->call(ArrayRuntime::LIVE_LEN, [$a]);
        $obj = $b->f->newVreg();
        $b->mov($obj, self::andk($b, $fl0, 16 | self::OBJ_VIEW));     // JSON_FORCE_OBJECT, or an object's view
        $hashed = $b->k(0);
        $empty = $b->block();
        $some = $b->block();
        $b->cbr('eq', $len, 0, true, $empty, $some);
        $b->at($empty);
        $eo = $b->block();
        $el = $b->block();
        $b->cbr('ne', $obj, 0, true, $eo, $el);
        $b->at($eo);
        $b->ret($this->lit($b, $s, '{}'));
        $b->at($el);
        $b->ret($this->lit($b, $s, '[]'));
        $b->at($some);
        $b->mov($hashed, self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_FLAG_HASHED));
        $hint = self::andk($b, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), MemoryAbi::ARRAY_ELEM_HINT_MASK);
        // array_is_list over a hashed buffer: every key an int equal to its position
        $scan = $b->block();
        $open = $b->block();
        $b->cbr('ne', $hashed, 0, true, $scan, $open);
        $b->at($scan);
        $i = $b->k(0);
        $e = $b->f->newVreg();
        $b->mov($e, $b->addi($a, self::H));
        $loop = $b->block();
        $body = $b->block();
        $notList = $b->block();
        $next = $b->block();
        $chk = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $len, false, $open, $body);
        $b->at($body);
        $b->cbr('ne', $b->ld($e, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET), MemoryAbi::ARRAY_KIND_INT, true, $notList, $chk);
        $b->at($chk);
        $b->cbr('ne', $b->ld($e, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET), $i, false, $notList, $next);
        $b->at($next);
        $b->addi($i, 1, $i);
        $b->addi($e, self::ESZ, $e);
        $b->br($loop);
        $b->at($notList);
        $b->mov($obj, $b->k(1));
        $b->br($open);
        $b->at($open);
        $pretty = self::andk($b, $flags, 128);         // JSON_PRETTY_PRINT
        $d1 = $b->addi($depth, 1);
        $oo = $b->block();
        $ol = $b->block();
        $loop2 = $b->block();
        $b->cbr('ne', $obj, 0, true, $oo, $ol);
        $b->at($oo);
        $b->mov($s, $this->lit($b, $s, '{'));
        $b->br($loop2);
        $b->at($ol);
        $b->mov($s, $this->lit($b, $s, '['));
        $b->br($loop2);
        $b->at($loop2);
        $j = $b->k(0);
        $p = $b->f->newVreg();
        $b->mov($p, $b->addi($a, self::H));
        $esz = $b->f->newVreg();
        $b->mov($esz, $b->k(8));
        $first = $b->k(1);
        $view = self::andk($b, $fl0, self::OBJ_VIEW);
        $step = $b->block();
        $hs = $b->block();
        $head = $b->block();
        $b->cbr('ne', $hashed, 0, true, $hs, $head);
        $b->at($hs);
        $b->mov($esz, $b->k(self::ESZ));
        $b->br($head);
        $b->at($head);
        $done = $b->block();
        $elem = $b->block();
        $b->cbr('ge', $j, $len, false, $done, $elem);
        $b->at($elem);
        // an object's view skips its non-public members (a key starting with NUL: `"\0*\0p"`, `"\0C\0p"`)
        $visible = $b->block();
        $v1 = $b->block();
        $v2 = $b->block();
        $v3 = $b->block();
        $v0 = $b->block();
        $b->cbr('eq', $view, 0, true, $visible, $v0);
        $b->at($v0);
        $b->cbr('eq', $hashed, 0, true, $visible, $v1);
        $b->at($v1);
        $b->cbr('eq', $b->ld($p, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET), MemoryAbi::ARRAY_KIND_STRING, true, $v2, $visible);
        $b->at($v2);
        $kp = $b->ld($p, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET);
        $b->cbr('eq', $b->ld($kp, self::LEN), 0, true, $visible, $v3);
        $b->at($v3);
        $b->cbr('eq', $b->ldb($kp), 0, true, $step, $visible);
        $b->at($visible);
        $sep = $b->block();
        $nl = $b->block();
        $b->cbr('ne', $first, 0, true, $nl, $sep);
        $b->at($sep);
        $b->mov($s, $this->lit($b, $s, ','));
        $b->at($nl);
        $b->mov($first, $b->k(0));
        $ind = $b->block();
        $key = $b->block();
        $b->cbr('ne', $pretty, 0, true, $ind, $key);
        $b->at($ind);
        $b->mov($s, $b->call(self::NL, [$s, $d1]));
        $b->at($key);
        $val = $b->block();
        $kk = $b->block();
        $b->cbr('eq', $obj, 0, true, $val, $kk);
        $b->at($kk);
        $ik = $b->f->newVreg();
        $b->mov($ik, $j);
        $kstr = $b->block();
        $kint = $b->block();
        $colon = $b->block();
        $khs = $b->block();
        $b->cbr('ne', $hashed, 0, true, $khs, $kint);
        $b->at($khs);
        $b->mov($ik, $b->ld($p, MemoryAbi::ARRAY_ENTRY_KEY_OFFSET));
        $b->cbr('eq', $b->ld($p, MemoryAbi::ARRAY_ENTRY_KIND_OFFSET), MemoryAbi::ARRAY_KIND_STRING, true, $kstr, $kint);
        $b->at($kstr);
        $b->mov($s, $b->call(self::STR, [$s, $ik, $flags, $b->k(1)]));
        $b->br($colon);
        $b->at($kint);
        $b->mov($s, $this->lit($b, $s, '"'));
        $b->mov($s, $b->call(self::INT, [$s, $ik]));
        $b->mov($s, $this->lit($b, $s, '"'));
        $b->at($colon);
        $cp = $b->block();
        $cc = $b->block();
        $b->cbr('ne', $pretty, 0, true, $cp, $cc);
        $b->at($cp);
        $b->mov($s, $this->lit($b, $s, ': '));
        $b->br($val);
        $b->at($cc);
        $b->mov($s, $this->lit($b, $s, ':'));
        $b->at($val);
        $voff = $b->f->newVreg();
        $b->mov($voff, $p);
        $vh = $b->block();
        $vget = $b->block();
        $b->cbr('ne', $hashed, 0, true, $vh, $vget);
        $b->at($vh);
        $b->addi($p, MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET, $voff);
        $b->at($vget);
        $b->mov($s, $b->call(self::WORD, [$s, $b->ld($voff, 0), $hint, $flags, $maxd, $d1]));
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->ret($s);
        $b->at($ok);
        $b->br($step);
        $b->at($step);
        $b->addi($j, 1, $j);
        $b->op('add', $p, $esz, $p);
        $b->br($head);
        $b->at($done);
        $cl = $b->block();
        $close = $b->block();
        $cl0 = $b->block();
        // (a view with no visible member is `{}`, without the pretty newline)
        $b->cbr('ne', $first, 0, true, $close, $cl0);
        $b->at($cl0);
        $b->cbr('ne', $pretty, 0, true, $cl, $close);
        $b->at($cl);
        $b->mov($s, $b->call(self::NL, [$s, $depth]));
        $b->at($close);
        $co = $b->block();
        $cl2 = $b->block();
        $b->cbr('ne', $obj, 0, true, $co, $cl2);
        $b->at($co);
        $b->ret($this->lit($b, $s, '}'));
        $b->at($cl2);
        $b->ret($this->lit($b, $s, ']'));
    }

    /** `"…"`: the bytes copied while each is one the default flags keep (none of the JSON_HEX_* flags set); else the stdlib's escaper. */
    private function str(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $str = $b->param();
        $flags = $b->param();
        $isKey = $b->param();
        $n = $b->ld($str, self::LEN);
        $slow = $b->block();
        $fast = $b->block();
        $b->cbr('ne', self::andk($b, $flags, 15), 0, true, $slow, $fast);
        $b->at($fast);
        $len = $this->room($b, $s, $b->addi($n, 2));
        $d = $b->op('add', $s, $len);
        $b->stb($b->k(0x22), $d);
        if (!isset($this->rt->data[self::TAB])) {
            $t = '';
            for ($o = 0; $o < 256; $o++) {
                $t .= \chr($o >= 0x20 && $o < 0x7F && $o !== 0x22 && $o !== 0x2F && $o !== 0x5C ? 1 : 0);
            }
            $this->rt->data[self::TAB] = $t;
        }
        $tab = $b->adr(self::TAB);
        $q = $b->addi($d, 1);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $put = $b->block();
        $end = $b->block();
        // eight bytes per trip while they all copy as themselves (SWAR: none < 0x20, none >= 0x7F, no `"` `/` `\`);
        // a word that may hold one (a false positive included) goes to the byte loop
        $ones = $b->k(0x0101010101010101);
        $highs = $b->k(-0x7F7F7F7F7F7F7F80);
        $wl = $b->block();
        $wb = $b->block();
        $wput = $b->block();
        $b->br($wl);
        $b->at($wl);
        $b->cbr('gt', $b->addi($i, 8), $n, false, $loop, $wb);
        $b->at($wb);
        $x = $b->ld($b->op('add', $str, $i), 0);
        $nx = $b->f->newVreg();
        $b->emit(new LirOp('bnot', $nx, [$x]));
        $lo = $b->op('and', $b->op('sub', $x, $b->k(0x2020202020202020)), $nx);
        $hi = $b->op('orr', $b->op('add', $x, $ones), $x);
        $bad = $b->op('orr', $lo, $hi);
        foreach ([0x22, 0x2F, 0x5C] as $ch) {
            $y = $b->op('eor', $x, $b->k($ch * 0x0101010101010101));
            $ny = $b->f->newVreg();
            $b->emit(new LirOp('bnot', $ny, [$y]));
            $bad = $b->op('orr', $bad, $b->op('and', $b->op('sub', $y, $ones), $ny));
        }
        $b->cbr('ne', $b->op('and', $bad, $highs), 0, true, $loop, $wput);
        $b->at($wput);
        $b->st($x, $b->op('add', $q, $i), 0);
        $b->addi($i, 8, $i);
        $b->br($wl);
        $b->at($loop);
        $b->cbr('ge', $i, $n, false, $end, $body);
        $b->at($body);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$str, $i]));
        $k = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $k, [$tab, $c]));
        $esc = $b->block();
        $b->cbr('eq', $k, 0, true, $esc, $put);
        $b->at($put);
        $b->emit(new LirOp('stb', -1, [$c, $q, $i]));
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($end);
        $b->stb($b->k(0x22), $b->op('add', $q, $n));
        $b->st($b->op('add', $len, $b->addi($n, 2)), $s, self::LEN);
        $b->ret($s);
        $b->at($esc);
        $this->escape($b, $s, $str, $n, $flags, $slow);
        $b->at($slow);
        // nothing committed: the escaper's text replaces what the fast loop copied
        $r = $b->call(Lower::symbol('__mc_json_escape'), [$str, $flags]);
        $bad = $b->block();
        $chk = $b->block();
        $good = $b->block();
        $b->cbr('ne', $b->ld($r, self::LEN), 1, true, $good, $chk);
        $b->at($chk);
        $b->cbr('eq', $b->ldb($r), 0, true, $bad, $good);
        $b->at($bad);
        // malformed UTF-8 (JSON_ERROR_UTF8 set): null in its place, `""` for a key (`__mc_json_put_str`, `__mc_json_obj`)
        $b->call(Runtime::RELEASE, [$r], false);
        $kq = $b->block();
        $vn = $b->block();
        $b->cbr('ne', $isKey, 0, true, $kq, $vn);
        $b->at($kq);
        $b->ret($this->lit($b, $s, '""'));
        $b->at($vn);
        $b->ret($this->lit($b, $s, 'null'));
        $b->at($good);
        $rl = $b->ld($r, self::LEN);
        $l2 = $this->room($b, $s, $b->addi($rl, 2));
        $d2 = $b->op('add', $s, $l2);
        $b->stb($b->k(0x22), $d2);
        $b->call('memcpy', [$b->addi($d2, 1), $r, $rl], false);
        $b->stb($b->k(0x22), $b->op('add', $b->addi($d2, 1), $rl));
        $b->st($b->op('add', $l2, $b->addi($rl, 2)), $s, self::LEN);
        $b->call(Runtime::RELEASE, [$r], false);
        $b->ret($s);
    }

    /**
     * `"…"` of `$str` (`$n` bytes) escaped in one pass, php's rules under the flags the walker keeps (no JSON_HEX_*):
     * `\x` short forms, `\u00xx` for another control, a well-formed UTF-8 sequence as `\uXXXX` (a surrogate pair past the
     * BMP) or, under JSON_UNESCAPED_UNICODE, as itself (U+2028 / U+2029 escaped unless JSON_UNESCAPED_LINE_TERMINATORS);
     * JSON_UNESCAPED_SLASHES keeps `/`. Room for 6 bytes per input byte (the widest form); nothing is committed before
     * the end, so malformed UTF-8 goes to `$slow` (the stdlib's escaper: its error, IGNORE and SUBSTITUTE).
     */
    private function escape(LirBuilder $b, int $s, int $str, int $n, int $flags, LirBlock $slow): void
    {
        foreach ([self::ETAB => 0, self::ETAB_SL => 64, self::ETAB . 'u' => 256, self::ETAB_SL . 'u' => 320] as $sym => $fl) {
            if (!isset($this->rt->data[$sym])) {
                $t = '';
                for ($o = 0; $o < 256; $o++) {
                    $k = $o >= 0x80 ? 0 : ($o < 0x20 ? 6 : 1);
                    $k = [0x0a => 0x6e, 0x09 => 0x74, 0x0d => 0x72, 0x08 => 0x62, 0x0c => 0x66, 0x22 => 0x22, 0x5c => 0x5c][$o] ?? $k;
                    if ($o === 0x2f && ($fl & 64) === 0) {
                        $k = 0x2f;
                    }
                    if ($o >= 0x80 && $o !== 0xE2 && $fl >= 256) {
                        // JSON_UNESCAPED_UNICODE over valid UTF-8: the bytes go out as they are (U+2028 / U+2029 start with E2)
                        $k = 1;
                    }
                    $t .= \chr($k);
                }
                $this->rt->data[$sym] = $t;
            }
        }
        $this->rt->data[self::HEX] = '0123456789abcdef';
        $tab = $b->f->newVreg();
        $b->mov($tab, $b->adr(self::ETAB));
        $sl = $b->block();
        $go = $b->block();
        $b->cbr('ne', self::andk($b, $flags, 64), 0, true, $sl, $go);
        $b->at($sl);
        $b->mov($tab, $b->adr(self::ETAB_SL));
        $b->at($go);
        $hex = $b->adr(self::HEX);
        $raw = self::andk($b, $flags, 256);
        $known = $b->block();
        $knownSl = $b->block();
        $knownNo = $b->block();
        $size = $b->block();
        $b->cbr('eq', $raw, 0, true, $size, $known);
        $b->at($known);
        $valid = $b->block();
        $b->cbr('lt', StrHdr::word($b, $str), 0, true, $valid, $size);
        $b->at($valid);
        $b->cbr('ne', self::andk($b, $flags, 64), 0, true, $knownSl, $knownNo);
        $b->at($knownSl);
        $b->mov($tab, $b->adr(self::ETAB_SL . 'u'));
        $b->br($size);
        $b->at($knownNo);
        $b->mov($tab, $b->adr(self::ETAB . 'u'));
        $b->br($size);
        $b->at($size);
        $lt = self::andk($b, $flags, 2048);
        $w6 = $b->f->newVreg();
        $b->emit(new LirOp('mul', $w6, [$n, $b->k(6)]));
        $len = $this->room($b, $s, $b->addi($w6, 2));
        $d = $b->op('add', $s, $len);
        $b->stb($b->k(0x22), $d);
        $j = $b->f->newVreg();
        $b->mov($j, $b->addi($d, 1));
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $end = $b->block();
        $copy = $b->block();
        $notCopy = $b->block();
        $ctl = $b->block();
        $notCtl = $b->block();
        $short = $b->block();
        $utf = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $n, false, $end, $body);
        $b->at($body);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$str, $i]));
        $k = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $k, [$tab, $c]));
        $b->cbr('eq', $k, 1, true, $copy, $notCopy);
        $b->at($copy);
        $b->stb($c, $j);
        $b->addi($j, 1, $j);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($notCopy);
        $b->cbr('eq', $k, 6, true, $ctl, $notCtl);
        $b->at($ctl);
        $this->u4($b, $j, $c, $hex);
        $b->addi($j, 6, $j);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($notCtl);
        $b->cbr('eq', $k, 0, true, $utf, $short);
        $b->at($short);
        $b->stb($b->k(0x5c), $j);
        $b->stb($k, $b->addi($j, 1));
        $b->addi($j, 2, $j);
        $b->addi($i, 1, $i);
        $b->br($loop);
        // a well-formed UTF-8 sequence (`__mc_json_utf8`'s fast path); anything else is the stdlib's
        $b->at($utf);
        $avail = $b->op('sub', $n, $i);
        $cp = $b->f->newVreg();
        $sl2 = $b->f->newVreg();
        $have = $b->block();
        $c2 = $b->block();
        $b2ok = $b->block();
        $three = $b->block();
        $two = $b->block();
        $c3 = $b->block();
        $b3ok = $b->block();
        $four = $b->block();
        $c4 = $b->block();
        $b4ok = $b->block();
        $chk3 = $b->block();
        $chk3b = $b->block();
        $chk4 = $b->block();
        $chk4b = $b->block();
        $emit = $b->block();
        $b->cbr('lo', $c, $b->k(0xC2), false, $slow, $have);
        $b->at($have);
        $b->cbr('lt', $avail, 2, true, $slow, $c2);
        $b->at($c2);
        $x1 = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $x1, [$b->addi($str, 1), $i]));
        $b->cbr('ne', self::andk($b, $x1, 0xC0), 0x80, true, $slow, $b2ok);
        $b->at($b2ok);
        $b->cbr('lo', $c, $b->k(0xE0), false, $two, $three);
        $b->at($two);
        $b->mov($cp, $b->op('orr', self::shl($b, self::andk($b, $c, 0x1F), 6), self::andk($b, $x1, 0x3F)));
        $b->mov($sl2, $b->k(2));
        $b->br($emit);
        $b->at($three);
        $b->cbr('lt', $avail, 3, true, $slow, $c3);
        $b->at($c3);
        $x2 = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $x2, [$b->addi($str, 2), $i]));
        $b->cbr('ne', self::andk($b, $x2, 0xC0), 0x80, true, $slow, $b3ok);
        $b->at($b3ok);
        $b->cbr('hs', $c, $b->k(0xF0), false, $four, $chk3);
        $b->at($chk3);
        $b->mov($cp, $b->op('orr', $b->op('orr', self::shl($b, self::andk($b, $c, 0x0F), 12), self::shl($b, self::andk($b, $x1, 0x3F), 6)), self::andk($b, $x2, 0x3F)));
        $b->mov($sl2, $b->k(3));
        // overlong or a surrogate: malformed
        $b->cbr('lt', $cp, 0x800, true, $slow, $chk3b);
        $b->at($chk3b);
        $sur = $b->block();
        $b->cbr('lt', $cp, $b->k(0xD800), false, $emit, $sur);
        $b->at($sur);
        $b->cbr('gt', $cp, $b->k(0xDFFF), false, $emit, $slow);
        $b->at($four);
        $b->cbr('hs', $c, $b->k(0xF5), false, $slow, $c4);
        $b->at($c4);
        $b->cbr('lt', $avail, 4, true, $slow, $chk4);
        $b->at($chk4);
        $x3 = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $x3, [$b->addi($str, 3), $i]));
        $b->cbr('ne', self::andk($b, $x3, 0xC0), 0x80, true, $slow, $b4ok);
        $b->at($b4ok);
        $b->mov($cp, $b->op('orr', $b->op('orr', self::shl($b, self::andk($b, $c, 0x07), 18), self::shl($b, self::andk($b, $x1, 0x3F), 12)),
            $b->op('orr', self::shl($b, self::andk($b, $x2, 0x3F), 6), self::andk($b, $x3, 0x3F))));
        $b->mov($sl2, $b->k(4));
        $b->cbr('lt', $cp, $b->k(0x10000), false, $slow, $chk4b);
        $b->at($chk4b);
        $b->cbr('gt', $cp, $b->k(0x10FFFF), false, $slow, $emit);
        $b->at($emit);
        $asU = $b->block();
        $rawOk = $b->block();
        $rawLt = $b->block();
        $rawCopy = $b->block();
        $b->cbr('eq', $raw, 0, true, $asU, $rawOk);
        $b->at($rawOk);
        $b->cbr('ne', $lt, 0, true, $rawCopy, $rawLt);
        $b->at($rawLt);
        $lt2 = $b->block();
        $b->cbr('lt', $cp, $b->k(0x2028), false, $rawCopy, $lt2);
        $b->at($lt2);
        $b->cbr('gt', $cp, $b->k(0x2029), false, $rawCopy, $asU);
        $b->at($rawCopy);
        $b->call('memcpy', [$j, $b->op('add', $str, $i), $sl2], false);
        $b->op('add', $j, $sl2, $j);
        $b->op('add', $i, $sl2, $i);
        $b->br($loop);
        $b->at($asU);
        $pair = $b->block();
        $bmp = $b->block();
        $b->cbr('gt', $cp, $b->k(0xFFFF), false, $pair, $bmp);
        $b->at($pair);
        $u = $b->addi($cp, -0x10000);
        $this->u4($b, $j, $b->addi(self::lsr($b, $u, 10), 0xD800), $hex);
        $this->u4($b, $b->addi($j, 6), $b->addi(self::andk($b, $u, 0x3FF), 0xDC00), $hex);
        $b->addi($j, 12, $j);
        $b->op('add', $i, $sl2, $i);
        $b->br($loop);
        $b->at($bmp);
        $this->u4($b, $j, $cp, $hex);
        $b->addi($j, 6, $j);
        $b->op('add', $i, $sl2, $i);
        $b->br($loop);
        $b->at($end);
        $b->stb($b->k(0x22), $j);
        $b->st($b->op('add', $len, $b->addi($b->op('sub', $j, $d), 1)), $s, self::LEN);
        $b->ret($s);
    }

    /** `\uXXXX` (lowercase hex) of `$v` (< 0x10000) at `$at`. */
    private function u4(LirBuilder $b, int $at, int $v, int $hex): void
    {
        $b->stb($b->k(0x5c), $at);
        $b->stb($b->k(0x75), $b->addi($at, 1));
        for ($h = 0; $h < 4; $h++) {
            $nib = self::andk($b, self::lsr($b, $v, 12 - 4 * $h), 15);
            $x = $b->f->newVreg();
            $b->emit(new LirOp('ldb', $x, [$hex, $nib]));
            $b->stb($x, $b->addi($at, 2 + $h));
        }
    }

    private static function shl(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$v], $k));
        return $d;
    }

    private function int(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $v = $b->param();
        $len = $this->room($b, $s, $b->k(20));
        $min = $b->block();
        $go = $b->block();
        $b->cbr('eq', $v, $b->k(\PHP_INT_MIN), false, $min, $go);
        $b->at($min);
        $b->call(Runtime::PUT_INT, [$b->op('add', $s, $len), $v, $b->k(20)], false);
        $b->st($b->addi($len, 20), $s, self::LEN);
        $b->ret($s);
        $b->at($go);
        $neg = $b->k(0);
        $n = $b->f->newVreg();
        $b->mov($n, $v);
        $isNeg = $b->block();
        $pos = $b->block();
        $b->cbr('lt', $v, 0, true, $isNeg, $pos);
        $b->at($isNeg);
        $b->mov($neg, $b->k(1));
        $b->op('sub', $b->k(0), $v, $n);
        $b->at($pos);
        $total = $b->op('add', FloatRuntime::digitCount($b, $n), $neg);
        $at = $b->op('add', $s, $len);
        FloatRuntime::digits($b, $b->op('add', $at, $total), $n, $b->k(0));
        $sign = $b->block();
        $done = $b->block();
        $b->cbr('ne', $neg, 0, true, $sign, $done);
        $b->at($sign);
        $b->stb($b->k(0x2d), $at);
        $b->at($done);
        $b->st($b->op('add', $len, $total), $s, self::LEN);
        $b->ret($s);
    }

    /**
     * A float: a short decimal ({@see FloatRuntime::SHORT_J}) is written in place; anything else is `__mc_json_float`'s
     * (Ryu, INF / NAN's error).
     */
    private function flt(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $bits = $b->param();
        $flags = $b->param();
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $d, [$bits]));
        $slow = $b->block();
        $len = $this->room($b, $s, $b->k(24));
        $r = $b->call(FloatRuntime::SHORT_J, [$bits, $b->op('add', $s, $len)]);
        $ok = $b->block();
        $b->cbr('lt', $r, 0, true, $slow, $ok);
        $b->at($ok);
        $total = $b->f->newVreg();
        $b->mov($total, self::andk($b, $r, 255));
        // JSON_PRESERVE_ZERO_FRACTION: an integral value gets `.0`
        $pz = $b->block();
        $fin = $b->block();
        $chk = $b->block();
        $b->cbr('ne', self::andk($b, $r, 256), 0, true, $fin, $chk);
        $b->at($chk);
        $b->cbr('ne', self::andk($b, $flags, 1024), 0, true, $pz, $fin);
        $b->at($pz);
        $e = $b->op('add', $b->op('add', $s, $len), $total);
        $b->stb($b->k(0x2e), $e);
        $b->stb($b->k(0x30), $b->addi($e, 1));
        $b->addi($total, 2, $total);
        $b->at($fin);
        $b->st($b->op('add', $len, $total), $s, self::LEN);
        $b->ret($s);
        $b->at($slow);
        $r = $b->call(Lower::symbol('__mc_json_float'), [$d, $flags]);
        $s2 = $b->call(self::CAT, [$s, $r]);
        $b->call(Runtime::RELEASE, [$r], false);
        $b->ret($s2);
    }

    private function cat(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $r = $b->param();
        $rl = $b->ld($r, self::LEN);
        $len = $this->room($b, $s, $rl);
        $b->call('memcpy', [$b->op('add', $s, $len), $r, $rl], false);
        $b->st($b->op('add', $len, $rl), $s, self::LEN);
        $b->ret($s);
    }

    /**
     * An object: `__mc_json_props` answers its public-property view (an array, walked as `{…}`) or, for one encoded as
     * something else (a JsonSerializable, `Ds\JsonNumber`), that text. Past depth 32 the stdlib takes it whole.
     */
    private function obj(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $c = $b->param();
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        $deep = $b->block();
        $go = $b->block();
        $b->cbr('ge', $depth, self::TRACK_DEPTH, true, $deep, $go);
        $b->at($deep);
        $b->ret($b->call(self::ENC, [$s, $c, $flags, $maxd, $depth]));
        $b->at($go);
        // a plain user class: its public slots straight into the buffer, no `(array)` view built and dropped
        $v = $b->call(self::VIEW, [$s, $b->op('and', $c, $b->k(self::PM)), $flags, $maxd, $depth]);
        $vexc = $b->block();
        $vok = $b->block();
        $b->chkexc($vexc, $vok);
        $b->at($vexc);
        $b->ret($v);
        $b->at($vok);
        $done = $b->block();
        $none = $b->block();
        $b->cbr('eq', $v, 0, true, $none, $done);
        $b->at($done);
        $b->ret($v);
        $b->at($none);
        $r = $b->call(Lower::symbol('__mc_json_props'), [$c, $flags, $maxd, $depth]);
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->ret($s);
        $b->at($ok);
        $view = $b->block();
        $text = $b->block();
        $drop = $b->block();
        $b->cbr('eq', self::lsr($b, $r, MemoryAbi::CELL_TAG_SHIFT), $b->k((MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> 48) & 0xFFFF), false, $view, $text);
        $b->at($view);
        $b->mov($s, $b->call(self::ARR, [$s, $b->op('and', $r, $b->k(self::PM)), $b->op('orr', $flags, $b->k(self::OBJ_VIEW)), $maxd, $depth]));
        $b->br($drop);
        $b->at($text);
        $b->mov($s, $b->call(self::CAT, [$s, $b->op('and', $r, $b->k(self::PM))]));
        $b->at($drop);
        // (an exception from the view's walk stays pending through the drop: the caller's chkexc sees it)
        $b->call(CellRuntime::DROP, [$r], false);
        $b->ret($s);
    }

    /**
     * {@see VIEW}: one arm per class (by class id) writing `{"key":value,…}` as the `(array)` view's walk does — public
     * properties in declaration order, an uninitialized typed one skipped, JSON_PRETTY_PRINT's layout, `{}` for none; a
     * key of identifier bytes is written as literal text (no flag escapes it), any other through the string escaper.
     * @param list<array{0: int, 1: list<array{0: string, 1: int, 2: int, 3: int, 4: int}>}> $classes class id, then per
     *        property: key, slot offset, element hint of the slot word, init-map word offset (-1: always set), init bit
     */
    public function viewFunction(array $classes): LirFunc
    {
        $b = new LirBuilder(self::VIEW);
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $p = $b->param();
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        $cid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        $pretty = self::andk($b, $flags, 128);
        $d1 = $b->addi($depth, 1);
        foreach ($classes as [$id, $props]) {
            $arm = $b->block();
            $next = $b->block();
            $b->cbr('eq', $cid, $b->k($id), false, $arm, $next);
            $b->at($arm);
            $b->mov($s, $this->lit($b, $s, '{'));
            $first = $b->k(1);
            foreach ($props as [$key, $off, $hint, $iw, $bit]) {
                $skip = $b->block();
                if ($iw >= 0) {
                    $set = $b->block();
                    $b->cbr('eq', self::andk($b, $b->ld($p, $iw), $bit), 0, true, $skip, $set);
                    $b->at($set);
                }
                $sep = $b->block();
                $key0 = $b->block();
                $b->cbr('ne', $first, 0, true, $key0, $sep);
                $b->at($sep);
                $b->mov($s, $this->lit($b, $s, ','));
                $b->at($key0);
                $b->mov($first, $b->k(0));
                $pk = $b->block();
                $ck = $b->block();
                $val = $b->block();
                $b->cbr('ne', $pretty, 0, true, $pk, $ck);
                foreach ([$pk, $ck] as $i => $blk) {
                    $b->at($blk);
                    if ($i === 0) {
                        $b->mov($s, $b->call(self::NL, [$s, $d1]));
                    }
                    $colon = $i === 0 ? ': ' : ':';
                    if (\preg_match('/^[A-Za-z0-9_]*$/', $key) === 1) {
                        $b->mov($s, $this->text($b, $s, '"' . $key . '"' . $colon));
                    } else {
                        // (the call writes `s` itself: EhVerify wants the chkexc right after a call that may throw)
                        $b->emit(new LirOp('call', $s, [$s, $this->textPtr($b, $key), $flags, $b->k(1)], 0, false, self::STR));
                        $kx = $b->block();
                        $kok = $b->block();
                        $b->chkexc($kx, $kok);
                        $b->at($kx);
                        $b->ret($s);
                        $b->at($kok);
                        $b->mov($s, $this->lit($b, $s, $colon));
                    }
                    $b->br($val);
                }
                $b->at($val);
                $w = $b->ld($p, $off);
                $b->emit(new LirOp('call', $s, [$s, $w, $b->k($hint), $flags, $maxd, $d1], 0, false, self::WORD));
                $exc = $b->block();
                $ok = $b->block();
                $b->chkexc($exc, $ok);
                $b->at($exc);
                $b->ret($s);
                $b->at($ok);
                $b->br($skip);
                $b->at($skip);
            }
            $nl = $b->block();
            $close = $b->block();
            $cl0 = $b->block();
            $b->cbr('ne', $first, 0, true, $close, $cl0);
            $b->at($cl0);
            $b->cbr('ne', $pretty, 0, true, $nl, $close);
            $b->at($nl);
            $b->mov($s, $b->call(self::NL, [$s, $depth]));
            $b->at($close);
            $b->ret($this->lit($b, $s, '}'));
            $b->at($next);
        }
        $b->ret($b->k(0));
        return $b->f;
    }

    /** The data pointer of an immortal literal `$text` in the runtime's data. */
    private function textPtr(LirBuilder $b, string $text): int
    {
        $sym = 'nrt_jtxt_' . \sha1($text);
        $this->rt->data[$sym] = Runtime::literal($text);
        return $b->adr($sym, MemoryAbi::STRING_HEADER_SIZE);
    }

    /** `$text` appended: one word store up to 8 bytes, else a copy of the literal. */
    private function text(LirBuilder $b, int $s, string $text): int
    {
        return \strlen($text) <= 8 ? $this->lit($b, $s, $text) : $b->call(self::CAT, [$s, $this->textPtr($b, $text)]);
    }

    /** A value the walker does not encode: the stdlib's walker writes it (a JsonSerializable may throw: `s` back as is). */
    private function enc(LirBuilder $b): void
    {
        $s = $b->param();
        $c = $b->param();
        $flags = $b->param();
        $maxd = $b->param();
        $depth = $b->param();
        $r = $b->call(Lower::symbol('__mc_json_enc'), [$c, $flags, $maxd, $depth]);
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->ret($s);
        $b->at($ok);
        $s2 = $b->call(self::CAT, [$s, $r]);
        $b->call(Runtime::RELEASE, [$r], false);
        $b->ret($s2);
    }

    private function nl(LirBuilder $b): void
    {
        $s = $b->f->newVreg();
        $b->mov($s, $b->param());
        $depth = $b->param();
        $w = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $w, [$depth], 2));
        $len = $this->room($b, $s, $b->addi($w, 1));
        $d = $b->op('add', $s, $len);
        $b->stb($b->k(10), $d);
        $b->call('memset', [$b->addi($d, 1), $b->k(32), $w], false);
        $b->st($b->op('add', $len, $b->addi($w, 1)), $s, self::LEN);
        $b->ret($s);
    }

    /**
     * Room for `$n` more bytes (and the NUL) in `$s` (a mutable vreg: `reserve` may move it, keeping the length):
     * the length before the append. The caller writes at `$s + len` and stores the new length.
     */
    private function room(LirBuilder $b, int $s, int $n): int
    {
        $len = $b->ld($s, self::LEN);
        $grow = $b->block();
        $ok = $b->block();
        $b->cbr('gt', $b->addi($b->op('add', $len, $n), 1), $b->ld($s, self::CAP), false, $grow, $ok);
        $b->at($grow);
        $b->mov($s, $b->call(Runtime::RESERVE, [$s, $n]));
        $b->at($ok);
        return $len;
    }

    /** `$text` (at most 8 bytes) appended as one word store: the room covers the whole word, the length only the text. */
    private function lit(LirBuilder $b, int $s0, string $text): int
    {
        $s = $b->f->newVreg();
        $b->mov($s, $s0);
        $len = $this->room($b, $s, $b->k(8));
        $w = 0;
        for ($i = \strlen($text) - 1; $i >= 0; $i--) {
            $w = ($w << 8) | \ord($text[$i]);
        }
        $b->st($b->k($w), $b->op('add', $s, $len), 0);
        $b->st($b->addi($len, \strlen($text)), $s, self::LEN);
        return $s;
    }

    // ── decoder ──────────────────────────────────────────────────────

    /**
     * `dec(json, assoc, maxDepth)` → the decoded value as an owned cell, with {@see DOK} set to 1; on anything it does
     * not decode itself (a syntax error, the depth limit, malformed UTF-8, a control character, an integer of 19+
     * digits, a NUL-led property name) {@see DOK} is 0, nothing is kept, and the stdlib's parser decodes (its error).
     */
    private function dec(LirBuilder $b): void
    {
        $this->rt->bss[self::DPOS] = 8;
        $this->rt->bss[self::DOK] = 8;
        $s = $b->param();
        $assoc = $b->param();
        $maxd = $b->param();
        $n = $b->ld($s, self::LEN);
        $okp = $b->adr(self::DOK);
        $b->st($b->k(1), $okp, 0);
        $v = $b->call(self::DVAL, [$s, $b->k(0), $n, $b->k(0), $assoc, $maxd]);
        $bad = $b->block();
        $go = $b->block();
        $b->cbr('eq', $b->ld($okp, 0), 0, true, $bad, $go);
        $b->at($go);
        $i = $this->ws($b, $s, $b->ld($b->adr(self::DPOS), 0), $n);
        $tail = $b->block();
        $done = $b->block();
        $b->cbr('lt', $i, $n, false, $tail, $done);
        $b->at($tail);
        $b->call(CellRuntime::DROP, [$v], false);
        $b->br($bad);
        $b->at($bad);
        $b->st($b->k(0), $okp, 0);
        $b->ret($b->k(MemoryAbi::CELL_NULL));
        $b->at($done);
        $b->ret($v);
    }

    /** `i` past the JSON whitespace from `i` (< `n`: the byte there is not one). */
    private function ws(LirBuilder $b, int $s, int $i0, int $n): int
    {
        $i = $b->f->newVreg();
        $b->mov($i, $i0);
        $loop = $b->block();
        $body = $b->block();
        $step = $b->block();
        $done = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $n, false, $done, $body);
        $b->at($body);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$s, $i]));
        // 0x20 0x09 0x0a 0x0d: a byte above 0x20 ends it at once
        $low = $b->block();
        $b->cbr('gt', $c, 0x20, true, $done, $low);
        $b->at($low);
        $hit = $b->f->newVreg();
        /** @var list<int> $srcs */
        $srcs = [$c, $b->k(0x20), $b->k(0x09), $b->k(0x0a), $b->k(0x0d)];
        $b->emit(new LirOp('eqany', $hit, $srcs));
        $b->cbr('eq', $hit, 0, true, $done, $step);
        $b->at($step);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($done);
        return $i;
    }

    /** Bail: {@see DOK} 0, the null cell back (the callers unwind on DOK). */
    private function fail(LirBuilder $b): void
    {
        $b->st($b->k(0), $b->adr(self::DOK), 0);
        $b->ret($b->k(MemoryAbi::CELL_NULL));
    }

    /** `dval(s, i, n, depth, assoc, maxd)` → the value at `i` (whitespace first) as an owned cell; DPOS past it. */
    private function dval(LirBuilder $b): void
    {
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $depth = $b->param();
        $assoc = $b->param();
        $maxd = $b->param();
        $i = $this->ws($b, $s, $i0, $n);
        $pos = $b->adr(self::DPOS);
        $bad = $b->block();
        $go = $b->block();
        $b->cbr('ge', $i, $n, false, $bad, $go);
        $b->at($go);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$s, $i]));
        $i1 = $b->addi($i, 1);
        $arms = [
            0x22 => function () use ($b, $s, $i1, $n): void {
                $str = $b->call(self::DSTR, [$s, $i1, $n]);
                $ok = $b->block();
                $no = $b->block();
                $b->cbr('eq', $str, 0, true, $no, $ok);
                $b->at($no);
                $this->fail($b);
                $b->at($ok);
                $b->ret($b->op('orr', $str, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_PTR))));
            },
            0x5b => function () use ($b, $s, $i1, $n, $depth, $assoc, $maxd): void {
                $b->ret($b->call(self::DARR, [$s, $i1, $n, $depth, $assoc, $maxd]));
            },
            0x7b => function () use ($b, $s, $i1, $n, $depth, $assoc, $maxd): void {
                $b->ret($b->call(self::DOBJ, [$s, $i1, $n, $depth, $assoc, $maxd]));
            },
            0x74 => fn() => $this->dword($b, $s, $i, $n, $pos, 'true', MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL) | 1),
            0x66 => fn() => $this->dword($b, $s, $i, $n, $pos, 'false', MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL)),
            0x6e => fn() => $this->dword($b, $s, $i, $n, $pos, 'null', MemoryAbi::CELL_NULL),
        ];
        foreach ($arms as $ch => $arm) {
            $y = $b->block();
            $nx = $b->block();
            $b->cbr('eq', $c, $ch, true, $y, $nx);
            $b->at($y);
            $arm();
            $b->at($nx);
        }
        $num = $b->block();
        $b->cbr('eq', $c, 0x2d, true, $num, $bad);
        // (a digit is tested below: `-` or 0-9)
        $b->at($num);
        $b->ret($b->call(self::DNUM, [$s, $i, $n]));
        $b->at($bad);
        $dg = $b->block();
        $dg2 = $b->block();
        $nope = $b->block();
        $b->cbr('ge', $i, $n, false, $nope, $dg);
        $b->at($dg);
        $c2 = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c2, [$s, $i]));
        $b->cbr('lo', $b->addi($c2, -0x30), $b->k(10), false, $dg2, $nope);
        $b->at($dg2);
        $b->ret($b->call(self::DNUM, [$s, $i, $n]));
        $b->at($nope);
        $this->fail($b);
    }

    /** The literal `$w` at `i` → `$cell`, DPOS past it; else bail. */
    private function dword(LirBuilder $b, int $s, int $i, int $n, int $pos, string $w, int $cell): void
    {
        $l = \strlen($w);
        $ok = $b->block();
        $no = $b->block();
        $chk = $b->block();
        $b->cbr('gt', $b->addi($i, $l), $n, false, $no, $chk);
        $b->at($chk);
        $p = $b->op('add', $s, $i);
        for ($k = 1; $k < $l; $k++) {
            $nx = $b->block();
            $b->cbr('ne', $b->ldb($b->addi($p, $k)), \ord($w[$k]), true, $no, $nx);
            $b->at($nx);
        }
        $b->br($ok);
        $b->at($no);
        $this->fail($b);
        $b->at($ok);
        $b->st($b->addi($i, $l), $pos, 0);
        $b->ret($b->k($cell));
    }

    /**
     * `dnum(s, i, n)`: php's number grammar `-? (0 | [1-9][0-9]*) (. [0-9]+)? ([eE] [+-]? [0-9]+)?` at `i` → an int cell
     * (up to 18 digits; more: bail, the stdlib's BIGINT / float rule) or a float cell (libc `strtod` over the span: the
     * grammar was checked, so it reads exactly it, correctly rounded as php's zend_strtod), DPOS past it.
     */
    private function dnum(LirBuilder $b): void
    {
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $i = $b->f->newVreg();
        $b->mov($i, $i0);
        $neg = $b->k(0);
        $acc = $b->k(0);
        $isF = $b->k(0);
        $bad = $b->block();
        $m = $b->block();
        $int = $b->block();
        $b->cbr('eq', $b->ldb($b->op('add', $s, $i)), 0x2d, true, $m, $int);
        $b->at($m);
        $b->mov($neg, $b->k(1));
        $b->addi($i, 1, $i);
        $b->at($int);
        // the integer part: one digit, or a run not led by 0
        $d0 = $b->f->newVreg();
        $b->mov($d0, $i);
        $c = $this->digitAt($b, $s, $i, $n, $bad);
        $zero = $b->block();
        $run = $b->block();
        $after = $b->block();
        $b->cbr('eq', $c, 0, true, $zero, $run);
        $b->at($zero);
        $b->addi($i, 1, $i);
        $b->br($after);
        $b->at($run);
        $rl = $b->block();
        $rb = $b->block();
        $rs = $b->block();
        $b->br($rl);
        $b->at($rl);
        $b->cbr('ge', $i, $n, false, $after, $rb);
        $b->at($rb);
        $dv = $b->addi($b->ldb($b->op('add', $s, $i)), -0x30);
        $b->cbr('hs', $dv, $b->k(10), false, $after, $rs);
        $b->at($rs);
        $b->op('add', $b->op('mul', $acc, $b->k(10)), $dv, $acc);
        $b->addi($i, 1, $i);
        $b->br($rl);
        $b->at($after);
        // 19+ digits: the stdlib (BIGINT_AS_STRING / float past the int range)
        $fr = $b->block();
        $b->cbr('ge', $b->op('sub', $i, $d0), 19, true, $bad, $fr);
        $b->at($fr);
        $dot = $b->block();
        $exp = $b->block();
        $fin = $b->block();
        $chkE = $b->block();
        $b->cbr('ge', $i, $n, false, $fin, $chkE);
        $b->at($chkE);
        $ch = $b->ldb($b->op('add', $s, $i));
        $notDot = $b->block();
        $b->cbr('eq', $ch, 0x2e, true, $dot, $notDot);
        $b->at($notDot);
        $isE = $b->block();
        $b->cbr('eq', self::andk($b, $ch, 0xDF), 0x45, true, $isE, $fin);
        $b->at($isE);
        $b->br($exp);
        $b->at($dot);
        $b->mov($isF, $b->k(1));
        $b->addi($i, 1, $i);
        $this->digitAt($b, $s, $i, $n, $bad);
        $this->digitRun($b, $s, $i, $n);
        $e2 = $b->block();
        $b->cbr('ge', $i, $n, false, $fin, $e2);
        $b->at($e2);
        $b->cbr('eq', self::andk($b, $b->ldb($b->op('add', $s, $i)), 0xDF), 0x45, true, $exp, $fin);
        $b->at($exp);
        $b->mov($isF, $b->k(1));
        $b->addi($i, 1, $i);
        $sg = $b->block();
        $sgn = $b->block();
        $ed = $b->block();
        $b->cbr('ge', $i, $n, false, $bad, $sg);
        $b->at($sg);
        $sc = $b->ldb($b->op('add', $s, $i));
        $isSg = $b->block();
        $sc2 = $b->block();
        $b->cbr('eq', $sc, 0x2b, true, $isSg, $sc2);
        $b->at($sc2);
        $b->cbr('eq', $sc, 0x2d, true, $isSg, $ed);
        $b->at($isSg);
        $b->addi($i, 1, $i);
        $b->br($sgn);
        $b->at($sgn);
        $b->at($ed);
        $this->digitAt($b, $s, $i, $n, $bad);
        $this->digitRun($b, $s, $i, $n);
        $b->at($fin);
        $b->st($i, $b->adr(self::DPOS), 0);
        $flt = $b->block();
        $ival = $b->block();
        $b->cbr('ne', $isF, 0, true, $flt, $ival);
        $b->at($flt);
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('call', $d, [$b->op('add', $s, $i0), $b->k(0)], 0, false, 'strtod'));
        $b->ret($b->call(CellRuntime::BOX_F, [$d]));
        $b->at($ival);
        $v = $b->f->newVreg();
        $b->mov($v, $acc);
        $ng = $b->block();
        $box = $b->block();
        $b->cbr('ne', $neg, 0, true, $ng, $box);
        $b->at($ng);
        $b->op('sub', $b->k(0), $acc, $v);
        $b->at($box);
        $sx = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $sx, [$v], 16));
        $b->emit(new LirOp('asri', $sx, [$sx], 16));
        $big = $b->block();
        $fit = $b->block();
        $b->cbr('ne', $sx, $v, false, $big, $fit);
        $b->at($big);
        $b->ret($b->call(CellRuntime::BOX_BIG, [$v]));
        $b->at($fit);
        $b->ret($b->op('orr', $b->op('and', $v, $b->k(self::PM)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT))));
        $b->at($bad);
        $this->fail($b);
    }

    /** The digit value at `i` (i < n and a digit), else to `$bad`. */
    private function digitAt(LirBuilder $b, int $s, int $i, int $n, LirBlock $bad): int
    {
        $in = $b->block();
        $ok = $b->block();
        $b->cbr('ge', $i, $n, false, $bad, $in);
        $b->at($in);
        $dv = $b->addi($b->ldb($b->op('add', $s, $i)), -0x30);
        $b->cbr('hs', $dv, $b->k(10), false, $bad, $ok);
        $b->at($ok);
        return $dv;
    }

    /** `i` past the digits from `i`. */
    private function digitRun(LirBuilder $b, int $s, int $i, int $n): void
    {
        $l = $b->block();
        $body = $b->block();
        $step = $b->block();
        $done = $b->block();
        $b->br($l);
        $b->at($l);
        $b->cbr('ge', $i, $n, false, $done, $body);
        $b->at($body);
        $b->cbr('hs', $b->addi($b->ldb($b->op('add', $s, $i)), -0x30), $b->k(10), false, $done, $step);
        $b->at($step);
        $b->addi($i, 1, $i);
        $b->br($l);
        $b->at($done);
    }

    /**
     * `dstr(s, i, n)`: the string literal whose body starts at `i` → a fresh string (0: bail), DPOS past the closing
     * quote. Sized by the raw span (an escape never grows); `\x` short forms and `\uXXXX` (surrogate pairs) decoded;
     * a raw byte >= 0x80 must start php's strict well-formed UTF-8 sequence; a control byte, a bad escape, a lone
     * surrogate or the end of input bails (php's errors are the stdlib's).
     */
    private function dstr(LirBuilder $b): void
    {
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $bad = $b->block();
        // the closing quote's position bounds the output: scan for it (a `\` skips the next byte); `$esc`: an escape or a byte >= 0x80 seen
        $e = $b->f->newVreg();
        $b->mov($e, $i0);
        $esc = $b->k(0);
        $sl = $b->block();
        $sb = $b->block();
        $sq = $b->block();
        $sbs = $b->block();
        $sn = $b->block();
        $found = $b->block();
        $b->br($sl);
        $b->at($sl);
        $b->cbr('ge', $e, $n, false, $bad, $sb);
        $b->at($sb);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$s, $e]));
        $b->cbr('eq', $c, 0x22, true, $found, $sq);
        $b->at($sq);
        $b->cbr('eq', $c, 0x5c, true, $sbs, $sn);
        $b->at($sbs);
        $b->mov($esc, $b->k(1));
        $b->addi($e, 2, $e);
        $b->br($sl);
        $b->at($sn);
        $ctl = $b->block();
        $hiB = $b->block();
        $nx = $b->block();
        $b->cbr('lo', $c, $b->k(0x20), false, $bad, $ctl);
        $b->at($ctl);
        $b->cbr('hs', $c, $b->k(0x80), false, $hiB, $nx);
        $b->at($hiB);
        $b->mov($esc, $b->k(1));
        $b->at($nx);
        $b->addi($e, 1, $e);
        $b->br($sl);
        $b->at($found);
        $b->st($b->addi($e, 1), $b->adr(self::DPOS), 0);
        $raw = $b->op('sub', $e, $i0);
        $out = $b->call(Runtime::ALLOC, [$raw]);
        // no escape and no byte >= 0x80: the span itself
        $copyAll = $b->block();
        $walk = $b->block();
        $b->cbr('eq', $esc, 0, true, $copyAll, $walk);
        $b->at($copyAll);
        $b->call('memcpy', [$out, $b->op('add', $s, $i0), $raw], false);
        $b->ret($out);
        $b->at($walk);
        // copy / decode
        $i = $b->f->newVreg();
        $b->mov($i, $i0);
        $j = $b->f->newVreg();
        $b->mov($j, $out);
        $loop = $b->block();
        $body = $b->block();
        $end = $b->block();
        $plain = $b->block();
        $notPlain = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $i, $e, false, $end, $body);
        $b->at($body);
        $x = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $x, [$s, $i]));
        $b->cbr('lo', $x, $b->k(0x80), false, $plain, $notPlain);
        $b->at($plain);
        $bs = $b->block();
        $cp1 = $b->block();
        $b->cbr('eq', $x, 0x5c, true, $bs, $cp1);
        $b->at($cp1);
        $b->stb($x, $j);
        $b->addi($j, 1, $j);
        $b->addi($i, 1, $i);
        $b->br($loop);
        // an escape
        $b->at($bs);
        $y = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $y, [$b->addi($s, 1), $i]));
        $b->addi($i, 2, $i);
        $simple = [0x22 => 0x22, 0x5c => 0x5c, 0x2f => 0x2f, 0x6e => 0x0a, 0x74 => 0x09, 0x72 => 0x0d, 0x62 => 0x08, 0x66 => 0x0c];
        foreach ($simple as $from => $to) {
            $hit = $b->block();
            $nx = $b->block();
            $b->cbr('eq', $y, $from, true, $hit, $nx);
            $b->at($hit);
            $b->stb($b->k($to), $j);
            $b->addi($j, 1, $j);
            $b->br($loop);
            $b->at($nx);
        }
        $uu = $b->block();
        $b->cbr('eq', $y, 0x75, true, $uu, $bad);
        $b->at($uu);
        $cp = $this->hex4($b, $s, $i, $e, $bad);
        $b->addi($i, 4, $i);
        $lone = $b->block();
        $hiS = $b->block();
        $bmp = $b->block();
        $enc = $b->block();
        $cpv = $b->f->newVreg();
        $b->mov($cpv, $cp);
        $t1 = $b->block();
        $b->cbr('lt', $cp, $b->k(0xD800), false, $enc, $t1);
        $b->at($t1);
        $b->cbr('gt', $cp, $b->k(0xDFFF), false, $enc, $hiS);
        $b->at($hiS);
        $b->cbr('gt', $cp, $b->k(0xDBFF), false, $bad, $lone);
        // a high surrogate: `\uDC00`–`\uDFFF` must follow
        $b->at($lone);
        $p2 = $b->block();
        $p3 = $b->block();
        $b->cbr('gt', $b->addi($i, 6), $e, false, $bad, $p2);
        $b->at($p2);
        $q = $b->op('add', $s, $i);
        $b->cbr('ne', $b->ldb($q), 0x5c, true, $bad, $p3);
        $b->at($p3);
        $p4 = $b->block();
        $b->cbr('ne', $b->ldb($b->addi($q, 1)), 0x75, true, $bad, $p4);
        $b->at($p4);
        $lo = $this->hex4($b, $s, $b->addi($i, 2), $e, $bad);
        $p5 = $b->block();
        $p6 = $b->block();
        $b->cbr('lt', $lo, $b->k(0xDC00), false, $bad, $p5);
        $b->at($p5);
        $b->cbr('gt', $lo, $b->k(0xDFFF), false, $bad, $p6);
        $b->at($p6);
        $b->mov($cpv, $b->op('add', $b->k(0x10000 - 0xDC00), $b->op('add', self::shl($b, $b->addi($cp, -0xD800), 10), $lo)));
        $b->addi($i, 6, $i);
        $b->br($enc);
        $b->at($enc);
        $this->utf8Put($b, $j, $cpv);
        $b->br($loop);
        // raw UTF-8: php's strict well-formed check, then copied
        $b->at($notPlain);
        $k = $this->utf8Len($b, $s, $i, $e, $x, $bad);
        $b->call('memcpy', [$j, $b->op('add', $s, $i), $k], false);
        $b->op('add', $j, $k, $j);
        $b->op('add', $i, $k, $i);
        $b->br($loop);
        $b->at($end);
        $nl = $b->op('sub', $j, $out);
        $b->st($nl, $out, self::LEN);
        $b->stb($b->k(0), $j);
        StrHdr::mutated($b, $out);
        $b->ret($out);
        $b->at($bad);
        $b->ret($b->k(0));
    }

    /** Four hex digits at `i` (i + 4 <= e) → the value, else `$bad`. */
    private function hex4(LirBuilder $b, int $s, int $i, int $e, LirBlock $bad): int
    {
        $ok = $b->block();
        $b->cbr('gt', $b->addi($i, 4), $e, false, $bad, $ok);
        $b->at($ok);
        $v = $b->k(0);
        $p = $b->op('add', $s, $i);
        for ($k = 0; $k < 4; $k++) {
            $h = $b->ldb($b->addi($p, $k));
            $dv = $b->f->newVreg();
            $dig = $b->block();
            $alpha = $b->block();
            $set = $b->block();
            $b->cbr('lo', $b->addi($h, -0x30), $b->k(10), false, $dig, $alpha);
            $b->at($dig);
            $b->mov($dv, $b->addi($h, -0x30));
            $b->br($set);
            $b->at($alpha);
            $lc = $b->op('orr', $h, $b->k(0x20));
            $af = $b->block();
            $b->cbr('lo', $b->addi($lc, -0x61), $b->k(6), false, $af, $bad);
            $b->at($af);
            $b->mov($dv, $b->addi($lc, -0x57));
            $b->at($set);
            $b->op('orr', self::shl($b, $v, 4), $dv, $v);
        }
        return $v;
    }

    /** UTF-8 of code point `$cp` (< 0x110000) at `$j`, `$j` advanced. */
    private function utf8Put(LirBuilder $b, int $j, int $cp): void
    {
        $one = $b->block();
        $n2 = $b->block();
        $two = $b->block();
        $n3 = $b->block();
        $three = $b->block();
        $four = $b->block();
        $done = $b->block();
        $b->cbr('lt', $cp, 0x80, true, $one, $n2);
        $b->at($one);
        $b->stb($cp, $j);
        $b->addi($j, 1, $j);
        $b->br($done);
        $b->at($n2);
        $b->cbr('lt', $cp, $b->k(0x800), false, $two, $n3);
        $b->at($two);
        $b->stb($b->op('orr', self::lsr($b, $cp, 6), $b->k(0xC0)), $j);
        $b->stb($b->op('orr', self::andk($b, $cp, 0x3F), $b->k(0x80)), $b->addi($j, 1));
        $b->addi($j, 2, $j);
        $b->br($done);
        $b->at($n3);
        $b->cbr('lt', $cp, $b->k(0x10000), false, $three, $four);
        $b->at($three);
        $b->stb($b->op('orr', self::lsr($b, $cp, 12), $b->k(0xE0)), $j);
        $b->stb($b->op('orr', self::andk($b, self::lsr($b, $cp, 6), 0x3F), $b->k(0x80)), $b->addi($j, 1));
        $b->stb($b->op('orr', self::andk($b, $cp, 0x3F), $b->k(0x80)), $b->addi($j, 2));
        $b->addi($j, 3, $j);
        $b->br($done);
        $b->at($four);
        $b->stb($b->op('orr', self::lsr($b, $cp, 18), $b->k(0xF0)), $j);
        $b->stb($b->op('orr', self::andk($b, self::lsr($b, $cp, 12), 0x3F), $b->k(0x80)), $b->addi($j, 1));
        $b->stb($b->op('orr', self::andk($b, self::lsr($b, $cp, 6), 0x3F), $b->k(0x80)), $b->addi($j, 2));
        $b->stb($b->op('orr', self::andk($b, $cp, 0x3F), $b->k(0x80)), $b->addi($j, 3));
        $b->addi($j, 4, $j);
        $b->at($done);
    }

    /** php's strict length of the UTF-8 sequence led by byte `$x` (>= 0x80) at `i` within `[i, e)`, else `$bad`. */
    private function utf8Len(LirBuilder $b, int $s, int $i, int $e, int $x, LirBlock $bad): int
    {
        $k = $b->f->newVreg();
        $lo = $b->f->newVreg();
        $hi = $b->f->newVreg();
        $b->mov($lo, $b->k(0x80));
        $b->mov($hi, $b->k(0xBF));
        $l2 = $b->block();
        $n3 = $b->block();
        $l3 = $b->block();
        $n4 = $b->block();
        $l4 = $b->block();
        $chk = $b->block();
        $b->cbr('lo', $x, $b->k(0xC2), false, $bad, $l2);
        $b->at($l2);
        $b->mov($k, $b->k(2));
        $b->cbr('hi', $x, $b->k(0xDF), false, $n3, $chk);
        $b->at($n3);
        $b->cbr('hi', $x, $b->k(0xEF), false, $n4, $l3);
        $b->at($l3);
        $b->mov($k, $b->k(3));
        $e0 = $b->block();
        $ne0 = $b->block();
        $ed = $b->block();
        $b->cbr('eq', $x, $b->k(0xE0), false, $e0, $ne0);
        $b->at($e0);
        $b->mov($lo, $b->k(0xA0));
        $b->br($chk);
        $b->at($ne0);
        $b->cbr('eq', $x, $b->k(0xED), false, $ed, $chk);
        $b->at($ed);
        $b->mov($hi, $b->k(0x9F));
        $b->br($chk);
        $b->at($n4);
        $b->cbr('hi', $x, $b->k(0xF4), false, $bad, $l4);
        $b->at($l4);
        $b->mov($k, $b->k(4));
        $f0 = $b->block();
        $nf0 = $b->block();
        $f4 = $b->block();
        $b->cbr('eq', $x, $b->k(0xF0), false, $f0, $nf0);
        $b->at($f0);
        $b->mov($lo, $b->k(0x90));
        $b->br($chk);
        $b->at($nf0);
        $b->cbr('eq', $x, $b->k(0xF4), false, $f4, $chk);
        $b->at($f4);
        $b->mov($hi, $b->k(0x8F));
        $b->at($chk);
        $c1 = $b->block();
        $c2 = $b->block();
        $c3 = $b->block();
        $b->cbr('gt', $b->op('add', $i, $k), $e, false, $bad, $c1);
        $b->at($c1);
        $p = $b->op('add', $s, $i);
        $y = $b->ldb($b->addi($p, 1));
        $b->cbr('lo', $y, $lo, false, $bad, $c2);
        $b->at($c2);
        $b->cbr('hi', $y, $hi, false, $bad, $c3);
        $b->at($c3);
        $done = $b->block();
        $t3 = $b->block();
        $t3b = $b->block();
        $t4 = $b->block();
        $t4b = $b->block();
        $b->cbr('eq', $k, 2, true, $done, $t3);
        $b->at($t3);
        $b->cbr('ne', self::andk($b, $b->ldb($b->addi($p, 2)), 0xC0), 0x80, true, $bad, $t3b);
        $b->at($t3b);
        $b->cbr('eq', $k, 3, true, $done, $t4);
        $b->at($t4);
        $b->cbr('ne', self::andk($b, $b->ldb($b->addi($p, 3)), 0xC0), 0x80, true, $bad, $t4b);
        $b->at($t4b);
        $b->at($done);
        return $k;
    }

    /** `darr(s, i, n, depth, assoc, maxd)`: the list whose `[` is before `i` → an owned array cell. */
    private function darr(LirBuilder $b): void
    {
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $depth = $b->param();
        $assoc = $b->param();
        $maxd = $b->param();
        $pos = $b->adr(self::DPOS);
        $okp = $b->adr(self::DOK);
        $bad = $b->block();
        $go = $b->block();
        $d1 = $b->addi($depth, 1);
        // php: a container at nesting d needs depth > d
        $b->cbr('ge', $d1, $maxd, false, $bad, $go);
        $b->at($go);
        $a = $b->k(0);
        $i = $this->ws($b, $s, $i0, $n);
        $empty = $b->block();
        $first = $b->block();
        $ck = $b->block();
        $b->cbr('ge', $i, $n, false, $bad, $ck);
        $b->at($ck);
        $b->cbr('eq', $b->ldb($b->op('add', $s, $i)), 0x5d, true, $empty, $first);
        $b->at($empty);
        $b->st($b->addi($i, 1), $pos, 0);
        $b->ret($b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY)));
        $b->at($first);
        $b->mov($a, $b->call(ArrayRuntime::ALLOC, [$b->k(8), $b->k(0)]));
        $b->st($b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $loop = $b->block();
        $b->br($loop);
        $b->at($loop);
        $v = $b->call(self::DVAL, [$s, $i, $n, $d1, $assoc, $maxd]);
        $fail = $b->block();
        $ok = $b->block();
        $b->cbr('eq', $b->ld($okp, 0), 0, true, $fail, $ok);
        $b->at($ok);
        $b->mov($a, $b->call(ArrayRuntime::APPEND, [$a, $v]));
        $j = $this->ws($b, $s, $b->ld($pos, 0), $n);
        $more = $b->block();
        $c2 = $b->block();
        $cl = $b->block();
        $b->cbr('ge', $j, $n, false, $fail, $c2);
        $b->at($c2);
        $ch = $b->ldb($b->op('add', $s, $j));
        $b->cbr('eq', $ch, 0x2c, true, $more, $cl);
        $b->at($more);
        $b->addi($j, 1, $i);
        $b->br($loop);
        $b->at($cl);
        $close = $b->block();
        $b->cbr('eq', $ch, 0x5d, true, $close, $fail);
        $b->at($close);
        $b->st($b->addi($j, 1), $pos, 0);
        $b->ret($b->op('orr', $a, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))));
        $b->at($fail);
        $b->call(ArrayRuntime::RELEASE, [$a], false);
        $b->br($bad);
        $b->at($bad);
        $this->fail($b);
    }

    /**
     * `dkey(s, i, n)`: an object key whose body starts at `i` → +1 string as {@see dstr}, interned: a record payload
     * repeats its key set per row, so a plain key (no escape, control or byte >= 0x80, not empty) is looked up by its
     * hash in a direct-mapped table of {@see KEYS} slots and the held string handed back (no allocation; the array's
     * key compare then hits on the address); a miss makes the string and takes the slot (the LLVM path's `jd_key`).
     */
    private function dkey(LirBuilder $b): void
    {
        $this->rt->bss[self::KEYS] = 8 * self::KEYS_N;
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $slow = $b->block();
        $e = $b->f->newVreg();
        $b->mov($e, $i0);
        $h = $b->k(0);
        $sl = $b->block();
        $sb = $b->block();
        $sn = $b->block();
        $sh = $b->block();
        $found = $b->block();
        $b->br($sl);
        $b->at($sl);
        $b->cbr('ge', $e, $n, false, $slow, $sb);
        $b->at($sb);
        $c = $b->f->newVreg();
        $b->emit(new LirOp('ldb', $c, [$s, $e]));
        $b->cbr('eq', $c, 0x22, true, $found, $sn);
        $b->at($sn);
        // `\`, a control byte or a byte >= 0x80: the general path judges it
        $sn2 = $b->block();
        $b->cbr('eq', $c, 0x5c, true, $slow, $sn2);
        $b->at($sn2);
        $b->cbr('lo', $b->addi($c, -0x20), $b->k(0x60), false, $sh, $slow);
        $b->at($sh);
        $b->op('add', $b->op('mul', $h, $b->k(31)), $c, $h);
        $b->addi($e, 1, $e);
        $b->br($sl);
        $b->at($found);
        $len = $b->op('sub', $e, $i0);
        $look = $b->block();
        $b->cbr('eq', $len, 0, true, $slow, $look);
        $b->at($look);
        $b->st($b->addi($e, 1), $b->adr(self::DPOS), 0);
        $sp = $b->op('add', $b->adr(self::KEYS), $b->op('mul', self::andk($b, $h, self::KEYS_N - 1), $b->k(8)));
        $occ = $b->ld($sp, 0);
        $miss = $b->block();
        $c1 = $b->block();
        $c2 = $b->block();
        $hit = $b->block();
        $b->cbr('eq', $occ, 0, true, $miss, $c1);
        $b->at($c1);
        $b->cbr('ne', $b->ld($occ, self::LEN), $len, false, $miss, $c2);
        $b->at($c2);
        $src = $b->op('add', $s, $i0);
        $b->cbr('eq', $b->callInt32('memcmp', [$occ, $src, $len]), 0, true, $hit, $miss);
        $b->at($hit);
        $b->call(Runtime::RETAIN, [$occ], false);
        $b->ret($occ);
        $b->at($miss);
        $out = $b->call(Runtime::ALLOC, [$len]);
        $b->call('memcpy', [$out, $b->op('add', $s, $i0), $len], false);
        $b->call(Runtime::RELEASE, [$occ], false);
        $b->call(Runtime::RETAIN, [$out], false);
        $b->st($out, $sp, 0);
        $b->ret($out);
        $b->at($slow);
        $b->ret($b->call(self::DSTR, [$s, $i0, $n]));
    }

    /**
     * `dobj(s, i, n, depth, assoc, maxd)`: the object whose `{` is before `i` → an owned cell: an assoc array, or
     * (`assoc` 0) the stdClass `__mc_json_object` makes of it. A key php reads as an int (`"12"`) goes through
     * `lookup_s` / `set_s` (their int-key rule); any other key is found or pushed directly; a repeated key keeps its
     * first position and takes the last value (the old one dropped), php's `$a[$k] = $v`.
     */
    private function dobj(LirBuilder $b): void
    {
        $s = $b->param();
        $i0 = $b->param();
        $n = $b->param();
        $depth = $b->param();
        $assoc = $b->param();
        $maxd = $b->param();
        $pos = $b->adr(self::DPOS);
        $okp = $b->adr(self::DOK);
        $bad = $b->block();
        $go = $b->block();
        $d1 = $b->addi($depth, 1);
        $b->cbr('ge', $d1, $maxd, false, $bad, $go);
        $b->at($go);
        $a = $b->k(0);
        $key = $b->k(0);
        $i = $this->ws($b, $s, $i0, $n);
        $empty = $b->block();
        $first = $b->block();
        $ck = $b->block();
        $done = $b->block();
        $b->cbr('ge', $i, $n, false, $bad, $ck);
        $b->at($ck);
        $b->cbr('eq', $b->ldb($b->op('add', $s, $i)), 0x7d, true, $empty, $first);
        $b->at($empty);
        $b->st($b->addi($i, 1), $pos, 0);
        $b->br($done);
        $b->at($first);
        $b->mov($a, $b->call(ArrayRuntime::ALLOC, [$b->k(8), $b->k(MemoryAbi::ARRAY_FLAG_HASHED)]));
        $b->st($b->k(MemoryAbi::ARRAY_FLAG_HASHED | MemoryAbi::ARRAY_ELEM_HINT_CELL), $a, MemoryAbi::ARRAY_FLAGS_OFFSET);
        $loop = $b->block();
        $fail = $b->block();
        $b->br($loop);
        $b->at($loop);
        $q = $b->block();
        $kq = $b->block();
        $b->cbr('ge', $i, $n, false, $fail, $kq);
        $b->at($kq);
        $b->cbr('ne', $b->ldb($b->op('add', $s, $i)), 0x22, true, $fail, $q);
        $b->at($q);
        $b->mov($key, $b->call(self::DKEY, [$s, $b->addi($i, 1), $n]));
        $kok = $b->block();
        $b->cbr('eq', $key, 0, true, $fail, $kok);
        $b->at($kok);
        $j = $this->ws($b, $s, $b->ld($pos, 0), $n);
        $col = $b->block();
        $c1 = $b->block();
        $b->cbr('ge', $j, $n, false, $fail, $c1);
        $b->at($c1);
        $b->cbr('ne', $b->ldb($b->op('add', $s, $j)), 0x3a, true, $fail, $col);
        $b->at($col);
        $v = $b->call(self::DVAL, [$s, $b->addi($j, 1), $n, $d1, $assoc, $maxd]);
        $vok = $b->block();
        $b->cbr('eq', $b->ld($okp, 0), 0, true, $fail, $vok);
        $b->at($vok);
        // a property name led by NUL is php's error 9 (objects only)
        $named = $b->block();
        $nchk = $b->block();
        $nchk2 = $b->block();
        $nul = $b->block();
        $b->cbr('ne', $assoc, 0, true, $named, $nchk);
        $b->at($nchk);
        $b->cbr('eq', $b->ld($key, self::LEN), 0, true, $named, $nchk2);
        $b->at($nchk2);
        $b->cbr('eq', $b->ldb($key), 0, true, $nul, $named);
        $b->at($nul);
        $b->call(CellRuntime::DROP, [$v], false);
        $b->br($fail);
        $b->at($named);
        $this->dset($b, $a, $key, $v);
        $b->mov($key, $b->k(0));
        $k2 = $this->ws($b, $s, $b->ld($pos, 0), $n);
        $more = $b->block();
        $c2 = $b->block();
        $cl = $b->block();
        $b->cbr('ge', $k2, $n, false, $fail, $c2);
        $b->at($c2);
        $ch = $b->ldb($b->op('add', $s, $k2));
        $b->cbr('eq', $ch, 0x2c, true, $more, $cl);
        $b->at($more);
        $b->mov($i, $this->ws($b, $s, $b->addi($k2, 1), $n));
        $b->br($loop);
        $b->at($cl);
        $close = $b->block();
        $b->cbr('eq', $ch, 0x7d, true, $close, $fail);
        $b->at($close);
        $b->st($b->addi($k2, 1), $pos, 0);
        $b->at($done);
        $arr = $b->block();
        $obj = $b->block();
        $b->cbr('ne', $assoc, 0, true, $arr, $obj);
        $b->at($arr);
        $b->ret($b->op('orr', $a, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY))));
        $b->at($obj);
        $o = $b->call(Lower::symbol('__mc_json_object'), [$a]);
        $b->call(ArrayRuntime::RELEASE, [$a], false);
        $b->ret($b->op('orr', $o, $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ))));
        $b->at($fail);
        $b->call(Runtime::RELEASE, [$key], false);
        $b->call(ArrayRuntime::RELEASE, [$a], false);
        $b->br($bad);
        $b->at($bad);
        $this->fail($b);
    }

    /** `a[key] = v` into the hashed cell array `a` (moved: `a` may be reallocated), consuming `key` and `v`. */
    private function dset(LirBuilder $b, int $a, int $key, int $v): void
    {
        $numeric = $b->block();
        $plain = $b->block();
        $done = $b->block();
        // a key php may read as an int: empty is not, a leading digit or `-` may be
        $ne = $b->block();
        $b->cbr('eq', $b->ld($key, self::LEN), 0, true, $plain, $ne);
        $b->at($ne);
        $c0 = $b->ldb($key);
        $dig = $b->block();
        $b->cbr('eq', $c0, 0x2d, true, $numeric, $dig);
        $b->at($dig);
        $b->cbr('lo', $b->addi($c0, -0x30), $b->k(10), false, $numeric, $plain);
        $b->at($numeric);
        $slot = $b->call(ArrayRuntime::LOOKUP_S, [$a, $key]);
        $upd = $b->block();
        $ins = $b->block();
        $b->cbr('ne', $slot, 0, true, $upd, $ins);
        $b->at($ins);
        $b->mov($a, $b->call(ArrayRuntime::SET_S, [$a, $key, $v]));
        $b->call(Runtime::RELEASE, [$key], false);
        $b->br($done);
        $b->at($plain);
        $j = $b->call(ArrayRuntime::FIND_STR_PUB, [$a, $key]);
        $push = $b->block();
        $dup = $b->block();
        $b->cbr('lt', $j, 0, true, $push, $dup);
        $b->at($push);
        $b->mov($a, $b->call(ArrayRuntime::PUSH_PUB, [$a, $b->k(MemoryAbi::ARRAY_KIND_STRING), $key, $v]));
        $b->br($done);
        $b->at($dup);
        $b->mov($slot, $b->addi($b->op('add', $a, $b->op('mul', $j, $b->k(self::ESZ))), self::H + MemoryAbi::ARRAY_ENTRY_VALUE_OFFSET));
        $b->br($upd);
        $b->at($upd);
        $b->call(CellRuntime::DROP, [$b->ld($slot, 0)], false);
        $b->st($v, $slot, 0);
        $b->call(Runtime::RELEASE, [$key], false);
        $b->at($done);
    }


    private static function lsr(LirBuilder $b, int $v, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $d, [$v], $k));
        return $d;
    }

    private static function andk(LirBuilder $b, int $v, int $k): int
    {
        return $b->op('and', $v, $b->k($k));
    }
}
