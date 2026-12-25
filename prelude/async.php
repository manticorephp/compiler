<?php
// Async\ — green threads with structured concurrency. Cheap stackful fibers
// multiplexed by a cooperative scheduler over an Io\Poll reactor (kqueue/epoll)
// and a timer heap. Blocking-LOOKING I/O that transparently suspends: the
// netpoller seam (\Runtime\AsyncHook) lets the ordinary stdlib stream layer —
// fread/fwrite/stream_socket_accept/fclose, and everything above them — park the
// calling fiber instead of the process.
//
// The concurrency MODEL is Go's (cheap tasks, channels, a netpoller). The
// SPELLING is PHP's: objects instead of multi-return tuples, `foreach` instead
// of a comma-ok loop, typed exceptions instead of sentinels, plain streams
// instead of a hand-rolled fd layer.
//
// DEMAND-GATED (Main.php): a program that never names Async\ carries none of it.
// Pulls in \Fiber and Io\Poll, so the gate forces those two on as well.
//
// STRUCTURED, by construction:
//   - every task is owned by a scope (TaskGroup); async() opens an implicit ROOT
//     scope, so a top-level spawn() is still owned — no fire-and-forget;
//   - a scope does not close until every child has settled;
//   - the first child failure CANCELS its siblings for real and propagates out;
//   - cancellation is STICKY: once requested it is re-raised at EVERY suspend
//     point, so a blanket `catch` cannot pin a scope open (use shield() for
//     cleanup that must itself suspend);
//   - a failure nobody claimed is escalated to the owning scope, never dropped;
//   - if the loop runs out of work while tasks are still parked, that is a
//     DEADLOCK and it is reported, not silently exited.
//
// ⚠ NOT async: regular-FILE I/O. O_NONBLOCK is a no-op for regular files on both
// Linux and macOS, and there is no thread pool / aio / io_uring here, so
// file_get_contents('/path'), fopen()+fread() on a KIND_FILE handle and friends
// block the whole loop. Network I/O (connect, TLS handshake, read, write,
// accept) is async; getaddrinfo is still synchronous.
//
// ★ THE INVARIANT WORTH KNOWING: the scheduler is cooperative and single-
// threaded, so nothing else runs between two suspend points. Everything between
// them is a critical section for free — an ordinary `$x->n = $x->n + 1` is
// already atomic by construction. That is why this runtime has NO atomics: there
// is no data race to protect against (the forked workers() are shared-nothing;
// atomics would only mean something under real shared-memory threading). What
// DOES need protecting is a section that SUSPENDS in the middle, letting other
// tasks observe half-updated state — that is what Mutex is for.
//
// ⚠ NO `static` LOCALS anywhere in this file: a static local is backed by a
// module global (Compile\Mir\LocalSlots), i.e. one cell shared by every fiber,
// so it corrupts under concurrency. Per-task state lives on Task.

namespace Async {

    // ── errors ─────────────────────────────────────────────────────────────

    /**
     * Raised inside a task that was cancelled.
     *
     * Cancellation is delivered at the task's current suspend point (a `delay()`, a channel wait, a blocking stream call, an `await()`) and is **sticky**: it is raised again at every later suspend point until the task ends. Catching it once therefore buys a task one more suspend, not immunity. Let it propagate, or run cleanup that must itself suspend inside `shield()`.
     *
     * It extends `\Error`, not `\Exception`, on purpose: the blanket `catch (\Exception $e)` most PHP code is written with cannot swallow it. A scope that cancelled its own children does not count their `CancelledException` as a failure.
     *
     * ```php
     * try {
     *     delay(10.0);
     * } catch (CancelledException $e) {
     *     shield(fn() => $conn->close());   // cleanup that suspends
     *     throw $e;                          // always rethrow
     * }
     * ```
     *
     * @see shield
     * @see Task::cancel
     * @see TaskGroup::cancel
     * @see CancellationToken
     * @example doc_async_cancellation
     */
    // Raised inside a task whose scope was cancelled. Extends \Error, NOT
    // \Exception, on purpose: `catch (\Exception $e)` — the blanket catch most
    // PHP code is written with — must not be able to eat cancellation. (Trio
    // picks BaseException for the same reason.) A `catch (\Throwable)` still
    // sees it, which is why cancellation is also STICKY: swallowing it once only
    // buys the task until its next suspend point.
    final class CancelledException extends \Error {}

    /**
     * Thrown when a deadline elapses before the work finishes.
     *
     * Raised by `timeout()`, `Task::awaitWithin()` and `Pool::acquire()` with a timeout. By the time it is thrown, the work that was under the deadline has been cancelled and joined.
     *
     * @see timeout
     * @see Task::awaitWithin
     * @see Pool::acquire
     * @example doc_async_timeout
     */
    final class TimeoutException extends \RuntimeException {}

    /**
     * Thrown by `async()` when the loop runs out of work while tasks are still parked.
     *
     * Nothing can wake those tasks (no timer, no I/O, no sender), so the program would hang forever; this is Go's "all goroutines are asleep". The message embeds the same task table as `dump()`: every live task, what it is parked on, and where it was spawned.
     *
     * @see dump
     */
    // The loop ran out of work while tasks were still parked — nothing can wake them.
    final class DeadlockException extends \RuntimeException {}

    /**
     * Thrown when sending to a closed channel.
     *
     * Raised by `Channel::send()` (and a `SelectCase::send()` arm of `select()`) when the channel is closed, including when it is closed while the sender is parked.
     *
     * @see Channel::close
     * @example doc_async_channel
     */
    final class ChannelClosedException extends \RuntimeException {}

    /**
     * Several task errors as one throwable.
     *
     * Thrown by `awaitAny()` when every input task failed. `getPrevious()` is the first error, as a representative cause; `errors()` is the full map keyed by the failing task's input position.
     *
     * @see awaitAny
     * @example doc_async_await_any
     */
    // Several sibling errors as one throwable. Raised by {@see awaitAny()} when
    // EVERY input failed. `previous` is the first error so a plain getPrevious()
    // still gives a representative cause; {@see errors()} is the full map keyed
    // by the failing task's INPUT position.
    final class AggregateError extends \RuntimeException
    {
        /**
         * Build an aggregate from a message and the individual errors.
         *
         * @param string $message  the exception message
         * @param array<int, \Throwable> $errors keyed by input position
         */
        public function __construct(string $message, private array $errors)
        {
            $first = null;
            foreach ($errors as $e) { $first = $e; break; }
            parent::__construct($message, 0, $first);
        }

        /**
         * Every collected error, keyed by the failing task's input position.
         *
         * @return array<int, \Throwable> the errors, keyed by input position
         */
        public function errors(): array
        {
            return $this->errors;
        }
    }

    // ── results (objects, not tuples) ───────────────────────────────────────

    /**
     * One receive from a channel, as an object.
     *
     * Go returns `v, ok`. PHP has no multi-return, and collapsing it to "null means closed" would make `null` an illegal payload, so `Channel::next()` returns this instead.
     *
     * ```php
     * $r = $ch->next();
     * if (!$r->ok) { break; }        // closed and drained
     * echo $r->value;
     * ```
     *
     * @see Channel::next
     * @example doc_async_channel
     */
    final class Received
    {
        /**
         * Build a receive result.
         *
         * @param mixed $value  the received value; null when the channel was closed
         * @param bool $ok  false when the channel was closed and drained instead of delivering a value
         */
        public function __construct(
            public mixed $value,
            public bool $ok,
        ) {}
    }

    /**
     * Which `select()` case fired, and with what.
     *
     * - `index`: position in the case list handed to `select()`
     * - `value`: the received value; always null for a send case
     * - `ok`: false when the channel was closed rather than delivering a value
     * - `channel`: the channel that completed
     * - `isSend`: true when the case that fired was a send
     *
     * @see select
     * @example doc_async_select
     */
    final class Selected
    {
        /**
         * Build a select result.
         *
         * @param int $index  position of the winning case
         * @param mixed $value  received value, null for a send case
         * @param bool $ok  false when the channel was closed
         * @param ?Channel $channel  the channel that completed
         * @param bool $isSend  whether the winning case was a send
         */
        public function __construct(
            public int $index,
            public mixed $value,
            public bool $ok,
            public ?Channel $channel,
            public bool $isSend,
        ) {}
    }

    /**
     * How one task turned out, when you asked for the outcome rather than the value.
     *
     * Returned by `Task::join()`, `awaitAllSettled()` and `mapSettled()`. `ok` decides which of `value` and `error` is meaningful: on success `error` is null, on failure `value` is null.
     *
     * @see awaitAllSettled
     * @see mapSettled
     * @see Task::join
     * @example doc_async_settled
     */
    final class Settled
    {
        /**
         * Build an outcome.
         *
         * @param bool $ok  true when the task returned normally
         * @param mixed $value  the task's return value when `$ok`
         * @param ?\Throwable $error  what the task threw when not `$ok`
         */
        public function __construct(
            public bool $ok,
            public mixed $value,
            public ?\Throwable $error,
        ) {}
    }

    /**
     * One arm of a `select()`.
     *
     * Build it with `SelectCase::recv()` or `SelectCase::send()`. A bare `Channel` in the case list is also accepted, as shorthand for `SelectCase::recv($ch)`.
     *
     * @see select
     * @example doc_async_select
     */
    final class SelectCase
    {
        /**
         * Kind of a receive arm.
         */
        public const RECV = 0;
        /**
         * Kind of a send arm.
         */
        public const SEND = 1;

        /**
         * Build a case from its parts; prefer `recv()` and `send()`.
         *
         * @param int $kind  `SelectCase::RECV` or `SelectCase::SEND`
         * @param Channel $channel  the channel to receive from or send to
         * @param mixed $value  the value to send; ignored for a receive
         */
        public function __construct(
            public int $kind,
            public Channel $channel,
            public mixed $value,
        ) {}

        /**
         * A case that completes when a value can be received from `$ch` (or `$ch` is closed).
         *
         * @param Channel $ch  the channel to receive from
         * @return SelectCase  the receive arm
         */
        public static function recv(Channel $ch): SelectCase
        {
            return new SelectCase(self::RECV, $ch, null);
        }

        /**
         * A case that completes when `$value` can be sent to `$ch`.
         *
         * Sending to a closed channel makes `select()` throw `ChannelClosedException`.
         *
         * @param Channel $ch  the channel to send to
         * @param mixed $value  the value to send
         * @return SelectCase  the send arm
         */
        public static function send(Channel $ch, mixed $value): SelectCase
        {
            return new SelectCase(self::SEND, $ch, $value);
        }
    }

    /**
     * The read-only half of cancellation.
     *
     * A token can be handed to a helper, a library or a long loop so that it can observe cancellation without also getting the power to cancel. The write half is the scope itself, `TaskGroup::cancel()`. A token is a view of a `TaskGroup`, so there is no second cancellation state to keep in sync with the scope tree. Inside a task, `Context::token()` gives the token of the scope it is in.
     *
     * ```php
     * group(function (TaskGroup $g) {
     *     $token = $g->token();
     *     $g->spawn(function () use ($token) {
     *         while (!$token->isCancelled()) { step(); }
     *     });
     * });
     * ```
     *
     * @see TaskGroup::token
     * @see Context::token
     * @example doc_async_cancellation
     */
    // The READ half of cancellation — a handle you can pass anywhere (into a
    // helper, a library, a long loop) without also handing over the power to
    // cancel. The WRITE half is the scope itself: `TaskGroup::cancel()`. Keeping
    // them as two views of ONE object means there is no second cancellation
    // state to keep in sync with the scope tree — a token is just a view of a
    // `TaskGroup`, and cancellation walks the same parent chain the scheduler
    // already uses.
    //
    // Inside a task, `Context::token()` gives the token of the scope it is in.
    final class CancellationToken
    {
        /**
         * Create a token that observes `$scope`; normally obtained from `TaskGroup::token()` or `Context::token()`.
         *
         * @param TaskGroup $scope  the scope to observe
         */
        public function __construct(private TaskGroup $scope) {}

        /**
         * True once this scope, or any ancestor, was cancelled.
         *
         * @return bool  whether cancellation was requested
         */
        public function isCancelled(): bool
        {
            $g = $this->scope;
            while ($g !== null) {
                if ($g->cancelled) { return true; }
                $g = $g->parent;
            }
            return false;
        }

        /**
         * Cancellation checkpoint: throw `CancelledException` if cancellation was requested.
         *
         * A task that suspends gets the exception delivered automatically; this is for a CPU-bound loop that never reaches a suspend point.
         *
         * @throws CancelledException  when the scope was cancelled
         */
        // Cancellation checkpoint. A task that suspends gets a
        // CancelledException delivered automatically; this is for a CPU-bound
        // loop that never reaches a suspend point.
        public function throwIfCancelled(): void
        {
            if ($this->isCancelled()) {
                throw new CancelledException('task cancelled');
            }
        }

        /**
         * The earliest deadline on this scope or an ancestor, as a unix time.
         *
         * @return ?float  unix timestamp, or null when no deadline applies
         */
        public function deadline(): ?float
        {
            return __wallDeadline($this->scope->deadlineAt());
        }

        /**
         * Seconds left before the deadline, never negative.
         *
         * @return ?float  seconds remaining, or null when unbounded
         */
        public function remaining(): ?float
        {
            $d = $this->scope->deadlineAt();
            if ($d === null) { return null; }
            $left = $d - \__mc_monotonic_f();
            return $left > 0.0 ? $left : 0.0;
        }

        /**
         * Run `$fn` when this scope is cancelled.
         *
         * The hook for releasing a resource the scheduler knows nothing about (a handle, a lock, a subprocess). It fires once, synchronously, inside `cancel()`; if the scope is already cancelled it runs immediately. A handler that throws does not unwind `cancel()`: the exception is recorded as the scope's failure.
         *
         * @param callable $fn  called with no arguments
         */
        // Run $fn when this scope is cancelled — the hook for releasing a
        // resource the scheduler knows nothing about (a handle, a lock, a
        // subprocess). Fires once, synchronously, inside `cancel()`.
        public function onCancel(callable $fn): void
        {
            if ($this->isCancelled()) {
                $fn();
                return;
            }
            $this->scope->cancelHandlers[] = $fn;
        }
    }

    /**
     * One task's interest in one fd, for `stream_select`/`socket_select`.
     *
     * The read/write paths chain waiters through `Task->ioNext` — ONE link, which
     * is all a task parked on a single fd needs. A select waiter sits in N chains
     * at once, so it gets a record per fd instead: `fdNext` chains the records
     * watching the same fd, `ownNext` chains the records owned by the same task,
     * and both are unlinked in one pass when the select ends. Records, not a
     * nested `array<int, Task[]>` — the element-repr hazard that shaped the
     * read/write chains applies here too.
     * @internal
     */
    final class SelectReg
    {
        /**
         * @internal
         */
        public ?SelectReg $fdNext = null;
        /**
         * @internal
         */
        public ?SelectReg $ownNext = null;

        /**
         * @internal
         */
        public function __construct(
            public Task $task,
            public int $fd,
            public bool $write,
        ) {}
    }

    /**
     * A running unit of async work: a green thread plus its settled state.
     *
     * A `Task` is the handle returned by `spawn()` and `TaskGroup::spawn()`; it is never constructed directly. Every task is owned by exactly one scope (a `TaskGroup`) that cannot finish until the task has settled, so a task never outlives the code that started it.
     *
     * Use `await()` to wait for the result (rethrowing the task's exception), `join()` to wait without rethrowing, `awaitWithin()` to wait with a deadline, and `cancel()` to ask it to stop. A failure nobody awaited is escalated to the owning scope, which cancels its other tasks and rethrows it when the scope ends. Unlike a Fiber, a task is scheduled for you: it starts running when the spawning task next suspends, and suspends transparently inside ordinary stream calls.
     *
     * Its other public fields are scheduler bookkeeping, not API.
     *
     * ```php
     * $t = spawn(fn() => compute());
     * $value = $t->await();
     * ```
     *
     * @see spawn
     * @see TaskGroup
     * @see awaitAll
     * @example doc_async_spawn
     */
    // A running unit of async work — a fiber plus its settled state. Created by
    // {@see spawn()} / {@see TaskGroup::spawn()}, never constructed directly.
    // Its public fields are scheduler bookkeeping, not API.
    final class Task
    {
        /**
         * @internal
         */
        public const PENDING = 0;
        /**
         * @internal
         */
        public const DONE = 1;
        /**
         * @internal
         */
        public const FAILED = 2;

        /**
         * @internal
         */
        public int $state = self::PENDING;
        /**
         * @internal
         */
        public mixed $result = null;
        /**
         * @internal
         */
        public ?\Throwable $error = null;

        /**
         * @internal
         * @var Task[] tasks awaiting THIS one — woken when it settles
         */
        public array $waiters = [];

        /**
         * Someone has taken responsibility for this task's outcome (an await, a
         * join). An UNCLAIMED failure is escalated to the owning scope so it can
         * never be lost. Set at REGISTRATION time, before the awaiter parks —
         * "has a waiter right now" is not a usable proxy (a bulk await is parked
         * on one task while the others settle).
         * @internal
         */
        public bool $claimed = false;

        /**
         * @internal
         * Already sitting in the run queue — keeps wake() idempotent.
         */
        public bool $queued = false;

        /**
         * STICKY cancellation. Once set, every resume and every park site raises
         * CancelledException until the task actually terminates — a one-shot
         * throw would let `try { … } catch (\Throwable) {}` pin the scope open
         * forever, which is exactly the shape real code is written in.
         * @internal
         */
        public bool $cancelRequested = false;
        /**
         * @internal
         * Nesting depth of {@see shield()} — cancellation is held back while > 0.
         */
        public int $shield = 0;

        /**
         * @internal
         * The fd this task is parked on, or -1. Owned by the scheduler.
         */
        public int $ioFd = -1;
        /**
         * @internal
         * True when the park is for writability (else readability).
         */
        public bool $ioWrite = false;
        /**
         * INTRUSIVE chain of the other tasks parked on the SAME fd (the scheduler's
         * per-fd slot holds the head). Two readers on one stream are legal — and a
         * single-Task slot silently OVERWROTE the first one, so it was never woken
         * and its fread() returned empty while the other got the data. A chain on
         * the Task avoids a nested `array<int, Task[]>` in prelude code (the known
         * element-repr hazard) and pushes/pops in O(1).
         * @internal
         */
        public ?Task $ioNext = null;
        /**
         * @internal
         * The op of the pool job this task is parked on, or -1. Owned by the scheduler.
         */
        public int $offloadOp = -1;

        /**
         * @internal
         * Armed while parked on a timer; cleared on wake/cancel (lazy heap delete).
         */
        public bool $timerActive = false;
        /**
         * Which arming the heap slot belongs to. A task that woke from the
         * reactor leaves its bounded wait's slot in the heap (lazy delete),
         * then re-arms for the next wait: $timerActive is true again, so the
         * STALE slot read as live and fired at its OLD deadline — a kept-alive
         * connection's first idle timer closed it 5 s after accept, mid-request.
         * The slot carries the sequence it was pushed under; only the latest is
         * the task's timer.
         * @internal
         */
        public int $timerSeq = 0;

        /**
         * @internal
         * Head of this task's own {@see SelectReg} list, and how many it holds.
         */
        public ?SelectReg $selHead = null;
        /**
         * @internal
         */
        public int $selFds = 0;
        /**
         * @internal
         * Set by the reactor when one of those fds fired — select's "why did I wake".
         */
        public bool $selWoken = false;

        /**
         * A DAEMON task is work the program must not be kept alive for — the
         * signal pump is the only one today. It is owned and cancelled like any
         * other task, but it does not count towards "is there still work?", so a
         * program whose real tasks have all finished exits instead of being
         * pinned open by the pump's own timer.
         * @internal
         */
        public bool $daemon = false;

        /**
         * @internal
         * A value handed to this task while it was parked on a {@see Channel}.
         */
        public mixed $chanValue = null;
        /**
         * @internal
         * False when the delivering channel was closed (recv/select report !ok).
         */
        public bool $chanOk = true;
        /**
         * @internal
         * True while parked across several channels in a {@see select()}.
         */
        public bool $selecting = false;
        /**
         * @internal
         * Set once ONE channel commits to this select-waiter (the single claim).
         */
        public bool $selectClaimed = false;
        /**
         * @internal
         * The channel that actually completed — identifies the winning case.
         */
        public ?Channel $chanReady = null;
        /**
         * @internal
         * True when the completed case was a SEND.
         */
        public bool $chanSend = false;
        /**
         * @internal
         * The single channel this task is parked on, for deregistration on cancel.
         */
        public ?Channel $chanHost = null;
        /**
         * This task's index in $chanHost's queue, so a cancel can tombstone it in
         * O(1) instead of rebuilding the queue around it. -1 when the task is not
         * parked on exactly one channel — a select() waiter sits in several queues
         * at once and no single index describes it.
         * @internal
         */
        public int $chanSlot = -1;
        /**
         * @internal
         * @var Channel[] every channel a select() parked this task on
         */
        public array $selectChans = [];
        /**
         * The select() answer to $chanSlot: this task's index in EACH channel it is
         * parked on, keyed `$channel->queueKey($send)` so one channel can hold the
         * task in both its queues (a select may offer a send and a recv on the same
         * channel). Empty for every ordinary park — allocated only on the select
         * slow path, so a task that never selects pays one empty array for it.
         *
         * @var array<int,int>
         * @internal
         */
        public array $selectSlots = [];

        /**
         * @internal
         * Position in owner->children, or -1 once pruned (O(1) removal).
         */
        public int $idx = -1;

        /**
         * @internal
         * Monotonic id, and an optional label from {@see named()} — diagnostics only.
         */
        public int $id = 0;
        /**
         * @internal
         */
        public string $name = '';

        /**
         * `file:line` of the spawn that created this task — filled in by the
         * COMPILER, which rewrites `Async\spawn(…)` to the internal `…At` form
         * carrying a folded literal (the same place `__FILE__` is folded, since
         * lowering sees a statement list flattened across every file).
         *
         * It is the difference between `#3 io-read fd=7` and a line of code when
         * a program hangs, and nobody remembers to call {@see named()} BEFORE the
         * hang. '' when the spawn came from somewhere the rewrite does not reach
         * (a dynamic callable, a spawn inside the prelude itself).
         * @internal
         */
        public string $origin = '';

        /**
         * Intrusive doubly-linked list of LIVE tasks, head on the Scheduler. It
         * exists so {@see Async\dump()} can enumerate what is running when a program
         * hangs: the scope tree cannot answer that (settled children are pruned, and
         * a nested group's children hang off the group, not the root). O(1) link on
         * spawn, O(1) unlink on settle, no array to grow.
         * @internal
         */
        public ?Task $allNext = null;
        /**
         * @internal
         */
        public ?Task $allPrev = null;

        /**
         * Label this task for diagnostics and return it, so it chains off `spawn()`.
         *
         * The label shows up in `Task::label()`, `dump()` and the watchdog and failure reports.
         *
         * ```php
         * $t = spawn(fn() => serve())->named('http');
         * ```
         *
         * @param string $name  the label
         * @return Task  this task
         * @see dump
         * @see failure
         */
        public function named(string $name): Task
        {
            $this->name = $name;
            return $this;
        }

        /**
         * Longest stretch this task has held the loop, in seconds — the watchdog's
         * rate limit: report the first breach, then only a doubling, so a genuinely
         * CPU-bound worker cannot turn the log into its own bottleneck.
         * @internal
         */
        public float $wdWorst = 0.0;

        /**
         * The task's identity as text: `#id "label" at file:line`.
         *
         * The id is unique for the life of the process. The label appears only when set with `named()`. The location is where the task was spawned; a task started through `$g->spawn(...)` shows `near file:line` of the enclosing scope instead, and a task spawned from a dynamic callable may have none.
         *
         * @return string  e.g. `#3 "http" at server.php:31`
         */
        // Just the identity — `#id "label" at file:line`, no state.
        public function label(): string
        {
            $name = $this->name === '' ? '' : (' "' . $this->name . '"');
            // `near …` is already a preposition — `at near x` reads as a typo.
            $where = '';
            if ($this->origin !== '') {
                $where = \substr($this->origin, 0, 5) === 'near '
                    ? (' ' . $this->origin) : (' at ' . $this->origin);
            }
            return '#' . (string)$this->id . $name . $where;
        }

