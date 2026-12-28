#!/usr/bin/env python3
"""Runner-Tests mit Mocks. Keine echten GitHub-/Modellaufrufe, keine Kosten."""
import datetime, glob, json, os, pathlib, tempfile, unittest, urllib.error

TMP = tempfile.mkdtemp(prefix="runner-test-")
os.environ["GLM_VAR"] = TMP
os.environ["GLM_ETC"] = TMP
import runner

DIFF = ("diff --git a/app.php b/app.php\n--- a/app.php\n+++ b/app.php\n"
        "@@ -1 +1 @@\n-$x = 1;\n+$x = 2; // password = 'geheim123456'\n"
        "diff --git a/.env b/.env\n--- a/.env\n+++ b/.env\n@@ -1 +1 @@\n-A=1\n+A=2\n")
SHA = "e2038af0000000000000000000000000000000"
JOB = {"id": 1, "repo": "spectra", "number": 3, "head_sha": SHA, "model": "glm"}


class RunnerTest(unittest.TestCase):
    def setUp(self):
        self.gemeldet = []
        runner.melden = lambda job_id, ok, **f: self.gemeldet.append((job_id, ok, f))
        runner.github = lambda pfad, diff=False: (
            DIFF if diff else {"head": {"sha": SHA},
                               "user": {"login": "kbarbel640-del"},
                               "title": "Test-PR"})
        runner.ollama_bereit = lambda: None
        runner.deepseek_bereit = lambda: None
        runner.ollama = lambda prompt, denken=None: ("Keine Probleme gefunden.", 0.0002, 1000, 50)
        runner.deepseek_fragen = lambda prompt: ("Fund: x", 0.0004, 1000, 60)
        state = pathlib.Path(TMP) / "state_v2.json"
        if state.exists():
            state.unlink()

    def state(self):
        return json.loads((pathlib.Path(TMP) / "state_v2.json").read_text())

    def test_erfolg_zaehlt_versuch_und_markiert(self):
        runner.bearbeiten(dict(JOB))
        job_id, ok, f = self.gemeldet[0]
        self.assertTrue(ok)
        self.assertEqual(f["verdict"], "Keine Probleme gefunden.")
        self.assertIn("Nicht geprüft: .env", f["result"])
        s = self.state()
        self.assertEqual(len(s["versuche"]), 1)
        self.assertTrue(s["versuche"][0]["manuell"])
        self.assertEqual(s["erledigt"]["kbarbel640-del/spectra#3"], SHA)

    def test_diff_tabu_und_geheimnis(self):
        text, weg = runner.diff_aufbereiten(DIFF)
        self.assertIn(".env (ausgeschlossen)", weg)
        self.assertNotIn("geheim123456", text)
        self.assertIn("[ENTFERNT]", text)

    def test_leere_antwort_zwei_versuche_ohne_sperre(self):
        stufen = []
        runner.ollama = lambda prompt, denken: stufen.append(denken) or ("", 0.0002, 1000, 0)
        runner.bearbeiten(dict(JOB))
        _, ok, f = self.gemeldet[0]
        self.assertFalse(ok)
        self.assertIn("leere Antwort", f["error"])
        self.assertEqual(stufen, ["high", "low"])
        s = self.state()
        self.assertEqual(len(s["versuche"]), 2)          # beide zaehlen gegen den Deckel
        self.assertNotIn("GLM", s["gesperrt"])           # haelt andere PRs nicht auf

    def test_zweiter_versuch_rettet_das_review(self):
        runner.ollama = lambda prompt, denken: (
            ("", 0.01, 1000, 10) if denken == "high" else ("Fund: y", 0.02, 1000, 20))
        runner.bearbeiten(dict(JOB))
        _, ok, f = self.gemeldet[0]
        self.assertTrue(ok)
        self.assertAlmostEqual(f["cost_usd"], 0.03)
        self.assertEqual((f["tokens_in"], f["tokens_out"]), (2000, 30))
        self.assertEqual([v["ergebnis"] for v in self.state()["versuche"]],
                         ["Fehler: leere Antwort", "ok"])

    def test_dienstfehler_sperrt_ohne_zweiten_versuch(self):
        def kaputt(prompt, denken):
            raise OSError("timed out")
        runner.ollama = kaputt
        runner.bearbeiten(dict(JOB))
        s = self.state()
        self.assertEqual(len(s["versuche"]), 1)
        self.assertIn("GLM", s["gesperrt"])

    def test_denkstufe_geht_an_ollama(self):
        import importlib
        gesendet = []
        class Antwort:
            def __enter__(self): return self
            def __exit__(self, *a): pass
            def read(self): return b'{"message": {"content": "x"}}'
        frisch = importlib.reload(runner)
        alt = frisch.urllib.request.urlopen
        frisch.urllib.request.urlopen = lambda req, timeout: gesendet.append(json.loads(req.data)) or Antwort()
        try:
            self.assertEqual(frisch.ollama("p", "low")[0], "x")
        finally:
            frisch.urllib.request.urlopen = alt
        self.assertEqual(gesendet[0]["think"], "low")

    def test_head_bewegt_kein_versuch(self):
        runner.github = lambda pfad, diff=False: (
            DIFF if diff else {"head": {"sha": "f" * 40},
                               "user": {"login": "kbarbel640-del"}, "title": "T"})
        runner.bearbeiten(dict(JOB))
        _, ok, f = self.gemeldet[0]
        self.assertFalse(ok)
        self.assertIn("Head hat sich bewegt", f["error"])
        self.assertFalse((pathlib.Path(TMP) / "state_v2.json").exists())

    def test_tagesdeckel_kein_modellaufruf(self):
        heute = datetime.date.today().isoformat()
        (pathlib.Path(TMP) / "state_v2.json").write_text(json.dumps({
            "grundstand": [], "erledigt": {}, "gesperrt": {}, "deepseek": {},
            "versuche": [{"tag": heute, "pr": "kbarbel640-del/spectra#9",
                          "sha": "x", "mit": "GLM", "kosten": 0.01,
                          "ergebnis": "ok"}] * runner.MAX_PRO_TAG}))
        gerufen = []
        runner.ollama = lambda prompt, denken=None: gerufen.append(1) or ("x", 0, 0, 0)
        runner.bearbeiten(dict(JOB))
        _, ok, f = self.gemeldet[0]
        self.assertFalse(ok)
        self.assertIn("Tageslimit", f["error"])
        self.assertEqual(gerufen, [])

    def test_optionen_steuern_deckel_und_diff(self):
        optionen = dict(runner.DEFAULT_OPTIONS, max_pro_tag=0)
        self.assertIn('Tageslimit 0', runner.grenze(
            {'versuche': []}, 'GLM', optionen=optionen))
        text, weg = runner.diff_aufbereiten(DIFF, max_zeichen=1)
        self.assertEqual(text, '')
        self.assertIn('app.php (zu lang)', weg)

    def test_optionen_pruefen(self):
        optionen = runner.optionen_pruefen(dict(
            runner.DEFAULT_OPTIONS, max_dollar_pro_monat=7.5))
        self.assertEqual(optionen['max_dollar_pro_monat'], 7.5)
        with self.assertRaises(ValueError):
            runner.optionen_pruefen(dict(runner.DEFAULT_OPTIONS, max_pro_tag=-1))

    def test_optionen_fallback_bei_fehler(self):
        alt = runner.dashboard
        runner.dashboard = lambda action, daten=None: (_ for _ in ()).throw(OSError('weg'))
        try:
            self.assertEqual(runner.optionen_laden(), runner.DEFAULT_OPTIONS)
        finally:
            runner.dashboard = alt
        with self.assertRaises(ValueError):
            runner.optionen_pruefen(dict(runner.DEFAULT_OPTIONS, max_pro_tag=1000))
        with self.assertRaises(ValueError):
            runner.optionen_pruefen(dict(runner.DEFAULT_OPTIONS, max_dollar_pro_monat=1000))

    def test_deepseek_zeit_abgelehnt(self):
        runner.bearbeiten({"id": 2, "repo": "zeit", "number": 53,
                           "head_sha": SHA, "model": "deepseek"})
        _, ok, f = self.gemeldet[0]
        self.assertFalse(ok)
        self.assertIn("Kundencode", f["error"])

    def test_ftp_env_und_zugangsdaten_nie_ans_modell(self):
        diff = ("diff --git a/ftp.env b/ftp.env\n--- a/ftp.env\n+++ b/ftp.env\n"
                "@@ -1 +1 @@\n-FTP_PASS=alt\n+FTP_PASS=synthetisch-nicht-echt-123\n"
                "diff --git a/config/credentials.json b/config/credentials.json\n"
                "--- a/config/credentials.json\n+++ b/config/credentials.json\n"
                "@@ -1 +1 @@\n-{}\n+{\"x\": 1}\n"
                "diff --git a/app.php b/app.php\n--- a/app.php\n+++ b/app.php\n"
                "@@ -1 +1 @@\n-$a = 1;\n+$a = 2; // FTP_PASS = 'synthetisch-nicht-echt-456'\n")
        text, weg = runner.diff_aufbereiten(diff)
        self.assertIn("ftp.env (ausgeschlossen)", weg)
        self.assertIn("config/credentials.json (ausgeschlossen)", weg)
        self.assertNotIn("synthetisch-nicht-echt", text)
        self.assertIn("[ENTFERNT]", text)

    def test_leere_antwort_nicht_erledigt(self):
        runner.ollama = lambda prompt, denken=None: ("", 0.0002, 1000, 0)
        runner.bearbeiten(dict(JOB))
        s = self.state()
        self.assertNotIn("kbarbel640-del/spectra#3", s["erledigt"])

    def test_berlin_zeit(self):
        self.assertEqual(runner.jetzt().tzinfo.key, "Europe/Berlin")
        s = {"versuche": [{"tag": runner.jetzt().date().isoformat(), "kosten": 0.01}]}
        tag, monat = runner.verbrauch(s)
        self.assertEqual(len(tag), 1)
        self.assertEqual(monat, 0.01)

    def test_ausstehende_melden(self):
        datei = pathlib.Path(TMP) / "review_manuell_auftrag99.json"
        datei.write_text(json.dumps({"id": 99, "ok": True, "result": "x"}))
        runner.dashboard = lambda action, daten=None: {"ok": True}
        runner.ausstehende_melden()
        self.assertFalse(datei.exists())
        self.assertEqual(len(glob.glob(str(datei) + ".gesendet-*")), 1)

    def test_ausstehende_verworfen_bei_409(self):
        datei = pathlib.Path(TMP) / "review_manuell_auftrag98.json"
        datei.write_text(json.dumps({"id": 98, "ok": True, "result": "x"}))
        def kaputt(action, daten=None):
            raise urllib.error.HTTPError("url", 409, "conflict", None, None)
        runner.dashboard = kaputt
        runner.ausstehende_melden()
        self.assertFalse(datei.exists())
        self.assertEqual(len(glob.glob(str(datei) + ".verworfen-*")), 1)

    def test_deepseek_erfolg(self):
        runner.bearbeiten(dict(JOB, model="deepseek"))
        _, ok, f = self.gemeldet[0]
        self.assertTrue(ok)
        self.assertEqual(self.state()["deepseek"]["kbarbel640-del/spectra#3"], SHA)


if __name__ == "__main__":
    unittest.main(verbosity=2)
