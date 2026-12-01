<?php
// @allow-undefined-traps
// destructuring the value of a function nothing defines (`[$post, $files] = @request_parse_body()`, php 8.4's) compiles; the
// call is php's run-time Error when it runs
function g(string $m): array {
    if ($m !== 'PUT') { return [['get'], []]; }
    try {
        [$post, $files] = @mc_no_such_parse_body();
    } catch (\RuntimeException) {
        $post = ['p'];
        $files = [];
    }
    return [$post, $files];
}
var_dump(g('GET'));
try { g('PUT'); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
