<?php

namespace Compile\Native;

/**
 * `NBE_MEM_TRACE=1`: a line on stderr per sub-phase boundary of the native backend (docs/design/native/debugging.md).
 * Wall time, the process's resident size now (`rss`, from ps / `/proc`) and at its peak (`peak`), and on Darwin what
 * malloc holds: `live` bytes in `blocks` blocks, `zone` bytes obtained from the OS for them. live near rss = data
 * that is really referenced; live far under rss = freed memory kept (fragmentation, an arena that never shrinks).
 * Every call site guards with {@see on}, so a build without the knob pays one test per boundary.
 */
final class MemTrace
{
    private static int $state = 0;
    private static int $t0 = 0;

    public static function on(): bool
    {
        if (self::$state === 0) {
            self::$state = \getenv('NBE_MEM_TRACE') === '1' ? 1 : 2;
            self::$t0 = \hrtime(true);
        }
        return self::$state === 1;
    }

    /**
     * `NBE_MEM_REACH=1`: what is reachable from `$root` — objects by class, arrays and their elements, strings and their
     * bytes (an object counted once; an array as often as it is reached). The answer to "which structure holds the live bytes".
     */
    public static function reach(string $label, mixed $root): void
    {
        if (!self::on() || \getenv('NBE_MEM_REACH') !== '1') {
            return;
        }
        /** @var array<int, bool> $seen */
        $seen = [];
        /** @var array<string, int> $cls */
        $cls = [];
        /** @var array<string, int> $props */
        $props = [];
        $arrs = 0;
        $elems = 0;
        $strs = 0;
        $sbytes = 0;
        $stack = [$root];
        while ($stack !== []) {
            $v = \array_pop($stack);
            if (\is_string($v)) {
                $strs++;
                $sbytes += \strlen($v);
            } elseif (\is_array($v)) {
                $arrs++;
                foreach ($v as $e) {
                    $elems++;
                    if (\is_string($e) || \is_array($e) || \is_object($e)) {
                        $stack[] = $e;
                    }
                }
            } elseif (\is_object($v)) {
                $id = \spl_object_id($v);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $c = \get_class($v);
                $cls[$c] = ($cls[$c] ?? 0) + 1;
                foreach (\get_object_vars($v) as $e) {
                    $props[$c] = ($props[$c] ?? 0) + 1;
                    if (\is_string($e) || \is_array($e) || \is_object($e)) {
                        $stack[] = $e;
                    }
                }
            }
        }
        \arsort($cls);
        $top = '';
        $i = 0;
        foreach ($cls as $c => $n) {
            if ($i++ >= 10) {
                break;
            }
            $top .= ' ' . $c . '=' . (string)$n . '(' . (string)(($props[$c] ?? 0) / \max(1, $n)) . 'p)';
        }
        \fwrite(\STDERR, 'reach ' . $label . ' objs=' . (string)\count($seen) . ' arrays=' . (string)$arrs . ' elems=' . (string)$elems . ' strings=' . (string)$strs . '/' . (string)\intdiv($sbytes, 1048576) . 'MB top:' . $top . "\n");
    }

    public static function mark(string $label, string $extra = ''): void
    {
        if (!self::on()) {
            return;
        }
        $rss = 0;
        if (Target::$linux) {
            $s = (string)@\file_get_contents('/proc/self/status');
            $p = \strpos($s, 'RssAnon:');
            $rss = $p === false ? 0 : (int)\trim(\substr($s, $p + 8, 20)) >> 10;
        } else {
            $rss = (int)\trim((string)\shell_exec('ps -o rss= -p ' . (string)\getmypid())) >> 10;
        }
        $live = '';
        if (!Target::$linux) {
            $buf = \Runtime\Libc\calloc(1, 64);
            \Manticore\malloc_zone_statistics(0, $buf);
            $live = ' live=' . (string)(\peek_i64($buf, 8) >> 20) . 'MB blocks=' . (string)(\peek_u32($buf, 0) >> 10) . 'K zone=' . (string)(\peek_i64($buf, 24) >> 20) . 'MB';
            \Runtime\Libc\free($buf);
        }
        \fwrite(\STDERR, 'memtrace pid=' . (string)\getmypid() . ' t=' . (string)\intdiv(\hrtime(true) - self::$t0, 1000000) . 'ms ' . $label
            . ' rss=' . (string)$rss . 'MB peak=' . (string)\intdiv(\memory_get_peak_usage(), 1048576) . 'MB' . $live . ($extra !== '' ? ' ' . $extra : '') . "\n");
        if (\getenv('NBE_MEM_TRACE_STOP') === $label) {
            \Runtime\Libc\sys_exit_raw(0);
        }
    }

    /**
     * What the whole-program tables hold at this point: per kind of function (the generated families of
     * docs/design/native/cells.md first) the count and the ops as lowered, then blocks, parked bytes, scopes, vreg sets,
     * and the biggest bodies. The answer to "what is all this memory / time for".
     * @param LirFunc[] $lirs
     */
    public static function census(string $label, array $lirs): void
    {
        if (!self::on()) {
            return;
        }
        /** @var array<string, int> $n */
        $n = [];
        /** @var array<string, int> $ops */
        $ops = [];
        /** @var array<string, int> $big symbol → ops */
        $big = [];
        $pk = 0;
        $cv = 0;
        $bl = 0;
        $sc = 0;
        $in = 0;
        $fp = 0;
        foreach ($lirs as $lf) {
            $sz = $lf->parked !== null ? Skel::size($lf) : Inline::size($lf);
            $s = $lf->symbol;
            $k = \str_contains($s, '__cellp_') ? 'cellp' : (\str_contains($s, '__ndyn_') ? 'ndyn' : (\str_contains($s, '__closure') ? 'closure'
                : (\str_starts_with($s, 'php_') ? 'user' : 'rt/other')));
            $n[$k] = ($n[$k] ?? 0) + 1;
            $ops[$k] = ($ops[$k] ?? 0) + $sz;
            if ($sz >= 100000) {
                $big[$s] = $sz;
            }
            $bl += Skel::has($lf) ? Skel::blockCount($lf) : \count($lf->blocks);
            $pk += $lf->parked !== null ? \strlen($lf->parked) : 0;
            $sc += \count($lf->scopes);
            $in += \count($lf->inlined);
            $fp += \count($lf->fpr);
            $cv += \count($lf->cellVregs);
        }
        $out = '';
        foreach ($n as $k => $c) {
            $out .= ' ' . $k . '=' . (string)$c . 'fn/' . (string)\intdiv($ops[$k], 1000) . 'Kops';
        }
        \arsort($big);
        self::mark($label, 'census:' . $out . ' blocks=' . (string)\intdiv($bl, 1000) . 'K parked='
            . (string)\intdiv($pk, 1 << 20) . 'MB scopes=' . (string)\intdiv($sc, 1000) . 'K inlined=' . (string)\intdiv($in, 1000) . 'K fpr=' . (string)\intdiv($fp, 1000) . 'K cellVregs=' . (string)\intdiv($cv, 1000) . 'K bodies>=100Kops=' . (string)\count($big));
    }
}