        /**
         * One diagnostic line for this task: its label, its state and what it is parked on.
         *
         * The state is one of `ready`, `done`, `failed(Class)`, `timer`, `channel`, `select(...)`, `io-read fd=N`, `io-write fd=N` or `offload op=...`, followed by flags such as `cancel-requested`, `shielded` and `awaited`. This is the per-task line of `dump()`.
         *
         * @return string  the diagnostic line
         * @see dump
         */
        // One line for the diagnostic report: id, label, state, what it waits on.
        public function describe(): string
        {
            $what = 'ready';
            if ($this->state === self::DONE) {
                $what = 'done';
            } elseif ($this->state === self::FAILED) {
                $what = 'failed(' . ($this->error === null ? '?' : \get_class($this->error)) . ')';
            } elseif ($this->offloadOp >= 0) {
                $what = 'offload op=' . \__mc_offload_op_name($this->offloadOp);
            } elseif ($this->ioFd >= 0) {
                $what = ($this->ioWrite ? 'io-write fd=' : 'io-read fd=') . (string)$this->ioFd
                      . ($this->timerActive ? ' +deadline' : '');
            } elseif ($this->selFds > 0) {
                $what = 'select(' . (string)$this->selFds . ' fds)'
                      . ($this->timerActive ? ' +deadline' : '');
            } elseif ($this->chanHost !== null) {
                $what = 'channel';
            } elseif ($this->selecting) {
                $what = 'select(' . (string)\count($this->selectChans) . ' channels)';
            } elseif ($this->timerActive) {
                $what = 'timer';
            }
            $flags = '';
            if ($this->daemon) { $flags = $flags . ' daemon'; }
            if ($this->cancelRequested) { $flags = $flags . ' cancel-requested'; }
            if ($this->shield > 0) { $flags = $flags . ' shielded'; }
            // `awaited` (someone is handling its outcome), not `unclaimed` — every
            // freshly spawned task is unclaimed, so that spelling was pure noise.
            if ($this->claimed) { $flags = $flags . ' awaited'; }
            return $this->label() . ' ' . $what . $flags;
        }

        /**
         * PER-TASK recv scratch buffer. Must not be shared: a read holds the
         * pointer across a suspend, so one global buffer that grows (free +
         * calloc) hands every parked reader a dangling pointer.
         * @internal
         */
        public ?\Ffi\Ptr $rbuf = null;
        /**
         * @internal
         */
        public int $rbufLen = 0;

        /**
         * @internal
         * Unique for the life of the process — never reused, unlike an object id.
         */
        public int $id = 0;
        private static int $lastId = 0;

        /**
         * $owner is the scope that OWNS this task (settle/prune/escalate target)
         * and never changes. $scope is the innermost scope currently open INSIDE
         * this task — what spawn() attaches to. They differ while the task is
         * inside a nested TaskGroup::run(). Keeping the scope here, per task, and
         * not on a scheduler-global stack is what makes nesting sound under
         * interleaving: a fiber can only ever read its OWN open scope.
         * @internal
         */
        public function __construct(
            public \Fiber $fiber,
            public TaskGroup $owner,
            public TaskGroup $scope,
        ) {
            self::$lastId = self::$lastId + 1;
            $this->id = self::$lastId;
        }

        /**
         * Whether the task has settled, by returning, throwing or being cancelled.
         *
         * @return bool  true once settled; false while still running or parked
         */
        public function isDone(): bool { return $this->state !== self::PENDING; }

        /**
         * Ask this task to stop.
         *
         * The task is taken off whatever it is waiting on (timer, channel, stream) and gets a `CancelledException` at that suspend point, and at every suspend point after it. `cancel()` returns immediately and does not wait: use `join()` to see the task out. Cancelling a task that has already settled does nothing; cancelling the running task only sets the flag, which it hits at its next suspend point. A task waiting on a blocking-pool file job cannot be stopped until that job finishes.
         *
         * ```php
         * $t->cancel();
         * $t->join();     // wait for it to unwind, without rethrowing
         * ```
         *
         * @see join
         * @see shield
         * @see CancelledException
         * @example doc_async_shield
         */
        // Ask this task to stop. It is deregistered from whatever it waits on and
        // raises CancelledException at its suspend point — and at every one after
        // that. Returns immediately; use {@see await()} to see it out.
        public function cancel(): void
        {
            Scheduler::instance()->cancelTask($this);
        }

        /**
         * @internal
         * Register $w as a waiter, once. Small lists — a scan beats a map here.
         */
        public function addWaiter(Task $w): void
        {
            foreach ($this->waiters as $x) {
                if ($x === $w) { return; }
            }
            $this->waiters[] = $w;
        }

        /**
         * @internal
         * Unregister $w — a waiter that stopped waiting before this settled.
         */
        public function dropWaiter(Task $w): void
        {
            /** @var Task[] $keep */
            $keep = [];
            foreach ($this->waiters as $x) {
                if ($x !== $w) { $keep[] = $x; }
            }
            $this->waiters = $keep;
        }

        /**
         * Suspend the calling task until this one settles, then return its value or rethrow its error.
         *
         * Awaiting a task claims its outcome: a failure you await is not additionally escalated to the owning scope. If the awaited task was cancelled, its `CancelledException` is rethrown into the caller, which will unwind the caller's scope; use `join()` after cancelling a task yourself. The caller itself can be cancelled while it waits, in which case it is taken off the wait.
         *
         * @return mixed  the task's return value
         * @throws \Throwable  whatever the task threw
         * @see join
         * @see awaitWithin
         * @see awaitAll
         * @example doc_async_spawn
         */
        // Suspend the calling task until this one settles, then return its value
        // (or rethrow its error). Loops: a wake is a HINT, not a promise — the
        // state is what decides.
        public function await(): mixed
        {
            $sched = Scheduler::instance();
            $this->claimed = true;
            while ($this->state === self::PENDING) {
                $this->addWaiter($sched->current());
                $sched->suspendCurrent();
            }
            if ($this->state === self::FAILED) {
                throw $this->error;
            }
            return $this->result;
        }

        /**
         * Wait for this task and report how it ended, without rethrowing.
         *
         * This is what you want after cancelling a task yourself: `$t->cancel(); $t->join();` reads as "stop it and see it out", whereas `await()` would raise the task's own `CancelledException` into a caller that is not being cancelled.
         *
         * @return Settled  the outcome: `ok` with `value`, or the `error`
         * @see await
         * @see Settled
         * @example doc_async_shield
         */
        // Wait for this task and report HOW it ended, without rethrowing. What
        // you want after cancelling one yourself: `$t->cancel(); $t->join();`
        // reads as "stop it and see it out", whereas `await()` would raise the
        // task's own CancelledException into a caller that is not being
        // cancelled at all — and that would unwind the caller's scope.
        public function join(): Settled
        {
            $sched = Scheduler::instance();
            $this->claimed = true;
            while ($this->state === self::PENDING) {
                $this->addWaiter($sched->current());
                $sched->suspendCurrent();
            }
            return $this->state === self::DONE
                ? new Settled(true, $this->result, null)
                : new Settled(false, null, $this->error);
        }

        /**
         * Await this task with a deadline.
         *
         * On expiry the task is cancelled and joined (it does not keep running unobserved), and then `TimeoutException` is thrown. A timeout that leaves the work running is not a timeout.
         *
         * @param float $seconds  how long to wait, in seconds
         * @return mixed  the task's return value
         * @throws TimeoutException  when the task did not settle in time
         * @throws \Throwable  whatever the task threw
         * @see timeout
         * @see await
         */
        // Await with a deadline. On expiry the task is CANCELLED and joined (it
        // does not keep running unobserved), then {@see TimeoutException} is
        // thrown — a timeout that leaves the work running is not a timeout.
        public function awaitWithin(float $seconds): mixed
        {
            $sched = Scheduler::instance();
            $this->claimed = true;
            if (!$sched->awaitDeadline($this, \__mc_monotonic_f() + $seconds)) {
                $sched->cancelTask($this);
                $sched->shieldedJoinTask($this);
                throw new TimeoutException('await timed out after ' . (string)$seconds . 's');
            }
            if ($this->state === self::FAILED) {
                throw $this->error;
            }
            return $this->result;
        }
    }

    /**
     * A structured-concurrency scope (a "nursery").
     *
     * Every `spawn()` attaches to the innermost scope open in the calling task. The scope does not close until all of its children have settled, so a task can never outlive the code that opened the scope. The first child failure cancels the siblings and propagates out of the scope once they have been joined. Cancellation is recursive: cancelling a scope cancels the scopes nested in it.
     *
     * Open a scope with `group()` or `TaskGroup::run()`. The scope lives on the task, not in a global stack, so scopes opened by concurrently running tasks never adopt each other's children. `async()` opens an implicit root scope, which is why even a top-level `spawn()` is joined.
     *
     * ```php
     * Async\group(function (TaskGroup $g) {
     *     $g->spawn(fn() => work(1));
     *     $g->spawn(fn() => work(2));
     * }); // returns only once both children are done
     * ```
     *
     * @see group
     * @see Task
     * @see CancellationToken
     * @example doc_async_group
     * @example doc_async_failure
     */
    final class TaskGroup
    {
        /**
         * @internal
         * @var Task[] live children (settled ones are pruned)
         */
        public array $children = [];
        /**
         * @internal
         */
        public bool $cancelled = false;
        /**
         * @internal
         */
        public ?\Throwable $failure = null;

        /**
         * @internal
         * Unix time this scope must finish by, or null. Set by {@see timeout()}.
         */
        public ?float $deadline = null;

        /**
         * @internal
         * @var callable[] run once when this scope is cancelled
         */
        public array $cancelHandlers = [];

        /**
         * @internal
         * @var array<string, mixed> scoped values, inherited down the chain
         */
        public array $values = [];

        /**
         * `file:line` where this scope was opened, folded in by the compiler
         * ({@see Task::$origin}). It is what gives `$g->spawn(…)` a location: the
         * receiver's class is not known until InferTypes, so that call cannot be
         * rewritten at lowering, and the scope it spawns into is the next best
         * answer — reported as `near <site>` so it is never mistaken for the exact
         * spawn line.
         * @internal
         */
        public string $site = '';

        /**
         * @internal
         */
        public function __construct(public ?TaskGroup $parent = null) {}

        /**
         * The read-only cancellation handle for this scope.
         *
         * Pass the token to code that should observe cancellation without being able to cause it.
         *
         * @return CancellationToken  a view of this scope
         * @see CancellationToken
         */
        public function token(): CancellationToken
        {
            return new CancellationToken($this);
        }

        /**
         * The earliest deadline on this scope or an ancestor, on the MONOTONIC
         * clock ({@see __wallDeadline()} for a unix time). A nested timeout
         * can only ever TIGHTEN the enclosing one — a 30s inner scope inside a
         * 2s outer one still dies at 2s.
         * @internal
         */
        public function deadlineAt(): ?float
        {
            $best = null;
            $g = $this;
            while ($g !== null) {
                if ($g->deadline !== null && ($best === null || $g->deadline < $best)) {
                    $best = $g->deadline;
                }
                $g = $g->parent;
            }
            return $best;
        }

        /**
         * @internal
         * True when $t is owned by this scope or one nested inside it.
         */
        public function owns(Task $t): bool
        {
            $g = $t->owner;
            while ($g !== null) {
                if ($g === $this) { return true; }
                $g = $g->parent;
            }
            return false;
        }

        /**
         * Open a scope, run `$body($group)`, then wait for every child before returning.
         *
         * Returns the body's value. If the body throws or a child fails, the remaining children are cancelled and joined first, and then the first failure is thrown; a `CancelledException` that cancelled the scope itself is never swallowed. `group()` is the everyday spelling of this.
         *
         * @param callable $body  receives the new `TaskGroup`; its return value is returned
         * @return mixed  the body's return value
         * @throws \Throwable  the first failure in the scope
         * @see group
         * @example doc_async_group
         * @example doc_async_failure
         */
        public static function run(callable $body): mixed
        {
            return self::runAt('', $body);
        }

        /**
         * @internal
         * {@see run()} with the compiler-folded call site. @internal
         */
        public static function runAt(string $site, callable $body): mixed
        {
            $sched = Scheduler::instance();
            $cur = $sched->current();
            $group = new TaskGroup($cur->scope);
            $group->site = $site;
            $cur->scope = $group;
            $result = null;
            $thrown = null;
            try {
                $result = $body($group);
            } catch (\Throwable $e) {
                // The body blew up — the children it already spawned are NOT
                // orphaned: record, cancel, and still join below.
                $thrown = $e;
                $group->fail($e);
            }
            try {
                $group->joinAll();
            } catch (\Throwable $e) {
                // We were cancelled while reaping. Tell the children to stop and
                // finish the reap SHIELDED — they were just cancelled, so it is
                // bounded, and a half-joined scope would leak tasks.
                if ($thrown === null) { $thrown = $e; }
                $group->cancel();
                $sched->shieldedJoin($group);
            } finally {
                $cur->scope = $group->parent;
            }
            // Cancellation is never swallowed, whatever fail() decided to record.
            if ($thrown instanceof CancelledException) { throw $thrown; }
            if ($group->failure !== null) { throw $group->failure; }
            if ($thrown !== null) { throw $thrown; }
            return $result;
        }

        /**
         * Spawn a child task into this scope and return a handle to await.
         *
         * The task is owned by this scope and joined when the scope closes. The task starts when the calling task next suspends. Spawning into a scope that is already cancelled starts the child, which is cancelled at its first suspend point.
         *
         * @param callable $fn  the task body
         * @param mixed ...$args  passed to `$fn`
         * @return Task  the handle; `await()` it or let the scope join it
         * @see spawn
         * @example doc_async_group
         */
        public function spawn(callable $fn, mixed ...$args): Task
        {
            return $this->spawnAt('', $fn, ...$args);
        }

        /**
         * {@see spawn()} with the call site the compiler folded in — see
         * {@see Task::$origin}. `@internal`: written by the lowering rewrite, not
         * by hand (`$g->spawn(…)` is the API and picks this up automatically when
         * the receiver is statically a TaskGroup).
         * @internal
         */
        public function spawnAt(string $site, callable $fn, mixed ...$args): Task
        {
            $task = Scheduler::instance()->newTask($fn, $args, $this);
            // No exact site (`$g->spawn(…)`, a dynamic callable) ⇒ fall back to the
            // scope's own line, flagged as approximate.
            if ($site === '' && $this->site !== '') { $site = 'near ' . $this->site; }
            $task->origin = $site;
            $task->idx = \count($this->children);
            $this->children[] = $task;
            if ($this->cancelled) {
                // Spawning into an already-cancelled scope: the child starts and
                // dies at its first suspend point rather than running to term.
                Scheduler::instance()->cancelTask($task);
            }
            return $task;
        }

        /**
         * Wait for every child to settle. Children are pruned as they settle, so
         * this drains until empty rather than walking a snapshot. A child failure
         * (other than the cancellation we ourselves caused) becomes the group's.
         * @internal
         */
        public function joinAll(): void
        {
            $sched = Scheduler::instance();
            while (\count($this->children) > 0) {
                $child = $this->children[0];
                $child->claimed = true;
                while ($child->state === Task::PENDING) {
                    $child->addWaiter($sched->current());
                    $sched->suspendCurrent();
                }
                if ($child->state === Task::FAILED && !($child->error instanceof CancelledException)) {
                    $this->fail($child->error);
                }
                $this->childSettled($child);
            }
        }

        /**
         * @internal
         * Drop a settled child. True O(1): swap the last element into its slot.
         */
        public function childSettled(Task $task): void
        {
            $i = $task->idx;
            if ($i < 0) { return; }
            $n = \count($this->children);
            if ($i >= $n || $this->children[$i] !== $task) { $task->idx = -1; return; }
            $last = $this->children[$n - 1];
            $this->children[$i] = $last;
            $last->idx = $i;
            \array_pop($this->children);
            $task->idx = -1;
        }

        /**
         * @internal
         * Record the first real failure and cancel the remaining children.
         */
        public function fail(\Throwable $e): void
        {
            if ($e instanceof CancelledException) {
                // Our own cancellation coming back — not a new failure. The
                // unwinding is preserved by run(), which rethrows it regardless.
                $this->cancel();
                return;
            }
            if ($this->failure === null) {
                $this->failure = $e;
            }
            $this->cancel();
        }

        /**
         * Cancel every live child of this scope. The write half of cancellation.
         *
         * Handlers registered with `CancellationToken::onCancel()` run first, synchronously. Then each parked child is taken off whatever it waits on and gets a `CancelledException` at its suspend point; a child that opened scopes of its own unwinds through their joins, so cancellation is recursive. A child that calls `cancel()` on its own scope is cancelled too. Cancelling twice does nothing, and the call does not wait: the scope still joins its children when it closes. Cancelling a scope is not a failure of the scope.
         *
         * @see CancellationToken
         * @see Task::cancel
         * @example doc_async_cancellation
         */
        // Cancel every live child FOR REAL: a parked child is deregistered from
        // whatever it waits on and raises CancelledException at its suspend
        // point; a child that itself opened scopes unwinds through their joins,
        // so cancellation is recursive by construction.
        public function cancel(): void
        {
            if ($this->cancelled) { return; }
            $this->cancelled = true;
            // Handlers first: they release things the scheduler cannot see, and a
            // cancelled child may go on to touch them. A handler that throws must
            // not unwind cancel() — it is reached from inside the scheduler loop
            // (settle → fail → cancel) — so it is recorded, not propagated.
            $handlers = $this->cancelHandlers;
            $this->cancelHandlers = [];
            foreach ($handlers as $fn) {
                try {
                    $fn();
                } catch (\Throwable $e) {
                    if ($this->failure === null) { $this->failure = $e; }
                }
            }
            $sched = Scheduler::instance();
            foreach ($this->children as $c) {
                $sched->cancelTask($c);
            }
        }
    }

    /**
     * A typed pipe between tasks, in the style of a Go channel.
     *
     * A channel with capacity 0 (the default) is an unbuffered rendezvous: `send()` waits until a receiver takes the value. A buffered channel accepts up to `capacity` values without a waiting receiver and parks senders only when full and receivers only when empty. Values are delivered in FIFO order and waiting tasks are served in arrival order. Waiting suspends the task, never the process, and a waiting task can be cancelled.
     *
     * Consume with `foreach`: the channel is itself iterable and the loop ends when the channel is closed and drained. `next()` is the explicit form for when you must tell "closed" from a legitimate `null` payload, and `recv()` is the terse form that cannot. Use `select()` to wait on several channels at once.
     *
     * ```php
     * $ch = channel();
     * spawn(function () use ($ch) {
     *     $ch->send(1);
     *     $ch->send(2);
     *     $ch->close();
     * });
     * foreach ($ch as $value) {
     *     echo $value;
     * }
     * ```
     *
     * @see channel
     * @see select
     * @see Received
     * @example doc_async_channel
     * @example doc_async_select
     */
    final class Channel implements \IteratorAggregate
    {
        private int $cap;
        private bool $closed = false;

        /** @var mixed[] buffered values, FIFO (cap > 0 only) */
        private array $buffer = [];

        /**
         * The parked queues, as CURSOR queues with tombstones — `null` in a slot
         * means "that waiter left". Both properties matter at scale:
         *
         * - a delivery pops at $sendHead/$recvHead instead of array_shift, which
         *   re-indexes the whole queue every time;
         * - a cancelled or select-losing waiter is tombstoned at its own slot
         *   ({@see Task::$chanSlot}) instead of rebuilding the queue around it.
         *
         * removeWaiter used to rebuild both queues on every removal, so cancelling
         * N tasks parked on one channel was O(N^2) in time AND allocated an N-sized
         * array N times: 10k waiters cost 71 KiB of RSS each, 20k cost 111 KiB each
         * — the per-task cost GREW with the task count, which is what a quadratic
         * looks like from the outside.
         *
         * @var array<int, Task|null> senders parked (buffer full / no receiver)
         */
        private array $sendQ = [];
        /** @var mixed[] the value each parked sender offers, parallel to $sendQ */
        private array $sendVal = [];
        private int $sendHead = 0;
        /** The value {@see popSend} took, handed over separately so the pop can
         *  keep task and value in lockstep without returning a pair. */
        private mixed $sendPopped = null;

        /** @var array<int, Task|null> receivers parked with nothing to take yet */
        private array $recvQ = [];
        private int $recvHead = 0;

        /** Identity for {@see Task::$selectSlots}, which needs a key rather than an
         *  object. Monotonic and never reused, so a stale entry can name a channel
         *  that is gone but never a different live one. */
        private int $id = 0;
        private static int $nextId = 0;

        /**
         * Create a channel; `channel()` is the usual spelling.
         *
         * @param int $capacity  buffer size; 0 (the default, and any negative value) means unbuffered
         */
        public function __construct(int $capacity = 0)
        {
            $this->cap = $capacity < 0 ? 0 : $capacity;
            self::$nextId = self::$nextId + 1;
            $this->id = self::$nextId;
        }

        /**
         * @internal
         * The key this channel's send/recv queue occupies in a waiter's slot map.
         */
        public function queueKey(bool $send): int
        {
            return $send ? $this->id * 2 + 1 : $this->id * 2;
        }

        /**
         * Whether `close()` has been called.
         *
         * Values still buffered when the channel was closed can be received after this turns true.
         *
         * @return bool  true once closed
         */
        public function isClosed(): bool
        {
            return $this->closed;
        }

        /**
         * Iterate over the received values: `foreach ($channel as $value)`.
         *
         * Each step receives one value, suspending while the channel is empty. The loop ends once the channel is closed and drained. The keys are the 0-based count of values received by this iteration. The values are consumed, so two loops over one channel split the stream between them.
         *
         * @return \Iterator  an iterator over the channel's values
         */
        public function getIterator(): \Iterator
        {
            return new ChannelIterator($this);
        }

        /**
         * Send `$value`, suspending until it is buffered or taken by a receiver.
         *
         * Returns at once when a receiver is already waiting or the buffer has room. Otherwise the calling task parks (on an unbuffered channel, until a receiver takes this exact value). A task cancelled while parked withdraws its value, so it is never delivered.
         *
         * @param mixed $value  the value to deliver; may be `null`
         * @throws ChannelClosedException  when the channel is closed, or closed while this call waits
         * @throws CancelledException  when the task is cancelled while waiting
         * @see next
         * @example doc_async_channel
         */
        // Send $value, suspending until it is buffered or taken by a receiver.
        public function send(mixed $value): void
        {
            if ($this->closed) {
                throw new ChannelClosedException('send on a closed channel');
            }
            $sched = Scheduler::instance();

            if ($this->handOff($value)) {
                return;
            }
            if (\count($this->buffer) < $this->cap) {
                $this->buffer[] = $value;
                return;
            }

            // Park until a receiver takes this exact value. checkCancel BEFORE
            // registering: throwing after would strand us in sendQ.
            $sched->checkCancel();
            $me = $sched->current();
            $me->chanSlot = \count($this->sendQ);
            $this->sendQ[] = $me;
            $this->sendVal[] = $value;
            $me->chanHost = $this;
            \Fiber::suspend();
            $me->chanHost = null;

            if ($this->closed) {
                throw new ChannelClosedException('send on a closed channel');
            }
        }

        /** Hand $value to a parked receiver, if there is a live one. */
        private function handOff(mixed $value): bool
        {
            while (true) {
                $r = $this->popRecv();
                if ($r === null) { return false; }
                if ($this->wakeReceiver($r, $value, true)) {
                    return true;
                }
            }
        }

        /**
         * Take the next live receiver, consuming tombstones on the way. Returns
         * null once the queue is drained — which also resets the cursor, so an
         * idle channel never keeps a spent array alive.
         */
        private function popRecv(): ?Task
        {
            $n = \count($this->recvQ);
            while ($this->recvHead < $n) {
                $r = $this->recvQ[$this->recvHead];
                $this->recvQ[$this->recvHead] = null;
                $this->recvHead = $this->recvHead + 1;
                if ($r !== null) {
                    $r->chanSlot = -1;
                    $this->compactRecv();
                    return $r;
                }
            }
            $this->recvQ = [];
            $this->recvHead = 0;
            return null;
        }

