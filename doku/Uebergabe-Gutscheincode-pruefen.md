# Übergabe: San-Ju-Nen-Seite prüft nur noch den Gutscheincode

Stand 11.11.2026, passend zu HKC Portal 0.9.0.

## Was sich ändert

Der Gutscheincode ist jetzt ein **fester Code je Mitglied für verschiedene Vereinsveranstaltungen**, kein San-Ju-Nen-Code mehr. Er steht in EasyVerein unter **Individuelle Mitgliederdaten → „Gutscheincode“** (Feld-ID bisher 603666432, bitte in EasyVerein bestätigen). EasyVerein ist die einzige Quelle.

- **Erzeugen** übernimmt ab sofort das **HKC Portal** (app.hkc-magdeburg.de): nachts automatisch und für die Geschäftsstelle sofort per Knopf. Format `ABCD-EFGH` (8 Zeichen, ohne 0/O/1/I/L). Ältere Codes (z. B. mit SJN-Präfix) bleiben gültig, wie sie sind.
- Die San-Ju-Nen-Seite (Plugin „HKC SJN Gutschein“ auf www.hkc-magdeburg.de) **prüft den Code nur noch** und **entwertet ihn für dieses eine Event**.

## Aus dem Plugin „HKC SJN Gutschein“ entfernen

1. Erzeugen von Codes (auch „nur für fehlende“).
2. Den nächtlichen Abgleich / Cron, der Codes erzeugt oder nach EasyVerein schreibt.
3. Jedes Schreiben in das EasyVerein-Feld „Gutscheincode“. Die Seite schreibt **nichts** mehr nach EasyVerein.
4. Die Pflicht zum Präfix „SJN“.

Danach im HKC Portal im Backend unter **HKC Portal → EasyVerein** den Haken **„Gutscheincodes nachts erzeugen“** setzen.

## So soll die Prüfung funktionieren

1. **Eingabe normalisieren:** Großbuchstaben, alles außer A–Z und 0–9 entfernen. `xb5t r8kn`, `XB5T-R8KN` und `XB5TR8KN` sind derselbe Code. Gespeicherte Codes aus EasyVerein genauso normalisieren.
2. **Live gegen EasyVerein prüfen** (API v2.0, Lesen reicht):
   `GET https://easyverein.com/api/v2.0/member?limit=100&query={id,resignationDate,_isApplication,contactDetails{firstName,familyName},customFields{value,customField{id}}}`
   Alle Seiten über `next` lesen, den Eintrag mit `customField.id = <Feld-ID>` vergleichen. Ergebnis darf kurz (z. B. 5 Minuten) zwischengespeichert werden, damit nicht jede Eingabe alle Seiten lädt. Bei „nicht gefunden“ einmal frisch laden, bevor abgelehnt wird (neue Mitglieder).
3. **Gültig** ist der Code nur, wenn das Mitglied kein Antrag ist (`_isApplication` falsch) und kein Austrittsdatum in der Vergangenheit hat.
4. **Für das Event entwerten:** in einer eigenen Tabelle der San-Ju-Nen-Seite speichern: normalisierter Code, EasyVerein-Mitglieds-ID, Event (z. B. `san-ju-nen-2027`), Zeitpunkt. Eindeutiger Index auf (Code, Event), damit ein Doppelklick oder zwei Anmeldungen gleichzeitig nicht zweimal durchgehen. Ist der Code für dieses Event schon benutzt: freundlich ablehnen.
5. **Meldungen** ohne fremde Daten: „Code unbekannt“, „Code wurde für diese Veranstaltung schon eingelöst“. Keine Namen zu fremden Codes anzeigen.

## Schlüssel

- Eigenen EasyVerein-Schlüssel nur mit **Leserechten** verwenden, **nicht** den des HKC Portals. Ein geteilter Schlüssel wird beim Erneuern im anderen System ungültig.
- Der Schlüssel läuft nach etwa 30 Tagen ab: alle ca. 25 Tage über `GET /api/v2.0/refresh-token` erneuern (wie im HKC Portal).
- Schlüssel nur in den WordPress-Einstellungen, nie im Code.

## Test

1. Im HKC Portal ein Testmitglied ohne Code: Mitglieder → Gutscheincodes → „Neue Mitglieder suchen und Codes erzeugen“.
2. Den Code auf der San-Ju-Nen-Seite klein und ohne Bindestrich eingeben: wird angenommen.
3. Noch einmal eingeben: „schon eingelöst“.
4. Einen ausgedachten Code eingeben: „unbekannt“.
