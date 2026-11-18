<?php

// Native-backend runtime in PHP: register_shutdown_function's queue (routed here, Lower::ROUTES) and its drain,
// run once on every way out (the end of the main script, exit(), an uncaught exception: Runtime::uncaught), and
// exit()'s argument of a type known only at run time.

final class __NatShutdown
{
    /** @var mixed[] */
    public static array $q = [];
    /** @var mixed[] */
    public static array $args = [];
    public static bool $ran = false;
}

function __nat_register_shutdown(mixed $callback, mixed ...$args): bool
{
    if (!is_callable($callback)) {
        throw new TypeError('register_shutdown_function(): Argument #1 ($callback) must be a valid callback, ' . (is_string($callback) ? 'function "' . $callback . '" not found or invalid function name' : 'no array or string given'));
    }
    __NatShutdown::$q[] = $callback;
    __NatShutdown::$args[] = $args;
    return true;
}

/**
 * Run the queue in order, one registered while it runs included. A throw goes to the exception handler and the queue
 * carries on; with none set it leaves (php: fatal, the rest skipped).
 */
function __nat_shutdown(): void
{
    if (__NatShutdown::$ran) {
        return;
    }
    __NatShutdown::$ran = true;
    for ($i = 0; $i < count(__NatShutdown::$q); $i++) {
        $cb = __NatShutdown::$q[$i];
        /** @var mixed[] $a */
        $a = __NatShutdown::$args[$i];
        try {
            $cb(...$a);
        } catch (Throwable $e) {
            if (!__nat_xh_call($e)) {
                throw $e;
            }
        }
    }
}

function __nat_exit_arg(mixed $status): int
{
    if (is_string($status)) {
        echo $status;
        return 0;
    }
    return (int)$status;
}
