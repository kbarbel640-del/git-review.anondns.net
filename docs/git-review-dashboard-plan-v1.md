# git-review.anondns.net — Plan erste Version (v1)

Stand: 24.12.2026. Nur Plan, nichts gebaut, nichts hochgeladen.

## Ziel

Ein Dashboard, in dem Christian sieht, welche Pull Requests offen sind, wer sie auf
welchem Head-Commit geprüft hat, was dabei herauskam — und in dem er per Knopf
eine neue Prüfung mit einem gewählten Modell starten kann.

## Nicht-Ziele in v1

- Kein Auto-Merge, kein Deploy, kein Fix aus dem Dashboard heraus.
- Kein Review-Kommentar an GitHub ohne Vorschau und Christians Freigabe.
- Keine automatische Prüfung jedes neuen PR. Erst manuell, dann entscheiden.

## Architektur (Empfehlung)

Zwei Teile, weil der Webspace der falsche Ort für Schlüssel und lange Läufe ist:

1. **Dashboard** auf git-review.anondns.net: PHP 8.4, SQLite, Login.
   Zeigt PRs, Ergebnisse und Kosten, nimmt Review-Aufträge entgegen.
   Keine Modell- oder GitHub-Schlüssel im FTP-Ordner.
2. **Runner** auf Server01: dort laufen schon Ollama-Daemon und der
   GLM-Reviewer mit GitHub-Token (mode 600). Der Runner holt Aufträge aus
   dem Dashboard ab, lädt den Diff von GitHub, ruft das Modell, schreibt
   das Ergebnis zurück. Nichts davon auf der internen Platte des Homeservers;
   Arbeitsdateien auf der SD-Karte unter `_WORKING/git-review.anondns.net`.

Verworfen für v1: alles in PHP auf dem Webspace mit API-Keys dort.
Timeouts, Schlüssel auf Shared Hosting, kein lokales Ollama.

## Ansichten

1. **Übersicht** — eine kompakte Zeile pro offenem PR: Repo, Nummer und Titel,
   Head kurz, Alter, CI-Stand, Reviewer mit frisch/veraltet/offen,
   Fundzahl anklickbar bis zu den Funden, Aktion „Review starten“ mit
   Modellauswahl direkt in der Zeile.
2. **PR-Detail** — Diff-Statistik, Funde nach Schwere mit Datei und Zeile,
   Konsens-Stand, Verlauf je Head-Commit. Veraltete Verdikte stehen als
   veraltet da, nicht als sauber. Schweigen oder Limit heißt „kein Verdikt“.
3. **Läufe und Kosten** — Warteschlange, laufend, fehlgeschlagen mit Grund,
   Tageszähler und Cap je Modell, jeder Zähler anklickbar bis zum Lauf.
4. **Einstellungen** — Repos an/aus, Modelle an/aus, Caps. Nur für Christian.

## Modelle

- **Startbar im Dashboard:** GLM über Ollama auf Server01 (läuft schon,
  Limit 20 Reviews/Tag), DeepSeek, Grok. Mistral über Ollama erst, wenn
  geklärt ist, welcher Zugang dafür gilt — der alte Mistral-Key ist offen
  und gilt als verbrannt.
- **Nur angezeigt, nicht startbar:** Kilo Code, Codex, Qodo. Die reviewen
  über GitHub selbst; das Dashboard liest ihre Verdikte per GitHub-API ein
  und stellt sie neben die eigenen Läufe.
- Standard bleibt Christians Drei-Säulen-Regel: ein Modell allein ist ein
  Test, kein Konsens.

## Ablauf einer Prüfung

1. Christian wählt PR und Modell(e), Cap wird vorher geprüft.
2. Auftrag landet in der Warteschlange, Runner auf Server01 übernimmt.
3. Diff holen, generierte und geheimnistragende Dateien ausschließen,
   Größenlimit mit ehrlichem Abbruch statt stillem Kürzen.
4. Repo-eigene Review-Regeln (z. B. REVIEW.md) gehen in den Prompt.
5. Ergebnis strukturiert speichern: Schwere, Datei, Zeile, Behauptung,
   geprüft ja/nein. Derselbe Head wird nie zweimal vom selben Modell geprüft.
6. Kommentar an GitHub nur über Vorschau-Knopf mit Freigabe, offen als
   KI-Review gekennzeichnet. Merge bleibt Christians Hand auf GitHub.

## Daten

Repos, PR-Schnappschuss (Head, CI, Reviewer-Stände), Aufträge,
Ergebnisse und Funde, Modell-Konfiguration mit Caps, Audit-Log
(append-only: wer hat wann was gestartet und freigegeben).

## Sicherheit

- Login vor allem, auch vor der Übersicht. HTTPS-Zertifikat der Domain prüfen.
- Dashboard-zu-Runner über eigenes Token, gehasht gespeichert, rotierbar.
- GitHub-Token fein granuliert, nur die gewählten Repos, Lesen für PRs;
  Schreibrecht für Kommentare erst, wenn das Posten freigegeben ist.
  Ablage auf Server01, nicht im Chat, nicht auf dem Webspace, nicht auf SD.
- CSRF-Schutz, Rate-Limit auf Login und Start-Knopf.

## Bauphasen

- **Phase A:** Login, SQLite, PR-Übersicht nur lesend (Runner synchronisiert
  den Stand). Abnahme: Zahlen stimmen gegen GitHub gegengeprüft.
- **Phase B:** Warteschlange plus GLM-Lauf an einem Doku-PR, dann einem
  Code-PR. Kosten je Lauf ausgewiesen. Kein Kommentar-Posten.
- **Phase C:** DeepSeek und Grok als wählbare Modelle, Caps je Modell.
- **Phase D:** Kommentar-Vorschau und Freigabe-Posten an GitHub.

## Entscheidungen, die Christian treffen muss

1. Login nur für Christian oder auch Sebastian?
2. Start-Repos: Vorschlag GENESIS, zeit, spectra, SayHiDashBoard_v3, trading.
3. Runner auf Server01 wie empfohlen, ja oder nein?
4. GitHub-Token: vorhandenen GLM-Token-Umfang prüfen und wiederverwenden
   oder neuen fein granulierten Token nur fürs Dashboard?
5. Tages-Caps je Modell (GLM steht auf 20; DeepSeek und Grok in Euro/Tag).
6. Mistral: welcher Zugang, oder in v1 weglassen?
