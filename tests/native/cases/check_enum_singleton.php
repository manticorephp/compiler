<?php
// @nbe-check
// Enum case singletons are immortal (MemoryAbi::ENUM_TAG_MAGIC): boxing a typed enum into a cell takes no count,
// dropping the cell releases one. NBE_CHECK must accept the singleton's tag word, and the release slow path must
// put its count back instead of freeing static data (2^30 box/drop cycles would reach it).
enum Suit: int { case H = 1; case S = 2; }

function pick(int $i): Suit { return $i % 2 === 0 ? Suit::H : Suit::S; }

$n = 0;
for ($i = 0; $i < 1000; $i++) {
    $bag = [pick($i), "x", $i];
    if ($bag[0] === Suit::H) { $n++; }
    $m = ["k" => pick($i + 1)];
    $n += $m["k"] === Suit::S ? 1 : 0;
}
echo $n, "\n";
var_dump($bag[0]);
