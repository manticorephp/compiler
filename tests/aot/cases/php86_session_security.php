<?php

// PHP 8.6 session: secure defaults, strict mode, validateId, lazy_write ->
// updateTimestamp, empty session_encode, NUL bytes, handler deprecations.
ob_start();

class Out
{
    public static string $s = '';
}

function out(string $line): void
{
    Out::$s .= $line . "\n";
}

// php warns where this runtime throws: both end in the catch with one message.
set_error_handler(function (int $n, string $m): bool {
    if ($n === 8192) {
        out("deprecated: " . $m);
    } elseif (!str_starts_with($m, 'Class ')) {
        throw new ErrorException($m);
    }
    return true;
});

function fails(callable $f): void
{
    try {
        $f();
        out("no error");
    } catch (Throwable $e) {
        out($e->getMessage());
    }
}

$dir = sys_get_temp_dir() . "/mc_php86_sess";
if (!is_dir($dir)) {
    mkdir($dir);
}

out(var_export(ini_get('session.use_strict_mode'), true));
out(var_export(ini_get('session.cookie_httponly'), true));
out(var_export(ini_get('session.cookie_samesite'), true));
session_set_cookie_params(10);
$p = session_get_cookie_params();
out($p['lifetime'] . " " . var_export($p['httponly'], true) . " " . var_export($p['secure'], true) . " " . $p['samesite']);
session_set_cookie_params(0, '/x', 'ex.org', true, false);
$p = session_get_cookie_params();
out($p['path'] . " " . $p['domain'] . " " . var_export($p['httponly'], true) . " " . var_export($p['secure'], true) . " " . $p['samesite']);

fails(fn() => session_name("a\0b"));
fails(fn() => session_save_path("a\0b"));
fails(fn() => session_module_name("a\0b"));
fails(fn() => session_create_id("a\0b"));
fails(fn() => session_cache_limiter("a\0b"));
fails(fn() => session_set_cookie_params(1, "a\0b"));
fails(fn() => session_set_cookie_params(1, "/", "a\0b"));
fails(fn() => ini_set('session.cookie_path', "a\0b"));
fails(fn() => ini_set('session.cookie_domain', "a\0b"));
fails(fn() => ini_set('session.cache_limiter', "a\0b"));
out(session_get_cookie_params()['path'] . " " . session_cache_limiter());

ini_set('session.save_path', $dir);
ini_set('session.use_cookies', '0');
ini_set('session.gc_probability', '0');
ini_set('session.cache_limiter', '');

// files store: strict mode replaces an unknown id, keeps a known one
session_id('chosen');
session_start();
$id = session_id();
out(var_export($id === 'chosen', true) . " " . strlen($id));
out(var_export(session_encode(), true));
session_write_close();
$f = $dir . '/sess_' . $id;
out(var_export(file_exists($f), true));
// unchanged: only the timestamp moves
touch($f, 1000);
clearstatcache();
session_start();
out(var_export(session_id() === $id, true));
session_write_close();
clearstatcache();
out(var_export(filemtime($f) > 1000, true));
unlink($f);

if (true) {
    class Plain implements SessionHandlerInterface
    {
        /** @var array<string,string> */
        public array $store = [];
        public function open(string $path, string $name): bool { out("open"); return true; }
        public function close(): bool { out("close"); return true; }
        public function read(string $id): string { out("read"); return $this->store[$id] ?? ''; }
        public function write(string $id, string $data): bool { out("write[$data]"); $this->store[$id] = $data; return true; }
        public function destroy(string $id): bool { return true; }
        public function gc(int $max_lifetime): int { return 0; }
    }

    // validateId/create_sid/updateTimestamp by name, no extra interface
    class Full extends Plain
    {
        public int $made = 0;
        public function create_sid(): string { $this->made++; out("create_sid"); return "sid" . $this->made; }
        public function validateId(string $id): bool { out("validateId $id"); return isset($this->store[$id]); }
        public function updateTimestamp(string $id, string $data): bool { out("updateTimestamp[$data]"); $this->store[$id] = $data; return true; }
    }
}

out("-- callables");
session_set_save_handler(
    fn() => true,
    fn() => true,
    fn($i) => '',
    function ($i, $d) { out("write[$d]"); return true; },
    fn($i) => true,
    fn($m) => 0,
);
session_id('cb1');
session_start();
out(session_id());
session_write_close();

out("-- plain");
session_set_save_handler(new Plain(), false);
session_id('kept');
session_start();
out(session_id());
session_write_close();
session_start();
session_write_close();

out("-- full");
session_set_save_handler(new Full(), false);
session_id('zzz');
session_start();
out(session_id());
session_write_close();
session_start();
session_write_close();
session_start();
$_SESSION['a'] = 1;
session_write_close();
session_start();
session_write_close();

out("-- SessionHandler");
if (true) {
    class Def extends SessionHandler
    {
    }
}
$h = new Def();
session_set_save_handler($h, false);
session_id('sh');
session_start();
$id = session_id();
out(var_export($id === 'sh', true));
$_SESSION['v'] = 1;
session_write_close();
fails(fn() => $h->validateId($id));
session_start();
out(var_export(session_id() === $id, true));
out(var_export($h->validateId($id), true));
out(var_export($h->validateId('nope'), true));
out(var_export($h->validateId('a/b'), true));
session_destroy();

foreach (glob($dir . "/sess_*") as $left) {
    unlink($left);
}
rmdir($dir);
restore_error_handler();
ob_end_clean();
echo Out::$s;
