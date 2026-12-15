<?php
function side(): bool { echo "side\n"; return true; }

if (side() && false) { echo "no\n"; }
elseif (fwrite(STDOUT, "again\n") && false) { echo "no\n"; }

function checkConstantRhs(bool $first): void
{
    if ($first) { echo "no\n"; }
    elseif (side() and false) { echo "no\n"; }
    elseif (side() || true) { echo "or branch\n"; }
    elseif (side()) { echo "no\n"; }
}

checkConstantRhs(false);
echo (side() or true) ? "ternary\n" : "no\n";
echo "done\n";
