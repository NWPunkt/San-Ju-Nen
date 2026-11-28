Rückweg von Plugin 2.0.0 auf 1.4.3 (HKC San-Ju-Nen Gutschein)
==============================================================

Vorbereitung VOR dem Hochladen von 2.0.0 (direkt vor dem Live-Test):
1. Sicherung aller Coupons ziehen (alle Felder inkl. status, amount, coupon_type, title, settings/allowed_form_ids):
   backup/vor_2.0_live_2026-11-10.json (Coupons, Formular-30-Einstellungen und -Mails, Optionen hkc_sjn_*, Eintragsliste)
2. Sicherung der Formular-30-Einträge-Übersicht (IDs, payment_status) und der Plugin-Optionen notieren.

Was 2.0.0 auf der Website verändert:
- Migration: ca. 10 eingelöste SJN-Coupons werden wieder "active" (Liste im Protokoll und in Option hkc_sjn_migrated_200).
- Abgleich: allowed_form_ids aller SJN-Coupons werden auf die Formulare laut Einstellungsseite gesetzt,
  Vorstand 100 %, übrige fester Betrag; Coupons gekündigter Mitglieder werden inactive.
- Neue Codes und Schreiben nach EasyVerein NUR mit Schalter/Button (Standard aus).
- Formular-Einstellungen und Mails bleiben unverändert.

Rückweg:
1. WordPress → Plugins → Installieren → Plugin hochladen → plugin/hkc-sjn-gutschein-1.4.3.zip
   → "Aktuelle Version durch hochgeladene ersetzen".
2. Coupons aus der Sicherung zurückspielen (im Browser auf der Coupon-Seite von Fluent Forms, als Administrator):
   für jeden Coupon aus der Sicherung, dessen status, amount, coupon_type, title oder settings.allowed_form_ids
   abweicht, route "save_coupon" mit dem gesicherten Datensatz aufrufen
   (FluentFormsGlobal.$post({action:'fluentform_handle_payment_ajax_endpoint', route:'save_coupon', coupon:<Datensatz>})).
   Danach zählen: Anzahl, Status-Verteilung und 100-%-Coupons müssen der Sicherung entsprechen.
   Von 2.0.0 neu angelegte Coupons (Titel "SJN ...", nicht in der Sicherung) auf inaktiv setzen, nicht löschen;
   die Codes stehen dann ggf. schon in EasyVerein und müssen dort von Hand geprüft werden.
3. Optionen von 2.0.0 bleiben liegen und stören 1.4.3 nicht (hkc_sjn_settings, hkc_sjn_sync_log, hkc_sjn_missing_codes,
   hkc_sjn_ev_pending, hkc_sjn_migrated_200). Wichtig: hkc_sjn_vorstand_sync_version bleibt "2.0.0";
   1.4.3 vergleicht mit "1.4.1" und plant deshalb einmal einen Abgleich – das ist harmlos.
4. Prüfen: /san-ju-nen lädt, ein freier Mitgliedercode wird in Formular 30 angenommen (nicht absenden),
   ein eingelöster abgelehnt, Vorstands-Abgleich in der Plugin-Liste OK.
