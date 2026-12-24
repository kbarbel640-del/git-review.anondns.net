#!/usr/bin/env python3
"""Phase-B-Tests gegen eine lokale PHP-Instanz. Keine echten Modellaufrufe.

Legt eine Wegwerf-App neben diesem Skript an (test-app-phase-b/), startet
php -S und prueft: Setup, Login, Import, Optionenpanel und Runner-Optionen,
Auftrag anlegen, Doppelklick, Claim ohne/mit Token, Ergebnis zurueck,
Fehler zurueck, DeepSeek-zeit abgelehnt, Uebersicht und Detail zeigen
Status/Verdikt/Fehler.
"""
import datetime, hashlib, http.cookiejar, json, pathlib, re, shutil, sqlite3, subprocess, time
import urllib.error, urllib.parse, urllib.request

HIER = pathlib.Path(__file__).resolve().parent
APP = HIER / "test-app-phase-b"
if APP.exists():
    shutil.rmtree(APP)
(APP / "data").mkdir(parents=True)
shutil.copy(HIER / "index.php", APP / "index.php")
SETUP, SYNC = "TEST-SETUP-CODE", "test-sync-token"
(APP / "config.php").write_text(
    "<?php return ['setup_hash' => '%s', 'setup_expires' => %d, 'sync_hash' => '%s'];"
    % (hashlib.sha256(SETUP.encode()).hexdigest(), int(time.time()) + 3600,
       hashlib.sha256(SYNC.encode()).hexdigest()))

srv = subprocess.Popen(["php", "-S", "127.0.0.1:18100", "-t", str(APP)],
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1.5)
cj = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
n = 0

def check(bedingung, name):
    global n
    assert bedingung, name
    n += 1
    print("ok:", name)

def req(path, data=None, headers=None, raw=None):
    r = urllib.request.Request("http://127.0.0.1:18100" + path,
        data=raw if raw is not None else (urllib.parse.urlencode(data).encode() if data else None),
        headers=headers or {})
    try:
        with op.open(r, timeout=10) as resp:
            return resp.status, resp.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()

def csrf(body):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', body).group(1)

