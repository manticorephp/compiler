<?php

// Native-backend \Fiber (docs/design/native/fibers.md): php's zend_fibers.c over the native builtins below
// (Native\LowerFibers::FIB_NAT; their bodies only give the front end types). The LLVM path's prelude/fiber.php is the
// model; this one carries php 8.5's FiberError messages and its destruction (a suspended fiber is unwound: catch
// blocks do not see it, finally blocks run, locals are released).
//
// A context is the stack pointer of a suspended stack (FiberRuntime): __nat_fib_jump($to) switches to it and returns,
// when something switches back, the context of whoever did. Each fiber also has a state area (arena, shadow stack):
// every switch saves the leaving side's and loads the entering side's. State: 0 init, 1 running, 2 suspended,
// 3 returned, 4 threw.

function __nat_fib_stack(int $len): int { return $len; }
function __nat_fib_unstack(int $base, int $len): void { }
function __nat_fib_make(int $top, Fiber $f): int { __nat_fib_run($f, 0); return $top; }
function __nat_fib_jump(int $to): int { return $to; }
function __nat_fib_ctx(): int { return 0; }
function __nat_fib_unctx(int $c): void { }
function __nat_fib_main(): int { return 0; }
function __nat_fib_save(int $c): void { }
function __nat_fib_load(int $c): void { }
function __nat_fib_cur(): ?Fiber { return null; }
function __nat_fib_set(?Fiber $f): void { }
function __nat_fib_kill(): Throwable { return new Error(''); }
function __nat_fib_env(): int { return 0; }
function __nat_fib_in(): bool { return false; }
function __nat_fib_suspend(mixed $v): mixed { return $v; }

/** The first switch into a fiber lands here (FiberRuntime::START): runs it, then leaves its stack for good. */
function __nat_fib_run(Fiber $f, int $from): void
{
    $f->natRun($from);
}

final class FiberError extends Error
{
}

#[\Manticore\Attr\CompareNone]
final class Fiber
{
    private $callable;
    /** @var array */
    private array $args = [];
    private int $state = 0;
    /** the context to switch to: this fiber's while it is suspended, unused while it runs */
    private int $ctx = 0;
    /** while it runs: the context of whoever switched in */
    private int $from = 0;
    private int $stack = 0;
    private int $stackLen = 0;
    /** this fiber's state area */
    private int $save = 0;
    /** the state area of whoever switched in (main's or an outer fiber's) */
    private int $fromSave = 0;
    private bool $killing = false;
    private mixed $valueIn = null;
    private mixed $valueOut = null;
    private mixed $ret = null;
    private ?Throwable $pending = null;
    private ?Throwable $inject = null;

    public function __construct(callable $callback)
    {
        $this->callable = $callback;
    }

    public function start(mixed ...$args): mixed
    {
        if ($this->state !== 0) {
            throw new FiberError('Cannot start a fiber that has already been started');
        }
        $len = self::stackSize();
        $base = __nat_fib_stack($len);
        if ($base === 0) {
            throw new FiberError('Fiber stack allocation failed (' . (string)$len . ' bytes)');
        }
        $this->save = __nat_fib_ctx();
        if ($this->save === 0) {
            __nat_fib_unstack($base, $len);
            throw new FiberError('Fiber context allocation failed');
        }
        $this->stack = $base;
        $this->stackLen = $len;
        $this->args = $args;
        $this->ctx = __nat_fib_make($base + $len, $this);
        return $this->enter();
    }

    public function resume(mixed $value = null): mixed
    {
        if ($this->state !== 2) {
            throw new FiberError('Cannot resume a fiber that is not suspended');
        }
        $this->valueIn = $value;
        return $this->enter();
    }

    public function throw(Throwable $exception): mixed
    {
        if ($this->state !== 2) {
            throw new FiberError('Cannot resume a fiber that is not suspended');
        }
        $this->inject = $exception;
        return $this->enter();
    }

    /** Switch into this fiber until it suspends or ends; its uncaught exception is raised here. */
    private function enter(): mixed
    {
        $this->state = 1;
        $prev = __nat_fib_cur();
        $this->fromSave = $prev === null ? __nat_fib_main() : $prev->save;
        __nat_fib_set($this);
        __nat_fib_save($this->fromSave);
        __nat_fib_load($this->save);
        $this->ctx = __nat_fib_jump($this->ctx);
        __nat_fib_set($prev);
        if ($this->pending !== null) {
            $e = $this->pending;
            $this->pending = null;
            throw $e;
        }
        $v = $this->valueOut;
        $this->valueOut = null;
        return $v;
    }