        /**
         * Drop the consumed prefix once it is most of the array. A channel that is
         * never idle never hits the drain-and-reset in {@see popRecv}, so without
         * this the queue of a busy server grows for the life of the process even
         * though almost every slot is spent. Amortised O(1): the walk costs one
         * step per live waiter and only runs after the head has passed half.
         */
        private function compactRecv(): void
        {
            $n = \count($this->recvQ);
            if ($this->recvHead < 64 || $this->recvHead * 2 < $n) {
                return;
            }
            /** @var array<int, Task|null> $live */
            $live = [];
            $rk = $this->queueKey(false);
            for ($i = $this->recvHead; $i < $n; $i++) {
                $r = $this->recvQ[$i];
                if ($r === null) { continue; }
                // Both slot channels move: a select waiter that kept a stale index
                // here would silently fall back to the scan this compaction is
                // supposed to be keeping short.
                if ($r->chanSlot >= 0) {
                    $r->chanSlot = \count($live);
                } elseif (isset($r->selectSlots[$rk])) {
                    $r->selectSlots[$rk] = \count($live);
                }
                $live[] = $r;
            }
            $this->recvQ = $live;
            $this->recvHead = 0;
        }


        /** The send-side twin of {@see popRecv}: value and task in lockstep. */
        private function popSend(): ?Task
        {
            $n = \count($this->sendQ);
            while ($this->sendHead < $n) {
                $s = $this->sendQ[$this->sendHead];
                $this->sendPopped = $this->sendVal[$this->sendHead];
                $this->sendQ[$this->sendHead] = null;
                $this->sendVal[$this->sendHead] = null;
                $this->sendHead = $this->sendHead + 1;
                if ($s !== null) {
                    $s->chanSlot = -1;
                    $this->compactSend();
                    return $s;
                }
            }
            $this->sendQ = [];
            $this->sendVal = [];
            $this->sendHead = 0;
            $this->sendPopped = null;
            return null;
        }

        /** {@see compactRecv}, with the value array moved in lockstep. */
        private function compactSend(): void
        {
            $n = \count($this->sendQ);
            if ($this->sendHead < 64 || $this->sendHead * 2 < $n) {
                return;
            }
            /** @var array<int, Task|null> $live */
            $live = [];
            /** @var mixed[] $vals */
            $vals = [];
            $sk = $this->queueKey(true);
            for ($i = $this->sendHead; $i < $n; $i++) {
                $s = $this->sendQ[$i];
                if ($s === null) { continue; }
                if ($s->chanSlot >= 0) {
                    $s->chanSlot = \count($live);
                } elseif (isset($s->selectSlots[$sk])) {
                    $s->selectSlots[$sk] = \count($live);
                }
                $live[] = $s;
                $vals[] = $this->sendVal[$i];
            }
            $this->sendQ = $live;
            $this->sendVal = $vals;
            $this->sendHead = 0;
        }


        /**
         * Receive the next value as a `Received` object.
         *
         * Buffered values come first, then values from parked senders; if the channel is empty the calling task parks until a sender arrives or the channel is closed. `ok` is false once the channel is closed and drained, the only unambiguous way to report that when `null` is a legal payload.
         *
         * @return Received  `value` and `ok`; `ok` is false when the channel is closed and drained
         * @throws CancelledException  when the task is cancelled while waiting
         * @see recv
         * @see getIterator
         * @example doc_async_channel
         */
        // The next delivery, as an object. `ok` is false once the channel is
        // closed and drained — the only honest way to report that when null is a
        // legal payload.
        public function next(): Received
        {
            $sched = Scheduler::instance();

            if (\count($this->buffer) > 0) {
                $v = \array_shift($this->buffer);
                $this->promoteSender();
                return new Received($v, true);
            }

            $taken = $this->takeFromSender();
            if ($taken !== null) {
                return $taken;
            }

            if ($this->closed) {
                return new Received(null, false);
            }

            $sched->checkCancel();
            $me = $sched->current();
            $me->chanValue = null;
            $me->chanOk = true;
            $me->chanSlot = \count($this->recvQ);
            $this->recvQ[] = $me;
            $me->chanHost = $this;
            \Fiber::suspend();
            $me->chanHost = null;
            return new Received($me->chanValue, $me->chanOk);
        }

        /**
         * Receive the next value, or `null` once the channel is closed and drained.
         *
         * Convenient, but it cannot tell a `null` payload from a closed channel: use `next()` or `foreach` when `null` is a real value.
         *
         * @return mixed  the received value, or null when the channel is closed and drained
         * @throws CancelledException  when the task is cancelled while waiting
         * @see next
         * @example doc_async_channel
         */
        // The terse receive: the value, or null once the channel is closed and
        // drained. Convenient, but it cannot carry a legitimate null payload —
        // use {@see next()} or `foreach` when null is a real value.
        public function recv(): mixed
        {
            return $this->next()->value;
        }

        /** Take from a parked sender (unbuffered rendezvous), skipping dead ones. */
        private function takeFromSender(): ?Received
        {
            while (true) {
                $s = $this->popSend();
                if ($s === null) { return null; }
                $v = $this->sendPopped;
                if (!$this->claimSender($s)) {
                    continue;   // cancelled or already claimed by another case
                }
                return new Received($v, true);
            }
        }

        /**
         * Commit to delivering ($value, $ok) to a parked receiver under the
         * single-claim rule that makes {@see select()} sound: a waiter parked on
         * several channels is won by the FIRST channel to reach it. Returns false
         * when the entry is stale — already claimed, settled, or cancelled — so
         * the caller discards it and tries the next one.
         */
        private function wakeReceiver(Task $r, mixed $value, bool $ok): bool
        {
            if ($r->state !== Task::PENDING || ($r->cancelRequested && $r->shield === 0)) {
                return false;
            }
            if ($r->selecting) {
                if ($r->selectClaimed) { return false; }
                $r->selectClaimed = true;
            }
            $r->chanValue = $value;
            $r->chanOk = $ok;
            $r->chanReady = $this;
            $r->chanSend = false;
            $r->chanHost = null;
            Scheduler::instance()->wake($r);
            return true;
        }

        /** The send-side mirror of {@see wakeReceiver} — claim a parked sender. */
        private function claimSender(Task $s): bool
        {
            if ($s->state !== Task::PENDING || ($s->cancelRequested && $s->shield === 0)) {
                return false;
            }
            if ($s->selecting) {
                if ($s->selectClaimed) { return false; }
                $s->selectClaimed = true;
            }
            $s->chanReady = $this;
            $s->chanSend = true;
            $s->chanHost = null;
            Scheduler::instance()->wake($s);
            return true;
        }

        // ── select() support ────────────────────────────────────────────────

        /**
         * @internal
         * Non-blocking receive attempt for the select() fast path.
         */
        public function trySelectRecv(): ?Received
        {
            if (\count($this->buffer) > 0) {
                $v = \array_shift($this->buffer);
                $this->promoteSender();
                return new Received($v, true);
            }
            $taken = $this->takeFromSender();
            if ($taken !== null) {
                return $taken;
            }
            if ($this->closed) {
                return new Received(null, false);
            }
            return null;
        }

        /**
         * @internal
         * Non-blocking send attempt for the select() fast path.
         */
        public function trySelectSend(mixed $value): bool
        {
            if ($this->closed) {
                throw new ChannelClosedException('send on a closed channel');
            }
            if ($this->handOff($value)) {
                return true;
            }
            if (\count($this->buffer) < $this->cap) {
                $this->buffer[] = $value;
                return true;
            }
            return false;
        }

        /**
         * @internal
         * Park $t on this channel's receive queue (select() slow path).
         */
        public function registerSelectRecv(Task $t): void
        {
            $t->chanSlot = -1;   // in several queues at once — no single slot to hold
            $this->recvQ[] = $t;
            $t->selectSlots[$this->queueKey(false)] = \count($this->recvQ) - 1;
        }

        /**
         * @internal
         * Park $t on this channel's send queue offering $value (select() slow path).
         */
        public function registerSelectSend(Task $t, mixed $value): void
        {
            $t->chanSlot = -1;
            $this->sendQ[] = $t;
            $this->sendVal[] = $value;
            $t->selectSlots[$this->queueKey(true)] = \count($this->sendQ) - 1;
        }

        /**
         * Remove a parked task from BOTH queues — a select loser, or a task the
         * scheduler just cancelled. O(1) for every ordinary send()/next() park,
         * which carries this channel's slot in {@see Task::$chanSlot}, and O(1) for
         * a {@see select()} waiter too, which carries one slot PER QUEUE it sits in
         * ({@see Task::$selectSlots}) because no single index can describe a task
         * parked on several channels at once.
         *
         * The scan below is the safety net, not the path: it survives a caller that
         * removes a waiter some other way, and it walks only the live tail.
         * @internal
         */
        public function removeWaiter(Task $t): void
        {
            $s = $t->chanSlot;
            if ($s >= 0) {
                if ($s < \count($this->recvQ) && $this->recvQ[$s] === $t) {
                    $this->recvQ[$s] = null;
                    $t->chanSlot = -1;
                    return;
                }
                if ($s < \count($this->sendQ) && $this->sendQ[$s] === $t) {
                    $this->sendQ[$s] = null;
                    $this->sendVal[$s] = null;   // drop the offered value with it
                    $t->chanSlot = -1;
                    return;
                }
            }
            // A select waiter. Both keys are consulted: one select may offer a send
            // AND a recv on the same channel, so this task can be in both queues.
            // The `=== $t` test still gates every write — a stale index (the winner
            // popped us, or the queue was compacted) then falls through to the scan
            // rather than tombstoning whoever now holds that slot.
            $hit = false;
            $rk = $this->queueKey(false);
            if (isset($t->selectSlots[$rk])) {
                $rs = $t->selectSlots[$rk];
                unset($t->selectSlots[$rk]);
                if ($rs < \count($this->recvQ) && $this->recvQ[$rs] === $t) {
                    $this->recvQ[$rs] = null;
                    $hit = true;
                }
            }
            $sk = $this->queueKey(true);
            if (isset($t->selectSlots[$sk])) {
                $ss = $t->selectSlots[$sk];
                unset($t->selectSlots[$sk]);
                if ($ss < \count($this->sendQ) && $this->sendQ[$ss] === $t) {
                    $this->sendQ[$ss] = null;
                    $this->sendVal[$ss] = null;
                    $hit = true;
                }
            }
            if ($hit) {
                return;
            }
            $n = \count($this->recvQ);
            for ($i = $this->recvHead; $i < $n; $i++) {
                if ($this->recvQ[$i] === $t) { $this->recvQ[$i] = null; }
            }
            $n = \count($this->sendQ);
            for ($i = $this->sendHead; $i < $n; $i++) {
                if ($this->sendQ[$i] === $t) {
                    $this->sendQ[$i] = null;
                    $this->sendVal[$i] = null;
                }
            }
        }

        /** Move one parked sender's value into a buffer slot freed by a recv. */
        private function promoteSender(): void
        {
            while (\count($this->buffer) < $this->cap) {
                $s = $this->popSend();
                if ($s === null) { return; }
                $v = $this->sendPopped;
                if (!$this->claimSender($s)) { continue; }
                $this->buffer[] = $v;
                return;
            }
        }

        /**
         * Close the channel. Calling it again does nothing.
         *
         * Values already buffered can still be received. Tasks parked in a receive wake with `ok` false (or `null` from `recv()`); tasks parked in a send, and every later `send()`, throw `ChannelClosedException`. The usual pattern is for the producer to close the channel, so that consumers' `foreach` loops end.
         *
         * @see ChannelClosedException
         * @example doc_async_channel
         */
        // Close: parked receivers report !ok, parked/future senders throw.
        public function close(): void
        {
            if ($this->closed) {
                return;
            }
            $this->closed = true;
            $sched = Scheduler::instance();

            while (true) {
                $r = $this->popRecv();
                if ($r === null) { break; }
                $this->wakeReceiver($r, null, false);
            }

            // Wake parked senders; each re-checks $closed on resume and throws.
            while (true) {
                $s = $this->popSend();
                if ($s === null) { break; }
                $s->chanHost = null;
                $sched->wake($s);
            }
        }
    }

    /**
     * `foreach ($channel as $value)`. A plain Iterator rather than a generator:
     * each call is an ordinary frame on the fiber's own stack, so parking inside
     * it is just a fiber suspend with no generator machinery in between.
     * @internal
     */
    final class ChannelIterator implements \Iterator
    {
        private mixed $cur = null;
        private bool $ok = false;
        private int $i = -1;

        public function __construct(private Channel $ch) {}

        public function rewind(): void { $this->i = -1; $this->fetch(); }
        public function valid(): bool { return $this->ok; }
        public function current(): mixed { return $this->cur; }
        public function key(): mixed { return $this->i; }
        public function next(): void { $this->fetch(); }

        private function fetch(): void
        {
            $r = $this->ch->next();
            $this->ok = $r->ok;
            $this->cur = $r->value;
            if ($r->ok) { $this->i = $this->i + 1; }
        }
    }

    /**
     * A counting semaphore: the bound on "do N of these at a time".
     *
     * `acquire()` takes a permit and parks the task, not the process, while none is free, so a limiter costs nothing while it waits. Waiting tasks are woken in arrival order as permits are released. `withPermit()` is the safe form that releases the permit however the callable ends. For the common "map over a list, N at a time" shape see `mapConcurrent()`.
     *
     * ```php
     * $sem = new Async\Semaphore(10);
     * $sem->withPermit(fn() => fetch($url));
     * ```
     *
     * @see mapConcurrent
     * @see Mutex
     * @example doc_async_semaphore
     */
    final class Semaphore
    {
        private int $free;
        private int $permits;
        /** @var Task[] tasks waiting for a permit, FIFO */
        private array $waitQ = [];

        /**
         * Create a semaphore holding `$permits` permits.
         *
         * @param int $permits  number of permits; values below 1 are raised to 1
         */
        public function __construct(int $permits)
        {
            $this->free = $permits < 1 ? 1 : $permits;
            $this->permits = $this->free;
        }

        /**
         * Permits currently available.
         *
         * @return int  the number of permits that can be acquired without waiting
         */
        public function available(): int
        {
            return $this->free;
        }

        /**
         * Take a permit, suspending until one is free.
         *
         * Every `acquire()` must be paired with a `release()`; prefer `withPermit()`, which cannot forget.
         *
         * @throws CancelledException  when the task is cancelled while waiting (no permit is taken)
         * @see release
         * @see withPermit
         */
        public function acquire(): void
        {
            $sched = Scheduler::instance();
            while ($this->free === 0) {
                // A wake is a hint: another task may have taken the permit first,
                // so re-check rather than assume.
                $sched->checkCancel();
                $this->waitQ[] = $sched->current();
                \Fiber::suspend();
            }
            $this->free = $this->free - 1;
        }

        /**
         * Return a permit and wake the first waiting task.
         *
         * @throws \LogicException  when every permit is already free: a release without a matching acquire is a caller bug and would lift the bound
         * @see acquire
         */
        public function release(): void
        {
            if ($this->free >= $this->permits) {
                throw new \LogicException('Semaphore::release() without a matching acquire()');
            }
            $this->free = $this->free + 1;
            // Skip entries whose task died or was cancelled while queued.
            while (\count($this->waitQ) > 0) {
                $t = \array_shift($this->waitQ);
                if ($t->state === Task::PENDING && (!$t->cancelRequested || $t->shield > 0)) {
                    Scheduler::instance()->wake($t);
                    return;
                }
            }
        }

        /**
         * Hold a permit for the duration of `$fn`, releasing it however `$fn` ends.
         *
         * @param callable $fn  called with no arguments while the permit is held
         * @return mixed  the value returned by `$fn`
         * @throws \Throwable  whatever `$fn` throws, after the permit is released
         * @example doc_async_semaphore
         */
        public function withPermit(callable $fn): mixed
        {
            $this->acquire();
            try {
                return $fn();
            } finally {
                $this->release();
            }
        }
    }

    /**
     * A mutual-exclusion lock for a critical section that spans a suspend point.
     *
     * The scheduler is cooperative and single-threaded: nothing else runs between two suspend points, so an ordinary read-modify-write such as `$shared->n = $shared->n + 1` is already atomic. There is no data race to protect against, and no need for atomics. What a `Mutex` protects is interleaving: a section that suspends in the middle (an `await()`, a `delay()`, a stream read) lets other tasks run and observe or change half-updated state.
     *
     * ```php
     * $mu->withLock(function () use ($store) {
     *     $a = fetch();           // suspends: another task runs here
     *     $b = fetch();
     *     $store->write($a, $b);  // must not interleave with another writer
     * });
     * ```
     *
     * Waiting tasks are woken in arrival order. The lock is not reentrant: locking it again from the task that holds it throws `LogicException` instead of deadlocking. It is not tied to the owner on release: `unlock()` works from any task.
     *
     * @see Semaphore
     * @see Once
     * @example doc_async_mutex
     */
    final class Mutex
    {
        private bool $held = false;
        private ?Task $owner = null;
        /** @var Task[] tasks waiting for the lock, FIFO */
        private array $waitQ = [];

        /**
         * Whether the lock is currently held.
         *
         * @return bool  true while some task holds the lock
         */
        public function isLocked(): bool { return $this->held; }

        /**
         * Take the lock, suspending until it is free.
         *
         * @throws \LogicException  when the calling task already holds the lock
         * @throws CancelledException  when the task is cancelled while waiting (the lock is not taken)
         * @see withLock
         * @see tryLock
         */
        public function lock(): void
        {
            $sched = Scheduler::instance();
            $me = $sched->current();
            if ($this->held && $this->owner === $me) {
                throw new \LogicException('Async\\Mutex is not reentrant');
            }
            while ($this->held) {
                // A wake is a hint: another waiter may have taken the lock first.
                $sched->checkCancel();
                $this->waitQ[] = $me;
                \Fiber::suspend();
            }
            $this->held = true;
            $this->owner = $me;
        }

        /**
         * Take the lock only if it is free. Never suspends.
         *
         * @return bool  true if the lock was taken; false if someone holds it
         * @example doc_async_mutex
         */
        public function tryLock(): bool
        {
            if ($this->held) { return false; }
            $this->held = true;
            $this->owner = Scheduler::instance()->current();
            return true;
        }

        /**
         * Release the lock and wake the first waiting task.
         *
         * @throws \LogicException  when the lock is not held
         * @see lock
         */
        public function unlock(): void
        {
            if (!$this->held) {
                throw new \LogicException('unlock() on a mutex that is not held');
            }
            $this->held = false;
            $this->owner = null;
            // Skip entries whose task died or was cancelled while queued.
            while (\count($this->waitQ) > 0) {
                $t = \array_shift($this->waitQ);
                if ($t->state === Task::PENDING && (!$t->cancelRequested || $t->shield > 0)) {
                    Scheduler::instance()->wake($t);
                    return;
                }
            }
        }

        /**
         * Hold the lock for the duration of `$fn`, releasing it however `$fn` ends.
         *
         * @param callable $fn  called with no arguments while the lock is held
         * @return mixed  the value returned by `$fn`
         * @throws \Throwable  whatever `$fn` throws, after the lock is released
         * @example doc_async_mutex
         */
        public function withLock(callable $fn): mixed
        {
            $this->lock();
            try {
                return $fn();
            } finally {
                $this->unlock();
            }
        }
    }

    /**
     * Run something exactly once, however many tasks ask for it.
     *
     * The lazy initialiser: a connection pool, a parsed config. It exists because the work suspends; without it two tasks both see "not ready yet" and both build. Everyone who calls `run()` gets the same value, or the same error. Callers that arrive while the initialiser is running wait for it.
     *
     * ```php
     * $pool = $once->run(fn() => buildPool());
     * ```
     *
     * A cancelled initialiser is not a result: the state resets so the next caller can try again instead of inheriting someone else's cancellation. A failure other than cancellation is remembered and rethrown to every later caller.
     *
     * @see Mutex
     * @example doc_async_once
     */
    final class Once
    {
        private const FRESH = 0;
        private const RUNNING = 1;
        private const DONE = 2;

        private int $state = self::FRESH;
        private mixed $result = null;
        private ?\Throwable $error = null;
        /** @var Task[] tasks waiting for the in-flight initialiser */
        private array $waitQ = [];

        /**
         * Whether the initialiser has finished, with a value or with an error.
         *
         * @return bool  true once finished; false while fresh, running or after a cancelled attempt
         */
        public function hasRun(): bool { return $this->state === self::DONE; }

        /**
         * Run `$fn` unless it already ran, and return its result.
         *
         * The first caller runs `$fn`; concurrent callers wait and receive its result. Later calls return the stored value, or rethrow the stored error, without calling `$fn` again.
         *
         * @param callable $fn  the initialiser, called with no arguments at most once
         * @return mixed  the value `$fn` returned
         * @throws \Throwable  whatever `$fn` threw, to every caller
         * @throws CancelledException  when the running initialiser or this waiting task is cancelled
         * @example doc_async_once
         */
        public function run(callable $fn): mixed
        {
            $sched = Scheduler::instance();
            while ($this->state === self::RUNNING) {
                $sched->checkCancel();
                $this->waitQ[] = $sched->current();
                \Fiber::suspend();
            }
            if ($this->state === self::DONE) {
                if ($this->error !== null) { throw $this->error; }
                return $this->result;
            }

            $this->state = self::RUNNING;
            $failed = null;
            try {
                $this->result = $fn();
            } catch (\Throwable $e) {
                $failed = $e;
            }
            if ($failed instanceof CancelledException) {
                $this->state = self::FRESH;
                $this->wakeWaiters();
                throw $failed;
            }
            $this->error = $failed;
            $this->state = self::DONE;
            $this->wakeWaiters();
            if ($this->error !== null) { throw $this->error; }
            return $this->result;
        }

        private function wakeWaiters(): void
        {
            $q = $this->waitQ;
            $this->waitQ = [];
            $sched = Scheduler::instance();
            foreach ($q as $t) { $sched->wake($t); }
        }
    }

    /**
     * @internal
     * A pooled connection and its age.
     */
    final class PoolEntry
    {
        public object $conn;
        public float $born = 0.0;
        public float $idleSince = 0.0;

        public function __construct(object $conn, float $now)
        {
            $this->conn = $conn;
            $this->born = $now;
            $this->idleSince = $now;
        }
    }

    /**
     * @internal
     * One task parked in {@see Pool::acquire()}. A grant hands over an entry, or (entry null) a capacity ticket to create one.
     */
    final class PoolWaiter
    {
        public Task $task;
        public ?PoolEntry $entry = null;
        public bool $granted = false;
        public bool $closed = false;

        public function __construct(Task $task)
        {
            $this->task = $task;
        }
    }

    /**
     * A bounded, FIFO pool of connections (or any objects), shared by tasks.
     *
     * At most `$max` live objects exist at any time. A task that wants one beyond that parks until an object comes back; waiters are served in arrival order and a newcomer never overtakes a waiter. A returned object or freed capacity is handed to the first live waiter, so a waiter that is cancelled or times out neither consumes a slot nor loses a wake-up. Objects are created lazily by the factory, on the first `acquire()` that needs one.
     *
     * ```php
     * $pool = new Async\Pool(fn() => new Conn(), 10);
     * $rows = $pool->with(fn($c) => $c->query('select 1'));
     * ```
     *
     * Optional hooks keep the objects healthy: `$reset` runs on every `release()` (under `shield()`, so it may suspend), `$ping` validates an idle object before it is handed out, `$maxLifetime` and `$idleTimeout` retire old objects, and `$close` is called on every object the pool throws away. Objects only: the pool keys its books by object id. `Pool::pdo()` builds a pool of PDO connections.
     *
     * Prefer `with()`, which releases in a `finally`. `with()` discards, instead of returning, the object when its body was cancelled or failed with a `PDOException` whose SQLSTATE is class `08` (the connection is gone or half-read).
     *
     * @template T
     * @see Semaphore
     * @example doc_async_pool
     */
    final class Pool
    {
        /** @var callable */
        private $factory;
        /** @var ?callable */
        private $reset;
        /** @var ?callable */
        private $ping;
        /** @var ?callable */
        private $close;
        private int $max;
        private float $maxLifetime;
        private float $idleTimeout;
        private bool $closed = false;
        /** Capacity in use: checked out, being created or validated, or handed to a waiter. */
        private int $busy = 0;
        private int $created = 0;
        private int $discarded = 0;
        /** @var PoolEntry[] idle objects, most recently used last */
        private array $idle = [];
        /** @var array<int,PoolEntry> checked-out entries by spl_object_id */
        private array $out = [];
        /** @var PoolWaiter[] FIFO */
        private array $waiters = [];

