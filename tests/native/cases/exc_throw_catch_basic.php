<?php
try {
    echo "in try\n";
    throw new Exception("m1");
} catch (Exception $e) {
    echo "caught: ", $e->getMessage(), "\n";
}
try {
    echo "no throw\n";
} catch (Exception $e) {
    echo "unreached\n";
}
$e = new RuntimeException("kept");
try {
    throw $e;
} catch (RuntimeException $x) {
    echo $x->getMessage(), " ", $e->getMessage(), "\n";
}
echo "end\n";
