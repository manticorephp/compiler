<?php
// Native: get_class_methods() of an enum lists only the built-in cases/from/tryFrom, not the methods the enum declares.
// issue: #792
// @native
enum Suit { case H; public function color(): string { return 'red'; } }
print_r(get_class_methods(Suit::H));