        /**
         * Create a pool.
         *
         * @param callable $factory  creates a new object; must return an object
         * @param int $max  maximum number of live objects, at least 1
         * @param ?callable $reset  called with the object on every `release()`; if it throws, the object is discarded
         * @param ?callable $ping  called with an idle object before `acquire()` hands it out; a `false` result or an exception discards the object (a freshly created object is not pinged)
         * @param float $maxLifetime  seconds after which an object is retired when next considered; 0 means unlimited
         * @param float $idleTimeout  seconds an object may sit idle before it is retired; 0 means unlimited
         * @param ?callable $close  called with every object the pool discards
         * @throws \ValueError  when `$max` is below 1
         */
        public function __construct(callable $factory, int $max, ?callable $reset = null, ?callable $ping = null,
                                    float $maxLifetime = 0.0, float $idleTimeout = 0.0, ?callable $close = null)
        {
            $this->factory = $factory;
            if ($max < 1) { throw new \ValueError('Async\\Pool::__construct(): Argument #2 ($max) must be greater than 0'); }
            $this->max = $max;
            $this->reset = $reset;
            $this->ping = $ping;
            $this->maxLifetime = $maxLifetime;
            $this->idleTimeout = $idleTimeout;
            $this->close = $close;
        }

        /**
         * A pool of PDO connections.
         *
         * `release()` calls `PDO::resetSession()` (rolling back an open transaction and clearing session state) and `acquire()` pings an idle connection with `PDO::ping()`. For `$maxLifetime`, `$idleTimeout` or a `$close` callback build the pool with `new Pool(...)`. The pool holds no connection until the first `acquire()`.
         *
         * ```php
         * $pool = Async\Pool::pdo('pgsql:host=db;dbname=app', 'u', 'pw', [], 10);
         * $rows = $pool->with(fn(PDO $db) => $db->query('select 1')->fetchAll());
         * ```
         *
         * @param string $dsn  the PDO data source name
         * @param ?string $user  the database user
         * @param ?string $pass  the database password
         * @param array<int,mixed> $options
         * @param int $max  maximum number of connections, at least 1
         * @return Pool  a pool whose objects are `PDO` instances
         * @throws \ValueError  when `$max` is below 1
         */
        // A pool of PDO connections: release() calls PDO::resetSession(), acquire() PDO::ping().
        // PDO is named by string so that Async\ does not pull the PDO prelude into programs that never use it; the
        // PDO gate also fires on the identifier `pdo`, i.e. on a call to this very method.
        //
        public static function pdo(string $dsn, ?string $user, ?string $pass, array $options, int $max): Pool
        {
            // No class_exists() guard: PDO links on the demand gate (the identifier `pdo` of a call to this method is
            // enough), and `new $cls` resolves against the linked classes.
            $cls = 'PDO';
            return new Pool(
                function () use ($cls, $dsn, $user, $pass, $options): object { return new $cls($dsn, $user, $pass, $options); },
                $max,
                function (object $c): void { $c->resetSession(); },
                function (object $c): bool { return $c->ping(); }
            );
        }

        /**
         * Take an object, creating one while there is capacity, else park FIFO until one is free.
         *
         * The wait for a free object is bounded by `$timeout`; creating or validating the object is not. Pair every `acquire()` with `release()` or `discard()`, or use `with()`.
         *
         * @param ?float $timeout  seconds to wait for a free object, or null to wait without a limit
         * @throws TimeoutException when $timeout seconds pass first
         * @throws \RuntimeException  when the pool is closed, or closed while waiting
         * @throws CancelledException  when the task is cancelled while waiting
         * @return T  an object checked out to the caller
         * @see with
         * @see release
         */
        // Take an object, creating one while there is capacity, else park FIFO.
        public function acquire(?float $timeout = null): mixed
        {
            $sched = Scheduler::instance();
            $sched->checkCancel();
            if ($this->closed) { throw new \RuntimeException('Async\\Pool is closed'); }
            $entry = null;
            if (\count($this->waiters) === 0) {
                $this->sweep();
                $n = \count($this->idle);
                if ($n > 0) {
                    $entry = \array_pop($this->idle);
                    $this->busy = $this->busy + 1;
                } elseif ($this->busy < $this->max) {
                    $this->busy = $this->busy + 1;
                } else {
                    $entry = $this->park($sched, $timeout);
                }
            } else {
                $entry = $this->park($sched, $timeout);
            }
            return $this->checkout($entry);
        }

        /**
         * Return an object to the pool.
         *
         * Runs the `$reset` hook (shielded, so it may suspend), then hands the object to the first waiter or keeps it idle. If the hook throws, the object is discarded instead. When the pool is closed the object is dropped.
         *
         * @param mixed $conn  an object obtained from `acquire()`
         * @throws \LogicException  on a second release, or an object that is not checked out from this pool
         */
        // Return an object. A second release, or one of another pool's objects, is a LogicException.
        public function release(mixed $conn): void
        {
            $e = $this->claim($conn, 'release');
            $ok = true;
            if ($this->reset !== null && !$this->closed) {
                try {
                    $r = $this->reset;
                    shield(function () use ($r, $conn): void { $r($conn); });
                } catch (\Throwable $t) {
                    $ok = false;
                }
            }
            if ($ok) {
                $this->settle($e);
            } else {
                $this->drop($e);
                $this->free();
            }
        }

        /**
         * Throw an object away instead of returning it, because it is broken or its state is unknown.
         *
         * The capacity it held goes to the first waiter, and the `$close` hook, if any, is called with the object.
         *
         * @param mixed $conn  an object obtained from `acquire()`
         * @throws \LogicException  when the object is not checked out from this pool
         */
        // Throw an object away instead of returning it (it is broken, or its state is unknown).
        public function discard(mixed $conn): void
        {
            $e = $this->claim($conn, 'discard');
            $this->drop($e);
            $this->free();
        }

        /**
         * Acquire an object, run `$fn($object)`, and release it in a `finally`.
         *
         * The object is discarded instead of released when the body was cancelled, or failed with a `PDOException` whose SQLSTATE is class `08`. `with()` takes no timeout of its own: bound the whole call with `timeout()`.
         *
         * @param callable $fn  called with the object
         * @return mixed  the value returned by `$fn`
         * @throws \Throwable  whatever `$fn` throws, after the object is released or discarded
         * @see acquire
         * @example doc_async_pool
         */
        // acquire, run $fn($conn), release in `finally`; a cancelled body or a PDOException of SQLSTATE class 08 discards.
        public function with(callable $fn): mixed
        {
            $c = $this->acquire();
            $bad = false;
            try {
                return $fn($c);
            } catch (\Throwable $e) {
                // PDOException is named by string (the PDO gate must not follow Async\); its SQLSTATE is the `sqlstate` property
                if ($e instanceof CancelledException || (\is_a($e, 'PDOException') && \strncmp($e->sqlstate, '08', 2) === 0)) {
                    $bad = true;
                }
                throw $e;
            } finally {
                if ($bad) { $this->discard($c); } else { $this->release($c); }
            }
        }

        /**
         * Close the pool. Calling it again does nothing.
         *
         * New `acquire()` calls are refused, every waiter wakes with a `RuntimeException`, and idle objects are dropped. Objects still checked out are dropped when they come back.
         *
         * @see acquire
         */
        public function close(): void
        {
            if ($this->closed) { return; }
            $this->closed = true;
            $sched = Scheduler::instance();
            $q = $this->waiters;
            $this->waiters = [];
            foreach ($q as $w) {
                $w->closed = true;
                $sched->wake($w->task);
            }
            $idle = $this->idle;
            $this->idle = [];
            foreach ($idle as $e) { $this->drop($e); }
        }

        /**
         * Counters for monitoring the pool.
         *
         * @return array<string,int> `idle`, `busy`, `waiting`, `created` and `discarded`
         * @example doc_async_pool
         */
        public function stats(): array
        {
            return [
                'idle' => \count($this->idle),
                'busy' => $this->busy,
                'waiting' => \count($this->waiters),
                'created' => $this->created,
                'discarded' => $this->discarded,
            ];
        }

        // ── internals ──────────────────────────────────────────────────────

        private function claim(mixed $conn, string $what): PoolEntry
        {
            $id = \is_object($conn) ? \spl_object_id($conn) : -1;
            if (!isset($this->out[$id])) {
                throw new \LogicException('Async\\Pool::' . $what . '(): the object is not checked out from this pool');
            }
            $e = $this->out[$id];
            unset($this->out[$id]);
            return $e;
        }

        /** Parks FIFO until a grant: an entry, or null = capacity to create one. Holds one `busy` ticket on return. */
        private function park(Scheduler $sched, ?float $timeout): ?PoolEntry
        {
            $w = new PoolWaiter($sched->current());
            $this->waiters[] = $w;
            $deadline = $timeout === null ? 0.0 : \__mc_monotonic_f() + $timeout;
            try {
                while (!$w->granted && !$w->closed) {
                    $sched->checkCancel();
                    if ($timeout !== null) {
                        if (\__mc_monotonic_f() >= $deadline) {
                            throw new TimeoutException('Async\\Pool::acquire() timed out after ' . (string) $timeout . 's');
                        }
                        $sched->armTimer($deadline);
                    }
                    try {
                        \Fiber::suspend();
                    } finally {
                        if ($timeout !== null) { $sched->disarmTimer(); }
                    }
                }
            } catch (\Throwable $t) {
                if ($w->granted) {
                    // the grant arrived and cannot be used: pass it on
                    if ($w->entry !== null) { $this->settle($w->entry); } else { $this->free(); }
                } else {
                    $this->forget($w);
                }
                throw $t;
            }
            if ($w->closed || $this->closed) {
                // close() ran after the grant and before this task resumed: give the grant back (a closed pool drops it)
                if ($w->granted) {
                    if ($w->entry !== null) { $this->settle($w->entry); } else { $this->free(); }
                }
                throw new \RuntimeException('Async\\Pool is closed');
            }
            return $w->entry;
        }

        private function forget(PoolWaiter $w): void
        {
            $keep = [];
            foreach ($this->waiters as $x) {
                if ($x !== $w) { $keep[] = $x; }
            }
            $this->waiters = $keep;
        }

        /** Validates $entry (null = nothing to validate) or creates a fresh object. A `busy` ticket is held on entry; a failure gives it up. */
        private function checkout(?PoolEntry $entry): object
        {
            try {
                if ($entry !== null && !$this->usable($entry)) {
                    $this->drop($entry);
                    $entry = null;
                }
                if ($entry === null) {
                    $f = $this->factory;
                    $c = $f();
                    if (!\is_object($c)) { throw new \UnexpectedValueException('Async\\Pool: the factory must return an object'); }
                    $this->created = $this->created + 1;
                    $entry = new PoolEntry($c, \__mc_monotonic_f());
                }
            } catch (\Throwable $t) {
                if ($entry !== null) { $this->drop($entry); }
                $this->free();
                throw $t;
            }
            $this->out[\spl_object_id($entry->conn)] = $entry;
            return $entry->conn;
        }

        private function expired(PoolEntry $e, float $now): bool
        {
            return ($this->maxLifetime > 0.0 && $now - $e->born > $this->maxLifetime)
                || ($this->idleTimeout > 0.0 && $now - $e->idleSince > $this->idleTimeout);
        }

        private function usable(PoolEntry $e): bool
        {
            if ($this->expired($e, \__mc_monotonic_f())) { return false; }
            if ($this->ping === null) { return true; }
            try {
                $p = $this->ping;
                return $p($e->conn) === true;
            } catch (\Exception $x) {
                return false;
            }
        }

        private function sweep(): void
        {
            if ($this->maxLifetime <= 0.0 && $this->idleTimeout <= 0.0) { return; }
            $now = \__mc_monotonic_f();
            $keep = [];
            foreach ($this->idle as $e) {
                if ($this->expired($e, $now)) { $this->drop($e); } else { $keep[] = $e; }
            }
            $this->idle = $keep;
        }

        private function drop(PoolEntry $e): void
        {
            $this->discarded = $this->discarded + 1;
            if ($this->close !== null) {
                try {
                    $c = $this->close;
                    $c($e->conn);
                } catch (\Throwable $t) {
                    // a connection being thrown away has nothing left to report
                }
            }
        }

        /** A healthy object comes back holding a `busy` ticket: to the first waiter, else idle. */
        private function settle(PoolEntry $e): void
        {
            if ($this->closed) {
                $this->drop($e);
                $this->busy = $this->busy - 1;
                return;
            }
            $w = $this->nextWaiter();
            if ($w !== null) {
                $w->entry = $e;
                $w->granted = true;
                Scheduler::instance()->wake($w->task);
                return;
            }
            $e->idleSince = \__mc_monotonic_f();
            $this->busy = $this->busy - 1;
            $this->idle[] = $e;
        }

        /** Gives a `busy` ticket up (the object was discarded or never made) and offers the capacity to the first waiter. */
        private function free(): void
        {
            $this->busy = $this->busy - 1;
            if ($this->closed) { return; }
            $w = $this->nextWaiter();
            if ($w !== null) {
                $this->busy = $this->busy + 1;
                $w->granted = true;
                Scheduler::instance()->wake($w->task);
            }
        }

        /** The first waiter that is still alive; dead ones (cancelled, finished) are skipped and removed. */
        private function nextWaiter(): ?PoolWaiter
        {
            while (\count($this->waiters) > 0) {
                $w = \array_shift($this->waiters);
                if ($w->task->state === Task::PENDING && (!$w->task->cancelRequested || $w->task->shield > 0)) { return $w; }
            }
            return null;
        }
    }

    /**
     * The ambient view of the scope the calling task is in: cancellation, the effective deadline, and scoped values.
     *
     * These are static methods that answer for the calling task, so a helper deep in the call stack can check for cancellation or read the request id without being passed anything. Outside `async()` there is no scope: `isCancelled()` is false, `deadline()`, `remaining()` and `value()` return null.
     *
     * ```php
     * Context::withValue('request-id', $id, function () {
     *     spawn(fn() => log(Context::value('request-id')));
     * });
     * ```
     *
     * @see CancellationToken
     * @see timeout
     * @example doc_async_context
     */
    // The ambient view of the scope the calling task is in: cancellation, the
    // effective deadline, and scoped values.
    final class Context
    {
        /**
         * The innermost scope open in the calling task.
         *
         * Safe to call anywhere: it never builds the engine.
         *
         * @return ?TaskGroup  the scope, or null outside `async()`
         */
        // The innermost scope open in the calling task, or null outside async().
        // A QUERY: it must not build the engine — one built here, before a
        // fork, hands every child a reactor fd that is dead (kqueue) or shared
        // with the parent (epoll).
        public static function currentScope(): ?TaskGroup
        {
            return Scheduler::hasInstance() ? Scheduler::instance()->currentGroup() : null;
        }

        /**
         * The cancellation handle of the scope the calling task is in.
         *
         * @return CancellationToken  a read-only view of the current scope
         * @throws \LogicException  outside `async()`, where there is no scope
         * @see TaskGroup::token
         */
        public static function token(): CancellationToken
        {
            $group = self::currentScope();
            if ($group === null) {
                throw new \LogicException('Context::token() outside Async\\async() — no scope');
            }
            return $group->token();
        }

        /**
         * Whether the calling task's scope, or any ancestor, has been cancelled.
         *
         * @return bool  true once cancellation was requested; false outside `async()`
         */
        public static function isCancelled(): bool
        {
            $group = self::currentScope();
            while ($group !== null) {
                if ($group->cancelled) { return true; }
                $group = $group->parent;
            }
            return false;
        }

        /**
         * Cancellation checkpoint: throw if the calling task's scope was cancelled.
         *
         * Call it at loop heads in long CPU-bound tasks, which never reach a suspend point where cancellation would otherwise be delivered.
         *
         * @throws CancelledException  when the scope was cancelled
         */
        public static function throwIfCancelled(): void
        {
            if (self::isCancelled()) {
                throw new CancelledException('task cancelled');
            }
        }

        /**
         * The effective deadline of the calling task as a unix time.
         *
         * The earliest deadline of the enclosing `timeout()` scopes; a nested scope can only tighten it.
         *
         * @return ?float  unix timestamp, or null when there is no deadline
         * @see timeout
         */
        public static function deadline(): ?float
        {
            $group = self::currentScope();
            return $group === null ? null : __wallDeadline($group->deadlineAt());
        }

        /**
         * Seconds left before the effective deadline, never negative.
         *
         * @return ?float  seconds remaining, or null when unbounded
         * @example doc_async_context
         */
        public static function remaining(): ?float
        {
            $group = self::currentScope();
            $d = $group === null ? null : $group->deadlineAt();
            if ($d === null) { return null; }
            $left = $d - \__mc_monotonic_f();
            return $left > 0.0 ? $left : 0.0;
        }

        /**
         * A value bound by an enclosing `withValue()` scope.
         *
         * The request-id or correlation-id carrier: every task spawned inside the binding scope sees the value, nothing outside does. An inner binding shadows an outer one.
         *
         * @param string $key  the name the value was bound under
         * @return mixed  the bound value, or null when unbound
         * @see withValue
         * @example doc_async_context
         */
        // A value bound by an enclosing {@see withValue()} scope, or null. The
        // request-id / correlation-id carrier: every task spawned inside the
        // binding scope sees it, nothing outside does.
        public static function value(string $key): mixed
        {
            $g = self::currentScope();
            while ($g !== null) {
                if (\array_key_exists($key, $g->values)) { return $g->values[$key]; }
                $g = $g->parent;
            }
            return null;
        }

        /**
         * Bind `$key` to `$value` for the duration of `$body`.
         *
         * `$body` runs in a scope of its own, so it is joined like any other scope: every task it spawns finishes before `withValue()` returns.
         *
         * @param string $key  the name to bind
         * @param mixed $value  the value to bind
         * @param callable $body  called with the new `TaskGroup`
         * @return mixed  the value returned by `$body`
         * @see value
         * @example doc_async_context
         */
        public static function withValue(string $key, mixed $value, callable $body): mixed
        {
            return TaskGroup::run(function (TaskGroup $g) use ($key, $value, $body) {
                $g->values[$key] = $value;
                return $body($g);
            });
        }
    }

    /**
     * The engine: a run queue, an Io\Poll reactor and a timer heap. One per
     * async() call — the singleton is torn down when run() returns, so repeated
     * async() calls in one program are fully independent.
     * @internal
     */
    final class Scheduler
    {
        private static ?Scheduler $instance = null;
        /** The process that built $instance — a fork inherits it. {@see forRun()} */
        private static int $instancePid = 0;

        /** @var Task[] tasks ready to resume (the run queue) */
        private array $ready = [];
        private ?Task $running = null;
        /** Tasks created and not yet settled — deadlock detection. */
        private int $live = 0;

        /** The implicit root scope — what {@see cancelRoot()} stops. */
        private ?TaskGroup $root = null;
        /** True once the signal pump daemon task exists ({@see pollSignals()}). */
        private bool $signalPolling = false;
        /** The parked pump, the signalfd (Linux) and how many signos are armed. */
        private ?Task $sigTask = null;
        private int $sigFd = -1;
        private bool $sigKqueue = false;
        private int $sigArmed = 0;

        private \Io\Poll\Context $reactor;
        /** @var array<int, \Io\Poll\Watcher> fd → its PERSISTENT reactor watcher */
        private array $connWatcher = [];
        /** @var array<int, Task> fd → the task parked on readability */
        private array $readWaiter = [];
        /** @var array<int, Task> fd → the task parked on writability */
        private array $writeWaiter = [];
        /** @var array<int, bool> fd → is Write currently armed on its watcher */
        private array $writeArmed = [];
        /** @var array<int, SelectReg> fd → head of the select-interest chain */
        private array $selWaiter = [];
        /** Parked-on-I/O task count (NOT registered-fd count: an idle fd is not work). */
        private int $ioWaiters = 0;
        /** @var array<int, Task[]> tasks parked in waitPoolIdle(), by Resource id */
        private array $idleWaiters = [];

        /**
         * The blocking-offload pool. Per PROCESS, not per run: its threads and pipes
         * outlive an async() run; a fork's child (threads do not survive fork)
         * closes the inherited pipe ends and builds its own on first use.
         * $poolIds holds each pipe end's identity (\__mc_fd_pipe_id) from creation:
         * a child closes an inherited number only while it still names that pipe,
         * never a file a daemonizing child has since opened on the same number.
         */
        private static int $poolPid = 0;
        private static int $poolSubR = -1;
        private static int $poolSubmit = -1;
        private static int $poolDoneR = -1;
        private static int $poolDoneW = -1;
        private static int $poolThreads = 0;
        /** @var array<int, string> fd → pipe identity */
        private static array $poolIds = [];
        /** True when the pool could not start (pipe or pthread failure): run inline. */
        private static bool $poolInline = false;
        /** @var array<int, Task> job address → the task parked on it */
        private array $jobTask = [];
        private int $nOffloaded = 0;

        /** @var float[] binary min-heap of deadlines, parallel to tmTask */
        private array $tmDeadline = [];
        /** @var Task[] the task each heap slot belongs to */
        private array $tmTask = [];
        /** @var int[] the {@see Task::$timerSeq} each slot was pushed under */
        private array $tmSeq = [];
        /** Live (non-cancelled) timer count — cancelled slots are deleted lazily. */
        private int $tmLive = 0;

        /** Head of the live-task list + the id counter, both for {@see report()}. */
        private ?Task $taskHead = null;
        private int $nextTaskId = 0;

        /**
         * Loop-hog watchdog: how long one task may hold the loop, in SECONDS.
         * 0.0 = off, and off costs one float compare per resume — {@see step()} is
         * the 150k-rps path.
         *
         * A cooperative loop cannot preempt, so this reports AFTER the fact — which
         * is the whole point: the failure mode it catches (regular-file I/O, a
         * CPU-bound stretch with no suspend point, a blocking fallback) is invisible
         * otherwise. Every other task simply stops for that long.
         *
         * Set by `MANTICORE_ASYNC_WATCHDOG` (milliseconds) or {@see watchdog()}.
         */
        private float $watchdog = 0.0;

        /** @var int[] monotonic engine counters, exposed by {@see Async\stats()} */
        private int $nSpawned = 0;
        private int $nSettled = 0;
        private int $nCancelled = 0;
        private int $nWakes = 0;
        private int $nReactorWaits = 0;
        private int $nTimerFires = 0;
        private int $nWatchdog = 0;

        /**
         * Resolver cache, host → address and host → expiry (two parallel assocs, so
         * neither holds a nested array). It lives HERE because the stdlib cannot own
         * an assoc in a static, and because a scheduler run is exactly the lifetime a
         * per-program DNS cache wants: `async()` drops the singleton on the way out,
         * so nothing survives into the next run to go stale.
         * @var array<string,string> $dnsIp
         * @var array<string,float>  $dnsExp
         */
        private array $dnsIp = [];
        private array $dnsExp = [];

        private function __construct()
        {
            $this->reactor = new \Io\Poll\Context(\Io\Poll\Backend::Auto);
            // getenv is `string|false` (a cell) — unbox before comparing.
            $ms = \getenv('MANTICORE_ASYNC_WATCHDOG');
            if ($ms !== false && $ms !== '') {
                $this->setWatchdog((float)(string)$ms);
            }
        }

        /** Threshold in MILLISECONDS; <= 0 turns it off. {@see $watchdog} */
        public function setWatchdog(float $milliseconds): void
        {
            $this->watchdog = $milliseconds > 0.0 ? $milliseconds / 1000.0 : 0.0;
        }

        public static function instance(): Scheduler
        {
            if (self::$instance === null) {
                self::$instance = new Scheduler();
                self::$instancePid = \getmypid();
            }
            return self::$instance;
        }

        /**
         * The engine an async() run starts on. An IDLE engine another process
         * built is a fork's inheritance: its reactor fd is dead (kqueue is not
         * inherited across fork) or shared with the parent (epoll), so the
         * child starts a fresh one. A RUNNING engine is never replaced — a fork
         * inside a loop is unsupported ({@see \pcntl_fork()}).
         */
        public static function forRun(): Scheduler
        {
            if (self::$instance !== null && self::$instance->root === null && self::$instancePid !== \getmypid()) {
                self::$instance = null;
            }
            return self::instance();
        }

        /** Whether a loop is up — {@see Async\dump()} must not CREATE one. */
        public static function hasInstance(): bool
        {
            return self::$instance !== null;
        }

        /** The innermost scope open in the RUNNING task. Null outside the loop. */
        public function currentGroup(): ?TaskGroup
        {
            $r = $this->running;
            return $r === null ? null : $r->scope;
        }

        public function current(): Task
        {
            return $this->running;
        }

