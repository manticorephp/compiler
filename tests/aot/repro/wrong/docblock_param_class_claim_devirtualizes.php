<?php
// A docblock-only @param class claim narrower than what a call site passes devirtualizes calls and get_class on the parameter.
// issue: #942
class Resp { public function code(): int { return 200; } }
class IlluminateResp extends Resp {}
class JsonResp extends Resp { public function code(): int { return 201; } }
interface K { /** @return Resp */ public function handle($r); }
class Kernel implements K {
    public function handle($r) { return $r === 'json' ? new JsonResp() : new IlluminateResp(); }
    /** @param IlluminateResp $response */
    public function terminate($request, $response) { echo get_class($response), ' ', $response->code(), "\n"; }
}
function kernel(): K { return new Kernel(); }
$k = kernel();
foreach (['html', 'json'] as $r) { $res = $k->handle($r); $k->terminate($r, $res); }
