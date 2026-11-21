<?php
// Native: is_subclass_of($obj, 'Iface') answers false for an interface the object's class implements.
// issue: #793
// @native
interface Speaker { public function speak(): string; }
class Animal {}
class Dog extends Animal implements Speaker { public function speak(): string { return 'woof'; } }
var_dump(is_subclass_of(new Dog(), 'Speaker'), is_subclass_of(new Dog(), 'Animal'));
