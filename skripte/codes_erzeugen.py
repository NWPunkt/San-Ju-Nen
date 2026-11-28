#!/usr/bin/env python3
"""Erzeugt je Mitglied der Kontrollliste einen eindeutigen Gutscheincode (SJN + 6 Zeichen)."""
import csv, os, secrets
from collections import OrderedDict

DIR = os.path.dirname(os.path.abspath(__file__))
ALPHABET = "ABCDEFGHJKMNPQRSTUVWXYZ23456789"  # ohne 0 O 1 I L
RESERVED = {"SJNTEST01"}

with open(os.path.join(DIR, "kontrollliste_jahresmarke.csv"), encoding="utf-8-sig") as f:
    members = list(csv.DictReader(f, delimiter=";"))

used = set(RESERVED)
for m in members:
    while True:
        code = "SJN" + "".join(secrets.choice(ALPHABET) for _ in range(6))
        if code not in used:
            used.add(code)
            m["code"] = code
            break

out = os.path.join(DIR, "gutscheincodes.csv")
with open(out, "w", newline="", encoding="utf-8-sig") as f:
    w = csv.DictWriter(f, fieldnames=list(members[0].keys()), delimiter=";")
    w.writeheader()
    w.writerows(members)

families = OrderedDict()
for m in members:
    families.setdefault(m["email"].strip().lower(), []).append(m)
fam_out = os.path.join(DIR, "gutscheincodes_familien.csv")
with open(fam_out, "w", newline="", encoding="utf-8-sig") as f:
    w = csv.writer(f, delimiter=";")
    w.writerow(["email", "anzahl", "namen_und_codes"])
    for email, ms in families.items():
        w.writerow([email, len(ms), " | ".join(f'{m["vorname"]} {m["nachname"]}: {m["code"]}' for m in ms)])

for p in (out, fam_out):
    os.chmod(p, 0o600)
print(f"Codes: {len(members)}, eindeutig: {len({m['code'] for m in members})}")
print(f"E-Mail-Empfaenger: {len(families)}, davon mit mehreren Codes: {sum(1 for v in families.values() if len(v) > 1)}, max Codes je Adresse: {max(len(v) for v in families.values())}")
