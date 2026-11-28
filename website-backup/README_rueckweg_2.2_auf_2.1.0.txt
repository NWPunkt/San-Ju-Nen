Rückweg von Plugin 2.2.0 auf 2.1.0 (HKC San-Ju-Nen Gutschein)
==============================================================

Vor dem Hochladen von 2.2.0 (live):
1. Sicherung aller SJN-/HKC-Coupons und der Optionen hkc_sjn_* ziehen
   (backup/vor_2.2_live_<Datum>.json: Coupons mit status, amount, coupon_type, title, settings).
2. auto_codes ist seit 11.11.2026 aus (Sicherung: backup/ vor dem Ausschalten).

Was 2.2.0 auf der Website verändert:
- Keine Codes mehr erzeugen, nichts mehr nach EasyVerein schreiben (nur GET und refresh-token).
- Nächtlicher Abgleich legt für Codes aus dem EV-Feld "Gutscheincode" neue Coupons "HKC <Nr>" an
  (Code normalisiert: Großbuchstaben, nur A–Z/0–9); geänderter Code -> alter Coupon inaktiv, neuer Coupon.
- Unbekannte, aber in EV vorhandene Codes werden beim Einlösen sofort als Coupon angelegt.
- Neue Tabelle {prefix}hkc_sjn_redemptions (Doppelklick-Schutz), Transients hkc_sjn_ev_codes,
  hkc_sjn_ev_fresh_lock, hkc_sjn_mx_* (laufen von selbst ab).
- Einstellungsseite: Schalter "Neue Mitglieder automatisch mit Code versorgen" und Button
  "Jetzt Codes vergeben" entfallen.

Rückweg:
1. WordPress -> Plugins -> Installieren -> Plugin hochladen -> plugin/hkc-sjn-gutschein-2.1.0.zip
   -> "Aktuelle Version durch hochgeladene ersetzen".
2. Einstellungen -> HKC Gutscheine: Haken "Neue Mitglieder automatisch ..." AUS lassen
   (sonst würde 2.1.0 wieder Codes erzeugen und nach EasyVerein schreiben, parallel zum Portal).
3. Von 2.2.0 angelegte Coupons ("HKC <Nr>") bleiben stehen; 2.1.0 erkennt nur "SJN <Nr>"
   und lässt sie unverändert (sie bleiben einlösbar, werden aber nicht mehr nachts angepasst).
   Bei Bedarf auf inaktiv setzen, nicht löschen.
4. Tabelle {prefix}hkc_sjn_redemptions bleibt liegen und stört 2.1.0 nicht
   (2.1.0 sperrt weiter über die Einträge).
5. Prüfen: /san-ju-nen lädt, ein freier Code wird in Formular 30 angenommen (nicht absenden),
   ein eingelöster abgelehnt, Abgleich in der Plugin-Liste OK.