try:
    s, b = req("/")
    check("einrichten" in b, "Setup-Seite")
    s, b = req("/", {"csrf": csrf(b), "code": SETUP,
                     "password": "testpasswort123", "password2": "testpasswort123"})
    check("Offene Pull Requests" in b, "Setup + Login")

    snap = {"prs": [
        {"repo": "spectra", "number": 3, "title": "Umfang: Vorschlag",
         "url": "https://github.com/kbarbel640-del/spectra/pull/3", "draft": False,
         "head_sha": "e2038af0000000000000000000000000000000", "head_ref": "claude/x",
         "base_ref": "main", "author": "kbarbel640-del",
         "created_at": "2026-12-24T10:00:00Z", "updated_at": "2026-12-24T22:15:00Z",
         "reviewers": []},
        {"repo": "zeit", "number": 53, "title": "Regelmodell",
         "url": "https://github.com/kbarbel640-del/zeit/pull/53", "draft": False,
         "head_sha": "40be6590000000000000000000000000000000", "head_ref": "feat/x",
         "base_ref": "main", "author": "kbarbel640-del",
         "created_at": "2026-12-24T10:00:00Z", "updated_at": "2026-12-24T17:23:00Z",
         "reviewers": []}]}
    s, b = req("/?action=import", raw=json.dumps(snap).encode(),
               headers={"X-Sync-Token": SYNC, "Content-Type": "application/json"})
    check(json.loads(b) == {"ok": True, "count": 2}, "Import 2 PRs")

    s, b = req("/")
    check("GLM-Review" in b and "DeepSeek-Review" in b, "Beide Knoepfe je PR")
    check("DeepSeek nicht für zeit" in b, "DeepSeek-Knopf bei zeit deaktiviert mit Grund")
    check("23:15" in b, "Zeiten Europe/Berlin (22:15 UTC = 23:15)")

    s, b = req("/?action=options")
    check("Optionen" in b and 'name="max_pro_tag"' in b, "Optionenpanel")
    daten = {"csrf": csrf(b), "max_pro_tag": "7", "max_pro_pr_und_tag": "2",
             "max_dollar_pro_monat": "8.50", "max_zeichen": "50000"}
    s, b = req("/?action=options", daten)
    check("Optionen gespeichert" in b, "Optionen speichern")
    s, b = req("/?action=runner-options", raw=b"{}", headers={
        "X-Sync-Token": SYNC, "Content-Type": "application/json"})
    optionen = json.loads(b)["options"]
    check(optionen["max_pro_tag"] == 7 and optionen["max_zeichen"] == 50000,
          "Runner-Endpunkt liefert Optionen")
    s, b = req("/?action=options")
    daten["csrf"] = csrf(b)
    daten["max_pro_tag"] = "-1"
    s, b = req("/?action=options", daten)
    check("Ungültiger Wert" in b, "Ungültige Optionen abgelehnt")

    # Auftrag anlegen + Doppelklick
    s, b = req("/?action=enqueue", {"csrf": csrf(b), "repo": "spectra",
                                    "number": "3", "model": "glm"})
    check("wartet" in b, "GLM-Auftrag angelegt")
    s, b = req("/?action=enqueue", {"csrf": csrf(b), "repo": "spectra",
                                    "number": "3", "model": "glm"})
    check("läuft schon ein GLM-Auftrag" in b, "Doppelklick: kein zweiter Auftrag")

    # DeepSeek fuer zeit auch per POST abgelehnt
    s, b = req("/?action=enqueue", {"csrf": csrf(b), "repo": "zeit",
                                    "number": "53", "model": "deepseek"})
    check("Kundencode" in b, "DeepSeek-zeit per POST abgelehnt")

    # Claim ohne Token, dann mit Token
    s, b = req("/?action=claim", raw=b"{}", headers={"Content-Type": "application/json"})
    check(s == 403, "Claim ohne Token abgelehnt")
    s, b = req("/?action=claim", raw=b"{}", headers={
        "X-Sync-Token": SYNC, "Content-Type": "application/json"})
    job = json.loads(b)["job"]
    check(job and job["repo"] == "spectra" and job["model"] == "glm"
          and job["status"] == "laeuft", "Claim liefert den einen Auftrag")
    s, b = req("/?action=claim", raw=b"{}", headers={
        "X-Sync-Token": SYNC, "Content-Type": "application/json"})
    check(json.loads(b)["job"] is None, "Zweiter Claim leer (kein Doppelauftrag)")

    # Ergebnis zurueck
    s, b = req("/?action=job-result", raw=json.dumps({
        "id": job["id"], "ok": True, "result": "Keine Probleme gefunden.",
        "verdict": "Keine Probleme gefunden.", "duration_s": 12.3,
        "tokens_in": 1000, "tokens_out": 50, "cost_usd": 0.0002}).encode(),
        headers={"X-Sync-Token": SYNC, "Content-Type": "application/json"})
    check(json.loads(b)["ok"], "Ergebnis angenommen")
    s, b = req("/?action=job-result", raw=json.dumps({
        "id": job["id"], "ok": True, "result": "x"}).encode(),
        headers={"X-Sync-Token": SYNC, "Content-Type": "application/json"})
    check(s == 409, "Doppeltes Ergebnis abgelehnt")

    s, b = req("/")
    check("GLM: fertig" in b and "Keine Probleme gefunden." in b,
          "Uebersicht zeigt Status und Verdikt")
    s, b = req("/?job=%d" % job["id"])
    check("Keine Probleme gefunden." in b and "Tokens rein 1000" in b
          and "Kosten" in b, "Detail zeigt Ergebnis, Tokens, Kosten")

    # Fehlerfall: DeepSeek-Auftrag, leere Antwort
    s, b = req("/")
    s, b = req("/?action=enqueue", {"csrf": csrf(b), "repo": "spectra",
                                    "number": "3", "model": "deepseek"})
    check("wartet" in b, "DeepSeek-Auftrag angelegt")
    s, b = req("/?action=claim", raw=b"{}", headers={
        "X-Sync-Token": SYNC, "Content-Type": "application/json"})
    job2 = json.loads(b)["job"]
    s, b = req("/?action=job-result", raw=json.dumps({
        "id": job2["id"], "ok": False,
        "error": "DEEPSEEK-Review fehlgeschlagen: leere Antwort"}).encode(),
        headers={"X-Sync-Token": SYNC, "Content-Type": "application/json"})
    check(json.loads(b)["ok"], "Fehler angenommen")
    s, b = req("/")
    check("DeepSeek: fehlgeschlagen" in b and "leere Antwort" in b,
          "Uebersicht zeigt Fehler ehrlich, nicht als sauber")

    # Timeout-Recovery: Auftrag laeuft seit ueber 20 Minuten ohne Rueckmeldung
    s, b = req("/")
    s, b = req("/?action=enqueue", {"csrf": csrf(b), "repo": "spectra",
                                    "number": "3", "model": "glm"})
    check("wartet" in b, "Timeout-Test: Auftrag angelegt")
    s, b = req("/?action=claim", raw=b"{}", headers={
        "X-Sync-Token": SYNC, "Content-Type": "application/json"})
    job3 = json.loads(b)["job"]
    check(job3 and job3["status"] == "laeuft", "Timeout-Test: Auftrag laeuft")
    alt = (datetime.datetime.now(datetime.timezone.utc)
           - datetime.timedelta(minutes=30)).isoformat()
    con = sqlite3.connect(APP / "data" / "dashboard.sqlite")
    con.execute("UPDATE jobs SET started_at=? WHERE id=?", (alt, job3["id"]))
    con.commit(); con.close()
    s, b = req("/")
    check("GLM: fehlgeschlagen" in b and "Timeout, Runner hat sich nicht" in b,
          "Timeout: Uebersicht markiert haengenden Auftrag als fehlgeschlagen")

    print(f"ALLE {n} TESTS GRUEN")
finally:
    srv.terminate()
    shutil.rmtree(APP, ignore_errors=True)
