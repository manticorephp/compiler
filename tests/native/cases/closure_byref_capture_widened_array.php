<?php
class W { public function __construct(public object $l) {} }
class FC { protected iterable $listeners = []; public function __construct(iterable $l) { $this->listeners = $l; } }
class L { public function __construct(public string $n) {} }
class T {
    private ?object $first = null;
    private array $wrapped = [];
    public function go(array $listeners): void {
        foreach ($listeners as $listener) {
            if ($listener instanceof FC) {
                $ctxWrapped = [];
                $ctxFirst = null;
                \Closure::bind(function () use (&$ctxWrapped, &$ctxFirst) {
                    foreach ($this->listeners as $listener) {
                        if ($listener instanceof L) {
                            $ctxFirst ??= $listener;
                        }
                        $ctxWrapped[] = new W($listener);
                    }
                    $this->listeners = $ctxWrapped;
                }, $listener, FC::class)();
                $this->first ??= $ctxFirst;
                $this->wrapped = array_merge($this->wrapped, $ctxWrapped);
            }
        }
        echo count($this->wrapped), ' ', $this->first?->n, "\n";
    }
}
(new T)->go([new FC([new L('a'), new L('b')]), new FC([new L('c')])]);