        /** This task's recv scratch buffer, grown to at least $len bytes. */
        public function readBuf(int $len): \Ffi\Ptr
        {
            $me = $this->running;
            if ($me->rbuf === null || $len > $me->rbufLen) {
                if ($me->rbuf !== null) { \Runtime\Libc\free($me->rbuf); }
                $me->rbuf = \Runtime\Libc\calloc($len, 1);
                $me->rbufLen = $len;
            }
            return $me->rbuf;
        }

        /** @param mixed[] $args */
        public function newTask(callable $fn, array $args, TaskGroup $owner, bool $daemon = false): Task
        {
            $fiber = new \Fiber(function () use ($fn, $args) {
                return $fn(...$args);
            });
            $task = new Task($fiber, $owner, $owner);
            $task->daemon = $daemon;
            $this->nextTaskId = $this->nextTaskId + 1;
            $task->id = $this->nextTaskId;
            // Link into the live-task list (head insert) so dump() can enumerate.
            $task->allNext = $this->taskHead;
            if ($this->taskHead !== null) { $this->taskHead->allPrev = $task; }
            $this->taskHead = $task;
            if (!$daemon) { $this->live = $this->live + 1; }
            $this->nSpawned = $this->nSpawned + 1;
            $task->queued = true;
            $this->ready[] = $task;
            return $task;
        }

        /**
         * Cached address for $host, or '' when absent or expired. Called from the
         * stdlib resolver through the netpoller hook.
         */
        public function dnsLookup(string $host): string
        {
            if (!isset($this->dnsIp[$host])) {
                return '';
            }
            $exp = $this->dnsExp[$host] ?? 0.0;
            if ($exp <= \__mc_monotonic_f()) {
                unset($this->dnsIp[$host]);
                unset($this->dnsExp[$host]);
                return '';
            }
            return $this->dnsIp[$host];
        }

        /**
         * Remember $host → $ip for $ttl seconds. The TTL is the record's own, capped
         * at 5 minutes: a long TTL on a value we cannot invalidate would outlive a
         * real deployment change, and a resolver cache is a latency optimisation, not
         * a source of truth.
         */
        public function dnsStore(string $host, string $ip, int $ttl): void
        {
            if ($host === '' || $ip === '') {
                return;
            }
            $secs = $ttl > 300 ? 300 : $ttl;
            $this->dnsIp[$host] = $ip;
            $this->dnsExp[$host] = \__mc_monotonic_f() + (float)$secs;
        }

        /**
         * A human-readable snapshot of the engine: every live task with what it is
         * parked on, plus the reactor/timer counters. This is the answer to "the
         * program hangs and I have no idea why" — print it from a signal handler, or
         * read it off a DeadlockException, which embeds it.
         */
        public function report(): string
        {
            $out = 'async: ' . (string)$this->live . ' live task(s), '
                 . (string)$this->ioWaiters . ' parked on I/O, '
                 . (string)$this->tmLive . ' on timers, '
                 . (string)\count($this->ready) . " ready\n";
            $t = $this->taskHead;
            if ($t === null) {
                return $out . "  (no live tasks)\n";
            }
            while ($t !== null) {
                $cur = $t === $this->running ? '* ' : '  ';
                $out = $out . $cur . $t->describe() . "\n";
                $t = $t->allNext;
            }
            return $out;
        }

        // ── the run entry ──────────────────────────────────────────────────
        public function run(callable $main, string $site = ''): mixed
        {
            // A run starts with no failure to its name: otherwise a second async()
            // in the same program would report the FIRST one's provenance for its
            // own, unrelated exception.
            self::$lastFailure = '';
            $root = new TaskGroup(null);
            $this->root = $root;
            $rootTask = $this->newTask($main, [], $root);
            $rootTask->origin = $site;
            $rootTask->idx = 0;
            $root->children[] = $rootTask;
            $this->installNetpoller();
            $this->loop();
            $this->clearNetpoller();

            $stuck = $this->live > 0;
            $watchdogOn = $this->watchdog > 0.0;
            $failure = $root->failure;
            $result = $rootTask->result;
            // A CancelledException that reached the top WITHOUT the root actually
            // being cancelled did not come from a shutdown — it leaked out of some
            // await() and would otherwise end the program silently with rc=0.
            // Deliberate shutdown ({@see shutdownOn()}) sets cancelRequested, and
            // that path still returns normally.
            if ($failure === null && $rootTask->state === Task::FAILED
                && !$rootTask->cancelRequested) {
                $failure = $rootTask->error;
            }
            // The deadlock report must be taken BEFORE the singleton is dropped —
            // "all tasks are asleep" with no further detail is useless when a real
            // program hangs, so the message carries the task table.
            $stuckReport = $stuck ? $this->report() : '';
            // The signalfd belongs to this run, like the reactor itself.
            if ($this->sigFd >= 0) {
                \__mc_iopoll_close($this->sigFd);
                $this->sigFd = -1;
            }
            // Dropping the singleton drops the reactor (Io\Poll\Context::__destruct
            // closes its kqueue/epoll fd) and every queue — the next async() in the
            // same program starts from a clean engine.
            self::$instance = null;
            if ($failure !== null) {
                // On the same channel and under the same knob as the watchdog: a
                // program that asked to be told about its loop wants this too, and
                // one that catches the exception and carries on does not need the
                // noise. {@see failure()} reads it either way.
                if ($watchdogOn && self::$lastFailure !== '') {
                    \fwrite(\STDERR, "async: failure — " . self::$lastFailure . "\n");
                }
                throw $failure;
            }
            if ($stuck) {
                throw new DeadlockException(
                    "async: every task is asleep and nothing can wake them — deadlock\n"
                    . $stuckReport);
            }
            return $result;
        }

        // ── transparent I/O seam ───────────────────────────────────────────
        // Plain fread/fwrite/stream_socket_accept/fclose consult \Runtime\AsyncHook
        // and route their would-block through these, so ordinary blocking-looking
        // PHP I/O suspends the fiber instead of the process (Go netpoller model).
        private function installNetpoller(): void
        {
            // Method call (links by symbol across the stdlib boundary), not a direct
            // AsyncHook::$prop write — a cross-unit static-prop store needs class
            // metadata the .sig does not export. AsyncHook assigns via self:: inside.
            \Runtime\AsyncHook::install(
                function (\Resource $s): void { $this->waitReadable($s); },
                function (\Resource $s): void { $this->waitWritable($s); },
                function (\Resource $s): void { $this->closeConn($s); },
                function (\Resource $s, float $t): bool { return $this->waitReadableWithin($s, $t); },
                function (\Resource $s, float $t): bool { return $this->waitWritableWithin($s, $t); },
                function (float $t): void { $this->sleep($t); },
                function (string $host): string { return $this->dnsLookup($host); },
                function (string $host, string $ip, int $ttl): void { $this->dnsStore($host, $ip, $ttl); },
            );
            \Runtime\AsyncHook::installSelect(
                function (int $fd, bool $write): void { $this->selectAdd($fd, $write); },
                function (float $t): bool { return $this->selectWait($t); },
                function (): void { $this->selectDone(); },
            );
            \Runtime\AsyncHook::installBlocking(
                function (int $op, int $a0, int $a1, int $a2, int $a3, int $a4): int {
                    return $this->offload($op, $a0, $a1, $a2, $a3, $a4);
                },
                function (): void { $this->checkCancel(); },
            );
            \Runtime\AsyncHook::installIdle(
                function (\Resource $r): void { $this->waitPoolIdle($r); },
                function (\Resource $r): void { $this->wakePoolIdle($r); },
            );
        }

        /**
         * Park until no pool job uses $r. Shielded like the job park itself: the
         * jobs it waits for always finish, and the close that follows must run.
         */
        public function waitPoolIdle(\Resource $r): void
        {
            $me = $this->running;
            if ($me === null) { return; }
            $me->shield = $me->shield + 1;
            try {
                while ($r->poolJobs > 0) {
                    $this->idleWaiters[$r->id][] = $me;
                    \Fiber::suspend();
                }
            } finally {
                $me->shield = $me->shield - 1;
            }
        }

        public function wakePoolIdle(\Resource $r): void
        {
            if (!isset($this->idleWaiters[$r->id])) { return; }
            $waiters = $this->idleWaiters[$r->id];
            unset($this->idleWaiters[$r->id]);
            foreach ($waiters as $t) { $this->wake($t); }
        }

        private function clearNetpoller(): void
        {
            \Runtime\AsyncHook::clear();
        }

        /**
         * Stop the whole program's root scope — graceful shutdown. Everything
         * unwinds through the machinery already there: the accept loop and every
         * live connection get CancelledException at their suspend point, scopes
         * join their children, and shield() covers a final flush. A root
         * cancellation is not a failure, so async() then returns normally.
         */
        public function cancelRoot(): void
        {
            if ($this->root !== null) {
                $this->root->cancel();
            }
        }

        /**
         * Start pumping signals. Called by the loop itself the moment any handler
         * is registered, so plain `pcntl_signal(SIGHUP, …)` just works inside
         * async() — there is no async-specific way to register one.
         *
         * The dispatch runs inside a DAEMON TASK in the root scope, not at the
         * loop level: a handler running between tasks would have no scope, so it
         * could not spawn(), and `$this->running` would be null under it. As a
         * task it is ordinary async code — it can spawn, suspend and be cancelled
         * with everything else at shutdown. What it parks on is
         * {@see awaitSignal()}: the reactor where the host can do it, a 50 ms tick
         * where it cannot.
         */
        private function pollSignals(): void
        {
            if ($this->signalPolling || $this->root === null) {
                return;
            }
            $this->signalPolling = true;
            $pump = $this->newTask(function () {
                $sched = Scheduler::instance();
                while (true) {
                    \pcntl_signal_dispatch();
                    $sched->awaitSignal();
                }
            }, [], $this->root, true);
            $pump->claimed = true;      // it only ever ends by cancellation
            $pump->idx = \count($this->root->children);
            $this->root->children[] = $pump;
        }

        /**
         * Park the signal pump until a signal can be reaped.
         *
         * The signals we care about are BLOCKED (a C handler cannot be a PHP
         * closure, so pcntl blocks and reaps at a dispatch point) — and a blocked
         * pending signal is exactly what both kernels can report as a readiness
         * event: kqueue with EVFILT_SIGNAL, Linux with signalfd(2). Where that
         * works the pump costs NOTHING while idle; where it does not, it falls
         * back to the 50 ms tick, which is correct but wakes 20×/s forever and
         * bounds handler latency at 50 ms.
         *
         * Nothing READS the signalfd: its readability is the hint, and
         * `pcntl_signal_dispatch()`'s own sigwait(2) is what consumes the pending
         * signal — so there is one dispatch path on both hosts, and a spurious
         * wake just dispatches nothing.
         */
        public function awaitSignal(): void
        {
            $me = $this->running;
            if (!$this->armSignalWatch()) {
                $this->sleep(0.05);
                return;
            }
            $this->sigTask = $me;
            \Fiber::suspend();
            $this->sigTask = null;
        }

        /**
         * Make sure the host is watching every registered signal. Returns false
         * when this host cannot (the Poll/epoll backend without signalfd), which
         * is the caller's cue to tick instead. Re-checked on every park because
         * `pcntl_signal()` can register another one at any time.
         */
        private function armSignalWatch(): bool
        {
            $signos = \Runtime\Signals::instance()->signos();
            $n = \count($signos);
            if ($n === 0) { return false; }
            if ($n === $this->sigArmed) { return $this->sigFd >= 0 || $this->sigKqueue; }

            if ($this->reactor->getBackend() === \Io\Poll\Backend::Kqueue) {
                foreach ($signos as $s) {
                    if (!$this->reactor->watchSignal($s)) { return false; }
                }
                $this->sigKqueue = true;
                $this->sigArmed = $n;
                return true;
            }
            // Linux: one fd for the whole set; signalfd() with an existing fd
            // REPLACES its mask, so growing the set is the same call.
            $set = \Runtime\Libc\calloc(1, 128);
            if ($set === null) { return false; }
            \Runtime\Libc\sys_sigemptyset($set);
            foreach ($signos as $s) { \Runtime\Libc\sys_sigaddset($set, $s); }
            // SFD_NONBLOCK|SFD_CLOEXEC, MEASURED on glibc + musl aarch64.
            $fd = \Runtime\Libc\sys_signalfd($this->sigFd, $set, 2048 | 524288);
            \Runtime\Libc\free($set);
            if ($fd < 0) { return false; }
            if ($this->sigFd < 0) {
                $this->sigFd = $fd;
                $this->ensureWatcherFd($fd);
            }
            $this->sigArmed = $n;
            return true;
        }

        /** Wake the pump — a watched signal is pending. */
        private function wakeSignalPump(): void
        {
            if ($this->sigTask !== null) {
                $this->wake($this->sigTask);
            }
        }

        private function loop(): void
        {
            while (true) {
                // Snapshot the batch: a task that re-queues itself must not starve
                // the reactor by keeping the queue permanently non-empty.
                $batch = $this->ready;
                $this->ready = [];
                foreach ($batch as $task) {
                    if ($task->state !== Task::PENDING) { $task->queued = false; continue; }
                    $this->step($task);
                }
                if (\count($this->ready) > 0) { continue; }
                // Someone registered a signal handler (through plain
                // pcntl_signal, from anywhere) — start the pump. Checked HERE,
                // immediately before the blocking wait, and not at the top of the
                // loop: a server parked in accept() reaches the top again only
                // once the reactor returns, so an idle worker would have started
                // no pump and never seen its SIGTERM. The pump lands in the ready
                // queue, so `continue` runs it and its delay() then bounds the
                // wait below.
                if (!$this->signalPolling && \Runtime\Signals::instance()->any()) {
                    $this->pollSignals();
                    continue;
                }
                if ($this->ioWaiters === 0 && $this->tmLive === 0) { return; }
                $this->pollAndTick();
            }
        }

        /** Resume one task's fiber; settle it when the fiber finishes/throws. */
        private function step(Task $task): void
        {
            $task->queued = false;
            $prev = $this->running;
            $this->running = $task;
            // The ONE place a task switch happens, so the ONE place the
            // per-request context (headers, status, GPC superglobals, $_SESSION)
            // is parked and restored. Doing it here rather than at every suspend
            // point is what keeps two interleaved requests from reading each
            // other's $_COOKIE; it costs one array probe when no request exists.
            if (\function_exists('Manticore\\Sapi\\contextSwitch')) {
                \Manticore\Sapi\contextSwitch($prev === null ? 0 : $prev->id, $task->id);
            }
            // One float compare when the watchdog is off; the clock only when it is on.
            $t0 = $this->watchdog > 0.0 ? \__mc_monotonic_f() : 0.0;
            try {
                if (!$task->fiber->isStarted()) {
                    $task->fiber->start();
                } elseif ($task->cancelRequested && $task->shield === 0) {
                    // STICKY: every resume of a cancelled task raises again, so a
                    // blanket catch buys it exactly one more suspend point.
                    $task->fiber->throw(new CancelledException('task cancelled'));
                } else {
                    $task->fiber->resume();
                }
            } catch (\Throwable $e) {
                $this->running = $prev;
                if (\function_exists('Manticore\\Sapi\\contextSwitch')) {
                    \Manticore\Sapi\contextSwitch($task->id, $prev === null ? 0 : $prev->id);
                }
                if ($t0 > 0.0) { $this->watchdogCheck($task, $t0); }
                $this->settle($task, Task::FAILED, null, $e);
                // Settled: the id is dead and can never be switched to again, so
                // the SAPI seam's parked context for it is garbage. Nothing
                // dropped it before, and a server that runs a request per task
                // grew twelve maps for ever ({@see \Manticore\Sapi\contextDrop}).
                if (\function_exists('Manticore\\Sapi\\contextDrop')) {
                    \Manticore\Sapi\contextDrop($task->id);
                }
                $task->fiber->reclaim();      // terminated via exception → free stack now
                return;
            }
            $this->running = $prev;
            if (\function_exists('Manticore\\Sapi\\contextSwitch')) {
                \Manticore\Sapi\contextSwitch($task->id, $prev === null ? 0 : $prev->id);
            }
            if ($t0 > 0.0) { $this->watchdogCheck($task, $t0); }
            if ($task->fiber->isTerminated()) {
                $this->settle($task, Task::DONE, $task->fiber->getReturn(), null);
                if (\function_exists('Manticore\\Sapi\\contextDrop')) {
                    \Manticore\Sapi\contextDrop($task->id);
                }
                $task->fiber->reclaim();      // free+pool the stack now, not at __destruct
            }
        }

        /**
         * Did that resume hold the loop too long? Reported after the fact, on
         * STDERR, naming the task and where it was spawned — the answer to "why
         * did everything else stall", which is otherwise invisible.
         */
        private function watchdogCheck(Task $task, float $t0): void
        {
            $held = \__mc_monotonic_f() - $t0;
            if ($held < $this->watchdog) { return; }
            // First breach, then only a doubling: see Task::$wdWorst.
            if ($task->wdWorst > 0.0 && $held < $task->wdWorst * 2.0) { return; }
            $task->wdWorst = $held;
            $this->nWatchdog = $this->nWatchdog + 1;
            \fwrite(\STDERR, 'async: watchdog — task ' . $task->label() . ' held the loop '
                . __ms($held) . ' ms (limit ' . __ms($this->watchdog) . " ms)\n");
        }

        /**
         * Provenance for the first real failure of this run: which task raised it
         * and where that task was spawned, plus the scopes it sat inside.
         *
         * A child's exception is rethrown by whoever joins it, so it reaches user
         * code carrying the JOINER's file and line — the task that actually failed
         * is not in the trace at all. The exception itself cannot say so: mutating a
         * user's throwable is not possible, and wrapping it would break `catch`. So
         * the provenance rides BESIDE it, recorded here at the moment of failure and
         * read back with {@see failure()}.
         *
         * FIRST failure only, matching TaskGroup::fail(): everything that follows is
         * the cancellation wave, and naming a task that was merely swept up would be
         * worse than saying nothing. A static, because {@see run()} drops the
         * singleton before it rethrows.
         */
        private static string $lastFailure = '';

        private function noteFailure(Task $task, \Throwable $error): void
        {
            if (self::$lastFailure !== '') { return; }
            if ($error instanceof CancelledException) { return; }
            $where = 'task ' . $task->label() . ' raised ' . \get_class($error);
            $msg = $error->getMessage();
            if ($msg !== '') { $where = $where . ': ' . $msg; }
            $g = $task->owner;
            while ($g !== null) {
                if ($g->site !== '') { $where = $where . "\n  in scope " . $g->site; }
                $g = $g->parent;
            }
            self::$lastFailure = $where;
        }

        /** {@see $lastFailure}. '' when the last run did not fail. */
        public static function lastFailure(): string
        {
            return self::$lastFailure;
        }

        /** @return array<string,int> monotonic counters + the current gauges */
        public function stats(): array
        {
            $out = [];
            $out['spawned'] = $this->nSpawned;
            $out['settled'] = $this->nSettled;
            $out['cancelled'] = $this->nCancelled;
            $out['wakes'] = $this->nWakes;
            $out['reactor_waits'] = $this->nReactorWaits;
            $out['timer_fires'] = $this->nTimerFires;
            $out['watchdog'] = $this->nWatchdog;
            $out['live'] = $this->live;
            $out['ready'] = \count($this->ready);
            $out['io_parked'] = $this->ioWaiters;
            $out['timers'] = $this->tmLive;
            $out['offloaded'] = $this->nOffloaded;
            $out['pool_threads'] = self::$poolThreads;
            return $out;
        }

        private function settle(Task $task, int $state, mixed $result, ?\Throwable $error): void
        {
            $task->state = $state;
            $task->result = $result;
            $task->error = $error;
            $this->nSettled = $this->nSettled + 1;
            // Where a failure came FROM, recorded at the only point that still knows:
            // the exception is rethrown by whoever joins, so by the time it leaves
            // async() it carries the JOINER's trace and the task that raised it is
            // gone. {@see noteFailure()}.
            if ($state === Task::FAILED && $error !== null) {
                $this->noteFailure($task, $error);
            }
            if (!$task->daemon) { $this->live = $this->live - 1; }
            // Unlink from the live-task list (diagnostics) — O(1), both directions.
            if ($task->allPrev !== null) {
                $task->allPrev->allNext = $task->allNext;
            } elseif ($this->taskHead === $task) {
                $this->taskHead = $task->allNext;
            }
            if ($task->allNext !== null) {
                $task->allNext->allPrev = $task->allPrev;
            }
            $task->allNext = null;
            $task->allPrev = null;
            if ($task->rbuf !== null) {
                \Runtime\Libc\free($task->rbuf);
                $task->rbuf = null;
                $task->rbufLen = 0;
            }
            $waiters = $task->waiters;
            $task->waiters = [];
            foreach ($waiters as $w) {
                $this->wake($w);
            }
            // An unclaimed failure has no one to report it — surface it through the
            // owning scope so it is never silently lost. A CancelledException is the
            // scope's OWN doing, not a new failure.
            if ($state === Task::FAILED && !$task->claimed && !($error instanceof CancelledException)) {
                $task->owner->fail($error);
            }
            // Prune from the scope so a long-lived group (a server root) does not
            // accumulate settled tasks. An awaiter holds its own reference.
            $task->owner->childSettled($task);
        }

        // ── suspend / wake / cancel ────────────────────────────────────────
        /**
         * Yield the running task back to the loop. A cancellation requested while
         * this task was running lands HERE — the first suspend point after it.
         */
        public function suspendCurrent(): void
        {
            $this->checkCancel();
            \Fiber::suspend();
        }

        /**
         * Raise a requested cancellation BEFORE the caller registers itself
         * anywhere. Every park site calls this first, then registers, then
         * suspends — registering and only then throwing would strand a live
         * reactor slot, timer reservation or channel-queue entry on the way out.
         * Sticky: it keeps raising until the task terminates (or shields).
         */
        public function checkCancel(): void
        {
            $me = $this->running;
            if ($me !== null && $me->cancelRequested && $me->shield === 0) {
                throw new CancelledException('task cancelled');
            }
        }

        public function wake(Task $task): void
        {
            if ($task->state === Task::PENDING && !$task->queued) {
                $task->queued = true;
                $this->nWakes = $this->nWakes + 1;
                $this->ready[] = $task;
            }
        }

        /**
         * Cancel $task. A parked task is deregistered from everything it waits on
         * (reactor slot, timer, channel queues) and resumed into a
         * CancelledException; the RUNNING task just gets the flag and hits it at
         * its next suspend point.
         */
        public function cancelTask(Task $task): void
        {
            if ($task->state !== Task::PENDING) { return; }
            if ($task->cancelRequested) { return; }
            $task->cancelRequested = true;
            $this->nCancelled = $this->nCancelled + 1;
            if ($task === $this->running) { return; }
            // A pool job writes into memory the task owns and cannot be stopped:
            // the task stays parked until the job is done ({@see offload()}).
            if ($task->offloadOp >= 0) { return; }
            // A shielded body keeps its registrations: cancellation is sticky and is raised at
            // the first suspend point after the shield ends ({@see checkCancel}).
            if ($task->shield > 0) { return; }
            $this->releaseIo($task);
            if ($task->timerActive) {
                $task->timerActive = false;
                if (!$task->daemon) { $this->tmLive = $this->tmLive - 1; }
            }
            $this->releaseChannel($task);
            // A cancelled select must drop its per-fd records too, or the reactor
            // keeps a path to a task that has left and the write arm never lowers.
            if ($task->selFds > 0) {
                $this->ioWaiters = $this->ioWaiters - 1;
                $this->releaseSelect($task);
            }
            $task->selecting = false;
            $this->wake($task);
        }

        /**
         * Drop $task's reactor registration, if any. Idempotent. Unlinks from the
         * MIDDLE of the fd's waiter chain — a sibling parked on the same fd must
         * keep its own registration (and must not be reachable through a task that
         * has left, or the reactor would wake a corpse).
         */
        private function releaseIo(Task $task): void
        {
            $fd = $task->ioFd;
            if ($fd < 0) { return; }
            $task->ioFd = -1;
            $this->ioWaiters = $this->ioWaiters - 1;
            $write = $task->ioWrite;
            $head = $write
                ? (isset($this->writeWaiter[$fd]) ? $this->writeWaiter[$fd] : null)
                : (isset($this->readWaiter[$fd]) ? $this->readWaiter[$fd] : null);
            if ($head === null) { $task->ioNext = null; return; }
            if ($head === $task) {
                $next = $task->ioNext;
                if ($next === null) {
                    if ($write) { unset($this->writeWaiter[$fd]); } else { unset($this->readWaiter[$fd]); }
                } else {
                    if ($write) { $this->writeWaiter[$fd] = $next; } else { $this->readWaiter[$fd] = $next; }
                }
            } else {
                $prev = $head;
                while ($prev !== null && $prev->ioNext !== $task) { $prev = $prev->ioNext; }
                if ($prev !== null) { $prev->ioNext = $task->ioNext; }
            }
            $task->ioNext = null;
            if ($write) { $this->disarmWrite($fd); }
        }

