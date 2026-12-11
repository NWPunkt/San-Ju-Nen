<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1:8899'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
wp_set_current_user(1);
global $wpdb;
function req($m, $p, $body = null, $q = []) {
    global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%hkc_rl_%'");
    $r = new WP_REST_Request($m, '/hkcbase/v1' . $p);
    if ($body !== null) { $r->set_header('Content-Type', 'application/json'); $r->set_body(wp_json_encode($body)); }
    foreach ($q as $k => $v) { $r->set_param($k, $v); }
    $res = rest_do_request($r);
    if ($res->is_error()) { fwrite(STDERR, "$m $p: " . json_encode($res->get_data()) . "\n"); }
    return $res->get_data();
}
function byNumber($n) { foreach (req('GET', '/members', null, ['search' => $n, 'per_page' => 50]) as $m) { if ($m['member_number'] === $n) { return $m; } } die("Mitglied $n fehlt\n"); }
$a = $argv[2]; $n = $argv[3] ?? '';
switch ($a) {
case 'setcode': $m = byNumber($n); req('PUT', '/members/' . $m['id'], ['custom' => ['gutscheincode' => $argv[4]]]); echo "Code $n = {$argv[4]}\n"; break;
case 'leave': $m = byNumber($n); req('PUT', '/members/' . $m['id'], ['leave_date' => '2026-12-01']); echo "Austritt $n\n"; break;
case 'board': $m = byNumber($n); $g = null; foreach (req('GET', '/member-groups')['items'] as $x) { if ($x['name'] === 'Vorstand') { $g = $x['id']; } }
    req('PUT', '/members/' . $m['id'], ['groups' => array_values(array_unique(array_merge($m['groups'], [$g])))]); echo "Vorstand $n\n"; break;
case 'age-token': // Token 16 Tage alt machen
    $n = 0; foreach ($wpdb->get_results("SELECT id, created_at, expires_at FROM {$wpdb->prefix}hkc_api_tokens WHERE revoked_at IS NULL", ARRAY_A) as $r) {
        $sh = fn($d) => $d ? gmdate('Y-m-d H:i:s', strtotime($d . ' UTC') - 16 * 86400) : null;
        $n += $wpdb->update("{$wpdb->prefix}hkc_api_tokens", ['created_at' => $sh($r['created_at']), 'expires_at' => $sh($r['expires_at'])], ['id' => $r['id']]); }
    echo "Token gealtert: $n\n"; break;
case 'tables': print_r($wpdb->get_col("SELECT name FROM sqlite_master WHERE name LIKE '%token%'")); break;
}
