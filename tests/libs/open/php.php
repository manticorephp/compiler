<?php

// the oracle: the same sources under php (`php php.php > expected.out`)
foreach (['lib/Node.php', 'lib/Bag.php', 'lib/Clo.php', 'lib/Late.php', 'geo/Shape.php', 'app/main.php'] as $f) {
    require __DIR__ . '/' . $f;
}
