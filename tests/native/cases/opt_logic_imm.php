<?php
function a0(int $v): int { return $v & 1; }
function o0(int $v): int { return $v | 1; }
function x0(int $v): int { return $v ^ 1; }
function c0(int $v): int { return 1 & $v; }
function a1(int $v): int { return $v & 2; }
function o1(int $v): int { return $v | 2; }
function x1(int $v): int { return $v ^ 2; }
function c1(int $v): int { return 2 & $v; }
function a2(int $v): int { return $v & 3; }
function o2(int $v): int { return $v | 3; }
function x2(int $v): int { return $v ^ 3; }
function c2(int $v): int { return 3 & $v; }
function a3(int $v): int { return $v & 7; }
function o3(int $v): int { return $v | 7; }
function x3(int $v): int { return $v ^ 7; }
function c3(int $v): int { return 7 & $v; }
function a4(int $v): int { return $v & 255; }
function o4(int $v): int { return $v | 255; }
function x4(int $v): int { return $v ^ 255; }
function c4(int $v): int { return 255 & $v; }
function a5(int $v): int { return $v & 256; }
function o5(int $v): int { return $v | 256; }
function x5(int $v): int { return $v ^ 256; }
function c5(int $v): int { return 256 & $v; }
function a6(int $v): int { return $v & 65280; }
function o6(int $v): int { return $v | 65280; }
function x6(int $v): int { return $v ^ 65280; }
function c6(int $v): int { return 65280 & $v; }
function a7(int $v): int { return $v & 61680; }
function o7(int $v): int { return $v | 61680; }
function x7(int $v): int { return $v ^ 61680; }
function c7(int $v): int { return 61680 & $v; }
function a8(int $v): int { return $v & 9223372036854775807; }
function o8(int $v): int { return $v | 9223372036854775807; }
function x8(int $v): int { return $v ^ 9223372036854775807; }
function c8(int $v): int { return 9223372036854775807 & $v; }
function a9(int $v): int { return $v & -2; }
function o9(int $v): int { return $v | -2; }
function x9(int $v): int { return $v ^ -2; }
function c9(int $v): int { return -2 & $v; }
function a10(int $v): int { return $v & -256; }
function o10(int $v): int { return $v | -256; }
function x10(int $v): int { return $v ^ -256; }
function c10(int $v): int { return -256 & $v; }
function a11(int $v): int { return $v & -4096; }
function o11(int $v): int { return $v | -4096; }
function x11(int $v): int { return $v ^ -4096; }
function c11(int $v): int { return -4096 & $v; }
function a12(int $v): int { return $v & -9223372036854775807; }
function o12(int $v): int { return $v | -9223372036854775807; }
function x12(int $v): int { return $v ^ -9223372036854775807; }
function c12(int $v): int { return -9223372036854775807 & $v; }
function a13(int $v): int { return $v & (-9223372036854775807 - 1); }
function o13(int $v): int { return $v | (-9223372036854775807 - 1); }
function x13(int $v): int { return $v ^ (-9223372036854775807 - 1); }
function c13(int $v): int { return (-9223372036854775807 - 1) & $v; }
function a14(int $v): int { return $v & 6148914691236517205; }
function o14(int $v): int { return $v | 6148914691236517205; }
function x14(int $v): int { return $v ^ 6148914691236517205; }
function c14(int $v): int { return 6148914691236517205 & $v; }
function a15(int $v): int { return $v & 1085102592571150095; }
function o15(int $v): int { return $v | 1085102592571150095; }
function x15(int $v): int { return $v ^ 1085102592571150095; }
function c15(int $v): int { return 1085102592571150095 & $v; }
function a16(int $v): int { return $v & 4294967295; }
function o16(int $v): int { return $v | 4294967295; }
function x16(int $v): int { return $v ^ 4294967295; }
function c16(int $v): int { return 4294967295 & $v; }
function a17(int $v): int { return $v & 4294901760; }
function o17(int $v): int { return $v | 4294901760; }
function x17(int $v): int { return $v ^ 4294901760; }
function c17(int $v): int { return 4294901760 & $v; }
function a18(int $v): int { return $v & 4611686018427387904; }
function o18(int $v): int { return $v | 4611686018427387904; }
function x18(int $v): int { return $v ^ 4611686018427387904; }
function c18(int $v): int { return 4611686018427387904 & $v; }
function a19(int $v): int { return $v & 4611686018427387905; }
function o19(int $v): int { return $v | 4611686018427387905; }
function x19(int $v): int { return $v ^ 4611686018427387905; }
function c19(int $v): int { return 4611686018427387905 & $v; }
function a20(int $v): int { return $v & 0; }
function o20(int $v): int { return $v | 0; }
function x20(int $v): int { return $v ^ 0; }
function c20(int $v): int { return 0 & $v; }
function a21(int $v): int { return $v & -1; }
function o21(int $v): int { return $v | -1; }
function x21(int $v): int { return $v ^ -1; }
function c21(int $v): int { return -1 & $v; }
function a22(int $v): int { return $v & 12345; }
function o22(int $v): int { return $v | 12345; }
function x22(int $v): int { return $v ^ 12345; }
function c22(int $v): int { return 12345 & $v; }
function a23(int $v): int { return $v & -12345; }
function o23(int $v): int { return $v | -12345; }
function x23(int $v): int { return $v ^ -12345; }
function c23(int $v): int { return -12345 & $v; }
function a24(int $v): int { return $v & 4611686018427387902; }
function o24(int $v): int { return $v | 4611686018427387902; }
function x24(int $v): int { return $v ^ 4611686018427387902; }
function c24(int $v): int { return 4611686018427387902 & $v; }
function run(int $v): void {
  echo a0($v), ' ', o0($v), ' ', x0($v), ' ', c0($v), "\n";
  echo a1($v), ' ', o1($v), ' ', x1($v), ' ', c1($v), "\n";
  echo a2($v), ' ', o2($v), ' ', x2($v), ' ', c2($v), "\n";
  echo a3($v), ' ', o3($v), ' ', x3($v), ' ', c3($v), "\n";
  echo a4($v), ' ', o4($v), ' ', x4($v), ' ', c4($v), "\n";
  echo a5($v), ' ', o5($v), ' ', x5($v), ' ', c5($v), "\n";
  echo a6($v), ' ', o6($v), ' ', x6($v), ' ', c6($v), "\n";
  echo a7($v), ' ', o7($v), ' ', x7($v), ' ', c7($v), "\n";
  echo a8($v), ' ', o8($v), ' ', x8($v), ' ', c8($v), "\n";
  echo a9($v), ' ', o9($v), ' ', x9($v), ' ', c9($v), "\n";
  echo a10($v), ' ', o10($v), ' ', x10($v), ' ', c10($v), "\n";
  echo a11($v), ' ', o11($v), ' ', x11($v), ' ', c11($v), "\n";
  echo a12($v), ' ', o12($v), ' ', x12($v), ' ', c12($v), "\n";
  echo a13($v), ' ', o13($v), ' ', x13($v), ' ', c13($v), "\n";
  echo a14($v), ' ', o14($v), ' ', x14($v), ' ', c14($v), "\n";
  echo a15($v), ' ', o15($v), ' ', x15($v), ' ', c15($v), "\n";
  echo a16($v), ' ', o16($v), ' ', x16($v), ' ', c16($v), "\n";
  echo a17($v), ' ', o17($v), ' ', x17($v), ' ', c17($v), "\n";
  echo a18($v), ' ', o18($v), ' ', x18($v), ' ', c18($v), "\n";
  echo a19($v), ' ', o19($v), ' ', x19($v), ' ', c19($v), "\n";
  echo a20($v), ' ', o20($v), ' ', x20($v), ' ', c20($v), "\n";
  echo a21($v), ' ', o21($v), ' ', x21($v), ' ', c21($v), "\n";
  echo a22($v), ' ', o22($v), ' ', x22($v), ' ', c22($v), "\n";
  echo a23($v), ' ', o23($v), ' ', x23($v), ' ', c23($v), "\n";
  echo a24($v), ' ', o24($v), ' ', x24($v), ' ', c24($v), "\n";
}
run(0);
run(1);
run(-1);
run(2);
run(255);
run(256);
run(-256);
run(81985529216486895);
run(-81985529216486895);
run(9223372036854775807);
run((-9223372036854775807 - 1));
run(-9223372036854775807);
run(6148914691236517205);
run(-7);
run(1000003);
