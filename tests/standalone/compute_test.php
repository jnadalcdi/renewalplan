<?php
// Standalone test (no GLPI needed): php tests/standalone/compute_test.php. Assumes "today" = 2026-12-09.
class CommonGLPI {} class Session { static function haveRight($a,$b){return true;} }
function __($s, $d = '') { return $s; }
function _n($a, $b, $n, $d = '') { return $n == 1 ? $a : $b; }
require __DIR__ . '/../../src/Renewal.php';
use GlpiPlugin\Renewalplan\Renewal as R;

$today = new DateTimeImmutable('2026-12-09');
$cases = [
  // buy_date, years, warn, expected status, expected expiry
  ['2020-12-09', 6, 12, 'ok?', null],
  ['2020-12-08', 6, 12, 'expired', '2026-12-08'],
  ['2020-12-09', 6, 12, 'soon', '2026-12-09'],     // expires today -> not expired yet
  ['2021-12-09', 6, 12, 'soon', '2027-12-09'],     // exactly 12 months -> soon
  ['2021-12-10', 6, 12, 'ok', '2027-12-10'],
  ['2018-01-15', 8, 12, 'expired', '2026-01-15'],
  ['2019-03-20', 8, 12, 'soon', '2027-03-20'],
  ['2016-06-01', 10, 12, 'expired', '2026-06-01'],
  ['2020-02-29', 6, 12, 'expired', '2026-02-28'],  // leap day
  [null, 6, 12, 'nodata', null],
  ['2020-01-01', null, 12, 'nodata', null],
  ['garbage', 6, 12, 'nodata', null],
];
$fail = 0;
foreach ($cases as [$buy, $y, $w, $st, $exp]) {
  $r = R::compute($buy, $y, $today, $w);
  if ($st === 'ok?') { $st = $r['status']; }
  $ok = $r['status'] === $st && ($exp === null || $r['expiry'] === $exp);
  if (!$ok) $fail++;
  printf("%-4s buy=%-10s y=%-4s -> %-8s %-10s %4s m | %s\n", $ok?'OK':'FAIL', $buy ?? 'null', $y ?? 'null', $r['status'], $r['expiry'] ?? '-', $r['months_left'] ?? '-', R::formatRemaining($r['months_left'], $r['status']));
}
foreach (['=SUM(A1)', '+1', '-2', '@x', 'PC-01', ''] as $c) echo json_encode(R::csvCell($c)), ' ';
echo "\n", $fail ? "FAILURES: $fail\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
