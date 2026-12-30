<?php
// forward_static_call() does not forward the called class: `static::` in the callee names the callable's class.
// issue: #1161
class A {
    static function who() { echo static::class, "\n"; }
    static function run() {
        forward_static_call([A::class, 'who']);
        forward_static_call('A::who');
        forward_static_call_array([A::class, 'who'], []);
    }
}
class B extends A {}
B::run();
