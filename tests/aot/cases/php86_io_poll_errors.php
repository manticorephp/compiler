<?php
use Io\Poll\{Context, Event, Backend};

function t(string $label, callable $f): void
{
    try {
        $f();
        echo "$label: ok\n";
    } catch (Throwable $e) {
        echo "$label: ", get_class($e), ": ", $e->getMessage(), "\n";
    }
}

$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$ctx = new Context(Backend::Poll);
$handle = new StreamPollHandle($pair[0]);
$watcher = $ctx->add($handle, [Event::Read]);
t('twice', fn() => $ctx->add($handle, [Event::Read]));
t('no events', fn() => $ctx->add(new StreamPollHandle($pair[1]), []));
t('remove', fn() => $watcher->remove());
t('remove again', fn() => $watcher->remove());
t('modify', fn() => $watcher->modify([Event::Read]));
t('modifyData', fn() => $watcher->modifyData(1));
t('modifyEvents', fn() => $watcher->modifyEvents([Event::Read]));
t('backend', fn() => new Context(Backend::EventPorts));
fclose($pair[1]);
t('closed stream', fn() => new StreamPollHandle($pair[1]));
foreach (['BackendUnavailableException', 'InactiveWatcherException', 'HandleAlreadyWatchedException', 'InvalidHandleException',
    'FailedContextInitializationException', 'FailedHandleAddException', 'FailedPollWaitException'] as $name) {
    $r = new ReflectionClass("Io\\Poll\\$name");
    echo $name, " final=", var_export($r->isFinal(), true), "\n";
}
