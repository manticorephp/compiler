<?php

/**
 * Clocks. All three sit on ONE codegen builtin, `__mir_clock_ns($clock)`, which
 * returns nanoseconds from a POSIX `clock_gettime`. The argument is a LOGICAL
 * clock id — 0 wall-clock, 1 monotonic — because the OS ids disagree
 * (CLOCK_MONOTONIC is 1 on Linux, 6 on Darwin); the emitter maps it to the
 * host's own id. Nanoseconds in an i64 overflow in the year 2262, which the
 * `float` seconds of PHP's own API would lose long before.
 */

/** Wall-clock seconds since the Unix epoch. */
function time(): int
{
    return \intdiv(__mir_clock_ns(0), 1000000000);
}

/**
 * Wall-clock time. `microtime(true)` is float seconds; the default returns
 * PHP's "0.86688700 1720000000" string — the fraction to 8 places, a space,
 * then the whole seconds.
 */
function microtime(bool $as_float = false): mixed
{
    $ns = __mir_clock_ns(0);
    if ($as_float) {
        return (float)$ns / 1000000000.0;
    }
    $sec = \intdiv($ns, 1000000000);
    $frac = (float)($ns - $sec * 1000000000) / 1000000000.0;
    return \sprintf("%.8F %d", $frac, $sec);
}

/**
 * `microtime(true)` (literal) lowers to this so the result is a concrete `float`,
 * not the `mixed` cell the general microtime returns — otherwise
 * `microtime(true) - microtime(true)` is cell−cell, which the arithmetic path
 * treats as int and truncates both floats (→ int(0)). See InlineClosures.
 */
function __mc_microtime_f(): float
{
    return (float)__mir_clock_ns(0) / 1000000000.0;
}

/**
 * Monotonic float seconds from an arbitrary origin — the clock every timeout,
 * deadline and backoff measures with. The wall clock steps (NTP, `date -s`): a
 * step back stalls every timer by its size, a step forward fires them all at once.
 */
function __mc_monotonic_f(): float
{
    return (float)__mir_clock_ns(1) / 1000000000.0;
}

/** `hrtime(true)` (literal) lowers here — a concrete int (nanoseconds). */
function __mc_hrtime_i(): int
{
    return __mir_clock_ns(1);
}

/**
 * Suspend execution for $seconds. Returns 0 (php returns the remaining seconds
 * only when a signal cut the sleep short, which the blocked-and-reaped signal
 * model never does).
 *
 * Under a scheduler this suspends the FIBER, not the process — see
 * {@see __mc_async_sleep()}.
 */
function sleep(int $seconds): int
{
    if ($seconds < 0 || $seconds > 4294967295) {
        throw new \ValueError('sleep(): Argument #1 ($seconds) must be between 0 and 4294967295');
    }
    if (!\__mc_async_sleep((float)$seconds)) {
        \Runtime\Libc\sys_usleep($seconds * 1000000);
    }
    return 0;
}

/** Suspend execution for $microseconds (libc usleep, or a fiber park). */
function usleep(int $microseconds): void
{
    if ($microseconds < 0 || $microseconds > 4294967295) {
        throw new \ValueError('usleep(): Argument #1 ($microseconds) must be between 0 and 4294967295');
    }
    if (!\__mc_async_sleep((float)$microseconds / 1000000.0)) {
        \Runtime\Libc\sys_usleep($microseconds);
    }
}

/**
 * Park the CURRENT FIBER for $seconds when a scheduler is driving it, so plain
 * `sleep()`/`usleep()` — the shape every retry/backoff loop in third-party code
 * is written in — stops freezing every other task. Returns false when there is
 * no scheduler, and the caller falls back to the libc sleep.
 *
 * The scheduler's own idle `usleep()` runs OUTSIDE any fiber, and
 * AsyncHook::active() requires \Fiber::getCurrent(), so this cannot recurse into
 * the loop it is called from.
 */
function __mc_async_sleep(float $seconds): bool
{
    if (!\Runtime\AsyncHook::active()) {
        return false;
    }
    $h = \Runtime\AsyncHook::sleeper();
    if ($h === null) {
        return false;
    }
    $h($seconds);
    return true;
}

/**
 * Delay for $seconds + $nanoseconds (libc nanosleep). Returns true on success.
 * (php also returns a [seconds, nanoseconds] remainder on EINTR — a signal
 * mid-sleep, which we do not surface here.)
 */
function time_nanosleep(int $seconds, int $nanoseconds): bool
{
    if (\__mc_async_sleep((float)$seconds + (float)$nanoseconds / 1000000000.0)) {
        return true;
    }
    $req = \Runtime\Libc\calloc(1, 16);          // struct timespec {tv_sec@0; tv_nsec@8}
    \poke_i64($req, 0, $seconds);
    \poke_i64($req, 8, $nanoseconds);
    $rc = \Runtime\Libc\sys_nanosleep($req, \int_to_ptr(0));
    \Runtime\Libc\free($req);
    return $rc === 0;
}

/** Sleep until the wall-clock $timestamp. false (php warns) if it is in the past. */
function time_sleep_until(float $timestamp): bool
{
    $delta = $timestamp - \__mc_microtime_f();
    if ($delta <= 0.0) {
        return false;
    }
    $sec = (int)$delta;
    $nsec = (int)(($delta - (float)$sec) * 1000000000.0);
    return \time_nanosleep($sec, $nsec);
}

/**
 * The MONOTONIC clock — the one to measure an elapsed interval with (the wall
 * clock can step). `hrtime(true)` is nanoseconds as an int; the default is
 * PHP's [seconds, nanoseconds] pair.
 * @return int|int[]
 */
function hrtime(bool $as_number = false): mixed
{
    $ns = __mir_clock_ns(1);
    if ($as_number) {
        return $ns;
    }
    $sec = \intdiv($ns, 1000000000);
    return [$sec, $ns - $sec * 1000000000];
}
