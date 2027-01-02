<?php
// forward_static_call() does not forward the called class: `static::` in the callee names the callable's class.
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
class P { static function hi(string $x = '-') { echo static::class, ':P', $x, "\n"; } }
class Q extends P {
    static function hi(string $x = '-') { echo "Q\n"; }
    static function go() {
        forward_static_call([parent::class, 'hi'], '1');
        forward_static_call('P::hi', '2');
        forward_static_call_array([P::class, 'hi'], ['3']);
        forward_static_call(['P', 'hi']);
    }
}
class R extends Q {}
Q::go();
R::go();
