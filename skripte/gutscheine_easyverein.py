#!/usr/bin/env python3
"""San-Ju-Nen: Jahresmarken-Mitglieder aus EasyVerein lesen (NUR LESEND).

Liest alle Mitglieder der Gruppen "Jahresmarke DJKB/DKV Kinder|Jugend/Erwachsene"
(ohne Gruppen mit "einmalig" im Namen), dedupliziert sie und schreibt eine
lokale Kontrollliste (CSV). Gibt auf der Konsole nur Zahlen aus.
"""
import csv, json, os, sys, urllib.parse, urllib.request
from datetime import date

BASE = "https://easyverein.com/api/v2.0"
TOKEN_FILE = os.path.expanduser("~/Documents/Claude/.easyverein-token")
OUT_DIR = os.path.expanduser("~/Documents/Claude/san-ju-nen")
WANTED = {
    "Jahresmarke DJKB Kinder",
    "Jahresmarke DJKB Jugend/Erwachsene",
    "Jahresmarke DKV Kinder",
    "Jahresmarke DKV Jugend/Erwachsene",
}

TOKEN = open(TOKEN_FILE).read().strip()


def get(url):
    req = urllib.request.Request(url, headers={"Authorization": f"Bearer {TOKEN}"})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.load(r)


def get_all(path, params):
    url = f"{BASE}/{path}?" + urllib.parse.urlencode(params)
    while url:
        d = get(url)
        yield from d.get("results", [])
        url = d.get("next")


def main():
    groups = {g["id"]: g["name"] for g in get_all("member-group", {"limit": 100, "query": "{id,name}"})}
    wanted_ids = {gid for gid, n in groups.items() if n in WANTED and "einmalig" not in n.lower()}
    missing = WANTED - {groups[g] for g in wanted_ids}
    if missing:
        sys.exit(f"Gruppen nicht gefunden: {missing}")

    query = ("{id,membershipNumber,resignationDate,_isApplication,"
             "memberGroups{memberGroup{id}},"
             "contactDetails{firstName,familyName,privateEmail,companyEmail,primaryEmail,dateOfBirth}}")
    per_group = {groups[g]: 0 for g in wanted_ids}
    rows = []
    today = date.today().isoformat()
    for m in get_all("member", {"limit": 100, "query": query}):
        if m.get("_isApplication"):
            continue
        if m.get("resignationDate") and m["resignationDate"][:10] <= today:
            continue
        gids = set()
        for mg in m.get("memberGroups") or []:
            g = mg.get("memberGroup") if isinstance(mg, dict) else None
            if isinstance(g, dict):
                gids.add(g.get("id"))
        hit = gids & wanted_ids
        if not hit:
            continue
        for g in hit:
            per_group[groups[g]] += 1
        cd = m.get("contactDetails") or {}
        email = (cd.get("primaryEmail") or cd.get("privateEmail") or cd.get("companyEmail") or "").strip()
        rows.append({
            "easyverein_id": m["id"],
            "mitgliedsnummer": m.get("membershipNumber") or "",
            "vorname": cd.get("firstName") or "",
            "nachname": cd.get("familyName") or "",
            "email": email,
            "gruppen": "; ".join(sorted(groups[g] for g in hit)),
        })

    out = os.path.join(OUT_DIR, "kontrollliste_jahresmarke.csv")
    with open(out, "w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0].keys()) if rows else ["easyverein_id"], delimiter=";")
        w.writeheader()
        w.writerows(rows)
    os.chmod(out, 0o600)

    emails = [r["email"].lower() for r in rows if r["email"]]
    print("Mitglieder je Gruppe:")
    for n in sorted(per_group):
        print(f"  {n}: {per_group[n]}")
    print(f"Eindeutige Mitglieder: {len(rows)}")
    print(f"  davon mit E-Mail: {len(emails)}")
    print(f"  ohne E-Mail: {len(rows) - len(emails)}")
    print(f"  E-Mail-Adressen mehrfach genutzt (z. B. Eltern): {len(emails) - len(set(emails))}")
    print(f"  in mehreren Zielgruppen: {sum(1 for r in rows if ';' in r['gruppen'])}")
    print(f"Kontrollliste: {out}")


if __name__ == "__main__":
    main()
