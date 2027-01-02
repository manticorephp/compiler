<?php
// A class declared in both branches of an if on a namespaced const fails to compile: "declared more than once".
// issue: #1158
namespace N;
const DEBUG = false;
if (DEBUG) { class Q { function f() { echo "a\n"; } } } else { class Q { function f() { echo "b\n"; } } }
(new Q)->f();
