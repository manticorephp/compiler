<?php
// The only trace query is `parent::getTraceAsString()`.
class E1 extends Exception { public function lines(): int { return count(explode("\n", parent::getTraceAsString())); } }
function make(): E1 { return new E1('x'); }
function outer(): E1 { return make(); }
echo outer()->lines(), "\n";
