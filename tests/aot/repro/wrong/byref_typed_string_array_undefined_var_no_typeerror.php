<?php
// An undefined variable passed to a typed by-reference string, float or array parameter raises no TypeError on the LLVM backend
// issue: #988
function h(string &$s): void {}
function g(float &$s): void {}
function a(array &$s): void { $s[] = 1; }
try { h($hs); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
try { g($gs); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
try { a($as); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
