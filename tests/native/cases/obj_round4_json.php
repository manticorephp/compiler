<?php
// @nbe-openssl
enum S: string { case A = 'a'; }
enum I: int { case One = 1; }
enum P { case X; }
class H { public S $s = S::A; public I $i = I::One; public ?P $p = null; }
echo json_encode(new H), "\n";
$h = new H; $h->p = P::X;
var_dump(json_encode($h)); echo json_last_error(), " ", json_last_error_msg(), "\n";
var_dump(json_encode($h, JSON_PARTIAL_OUTPUT_ON_ERROR));
var_dump(json_encode([P::X, S::A]));
try { json_encode(P::X, JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getMessage(), " ", $e->getCode(), "\n"; }
$d = new DateTimeImmutable('2020-01-02 03:04:05', new DateTimeZone('UTC'));
echo json_encode($d), "\n";
echo json_encode(['d' => new DateTime('2021-05-06 07:08:09.123456', new DateTimeZone('Europe/Kyiv'))]), "\n";
echo json_encode(new DateTimeZone('UTC')), "\n";
echo json_encode(new DateInterval('P1D')), "\n";
class W { public $when; function __construct() { $this->when = new DateTimeImmutable('2000-01-01', new DateTimeZone('UTC')); } }
echo json_encode(new W, JSON_PRETTY_PRINT), "\n";
