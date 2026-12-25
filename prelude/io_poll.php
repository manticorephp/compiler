<?php
// Io\Poll — PHP 8.6 low-level fd-readiness multiplexer (RFC poll_api). Oracle =
// php 8.6. A thin PHP layer (compiled native) over poll(2); kqueue/epoll backends
// slot in later. DEMAND-GATED (Main.php): compiled only when a program mentions
// Io\Poll / StreamPollHandle. Namespaced classes ride braced `namespace {}` blocks
// so they stay isolated inside the global-namespace prelude blob.
//
// Attributes are fully qualified — the prelude is one concatenated blob with no
// place for a `use`.

namespace {
    #[\Ffi\Library('c'), \Ffi\Symbol('poll'), \Ffi\CType('int')]
    // `nfds_t` is not one width: glibc types it `unsigned long`, Darwin types it
    // `unsigned int`. Bind the WIDER one — a callee that reads the narrow half
    // ignores the upper bits, whereas the reverse leaves them dirty on the host
    // that needs them. This is why the CType vocabulary refuses platform
    // typedefs outright: only the binding author can make this call.
    function __mc_iopoll_poll(\Ffi\Ptr $fds, #[\Ffi\CType('ulong')] int $nfds, #[\Ffi\CType('int')] int $timeout): int {}

    // ── epoll (Linux) — bound #[Ffi\Weak]: absent on macOS ⇒ extern_weak (null),
    //    never called off-Linux (Backend::Epoll only reachable when PHP_OS_FAMILY
    //    === 'Linux'). The Darwin link permits the weak-undefined via -Wl,-U.
    #[\Ffi\Library('c'), \Ffi\Symbol('epoll_create1'), \Ffi\Weak]
    function __mc_iopoll_epoll_create1(int $flags): int {}

    #[\Ffi\Library('c'), \Ffi\Symbol('epoll_ctl'), \Ffi\Weak]
    function __mc_iopoll_epoll_ctl(int $epfd, int $op, int $fd, \Ffi\Ptr $ev): int {}

    #[\Ffi\Library('c'), \Ffi\Symbol('epoll_wait'), \Ffi\Weak]
    function __mc_iopoll_epoll_wait(int $epfd, \Ffi\Ptr $events, int $maxevents, int $timeout): int {}

    // ── kqueue (Darwin/BSD) — #[Ffi\Weak] too: absent on Linux (GNU ld binds
    //    weak-undefined to 0; never called off-Darwin).
    #[\Ffi\Library('c'), \Ffi\Symbol('kqueue'), \Ffi\Weak]
    function __mc_iopoll_kqueue(): int {}

    #[\Ffi\Library('c'), \Ffi\Symbol('kevent'), \Ffi\Weak]
    function __mc_iopoll_kevent(int $kq, \Ffi\Ptr $chg, int $nchg, \Ffi\Ptr $evs, int $nevs, \Ffi\Ptr $ts): int {}

    // Portable — closes the epoll/kqueue reactor fd. Bound here (not via the
    // Libc alias) so the symbol resolves cleanly in a demand-gated program.
    #[\Ffi\Library('c'), \Ffi\Symbol('close'), \Ffi\CType('int')]
    function __mc_iopoll_close(#[\Ffi\CType('int')] int $fd): int {}
}

namespace Io {
    class IoException extends \Exception
    {
    }
}

namespace Io\Poll {

    // Marker interface — a pollable resource. Only internal handle types implement it.
    /**
     * A pollable resource that can be added to a {@see Context}.
     *
     * The interface has no methods. Wrap a stream in `StreamPollHandle`, or a bare file descriptor in `FdPollHandle`, and pass the wrapper to {@see Context::add}. Any other implementation is rejected with {@see InvalidHandleException}.
     */
    interface Handle
    {
    }

    // Readiness/interest events. Bit = 1 << (caseIndex) matching php's internal
    // `1 << (caseId-1)`: Read=1 Write=2 Error=4 HangUp=8 ReadHangUp=16 OneShot=32
    // EdgeTriggered=64.
    /**
     * A readiness event a {@see Watcher} asks for or reports.
     *
     * `Read`, `Write`, `Error`, `HangUp` and `ReadHangUp` are readiness conditions. `OneShot` and `EdgeTriggered` are watch modes, requested in `Context::add()` or `Watcher::modify()`.
     */
    enum Event
    {
        /**
         * The handle is readable.
         */
        case Read;
        /**
         * The handle is writable.
         */
        case Write;
        /**
         * An error condition occurred on the handle.
         */
        case Error;
        /**
         * The peer hung up.
         */
        case HangUp;
        /**
         * The peer closed its writing side.
         */
        case ReadHangUp;
        /**
         * Watch mode: report the handle once.
         */
        case OneShot;
        /**
         * Watch mode: report changes of readiness instead of the level. Needs a backend whose `supportsEdgeTriggering()` is true.
         */
        case EdgeTriggered;
    }

    /**
     * An I/O readiness mechanism for a {@see Context}.
     *
     * `Auto` chooses the platform's reactor: epoll on Linux, kqueue on Darwin and BSD. `Poll` (poll(2)) is available everywhere. `EventPorts` and `WSAPoll` are never available in this implementation.
     */
    enum Backend
    {
        /**
         * Pick the best backend for the platform.
         */
        case Auto;
        /**
         * poll(2); level-triggered only, always available.
         */
        case Poll;
        /**
         * Linux epoll; available on Linux only.
         */
        case Epoll;
        /**
         * kqueue; available on Darwin and BSD.
         */
        case Kqueue;
        /**
         * Solaris event ports; not supported.
         */
        case EventPorts;
        /**
         * Windows WSAPoll; not supported.
         */
        case WSAPoll;

        /**
         * Whether this backend can be used on the current platform.
         *
         * @return bool  true if a {@see Context} can be created with it
         */
        public function isAvailable(): bool
        {
            if ($this === Backend::Poll || $this === Backend::Auto) { return true; }
            if ($this === Backend::Epoll) { return PHP_OS_FAMILY === 'Linux'; }
            if ($this === Backend::Kqueue) {
                return PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'BSD';
            }
            return false;   // EventPorts (Solaris) / WSAPoll (Windows): unsupported
        }

        /**
         * Whether the backend supports {@see Event::EdgeTriggered}.
         *
         * @return bool  true for `Epoll` and `Kqueue`, false for `Poll`
         */
        public function supportsEdgeTriggering(): bool
        {
            // poll(2) is level-triggered only; epoll (EPOLLET) and kqueue (EV_CLEAR)
            // support edge-triggering.
            return $this === Backend::Epoll || $this === Backend::Kqueue;
        }

        /**
         * Lists the concrete backends usable on this host.
         *
         * `Poll` is always first; `Auto` is never included.
         *
         * @return Backend[] the concrete (non-Auto) backends available on this host
         */
        public static function getAvailableBackends(): array
        {
            // php iterates {Poll,Epoll,Kqueue,EventPorts,WSAPoll} keeping the
            // available ones — Poll is always first.
            $out = [Backend::Poll];
            if (Backend::Epoll->isAvailable()) { $out[] = Backend::Epoll; }
            if (Backend::Kqueue->isAvailable()) { $out[] = Backend::Kqueue; }
            return $out;
        }
    }

    /** Backend::Auto → the platform reactor (Linux epoll / Darwin kqueue / else poll). */
    function __auto_backend(): Backend
    {
        if (PHP_OS_FAMILY === 'Linux') { return Backend::Epoll; }
        if (PHP_OS_FAMILY === 'Darwin' || PHP_OS_FAMILY === 'BSD') { return Backend::Kqueue; }
        return Backend::Poll;
    }

    /** Internal event bits → epoll interest flags (EPOLLIN=1|EPOLLOUT=4). */
    function __bits_to_epoll(int $bits): int
    {
        $m = 0;
        if (($bits & 1) !== 0) { $m = $m | 1; }             // Read  -> EPOLLIN
        if (($bits & 2) !== 0) { $m = $m | 4; }             // Write -> EPOLLOUT
        if (($bits & 32) !== 0) { $m = $m | 0x40000000; }   // OneShot -> EPOLLONESHOT
        if (($bits & 64) !== 0) { $m = $m | 0x80000000; }   // EdgeTriggered -> EPOLLET
        return $m;
    }

    /** epoll revents → internal event bits. */
    function __epoll_to_bits(int $ev): int
    {
        $m = 0;
        if (($ev & 1) !== 0) { $m = $m | 1; }     // EPOLLIN  -> Read
        if (($ev & 4) !== 0) { $m = $m | 2; }     // EPOLLOUT -> Write
        if (($ev & 8) !== 0) { $m = $m | 4; }     // EPOLLERR -> Error
        if (($ev & 16) !== 0) { $m = $m | 8; }    // EPOLLHUP -> HangUp
        return $m;
    }

    // ── event <-> poll(2) flag conversion ──────────────────────────────────
    // Requestable poll flags: POLLIN=1, POLLPRI=2, POLLOUT=4. Output-only:
    // POLLERR=8, POLLHUP=16, POLLNVAL=32 (always reported, never requested).
    /** @param Event[] $events */
    function __events_to_poll(array $events): int
    {
        $m = 0;
        foreach ($events as $e) {
            if ($e === Event::Read) { $m = $m | 1; }
            elseif ($e === Event::Write) { $m = $m | 4; }
            // Error/HangUp/ReadHangUp are output-only under poll(2) — not requested.
        }
        return $m;
    }

    /** Internal event bitmask for a set of Event cases (php's `1<<(id-1)`). */
    function __events_to_bits(array $events): int
    {
        $m = 0;
        foreach ($events as $e) {
            if ($e === Event::Read) { $m = $m | 1; }
            elseif ($e === Event::Write) { $m = $m | 2; }
            elseif ($e === Event::Error) { $m = $m | 4; }
            elseif ($e === Event::HangUp) { $m = $m | 8; }
            elseif ($e === Event::ReadHangUp) { $m = $m | 16; }
            elseif ($e === Event::OneShot) { $m = $m | 32; }
            elseif ($e === Event::EdgeTriggered) { $m = $m | 64; }
        }
        return $m;
    }

    /** Map poll(2) revents → the internal Event bitmask. */
    function __revents_to_bits(int $revents): int
    {
        $m = 0;
        if (($revents & 1) !== 0) { $m = $m | 1; }    // POLLIN  -> Read
        if (($revents & 4) !== 0) { $m = $m | 2; }    // POLLOUT -> Write
        if (($revents & 8) !== 0) { $m = $m | 4; }    // POLLERR -> Error
        if (($revents & 16) !== 0) { $m = $m | 8; }   // POLLHUP -> HangUp
        return $m;
    }

    /** @return Event[] the Event cases set in an internal bitmask. */
    function __bits_to_events(int $bits): array
    {
        $out = [];
        if (($bits & 1) !== 0) { $out[] = Event::Read; }
        if (($bits & 2) !== 0) { $out[] = Event::Write; }
        if (($bits & 4) !== 0) { $out[] = Event::Error; }
        if (($bits & 8) !== 0) { $out[] = Event::HangUp; }
        if (($bits & 16) !== 0) { $out[] = Event::ReadHangUp; }
        if (($bits & 32) !== 0) { $out[] = Event::OneShot; }
        if (($bits & 64) !== 0) { $out[] = Event::EdgeTriggered; }
        return $out;
    }

    /**
     * A registration of one handle in a {@see Context}.
     *
     * Created by {@see Context::add}. It records which events are watched, which fired in the last `Context::wait()`, and the data attached when it was added. After `remove()` the watcher is inactive and its modifying methods throw {@see InactiveWatcherException}.
     */
    final class Watcher
    {
        private int $bits;         // watched events (internal bitmask)
        private int $triggered = 0;
        private bool $active = true;

        // php exposes a private ctor; ours is created only by Context::add via
        // __create (a plain ctor is the pragmatic userland equivalent).
        /**
         * @internal Watchers are created by {@see Context::add}.
         */
        public function __construct(
            private Handle $handle,
            int $bits,
            private mixed $data,
            private ?Context $context,
        ) {
            $this->bits = $bits;
        }

        /**
         * The watched handle.
         *
         * @return Handle  the handle given to `Context::add()`
         */
        public function getHandle(): Handle { return $this->handle; }
        /**
         * The events this watcher currently asks for.
         *
         * @return Event[]  the watched events
         */
        public function getWatchedEvents(): array { return __bits_to_events($this->bits); }
        /**
         * The events reported for this watcher by the last `Context::wait()`.
         *
         * @return Event[]  the triggered events; empty if it was not ready
         */
        public function getTriggeredEvents(): array { return __bits_to_events($this->triggered); }
        /**
         * The user data attached to this watcher.
         *
         * @return mixed  the `$data` given to `Context::add()` or `modify()`
         */
        public function getData(): mixed { return $this->data; }

        /**
         * Whether the given event was reported by the last `Context::wait()`.
         *
         * @param Event $event  the event to test
         * @return bool  true if it fired
         */
        public function hasTriggered(Event $event): bool
        {
            return ($this->triggered & __events_to_bits([$event])) !== 0;
        }

        /**
         * Whether the watcher is still registered in its context.
         *
         * @return bool  false after `remove()` or `forget()`
         */
        public function isActive(): bool { return $this->active; }

        /**
         * Replace the watched events and the attached data.
         *
         * @param Event[] $events  the new events
         * @param mixed $data  the new user data (null clears it)
         * @throws InactiveWatcherException  if the watcher was removed
         */
        public function modify(array $events, mixed $data = null): void
        {
            $this->requireActive('modify');
            $old = $this->bits;
            $this->bits = __events_to_bits($events);
            $this->data = $data;
            $this->context->__resync($this, $old, $this->bits);
        }

        /**
         * Replace the watched events, keeping the attached data.
         *
         * @param Event[] $events  the new events
         * @throws InactiveWatcherException  if the watcher was removed
         */
        public function modifyEvents(array $events): void
        {
            $this->requireActive('modify');
            $old = $this->bits;
            $this->bits = __events_to_bits($events);
            $this->context->__resync($this, $old, $this->bits);
        }

        /**
         * Replace the attached data, keeping the watched events.
         *
         * @param mixed $data  the new user data
         * @throws InactiveWatcherException  if the watcher was removed
         */
        public function modifyData(mixed $data): void
        {
            $this->requireActive('modify');
            $this->data = $data;
        }

        /**
         * Stop watching the handle and deactivate the watcher.
         *
         * @throws InactiveWatcherException  if the watcher was already removed
         */
        public function remove(): void
        {
            $this->requireActive('remove');
            $this->context->__remove($this);
            $this->active = false;
            $this->context = null;
        }

        /**
         * Deactivate the watcher without unregistering the handle from the kernel.
         *
         * Use it in a forked child for a registration the parent owns: a child shares the parent's epoll instance, where unregistering would stop the parent watching the handle too.
         *
         * @throws InactiveWatcherException  if the watcher was already removed
         */
        // Implementation notes (previous docblock, kept verbatim):
        // Drop this watcher from its context WITHOUT telling the kernel. For a
        // registration another process owns: a fork's child shares the parent's
        // epoll instance, where EPOLL_CTL_DEL would unwatch the fd for both.
        public function forget(): void
        {
            $this->requireActive('remove');
            $this->context->__forget($this);
            $this->active = false;
            $this->context = null;
        }

        // ── internal (Context-facing) ──
        public function __bits(): int { return $this->bits; }
        public function __setTriggered(int $bits): void { $this->triggered = $bits; }

        private function requireActive(string $verb): void
        {
            if (!$this->active) {
                throw new InactiveWatcherException("Cannot " . $verb . " inactive watcher");
            }
        }
    }

    /**
     * A set of watched handles that can be waited on for readiness.
     *
     * Create one with a {@see Backend}, register handles with {@see add}, then call {@see wait} to learn which became ready. A handle can be watched by one watcher per context.
     *
     * ```php
     * $ctx = new Io\Poll\Context(Io\Poll\Backend::Poll);
     * $watcher = $ctx->add(new StreamPollHandle($stream), [Io\Poll\Event::Read]);
     * foreach ($ctx->wait(Time\Duration::fromSeconds(1)) as $ready) {
     *     // $ready->getHandle() is readable
     * }
     * ```
     *
     * @example doc_iopoll_socketpair
     */
    final class Context
    {
        /** @var Watcher[] fd → watcher */
        private array $watchers = [];
        /** @var int[] fd → fd (to rebuild the poll set; keeps insertion set) */
        private array $fds = [];
        private int $pollCursor = 0;
        // epoll/kqueue reactor fd; -1 for the Poll backend (rebuilds pollfd each wait).
        private int $reactorFd = -1;
        // struct epoll_event layout is arch-dependent: aarch64 is naturally
        // aligned (16B, data@8); x86_64 is __attribute__((packed)) (12B, data@4).
        private int $epStride = 16;
        private int $epDataOff = 8;

        /**
         * Create a context.
         *
         * @param Backend $backend  the mechanism to use; `Backend::Auto` picks epoll, kqueue or poll for the platform
         * @throws BackendUnavailableException  if the backend is not available here
         * @throws FailedContextInitializationException  if the kernel object cannot be created
         */
        public function __construct(private Backend $backend = Backend::Auto)
        {
            if ($this->backend === Backend::Auto) {
                $this->backend = __auto_backend();
            }
            if (!$this->backend->isAvailable()) {
                throw new BackendUnavailableException("Backend " . $this->backend->name . " not available");
            }
            if ($this->backend === Backend::Epoll) {
                if (\php_uname('m') === 'x86_64') {
                    $this->epStride = 12;
                    $this->epDataOff = 4;
                }
                $this->reactorFd = \__mc_iopoll_epoll_create1(0);
                if ($this->reactorFd < 0) {
                    throw new FailedContextInitializationException("epoll_create1() failed");
                }
            } elseif ($this->backend === Backend::Kqueue) {
                $this->reactorFd = \__mc_iopoll_kqueue();
                if ($this->reactorFd < 0) {
                    throw new FailedContextInitializationException("kqueue() failed");
                }
            }
        }

        public function __destruct()
        {
            if ($this->reactorFd >= 0) {
                \__mc_iopoll_close($this->reactorFd);
                $this->reactorFd = -1;
            }
        }

        /**
         * The backend in use.
         *
         * @return Backend  the concrete backend; never `Backend::Auto`
         */
        public function getBackend(): Backend { return $this->backend; }

        /**
         * Watch for a signal instead of a file descriptor (kqueue only).
         *
         * The signal must be blocked for the process, as signals handled through `pcntl_signal()` are. When it fires, `wait()` returns and {@see takeSignal} answers true. Backends without this notion return false; on Linux use a `signalfd` descriptor as an ordinary handle.
         *
         * @param int $signo  signal number
         * @return bool  true if the signal is being watched, false if unsupported or registration failed
         */
        // Implementation notes (previous docblock, kept verbatim):
        // Watch for a SIGNAL, not an fd — kqueue's EVFILT_SIGNAL, where the ident
        // is the signal number. Returns false when the backend has no such notion
        // (poll and epoll: Linux answers this with signalfd, which is an ordinary
        // fd and needs nothing here).
        //
        // The signal must be BLOCKED for the process, which is exactly the model
        // the pcntl layer already runs (a C handler cannot be a PHP closure, so a
        // handled signal is blocked and reaped at a dispatch point). EVFILT_SIGNAL
        // reports it without unblocking it.
        public function watchSignal(int $signo): bool
        {
            if ($this->backend !== Backend::Kqueue) { return false; }
            if (isset($this->sigWatched[$signo])) { return true; }
            $buf = \Runtime\Libc\calloc(1, 32);
            $this->__kevPut($buf, 0, $signo, -6, 1);        // EVFILT_SIGNAL, EV_ADD
            $rc = \__mc_iopoll_kevent($this->reactorFd, $buf, 1, \int_to_ptr(0), 0, \int_to_ptr(0));
            \Runtime\Libc\free($buf);
            if ($rc < 0) { return false; }
            $this->sigWatched[$signo] = $signo;
            return true;
        }

        /**
         * Whether a watched signal fired during the last {@see wait}. Clears the flag.
         *
         * @return bool  true if a signal fired since the last call
         */
        public function takeSignal(): bool
        {
            $f = $this->sigFired;
            $this->sigFired = false;
            return $f;
        }

        /** @var array<int,int> signo → signo, for kqueue's EVFILT_SIGNAL */
        private array $sigWatched = [];
        private bool $sigFired = false;

        /**
         * Start watching a handle.
         *
         * @param Handle $handle  a `StreamPollHandle` or `FdPollHandle`
         * @param Event[] $events  the events to watch; must not be empty
         * @param mixed $data  user data returned by `Watcher::getData()`
         * @return Watcher  the new watcher
         * @throws \TypeError  if `$events` is empty
         * @throws HandleAlreadyWatchedException  if this context already watches the handle
         * @throws InvalidHandleException  if the handle type is not supported
         * @throws FailedHandleAddException  if the kernel rejects the registration
         */
        public function add(Handle $handle, array $events, mixed $data = null): Watcher
        {
            if (\count($events) === 0) {
                throw new \TypeError("Io\\Poll\\Context::add(): Argument #2 (\$events) must be array of Event enums");
            }
            $bits = __events_to_bits($events);
            $fd = $this->handleFd($handle);
            if (isset($this->watchers[$fd])) {
                throw new HandleAlreadyWatchedException("Handle already added");
            }
            $w = new Watcher($handle, $bits, $data, $this);
            $this->watchers[$fd] = $w;
            $this->fds[$fd] = $fd;
            if ($this->backend === Backend::Epoll) {
                $this->__epollCtl(1, $fd, $bits);          // EPOLL_CTL_ADD
            } elseif ($this->backend === Backend::Kqueue) {
                $this->__kqueueSet($fd, 0, $bits);
            }
            return $w;
        }

        /**
         * Wait until a watched handle is ready.
         *
         * Returns the watchers whose handles became ready, with their triggered events set. `null` timeout waits without limit, `0` polls and returns at once. A signal interrupting the wait yields an empty array. With nothing watched the call returns an empty array immediately. `$maxEvents` limits the batch the kernel returns (64 by default) on the epoll and kqueue backends. The poll backend returns at most `$maxEvents` watchers and reports the rest on the next call, rotating the scan start so no descriptor is starved.
         *
         * @param \Time\Duration|null $timeout  how long to wait, or null to wait indefinitely
         * @param int|null $maxEvents  maximum number of ready watchers per call
         * @return Watcher[] the watchers whose fds became ready
         * @throws FailedPollWaitException  if the system call fails
         */
        public function wait(?\Time\Duration $timeout = null, ?int $maxEvents = null): array
        {
            if ($timeout !== null && $timeout->negative) {
                throw new \ValueError('Io\Poll\Context::wait(): Argument #1 ($timeout) must not be negative');
            }
            if ($maxEvents !== null && $maxEvents < 1) {
                throw new \ValueError('Io\Poll\Context::wait(): Argument #2 ($maxEvents) must be greater than 0');
            }
            if ($timeout === null) { return $this->__mcWait(null, 0, $maxEvents); }
            return $this->__mcWait($timeout->seconds, \intdiv($timeout->nanoseconds, 1000), $maxEvents);
        }

        /**
         * wait() on raw seconds + microseconds: the async reactor's per-tick path, no Duration allocated.
         *
         * @return Watcher[]
         */
        public function __mcWait(?int $timeoutSeconds, int $timeoutMicroseconds, ?int $maxEvents): array
        {
            // A signal watch is work too: with no fds but a watched signal, an
            // early return here would spin the caller's loop.
            if (\count($this->fds) === 0 && \count($this->sigWatched) === 0) { return []; }
            if ($this->backend === Backend::Epoll) {
                return $this->__waitEpoll($timeoutSeconds, $timeoutMicroseconds, $maxEvents);
            }
            if ($this->backend === Backend::Kqueue) {
                return $this->__waitKqueue($timeoutSeconds, $timeoutMicroseconds, $maxEvents);
            }
            return $this->__waitPoll($timeoutSeconds, $timeoutMicroseconds, $maxEvents);
        }

        // ── Backend::Poll — rebuild a pollfd[] each wait() ──
        private function __waitPoll(?int $timeoutSeconds, int $timeoutMicroseconds, ?int $maxEvents): array
        {
            $n = \count($this->fds);
            $timeout = ($timeoutSeconds === null) ? -1 : ($timeoutSeconds * 1000 + (int)($timeoutMicroseconds / 1000));

            $buf = \Runtime\Libc\calloc($n, 8);   // struct pollfd[n] = {int fd; short events; short revents}
            $i = 0;
            foreach ($this->fds as $fd) {
                $w = $this->watchers[$fd];
                $off = $i * 8;
                \poke_i32($buf, $off, $fd);
                \poke_i16($buf, $off + 4, __poll_req($w->__bits()));
                $i = $i + 1;
            }
            $rc = \__mc_iopoll_poll($buf, $n, $timeout);
            // EINTR (4 on Linux and Darwin): a signal — or a debugger attaching —
            // interrupted the wait. No fd is ready; the caller's loop waits again.
            if ($rc < 0 && \__mc_errno() === 4) { $rc = 0; }
            if ($rc < 0) {
                \Runtime\Libc\free($buf);
                throw new FailedPollWaitException("poll() failed");
            }
            // Level-triggered: a ready watcher left out by the $maxEvents cap is
            // reported again by the next wait(). The scan starts where the last
            // capped batch stopped, so a busy low-numbered fd cannot starve the rest.
            $max = ($maxEvents === null) ? $n : ($maxEvents < 1 ? 1 : $maxEvents);
            $fdList = \array_values($this->fds);
            $result = [];
            $next = 0;
            for ($k = 0; $k < $n; $k = $k + 1) {
                $i = ($this->pollCursor + $k) % $n;
                $w = $this->watchers[$fdList[$i]];
                $revents = \peek_i16($buf, $i * 8 + 6) & 0xFFFF;
                if ($revents !== 0 && \count($result) < $max) {
                    $w->__setTriggered(__revents_to_bits($revents));
                    $result[] = $w;
                    $next = $i + 1;
                } else {
                    $w->__setTriggered(0);
                }
            }
            if ($maxEvents !== null) { $this->pollCursor = $next; }
            \Runtime\Libc\free($buf);
            return $result;
        }

        // ── Backend::Epoll (Linux) ──
        // ⚠ struct epoll_event assumed 16B (events@0 u32, data@8 u64) — the
        // aarch64/naturally-aligned layout. x86_64 packs to 12B (data@4); TODO
        // when an x86_64 leg exists. Docker + host are arm64.
        private function __waitEpoll(?int $timeoutSeconds, int $timeoutMicroseconds, ?int $maxEvents): array
        {
            $n = \count($this->fds);
            $max = ($maxEvents === null) ? 64 : $maxEvents;
            if ($max > $n) { $max = $n; }              // at most n fds can be ready
            $timeout = ($timeoutSeconds === null) ? -1 : ($timeoutSeconds * 1000 + (int)($timeoutMicroseconds / 1000));

            $buf = \Runtime\Libc\calloc($max, $this->epStride);
            $rc = \__mc_iopoll_epoll_wait($this->reactorFd, $buf, $max, $timeout);
            // EINTR (4 on Linux and Darwin): a signal — or a debugger attaching —
            // interrupted the wait. No fd is ready; the caller's loop waits again.
            if ($rc < 0 && \__mc_errno() === 4) { $rc = 0; }
            if ($rc < 0) {
                \Runtime\Libc\free($buf);
                throw new FailedPollWaitException("epoll_wait() failed");
            }
            foreach ($this->fds as $fd) { $this->watchers[$fd]->__setTriggered(0); }
            $result = [];
            $i = 0;
            while ($i < $rc) {
                $off = $i * $this->epStride;
                $evbits = \peek_u32($buf, $off);
                $fd = \peek_i64($buf, $off + $this->epDataOff);
                if (isset($this->watchers[$fd])) {
                    $w = $this->watchers[$fd];
                    $w->__setTriggered(__epoll_to_bits($evbits));
                    $result[] = $w;
                }
                $i = $i + 1;
            }
            \Runtime\Libc\free($buf);
            return $result;
        }

        // ── Backend::Kqueue (Darwin/BSD) — parity-deferred (no macOS 8.6 oracle) ──
        // struct kevent (64-bit): ident@0 u64, filter@8 i16, flags@10 u16,
        // fflags@12 u32, data@16 i64, udata@24 ptr — 32B.
        private function __waitKqueue(?int $timeoutSeconds, int $timeoutMicroseconds, ?int $maxEvents): array
        {
            $n = \count($this->fds);
            $cap = $n * 2;                             // read+write are separate kevents
            $max = ($maxEvents === null) ? 64 : $maxEvents;
            if ($max > $cap) { $max = $cap; }
            if ($max < 1) { $max = 1; }

            $buf = \Runtime\Libc\calloc($max, 32);
            if ($timeoutSeconds === null) {
                $tp = \int_to_ptr(0);                  // NULL timespec = block forever
            } else {
                $tp = \Runtime\Libc\calloc(1, 16);
                \poke_i64($tp, 0, $timeoutSeconds);
                \poke_i64($tp, 8, $timeoutMicroseconds * 1000);
            }
            $rc = \__mc_iopoll_kevent($this->reactorFd, \int_to_ptr(0), 0, $buf, $max, $tp);
            // EINTR (4 on Linux and Darwin): a signal — or a debugger attaching —
            // interrupted the wait. No fd is ready; the caller's loop waits again.
            if ($rc < 0 && \__mc_errno() === 4) { $rc = 0; }
            if ($timeoutSeconds !== null) { \Runtime\Libc\free($tp); }
            if ($rc < 0) {
                \Runtime\Libc\free($buf);
                throw new FailedPollWaitException("kevent() failed");
            }
            foreach ($this->fds as $fd) { $this->watchers[$fd]->__setTriggered(0); }
            // A fd may fire on both filters — accumulate bits per fd.
            $acc = [];
            $i = 0;
            while ($i < $rc) {
                $off = $i * 32;
                $fd = \peek_i64($buf, $off);
                $filter = \peek_i16($buf, $off + 8);
                $flags = \peek_u16($buf, $off + 10);
                if ($filter === -6) {                          // EVFILT_SIGNAL
                    // Not an fd — the ident is the signal number. Flag it and let
                    // the caller reap; a Watcher would have nothing to point at.
                    $this->sigFired = true;
                    $i = $i + 1;
                    continue;
                }
                $b = 0;
                if ($filter === -1) { $b = $b | 1; }          // EVFILT_READ  -> Read
                elseif ($filter === -2) { $b = $b | 2; }      // EVFILT_WRITE -> Write
                if (($flags & 0x8000) !== 0) { $b = $b | 8; } // EV_EOF   -> HangUp
                if (($flags & 0x4000) !== 0) { $b = $b | 4; } // EV_ERROR -> Error
                $acc[$fd] = ($acc[$fd] ?? 0) | $b;
                $i = $i + 1;
            }
            \Runtime\Libc\free($buf);
            $result = [];
            foreach ($acc as $fd => $b) {
                if (isset($this->watchers[$fd])) {
                    $w = $this->watchers[$fd];
                    $w->__setTriggered($b);
                    $result[] = $w;
                }
            }
            return $result;
        }

        // ── internal ──
        public function __remove(Watcher $w): void
        {
            $fd = $this->handleFd($w->getHandle());
            if ($this->backend === Backend::Epoll) {
                $this->__epollCtl(2, $fd, 0);              // EPOLL_CTL_DEL
            } elseif ($this->backend === Backend::Kqueue) {
                $this->__kqueueSet($fd, $w->__bits(), 0);
            }
            unset($this->watchers[$fd]);
            unset($this->fds[$fd]);
        }

        public function __forget(Watcher $w): void
        {
            $fd = $this->handleFd($w->getHandle());
            unset($this->watchers[$fd]);
            unset($this->fds[$fd]);
        }

        // Reactor re-registration after a Watcher::modify(Events).
        public function __resync(Watcher $w, int $oldBits, int $newBits): void
        {
            if ($this->backend === Backend::Epoll) {
                $this->__epollCtl(3, $this->handleFd($w->getHandle()), $newBits);   // EPOLL_CTL_MOD
            } elseif ($this->backend === Backend::Kqueue) {
                $this->__kqueueSet($this->handleFd($w->getHandle()), $oldBits, $newBits);
            }
            // Poll rebuilds the set each wait() — nothing to do.
        }

        private function __epollCtl(int $op, int $fd, int $bits): void
        {
            $ev = \Runtime\Libc\calloc(1, $this->epStride);
            \poke_i32($ev, 0, __bits_to_epoll($bits));
            \poke_i64($ev, $this->epDataOff, $fd);          // data.fd (in the u64 union slot)
            $rc = \__mc_iopoll_epoll_ctl($this->reactorFd, $op, $fd, $ev);
            \Runtime\Libc\free($ev);
            if ($rc < 0) {
                throw new FailedHandleAddException("epoll_ctl() failed");
            }
        }

        // Register/unregister the read/write kqueue filters for a fd's bit delta.
        private function __kqueueSet(int $fd, int $oldBits, int $newBits): void
        {
            $chg = \Runtime\Libc\calloc(2, 32);
            $k = 0;
            // EV_ADD=1, plus EV_CLEAR=0x20 (edge-triggered) / EV_ONESHOT=0x10.
            $addF = 1;
            if (($newBits & 64) !== 0) { $addF = $addF | 0x20; }   // EdgeTriggered -> EV_CLEAR
            if (($newBits & 32) !== 0) { $addF = $addF | 0x10; }   // OneShot -> EV_ONESHOT
            $oldR = ($oldBits & 1) !== 0; $newR = ($newBits & 1) !== 0;
            if ($newR && !$oldR) { $k = $this->__kevPut($chg, $k, $fd, -1, $addF); }   // EVFILT_READ, EV_ADD
            elseif (!$newR && $oldR) { $k = $this->__kevPut($chg, $k, $fd, -1, 2); }   // EV_DELETE
            $oldW = ($oldBits & 2) !== 0; $newW = ($newBits & 2) !== 0;
            if ($newW && !$oldW) { $k = $this->__kevPut($chg, $k, $fd, -2, $addF); }   // EVFILT_WRITE, EV_ADD
            elseif (!$newW && $oldW) { $k = $this->__kevPut($chg, $k, $fd, -2, 2); }
            if ($k > 0) {
                $rc = \__mc_iopoll_kevent($this->reactorFd, $chg, $k, \int_to_ptr(0), 0, \int_to_ptr(0));
                \Runtime\Libc\free($chg);
                if ($rc < 0) {
                    throw new FailedHandleAddException("kevent() register failed");
                }
            } else {
                \Runtime\Libc\free($chg);
            }
        }

        private function __kevPut(\Ffi\Ptr $buf, int $i, int $ident, int $filter, int $flags): int
        {
            $off = $i * 32;
            \poke_i64($buf, $off, $ident);       // ident  @0
            \poke_i16($buf, $off + 8, $filter);  // filter @8  (int16)
            \poke_i16($buf, $off + 10, $flags);  // flags  @10 (uint16)
            \poke_i32($buf, $off + 12, 0);       // fflags @12
            \poke_i64($buf, $off + 16, 0);       // data   @16
            \poke_i64($buf, $off + 24, 0);       // udata  @24
            return $i + 1;
        }

        private function handleFd(Handle $handle): int
        {
            if ($handle instanceof \StreamPollHandle) {
                return $handle->__fd();
            }
            if ($handle instanceof \FdPollHandle) {
                return $handle->__fd();
            }
            throw new InvalidHandleException("Unsupported handle type");
        }
    }

    /** Internal event bits → the requestable poll(2) flags (POLLIN=1|POLLOUT=4). */
    function __poll_req(int $bits): int
    {
        $m = 0;
        if (($bits & 1) !== 0) { $m = $m | 1; }   // Read  -> POLLIN
        if (($bits & 2) !== 0) { $m = $m | 4; }   // Write -> POLLOUT
        return $m;
    }

    /**
     * Base class of all exceptions thrown by `Io\Poll`.
     */
    class PollException extends \Io\IoException
    {
    }

    /**
     * Base class of exceptions for a failed poll operation.
     *
     * The `ERROR_*` constants name error categories.
     */
    abstract class FailedPollOperationException extends PollException
    {
        /**
         * No error.
         */
        public const ERROR_NONE = 0;
        /**
         * A system error.
         */
        public const ERROR_SYSTEM = 1;
        /**
         * Out of memory.
         */
        public const ERROR_NOMEM = 2;
        /**
         * Invalid argument.
         */
        public const ERROR_INVALID = 3;
        /**
         * Already exists.
         */
        public const ERROR_EXISTS = 4;
        /**
         * Not found.
         */
        public const ERROR_NOTFOUND = 5;
        /**
         * Timed out.
         */
        public const ERROR_TIMEOUT = 6;
        /**
         * Interrupted.
         */
        public const ERROR_INTERRUPTED = 7;
        /**
         * Permission denied.
         */
        public const ERROR_PERMISSION = 8;
        /**
         * Too big.
         */
        public const ERROR_TOOBIG = 9;
        /**
         * Try again.
         */
        public const ERROR_AGAIN = 10;
        /**
         * Not supported.
         */
        public const ERROR_NOSUPPORT = 11;
    }

    /**
     * Thrown when the kernel polling object cannot be created.
     */
    class FailedContextInitializationException extends FailedPollOperationException {}
    /**
     * Thrown when registering a handle with the kernel fails.
     */
    class FailedHandleAddException extends FailedPollOperationException {}
    /**
     * Thrown when changing a watcher's registration fails.
     */
    class FailedWatcherModificationException extends FailedPollOperationException {}
    /**
     * Thrown when the wait system call fails.
     */
    class FailedPollWaitException extends FailedPollOperationException {}

    /**
     * Thrown when the requested backend is not available on this platform.
     */
    class BackendUnavailableException extends PollException {}
    /**
     * Thrown when an operation is used on a watcher that was already removed.
     */
    class InactiveWatcherException extends PollException {}
    /**
     * Thrown when a handle is added to a context that already watches it.
     */
    class HandleAlreadyWatchedException extends PollException {}
    /**
     * Thrown when a handle is not a supported type.
     */
    class InvalidHandleException extends PollException {}
}

namespace {
    // A pollable wrapper around a stream resource. Global namespace, per the RFC.
    final class StreamPollHandle implements \Io\Poll\Handle
    {
        public function __construct(private \Resource $stream)
        {
            if ($stream->closed) {
                throw new \TypeError('StreamPollHandle::__construct(): Argument #1 ($stream) must be an open stream resource');
            }
        }

        public function getStream(): \Resource { return $this->stream; }

        public function isValid(): bool { return $this->stream->addr >= 0; }

        // ── internal: the underlying fd ──
        public function __fd(): int { return $this->stream->addr; }
    }

    /**
     * A pollable BARE descriptor, owning nothing.
     *
     * StreamPollHandle keeps the \Resource alive, which is what you want when the
     * watcher outlives the call that made it — but `stream_select()` is handed fds
     * whose resources belong to the caller, and wrapping one of those would either
     * close the caller's fd when the wrapper dies or leave the watcher pointing at
     * a neutered resource. This wrapper has no lifetime of its own: the caller
     * guarantees the fd is open for as long as the watcher is registered.
     */
    final class FdPollHandle implements \Io\Poll\Handle
    {
        public function __construct(private int $fd) {}

        public function isValid(): bool { return $this->fd >= 0; }

        // ── internal: the underlying fd ──
        public function __fd(): int { return $this->fd; }
    }
}
