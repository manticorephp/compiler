<?php
// @nbe-openssl
// ReflectionClass::getEndLine() is undefined (php answers the line of the class's closing brace)
class K
{
    public function one(): int { return 1; }
}
$r = new ReflectionClass('K');
echo $r->getStartLine(), '-', $r->getEndLine(), "\n";
