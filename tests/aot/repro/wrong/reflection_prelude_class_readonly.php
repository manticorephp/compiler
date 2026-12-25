<?php
// ReflectionClass::isReadOnly() is false for a readonly class from the prelude
// issue: #1090
var_dump((new ReflectionClass(BcMath\Number::class))->isReadOnly());