        /**
         * Take $task off every channel queue it is parked on. Without this a
         * cancelled receiver still gets handed a value (it is PENDING until it
         * actually runs), so an unbuffered send returns as if delivered and the
         * value dies with the task; symmetrically a cancelled sender's value is
         * still taken by a later recv.
         */
        private function releaseChannel(Task $task): void
        {
            if ($task->chanHost !== null) {
                $task->chanHost->removeWaiter($task);
                $task->chanHost = null;
            }
            if (\count($task->selectChans) > 0) {
                foreach ($task->selectChans as $ch) {
                    $ch->removeWaiter($task);
                }
                $task->selectChans = [];
                $task->selectSlots = [];
            }
        }

        /**
         * Run $body with cancellation held back — for cleanup that must itself
         * suspend (a close handshake, reaping just-cancelled children). Keep it
         * short: while shielded, this task cannot be stopped.
         */
        public function shielded(callable $body): mixed
        {
            $me = $this->running;
            $me->shield = $me->shield + 1;
            try {
                return $body();
            } finally {
                $me->shield = $me->shield - 1;
            }
        }

        /** Reap a scope's children even though this task is itself unwinding. */
        public function shieldedJoin(TaskGroup $g): void
        {
            $me = $this->running;
            $me->shield = $me->shield + 1;
            try {
                $g->joinAll();
            } finally {
                $me->shield = $me->shield - 1;
            }
        }

        /** Wait out one just-cancelled task, shielded (bounded: it was told to stop). */
        public function shieldedJoinTask(Task $t): void
        {
            $me = $this->running;
            $me->shield = $me->shield + 1;
            try {
                while ($t->state === Task::PENDING) {
                    $t->addWaiter($me);
                    \Fiber::suspend();
                }
            } finally {
                $me->shield = $me->shield - 1;
            }
        }

        // ── timers (binary min-heap, lazy delete) ──────────────────────────
        public function sleep(float $seconds): void
        {
            $this->checkCancel();
            $me = $this->running;
            $me->timerActive = true;
            // A DAEMON's timer must not read as "there is still work to do", or
            // the signal pump would keep every program alive forever. It still
            // rides the heap, so the loop wakes for it while other work exists.
            if (!$me->daemon) { $this->tmLive = $this->tmLive + 1; }
            $this->timerPush(\__mc_monotonic_f() + $seconds, $me);
            \Fiber::suspend();
            if ($me->timerActive) {
                // Woken by something other than the timer (cancel already cleared
                // the flag) — drop the reservation; the heap slot dies lazily.
                $me->timerActive = false;
                if (!$me->daemon) { $this->tmLive = $this->tmLive - 1; }
            }
        }

        /**
         * Park until $t settles OR $deadline (monotonic, {@see \__mc_monotonic_f()}) passes. Returns true
         * when the task settled, false on expiry — it does NOT cancel or throw,
         * so the caller decides what a timeout means. The one primitive under
         * {@see Task::awaitWithin()} and {@see timeout()}.
         */
        public function awaitDeadline(Task $t, float $deadline): bool
        {
            $me = $this->running;
            $t->claimed = true;   // we are handling its outcome — do not escalate
            while ($t->state === Task::PENDING) {
                if (\__mc_monotonic_f() >= $deadline) {
                    return false;
                }
                $this->checkCancel();
                $t->addWaiter($me);
                $me->timerActive = true;
                if (!$me->daemon) { $this->tmLive = $this->tmLive + 1; }
                $this->timerPush($deadline, $me);
                try {
                    \Fiber::suspend();
                } finally {
                    // Woken by the timer or cancelled, $t is still pending and
                    // still holds us: its settle() would later wake us wherever
                    // we are parked by then — mid-send, say, which returns as if
                    // delivered.
                    $t->dropWaiter($me);
                    if ($me->timerActive) {
                        $me->timerActive = false;
                        if (!$me->daemon) { $this->tmLive = $this->tmLive - 1; }
                    }
                }
            }
            return true;
        }

        /** Arm a timer on the RUNNING task without parking it (select with a deadline). */
        public function armTimer(float $deadline): void
        {
            $me = $this->running;
            $me->timerActive = true;
            $this->tmLive = $this->tmLive + 1;
            $this->timerPush($deadline, $me);
        }

        /** Drop the running task's timer reservation if it did not fire. */
        public function disarmTimer(): void
        {
            $me = $this->running;
            if ($me->timerActive) {
                $me->timerActive = false;
                $this->tmLive = $this->tmLive - 1;
            }
        }

        private function timerPush(float $deadline, Task $t): void
        {
            // Dead slots accumulate wherever they landed ({@see timerCompact});
            // 32 is the floor below which the walk is not worth its own cost.
            $held = \count($this->tmDeadline);
            if ($held > 32 && $held > 2 * $this->tmLive) {
                $this->timerCompact();
            }
            $t->timerSeq = $t->timerSeq + 1;
            $this->tmDeadline[] = $deadline;
            $this->tmTask[] = $t;
            $this->tmSeq[] = $t->timerSeq;
            $i = \count($this->tmDeadline) - 1;
            while ($i > 0) {
                $p = (int)(($i - 1) / 2);
                if ($this->tmDeadline[$p] <= $this->tmDeadline[$i]) { break; }
                $d = $this->tmDeadline[$p]; $this->tmDeadline[$p] = $this->tmDeadline[$i]; $this->tmDeadline[$i] = $d;
                $k = $this->tmTask[$p]; $this->tmTask[$p] = $this->tmTask[$i]; $this->tmTask[$i] = $k;
                $q = $this->tmSeq[$p]; $this->tmSeq[$p] = $this->tmSeq[$i]; $this->tmSeq[$i] = $q;
                $i = $p;
            }
        }

        private function timerPop(): void
        {
            $n = \count($this->tmDeadline);
            if ($n === 0) { return; }
            $last = $n - 1;
            $this->tmDeadline[0] = $this->tmDeadline[$last];
            $this->tmTask[0] = $this->tmTask[$last];
            $this->tmSeq[0] = $this->tmSeq[$last];
            \array_pop($this->tmDeadline);
            \array_pop($this->tmTask);
            \array_pop($this->tmSeq);
            $n = $n - 1;
            $i = 0;
            while (true) {
                $l = 2 * $i + 1;
                $r = $l + 1;
                $m = $i;
                if ($l < $n && $this->tmDeadline[$l] < $this->tmDeadline[$m]) { $m = $l; }
                if ($r < $n && $this->tmDeadline[$r] < $this->tmDeadline[$m]) { $m = $r; }
                if ($m === $i) { break; }
                $d = $this->tmDeadline[$m]; $this->tmDeadline[$m] = $this->tmDeadline[$i]; $this->tmDeadline[$i] = $d;
                $k = $this->tmTask[$m]; $this->tmTask[$m] = $this->tmTask[$i]; $this->tmTask[$i] = $k;
                $q = $this->tmSeq[$m]; $this->tmSeq[$m] = $this->tmSeq[$i]; $this->tmSeq[$i] = $q;
                $i = $m;
            }
        }

        /**
         * Rebuild the heap without its DEAD slots.
         *
         * {@see disarmTimer} only clears the flag — the slot stays, and
         * {@see timerPrune} reaches a dead one only when it surfaces at the TOP.
         * A server arms a timeout per request and disarms it microseconds later,
         * so the dead slot keeps a deadline seconds out and never surfaces while
         * newer timers keep arriving: the three parallel arrays grew ONE SLOT PER
         * REQUEST for ever (measured 46 B/req; the heap showed three int-keyed
         * buffers at 2.1 MB each after 200k requests, ~264k slots, while the
         * allocation COUNT stayed flat — capacity, not objects).
         *
         * Amortised: {@see timerPush} calls this only when the array has grown
         * past twice the live count, so the heap is bounded at ~2× live timers
         * and the walk is paid once per doubling.
         */
        private function timerCompact(): void
        {
            $n = \count($this->tmDeadline);
            $dl = [];
            $tk = [];
            $sq = [];
            for ($i = 0; $i < $n; $i++) {
                $t = $this->tmTask[$i];
                if ($t->timerActive && $t->state === Task::PENDING && $this->tmSeq[$i] === $t->timerSeq) {
                    $dl[] = $this->tmDeadline[$i];
                    $tk[] = $t;
                    $sq[] = $this->tmSeq[$i];
                }
            }
            $this->tmDeadline = $dl;
            $this->tmTask = $tk;
            $this->tmSeq = $sq;
            $m = \count($dl);
            $start = \intdiv($m, 2) - 1;
            for ($j = $start; $j >= 0; $j--) {
                $i = $j;
                while (true) {
                    $l = 2 * $i + 1;
                    $r = $l + 1;
                    $mi = $i;
                    if ($l < $m && $this->tmDeadline[$l] < $this->tmDeadline[$mi]) { $mi = $l; }
                    if ($r < $m && $this->tmDeadline[$r] < $this->tmDeadline[$mi]) { $mi = $r; }
                    if ($mi === $i) { break; }
                    $d = $this->tmDeadline[$mi]; $this->tmDeadline[$mi] = $this->tmDeadline[$i]; $this->tmDeadline[$i] = $d;
                    $k = $this->tmTask[$mi]; $this->tmTask[$mi] = $this->tmTask[$i]; $this->tmTask[$i] = $k;
                    $q = $this->tmSeq[$mi]; $this->tmSeq[$mi] = $this->tmSeq[$i]; $this->tmSeq[$i] = $q;
                    $i = $mi;
                }
            }
        }

        /** Drop dead heap tops so the head is always a live timer. */
        private function timerPrune(): void
        {
            while (\count($this->tmTask) > 0) {
                $t = $this->tmTask[0];
                if ($t->timerActive && $t->state === Task::PENDING && $this->tmSeq[0] === $t->timerSeq) { return; }
                $this->timerPop();
            }
        }

        // ── I/O readiness (PERSISTENT registration, per-fd waiter slots) ────
        // A connection's fd is registered ONCE (level-triggered Read) and kept for
        // its life — no add/remove kevent per read. Safe because a fiber only parks
        // after recv/send returned EWOULDBLOCK (the fd is drained), so a
        // level-triggered watcher does not re-fire until NEW readiness arrives.
        // The watcher carries the FD, not a task: two fibers may legitimately wait
        // on one fd (a reader and a writer), so the waiter lives in a per-fd slot.

        private function ensureWatcher(\Resource $conn, int $fd): void
        {
            if (!isset($this->connWatcher[$fd])) {
                $this->connWatcher[$fd] = $this->reactor->add(
                    new \StreamPollHandle($conn), [\Io\Poll\Event::Read], $fd);
                $this->writeArmed[$fd] = false;
            }
        }

        /**
         * Push $me onto the head of $fd's READ waiter chain. Several tasks may
         * legitimately park on one fd (two readers on a shared stream); each
         * re-checks its own syscall after the wake, which is the level-triggered
         * contract this file already relies on.
         */
        private function chainRead(int $fd, Task $me): void
        {
            $me->ioNext = isset($this->readWaiter[$fd]) ? $this->readWaiter[$fd] : null;
            $this->readWaiter[$fd] = $me;
            $me->ioFd = $fd;
            $me->ioWrite = false;
            $this->ioWaiters = $this->ioWaiters + 1;
        }

        /** Push $me onto the head of $fd's WRITE waiter chain. */
        private function chainWrite(int $fd, Task $me): void
        {
            $me->ioNext = isset($this->writeWaiter[$fd]) ? $this->writeWaiter[$fd] : null;
            $this->writeWaiter[$fd] = $me;
            $me->ioFd = $fd;
            $me->ioWrite = true;
            $this->ioWaiters = $this->ioWaiters + 1;
        }

        /**
         * Wake EVERY task on $fd's chain for the given direction and clear the slot.
         * Waking only the head would strand the rest until the next readiness edge.
         */
        private function wakeChain(int $fd, bool $write): void
        {
            $t = $write
                ? (isset($this->writeWaiter[$fd]) ? $this->writeWaiter[$fd] : null)
                : (isset($this->readWaiter[$fd]) ? $this->readWaiter[$fd] : null);
            if ($write) { unset($this->writeWaiter[$fd]); } else { unset($this->readWaiter[$fd]); }
            while ($t !== null) {
                $next = $t->ioNext;
                $t->ioNext = null;
                $t->ioFd = -1;
                $this->ioWaiters = $this->ioWaiters - 1;
                $this->wake($t);
                $t = $next;
            }
        }

        /** Suspend until $conn is readable. */
        public function waitReadable(\Resource $conn): void
        {
            $this->checkCancel();
            $me = $this->running;
            $fd = $conn->addr;
            $this->ensureWatcher($conn, $fd);
            $this->chainRead($fd, $me);
            \Fiber::suspend();
            $this->releaseIo($me);
        }

        /**
         * Suspend until $conn is readable OR $seconds elapse. Returns true when
         * the reactor reported readiness, false on expiry — it throws nothing, so
         * the caller decides what a timeout means (stream_set_timeout reports
         * `timed_out`, stream_socket_accept answers false, the DNS exchange gives
         * up on the datagram).
         *
         * Both reservations are taken and both are released on either exit path:
         * a bounded wait that woke from the reactor must still drop its heap slot,
         * and one that expired must still leave the fd's waiter slot. cancelTask()
         * already releases io AND timer, so a cancelled bounded wait leaks neither.
         */
        public function waitReadableWithin(\Resource $conn, float $seconds): bool
        {
            $this->checkCancel();
            $me = $this->running;
            $fd = $conn->addr;
            $this->ensureWatcher($conn, $fd);
            $this->chainRead($fd, $me);
            $me->timerActive = true;
            if (!$me->daemon) { $this->tmLive = $this->tmLive + 1; }
            $this->timerPush(\__mc_monotonic_f() + $seconds, $me);
            \Fiber::suspend();
            // The reactor clears ioFd when IT wakes the task; fireTimers clears
            // timerActive when the deadline does. Read both before releasing.
            $ready = $me->ioFd === -1;
            $this->releaseIo($me);
            if ($me->timerActive) {
                $me->timerActive = false;
                if (!$me->daemon) { $this->tmLive = $this->tmLive - 1; }
            }
            return $ready;
        }

        /**
         * Suspend until $conn is WRITABLE or $seconds elapse; true = writable,
         * false = expired. The writable twin of {@see waitReadableWithin()} — a
         * non-blocking connect(2) and a TLS handshake both complete on writability,
         * and without a deadline a peer that accepts the TCP and then goes silent
         * held the fiber forever (the caller's own connect timeout was ignored).
         */
        public function waitWritableWithin(\Resource $conn, float $seconds): bool
        {
            $this->checkCancel();
            $me = $this->running;
            $fd = $conn->addr;
            $this->ensureWatcher($conn, $fd);
            $this->chainWrite($fd, $me);
            if (!$this->writeArmed[$fd]) {
                $this->connWatcher[$fd]->modifyEvents([\Io\Poll\Event::Read, \Io\Poll\Event::Write]);
                $this->writeArmed[$fd] = true;
            }
            $me->timerActive = true;
            if (!$me->daemon) { $this->tmLive = $this->tmLive + 1; }
            $this->timerPush(\__mc_monotonic_f() + $seconds, $me);
            \Fiber::suspend();
            $ready = $me->ioFd === -1;
            $this->releaseIo($me);
            if ($me->timerActive) {
                $me->timerActive = false;
                if (!$me->daemon) { $this->tmLive = $this->tmLive - 1; }
            }
            return $ready;
        }

        /** Suspend until $conn is writable — arms Write only while a writer waits. */
        public function waitWritable(\Resource $conn): void
        {
            $this->checkCancel();
            $me = $this->running;
            $fd = $conn->addr;
            $this->ensureWatcher($conn, $fd);
            $this->chainWrite($fd, $me);
            if (!$this->writeArmed[$fd]) {
                $this->connWatcher[$fd]->modifyEvents([\Io\Poll\Event::Read, \Io\Poll\Event::Write]);
                $this->writeArmed[$fd] = true;
            }
            \Fiber::suspend();
            $this->releaseIo($me);
        }

        // ── select(2): one task, many fds ──────────────────────────────────
        //
        // stream_select/socket_select used to POLL under the scheduler: poll(2)
        // with a zero timeout plus a fiber sleep backing off 0.2 ms → 10 ms. That
        // was correct but it cost up to 10 ms of latency per readiness edge and
        // burned a wake-up per backoff step — and it consumed one of the per-fd
        // waiter slots, so a select and a real reader on the same fd interfered.
        // These three register the task on EVERY fd it is interested in, park it
        // on the reactor once, and release the lot on the way out.

        /** Register the running task's interest in $fd. Registration only — no park. */
        public function selectAdd(int $fd, bool $write): void
        {
            $me = $this->running;
            $this->ensureWatcherFd($fd);
            if ($write && !$this->writeArmed[$fd]) {
                $this->connWatcher[$fd]->modifyEvents([\Io\Poll\Event::Read, \Io\Poll\Event::Write]);
                $this->writeArmed[$fd] = true;
            }
            $reg = new SelectReg($me, $fd, $write);
            $reg->fdNext = isset($this->selWaiter[$fd]) ? $this->selWaiter[$fd] : null;
            $this->selWaiter[$fd] = $reg;
            $reg->ownNext = $me->selHead;
            $me->selHead = $reg;
            $me->selFds = $me->selFds + 1;
        }

        /**
         * Park until one of the registered fds fires or $seconds elapse (< 0 =
         * unbounded). True = a watched fd fired. The caller re-polls to find WHICH,
         * so a spurious wake is harmless — the same level-triggered contract the
         * read/write chains run on.
         */
        public function selectWait(float $seconds): bool
        {
            $me = $this->running;
            if ($me->selFds === 0) { return false; }
            $this->checkCancel();
            $me->selWoken = false;
            // One I/O waiter per parked TASK, not per fd: the count answers "is
            // there still work", and a select is one piece of work.
            $this->ioWaiters = $this->ioWaiters + 1;
            if ($seconds >= 0.0) {
                $me->timerActive = true;
                if (!$me->daemon) { $this->tmLive = $this->tmLive + 1; }
                $this->timerPush(\__mc_monotonic_f() + $seconds, $me);
            }
            \Fiber::suspend();
            // cancelTask() releases the records AND the waiter count for a select
            // it interrupted, so only decrement when they are still ours.
            if ($me->selFds > 0) { $this->ioWaiters = $this->ioWaiters - 1; }
            if ($me->timerActive) {
                $me->timerActive = false;
                if (!$me->daemon) { $this->tmLive = $this->tmLive - 1; }
            }
            return $me->selWoken;
        }

        /** Drop every registration this task holds. */
        public function selectDone(): void
        {
            $this->releaseSelect($this->running);
        }

        /**
         * Unlink $task's records from their fd chains. O(total registrations) —
         * a select's fd count is its own scale, and nothing hot goes through here.
         */
        private function releaseSelect(Task $task): void
        {
            $reg = $task->selHead;
            while ($reg !== null) {
                $next = $reg->ownNext;
                $fd = $reg->fd;
                $head = isset($this->selWaiter[$fd]) ? $this->selWaiter[$fd] : null;
                if ($head === $reg) {
                    if ($reg->fdNext === null) { unset($this->selWaiter[$fd]); }
                    else { $this->selWaiter[$fd] = $reg->fdNext; }
                } else {
                    $p = $head;
                    while ($p !== null && $p->fdNext !== $reg) { $p = $p->fdNext; }
                    if ($p !== null) { $p->fdNext = $reg->fdNext; }
                }
                $reg->fdNext = null;
                $reg->ownNext = null;
                if ($reg->write) { $this->disarmWrite($fd); }
                $reg = $next;
            }
            $task->selHead = null;
            $task->selFds = 0;
        }

        /** Wake every select waiting on $fd (all directions — the caller re-polls). */
        private function wakeSelect(int $fd): void
        {
            $reg = isset($this->selWaiter[$fd]) ? $this->selWaiter[$fd] : null;
            while ($reg !== null) {
                $reg->task->selWoken = true;
                $this->wake($reg->task);
                $reg = $reg->fdNext;
            }
        }

        /**
         * A watcher for a BARE fd — {@see \FdPollHandle}, which owns nothing. The
         * caller (a select over the user's own streams) guarantees the fd outlives
         * the registration, and wrapping their \Resource would either close it when
         * the wrapper died or leave the watcher pointing at a neutered one.
         */
        private function ensureWatcherFd(int $fd): void
        {
            if (!isset($this->connWatcher[$fd])) {
                $this->connWatcher[$fd] = $this->reactor->add(
                    new \FdPollHandle($fd), [\Io\Poll\Event::Read], $fd);
                $this->writeArmed[$fd] = false;
            }
        }

        /** Disarm Write once no writer is parked on $fd. */
        private function disarmWrite(int $fd): void
        {
            if (isset($this->writeArmed[$fd]) && $this->writeArmed[$fd]
                && !isset($this->writeWaiter[$fd]) && !$this->selectWantsWrite($fd)) {
                if (isset($this->connWatcher[$fd])) {
                    $this->connWatcher[$fd]->modifyEvents([\Io\Poll\Event::Read]);
                }
                $this->writeArmed[$fd] = false;
            }
        }

        /** Is any select still watching $fd for writability? */
        private function selectWantsWrite(int $fd): bool
        {
            $reg = isset($this->selWaiter[$fd]) ? $this->selWaiter[$fd] : null;
            while ($reg !== null) {
                if ($reg->write) { return true; }
                $reg = $reg->fdNext;
            }
            return false;
        }

        /** Drop $conn's persistent watcher (call before fclose so it stops firing). */
        public function closeConn(\Resource $conn): void
        {
            $fd = $conn->addr;
            if (isset($this->connWatcher[$fd])) {
                $this->connWatcher[$fd]->remove();
                unset($this->connWatcher[$fd]);
                unset($this->writeArmed[$fd]);
            }
            // A task still parked on a closing fd would never be woken — resume
            // EVERY one so their read/write returns rather than wedging the loop.
            $this->wakeChain($fd, false);
            $this->wakeChain($fd, true);
            $this->wakeSelect($fd);
        }

        // ── the blocking-offload pool ──────────────────────────────────────
        /** Bring the pool up in this process once. False = run covered calls inline. */
        private static function poolUp(): bool
        {
            $pid = \getmypid();
            if (self::$poolPid === $pid) { return !self::$poolInline; }
            if (self::$poolPid !== 0) {
                foreach (self::$poolIds as $old => $id) {
                    if (\__mc_fd_pipe_id($old) === $id) { \Runtime\Libc\sys_close($old); }
                }
                self::$poolIds = [];
                self::$poolSubR = -1;
                self::$poolSubmit = -1;
                self::$poolDoneR = -1;
                self::$poolDoneW = -1;
                self::$poolThreads = 0;
            }
            self::$poolPid = $pid;
            self::$poolInline = true;
            $n = 4;
            $env = \getenv('MANTICORE_BLOCKING_THREADS');
            if ($env !== false && $env !== '' && \ctype_digit((string)$env)) {
                $n = (int)(string)$env;
                if ($n < 1) { $n = 1; }
                if ($n > 64) { $n = 64; }
            }
            $fds = \Runtime\Libc\calloc(4, 4);
            if (\Runtime\Libc\sys_pipe($fds) !== 0) {
                \Runtime\Libc\free($fds);
                return false;
            }
            if (\Runtime\Libc\sys_pipe(\ptr_offset($fds, 8)) !== 0) {
                \Runtime\Libc\sys_close(\peek_i32($fds, 0));
                \Runtime\Libc\sys_close(\peek_i32($fds, 4));
                \Runtime\Libc\free($fds);
                return false;
            }
            $subR = \peek_i32($fds, 0);
            $subW = \peek_i32($fds, 4);
            $doneR = \peek_i32($fds, 8);
            $doneW = \peek_i32($fds, 12);
            \Runtime\Libc\free($fds);
            foreach ([$subR, $subW, $doneR, $doneW] as $fd) { \__mc_fd_cloexec($fd); }
            // Only the done READ end: the loop drains it to EAGAIN. The worker's
            // write end stays blocking — a failed done write ends the worker.
            \__mc_fd_nonblock($doneR);
            $started = 0;
            for ($i = 0; $i < $n; $i++) {
                if (\__mc_pool_start($subR, $doneW) !== 0) { break; }
                $started = $started + 1;
            }
            if ($started === 0) {
                foreach ([$subR, $subW, $doneR, $doneW] as $fd) { \Runtime\Libc\sys_close($fd); }
                return false;
            }
            self::$poolSubR = $subR;
            self::$poolSubmit = $subW;
            self::$poolDoneR = $doneR;
            self::$poolDoneW = $doneW;
            self::$poolThreads = $started;
            self::$poolIds = [];
            foreach ([$subR, $subW, $doneR, $doneW] as $fd) { self::$poolIds[$fd] = \__mc_fd_pipe_id($fd); }
            self::$poolInline = false;
            return true;
        }

