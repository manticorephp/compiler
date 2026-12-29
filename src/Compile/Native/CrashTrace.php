<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The crash backtrace (docs/design/native/debuginfo.md §5): `main` calls {@see INIT} first, which installs
 * {@see HANDLER} for SIGSEGV / SIGBUS / SIGILL / SIGTRAP / SIGFPE on an alternate signal stack (a stack overflow
 * still reports) unless `MANTICORE_BACKTRACE=0`. The handler prints the faulting frame and a frame-pointer walk of
 * its callers to stderr, symbolized through an embedded table (never DWARF): function name, file and line, one line
 * per frame whether inlined or not (the trace reads the same with the inliner off); then the shadow stack's PHP frames when the program keeps one. Then it re-raises with the default action
 * (SA_RESETHAND), so the exit status is the signal's. Async-signal-safe: write(2), strlen, raise; no allocation.
 *
 * Table (`finish`, after encoding: it needs code offsets). `nrt_ct_fns`: count, then 40 bytes per function: address,
 * size | name << 32, file | first row << 32, rows | flags << 32 (bit 0 frame record, bits 8–15 the offset at which
 * the frame pointer is set), the global index of its first scope. `nrt_ct_rows`: 8 bytes, offset | line << 32 (20
 * bits) | scope << 52 (12 bits, 1-based within the function, 0 = its own body). `nrt_ct_scopes`: 16 bytes, name | file
 * << 32, call line | parent scope << 32 (global, 1-based, 0 = the function). `nrt_ct_str`: the strings.
 *
 * A library's object holds the tables of its own code and exports {@see library}, which answers where they are; the program
 * linking it asks each library's in turn for a pc its own table lacks ({@see NativeLib::$crash}). A forwarder or an adapter
 * has an empty name there: php has no such frame, none is printed.
 */
final class CrashTrace
{
    public const INIT = 'nrt_crash_init';
    public const HANDLER = 'nrt_crash';
    /** `(fp)`: print the frames of the frame-pointer chain from `fp` up, then the shadow stack's; nothing unless installed */
    public const WALK = 'nrt_crash_walk';
    /** 1 once {@see INIT} installed the handler (MANTICORE_BACKTRACE is not 0) */
    private const ON = 'nrt_ct_on';
    private const FRAME = 'nrt_crash_frame';
    private const PUTS = 'nrt_crash_puts';
    private const PUTN = 'nrt_crash_putn';
    private const FNS = 'nrt_ct_fns';
    private const ROWS = 'nrt_ct_rows';
    private const SCOPES = 'nrt_ct_scopes';
    private const STR = 'nrt_ct_str';
    /** a library's four tables, and before the hash that tells it apart the function that answers their address */
    private const LIB = 'nrt_ct_lib';
    private const BUF = 'nrt_ct_buf';
    /** the number of the next frame line */
    private const N = 'nrt_ct_n';
    private const SS = 'nrt_ct_ss';
    private const SA = 'nrt_ct_sa';
    private const STACK = 'nrt_ct_stack';
    private const STACK_SIZE = 65536;
    private const MAX_FRAMES = 64;
    private const M32 = 0xFFFFFFFF;

    /** The driver turns it on; the tools that link bare LIR leave it off (no table, no handler). */
    public static bool $on = false;

    /** @var array<string, string> */
    private array $text = [];
    /** the table's strings ({@see finish}) */
    private string $strs = '';
    /** @var array<string, int> */
    private array $strOff = [];
    private LirBuilder $b;

    /**
     * The handler, its installer and helpers; `$shadow`: the program keeps the shadow stack ({@see ObjectRuntime::BT}).
     * @param array<string, string> $data constant strings are added here
     * @param array<string, int> $bss buffers are added here
     * @return LirFunc[]
     */
    public static function functions(bool $shadow, array &$data, array &$bss): array
    {
        $c = new self();
        $out = [$c->init(), $c->handler(), $c->walk($shadow), $c->frame(), $c->puts(), $c->putn()];
        foreach ($c->text as $k => $v) {
            $data[$k] = $v;
        }
        $bss[self::BUF] = 32;
        $bss[self::N] = 8;
        $bss[self::ON] = 8;
        $bss[self::SS] = 32;
        $bss[self::SA] = 160;
        $bss[self::STACK] = self::STACK_SIZE;
        return $out;
    }

    /** `()`: the address of this library's tables; `$id` tells the library apart. */
    public static function library(string $id): LirFunc
    {
        $b = new LirBuilder(self::LIB . '_' . $id);
        $b->ret($b->adr(self::LIB));
        return $b->f;
    }

