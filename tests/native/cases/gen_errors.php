<?php
// php's Exceptions and Errors of the Generator protocol: rewind after the first yield, traversing a closed
// generator, getReturn before the end, resuming a running generator, throw() into a finished generator.
function g1() { $x = yield 1; echo "x=", var_export($x, true), "\n"; yield 2; return 3; }
function report(Throwable $e): void { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$g = g1();
try { $g->getReturn(); } catch (Exception $e) { report($e); }
$g->rewind();
$g->rewind();
echo "rewind at the first yield is fine\n";
$g->next();
try { $g->rewind(); } catch (Exception $e) { report($e); }
$g->next();
var_dump($g->valid(), $g->current(), $g->key(), $g->getReturn());
try { foreach ($g as $v) {} } catch (Exception $e) { report($e); }
try { $g->throw(new LogicException("into closed")); } catch (LogicException $e) { report($e); }
function self_resume() { $me = yield 1; $me->next(); }
$s = self_resume();
$s->current();
try { $s->send($s); } catch (Error $e) { report($e); }
var_dump($s->valid());
function noyield(bool $b) { echo "body\n"; if ($b) { return 5; } yield 1; }
$n = noyield(true);
echo "made\n";
var_dump($n->getReturn());
$n = noyield(true);
$n->rewind();
var_dump($n->valid());
$n->rewind();
echo "end\n";
