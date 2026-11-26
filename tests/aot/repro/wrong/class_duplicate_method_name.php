<?php
// A class with two methods of the same name passes the front end and fails at clang (invalid redefinition); php: Fatal error: Cannot redeclare A::f().
// issue: #830
class A {
    public function f(): int { return 1; }
    public function f(): int { return 2; }
}
echo (new A())->f(), "\n";
