<?php
// isset() of a property that holds a reference to null answers true on the native backend.
// issue: #1168
// @native
class Q { public ?Q $next = null; }
$q = new Q; $r = &$q->next; echo (int)isset($q->next); $r = new Q; echo (int)isset($q->next); $r = null; echo (int)isset($q->next), "\n";
