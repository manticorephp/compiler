<?php
// json_encode of DateTime / DateTimeImmutable / DateTimeZone / DateInterval: php's public state
$d = new DateTimeImmutable('2020-01-02 03:04:05', new DateTimeZone('UTC'));
echo json_encode($d), "\n";
echo json_encode(['d' => new DateTime('2021-05-06 07:08:09.123456', new DateTimeZone('Europe/Kyiv'))]), "\n";
echo json_encode(new DateTimeZone('UTC')), "\n";
echo json_encode(new DateInterval('P1D')), "\n";
echo json_encode((new DateTime('2020-01-01'))->diff(new DateTime('2020-03-01'))), "\n";