        /**
         * Run one covered libc call on the pool, parking the running task until
         * the worker is done with it. {@see \__mc_offload()} is the caller.
         */
        public function offload(int $op, int $a0, int $a1, int $a2, int $a3, int $a4): int
        {
            if (self::$poolPid !== 0 && self::$poolPid !== \getmypid()) {
                $this->forgetParentPool();
            }
            if (!self::poolUp()) {
                return \__mc_offload_inline($op, $a0, $a1, $a2, $a3, $a4);
            }
            $me = $this->running;
            $job = \__mc_offload_job($op, $a0, $a1, $a2, $a3, $a4);
            $addr = \ptr_to_int($job);
            $rec = \Runtime\Libc\calloc(1, 8);
            \poke_i64($rec, 0, $addr);
            $w = \Runtime\Libc\sys_write_ptr(self::$poolSubmit, $rec, 8);
            \Runtime\Libc\free($rec);
            if ($w !== 8) {
                \Runtime\Libc\free($job);
                return \__mc_offload_inline($op, $a0, $a1, $a2, $a3, $a4);
            }
            $this->nOffloaded = $this->nOffloaded + 1;
            $this->jobTask[$addr] = $me;
            $me->offloadOp = $op;
            $this->ensureWatcherFd(self::$poolDoneR);
            $this->ioWaiters = $this->ioWaiters + 1;
            // Shielded: the job cannot be stopped and writes into memory this task
            // owns, so the task resumes only once the worker is done with it.
            $me->shield = $me->shield + 1;
            try {
                while (isset($this->jobTask[$addr])) {
                    \Fiber::suspend();
                }
            } finally {
                $me->shield = $me->shield - 1;
                $me->offloadOp = -1;
            }
            $ret = \__mc_offload_job_ret($job);
            \Runtime\Libc\free($job);
            return $ret;
        }

        /**
         * A fork's child inherited the parent's pool registration: the done pipe's
         * records belong to the parent's workers and the parent's tasks. Drop the
         * watcher from THIS reactor only (the kernel registration may be the
         * parent's own — a shared epoll instance) and abandon the inherited parks:
         * no worker in this process will ever finish them, so they stop counting as
         * I/O work and a loop left with only them reports a deadlock, not a hang.
         */
        private function forgetParentPool(): void
        {
            $fd = self::$poolDoneR;
            if ($fd >= 0 && isset($this->connWatcher[$fd])) {
                $this->connWatcher[$fd]->forget();
                unset($this->connWatcher[$fd]);
                unset($this->writeArmed[$fd]);
            }
            $this->ioWaiters = $this->ioWaiters - \count($this->jobTask);
            $this->jobTask = [];
        }

        /** Wake every task whose job the workers finished. Records are whole 8-byte writes. */
        private function drainPool(): void
        {
            $rec = \Runtime\Libc\calloc(64, 8);
            while (true) {
                $n = \Runtime\Libc\read(self::$poolDoneR, $rec, 512);
                if ($n <= 0) { break; }
                for ($off = 0; $off + 8 <= $n; $off = $off + 8) {
                    $addr = \peek_i64($rec, $off);
                    if (!isset($this->jobTask[$addr])) { continue; }
                    $t = $this->jobTask[$addr];
                    unset($this->jobTask[$addr]);
                    $this->ioWaiters = $this->ioWaiters - 1;
                    $this->wake($t);
                }
                if ($n < 512) { break; }
            }
            \Runtime\Libc\free($rec);
        }

        // ── the blocking step: wait for fds / the next timer, wake tasks ────
        private function pollAndTick(): void
        {
            $this->timerPrune();
            $timeout = -1.0;
            if (\count($this->tmDeadline) > 0) {
                $timeout = $this->tmDeadline[0] - \__mc_monotonic_f();
                if ($timeout < 0) { $timeout = 0.0; }
            }

            // A parked signal pump is a reason to use the reactor even with no
            // task waiting on I/O: otherwise the usleep() below would swallow the
            // signal for as long as the next timer, which is unbounded.
            if ($this->ioWaiters > 0 || $this->sigTask !== null) {
                $sec = $timeout < 0 ? null : (int)$timeout;
                $usec = $timeout < 0 ? 0 : (int)(($timeout - (int)$timeout) * 1000000);
                /** @var \Io\Poll\Watcher[] $ready */
                $this->nReactorWaits = $this->nReactorWaits + 1;
                $ready = $this->reactor->__mcWait($sec, $usec, null);
                // kqueue reports a signal as an event with no fd behind it.
                if ($this->sigKqueue && $this->reactor->takeSignal()) {
                    $this->wakeSignalPump();
                }
                foreach ($ready as $watcher) {
                    $fd = $watcher->getData();
                    if ($fd === $this->sigFd) {
                        // Linux signalfd: readability is the hint; sigwait(2) inside
                        // pcntl_signal_dispatch() is what consumes the signal, so we
                        // deliberately do NOT read it here.
                        $this->wakeSignalPump();
                        continue;
                    }
                    if ($fd === self::$poolDoneR) {
                        if (self::$poolPid !== \getmypid()) {
                            $this->forgetParentPool();
                            continue;
                        }
                        $this->drainPool();
                        continue;
                    }
                    $hup = $watcher->hasTriggered(\Io\Poll\Event::Error)
                        || $watcher->hasTriggered(\Io\Poll\Event::HangUp);
                    if (($hup || $watcher->hasTriggered(\Io\Poll\Event::Read))
                        && isset($this->readWaiter[$fd])) {
                        $this->wakeChain($fd, false);
                    }
                    if (($hup || $watcher->hasTriggered(\Io\Poll\Event::Write))
                        && isset($this->writeWaiter[$fd])) {
                        $this->wakeChain($fd, true);
                        $this->disarmWrite($fd);
                    }
                    // A select waiter takes any edge on any of its fds and re-polls
                    // to find out which — direction included.
                    if (isset($this->selWaiter[$fd])) {
                        $this->wakeSelect($fd);
                    }
                }
            } elseif ($timeout > 0) {
                // Safe despite usleep() now being fiber-aware: this runs in the
                // LOOP, outside every fiber, and AsyncHook::active() requires
                // \Fiber::getCurrent() — so it cannot re-enter the scheduler.
                \usleep((int)($timeout * 1000000));
            }
            $this->fireTimers();
        }

        private function fireTimers(): void
        {
            $now = \__mc_monotonic_f();
            while (\count($this->tmDeadline) > 0) {
                $this->timerPrune();
                if (\count($this->tmDeadline) === 0) { return; }
                if ($this->tmDeadline[0] > $now) { return; }
                $t = $this->tmTask[0];
                $this->timerPop();
                $t->timerActive = false;
                if (!$t->daemon) { $this->tmLive = $this->tmLive - 1; }
                $this->nTimerFires = $this->nTimerFires + 1;
                $this->wake($t);
            }
        }
    }

    // ── public API ─────────────────────────────────────────────────────────

    /**
     * Run `$main` to completion on the async engine and return its value.
     *
     * This is the entry point: an async block composes like an ordinary call. It opens the implicit root scope, so a top-level `spawn()` is still structured and joined before `async()` returns. Whatever escapes the root scope is thrown from `async()`. If the loop runs out of work while tasks are still parked, `DeadlockException` is thrown instead of exiting silently. A root cancellation (see `shutdownOn()`) is a shutdown, not a failure: `async()` returns normally.
     *
     * ```php
     * $total = Async\async(function () {
     *     $a = Async\spawn(fn() => 1);
     *     $b = Async\spawn(fn() => 2);
     *     return $a->await() + $b->await();
     * });
     * ```
     *
     * Each `async()` call starts a fresh, independent engine.
     *
     * @param callable $main  the program; called with no arguments, as the root task
     * @return mixed  the value returned by `$main`
     * @throws \Throwable  whatever escaped the root scope
     * @throws DeadlockException  when tasks are left parked with nothing to wake them
     * @see spawn
     * @see group
     * @see shutdownOn
     * @example doc_async_spawn
     */
    // Run $main to completion on the async engine and RETURN ITS VALUE, so an
    // async block composes like an ordinary call:
    //
    //   $rows = Async\async(fn() => Async\awaitAll($a, $b));
    //
    // Opens the implicit ROOT scope, so a top-level {@see spawn()} is still
    // structured. Throws whatever escaped the root scope, or a
    // {@see DeadlockException} if the loop ran dry with tasks still parked.
    function async(callable $main): mixed
    {
        return Scheduler::forRun()->run($main, '');
    }

    /**
     * @internal
     * {@see async()} with the compiler-folded call site.
     */
    function __asyncAt(string $site, callable $main): mixed
    {
        return Scheduler::forRun()->run($main, $site);
    }

    /**
     * Open a child scope and return the body's value.
     *
     * The everyday form of `TaskGroup::run()`. It returns only once every task spawned inside has settled; the first failure cancels the rest, joins them, and propagates.
     *
     * ```php
     * $total = Async\group(function (TaskGroup $g) {
     *     $a = $g->spawn(fn() => fetch(1));
     *     $b = $g->spawn(fn() => fetch(2));
     *     return $a->await() + $b->await();
     * });
     * ```
     *
     * @param callable $body  receives the new `TaskGroup`; its return value is returned
     * @return mixed  the body's return value
     * @throws \Throwable  the first failure in the scope
     * @see TaskGroup
     * @see timeout
     * @example doc_async_group
     * @example doc_async_failure
     */
    function group(callable $body): mixed
    {
        return TaskGroup::runAt('', $body);
    }

    /**
     * @internal
     * {@see group()} with the compiler-folded call site.
     */
    function __groupAt(string $site, callable $body): mixed
    {
        return TaskGroup::runAt($site, $body);
    }

    /**
     * Spawn a concurrent task into the scope open in the calling task and return a handle.
     *
     * Never fire-and-forget: the task is owned by, and joined at the end of, that scope. The new task starts when the calling task next suspends. To spawn into a specific scope use `$group->spawn()`.
     *
     * ```php
     * $t = Async\spawn(fn($x) => $x * 2, 21);
     * echo $t->await();   // 42
     * ```
     *
     * @param callable $fn  the task body
     * @param mixed ...$args  passed to `$fn`
     * @return Task  the handle; `await()` it or let the scope join it
     * @throws \LogicException  outside `async()`, where there is no scope to own the task
     * @see TaskGroup::spawn
     * @see Task
     * @example doc_async_spawn
     */
    // Spawn a concurrent task into the scope open in THIS task, returning a handle.
    // Never fire-and-forget: the task is owned by, and joined at the end of, that
    // scope.
    function spawn(callable $fn, mixed ...$args): Task
    {
        return __spawnAt('', $fn, ...$args);
    }

    /**
     * @internal {@see spawn()} carrying the `file:line` the compiler folded at the
     * call site (see {@see Task::$origin}). Never write this by hand — the
     * lowering rewrite produces it, and a hand-written `''` is what plain
     * `spawn()` already does.
     */
    function __spawnAt(string $site, callable $fn, mixed ...$args): Task
    {
        $group = Context::currentScope();
        if ($group === null) {
            throw new \LogicException('spawn() outside Async\\async() — no scope to own the task');
        }
        return $group->spawnAt($site, $fn, ...$args);
    }

    /**
     * Hold cancellation back while `$body` runs.
     *
     * For cleanup that must itself suspend (a close handshake, a final flush). Without it a cancelled task could never release anything that needs I/O, because every suspend point re-raises `CancelledException`. A cancellation requested during or before the shield is delivered at the first suspend point after it ends. Keep it short: a shielded task cannot be stopped. Shields nest.
     *
     * ```php
     * try {
     *     delay(30.0);
     * } catch (CancelledException $e) {
     *     shield(fn() => $conn->sendCloseFrame());
     *     throw $e;
     * }
     * ```
     *
     * @param callable $body  the cleanup, called with no arguments
     * @return mixed  the value returned by `$body`
     * @throws \Throwable  whatever `$body` throws
     * @see CancelledException
     * @see Task::cancel
     * @example doc_async_shield
     */
    // Hold cancellation back for the duration of $body — for cleanup that must
    // itself suspend (a close handshake, a final flush). Without it a cancelled
    // task could never release anything that needs I/O, because every suspend
    // point re-raises. Keep it short: a shielded task cannot be stopped.
    function shield(callable $body): mixed
    {
        return Scheduler::instance()->shielded($body);
    }

    /**
     * Run `$body` in a scope that must finish within `$seconds`.
     *
     * On expiry the whole scope, meaning the body and everything it spawned, is cancelled and joined, and then `TimeoutException` is thrown. A timeout that leaves work running is not a timeout. The deadline is visible inside through `Context::remaining()`, and a nested `timeout()` can only tighten an enclosing one: a 30 second scope inside a 2 second one still ends at 2 seconds. Deadlines use a monotonic clock, so clock changes do not move them.
     *
     * ```php
     * $page = Async\timeout(2.0, fn() => file_get_contents($url));
     * ```
     *
     * The deadline is cooperative: the body must reach a suspend point for it to be enforced. A purely CPU-bound body should call `Context::throwIfCancelled()` at its loop head.
     *
     * @param float $seconds  the time budget, in seconds
     * @param callable $body  called with the timeout's `TaskGroup`
     * @return mixed  the value returned by `$body`
     * @throws TimeoutException  when the deadline passed first
     * @throws \LogicException  outside `async()`
     * @throws \Throwable  whatever `$body` or a task it spawned threw
     * @see Task::awaitWithin
     * @see Context::remaining
     * @example doc_async_timeout
     */
    // Run $body in a scope that must finish within $seconds. On expiry the whole
    // scope — the body AND everything it spawned — is cancelled and joined, then
    // {@see TimeoutException} is thrown. A timeout that leaves work running is
    // not a timeout.
    //
    //   $page = Async\timeout(2.0, fn() => file_get_contents($url));
    //
    // The deadline is visible inside via `Context::remaining()`, and it only ever
    // TIGHTENS an enclosing one ({@see TaskGroup::deadlineAt()}).
    //
    // ⚠ Cooperative: the body must reach a suspend point for the deadline to be
    // enforced. A purely CPU-bound body should call `Context::throwIfCancelled()`
    // at its loop head.
    function timeout(float $seconds, callable $body): mixed
    {
        return __timeoutAt('', $seconds, $body);
    }

    /**
     * @internal
     * {@see timeout()} with the compiler-folded call site.
     */
    function __timeoutAt(string $site, float $seconds, callable $body): mixed
    {
        $sched = Scheduler::instance();
        if ($sched->currentGroup() === null) {
            throw new \LogicException('timeout() outside Async\\async() — no scope');
        }
        $cur = $sched->current();
        $group = new TaskGroup($cur->scope);
        $group->site = $site;
        $group->deadline = \__mc_monotonic_f() + $seconds;
        $effective = $group->deadlineAt();   // an enclosing deadline still wins if nearer
        $cur->scope = $group;

        // The body runs as a CHILD, not in this fiber: only a separate task can be
        // cancelled at its suspend point while we keep holding the timer.
        $task = $group->spawnAt($site, function () use ($body, $group) { return $body($group); });
        $settled = false;
        try {
            $settled = $sched->awaitDeadline($task, $effective);
            if (!$settled) {
                $group->cancel();
                $sched->shieldedJoin($group);
            } else {
                $group->joinAll();
            }
        } finally {
            $cur->scope = $group->parent;
        }

        if (!$settled) {
            throw new TimeoutException('timed out after ' . (string)$seconds . 's');
        }
        if ($group->failure !== null) {
            throw $group->failure;
        }
        if ($task->state === Task::FAILED) {
            throw $task->error;
        }
        return $task->result;
    }

    /**
     * Wait for every task and return their results keyed by input position.
     *
     * Fail-fast: the first failure cancels the tasks still running, joins them, and rethrows that error, which is the structured-concurrency contract rather than `Promise.allSettled`. Every input is claimed before parking, so a sibling that fails while this call is parked is not mistaken for an unhandled failure and escalated behind your back.
     *
     * Ownership: on failure this cancels only the tasks owned by the caller's scope or one nested inside it. A task borrowed from an enclosing scope, which someone else may still be awaiting, is left alone. With no tasks it returns an empty array.
     *
     * @param Task ...$tasks  the tasks to wait for
     * @return mixed[] results keyed by input position (0..N-1)
     * @throws \Throwable  the first failure among the tasks
     * @see awaitAllSettled
     * @see awaitAny
     * @see mapConcurrent
     * @example doc_async_await_all
     */
    function awaitAll(Task ...$tasks): array
    {
        $n = \count($tasks);
        if ($n === 0) { return []; }
        $sched = Scheduler::instance();
        $scope = $sched->currentGroup();
        // Claim first, park second: no window in which a failure looks unhandled.
        foreach ($tasks as $t) { $t->claimed = true; }

        $failure = null;
        while (true) {
            $pending = 0;
            foreach ($tasks as $t) {
                if ($t->state === Task::FAILED && $failure === null) { $failure = $t->error; }
                if ($t->state === Task::PENDING) { $pending = $pending + 1; }
            }
            if ($failure !== null || $pending === 0) { break; }
            foreach ($tasks as $t) {
                if ($t->state === Task::PENDING) { $t->addWaiter($sched->current()); }
            }
            $sched->suspendCurrent();
        }

        if ($failure !== null) {
            foreach ($tasks as $t) {
                if ($scope !== null && $scope->owns($t)) { $sched->cancelTask($t); }
            }
            // Join what we cancelled so none of it outlives this call. Shielded:
            // we may be unwinding ourselves, and a half-joined set leaks tasks.
            foreach ($tasks as $t) {
                if ($scope !== null && $scope->owns($t)) { $sched->shieldedJoinTask($t); }
            }
            throw $failure;
        }

        /** @var mixed[] $results */
        $results = [];
        foreach ($tasks as $i => $t) { $results[$i] = $t->result; }
        return $results;
    }

    /**
     * Wait for every task and report how each one turned out.
     *
     * Never throws on a task failure and never cancels anything: the counterpart to `awaitAll()` for the "fetch a hundred of them and tell me which failed" shape. Reporting a failure counts as handling it, so it is not escalated to the enclosing scope.
     *
     * @param Task ...$tasks  the tasks to wait for
     * @return Settled[] keyed by input position (0..N-1)
     * @see awaitAll
     * @see mapSettled
     * @example doc_async_settled
     */
    function awaitAllSettled(Task ...$tasks): array
    {
        $n = \count($tasks);
        if ($n === 0) { return []; }
        $sched = Scheduler::instance();
        // Claiming is what keeps a failure from being escalated to the enclosing
        // scope behind our back — reporting it IS handling it.
        foreach ($tasks as $t) { $t->claimed = true; }

        while (true) {
            $pending = 0;
            foreach ($tasks as $t) {
                if ($t->state === Task::PENDING) { $pending = $pending + 1; }
            }
            if ($pending === 0) { break; }
            foreach ($tasks as $t) {
                if ($t->state === Task::PENDING) { $t->addWaiter($sched->current()); }
            }
            $sched->suspendCurrent();
        }

        /** @var Settled[] $out */
        $out = [];
        foreach ($tasks as $i => $t) {
            $out[$i] = $t->state === Task::DONE
                ? new Settled(true, $t->result, null)
                : new Settled(false, null, $t->error);
        }
        return $out;
    }

    /**
     * `mapConcurrent()` that collects outcomes instead of failing fast.
     *
     * Runs at most `$limit` calls at once and returns one `Settled` per input position. A call that throws becomes a failed `Settled` and does not cancel its siblings.
     *
     * @param mixed[] $items
     * @param callable $fn  called as `$fn($item, $key)` for each item
     * @param int $limit  maximum calls in flight; values below 1 are raised to 1
     * @return Settled[]  one outcome per item, keyed like `$items`
     * @see mapConcurrent
     * @see awaitAllSettled
     * @example doc_async_settled
     */
    // {@see mapConcurrent()} that collects outcomes instead of failing fast — at
    // most $limit in flight, one {@see Settled} per input position.
    //
    // Each body is wrapped so a throw never reaches the scope: a child that
    // actually FAILED would trip the group's fail-fast and cancel its siblings,
    // which is the opposite of settled semantics.
    //
    function mapSettled(array $items, callable $fn, int $limit): array
    {
        if ($limit < 1) { $limit = 1; }
        $sem = new Semaphore($limit);
        return TaskGroup::run(function (TaskGroup $g) use ($items, $fn, $sem) {
            /** @var Task[] $tasks */
            $tasks = [];
            foreach ($items as $k => $item) {
                $tasks[$k] = $g->spawn(function () use ($sem, $fn, $item, $k) {
                    try {
                        return new Settled(true, $sem->withPermit(function () use ($fn, $item, $k) {
                            return $fn($item, $k);
                        }), null);
                    } catch (CancelledException $e) {
                        throw $e;          // our own scope stopping us is not a result
                    } catch (\Throwable $e) {
                        return new Settled(false, null, $e);
                    }
                });
            }
            foreach ($tasks as $t) { $t->claimed = true; }
            /** @var Settled[] $out */
            $out = [];
            foreach ($tasks as $k => $t) { $out[$k] = $t->await(); }
            return $out;
        });
    }

    /**
     * Wait for the first successful task and return its value.
     *
     * A failure is ignored while another task can still succeed. If every task failed, `AggregateError` is thrown with the errors keyed by input position. The other tasks are not cancelled; they keep running under their own scope. A failure that happened before the winner finished is ignored; a loser still running when the winner is returned is released from this call, so if it fails later the error is escalated to its owning scope like any unclaimed failure. Cancel the losers yourself when you no longer need them.
     *
     * @param Task ...$tasks  the tasks to wait for; at least one
     * @return mixed  the value of the first task to succeed
     * @throws AggregateError  when every task failed
     * @throws \LogicException  when called with no tasks
     * @see awaitAll
     * @example doc_async_await_any
     */
    function awaitAny(Task ...$tasks): mixed
    {
        $n = \count($tasks);
        if ($n === 0) {
            throw new \LogicException('awaitAny() with no tasks blocks forever');
        }
        $sched = Scheduler::instance();
        /** @var bool[] $wasClaimed */
        $wasClaimed = [];
        foreach ($tasks as $i => $t) { $wasClaimed[$i] = $t->claimed; $t->claimed = true; }

        while (true) {
            $pending = 0;
            foreach ($tasks as $t) {
                if ($t->state === Task::DONE) {
                    foreach ($tasks as $i => $u) {
                        if ($u->state === Task::PENDING && !$wasClaimed[$i]) { $u->claimed = false; }
                    }
                    return $t->result;
                }
                if ($t->state === Task::PENDING) { $pending = $pending + 1; }
            }
            if ($pending === 0) { break; }
            foreach ($tasks as $t) {
                if ($t->state === Task::PENDING) { $t->addWaiter($sched->current()); }
            }
            $sched->suspendCurrent();
        }

        /** @var array<int, \Throwable> $errors */
        $errors = [];
        foreach ($tasks as $i => $t) { $errors[$i] = $t->error; }
        throw new AggregateError('awaitAny: all tasks failed', $errors);
    }

