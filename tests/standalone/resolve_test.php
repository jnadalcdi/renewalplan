<?php
// Standalone test (no GLPI needed): php tests/standalone/resolve_test.php
class CommonDBTM {}
function __($s, $d = '') { return $s; }
function _n($a, $b, $n, $d = '') { return $n == 1 ? $a : $b; }
require __DIR__ . '/../../src/AreaTypePeriod.php';
use GlpiPlugin\Renewalplan\AreaTypePeriod as A;
$ex = [1 => [7 => 5]];          // Office(1) + Laptop(7) = 5
$cases = [
  [6, 1, 7, ['years'=>5,'source'=>'exception']],   // office laptop
  [6, 1, 3, ['years'=>6,'source'=>'area']],        // office tower
  [10, 3, 7, ['years'=>10,'source'=>'area']],      // production laptop (no exception)
  [6, 1, 0, ['years'=>6,'source'=>'area']],        // office, no type
  [null, 0, 7, ['years'=>null,'source'=>'none']],  // no area
];
$f=0; foreach ($cases as [$ay,$a,$t,$exp]) { $r=A::resolve($ay,$a,$t,$ex); $ok=$r===$exp; $f+=!$ok; echo ($ok?'OK  ':'FAIL'), " area=$a type=$t -> ", json_encode($r), "\n"; }
foreach (['', '0', '5', '50', '51', 'x', '-1', [1]] as $v) echo json_encode($v), '=>', json_encode(A::validateYears($v)), '  ';
echo "\n", $f ? "FAILURES $f\n" : "ALL PASS\n";
exit($f ? 1 : 0);
