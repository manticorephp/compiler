<?php
// a closure whose only bind site is dead (instanceof an absent package) writes $this->p[k] its lexical class lacks
final class Cache {
    private object $redis;
    public function init(object $redis): void {
        if ($redis instanceof \Predis\ClientInterface && $redis->getOptions()->exceptions) {
            $options = clone $redis->getOptions();
            \Closure::bind(function () { $this->options['exceptions'] = false; }, $options, $options)();
        }
        $this->redis = $redis;
        echo get_class($this->redis), "\n";
    }
}
(new Cache())->init(new ArrayObject());
