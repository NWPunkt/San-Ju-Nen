# Test: Gutschein-Plugin gegen HKCBase (seit 2.3.0)

Zwei Wegwerf-WordPress-Installationen mit SQLite: eine HKCBase (Port 8899) und eine „Website“ mit dem
Gutschein-Plugin und nachgebauten Fluent-Forms-Tabellen (Port 8898, nur CLI). Keine echten Daten, keine Tokens im Repo.

```bash
# HKCBase-Repo nach ~/hkcbase klonen, dann:
cd ~/hkcbase && composer install --no-dev && bin/install-test-wp.sh /tmp/hkcbase-wp
php tests/Integration/smoke.php /tmp/hkcbase-wp           # aktiviert HKCBase, legt Testmitglieder an
php werkzeuge/test-hkcbase/setup-hkcbase.php /tmp/hkcbase-wp   # Gruppe Vorstand, Feld Gutscheincode, Codes, Token -> /tmp/sjn-test/token
php -S 127.0.0.1:8899 -t /tmp/hkcbase-wp &

bash werkzeuge/test-hkcbase/install-site.sh /tmp/site-wp   # Website-WP, verlinkt das Plugin
# in /tmp/site-wp/wp-config.php HKC_HKCBASE_URL und HKC_HKCBASE_TOKEN eintragen
php werkzeuge/test-hkcbase/site-setup.php /tmp/site-wp

export no_proxy='*'
php werkzeuge/test-hkcbase/site-test.php /tmp/site-wp members "$(php werkzeuge/test-hkcbase/hb-truth.php /tmp/hkcbase-wp)"
php werkzeuge/test-hkcbase/site-test.php /tmp/site-wp switch
php werkzeuge/test-hkcbase/site-test.php /tmp/site-wp sync manual
php werkzeuge/test-hkcbase/site-test.php /tmp/site-wp redeem ABCD-EFGH yes
SJN_HB_URL=none SJN_HB_TOKEN=none php werkzeuge/test-hkcbase/cred-test.php /tmp/site-wp "$(cat /tmp/sjn-test/token)"   # Zugänge-Formular
```

`hb-mutate.php` ändert Testdaten in HKCBase (Code setzen, Austritt, Vorstand, Token altern lassen).
`install-site.sh` erwartet das HKCBase-Skript `bin/install-test-wp.sh` als Vorlage (siehe Kopf der Datei).
