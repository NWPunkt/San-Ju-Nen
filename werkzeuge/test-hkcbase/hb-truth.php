<?php
// Erwartete Werte direkt aus der HKCBase-Datenbank (ohne API).
$_SERVER['HTTP_HOST'] = '127.0.0.1:8899'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
wp_set_current_user(1);
$r = \HKCBase\Members\MemberRepository::query(['per_page' => 5000, 'page' => 1]);
$board = null;
foreach (\HKCBase\Members\MemberGroupRepository::all() as $g) { if ($g['name'] === 'Vorstand') { $board = $g['id']; } }
$out = ['active' => 0, 'inactive' => 0, 'board' => 0, 'codes' => 0, 'total' => $r['total']];
foreach ($r['items'] as $m) {
    $act = in_array($m['status'], ['active', 'future'], true);
    $out[$act ? 'active' : 'inactive']++;
    if ($act && in_array($board, $m['groups'], true)) { $out['board']++; }
    $c = ((array) $m['custom'])['gutscheincode'] ?? '';
    if ($c !== '' && $c !== null) { $out['codes']++; }
}
echo json_encode($out);