    /** A NUL-terminated constant string's address. */
    private function str(string $s): int
    {
        $sym = 'nrt_ct_s' . (string)\count($this->text);
        foreach ($this->text as $k => $v) {
            if ($v === $s . "\0") {
                $sym = $k;
            }
        }
        $this->text[$sym] = $s . "\0";
        return $this->b->adr($sym);
    }

    private function say(string $s): void
    {
        $this->b->call(self::PUTS, [$this->str($s)], false);
    }

    private function init(): LirFunc
    {
        $b = $this->b = new LirBuilder(self::INIT);
        $linux = Target::$linux;
        $env = $b->call('getenv', [$this->str('MANTICORE_BACKTRACE')]);
        $set = $b->block();
        $off = $b->block();
        $go = $b->block();
        $b->cbr('ne', $env, 0, true, $set, $go);
        $b->at($set);
        $b->cbr('eq', $b->ldb($env), 48, true, $off, $go);
        $b->at($off);
        $b->ret();
        $b->at($go);
        $b->st($b->k(1), $b->adr(self::ON), 0);
        $ss = $b->adr(self::SS);
        $b->st($b->adr(self::STACK), $ss, 0);
        $b->st($b->k(self::STACK_SIZE), $ss, $linux ? 16 : 8);
        $b->call('sigaltstack', [$ss, $b->k(0)], false);
        $sa = $b->adr(self::SA);
        $b->st($b->adr(self::HANDLER), $sa, 0);
        // SA_SIGINFO | SA_ONSTACK | SA_RESETHAND
        $b->st($b->k($linux ? 0x4 | 0x08000000 | 0x80000000 : 0x40 | 0x1 | 0x4), $sa, $linux ? 136 : 12);
        foreach ([11, $linux ? 7 : 10, 4, 5, 8] as $sig) {
            $b->call('sigaction', [$b->k($sig), $sa, $b->k(0)], false);
        }
        $b->ret();
        return $b->f;
    }

    private function puts(): LirFunc
    {
        $b = new LirBuilder(self::PUTS);
        $p = $b->param();
        $b->call('write', [$b->k(2), $p, $b->call('strlen', [$p])], false);
        $b->ret();
        return $b->f;
    }

    /** A non-negative int in decimal. */
    private function putn(): LirFunc
    {
        $b = new LirBuilder(self::PUTN);
        $v = $b->param();
        $buf = $b->adr(self::BUF);
        $i = $b->k(24);
        $ten = $b->k(10);
        $loop = $b->block();
        $b->at($loop);
        $b->addi($i, -1, $i);
        $d = $b->f->newVreg();
        $b->emit(new LirOp('mod', $d, [$v, $ten], 1));
        $b->emit(new LirOp('div', $v, [$v, $ten], 1));
        $b->stb($b->addi($d, 48), $b->op('add', $buf, $i));
        $done = $b->block();
        $b->cbr('ne', $v, 0, true, $loop, $done);
        $b->at($done);
        $b->call('write', [$b->k(2), $b->op('add', $buf, $i), $b->op('sub', $b->k(24), $i)], false);
        $b->ret();
        return $b->f;
    }

