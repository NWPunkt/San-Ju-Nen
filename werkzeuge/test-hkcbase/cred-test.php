<?php
// Zugänge über die Einstellungsseite speichern und testen (ohne Konstanten in wp-config.php).
$_SERVER['HTTP_HOST'] = '127.0.0.1:8898'; $_SERVER['REQUEST_URI'] = '/';
define('WP_ADMIN', true);
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
wp_set_current_user(1);
$fail = 0;
function ok($c, $t) { global $fail; echo ($c ? '  ok   ' : '  FAIL ') . $t . "\n"; if (!$c) { $fail++; } }
add_filter('wp_redirect', function ($loc) { throw new Exception($loc); });
function post($action, $data, $nonce) {
    $_POST = $data; $_GET = $data; $_REQUEST = $data + ['_wpnonce' => wp_create_nonce($nonce)];
    try { do_action('admin_post_' . $action); } catch (Exception $e) { return $e->getMessage(); }
}
function notice() { $n = get_transient('hkc_sjn_notice_1'); delete_transient('hkc_sjn_notice_1'); return $n; }
delete_option(SJN_CREDENTIALS); delete_option(SJN_HB_TOKEN_STORE);
ok(!defined('HKC_HKCBASE_URL') && !defined('HKC_HKCBASE_TOKEN'), 'keine Konstanten gesetzt');
ok(!sjn_source_ready('hkcbase'), 'HKCBase ohne Zugänge nicht eingerichtet');
post('sjn_save_credentials', ['hb_url' => 'http://127.0.0.1:8899', 'hb_token' => 'falsch', 'ev_token' => 'x y'], 'sjn_save_credentials');
$n = notice(); ok($n[0] === 'error', 'ungültige Tokens abgelehnt: ' . $n[1]);
ok(sjn_credential('hb_url', 'HKC_HKCBASE_URL') === 'http://127.0.0.1:8899', 'Adresse trotzdem gespeichert');
post('sjn_save_credentials', ['hb_url' => 'http://127.0.0.1:8899', 'hb_token' => 'Bearer ' . $argv[2]], 'sjn_save_credentials');
$n = notice(); ok($n[0] === 'success', 'gültiger HKCBase-Token gespeichert (mit "Bearer " davor)');
ok(sjn_hb_token() === $argv[2], 'Token wird verwendet');
post('sjn_test_source', ['source' => 'hkcbase'], 'sjn_test_source');
$n = notice(); ok($n[0] === 'success', 'Verbindung testen HKCBase: ' . $n[1]);
post('sjn_test_source', ['source' => 'easyverein'], 'sjn_test_source');
$n = notice(); ok($n[0] === 'error', 'Verbindung testen EasyVerein: ' . $n[1]);
ob_start(); sjn_settings_page(); $html = ob_get_clean();
ok(!str_contains($html, $argv[2]), 'Token steht nicht im HTML');
ok(str_contains($html, '••••' . substr($argv[2], -4)), 'nur letzte 4 Zeichen sichtbar');
ok(strpos($html, 'id="sjn-zugaenge"') < strpos($html, 'id="sjn-quelle"'), 'Zugänge vor Datenquelle');
file_put_contents('/tmp/sjn-test/page2.html', $html);
post('sjn_save_credentials', ['hb_url' => 'http://127.0.0.1:8899', 'hb_token' => '', 'hb_delete' => '1'], 'sjn_save_credentials');
ok(sjn_hb_token() === '', 'Token entfernen');
post('sjn_save_credentials', ['hb_url' => 'http://127.0.0.1:8899', 'hb_token' => $argv[2]], 'sjn_save_credentials'); notice();
ok(sjn_hb_token() === $argv[2], 'wieder eingetragen');
exit($fail ? 1 : 0);
