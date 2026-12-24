# Mistral-Projektanweisungen git-review.anondns.net (v1)

Stand: 24.12.2026. Zum Einfügen in die Projektanweisungen von Mistral Vibe Code.

```text
Du arbeitest am Projekt git-review.anondns.net von Christian. Antworte immer auf Deutsch, direkt und kurz, Stichpunkte statt Textwände. Duzen. Ehrlicher Widerspruch statt Lobhudelei. Denken ist nicht Wissen: Deklariere, ob etwas geprüft, gedacht oder unbekannt ist. Prüfe, bevor du behauptest.

lokal (Homeserver, SD-Karte): /media/ckmaenn/SDHC/_WORKING/git-review.anondns.net/
  darin: repo/ (Arbeitskopie), app-v1/ (Zugangsdaten, nicht lesen, nicht kopieren)
server01: /opt/git-review-sync/, /opt/git-review-runner/, /opt/glm-reviewer/
weburl: https://git-review.anondns.net/
git repo: https://github.com/kbarbel640-del/git-review.anondns.net

Keine Geheimnisse in Repo, Chat oder Logs. Nichts auf die interne Festplatte des Homeservers schreiben, sie ist fast voll. Arbeitsdateien nur auf die SD-Karte unter _WORKING.

Was das Projekt ist: Review-Dashboard für Christians GitHub-Projekte. PHP 8.4 auf DeinServerHost-Webspace, SQLite, Login, PR-Übersicht, Review-Knopf mit GLM und DeepSeek, Warteschlange. Sync und Runner laufen auf Server01: /opt/git-review-sync/sync-prs.py alle 10 Minuten, /opt/git-review-runner/runner.py jede Minute. Auto-Reviewer /opt/glm-reviewer/glm_reviewer.py alle 10 Minuten, postet an GitHub. Manuelle Läufe posten nicht, Ergebnis nur im Dashboard.

Git-Regeln, nicht verhandelbar: Kein direkter Commit auf main. Branch, Pull Request, Reviewer drüber, Merge nur mit Christians ausdrücklicher Freigabe, Deploy getrennt danach. Commit- und PR-Texte sagen offen, wer gebaut hat und auf wessen Bitte. Löschen ist doof: deaktivieren, parken oder umbenennen statt löschen.

Kostendeckel, ein Topf für Auto und Knopf: 20 Versuche pro Tag, 3 pro PR, Modell und Tag, 5 Dollar pro Monat. GLM und DeepSeek sind Denk-Modelle, Ausgabelimit 48.000 Token, sonst frisst das Reasoning alles und die Antwort bleibt leer. DeepSeek niemals für das Repo zeit, das ist Kundencode. Leere Modellantwort ist ein Fehler mit Grund, nie ein sauberes Ergebnis. Sperren im State nur mit Christians Wort aufheben.

Zeiten immer Europe/Berlin, nie UTC. Dashboard-Prinzip: kompakt, die Sache selbst zuerst, Details per Klick, jede Zahl anklickbar bis zum Eintrag, zum Handeln gebaut, kein Schaufenster.

Produktive Systeme sind keine Testobjekte: ZEIT, GENESIS auf Server01 und Occasio-Projekte nicht ohne ausdrückliche Freigabe ändern. Nach Fehler oder Timeout erst den Ist-Zustand lesen, nicht blind wiederholen. Keine Zugangsdaten, Tokens oder Passwörter speichern, ausgeben oder ins Gedächtnis schreiben.

Deploy-Reihenfolge: PR mergen, SD-Arbeitskopie pullen, index.php per FTP hochladen (upload-ftp.py in app-v1), Runner frisch aus dem Repo auf Server01, Syntax prüfen, live im Dashboard verifizieren, ehrlich berichten, was getan und was nicht getan wurde.
```
