#!/usr/bin/env python3
"""Erzeugt Codes für aktive Mitglieder ohne Code (nur lokal, schreibt nichts nach EasyVerein/Website).

Ergebnis: gutscheincodes_neu.csv mit Kennzeichen ruhend / gekündigt, damit vor dem
Anlegen entschieden werden kann, wer dazugehört. Bestehende Codes bleiben unberührt.
"""
import csv, json, os, secrets, urllib.parse, urllib.request
from datetime import date

DIR = os.path.dirname(os.path.abspath(__file__))
B = "https://easyverein.com/api/v2.0/"
T = open(os.path.expanduser("~/Documents/Claude/.easyverein-token")).read().strip()
ALPHABET = "ABCDEFGHJKMNPQRSTUVWXYZ23456789"


def get(u):
    req = urllib.request.Request(u if u.startswith("http") else B + u, headers={"Authorization": "Bearer " + T})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.load(r)


old = list(csv.DictReader(open(os.path.join(DIR, "gutscheincodes.csv"), encoding="utf-8-sig"), delimiter=";"))
have_ids = {r["easyverein_id"] for r in old}
used = {r["code"] for r in old} | {"SJNTEST01"}
groups = {g["id"]: g["name"] for g in get("member-group?limit=100&query=%7Bid,name%7D")["results"]}
today = date.today().isoformat()
q = ("{id,membershipNumber,resignationDate,_isApplication,memberGroups{memberGroup{id}},"
     "contactDetails{firstName,familyName,primaryEmail,privateEmail,companyEmail}}")
u = "member?" + urllib.parse.urlencode({"limit": 100, "query": q})
rows = []
while u:
    d = get(u)
    for m in d["results"]:
        rd = m.get("resignationDate")
        if m.get("_isApplication") or (rd and rd[:10] <= today) or str(m["id"]) in have_ids:
            continue
        gn = [groups.get((x.get("memberGroup") or {}).get("id"), "?") for x in m.get("memberGroups") or []]
        cd = m.get("contactDetails") or {}
        while True:
            code = "SJN" + "".join(secrets.choice(ALPHABET) for _ in range(6))
            if code not in used:
                used.add(code)
                break
        rows.append({
            "easyverein_id": m["id"],
            "mitgliedsnummer": m.get("membershipNumber") or "",
            "vorname": cd.get("firstName") or "",
            "nachname": cd.get("familyName") or "",
            "email": (cd.get("primaryEmail") or cd.get("privateEmail") or cd.get("companyEmail") or "").strip(),
            "gruppen": "; ".join(sorted(gn)),
            "ruhend": "ja" if "ruhende Mitgliedschaft" in gn else "",
            "gekuendigt_zum": rd[:10] if rd else "",
            "code": code,
        })
    u = d.get("next")

out = os.path.join(DIR, "gutscheincodes_neu.csv")
with open(out, "w", newline="", encoding="utf-8-sig") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0].keys()), delimiter=";")
    w.writeheader()
    w.writerows(rows)
os.chmod(out, 0o600)
r = sum(1 for x in rows if x["ruhend"]); k = sum(1 for x in rows if x["gekuendigt_zum"])
both = sum(1 for x in rows if x["ruhend"] and x["gekuendigt_zum"])
print(f"neu: {len(rows)}, davon ruhend: {r}, gekündigt (Austritt in Zukunft): {k}, beides: {both}, "
      f"ohne Mitgliedsnr: {sum(1 for x in rows if not x['mitgliedsnummer'])}, eindeutig: {len({x['code'] for x in rows})}, "
      f"Kollision mit alten: {len({x['code'] for x in rows} & {o['code'] for o in old})}")
