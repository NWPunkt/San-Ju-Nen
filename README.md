# San-Ju-Nen 2027 – Anmeldung und Mitglieder-Gutscheine

Projektablage des HKC Magdeburg-Barleben e.V. für den San-Ju-Nen-Jubiläumslehrgang
(03.–05.09.2027, Mittellandhalle Barleben): Anmeldeseite in WordPress (BeTheme/BeBuilder,
Fluent Forms Pro, Formular 30, Seite 11391 unter `/san-ju-nen`) und persönliche
Gutscheincodes für Vereinsmitglieder aus EasyVerein.

## Inhalt

| Ordner | Was liegt dort |
|---|---|
| `plugin/hkc-sjn-gutschein/` | WordPress-Plugin „HKC San-Ju-Nen Gutschein“, live **2.2.0**, vorbereitet **2.5.0** (Datenquelle EasyVerein/HKCBase umschaltbar, Zugänge und Reiter auf der Einstellungsseite). Jede Version 1.0.0–2.2.0 ist ein eigener Commit mit Tag `plugin-vX.Y.Z`. |
| `doku/` | Dokumentation der Anmeldeseite, Änderungsprotokolle (04.11., 10.11., 11.11., 20.11.2026), Übergabe-Notizen, Screenshot |
| `skripte/` | Python-Skripte für EasyVerein (Mitglieder lesen, Codes erzeugen/erweitern/eintragen) |
| `werkzeuge/` | Hilfsdateien: Gutscheinfeld-Automatik (JS), Einmal-Plugin, Kalenderdatei, Mail-Umleitung der Testkopie |
| `website-backup/` | Sicherungen von Seiteninhalt, Custom-CSS/-JS, Formular-30-Einstellungen und Rückweg-Anleitungen |

## Wie es funktioniert (Kurzfassung, Stand 2.2.0)

- Jedes Mitglied hat einen persönlichen Dauer-Code im EasyVerein-Feld „Gutscheincode“.
  Die Codes erzeugt das **HKC Portal** (eigenes Projekt), die Website liest EasyVerein nur.
- Das Plugin spiegelt die Codes nachts (ca. 03:00) als Fluent-Forms-Gutscheine und legt
  einen unbekannten, aber in EasyVerein gültigen Code beim Einlösen sofort an.
- Einstellungsseite „HKC Gutscheine“: je Formular „Veranstaltung (Vorstand frei)“ und
  „Mitgliederrabatt“ (Standard 10 €). Jeder Code gilt einmal pro Veranstaltung.
- Der EasyVerein-Token steht **nur** in `wp-config.php` als `HKC_EASYVEREIN_TOKEN`
  und wird vom Plugin automatisch erneuert.

## Datenquelle EasyVerein oder HKCBase (ab 2.3.0)

HKCBase (eigene Vereinsverwaltung, Projekt „Vereinssoftware“) soll EasyVerein ablösen. Ab 2.3.0 kann das Plugin
Mitglieder, Vorstand und Gutscheincodes wahlweise aus HKCBase lesen. Standard bleibt **EasyVerein**.

1. Einstellungen › HKC Gutscheine › **Zugänge** (ab 2.4.0): HKCBase-Adresse (`https://base.hkc-magdeburg.de`) und
   HKCBase-Token eintragen (Benutzer mit „Mitglieder: Lesen“, ohne Gruppen-Einschränkung), speichern, „Verbindung testen“.
   Alternativ als Konstanten `HKC_HKCBASE_URL` / `HKC_HKCBASE_TOKEN` in `wp-config.php` (haben Vorrang, wie `HKC_EASYVEREIN_TOKEN`).
2. Einstellungen › HKC Gutscheine › **Quellen vergleichen (ändert nichts)**: liest beide Quellen und zeigt Unterschiede
   (aktive Mitglieder, Vorstand, Codes). Erst wechseln, wenn dort „Beide Quellen liefern dieselben …“ steht.
3. Datenquelle auf HKCBase stellen, speichern, „Jetzt abgleichen“. Zurück geht es genauso.

HKCBase wird nur gelesen (`/members`, `/member-groups`, `/custom-fields`, `/members/stats`). Der Token gilt 30 Tage;
das Plugin erneuert ihn ab Tag 15 beim nächtlichen Abgleich selbst. Tests: `werkzeuge/test-hkcbase/`.

## Installation des Plugins

Ordner `plugin/hkc-sjn-gutschein` zippen und in WordPress unter Plugins → Installieren →
Plugin hochladen einspielen. In `wp-config.php` eintragen:

```php
define( 'HKC_EASYVEREIN_TOKEN', 'HIER-LESE-TOKEN-EINTRAGEN' );
```

Die Python-Skripte lesen den Token aus `~/Documents/Claude/.easyverein-token`
(bzw. `EASYVEREIN_TOKEN`), nie aus dem Repository.

## Bewusst nicht im Repository

- **Zugangsdaten**: EasyVerein-Tokens, WordPress-Passwörter, `wp-config.php`.
- **Personenbezogene Daten und gültige Codes**: Gutscheinlisten (`*.csv`), Coupon-Exporte
  aus Fluent Forms, Kontrollliste Jahresmarke, Kuchen-/Salat-Angaben. Diese liegen weiterhin
  nur lokal unter `~/Documents/Claude/san-ju-nen/`.
- **Fluent Forms Pro** (`fluentformpro.zip`): kommerzielles Plugin mit eigener Lizenz.

Die `.gitignore` verhindert, dass solche Dateien versehentlich hinzukommen.
