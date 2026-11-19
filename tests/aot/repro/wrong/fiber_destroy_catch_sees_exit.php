<?php
// A suspended fiber destroyed is unwound with a FiberExit that `catch (Throwable)` catches, so code after the catch runs; php's catch never sees it.
// issue: #768
$f = new Fiber(function () {
    try { Fiber::suspend(1); } catch (Throwable $e) { echo "caught ", get_class($e), "\n"; } finally { echo "finally\n"; }
    echo "after\n";
});
$f->start();
unset($f);
echo "end\n";
