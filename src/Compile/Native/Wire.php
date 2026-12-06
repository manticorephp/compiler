<?php

namespace Compile\Native;

/**
 * Messages between `Program::linkParallel` and its forked workers: length-prefixed fields over pipes (raw `read` /
 * `write` / `poll`; the stream layer buffers and may yield to the async engine).
 */
final class Wire
{
    /** @param list<string> $fields */
    public static function pack(array $fields): string
    {
        $out = '';
        foreach ($fields as $f) {
            $out .= (string)\strlen($f) . ':' . $f;
        }
        return $out;
    }

    /** @return list<string> */
    public static function unpack(string $s): array
    {
        /** @var list<string> $out */
        $out = [];
        $len = \strlen($s);
        $p = 0;
        while ($p < $len) {
            $c = \strpos($s, ':', $p);
            if ($c === false) {
                break;
            }
            $n = (int)\substr($s, $p, $c - $p);
            $out[] = \substr($s, $c + 1, $n);
            $p = $c + 1 + $n;
        }
        return $out;
    }

    /** @return list<int> [read fd, write fd], or [] */
    public static function pipe(): array
    {
        $b = \Runtime\Libc\calloc(8, 1);
        $rc = \Runtime\Libc\sys_pipe($b);
        $r = \peek_i32($b, 0);
        $w = \peek_i32($b, 4);
        \Runtime\Libc\free($b);
        return $rc === 0 ? [$r, $w] : [];
    }

    public static function close(int $fd): void
    {
        \Runtime\Libc\sys_close($fd);
    }

    /** One message (a 20-digit length, then the bytes); false when the pipe is gone. */
    public static function send(int $fd, string $msg): bool
    {
        $s = \str_pad((string)\strlen($msg), 20, '0', \STR_PAD_LEFT) . $msg;
        $n = \strlen($s);
        $off = 0;
        $fails = 0;
        while ($off < $n) {
            $k = \Runtime\Libc\write($fd, $off === 0 ? $s : \substr($s, $off), $n - $off);
            if ($k <= 0) {
                // ponytail: an interrupted call (EINTR, a worker's SIGCHLD) is retried blindly a bounded number of times
                if (++$fails > 1000) {
                    return false;
                }
                continue;
            }
            $off += $k;
        }
        return true;
    }

    /** The next message, or null when the other end closed (a worker that died). */
    public static function recv(int $fd): ?string
    {
        $h = self::read($fd, 20);
        if ($h === null) {
            return null;
        }
        return self::read($fd, (int)$h);
    }

    private static function read(int $fd, int $n): ?string
    {
        if ($n === 0) {
            return '';
        }
        $chunk = $n < (1 << 20) ? $n : (1 << 20);
        $buf = \Runtime\Libc\calloc($chunk, 1);
        $out = '';
        $fails = 0;
        while (\strlen($out) < $n) {
            $want = $n - \strlen($out);
            $k = \Runtime\Libc\read($fd, $buf, $want < $chunk ? $want : $chunk);
            if ($k === 0) {
                \Runtime\Libc\free($buf);
                return null;
            }
            if ($k < 0) {
                if (++$fails > 1000) {
                    \Runtime\Libc\free($buf);
                    return null;
                }
                continue;
            }
            $out .= \str_from_buffer($buf, $k);
        }
        \Runtime\Libc\free($buf);
        return $out;
    }

    /**
     * Block until one of `$fds` can be read (or hung up); its position in `$fds`.
     * @param list<int> $fds
     */
    public static function ready(array $fds): int
    {
        $n = \count($fds);
        $pfd = \Runtime\Libc\calloc(8 * $n, 1);
        foreach ($fds as $i => $fd) {
            \poke_i32($pfd, 8 * $i, $fd);
            \poke_i16($pfd, 8 * $i + 4, 1);
        }
        $at = -1;
        for ($tries = 0; $at < 0 && $tries < 100000; $tries++) {
            if (\Runtime\Libc\sys_poll($pfd, $n, -1) <= 0) {
                continue;
            }
            for ($i = 0; $i < $n; $i++) {
                if (\peek_i16($pfd, 8 * $i + 6) !== 0) {
                    $at = $i;
                    break;
                }
            }
        }
        \Runtime\Libc\free($pfd);
        return $at < 0 ? 0 : $at;
    }
}