    /** On the fiber's own stack ({@see __nat_fib_run}). Never returns: the last switch abandons the stack. */
    public function natRun(int $from): void
    {
        $this->from = $from;
        try {
            $this->ret = $this->natCall();
            $this->state = 3;
        } catch (Throwable $e) {
            $this->pending = $e;
            unset($e);
            $this->state = 4;
        } finally {
            // also reached by the destroy marker (catch blocks let it pass): the fiber is done either way
            if ($this->state === 1) {
                $this->state = 3;
            }
            $this->callable = null;
            __nat_fib_save($this->save);
            __nat_fib_load($this->fromSave);
            __nat_fib_jump($this->from);
        }
    }

    private function natCall(): mixed
    {
        $cb = $this->callable;
        $a = $this->args;
        $this->args = [];
        return $cb(...$a);
    }

    public static function suspend(mixed $value = null): mixed
    {
        if (!__nat_fib_in()) {
            throw new FiberError('Cannot suspend outside of a fiber');
        }
        return __nat_fib_suspend($value);
    }

    /** On the running fiber, through __nat_fib_suspend (a borrowed receiver). */
    public function natSuspend(mixed $value): mixed
    {
        if ($this->killing) {
            throw new FiberError('Cannot suspend in a force-closed fiber');
        }
        $this->valueOut = $value;
        $this->state = 2;
        __nat_fib_save($this->save);
        __nat_fib_load($this->fromSave);
        $this->from = __nat_fib_jump($this->from);
        if ($this->inject !== null) {
            $e = $this->inject;
            $this->inject = null;
            throw $e;
        }
        $v = $this->valueIn;
        $this->valueIn = null;
        return $v;
    }

    public function getReturn(): mixed
    {
        if ($this->state === 3) {
            return $this->ret;
        }
        if ($this->state === 4) {
            throw new FiberError('Cannot get fiber return value: The fiber threw an exception');
        }
        if ($this->state === 0) {
            throw new FiberError('Cannot get fiber return value: The fiber has not been started');
        }
        throw new FiberError('Cannot get fiber return value: The fiber has not returned');
    }

    public function isStarted(): bool { return $this->state !== 0; }
    public function isSuspended(): bool { return $this->state === 2; }
    public function isRunning(): bool { return $this->state === 1; }
    public function isTerminated(): bool { return $this->state >= 3; }

    public static function getCurrent(): ?Fiber
    {
        return __nat_fib_cur();
    }

    /** Bytes of stack per fiber: MANTICORE_FIBER_STACK, else 1 MiB (the LLVM path's knob and default, prelude/fiber.php). */
    private static int $stackBytes = 0;

    public static function stackSize(): int
    {
        if (self::$stackBytes === 0) {
            $env = __nat_fib_env();
            $want = $env > 0 ? $env : 1048576;
            self::$stackBytes = self::clampStack($want);
        }
        return self::$stackBytes;
    }

    /** SUPERSET (prelude/fiber.php): the stack size of fibers started after the call. */
    public static function setStackSize(int $bytes): void
    {
        self::$stackBytes = self::clampStack($bytes);
    }

    private static function clampStack(int $bytes): int
    {
        if ($bytes < 65536) {
            $bytes = 65536;
        }
        $rem = $bytes % 16384;
        return $rem === 0 ? $bytes : $bytes + 16384 - $rem;
    }

    /** SUPERSET (prelude/fiber.php, used by the async scheduler): give a terminated fiber's stack back now. */
    public function reclaim(): void
    {
        if ($this->state >= 3) {
            $this->free();
        }
    }

    private function free(): void
    {
        if ($this->stack !== 0) {
            __nat_fib_unstack($this->stack, $this->stackLen);
            $this->stack = 0;
            __nat_fib_unctx($this->save);
            $this->save = 0;
        }
    }

    public function __destruct()
    {
        if ($this->state === 2) {
            // php unwinds a suspended fiber: the destroy marker raised at its suspension point
            $this->killing = true;
            $this->inject = __nat_fib_kill();
            $this->enter();
        }
        if ($this->state !== 1) {
            $this->free();
        }
    }
}
