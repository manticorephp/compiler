<?php
mt_srand(7);
$a = []; $ints = []; $recs = [];
for ($i = 0; $i < 200000; $i++) { $a[] = md5((string)mt_rand()); $ints[] = mt_rand(); $recs[] = ['id'=>$i,'k'=>mt_rand(0,1000),'n'=>"n$i"]; }
$t = hrtime(true); $b = $a; sort($b, SORT_STRING); printf("sort_STRING %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $a; sort($b); printf("sort_default_str %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $a; rsort($b); printf("rsort_str %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $a; usort($b, 'strcmp'); printf("usort_strcmp %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $ints; sort($b); printf("sort_int %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $ints; usort($b, fn($x,$y)=>$x<=>$y); printf("usort_int_closure %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $recs; usort($b, fn($x,$y)=>$x['k']<=>$y['k']); printf("usort_rec %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $a; asort($b); printf("asort_str %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = array_flip($a); ksort($b); printf("ksort_str %d ms\n", (hrtime(true) - $t) / 1e6);
