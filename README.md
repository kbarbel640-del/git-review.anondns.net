# git-review.anondns.net

Review-Dashboard für Christians GitHub-Projekte: offene Pull Requests,
Reviewer-Stände (frisch/veraltet) und Review-Knopf mit GLM/DeepSeek.

## Stand

- **Phase A live** (24.12.2026): Login, SQLite, PR-Übersicht nur lesend
  auf dem DeinServerHost-Webspace, PHP 8.4. Kein Merge, kein Deploy,
  kein Kommentar-Posten aus dem Dashboard.
- **Sync läuft** auf Server01 alle 10 Minuten (`sync-prs.py`): holt offene
  PRs von GENESIS, zeit, spectra, SayHiDashBoard_v3 und trading und
  schiebt sie über den token-geschützten Import-Endpunkt ins Dashboard.
- **Phase B live** (24.12.2026, PR #1 gemergt und deployed):
  GLM- und DeepSeek-Knopf je PR-Zeile, Warteschlange in SQLite,
  Runner auf Server01 (Cron jede Minute), gemeinsamer Kostendeckel
  mit dem Auto-Reviewer (der bleibt an): 20 Versuche/Tag, 3 pro PR,
  Modell und Tag, 5 Dollar/Monat. GLM und DeepSeek sind Denk-Modelle,
  Ausgabelimit 48.000 Token. GLM denkt mit Stufe „high“, nach
  einer leeren Antwort einmal mit „low“. Ergebnis nur im Dashboard, DeepSeek
  nicht für zeit (Kundencode). Hängende Aufträge markiert das
  Dashboard nach 20 Minuten als Timeout-Fehlschlag.
  Siehe `docs/git-review-phase-b-plan-v1.md`.

## Dateien

- `index.php` — Dashboard (Login, Übersicht, Review-Knöpfe, Import- und Runner-Endpunkte)
- `runner.py` — manueller Review-Runner für Server01, kein GitHub-Kommentar
- `sync-prs.py` — Sync auf Server01, GitHub-Token bleibt dort
- `fetch-snapshot.py` — Schnappschuss von Hand holen
- `upload-ftp.py` — Dashboard per FTP auf den Webspace laden
- `test-phase-b.py` — Tests gegen eine lokale PHP-Instanz (Wegwerf-App)
- `test-phase-a.py` — **Warnung, kein genereller Test:** liest die echte
  `app-v1` und Geheimnisse aus stdin, nur bewusst von Hand ausführen
- `test-runner.py` — Runner-Tests mit Mocks, keine echten Modellaufrufe
- `docs/` — Pläne

## Bekannte Einschränkung

`upload-ftp.py` lädt per unverschlüsseltem FTP aus `app-v1` auf den
Webspace. Das ist die Route, die der Hoster hier hergibt; Zugangsdaten
und Dateien gehen dabei unverschlüsselt über die Leitung. Nicht
wegdiskutieren, bei Gelegenheit durch eine verschlüsselte Route ersetzen.

## Geheimnisse

Keine im Repo. `config.php` (nur Hashes), Zugangsdaten, Tokens und die
Datenbank sind per `.gitignore` ausgeschlossen und liegen auf dem
Webspace, auf Server01 bzw. auf der SD-Karte.

## Optionen: ein Topf

Das Optionspanel im Dashboard (?action=options) steuert Laeufe pro Tag,
Laeufe pro PR/Modell/Tag, Monatsbudget und Diff-Laenge. Auto-Reviewer
(/opt/glm-reviewer/glm_reviewer.py) und manueller Runner laden dieselben
Werte ueber den token-geschuetzten Endpunkt ?action=runner-options,
validieren sie mit denselben Grenzen (0-100, 0-20, 0-50 Dollar,
1.000-120.000 Zeichen) und fallen bei Fehler auf die Defaults
20 / 3 / 5 Dollar / 60.000 Zeichen zurueck, ehrlich geloggt.
