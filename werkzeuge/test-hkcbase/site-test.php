<?php
// Tests des Gutschein-Plugins gegen eine HKCBase (lokal oder live, nur lesend).
$_SERVER['HTTP_HOST'] = '127.0.0.1:8898'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
$mode = $argv[2] ?? 'members';
$fail = 0;
function ok($cond, $text) { global $fail; echo ($cond ? '  ok   ' : '  FAIL ') . $text . "\n"; if (!$cond) { $fail++; } }
global $wpdb; $t = $wpdb->prefix . 'fluentform_coupons';
switch ($mode) {
case 'members':
    $t0 = microtime(true);
    $d = sjn_hb_members();
    if (is_wp_error($d)) { echo 'Fehler: ' . $d->get_error_message() . "\n"; exit(1); }
    $exp = json_decode($argv[3] ?? '{}', true);
    printf("  HKCBase: %d aktiv, %d inaktiv, %d Vorstand, %d Codes (%.1f s)\n", count($d['active']), count($d['inactive']), count($d['board']), count($d['codes']), microtime(true) - $t0);
    if ($exp) {
        ok(count($d['active']) === $exp['active'], 'Anzahl aktive = ' . $exp['active']);
        ok(count($d['inactive']) === $exp['inactive'], 'Anzahl inaktive = ' . $exp['inactive']);
        ok(count($d['board']) === $exp['board'], 'Anzahl Vorstand = ' . $exp['board']);
        ok(count($d['codes']) === $exp['codes'], 'Anzahl Codes = ' . $exp['codes']);
    }
    ok(!array_filter($d['codes'], fn($c) => !preg_match('/^[A-Z0-9]+$/', $c)), 'Codes normalisiert (A-Z0-9)');
    ok(count(array_intersect_key($d['active'], $d['inactive'])) === 0, 'keine Referenz doppelt aktiv/inaktiv');
    ok(!array_diff_key($d['board'], $d['active']), 'Vorstand nur unter Aktiven');
    break;
case 'switch':
    ok(sjn_source() === 'easyverein', 'Standard-Quelle ist EasyVerein');
    ok(!sjn_source_ready('easyverein'), 'EasyVerein hier nicht eingerichtet (kein Token)');
    ok(sjn_source_ready('hkcbase'), 'HKCBase eingerichtet');
    update_option(SJN_SOURCE_OPTION, 'hkcbase');
    ok(sjn_source() === 'hkcbase', 'Umschalten auf HKCBase');
    break;
case 'sync':
    delete_transient(SJN_SYNC_LOCK);
    sjn_sync_board(($argv[3] ?? '') === 'manual');
    $s = get_option(SJN_SYNC_STATUS);
    echo '  Protokoll: ' . ($s['ok'] ? 'OK ' : 'FEHLER ') . $s['message'] . "\n";
    echo '  Einzelheiten: ' . implode(', ', array_slice((array) $s['details'], 0, 8)) . "\n";
    echo '  Coupons: ' . $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status='active'") . ' aktiv, ' . $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE status!='active'") . " inaktiv\n";
    break;
case 'redeem':
    $code = sjn_normalize_code($argv[3]);
    delete_transient(SJN_EV_FRESH_LOCK);
    $r = sjn_create_coupon_from_ev($code);
    ok((bool) $r === (($argv[4] ?? 'yes') === 'yes'), 'Sofort-Anlage für ' . $code . ': ' . ($r ? 'angelegt' : 'nicht angelegt'));
    break;
case 'compare':
    $c = sjn_compare_sources();
    echo '  ' . json_encode($c, JSON_UNESCAPED_UNICODE) . "\n";
    break;
case 'url':
    echo '  ' . sjn_hb_base() . "\n";
    break;
case 'page':
    wp_set_current_user(1);
    require_once ABSPATH . 'wp-admin/includes/template.php'; ob_start(); sjn_settings_page(); $html = ob_get_clean();
    ok(str_contains($html, 'Datenquelle für Mitglieder und Codes'), 'Einstellungsseite zeigt Bereich Datenquelle');
    ok(str_contains($html, 'Aktiv: <strong>' . sjn_source_label()), 'zeigt aktive Quelle ' . sjn_source_label());
    file_put_contents('/tmp/sjn-test/page.html', $html);
    break;
}
exit($fail ? 1 : 0);
