# Übergabe: QR-Tickets und Check-in für San-Ju-Nen

Stand 20.11.2026 (ergänzt um die Tageskasse), aus dem Projekt „Check-in“. Betrifft Formular 30 (San-Ju-Nen 2027) auf www.hkc-magdeburg.de.
Bitte in die nächste Änderungsdokumentation von San-Ju-Nen aufnehmen.

## Was sich auf der Website geändert hat

| Wann (20.11.2026) | Was | Freigabe |
|---|---|---|
| vormittags | Neues Plugin **„HKC Event-Tickets“** eingespielt (von Nico), heute auf **1.2.0** und mittags auf **1.3.0** (Tageskasse) aktualisiert | Nico |
| vormittags | Formular 30 im Plugin freigeschaltet (Einstellungen → HKC Event-Tickets): Bezeichnung „San-Ju-Nen 2027“, Datum 03.09.2027, **immer 1 Person je Anmeldung** (jede Person meldet sich einzeln an), Aufschlag Tageskasse 5 €. Für die 21 bestehenden Anmeldungen wurden Tickets angelegt. | Nico |
| vormittags | **Kundenmail** (Benachrichtigung 546 „KUNDE Bestätigung Anmeldung/Kauf Rechnung“): Block mit QR-Code eingefügt, direkt nach `{sjn_vorstand_hinweis}`. Sonst nichts geändert. | Nico: „Ja, so einsetzen“ |
| vormittags | **Bestätigung nach dem Absenden** (Formulareinstellungen 520): Block mit QR-Code eingefügt, direkt nach der Zeile „Bezahlmethode: …“. Sonst nichts geändert. | Nico: „Ja, so einsetzen“ |
| 11:43 | **Ticket-Mail an alle 21 bisherigen Anmeldungen** nachgeschickt (zweisprachig, Betreff „Dein Ticket für San-Ju-Nen 2027 / Your ticket for San-Ju-Nen 2027“), vorher Probe an sysadmin@. Keine Fehlschläge. Steht im Protokoll jedes Eintrags als „Ticket-Mail nachgesendet“. | Nico: „Ja, an alle 21 senden“ (11:42) |

Eingefügter Block in der Mail 546:

```
<p><strong>Dein Ticket für den Einlass / Your admission ticket:</strong><br>Bitte am Einlass vorzeigen, ausgedruckt oder auf dem Handy. / Please show it at the entrance, printed or on your phone.</p>
{hkc_ticket_qr}
```

Eingefügter Block in der Bestätigung 520:

```
<p><strong>Dein Ticket für den Einlass:</strong> Bitte am Einlass vorzeigen. Du bekommst es auch per E-Mail.</p>
{hkc_ticket_qr}
```

## Was das Plugin macht

- Jede Anmeldung bekommt beim Absenden einen **Ticket-Code** (16 Zeichen, z. B. `ZSVW-QZ3B-66PP-EKEN`). Der QR-Code enthält `HKC1:<Code>`.
- Smartcodes für Mails und Bestätigung: `{hkc_ticket_qr}` (QR-Code mit Code und Link), `{hkc_ticket_code}`, `{hkc_ticket_link}`.
- Ticket-Seite `/?hkc_ticket=<Code>` (nicht in Suchmaschinen), zeigt den QR-Code groß.
- Eigene Tabellen `wp_hket_tickets` (mit Vermerk, ob die Person schon eine Mail mit Ticket bekommen hat) und `wp_hket_checkins` (Buchungen am Einlass).
- Schnittstelle `hkc-tickets/v1` nur für das HKC Portal, mit eigenem Zugangsschlüssel. Wordfence ist unverändert.

## Bitte beachten, wenn Formular 30 oder seine Mails geändert werden

