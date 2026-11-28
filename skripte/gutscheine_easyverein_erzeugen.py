#!/usr/bin/env python3
"""Erzeugt persönliche San-Ju-Nen-Gutscheincodes für Mitglieder der
EasyVerein-Gruppen "Jahresmarke ..." (ohne Gruppen mit "einmalig" im Namen).

Aufruf:
    export EASYVEREIN_TOKEN=...            # API-Token aus EasyVerein
    python3 gutscheine_easyverein.py --gruppen     # nur Gruppen anzeigen
    python3 gutscheine_easyverein.py               # Codes erzeugen -> gutscheine.csv
    python3 gutscheine_easyverein.py --feld "Gutschein San-Ju-Nen"   # zusätzlich
        # den Code in dieses individuelle Mitgliederfeld in EasyVerein schreiben

Bereits vorhandene Codes in gutscheine.csv bleiben erhalten, neue Mitglieder
bekommen beim erneuten Lauf einen neuen Code. Nur Python-Standardbibliothek.
"""
import argparse
import csv
import json
import os
import secrets
import sys
import urllib.parse
import urllib.request

API = "https://easyverein.com/api/v2.0"
ALPHABET = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"  # ohne 0/O, 1/I; Fluent Forms erlaubt nur Buchstaben und Ziffern
CSV_FELDER = ["mitglied_id", "mitgliedsnummer", "vorname", "nachname", "email", "gruppe", "code"]


def api(pfad, methode="GET", daten=None):
    url = pfad if pfad.startswith("http") else f"{API}/{pfad.lstrip('/')}"
    req = urllib.request.Request(url, method=methode)
    req.add_header("Authorization", f"Bearer {os.environ['EASYVEREIN_TOKEN']}")
    req.add_header("Accept", "application/json")
    body = None
    if daten is not None:
        body = json.dumps(daten).encode()
        req.add_header("Content-Type", "application/json")
    with urllib.request.urlopen(req, body, timeout=60) as resp:
        if resp.headers.get("tokenRefreshNeeded") == "true":
            print("Hinweis: EasyVerein meldet, dass der API-Token bald erneuert werden muss.", file=sys.stderr)
        return json.loads(resp.read() or b"null")


def alle(pfad, **params):
    """Liest alle Seiten eines Listen-Endpunkts."""
    params.setdefault("limit", 100)
    url = f"{API}/{pfad}?{urllib.parse.urlencode(params)}"
    while url:
        seite = api(url)
        yield from seite["results"]
        url = seite.get("next")


def berechtigt(gruppenname):
    name = gruppenname.lower()
    return "jahresmarke" in name and "einmalig" not in name


def neuer_code(vergeben):
    while True:
        code = "SJN" + "".join(secrets.choice(ALPHABET) for _ in range(6))
        if code not in vergeben:
            vergeben.add(code)
            return code


def gruppen_des_mitglieds(mitglied):
    for eintrag in mitglied.get("memberGroups") or []:
        gruppe = eintrag.get("memberGroup", eintrag) if isinstance(eintrag, dict) else None
        if isinstance(gruppe, dict) and gruppe.get("name"):
            yield gruppe["name"]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--gruppen", action="store_true", help="nur Gruppen auflisten")
    ap.add_argument("--csv", default="gutscheine.csv")
    ap.add_argument("--feld", help="Name des individuellen Mitgliederfelds für den Code")
    args = ap.parse_args()

    if "EASYVEREIN_TOKEN" not in os.environ:
        sys.exit("Bitte EASYVEREIN_TOKEN setzen.")

    gruppen = list(alle("member-group", query="{id,name,short}"))
    if args.gruppen:
        for g in sorted(gruppen, key=lambda g: g["name"]):
            print(("JA  " if berechtigt(g["name"]) else "    ") + g["name"])
        return

    bestand = {}
    if os.path.exists(args.csv):
        with open(args.csv, newline="", encoding="utf-8") as f:
            bestand = {row["mitglied_id"]: row for row in csv.DictReader(f)}
    vergeben = {row["code"] for row in bestand.values()}

    query = ("{id,membershipNumber,resignationDate,"
             "contactDetails{firstName,familyName,primaryEmail,privateEmail},"
             "memberGroups{memberGroup{id,name}}}")
    zeilen = dict(bestand)
    for m in alle("member", query=query):
        if m.get("resignationDate"):
            continue
        treffer = [g for g in gruppen_des_mitglieds(m) if berechtigt(g)]
        if not treffer:
            continue
        mid = str(m["id"])
        if mid in zeilen:
            continue
        kd = m.get("contactDetails") or {}
        zeilen[mid] = {
            "mitglied_id": mid,
            "mitgliedsnummer": m.get("membershipNumber") or "",
            "vorname": kd.get("firstName") or "",
            "nachname": kd.get("familyName") or "",
            "email": kd.get("primaryEmail") or kd.get("privateEmail") or "",
            "gruppe": "; ".join(treffer),
            "code": neuer_code(vergeben),
        }

    with open(args.csv, "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=CSV_FELDER)
        w.writeheader()
        w.writerows(sorted(zeilen.values(), key=lambda r: (r["nachname"], r["vorname"])))
    neu = len(zeilen) - len(bestand)
    print(f"{len(zeilen)} Gutscheine in {args.csv} ({neu} neu).")
    ohne_mail = [r for r in zeilen.values() if not r["email"]]
    if ohne_mail:
        print(f"{len(ohne_mail)} Mitglieder ohne E-Mail-Adresse, bitte anders zustellen.")

    if args.feld:
        felder = [c for c in alle("custom-field", query="{id,name}") if c["name"] == args.feld]
        if not felder:
            sys.exit(f"Individuelles Feld '{args.feld}' nicht gefunden. Bitte in EasyVerein anlegen.")
        feld_url = f"{API}/custom-field/{felder[0]['id']}"
        for r in zeilen.values():
            api(f"member/{r['mitglied_id']}/custom-fields", "POST",
                {"customField": feld_url, "value": r["code"]})
        print(f"Codes in das Feld '{args.feld}' geschrieben.")


if __name__ == "__main__":
    main()
