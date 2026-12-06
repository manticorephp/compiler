<?php

// MANTICORE-ONLY (no php oracle: expected written by hand). Worker recycling:
// workers(2)->maxRequests(5) retires each worker after 5 answers and the
// supervisor starts a fresh one at once, so 60 requests are ALL answered and by
// more than 2 distinct pids. Pids are never printed. Port range 53200-53260 is
// disjoint from every other case (see http_workers.php for why that matters).
$port = 0;
$probe = false;
for ($p = 53200; $p < 53260; $p = $p + 1) {
    $s = @stream_socket_server('tcp://127.0.0.1:' . $p);
    if ($s !== false) { $probe = $s; $port = $p; break; }
}
if ($port === 0) { echo "no free port\n"; return; }
fclose($probe);

$sup = pcntl_fork();
if ($sup === 0) {
    (new \Http\Server('tcp://127.0.0.1:' . $port))
        ->workers(2)
        ->maxRequests(5)
        ->acceptWait(0.02)
        ->serve(function (\Http\Request $req): \Http\Response {
            return (new \Http\Response())->text((string)getmypid());
        });
    exit(0);
}

function get(int $port): string
{
    for ($try = 0; $try < 50; $try = $try + 1) {
        $c = @fsockopen('127.0.0.1', $port);
        if ($c !== false) {
            fwrite($c, "GET / HTTP/1.1\r\nHost: t\r\nConnection: close\r\n\r\n");
            $raw = '';
            while (($chunk = fread($c, 4096)) !== '') { $raw .= $chunk; }
            fclose($c);
            $end = strpos($raw, "\r\n\r\n");
            $body = $end === false ? '' : substr($raw, $end + 4);
            if ($body !== '') { return $body; }
        }
        usleep(100000);
    }
    return '';
}

$total = 60;
$ok = 0;
/** @var array<string, bool> $pids */
$pids = [];
for ($i = 0; $i < $total; $i = $i + 1) {
    $pid = get($port);
    if ($pid !== '') { $ok = $ok + 1; $pids[$pid] = true; }
}
echo 'answered: ', $ok === $total ? 'all' : 'BAD(' . $ok . ')', "\n";
// 60 requests / 5 per life = at least 12 lives over 2 slots; allow slack for uneven accepts.
echo 'recycled: ', count($pids) > 4 ? 'yes' : 'no(' . count($pids) . ')', "\n";

posix_kill($sup, SIGTERM);
$status = 0;
pcntl_waitpid($sup, $status);
echo 'supervisor exit: ', pcntl_wexitstatus($status), "\n";