    /**
     * Map `$fn` over `$items` with at most `$limit` calls running at once.
     *
     * The everyday "fetch 1000 URLs, 10 at a time". Results are keyed like `$items`; the first failure cancels the rest and propagates (fail-fast, like `awaitAll()`).
     *
     * ```php
     * $pages = Async\mapConcurrent($urls, fn($u) => file_get_contents($u), 10);
     * ```
     *
     * @param mixed[] $items
     * @param callable $fn  called as `$fn($item, $key)` for each item
     * @param int $limit  maximum calls in flight; values below 1 are raised to 1
     * @return mixed[]  the results, keyed like `$items`
     * @throws \Throwable  the first failure
     * @see mapSettled
     * @see Semaphore
     * @example doc_async_map_concurrent
     */
    // Map $fn over $items with at most $limit running at once — the everyday
    // "fetch 1000 URLs, 10 at a time". Results are keyed by input position; the
    // first failure cancels the rest and propagates (fail-fast, like awaitAll).
    //
    function mapConcurrent(array $items, callable $fn, int $limit): array
    {
        if ($limit < 1) { $limit = 1; }
        $sem = new Semaphore($limit);
        return TaskGroup::run(function (TaskGroup $g) use ($items, $fn, $sem) {
            /** @var Task[] $tasks */
            $tasks = [];
            foreach ($items as $k => $item) {
                $tasks[$k] = $g->spawn(function () use ($sem, $fn, $item, $k) {
                    return $sem->withPermit(function () use ($fn, $item, $k) {
                        return $fn($item, $k);
                    });
                });
            }
            // Claim every task up front, then collect in input order — otherwise a
            // sibling failing while we await another looks unhandled and escalates.
            foreach ($tasks as $t) { $t->claimed = true; }
            /** @var mixed[] $out */
            $out = [];
            foreach ($tasks as $k => $t) { $out[$k] = $t->await(); }
            return $out;
        });
    }

    /**
     * Graceful shutdown: on any of `$signals`, cancel the root scope.
     *
     * ```php
     * Async\async(function () {
     *     Async\shutdownOn(SIGTERM, SIGINT);
     *     serveForever();                 // unwinds cleanly on the signal
     * });
     * ```
     *
     * This is about scopes, not about signals: everything else follows from cancellation already being structured. The accept loop and every live connection get `CancelledException` at their next suspend point, each scope joins its children, `shield()` covers a final flush, and `async()` returns normally, because a root cancellation is a shutdown, not a failure. The handler is installed with `pcntl_signal()`; plain `pcntl_signal()` also works inside `async()`. Process control (fork, workers, supervision) lives under `Process\`, not here.
     *
     * @param int ...$signals  the signal numbers, e.g. `SIGTERM`
     * @see dumpOn
     * @see shield
     */
    // Graceful shutdown: on any of $signals, cancel the ROOT scope.
    //
    //   Async\async(function () {
    //       Async\shutdownOn(SIGTERM, SIGINT);
    //       serveForever();                 // unwinds cleanly on the signal
    //   });
    //
    // This is the ONLY signal-aware thing in Async\, and it earns its place by
    // being about SCOPES, not about signals: everything else follows from
    // cancellation already being structured. The accept loop and every live
    // connection raise CancelledException at their next suspend point, each
    // scope joins its children, `shield()` covers a final flush, and async()
    // returns normally — a root cancellation is a shutdown, not a failure.
    //
    // Registering a handler is plain `pcntl_signal()`; the scheduler notices a
    // non-empty registry and starts pumping by itself, so an ordinary
    // `pcntl_signal(SIGHUP, …)` works inside async() with no async-specific
    // spelling. Process control (fork / workers / supervision) is NOT here —
    // it is under `Process\`, because none of it involves a scheduler.
    function shutdownOn(int ...$signals): void
    {
        foreach ($signals as $s) {
            \pcntl_signal($s, function () {
                if (Scheduler::hasInstance()) {
                    Scheduler::instance()->cancelRoot();
                }
            });
        }
    }

    /**
     * Print `dump()` to STDERR whenever one of `$signals` arrives.
     *
     * Go's SIGQUIT-dumps-every-goroutine, for interrogating a process that is already hung and cannot be restarted. SIGQUIT is the natural choice. The handler runs as ordinary async code (a daemon task), so the report is a consistent snapshot.
     *
     * ```php
     * Async\async(function () {
     *     Async\dumpOn(SIGQUIT);      // then: kill -QUIT <pid>
     *     serveForever();
     * });
     * ```
     *
     * @param int ...$signals  the signal numbers, e.g. `SIGQUIT`
     * @see dump
     * @see shutdownOn
     */
    // Print {@see dump()} to STDERR whenever one of $signals arrives — Go's
    // SIGQUIT-dumps-every-goroutine, which is how you interrogate a process that
    // is ALREADY hung and that you cannot restart:
    //
    //   async(function () {
    //       Async\dumpOn(SIGQUIT);      // then: kill -QUIT <pid>
    //       serveForever();
    //   });
    //
    // SIGQUIT is the natural choice — it is not used for anything else here, and
    // the default disposition (core dump) is replaced by this. It is one line
    // rather than a default because a signal handler is the program's to own.
    //
    // The handler is ordinary async code: the scheduler runs the signal pump as a
    // daemon task, so this allocates and writes from inside the loop, and the
    // report it takes is a consistent snapshot rather than a half-updated one.
    function dumpOn(int ...$signals): void
    {
        foreach ($signals as $s) {
            \pcntl_signal($s, function () {
                if (Scheduler::hasInstance()) {
                    \fwrite(\STDERR, Scheduler::instance()->report());
                }
            });
        }
    }

    /**
     * Read a whole file in chunks, yielding to other tasks between them.
     *
     * A big read does not hold the loop for its full duration: after each chunk the task gives other tasks a turn, so a 64 MB file stalls others for about 2 ms at a time instead of 15-25 ms. It is cancellation-aware: a cancelled task stops at the next chunk boundary with `CancelledException` instead of reading the rest.
     *
     * @param string $path  the file to read
     * @param int $chunk  bytes per read; default 1 MiB
     * @return string  the file's contents, or '' when it cannot be opened
     * @throws CancelledException  when the task is cancelled between chunks
     * @see writeFile
     */
    // Read $path in $chunk-sized pieces, YIELDING between them, and return the
    // whole contents ('' when it cannot be opened).
    //
    // Regular-file I/O has no readiness signal — O_NONBLOCK is a no-op for files on
    // both targets and there is no thread pool — so this is COOPERATIVE, not async:
    // each fread still blocks for its own chunk. That is enough, and MEASURED:
    // on a 64 MB page-cache-hot file a single `fread($h, 64 MB)` stalls every other
    // task for 15-25 ms, while this keeps the worst gap at ~2 ms (1 ms of which is
    // the observer's own tick granularity). A fork+socketpair worker pool was
    // considered and rejected: it would copy every byte through a socket, which for
    // a hot read costs more than the read itself, and it only pays off for a
    // genuinely blocking (cold / networked) filesystem.
    //
    // Cancellation-aware: the yield is Scheduler::sleep, so a cancelled task stops
    // at the next chunk boundary instead of reading the rest of the file.
    function readFile(string $path, int $chunk = 1048576): string
    {
        $h = \fopen($path, 'rb');
        if ($h === false) {
            return '';
        }
        $sched = Scheduler::instance();
        $out = '';
        while (!\feof($h)) {
            $part = \fread($h, $chunk);
            if ($part === false) {
                break;
            }
            $str = (string)$part;
            if ($str === '') {
                break;
            }
            $out = $out . $str;
            $sched->sleep(0.0);
        }
        \fclose($h);
        return $out;
    }

    /**
     * Write `$data` to a file in chunks, yielding to other tasks between them.
     *
     * The same contract as `readFile()`. The file is created or truncated.
     *
     * @param string $path  the file to write
     * @param string $data  the contents
     * @param int $chunk  bytes per write; default 1 MiB
     * @return int  the number of bytes written, or -1 when the file cannot be opened
     * @throws CancelledException  when the task is cancelled between chunks
     * @see readFile
     */
    // Write $data to $path in $chunk-sized pieces, yielding between them. Returns
    // the byte count written, or -1 when the file cannot be opened. Same
    // cooperative contract as {@see readFile()}.
    function writeFile(string $path, string $data, int $chunk = 1048576): int
    {
        $h = \fopen($path, 'wb');
        if ($h === false) {
            return -1;
        }
        $sched = Scheduler::instance();
        $len = \strlen($data);
        $off = 0;
        while ($off < $len) {
            $n = (int)\fwrite($h, \substr($data, $off, $chunk));
            if ($n <= 0) {
                break;
            }
            $off = $off + $n;
            $sched->sleep(0.0);
        }
        \fclose($h);
        return $off;
    }

    /**
     * A snapshot of the engine as text.
     *
     * Lists every live task with its id, label, where it was spawned and what it is parked on (an fd and direction, a timer, a channel, a select), plus the live, io-parked, timer and ready counts. The running task is marked `*`. A `DeadlockException` embeds the same report.
     *
     * ```
     * async: 3 live task(s), 2 parked on I/O, 1 on timers, 0 ready
     * * #1 at server.php:14 ready
     *   #4 "http" at server.php:31 io-read fd=9 +deadline awaited
     *   #7 near server.php:44 timer
     * ```
     *
     * @return string  the report, or '' when no scheduler is running
     * @see dumpOn
     * @see watchdog
     * @see Task::describe
     */
    // A snapshot of the engine as text: every live task with its id, label and what
    // it is parked on (fd + direction, timer, channel, select), plus the live /
    // io-parked / timer / ready counts. The running task is marked `*`.
    //
    //   async(function () {
    //       Async\spawn(fn() => serve())->named('http');
    //       pcntl_signal(SIGQUIT, fn() => print Async\dump());   // hung? ask it
    //   });
    //
    // Returns '' when no scheduler is running. A DeadlockException already embeds
    // this, because "all tasks are asleep" alone tells you nothing.
    function dump(): string
    {
        return Scheduler::hasInstance() ? Scheduler::instance()->report() : '';
    }

    /**
     * Where the last failure came from.
     *
     * Names the task that raised it, the `file:line` it was spawned at, and the scope it sat in. A child's exception reaches you carrying the trace of whoever joined it, and the task that actually failed is not in that trace; this is recorded beside the exception, at the moment of failure. It names only the first real failure: the cancellation wave after it is not blamed on the tasks that were swept up.
     *
     * ```php
     * try { async(fn() => work()); }
     * catch (\Throwable $e) { fwrite(STDERR, Async\failure()); }
     * // task #7 "worker" at jobs.php:31 raised RuntimeException: no such row
     * //   in scope near jobs.php:12
     * ```
     *
     * @return string  the report, or '' when the last run did not fail; reset by every `async()`
     * @see dump
     * @see Task::named
     */
    function failure(): string
    {
        return Scheduler::lastFailure();
    }

    /**
     * Name any task that holds the loop longer than `$milliseconds`.
     *
     * When a task runs that long without suspending, a line naming it is written to STDERR. `0` turns it off. `MANTICORE_ASYNC_WATCHDOG=<ms>` does the same without touching the program. A cooperative loop cannot preempt, so the report necessarily comes after the stall; it catches the otherwise invisible causes: a CPU-bound stretch with no suspend point, a blocking call, a library falling back to blocking I/O. Each task reports its first breach and then only a doubling, so a CPU-heavy worker does not flood the log.
     *
     * ```
     * async: watchdog - task #4 "report" at app.php:88 held the loop 214.3 ms (limit 50 ms)
     * ```
     *
     * @param float $milliseconds  the threshold; 0 or less turns the watchdog off
     * @see dump
     * @see stats
     */
    function watchdog(float $milliseconds): void
    {
        Scheduler::instance()->setWatchdog($milliseconds);
    }

    /**
     * Engine counters.
     *
     * Monotonic totals (`spawned`, `settled`, `cancelled`, `wakes`, `reactor_waits`, `timer_fires`, `watchdog`, `offloaded`), the blocking-pool size (`pool_threads`) and the current gauges (`live`, `ready`, `io_parked`, `timers`). Useful for benchmarks and for asserting engine behaviour in a test, e.g. that a run did not silently fall back to polling, or that the watchdog fired exactly once. `live` is the gauge to alert on when tasks pile up.
     *
     * @return array<string,int> the counters by name; empty outside a running engine
     * @see dump
     */
    // Engine counters — monotonic totals (`spawned`, `settled`, `cancelled`,
    // `wakes`, `reactor_waits`, `timer_fires`, `watchdog`) plus the current gauges
    // (`live`, `ready`, `io_parked`, `timers`). Empty outside a scheduler.
    //
    // For benchmarks and for asserting engine BEHAVIOUR in a test — e.g. that a
    // run did not silently fall back to polling (`reactor_waits`), or that the
    // watchdog fired exactly once.
    //
    function stats(): array
    {
        return Scheduler::hasInstance() ? Scheduler::instance()->stats() : [];
    }

    /**
     * @internal
     * milliseconds, one decimal, for the watchdog line.
     */
    function __ms(float $seconds): string
    {
        return (string)\round($seconds * 1000.0, 1);
    }

    /**
     * @internal a monotonic deadline as the unix time the public API reports.
     * Deadlines are kept monotonic because the wall clock steps; only this
     * edge translates, so a step moves the reported time, never the expiry.
     */
    function __wallDeadline(?float $monotonic): ?float
    {
        if ($monotonic === null) { return null; }
        return $monotonic - \__mc_monotonic_f() + \microtime(true);
    }

    /**
     * Suspend the current task for `$seconds` without blocking the loop.
     *
     * Other tasks run meanwhile. `delay(0.0)` gives them a turn and returns. The wait is on a monotonic clock. Under the scheduler, `sleep()` and `usleep()` behave the same way.
     *
     * @param float $seconds  how long to wait, in seconds
     * @throws CancelledException  when the task is cancelled
     * @example doc_async_spawn
     */
    // Suspend the current task for $seconds without blocking the loop.
    function delay(float $seconds): void
    {
        Scheduler::instance()->sleep($seconds);
    }

    /**
     * Make a channel.
     *
     * @param int $capacity  buffer size; 0 (the default) is an unbuffered rendezvous
     * @return Channel  the new channel
     * @see Channel
     * @example doc_async_channel
     */
    function channel(int $capacity = 0): Channel
    {
        return new Channel($capacity);
    }

    /**
     * Wait for whichever case is ready first.
     *
     * Cases are `SelectCase`s; a bare `Channel` is shorthand for a receive. If several are ready right now, the first in list order wins. Otherwise the task parks on every case and the first channel to reach it claims it: exactly one case fires, and the losers are deregistered. A receive on a closed channel counts as ready with `ok` false.
     *
     * ```php
     * $r = Async\select([$a, SelectCase::send($b, $v)]);
     * if ($r->isSend) { echo "sent"; } else { echo $r->value; }
     * ```
     *
     * @param array<int, Channel|SelectCase> $cases
     * @return Selected  which case fired and with what
     * @throws \LogicException  when `$cases` is empty
     * @throws ChannelClosedException  when a send case targets a closed channel
     * @throws CancelledException  when the task is cancelled while waiting
     * @see selectNow
     * @see selectWithin
     * @example doc_async_select
     */
    function select(array $cases): Selected
    {
        $r = __selectImpl($cases, true, null);
        // Blocking mode only returns null if it somehow ran dry; the loop's own
        // deadlock detection is the backstop, so this cannot be reached normally.
        if ($r === null) {
            throw new DeadlockException('select: no case can ever fire');
        }
        return $r;
    }

    /**
     * The non-blocking `select()` (Go's `default:` arm).
     *
     * Returns the first ready case, or null when nothing is ready right now. Never suspends.
     *
     * @param array<int, Channel|SelectCase> $cases
     * @return ?Selected  the ready case, or null
     * @throws \LogicException  when `$cases` is empty
     * @see select
     * @example doc_async_select
     */
    function selectNow(array $cases): ?Selected
    {
        return __selectImpl($cases, false, null);
    }

    /**
     * `select()` with a deadline (Go's `time.After` arm).
     *
     * @param float $seconds  how long to wait, in seconds
     * @param array<int, Channel|SelectCase> $cases
     * @return ?Selected  the case that fired, or null if the deadline expired first
     * @throws \LogicException  when `$cases` is empty
     * @throws CancelledException  when the task is cancelled while waiting
     * @see select
     * @example doc_async_select
     */
    function selectWithin(float $seconds, array $cases): ?Selected
    {
        return __selectImpl($cases, true, \__mc_monotonic_f() + $seconds);
    }

    /**
     * @param array<int, Channel|SelectCase> $cases
     * @internal shared body of select / selectNow / selectWithin
     */
    function __selectImpl(array $cases, bool $block, ?float $deadline): ?Selected
    {
        $n = \count($cases);
        if ($n === 0) {
            throw new \LogicException('select() with no cases blocks forever');
        }
        $sched = Scheduler::instance();

        /** @var SelectCase[] $norm */
        $norm = [];
        foreach ($cases as $c) {
            $norm[] = ($c instanceof SelectCase) ? $c : SelectCase::recv($c);
        }

        // Fast path: take the first case that is ready without parking.
        foreach ($norm as $i => $c) {
            if ($c->kind === SelectCase::SEND) {
                if ($c->channel->trySelectSend($c->value)) {
                    return new Selected($i, null, true, $c->channel, true);
                }
            } else {
                $r = $c->channel->trySelectRecv();
                if ($r !== null) {
                    return new Selected($i, $r->value, $r->ok, $c->channel, false);
                }
            }
        }
        if (!$block) {
            return null;
        }

        // Slow path: park on every case and let the first one to complete claim us.
        $sched->checkCancel();
        $me = $sched->current();
        $me->selecting = true;
        $me->selectClaimed = false;
        $me->chanReady = null;
        $me->chanValue = null;
        $me->chanOk = true;
        $me->chanSend = false;
        /** @var Channel[] $parked */
        $parked = [];
        foreach ($norm as $c) {
            if ($c->kind === SelectCase::SEND) {
                $c->channel->registerSelectSend($me, $c->value);
            } else {
                $c->channel->registerSelectRecv($me);
            }
            $parked[] = $c->channel;
        }
        $me->selectChans = $parked;
        if ($deadline !== null) {
            $sched->armTimer($deadline);
        }
        \Fiber::suspend();
        if ($deadline !== null) {
            $sched->disarmTimer();
        }

        $me->selecting = false;
        $me->selectChans = [];
        $fired = $me->chanReady;
        $isSend = $me->chanSend;
        $me->chanReady = null;
        // Deregister from every channel that did NOT win (the winner popped us).
        foreach ($parked as $ch) {
            if ($ch !== $fired) { $ch->removeWaiter($me); }
        }
        // The winner popped us without going through removeWaiter, so its keys are
        // still here. Harmless — every write is gated on `=== $t` — but a long-lived
        // task that selects in a loop would accumulate one entry per channel it ever
        // won on, so the map is emptied with the rest of the select state.
        $me->selectSlots = [];
        if ($fired === null) {
            return null;   // the deadline fired first
        }
        $idx = -1;
        foreach ($norm as $i => $c) {
            $wantSend = $c->kind === SelectCase::SEND;
            if ($c->channel === $fired && $wantSend === $isSend) { $idx = $i; break; }
        }
        return new Selected($idx, $isSend ? null : $me->chanValue, $me->chanOk, $fired, $isSend);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // INTERNAL: the raw fd layer.
    //
    // NOT the API. Ordinary fread/fwrite/stream_socket_accept/fclose already
    // suspend the fiber through the netpoller seam, and they are what PHP code
    // should be written against. These bypass the stream layer entirely — no
    // buffering, no TLS, `$conn->addr` read as a bare fd — and exist only for the
    // syscall-count benchmarks, where skipping stream stdio is worth ~2×. Mixing
    // them with fread/fwrite on the same resource loses whatever the stream layer
    // had buffered.
    // ═══════════════════════════════════════════════════════════════════════

    // recv/send return ssize_t (already the i64 carrier's width); their fd and
    // flags are C `int`. fork/getpid return pid_t, which is `int`, so their
    // result needs the sign extension a bare i64 read would skip. Every one of
    // these binds a symbol `Runtime\Libc` also binds, and the emitter requires
    // all bindings of a C symbol to declare the same signature.
    /**
     * @internal
     */
    #[\Ffi\Library('c'), \Ffi\Symbol('recv')]
    function sys_recv(#[\Ffi\CType('int')] int $fd, \Ffi\Ptr $buf,
                      #[\Ffi\CType('size_t')] int $len,
                      #[\Ffi\CType('int')] int $flags): int {}

    /**
     * @internal
     */
    #[\Ffi\Library('c'), \Ffi\Symbol('send')]
    function sys_send(#[\Ffi\CType('int')] int $fd, string $buf,
                      #[\Ffi\CType('size_t')] int $len,
                      #[\Ffi\CType('int')] int $flags): int {}

    /**
     * @internal
     */
    #[\Ffi\Library('c'), \Ffi\Symbol('fork'), \Ffi\CType('int')]
    function sys_fork(): int {}

    /**
     * @internal
     */
    #[\Ffi\Library('c'), \Ffi\Symbol('getpid'), \Ffi\CType('int')]
    function sys_getpid(): int {}

    /**
     * @internal
     * Connect to $addr (e.g. "tcp://127.0.0.1:8080"), non-blocking.
     */
    function connect(string $addr): \Resource
    {
        $errno = 0;
        $errstr = "";
        $conn = \stream_socket_client($addr, $errno, $errstr);
        if ($conn === false) {
            throw new \RuntimeException("connect failed: " . $errstr);
        }
        \stream_set_blocking($conn, false);
        return $conn;
    }

    /**
     * @internal Accept the next connection, suspending until one arrives.
     *
     * Deliberately UNBOUNDED, unlike read/write below: an idle listener is not a
     * stalled peer. Bounding it would force every `while (true) { accept(); }` loop
     * to tell "no client yet" apart from "listener broken" on the same return.
     */
    function accept(\Resource $server): \Resource
    {
        while (true) {
            $conn = \stream_socket_accept($server, 0);
            if ($conn !== false) {
                \stream_set_blocking($conn, false);
                return $conn;
            }
            Scheduler::instance()->waitReadable($server);
        }
    }

    /**
     * @internal
     * Drop the connection's persistent reactor watcher, then close it.
     */
    function close(\Resource $conn): void
    {
        Scheduler::instance()->closeConn($conn);
        \fclose($conn);
    }

    /**
     * @internal
     * Read up to $length bytes (raw recv), suspending until readable.
     */
    function read(\Resource $conn, int $length): string
    {
        $fd = $conn->addr;
        $sched = Scheduler::instance();
        $buf = $sched->readBuf($length);         // per-task, no per-read calloc/free
        $n = \Async\sys_recv($fd, $buf, $length, 0);
        if ($n > 0) {
            return \str_from_buffer($buf, $n);
        }
        if ($n === 0) {
            return '';                           // clean EOF
        }
        // n < 0 = EWOULDBLOCK. Park, then read ONCE more. With a level-triggered
        // watcher a <= 0 AFTER a readability wake is EOF or a hard error
        // (ECONNRESET) rather than would-block, so we report closed instead of
        // spinning forever on a reset connection (no errno binding to tell apart).
        // The park is BOUNDED (stream_set_timeout's value, else 60 s): raw is not a
        // licence to wedge a fiber on a peer that never answers.
        $rsecs = $conn->rtimeoutMs > 0 ? (float)$conn->rtimeoutMs / 1000.0 : 60.0;
        if ($sched->waitReadableWithin($conn, $rsecs) !== true) {
            $conn->timedOut = true;
            return '';
        }
        $buf = $sched->readBuf($length);
        $n = \Async\sys_recv($fd, $buf, $length, 0);
        if ($n > 0) {
            return \str_from_buffer($buf, $n);
        }
        return '';                               // EOF or error → closed
    }

    /**
     * @internal
     * Write all of $data (raw send), suspending on back-pressure.
     */
    function write(\Resource $conn, string $data): int
    {
        $fd = $conn->addr;
        $len = \strlen($data);
        $total = 0;
        $sched = Scheduler::instance();
        while ($total < $len) {
            $chunk = $total === 0 ? $data : \substr($data, $total);
            $n = \Async\sys_send($fd, $chunk, $len - $total, 0);
            if ($n > 0) {
                $total = $total + $n;
                continue;
            }
            if ($n === 0) {
                break;
            }
            // n < 0 = back-pressure. Wait for writability, retry ONCE; a second
            // <= 0 is a hard error (EPIPE / reset), not would-block. The wait is
            // BOUNDED — a peer that stops reading must end the write short, not
            // park this fiber for the life of the process.
            $wsecs = $conn->wtimeoutMs > 0 ? (float)$conn->wtimeoutMs / 1000.0 : 60.0;
            if ($sched->waitWritableWithin($conn, $wsecs) !== true) {
                $conn->timedOut = true;
                break;
            }
            $n = \Async\sys_send($fd, $chunk, $len - $total, 0);
            if ($n > 0) {
                $total = $total + $n;
            } else {
                break;
            }
        }
        return $total;
    }
}
