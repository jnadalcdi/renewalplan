<?php
// Standalone test (no GLPI needed): php tests/standalone/area_form_test.php
class CommonDBTM {}
class CommonDropdown extends CommonDBTM {
    public function find($c = [], $o = []) { return $GLOBALS['AREAS']; }
}
function __($s, $d = '') { return $s; }
function _n($a, $b, $n, $d = '') { return $n == 1 ? $a : $b; }
require __DIR__ . '/../../src/AreaTypePeriod.php';
require __DIR__ . '/../../src/Area.php';
use GlpiPlugin\Renewalplan\Area;

$GLOBALS['AREAS'] = [
    ['id' => 1, 'name' => 'Oficina', 'renewal_years' => 6],
    ['id' => 2, 'name' => 'Oficina técnica', 'renewal_years' => 8],
    ['id' => 3, 'name' => 'Producción', 'renewal_years' => 10],
];
$base = ['area_names' => [1 => 'Oficina', 2 => 'Oficina técnica', 3 => 'Producción'], 'area_years' => [1 => '6', 2 => '8', 3 => '10']];
$cases = [
    'no changes'         => [$base, ['rename' => [], 'years' => [], 'delete' => [], 'new' => null]],
    'rename + years'     => [array_replace_recursive($base, ['area_names' => [3 => 'Taller'], 'area_years' => [1 => '5']]),
                             ['rename' => [3 => 'Taller'], 'years' => [1 => 5], 'delete' => [], 'new' => null]],
    'delete + add'       => [$base + ['delete_areas' => ['2', '99'], 'new_area_name' => ' Almacén ', 'new_area_years' => '7'],
                             ['rename' => [], 'years' => [], 'delete' => [2], 'new' => ['name' => 'Almacén', 'years' => 7]]],
    'reuse deleted name' => [$base + ['delete_areas' => ['2'], 'new_area_name' => 'oficina técnica', 'new_area_years' => '9'],
                             ['rename' => [], 'years' => [], 'delete' => [2], 'new' => ['name' => 'oficina técnica', 'years' => 9]]],
    'empty name'         => [array_replace_recursive($base, ['area_names' => [1 => '  ']]), 'string'],
    'duplicate name'     => [array_replace_recursive($base, ['area_names' => [3 => 'OFICINA']]), 'string'],
    'new duplicates'     => [$base + ['new_area_name' => 'Producción', 'new_area_years' => '4'], 'string'],
    'new without years'  => [$base + ['new_area_name' => 'Almacén'], 'string'],
    'years out of range' => [array_replace_recursive($base, ['area_years' => [1 => '0']]), 'string'],
    'forged array name'  => [array_replace_recursive($base, ['area_names' => [1 => ['x']]]), 'string'],
    'deleted area bad'   => [array_replace_recursive($base, ['delete_areas' => ['1'], 'area_years' => [1 => 'zzz']]),
                             ['rename' => [], 'years' => [], 'delete' => [1], 'new' => null]],
];
$f = 0;
foreach ($cases as $name => [$input, $expected]) {
    $r  = Area::validateSetupForm($input);
    $ok = $expected === 'string' ? is_string($r) : $r === $expected;
    $f += !$ok;
    printf("%-4s %-19s %s\n", $ok ? 'OK' : 'FAIL', $name, is_string($r) ? "error: $r" : json_encode($r, JSON_UNESCAPED_UNICODE));
}
// Areas that already share a name (created in Setup > Dropdowns) must not
// block saving other settings, only a rename/new name that collides does.
$GLOBALS['AREAS'][] = ['id' => 4, 'name' => 'oficina', 'renewal_years' => 6];
$dup = ['area_names' => [1 => 'Oficina', 2 => 'Oficina técnica', 3 => 'Producción', 4 => 'oficina'], 'area_years' => [1 => '6', 2 => '8', 3 => '10', 4 => '6']];
foreach (
    [
        'old duplicates kept'  => [$dup, false],
        'rename onto dup'      => [array_replace_recursive($dup, ['area_names' => [3 => 'Oficina']]), true],
        'fix dup by renaming'  => [array_replace_recursive($dup, ['area_names' => [4 => 'Oficina 2']]), false],
    ] as $name => [$input, $expect_error]
) {
    $r  = Area::validateSetupForm($input);
    $ok = is_string($r) === $expect_error;
    $f += !$ok;
    printf("%-4s %-19s %s\n", $ok ? 'OK' : 'FAIL', $name, is_string($r) ? "error: $r" : json_encode($r, JSON_UNESCAPED_UNICODE));
}

echo $f ? "FAILURES $f\n" : "ALL PASS\n";
exit($f ? 1 : 0);
