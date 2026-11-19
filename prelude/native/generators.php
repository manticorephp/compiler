<?php

// Native-backend generators (docs/design/native/generators.md). A generator object is a pooled native object of
// class Generator, one descriptor per generator function: the header, then the words
//   0 resume fn, 1 state (0 not started, k suspended at yield k, -1 finished), 2 flags (1 running,
//   2 at the first yield, 4 returned, 8 yields by reference), 3 current (cell), 4 key (cell), 5 largest integer key, 6 sent (cell),
//   7 return value (cell), 8 exception to raise at the yield (or the destroy marker),
// then the frame: the values live across a yield (Native\LowerGenerators). The functions up to __nat_gen_run are
// native builtins (Lower::GEN_NAT); their bodies only give the front end their types.

function __nat_gen_w(Generator $g, int $i): int { return $i; }
function __nat_gen_sw(Generator $g, int $i, int $v): void { }
function __nat_gen_c(Generator $g, int $i): mixed { return $i === 0 ? $g : $i; }
function __nat_gen_sc(Generator $g, int $i, mixed $v): void { }
function __nat_gen_sexc(Generator $g, Throwable $e): void { }
function __nat_gen_run(Generator $g): void { }
function __nat_gen_own(Generator $g): Generator { return $g; }
function __nat_gen_retb(Generator $g): mixed { return $g; }

/** `yield from` an array (Native\LowerGenerators::genYieldFrom): its keys and values; the expression is null. */
function __nat_yf_arr(array $a): Generator
{
    foreach ($a as $k => $v) {
        yield $k => $v;
    }
}

/** php's zend_generator_resume: one step of the body, unless it is finished or running. */
function __nat_gen_go(Generator $g): void
{
    $f = __nat_gen_w($g, 2);
    if (($f & 1) !== 0) {
        throw new Error('Cannot resume an already running generator');
    }
    if (__nat_gen_w($g, 1) < 0) {
        return;
    }
    __nat_gen_sw($g, 2, ($f & ~2) | 1);
    __nat_gen_run($g);
}

/** php's zend_generator_ensure_initialized: a generator nobody started runs to its first yield. */
function __nat_gen_init(Generator $g): void
{
    if (__nat_gen_w($g, 1) === 0) {
        __nat_gen_go($g);
        __nat_gen_sw($g, 2, __nat_gen_w($g, 2) | 2);
    }
}

final class Generator implements Iterator
{
    public function current(): mixed
    {
        __nat_gen_init($this);
        return __nat_gen_w($this, 1) >= 0 ? __nat_gen_c($this, 3) : null;
    }

    public function key(): mixed
    {
        __nat_gen_init($this);
        return __nat_gen_w($this, 1) >= 0 ? __nat_gen_c($this, 4) : null;
    }

    public function next(): void
    {
        __nat_gen_init($this);
        __nat_gen_go($this);
    }

    public function valid(): bool
    {
        __nat_gen_init($this);
        return __nat_gen_w($this, 1) >= 0;
    }

    public function rewind(): void
    {
        __nat_gen_init($this);
        if ((__nat_gen_w($this, 2) & 2) === 0) {
            throw new Exception('Cannot rewind a generator that was already run');
        }
    }

    public function send(mixed $value): mixed
    {
        __nat_gen_init($this);
        if (__nat_gen_w($this, 1) < 0) {
            return null;
        }
        if ((__nat_gen_w($this, 2) & 1) === 0) {
            __nat_gen_sc($this, 6, $value);
        }
        __nat_gen_go($this);
        return __nat_gen_w($this, 1) >= 0 ? __nat_gen_c($this, 3) : null;
    }

    public function throw(Throwable $exception): mixed
    {
        __nat_gen_init($this);
        if (__nat_gen_w($this, 1) < 0) {
            throw $exception;
        }
        if ((__nat_gen_w($this, 2) & 1) !== 0) {
            throw new Error('Cannot resume an already running generator');
        }
        __nat_gen_sexc($this, $exception);
        __nat_gen_go($this);
        return __nat_gen_w($this, 1) >= 0 ? __nat_gen_c($this, 3) : null;
    }

    public function getReturn(): mixed
    {
        __nat_gen_init($this);
        if ((__nat_gen_w($this, 2) & 4) === 0) {
            throw new Exception("Cannot get return value of a generator that hasn't returned");
        }
        return __nat_gen_c($this, 7);
    }

    /** `foreach` over a generator: php's get_iterator, then rewind. */
    public function __nat_fe(): void
    {
        if (__nat_gen_w($this, 1) < 0) {
            throw new Exception('Cannot traverse an already closed generator');
        }
        $this->rewind();
    }

    /** `foreach (… as &$v)` over a generator: php's get_iterator by reference, then rewind. */
    public function __nat_fe_ref(): void
    {
        if (__nat_gen_w($this, 1) < 0) {
            throw new Exception('Cannot traverse an already closed generator');
        }
        if ((__nat_gen_w($this, 2) & 8) === 0) {
            throw new Exception('You can only iterate a generator by-reference if it declared that it yields by-reference');
        }
        $this->rewind();
    }

    /** `yield from` a generator: it goes on from where it is (php's zend_generator_yield_from). */
    public function __nat_yf(): void
    {
        $f = __nat_gen_w($this, 2);
        if (__nat_gen_w($this, 1) < 0 && ($f & 4) === 0) {
            throw new Error('Generator passed to yield from was aborted without proper return and is unable to continue');
        }
        if (($f & 1) !== 0) {
            throw new Error('Impossible to yield from the Generator being currently run');
        }
        __nat_gen_init($this);
    }
}
