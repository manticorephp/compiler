<?php
// a closure rebound to another class's object writes an element of a property its lexical class lacks
final class Opts { public array $options = ['exceptions' => true, 'x' => 1]; }
final class Adapter {
    public function init(object $o): object {
        if ($o instanceof Opts) {
            $c = clone $o;
            \Closure::bind(function () { $this->options['exceptions'] = false; }, $c, $c)();
            return $c;
        }
        return $o;
    }
}
$r = (new Adapter())->init(new Opts());
var_dump($r->options);
