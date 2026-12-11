#!/usr/bin/env bash
# Abgeleitet von HKCBase bin/install-test-wp.sh: Website-WordPress auf Port 8898 mit verlinktem Gutschein-Plugin.
# Richtet eine Wegwerf-WordPress-Installation mit SQLite ein (kein MySQL nötig)
# und verlinkt dieses Plugin hinein. Für Smoke-Tests lokal und in CI.
#
#   bin/install-test-wp.sh [ZIELVERZEICHNIS]   (Standard: /tmp/hkcbase-wp)
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
TARGET="${1:-/tmp/hkcbase-wp}"
WORK="$(mktemp -d)"

rm -rf "$TARGET"
composer create-project --quiet --no-install --no-scripts johnpbloch/wordpress-core "$TARGET"
git clone --quiet --depth 1 https://github.com/WordPress/sqlite-database-integration "$WORK/sqlite"

SQ="$TARGET/wp-content/plugins/sqlite-database-integration"
mkdir -p "$TARGET/wp-content/plugins"
cp -r "$WORK/sqlite/packages/plugin-sqlite-database-integration" "$SQ"
rm -rf "$SQ/wp-includes/database"
cp -r "$WORK/sqlite/packages/mysql-on-sqlite/src" "$SQ/wp-includes/database"
cp "$SQ/db.copy" "$TARGET/wp-content/db.php"
sed -i.bak "s#'{SQLITE_IMPLEMENTATION_FOLDER_PATH}'#__DIR__.'/plugins/sqlite-database-integration'#g; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" "$TARGET/wp-content/db.php"
ln -s "$(cd "$(dirname "$0")/../../plugin/hkc-sjn-gutschein" && pwd)" "$TARGET/wp-content/plugins/hkc-sjn-gutschein"

cat > "$TARGET/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'wp'); define('DB_USER', 'x'); define('DB_PASSWORD', 'x'); define('DB_HOST', 'localhost');
define('DB_CHARSET', 'utf8mb4'); define('DB_COLLATE', '');
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as $k) { define($k, 'test-' . $k); }
$table_prefix = 'wp_';
define('WP_DEBUG', true); define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false);
define('WP_HOME', 'http://127.0.0.1:8898'); define('WP_SITEURL', 'http://127.0.0.1:8898');
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP

php -r '
define("WP_INSTALLING", true);
$_SERVER["HTTP_HOST"] = "127.0.0.1:8898"; $_SERVER["REQUEST_URI"] = "/";
require $argv[1] . "/wp-load.php";
require_once ABSPATH . "wp-admin/includes/upgrade.php";
wp_install("Testverein e.V.", "admin", "admin@example.test", false, "", "Test-Admin-Passwort-1");
' "$TARGET" 2>/dev/null

rm -rf "$WORK"
echo "WordPress bereit in $TARGET (Login admin / Test-Admin-Passwort-1)."
echo "Server starten: php -S 127.0.0.1:8898 -t $TARGET"
