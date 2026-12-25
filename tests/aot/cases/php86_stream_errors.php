<?php
set_error_handler(function (int $n, string $m) { echo "  warning: $m\n"; return true; });

function ctx(array $stream) { return stream_context_create(['stream' => $stream]); }
function show(string $label, array $errors): void
{
    echo "  $label n=", count($errors), "\n";
    foreach ($errors as $e) {
        echo "    ", $e->code->name, " | ", $e->wrapperName, " | ", $e->severity, " | ", var_export($e->terminating, true), " | ", $e->message, "\n";
    }
}

var_dump(stream_last_errors());

foreach ([StreamErrorMode::Error, StreamErrorMode::Exception, StreamErrorMode::Silent] as $mode) {
    foreach (StreamErrorStore::cases() as $store) {
        echo $mode->name, " ", $store->name, "\n";
        try {
            var_dump(fopen('/nonexistent/x', 'r', false, ctx(['error_mode' => $mode, 'error_store' => $store])));
        } catch (StreamException $e) {
            echo "  ", get_class($e), ": ", $e->getMessage(), " (", $e->getCode(), ") ", count($e->getErrors()), "\n";
        }
        show('last', stream_last_errors());
        stream_clear_errors();
    }
}

echo "handler\n";
$cb = function (array $errors) { show('cb', $errors); };
var_dump(fopen('/nonexistent/x', 'r', false, ctx(['error_handler' => $cb])));
var_dump(fopen('/nonexistent/x', 'r', false, ctx(['error_handler' => $cb, 'error_mode' => StreamErrorMode::Silent])));
try {
    fopen('/nonexistent/x', 'r', false, ctx(['error_handler' => $cb, 'error_mode' => StreamErrorMode::Exception]));
} catch (StreamException $e) {
    echo "  caught\n";
}

echo "kept until the next failure\n";
$silent = ctx(['error_mode' => StreamErrorMode::Silent]);
fopen('/nonexistent/x', 'r', false, $silent);
fopen(__FILE__, 'r');
show('last', stream_last_errors());
fopen(__FILE__, 'x', false, $silent);
show('last', stream_last_errors());
stream_clear_errors();

$ops = [
    'fopen php' => fn($c) => fopen('php://bogus', 'r', false, $c),
    'file_get_contents' => fn($c) => file_get_contents('/nonexistent/x', false, $c),
    'file_put_contents' => fn($c) => file_put_contents('/nonexistent/x', 'a', 0, $c),
    'file' => fn($c) => file('/nonexistent/x', 0, $c),
    'readfile' => fn($c) => readfile('/nonexistent/x', false, $c),
    'copy' => fn($c) => copy('/nonexistent/x', '/nonexistent/y', $c),
    'opendir' => fn($c) => opendir('/nonexistent/x', $c),
    'unlink' => fn($c) => unlink('/nonexistent/x', $c),
    'mkdir' => fn($c) => mkdir('/nonexistent/x/y', 0777, false, $c),
    'mkdir exists' => fn($c) => mkdir(__DIR__, 0777, false, $c),
    'rmdir' => fn($c) => rmdir('/nonexistent/x', $c),
    'rename' => fn($c) => rename('/nonexistent/x', '/nonexistent/y', $c),
];
foreach ($ops as $name => $op) {
    echo $name, "\n";
    var_dump($op(ctx(['error_store' => StreamErrorStore::All])));
    show('last', stream_last_errors());
    stream_clear_errors();
    try {
        $op(ctx(['error_mode' => StreamErrorMode::Exception]));
    } catch (StreamException $e) {
        echo "  ", $e->getMessage(), " (", $e->getCode(), ")\n";
    }
}

echo "bad options\n";
foreach ([['error_mode' => 'bogus'], ['error_store' => 1], ['error_handler' => 'nope']] as $bad) {
    try {
        fopen('/nonexistent/x', 'r', false, ctx($bad));
    } catch (TypeError $e) {
        echo "  ", $e->getMessage(), "\n";
    }
}

$c = ctx(['error_mode' => StreamErrorMode::Silent]);
var_dump(stream_context_get_options($c));
stream_context_set_option($c, 'stream', 'error_store', StreamErrorStore::None);
fopen('/nonexistent/x', 'r', false, $c);
show('last', stream_last_errors());

$e = new StreamException("a", 3);
var_dump($e->getErrors(), $e->getMessage(), $e->getCode(), $e instanceof Exception);
var_dump(count(StreamErrorCode::cases()), StreamErrorCode::None, StreamErrorCode::UserspaceCallFailed);

echo "context parameters\n";
$c = stream_context_create();
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0, $c);
fwrite($pair[0], "hello world");
$r = [$pair[1]]; $w = null; $x = null;
var_dump(stream_select($r, $w, $x, 1, 0, $c));
var_dump(stream_is_local(__FILE__, $c), stream_is_local('http://example.com/', $c));
$src = fopen('php://memory', 'w+');
fwrite($src, "0123456789");
rewind($src);
$dst = fopen('php://memory', 'w+');
var_dump(stream_copy_to_stream($src, $dst, 3, 2, $c), stream_copy_to_stream($src, $dst, null, 0, $c));
rewind($dst);
var_dump(stream_get_contents($dst));
