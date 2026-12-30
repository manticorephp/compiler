<?php
interface I { const K = 5; } class P { const Q=1; } class C extends P implements I {}
function f(string $c) { echo constant($c."::K"), constant($c."::Q"), $c::K,"\n"; }
f("C");
