<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The blocking-offload worker of the async engine, natively (the LLVM path's `EmitLlvmModule::offloadRuntime`):
 * `__mc_pool_start(submitFd, doneFd)` starts one detached pthread that reads job pointers from `submitFd`, runs the
 * blocking libc call the job names (MemoryAbi::OFFLOAD_*), stores its widened result and errno into the job and writes
 * the pointer back to `doneFd`, which the scheduler's reactor watches (Stdlib/Offload.php). The worker touches no PHP
 * value: jobs are calloc'd records, arguments C pointers the submitting fiber keeps alive until the job is done.
 * Machine code on a thread of its own: it clears the pending-exception register first and calls libc only.
 */
final class OffloadRuntime
{
    public const START = '__nrt_x_pool_start';
    private const WORKER = '__nrt_x_pool_worker';
    private const READDIR_NAME = '__nrt_x_pool_readdir_name';
    private const SCANDIR = '__nrt_x_pool_scandir';

    /** op code → [libc symbol, argument kinds (p pointer / i int / w 32-bit int / k:N constant), C return: p / i (int) / l (long)] */
    private const OPS = [
        MemoryAbi::OFFLOAD_OP_FOPEN => ['fopen', ['p', 'p'], 'p'],
        MemoryAbi::OFFLOAD_OP_FREAD => ['fread', ['p', 'k:1', 'i', 'p'], 'l'],
        MemoryAbi::OFFLOAD_OP_FWRITE => ['fwrite', ['p', 'k:1', 'i', 'p'], 'l'],
        MemoryAbi::OFFLOAD_OP_FFLUSH => ['fflush', ['p'], 'i'],
        MemoryAbi::OFFLOAD_OP_FCLOSE => ['fclose', ['p'], 'i'],
        MemoryAbi::OFFLOAD_OP_FSYNC => ['fsync', ['w'], 'i'],
        MemoryAbi::OFFLOAD_OP_STAT => ['stat', ['p', 'p'], 'i'],
        MemoryAbi::OFFLOAD_OP_LSTAT => ['lstat', ['p', 'p'], 'i'],
        MemoryAbi::OFFLOAD_OP_OPENDIR => ['opendir', ['p'], 'p'],
        MemoryAbi::OFFLOAD_OP_READDIR => ['readdir', ['p'], 'p'],
        MemoryAbi::OFFLOAD_OP_CLOSEDIR => ['closedir', ['p'], 'i'],
        MemoryAbi::OFFLOAD_OP_UNLINK => ['unlink', ['p'], 'i'],
        MemoryAbi::OFFLOAD_OP_RENAME => ['rename', ['p', 'p'], 'i'],
        MemoryAbi::OFFLOAD_OP_MKDIR => ['mkdir', ['p', 'w'], 'i'],
        MemoryAbi::OFFLOAD_OP_RMDIR => ['rmdir', ['p'], 'i'],
        MemoryAbi::OFFLOAD_OP_GETADDRINFO => ['getaddrinfo', ['p', 'p', 'p', 'p'], 'i'],
        MemoryAbi::OFFLOAD_OP_OPEN => ['open', ['p', 'w', 'w'], 'i'],
        MemoryAbi::OFFLOAD_OP_READDIR_NAME => [self::READDIR_NAME, ['p', 'p', 'i'], 'l'],
        MemoryAbi::OFFLOAD_OP_SCANDIR => [self::SCANDIR, ['p', 'p'], 'l'],
    ];

    public static function owns(string $name): bool
    {
        return \str_starts_with($name, '__nrt_x_pool_');
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::START) {
            $this->start($b);
        } elseif ($name === self::WORKER) {
            $this->worker($b);
        } elseif ($name === self::READDIR_NAME) {
            $this->readdirName($b);
        } elseif ($name === self::SCANDIR) {
            $this->scandir($b);
        } else {
            throw new \LogicException('native runtime: no offload helper ' . $name);
        }
    }

    /** `start(submitFd, doneFd)` → 0, or pthread_create's error. The thread is born with every signal blocked. */
    private function start(LirBuilder $b): void
    {
        $sub = $b->param();
        $done = $b->param();
        $linux = Target::$linux;
        $arg = $b->call('malloc', [$b->k(16)]);
        $b->st($sub, $arg, 0);
        $b->st($done, $arg, 8);
        // pthread_attr_t and sigset_t: 128 bytes each is room for both libcs (glibc sigset_t), pthread_t 8
        $buf = $b->call('calloc', [$b->k(1), $b->k(512)]);
        $attr = $buf;
        $all = $b->addi($buf, 128);
        $old = $b->addi($buf, 256);
        $tid = $b->addi($buf, 384);
        $b->call('pthread_attr_init', [$attr], false);
        $b->call('pthread_attr_setstacksize', [$attr, $b->k(524288)], false);
        // PTHREAD_CREATE_DETACHED: 2 on Darwin, 1 on glibc
        $b->call('pthread_attr_setdetachstate', [$attr, $b->k($linux ? 1 : 2)], false);
        $b->call('sigfillset', [$all], false);
        // SIG_BLOCK / SIG_SETMASK: 1 / 3 on Darwin, 0 / 2 on Linux
        $b->call('pthread_sigmask', [$b->k($linux ? 0 : 1), $all, $old], false);
        $rc = $b->callInt32('pthread_create', [$tid, $attr, $b->adr(self::WORKER), $arg]);
        $b->call('pthread_sigmask', [$b->k($linux ? 2 : 3), $old, $b->k(0)], false);
        $b->call('pthread_attr_destroy', [$attr], false);
        $b->call('free', [$buf], false);
        $bad = $b->block();
        $ok = $b->block();
        $b->cbr('ne', $rc, 0, true, $bad, $ok);
        $b->at($bad);
        $b->call('free', [$arg], false);
        $b->at($ok);
        $b->ret($rc);
    }

    /** The thread: read a job, run it, store result and errno, write it back; leaves when either pipe fails. */
    private function worker(LirBuilder $b): void
    {
        $arg = $b->param();
        $b->setexc($b->k(0));
        $sub = $b->ld($arg, 0);
        $done = $b->ld($arg, 8);
        $b->call('free', [$arg], false);
        // the job slot and the signal set
        $mem = $b->call('calloc', [$b->k(1), $b->k(136)]);
        $slot = $mem;
        $set = $b->addi($mem, 8);
        $b->call('sigfillset', [$set], false);
        $b->call('pthread_sigmask', [$b->k(Target::$linux ? 0 : 1), $set, $b->k(0)], false);
        $ep = $b->call(Target::errnoFn(), []);
        $loop = $b->block();
        $rderr = $b->block();
        $run = $b->block();
        $store = $b->block();
        $post = $b->block();
        $werr = $b->block();
        $exit = $b->block();
        $b->at($loop);
        $n = $b->call('read', [$sub, $slot, $b->k(8)]);
        $b->cbr('eq', $n, 8, true, $run, $rderr);
        $b->at($rderr);
        $intr = $b->block();
        $b->cbr('lt', $n, 0, true, $intr, $exit);
        $b->at($intr);
        $b->cbr('eq', $this->ld32($b, $ep), 4, true, $loop, $exit);
        $b->at($run);
        $job = $b->ld($slot, 0);
        $op = $b->ld($job, MemoryAbi::OFFLOAD_OP);
        // errno cleared first: readdir's end of directory is NULL with errno 0
        $b->stb($b->k(0), $ep);
        $b->stb($b->k(0), $b->addi($ep, 1));
        $b->stb($b->k(0), $b->addi($ep, 2));
        $b->stb($b->k(0), $b->addi($ep, 3));
        $ret = $b->k(-1);
        $retv = $b->f->newVreg();
        $b->mov($retv, $ret);
        // NOP echoes its first argument (the LLVM pool worker's liveness probe)
        $nop = $b->block();
        $next = $b->block();
        $b->cbr('eq', $op, MemoryAbi::OFFLOAD_OP_NOP, true, $nop, $next);
        $b->at($nop);
        $b->mov($retv, $b->ld($job, MemoryAbi::OFFLOAD_ARG0));
        $b->br($store);
        foreach (self::OPS as $code => [$sym, $kinds, $rk]) {
            $b->at($next);
            $hit = $b->block();
            $next = $b->block();
            $b->cbr('eq', $op, $code, true, $hit, $next);
            $b->at($hit);
            /** @var int[] $args */
            $args = [];
            $ai = 0;
            foreach ($kinds as $k) {
                if (\str_starts_with($k, 'k:')) {
                    $args[] = $b->k((int)\substr($k, 2));
                    continue;
                }
                $a = $b->ld($job, MemoryAbi::OFFLOAD_ARG0 + 8 * $ai++);
                if ($k === 'w') {
                    $a = $this->sext32($b, $a);
                }
                $args[] = $a;
            }
            if ($sym === 'open') {
                // variadic: the mode is the third, variadic argument
                $r = $this->sext32($b, $b->call($sym, $args, true, 2));
            } else {
                $r = $rk === 'i' ? $b->callInt32($sym, $args) : $b->call($sym, $args);
            }
            $b->mov($retv, $r);
            $b->br($store);
        }
        $b->at($next);
        $b->br($store);
        $b->at($store);
        $b->st($retv, $job, MemoryAbi::OFFLOAD_RET);
        $b->st($this->ld32($b, $ep), $job, MemoryAbi::OFFLOAD_ERR);
        $b->br($post);
        $b->at($post);
        $wn = $b->call('write', [$done, $slot, $b->k(8)]);
        $b->cbr('eq', $wn, 8, true, $loop, $werr);
        $b->at($werr);
        $b->cbr('eq', $this->ld32($b, $ep), 4, true, $post, $exit);
        $b->at($exit);
        $b->call('free', [$mem], false);
        $b->ret($b->k(0));
    }

    /** `readdir_name(dir, buf, cap)` → the next entry's name copied NUL-terminated into buf (clipped to cap - 1), its length; -1 at the end. */
    private function readdirName(LirBuilder $b): void
    {
        $dir = $b->param();
        $buf = $b->param();
        $cap = $b->param();
        $e = $b->call('readdir', [$dir]);
        $end = $b->block();
        $got = $b->block();
        $b->cbr('eq', $e, 0, true, $end, $got);
        $b->at($end);
        $b->ret($b->k(-1));
        $b->at($got);
        $nm = $b->addi($e, self::dnameOff());
        $len = $b->call('strlen', [$nm]);
        $lim = $b->addi($cap, -1);
        $n = $b->f->newVreg();
        $b->mov($n, $len);
        $clip = $b->block();
        $copy = $b->block();
        $b->cbr('hi', $len, $lim, false, $clip, $copy);
        $b->at($clip);
        $b->mov($n, $lim);
        $b->at($copy);
        $b->call('memcpy', [$buf, $nm, $n], false);
        $b->stb($b->k(0), $b->op('add', $buf, $n));
        $b->ret($n);
    }

    /** `scandir(path, slot)` → every name, each NUL-ended, in a malloc'd buffer stored at slot; its length, or -1 (errno ENOMEM when it cannot grow). */
    private function scandir(LirBuilder $b): void
    {
        $path = $b->param();
        $slotP = $b->param();
        $d = $b->call('opendir', [$path]);
        $fail = $b->block();
        $open = $b->block();
        $b->cbr('eq', $d, 0, true, $fail, $open);
        $b->at($fail);
        $b->ret($b->k(-1));
        $b->at($open);
        $buf = $b->f->newVreg();
        $cap = $b->f->newVreg();
        $used = $b->f->newVreg();
        $b->mov($buf, $b->call('malloc', [$b->k(4096)]));
        $b->mov($cap, $b->k(4096));
        $b->mov($used, $b->k(0));
        $nomem = $b->block();
        $loop = $b->block();
        $b->cbr('eq', $buf, 0, true, $nomem, $loop);
        $b->at($loop);
        $e = $b->call('readdir', [$d]);
        $done = $b->block();
        $ent = $b->block();
        $b->cbr('eq', $e, 0, true, $done, $ent);
        $b->at($ent);
        $nm = $b->addi($e, self::dnameOff());
        $len1 = $b->addi($b->call('strlen', [$nm]), 1);
        $need = $b->op('add', $used, $len1);
        $copy = $b->block();
        $grow = $b->block();
        $b->cbr('ls', $need, $cap, false, $copy, $grow);
        $b->at($grow);
        $nc = $b->op('shl', $cap, $b->k(1));
        $big = $b->block();
        $re = $b->block();
        $b->cbr('lo', $nc, $need, false, $big, $re);
        $b->at($big);
        $b->mov($nc, $need);
        $b->at($re);
        $gb = $b->call('realloc', [$buf, $nc]);
        $gfail = $b->block();
        $gok = $b->block();
        $b->cbr('eq', $gb, 0, true, $gfail, $gok);
        $b->at($gfail);
        $b->call('free', [$buf], false);
        $b->br($nomem);
        $b->at($gok);
        $b->mov($buf, $gb);
        $b->mov($cap, $nc);
        $b->br($copy);
        $b->at($copy);
        $b->call('memcpy', [$b->op('add', $buf, $used), $nm, $len1], false);
        $b->mov($used, $need);
        $b->br($loop);
        $b->at($nomem);
        $b->call('closedir', [$d], false);
        $ep = $b->call(Target::errnoFn(), []);
        $b->stb($b->k(12), $ep);
        $b->stb($b->k(0), $b->addi($ep, 1));
        $b->stb($b->k(0), $b->addi($ep, 2));
        $b->stb($b->k(0), $b->addi($ep, 3));
        $b->ret($b->k(-1));
        $b->at($done);
        $b->call('closedir', [$d], false);
        $b->st($buf, $slotP, 0);
        $b->ret($used);
    }

    /** d_name's offset in a dirent: 21 on Darwin, 19 on glibc / musl. */
    private static function dnameOff(): int
    {
        return Target::$linux ? 19 : 21;
    }

    /** The C int at `$p` (errno), bytewise little-endian, sign-extended. */
    private function ld32(LirBuilder $b, int $p): int
    {
        $w = $b->ldb($p);
        for ($i = 1; $i < 4; $i++) {
            $w = $b->op('orr', $w, $b->op('shl', $b->ldb($b->addi($p, $i)), $b->k(8 * $i)));
        }
        return $this->sext32($b, $w);
    }

    private function sext32(LirBuilder $b, int $v): int
    {
        return $b->op('sar', $b->op('shl', $v, $b->k(32)), $b->k(32));
    }
}
