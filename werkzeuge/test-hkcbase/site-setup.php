<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1:8898'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
global $wpdb; $p = $wpdb->prefix;
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fluentform_forms (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, title varchar(255), has_payment tinyint(1) DEFAULT 0, form_fields longtext, PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fluentform_submissions (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, form_id bigint(20), status varchar(45), payment_method varchar(45), payment_status varchar(45), response longtext, PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}fluentform_coupons (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, title varchar(192), code varchar(192), coupon_type varchar(192) DEFAULT 'percent', amount decimal(10,2), status varchar(192) DEFAULT 'active', stackable varchar(192) DEFAULT 'no', settings longtext, created_by int, min_amount int, max_use int, start_date date, expire_date date, created_at timestamp NULL, updated_at timestamp NULL, PRIMARY KEY (id))");
$wpdb->query("DELETE FROM {$p}fluentform_coupons"); $wpdb->query("DELETE FROM {$p}fluentform_forms");
$wpdb->insert("{$p}fluentform_forms", ['id' => 30, 'title' => 'San-Ju-Nen Anmeldung', 'has_payment' => 1, 'form_fields' => '{"payment_coupon"}']);
$wpdb->insert("{$p}fluentform_forms", ['id' => 17, 'title' => 'Weihnachtsfeier', 'has_payment' => 1, 'form_fields' => '{}']);
// Vorlage-Coupon wie live (altes Format "SJN <Nr>")
$wpdb->insert("{$p}fluentform_coupons", ['title' => 'SJN 9999', 'code' => 'SJNVORLAGE', 'coupon_type' => 'fixed', 'amount' => 10, 'status' => 'active', 'settings' => wp_json_encode(['allowed_form_ids' => ['30'], 'coupon_limit' => 0]), 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
update_option('hkc_sjn_settings', ['event_forms' => [30, 17], 'member_forms' => [30], 'amount' => 10]);
activate_plugin('hkc-sjn-gutschein/hkc-sjn-gutschein.php');
echo "ok, aktiv: " . (is_plugin_active('hkc-sjn-gutschein/hkc-sjn-gutschein.php') ? 'ja' : 'nein') . "\n";
