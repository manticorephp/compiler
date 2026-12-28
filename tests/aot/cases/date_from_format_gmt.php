<?php
// The offset letters of createFromFormat take a zone name: an HTTP date read with DATE_RFC2822.
foreach ([[\DATE_RFC2822, 'Mon, 28 Dec 2026 17:18:32 GMT'], [\DATE_RFC2822, 'Mon, 28 Dec 2026 17:18:32 +0200'],
    ['Y-m-d H:i:s P', '2026-12-28 17:18:32 utc'], [\DATE_COOKIE, 'Monday, 28-Dec-2026 17:18:32 GMT'],
    ['Y-m-d e', '2026-12-28 UTC'], [\DATE_RFC2822, 'Mon, 28 Dec 2026 17:18:32 GMTX']] as [$f, $v]) {
    $d = \DateTimeImmutable::createFromFormat($f, $v);
    echo $v, ' => ', $d === false ? 'false' : ($f === 'Y-m-d e' ? $d->format('Y-m-d P') : $d->format('U P')), "\n";
}
