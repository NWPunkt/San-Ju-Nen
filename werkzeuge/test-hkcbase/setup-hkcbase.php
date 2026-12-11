<?php
// Testdaten in der lokalen HKCBase: Gruppe Vorstand, Feld Gutscheincode, Codes, Token.
$_SERVER['HTTP_HOST'] = '127.0.0.1:8899'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
wp_set_current_user(1);
function req($m, $p, $body = null, $q = []) {
    global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%hkc_rl_%'");
    $r = new WP_REST_Request($m, '/hkcbase/v1' . $p);
    if ($body !== null) { $r->set_header("Content-Type", "application/json"); $r->set_body(wp_json_encode($body)); }
    foreach ($q as $k => $v) { $r->set_param($k, $v); }
    $res = rest_do_request($r);
    if ($res->is_error()) { fwrite(STDERR, "$m $p: " . json_encode($res->get_data()) . "\n"); }
    return $res->get_data();
}
$groups = req('GET', '/member-groups')['items'];
$board = null;
foreach ($groups as $g) { if (strcasecmp($g['name'], 'Vorstand') === 0) { $board = $g['id']; } }
if (!$board) { $board = req('POST', '/member-groups', ['name' => 'Vorstand', 'short' => 'VS', 'fee_interval' => 'none'])['id']; }
$fields = req('GET', '/custom-fields')['items'];
$has = false;
foreach ($fields as $f) { if ($f['label'] === 'Gutscheincode') { $has = true; } }
if (!$has) { req('POST', '/custom-fields', ['label' => 'Gutscheincode', 'field_type' => 'text']); }
$members = req('GET', '/members', null, ['per_page' => 500]);
echo count($members) . " Mitglieder\n";
$i = 0;
foreach ($members as $m) {
    $i++;
    if ($i % 10 === 0) { continue; } // jedes 10. ohne Code
    $code = sprintf('T%03d-%s', $m['id'], strtoupper(substr(md5((string) $m['id']), 0, 4)));
    $body = ['custom' => ['gutscheincode' => strtolower($code)]];
    if ($i <= 3) { $body['groups'] = array_values(array_unique(array_merge($m['groups'], [$board]))); }
    req('PUT', '/members/' . $m['id'], $body);
}
$tok = \HKCBase\Rest\TokenRepository::create(1, 'SJN-Test');
file_put_contents('/tmp/sjn-test/token', $tok['token']);
echo "Vorstand-Gruppe $board, Token gespeichert\n";
