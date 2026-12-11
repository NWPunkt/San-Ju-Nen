<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1:8898'; $_SERVER['REQUEST_URI'] = '/';
define('WP_ADMIN', true);
require $argv[1] . '/wp-load.php';
wp_set_current_user(1);
add_filter('wp_redirect', function ($loc) { echo "  Weiterleitung: $loc\n  Quelle jetzt: " . sjn_source() . "\n"; throw new Exception('stop'); });
$_POST['source'] = $argv[2]; $_REQUEST['_wpnonce'] = wp_create_nonce('sjn_save_source');
try { do_action('admin_post_sjn_save_source'); } catch (Exception $e) {}
