<?php

// the oracle: the same sources under php (`php php.php > expected.out`)
foreach (['base/Base.php', 'top/Top.php', 'app/main.php'] as $f) {
    require __DIR__ . '/' . $f;
}
