<?php
// the value of a method call on a cell receiver whose only candidates return void (an uninstalled package's
// `$this->getExpressionLanguage()->compile(...)` meets ContainerBuilder::compile(): void): null in the consumer's class
class Builder { public array $log = []; public function compile(bool $resolve = false): void { $this->log[] = $resolve; } }
function lang(): mixed { return new Builder; }
function dump(): string { return '<' . lang()->compile(true) . '>'; }
function val(): mixed { return lang()->compile(); }
function obj(): ?Builder { $b = lang()->compile(); return $b; }
var_dump(dump(), val(), obj());
