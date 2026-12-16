<?php
// Fiber::getReturn() distinguishes an unstarted fiber from one that threw.
$f = new Fiber(function () { return 1; });
try { $f->getReturn(); } catch (FiberError $e) { echo $e->getMessage(), "\n"; }
$g = new Fiber(function () { throw new Exception("boom"); });
try { $g->start(); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
try { $g->getReturn(); } catch (FiberError $e) { echo $e->getMessage(), "\n"; }