1. **`{hkc_ticket_qr}` in Mail 546 und Bestätigung 520 stehen lassen.** Wird die Mail neu aufgebaut, den Block wieder einsetzen. Ohne ihn bekommen neue Anmeldungen keinen QR-Code. Einchecken geht dann trotzdem über Name oder Bestellnummer.
2. **Namens- und E-Mail-Feld** nicht umbenennen: Das Plugin liest Vor- und Nachname aus dem ersten Namensfeld (`names…`) und die Adresse aus dem ersten E-Mail-Feld.
3. Der Satz „Bestellnummer beim Check-in vorzeigen“ in der Mail stimmt weiterhin (Suche nach Bestellnummer geht). Ob er auf den QR-Code umgestellt wird, entscheidet Nico.
4. **Papierkorb/Löschen**: Ein Eintrag im Papierkorb erscheint am Einlass als „storniert“ und kann nicht eingecheckt werden. Beim endgültigen Löschen wird das Ticket mit gelöscht.
5. **Barzahlung am Einlass**: Die Check-in-App setzt den Eintrag auf bezahlt, genau wie das Fluent-Forms-Backend (Transaktion bezahlt, Notiz „Bar am Einlass kassiert: x € (Name)“). Dabei läuft `fluentform/after_payment_status_change` → im Plugin „HKC SJN Gutschein“ wird `sjn_record_redemption` aufgerufen (INSERT IGNORE, also unschädlich).
6. **Tageskasse** (ab Event-Tickets 1.3.0 und Check-in 0.2.0, live seit 20.11.2026): Anmeldungen vor Ort entstehen als **normale Einträge in Formular 30**, mit nächster Bestellnummer, Zahlungsart `tageskasse` („Tageskasse (bar)“), Ticketpreis aus dem Formular plus 5 € Aufschlag, Vermerk `hkc_tageskasse` mit dem Namen des Helfers, gleich eingecheckt. Dabei laufen **keine** Fluent-Forms-Ereignisse für neue Einträge: keine Kundenmail 546, und das Gutschein-Plugin sieht den Eintrag nicht (an der Tageskasse gibt es keine Gutscheine). Datenschutz-Einwilligung: Die App verlangt, dass der Helfer sie abfragt und abhakt; erst dann wird das Einwilligungsfeld gesetzt. **Anmeldelimit:** Die Tageskasse prüft das Limit nicht, so entschieden von Nico am 20.11.2026 („Limit gilt nur online“). Wenn das Plugin „HKC Anmeldelimit“ die Einträge von Formular 30 zählt, zählen die Vor-Ort-Anmeldungen dort mit.
7. **Überweisungen** (ab Event-Tickets 1.4.0, live seit 20.11.2026, automatisches Buchen an): Das Plugin liest zweimal täglich die Buchungen aus EasyVerein (eigener Lese-Schlüssel, nur in den Plugin-Einstellungen) und sucht im Verwendungszweck die Bestellnummer. Deshalb den Satz in Mail 546 **„San-Ju-Nen 2027, Bestell-Nr. {submission.serial_number}“ so lassen** oder zumindest „Bestell-Nr.“ und den Namen der Veranstaltung beibehalten. Sichere Treffer (Nummer und Betrag passen genau) setzt das Plugin auf bezahlt, auf demselben Weg wie die Barzahlung (Punkt 5, also auch `sjn_record_redemption`, unschädlich). Verglichen wird mit dem offenen Betrag des Eintrags (Gesamtsumme minus bezahlt). Weicht die Überweisung ab, etwa weil ein Gutschein nicht in der Gesamtsumme steckt, landet sie in der Prüfliste und wird nicht automatisch gebucht.
8. Formular **33** „TEST Check-in – bitte nicht anmelden“ ist eine Kopie von Formular 30 für Tests (passwortgeschützte Seite, Preise 1 €, ohne Gutscheinfeld). Bitte nicht löschen, bis der Check-in fertig ist.

## Was noch kommt (Projekt Check-in)

- **Check-in-App und Tageskasse**: seit 20.11.2026 live (Portal 0.16.0, HKC Check-in 0.2.0, Event-Tickets 1.3.0), mit Formular 33 am Handy getestet.
- **Abgleich der Überweisungen** aus EasyVerein: seit 20.11.2026 live (Event-Tickets 1.4.0), sichere Treffer werden automatisch bezahlt.
- **Dashboard** mit Anmeldezahlen.

Fragen dazu bitte im Projekt „Check-in“ stellen.
