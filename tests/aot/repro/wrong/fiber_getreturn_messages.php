<?php
// Fiber::getReturn() says "has not returned" for an unstarted fiber and for one that threw, where php names each state.
// issue: #767
$f = new Fiber(function () { return 1; });
try { $f->getReturn(); } catch (FiberError $e) { echo $e->getMessage(), "\n"; }
$g = new Fiber(function () { throw new Exception("boom"); });
try { $g->start(); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
try { $g->getReturn(); } catch (FiberError $e) { echo $e->getMessage(), "\n"; }
