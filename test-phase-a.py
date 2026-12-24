#!/usr/bin/env python3
import json, re, subprocess, sys, time, urllib.request, urllib.parse, http.cookiejar, pathlib
secrets = json.load(sys.stdin)
app = pathlib.Path("/media/ckmaenn/SDHC/_WORKING/git-review.anondns.net/app-v1")
srv = subprocess.Popen(["php", "-S", "127.0.0.1:18099", "-t", str(app)],
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1.5)
cj = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
def req(path, data=None, headers=None, raw=None):
    r = urllib.request.Request("http://127.0.0.1:18099" + path,
        data=raw if raw is not None else (urllib.parse.urlencode(data).encode() if data else None),
        headers=headers or {})
    try:
        with op.open(r, timeout=10) as resp:
            return resp.status, resp.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()
try:
    s, b = req("/"); assert "einrichten" in b, b[:200]; print("Setup-Seite ok")
    csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', b).group(1)
    s, b = req("/", {"csrf": csrf, "code": "FALSCH", "password": "testpasswort123",
                      "password2": "testpasswort123"})
    assert "falsch oder abgelaufen" in b; print("Falscher Setup-Code abgelehnt")
    csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', b).group(1)
    s, b = req("/", {"csrf": csrf, "code": secrets["setup"],
                      "password": "testpasswort123", "password2": "testpasswort123"})
    assert "Offene Pull Requests" in b, b[:300]; print("Setup + Login ok")
    snap = (app / "data/snapshot.json").read_bytes()
    s, b = req("/?action=import", raw=snap, headers={
        "Authorization": "Bearer falsch", "Content-Type": "application/json"})
    assert s == 403, (s, b); print("Import ohne Token abgelehnt")
    s, b = req("/?action=import", raw=snap, headers={
        "Authorization": "Bearer " + secrets["sync"], "Content-Type": "application/json"})
    assert json.loads(b) == {"ok": True, "count": 5}, b; print("Import ok:", b)
    s, b = req("/")
    for needle in ["GENESIS", "#128", "zeit", "#53", "spectra", "SayHiDashBoard_v3",
                   "frisch", "veraltet"]:
        assert needle in b, needle
    print("Uebersicht zeigt 5 PRs mit Reviewer-Staenden")
    s, b = req("/?repo=zeit")
    assert "#53" in b and "#128" not in b; print("Repo-Filter ok")
    csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', b).group(1)
    s, b = req("/?action=logout", {"csrf": csrf})
    assert "Passwort" in b; print("Logout ok")
    csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', b).group(1)
    s, b = req("/", {"csrf": csrf, "password": "falsch"})
    assert "Passwort falsch" in b; print("Falsches Passwort abgelehnt")
    print("ALLE TESTS GRUEN")
finally:
    srv.terminate()
