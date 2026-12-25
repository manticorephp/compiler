<?php
$ctx = new Io\Poll\Context();
$p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$ctx->add(new StreamPollHandle($p[0]), [Io\Poll\Event::Read]);
echo count($ctx->wait(Time\Duration::fromMilliseconds(1))), "\n";
fwrite($p[1], "x");
echo count($ctx->wait(Time\Duration::fromSeconds(0), 1)), "\n";
echo count($ctx->wait(Time\Duration::fromSeconds(5))), "\n";
echo count($ctx->wait()), "\n";
foreach ([
    fn() => $ctx->wait(Time\Duration::fromSeconds(1)->negate()),
    fn() => $ctx->wait(Time\Duration::fromSeconds(0), 0),
    fn() => $ctx->wait(maxEvents: -1),
] as $f) {
    try { $f(); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
}