    /**
     * `(pc, back)`: print the frame of `pc` (`back` = 1: a return address, looked up one byte before), its inlined
     * frames first, numbered from {@see N}; answer `(offset in function << 16) | flags`, or -1 when `pc` is no
     * function of the program (printed as `??` only for the faulting pc).
     */
    private function frame(): LirFunc
    {
        $b = $this->b = new LirBuilder(self::FRAME);
        $pc = $b->param();
        $back = $b->param();
        $look = $b->op('sub', $pc, $back);
        $tab = $b->adr(self::FNS);
        $cnt = $b->ld($tab, 0);
        $e = $b->addi($tab, 8);
        $i = $b->k(0);
        $libs = \array_keys(NativeLib::$crash);
        $rowTab = $libs === [] ? -1 : $b->adr(self::ROWS);
        $scTab = $libs === [] ? -1 : $b->adr(self::SCOPES);
        $strTab = $libs === [] ? -1 : $b->adr(self::STR);
        $lib = $libs === [] ? -1 : $b->k(0);
        $loop = $b->block();
        $test = $b->block();
        $miss = $b->block();
        $next = $b->block();
        $found = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, $cnt, false, $miss, $test);
        $b->at($test);
        $w1 = $b->ld($e, 8);
        $rel = $b->op('sub', $look, $b->ld($e, 0));
        $b->cbr('lo', $rel, $this->lo($w1), false, $found, $next);
        $b->at($next);
        $b->addi($e, 40, $e);
        $b->addi($i, 1, $i);
        $b->br($loop);
        // an unknown faulting pc prints as ??; an unknown return address is outside the program (the C start): the end
        $b->at($miss);
        foreach ($libs as $n => $l) {
            $ask = $b->block();
            $past = $b->block();
            $b->cbr('eq', $lib, $n, true, $ask, $past);
            $b->at($ask);
            $h = $b->call((string)$l, []);
            $b->mov($tab, $b->ld($h, 0));
            $b->mov($rowTab, $b->ld($h, 8));
            $b->mov($scTab, $b->ld($h, 16));
            $b->mov($strTab, $b->ld($h, 24));
            $b->mov($cnt, $b->ld($tab, 0));
            $b->addi($tab, 8, $e);
            $b->mov($i, $b->k(0));
            $b->addi($lib, 1, $lib);
            $b->br($loop);
            $b->at($past);
        }
        $top = $b->block();
        $quiet = $b->block();
        $b->cbr('eq', $back, 0, true, $top, $quiet);
        $b->at($top);
        $this->head($this->str('??'));
        $this->say("\n");
        $b->at($quiet);
        $b->ret($b->k(-1));
        $b->at($found);
        $str = $strTab >= 0 ? $strTab : $b->adr(self::STR);
        $w2 = $b->ld($e, 16);
        $w3 = $b->ld($e, 24);
        $rows = $b->op('add', $rowTab >= 0 ? $rowTab : $b->adr(self::ROWS), $this->shl($this->hi($w2), 3));
        $sbase = $b->ld($e, 32);
        $rc = $this->lo($w3);
        $line = $b->k(0);
        $scope = $b->k(0);
        $j = $b->k(0);
        $rloop = $b->block();
        $rtest = $b->block();
        $rtake = $b->block();
        $rdone = $b->block();
        $b->at($rloop);
        $b->cbr('ge', $j, $rc, false, $rdone, $rtest);
        $b->at($rtest);
        $r = $b->op('add', $rows, $this->shl($j, 3));
        $r0 = $b->ld($r, 0);
        $b->cbr('hi', $this->lo($r0), $rel, false, $rdone, $rtake);
        $b->at($rtake);
        $ln = $b->f->newVreg();
        $b->emit(new LirOp('andi', $ln, [$this->hi($r0)], 0xFFFFF));
        $b->mov($line, $ln);
        $ls = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $ls, [$r0], 52));
        $own = $b->block();
        $inl = $b->block();
        $next2 = $b->block();
        $b->cbr('eq', $ls, 0, true, $own, $inl);
        $b->at($own);
        $b->mov($scope, $b->k(0));
        $b->br($next2);
        $b->at($inl);
        $b->mov($scope, $b->op('add', $sbase, $ls));
        $b->at($next2);
        $b->addi($j, 1, $j);
        $b->br($rloop);
        $b->at($rdone);
        // inlined frames, innermost first: each prints at its own line, then its call line belongs to the parent
        $sloop = $b->block();
        $sone = $b->block();
        $own = $b->block();
        $b->at($sloop);
        $b->cbr('eq', $scope, 0, true, $own, $sone);
        $b->at($sone);
        $s = $b->op('add', $scTab >= 0 ? $scTab : $b->adr(self::SCOPES), $this->shl($b->addi($scope, -1), 4));
        $s0 = $b->ld($s, 0);
        $s1 = $b->ld($s, 8);
        $shop = $this->named($str, $this->lo($s0));
        $this->head($b->op('add', $str, $this->lo($s0)));
        // an inlined internal body (stdlib, prelude/native) has no file: printed bare, as when it is not inlined
        $fs = $b->op('add', $str, $this->hi($s0));
        $sat = $b->block();
        $snl = $b->block();
        $b->cbr('eq', $b->ldb($fs), 0, true, $snl, $sat);
        $b->at($sat);
        $this->at($fs, $line);
        $b->br($snl);
        $b->at($snl);
        $this->say("\n");
        $this->past($shop);
        $b->mov($line, $this->lo($s1));
        $b->mov($scope, $this->hi($s1));
        $b->br($sloop);
        $b->at($own);
        $hop = $this->named($str, $this->hi($w1));
        $this->head($b->op('add', $str, $this->hi($w1)));
        $has = $b->block();
        $end = $b->block();
        $b->cbr('ne', $line, 0, true, $has, $end);
        $b->at($has);
        $this->at($b->op('add', $str, $this->lo($w2)), $line);
        $b->at($end);
        $this->say("\n");
        $this->past($hop);
        $b->ret($b->op('orr', $this->shl($rel, 16), $this->hi($w3)));
        return $b->f;
    }

    private function lo(int $w): int
    {
        $d = $this->b->f->newVreg();
        $this->b->emit(new LirOp('andi', $d, [$w], self::M32));
        return $d;
    }

    private function hi(int $w): int
    {
        $d = $this->b->f->newVreg();
        $this->b->emit(new LirOp('lsri', $d, [$w], 32));
        return $d;
    }

    private function shl(int $w, int $k): int
    {
        $d = $this->b->f->newVreg();
        $this->b->emit(new LirOp('lsli', $d, [$w], $k));
        return $d;
    }

    /** `  #n name`, n the next frame number */
    private function head(int $name): void
    {
        $b = $this->b;
        $this->say('  #');
        $at = $b->adr(self::N);
        $n = $b->ld($at, 0);
        $b->call(self::PUTN, [$n], false);
        $b->st($b->addi($n, 1), $at, 0);
        $this->say(' ');
        $this->b->call(self::PUTS, [$name], false);
    }

    /** In a program linking a library: when the name at `$off` of the strings `$str` is empty (a hop's) on to the block answered, {@see past}. */
    private function named(int $str, int $off): ?LirBlock
    {
        if (NativeLib::$crash === []) {
            return null;
        }
        $skip = $this->b->block();
        $go = $this->b->block();
        $this->b->cbr('eq', $this->b->ldb($this->b->op('add', $str, $off)), 0, true, $skip, $go);
        $this->b->at($go);
        return $skip;
    }

    private function past(?LirBlock $skip): void
    {
        if ($skip !== null) {
            $this->b->br($skip);
            $this->b->at($skip);
        }
    }

    /** ` at file:line` */
    private function at(int $file, int $line): void
    {
        $this->say(' at ');
        $this->b->call(self::PUTS, [$file], false);
        $this->say(':');
        $this->b->call(self::PUTN, [$line], false);
    }

    /**
     * `(sig, info, ucontext)`: the faulting pc, then its callers. A function interrupted before its frame pointer is
     * set (a leaf, or the first instructions of the prologue) returns through lr (arm64) / the word at sp (x86_64);
     * every frame above is found from the frame pointer: [fp] the caller's fp, [fp + 8] the return address.
     */
    private function handler(): LirFunc
    {
        $b = $this->b = new LirBuilder(self::HANDLER);
        $linux = Target::$linux;
        $x64 = Target::$x64;
        $sig = $b->param();
        $b->param();
        $uc = $b->param();
        $this->say("PHP native crash: ");
        $done = $b->block();
        foreach ([11 => 'SIGSEGV', ($linux ? 7 : 10) => 'SIGBUS', 4 => 'SIGILL', 5 => 'SIGTRAP', 8 => 'SIGFPE'] as $no => $name) {
            $yes = $b->block();
            $no2 = $b->block();
            $b->cbr('eq', $sig, $no, true, $yes, $no2);
            $b->at($yes);
            $this->say($name);
            $b->br($done);
            $b->at($no2);
        }
        $this->say('signal ');
        $b->call(self::PUTN, [$sig], false);
        $b->at($done);
        $this->say("\n");
        // the interrupted registers: Darwin's ucontext points at its mcontext, Linux embeds it
        $mc = $linux ? $b->addi($uc, $x64 ? 40 : 176) : $b->ld($uc, 48);
        if ($x64) {
            $pc = $b->ld($mc, $linux ? 128 : 144);
            $fp = $b->ld($mc, $linux ? 80 : 64);
            $sp = $b->ld($mc, $linux ? 120 : 72);
            $lr = $b->k(0);
        } else {
            $pc = $b->ld($mc, $linux ? 264 : 272);
            $fp = $b->ld($mc, $linux ? 240 : 248);
            $sp = $b->ld($mc, $linux ? 256 : 264);
            $lr = $b->ld($mc, $linux ? 248 : 256);
        }
        $b->st($b->k(0), $b->adr(self::N), 0);
        $fl = $b->call(self::FRAME, [$pc, $b->k(0)]);
        $known = $b->block();
        $unknown = $b->block();
        $noframe = $b->block();
        $walk = $b->block();
        $b->cbr('lt', $fl, 0, true, $unknown, $known);
        $b->at($unknown);
        if ($x64) {
            $b->br($walk);
        } else {
            $b->call(self::FRAME, [$lr, $b->k(1)], false);
            $b->br($walk);
        }
        $b->at($known);
        $rec = $b->f->newVreg();
        $b->emit(new LirOp('andi', $rec, [$fl], 1));
        $setup = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $setup, [$fl], 8));
        $b->emit(new LirOp('andi', $setup, [$setup], 0xFF));
        $rel = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $rel, [$fl], 16));
        $inside = $b->block();
        $b->cbr('eq', $rec, 0, true, $noframe, $inside);
        $b->at($inside);
        $b->cbr('lo', $rel, $setup, false, $noframe, $walk);
        $b->at($noframe);
        if ($x64) {
            // after `push rbp` (offset >= 1) the return address is one word up
            $ra = $b->f->newVreg();
            $b->mov($ra, $sp);
            $pushed = $b->block();
            $read = $b->block();
            $b->cbr('ne', $rec, 0, true, $pushed, $read);
            $b->at($pushed);
            $top = $b->block();
            $b->cbr('eq', $rel, 0, true, $read, $top);
            $b->at($top);
            $b->addi($sp, 8, $ra);
            $b->br($read);
            $b->at($read);
            $b->call(self::FRAME, [$b->ld($ra, 0), $b->k(1)], false);
        } else {
            $b->call(self::FRAME, [$lr, $b->k(1)], false);
        }
        $b->br($walk);
        $b->at($walk);
        $b->call(self::WALK, [$fp], false);
        // SA_RESETHAND does not reset SIGILL / SIGTRAP (BSD, macOS): the default action set by hand, else returning
        // re-runs the trapping instruction into this handler forever
        $b->call('signal', [$sig, $b->k(0)], false);
        $b->call('raise', [$sig], false);
        $b->ret();
        return $b->f;
    }

    private function walk(bool $shadow): LirFunc
    {
        $b = $this->b = new LirBuilder(self::WALK);
        $fp = $b->param();
        $on = $b->block();
        $off = $b->block();
        $b->cbr('eq', $b->ld($b->adr(self::ON), 0), 0, true, $off, $on);
        $b->at($off);
        $b->ret();
        $b->at($on);
        $loop = $b->block();
        $step = $b->block();
        $more = $b->block();
        $cap = $b->block();
        $over = $b->block();
        $after = $b->block();
        $b->at($loop);
        $al = $b->f->newVreg();
        $b->emit(new LirOp('andi', $al, [$fp], 15));
        $ok = $b->block();
        $b->cbr('ne', $al, 0, true, $after, $ok);
        $b->at($ok);
        $b->cbr('eq', $fp, 0, true, $after, $step);
        $b->at($step);
        $ret = $b->ld($fp, 8);
        $nfp = $b->ld($fp, 0);
        $f2 = $b->call(self::FRAME, [$ret, $b->k(1)]);
        $b->cbr('lt', $f2, 0, true, $after, $more);
        $b->at($more);
        $b->cbr('ls', $nfp, $fp, false, $after, $cap);
        $b->at($cap);
        $b->mov($fp, $nfp);
        $b->cbr('lt', $b->ld($b->adr(self::N), 0), self::MAX_FRAMES, true, $loop, $over);
        $b->at($over);
        $this->say("  ...\n");
        $b->br($after);
        $b->at($after);
        if ($shadow) {
            $this->shadow();
        }
        $b->ret();
        return $b->f;
    }

    /** The shadow stack's PHP frames, innermost first: the callee each frame called and the line it called it from. */
    private function shadow(): void
    {
        $b = $this->b;
        $d = $b->ld($b->adr(ObjectRuntime::BT_DEPTH), 0);
        $any = $b->block();
        $end = $b->block();
        $b->cbr('gt', $d, 0, true, $any, $end);
        $b->at($any);
        $this->say("PHP frames (shadow stack):\n");
        $i = $b->addi($d, -1);
        $k = $b->k(0);
        $bt = $b->adr(ObjectRuntime::BT);
        $loop = $b->block();
        $next = $b->block();
        $b->at($loop);
        $m = $b->f->newVreg();
        $b->emit(new LirOp('andi', $m, [$i], ObjectRuntime::BT_CAP - 1));
        $e = $b->op('add', $bt, $this->shl($m, ObjectRuntime::$btShift));
        $nm = $b->ld($e, 0);
        $this->say('  ');
        $b->call('write', [$b->k(2), $nm, $b->ld($nm, MemoryAbi::STRING_LEN_OFFSET)], false);
        $this->say('() called at line ');
        $b->call(self::PUTN, [$b->ld($e, 8)], false);
        $this->say("\n");
        $b->addi($i, -1, $i);
        $b->addi($k, 1, $k);
        $more = $b->block();
        $b->cbr('lt', $i, 0, true, $end, $more);
        $b->at($more);
        $b->cbr('lt', $k, self::MAX_FRAMES, true, $loop, $next);
        $b->at($next);
        $b->br($end);
        $b->at($end);
    }

    private function intern(string $v): int
    {
        if (!isset($this->strOff[$v])) {
            $this->strOff[$v] = \strlen($this->strs);
            $this->strs .= $v . "\0";
        }
        return $this->strOff[$v];
    }

    /**
     * The embedded table, from the encoded code: every function (in layout order), the rows of those with a source
     * file (`$rows` false: function granularity only — the x86_64 text path, whose assembler relaxes branches),
     * the inline scopes.
     */
    public static function finish(Program $p, Text $t, bool $rows): void
    {
        $d = $p->debug;
        $c = new self();
        $names = $d->names;
        foreach (NativeLib::$linked ? $names : [] as $sym => $_) {
            if (\str_starts_with((string)$sym, Lower::symbol(NativeLib::PREFIX))) {
                $names[$sym] = '';
            }
        }
        foreach (NativeLib::$forwards as $f => $_) {
            $names[Lower::symbol((string)$f)] = '';
        }
        $fns = \pack('P', \count($t->off));
        $rowb = '';
        $scb = '';
        $nrow = 0;
        $nsc = 0;
        /** @var array<int, string> $rel */
        $rel = [];
        foreach ($t->off as $sym => $_) {
            $file = $d->files[$sym] ?? '';
            /** @var array<int, int> $map local scope → global (1-based) */
            $map = [];
            foreach ($d->scopes[$sym] ?? [] as $k => $_s) {
                $map[$k] = ++$nsc;
            }
            foreach ($d->scopes[$sym] ?? [] as $k => [$callee, $parent, $line]) {
                $scb .= \pack('VVVV', $c->intern($names[$callee] ?? $callee), $c->intern(\basename($d->files[$callee] ?? '')), $line, $parent === 0 ? 0 : $map[$parent]);
            }
            $first = $nrow;
            $base = $nsc - \count($map);
            if ($rows && $file !== '') {
                foreach (Dwarf::rows($t, $sym) as [$off, $line, $scope]) {
                    // ponytail: 20-bit lines, 4095 scopes per function; past either the row loses the detail
                    $rowb .= \pack('P', $off | (\min($line, 0xFFFFF) << 32) | (($scope <= 0xFFF ? $scope : 0) << 52));
                    $nrow++;
                }
            }
            $flags = 0;
            foreach ($t->markIn[$sym] ?? [] as $i => $in) {
                $off = $t->markOff[$sym][$i];
                if ($in->op === 'cfi' && $in->sym === 'compact' && ($in->imm >> 24) === (Target::$x64 ? 1 : 4)) {
                    $flags |= 1;
                }
                if ($in->op === 'cfi' && $in->sym === 'cfa' && ($in->r[0] ?? -1) === (Target::$x64 ? X64\Isel::RBP : 29)) {
                    $flags |= ($off & 0xFF) << 8;
                    break;
                }
            }
            $rel[\strlen($fns)] = $sym;
            $fns .= \pack('PVVVVVVP', 0, $t->size[$sym], $c->intern($names[$sym] ?? $sym), $c->intern(\basename($file)), $first, $nrow - $first, $flags, $base);
        }
        $p->ptrData[self::FNS] = $fns;
        $p->relocs[self::FNS] = $rel;
        $p->data[self::ROWS] = $rowb !== '' ? $rowb : \str_repeat("\0", 8);
        $p->data[self::SCOPES] = $scb !== '' ? $scb : \str_repeat("\0", 16);
        $p->data[self::STR] = $c->strs;
        if (NativeLib::$building) {
            $p->ptrData[self::LIB] = \str_repeat("\0", 32);
            $p->relocs[self::LIB] = [0 => self::FNS, 8 => self::ROWS, 16 => self::SCOPES, 24 => self::STR];
        }
    }
}
