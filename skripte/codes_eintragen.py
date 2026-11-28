#!/usr/bin/env python3
"""Trägt die Gutscheincodes in das EasyVerein-Feld "San-Ju-Nen Gutscheincode" ein.

Aufruf: codes_eintragen.py <anzahl|alle> [csv-datei]
Überschreibt keine vorhandenen abweichenden Werte (werden gemeldet).
Ausgabe nur als Zahlen; Fehler/Konflikte in eintragen_fehler.csv.
"""
import csv, json, os, sys, time, urllib.error, urllib.parse, urllib.request

BASE = "https://easyverein.com/api/v2.0"
FIELD_ID = 603666432
DIR = os.path.dirname(os.path.abspath(__file__))
TOKEN = open(os.path.expanduser("~/Documents/Claude/.easyverein-token-s")).read().strip()


def call(method, path, body=None):
    url = path if path.startswith("http") else f"{BASE}/{path}"
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method, headers={
        "Authorization": f"Bearer {TOKEN}", "Content-Type": "application/json"})
    for attempt in range(4):
        try:
            with urllib.request.urlopen(req, timeout=60) as r:
                txt = r.read()
                return r.status, (json.loads(txt) if txt else None)
        except urllib.error.HTTPError as e:
            if e.code == 429 and attempt < 3:
                time.sleep(2 ** (attempt + 2))
                continue
            return e.code, e.read().decode()[:200]


def current_value(member_id):
    q = urllib.parse.urlencode({"query": "{id,value,customField{id}}", "limit": 100})
    st, d = call("GET", f"member/{member_id}/custom-fields?{q}")
    if st != 200:
        raise RuntimeError(f"lesen {st}")
    for cf in d.get("results", []):
        f = cf.get("customField")
        fid = f.get("id") if isinstance(f, dict) else (int(str(f).rstrip("/").split("/")[-1]) if f else None)
        if fid == FIELD_ID:
            return cf["id"], (cf.get("value") or "").strip()
    return None, ""


def main():
    limit = sys.argv[1] if len(sys.argv) > 1 else "3"
    src = sys.argv[2] if len(sys.argv) > 2 else "gutscheincodes.csv"
    rows = list(csv.DictReader(open(os.path.join(DIR, src), encoding="utf-8-sig"), delimiter=";"))
    if limit != "alle":
        rows = rows[:int(limit)]
    stats = {"neu": 0, "schon_korrekt": 0, "konflikt": 0, "fehler": 0, "zurueckgelesen_ok": 0}
    problems = []
    for r in rows:
        mid, code = r["easyverein_id"], r["code"]
        try:
            cf_id, val = current_value(mid)
            if val == code:
                stats["schon_korrekt"] += 1
                stats["zurueckgelesen_ok"] += 1
                continue
            if val:
                stats["konflikt"] += 1
                problems.append({"easyverein_id": mid, "problem": "anderer Wert vorhanden", "detail": val})
                continue
            if cf_id:
                st, d = call("PATCH", f"member/{mid}/custom-fields/{cf_id}", {"value": code})
            else:
                st, d = call("POST", f"member/{mid}/custom-fields", {"customField": FIELD_ID, "value": code})
            if st not in (200, 201):
                stats["fehler"] += 1
                problems.append({"easyverein_id": mid, "problem": f"HTTP {st}", "detail": str(d)})
                continue
            stats["neu"] += 1
            if current_value(mid)[1] == code:
                stats["zurueckgelesen_ok"] += 1
            else:
                problems.append({"easyverein_id": mid, "problem": "Rücklesen abweichend", "detail": ""})
        except Exception as e:
            stats["fehler"] += 1
            problems.append({"easyverein_id": mid, "problem": "Ausnahme", "detail": str(e)[:200]})
    out = os.path.join(DIR, "eintragen_fehler.csv")
    with open(out, "w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=["easyverein_id", "problem", "detail"], delimiter=";")
        w.writeheader()
        w.writerows(problems)
    os.chmod(out, 0o600)
    print(f"verarbeitet: {len(rows)}", stats, f"Probleme: {len(problems)}")
    for p in problems[:5]:
        print(" ", p["problem"], "|", p["detail"][:120] if p["problem"].startswith("HTTP") or p["problem"] == "Ausnahme" else "")


if __name__ == "__main__":
    main()
