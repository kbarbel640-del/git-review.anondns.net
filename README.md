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
- **Phase B gebaut, nicht gemergt/deployed** (Branch
  `feat/phase-b-review-knopf`): GLM- und DeepSeek-Knopf je PR-Zeile,
  Warteschlange in SQLite, Runner für Server01, gemeinsamer Kostendeckel
  mit dem Auto-Reviewer (der bleibt an), Ergebnis nur im Dashboard,
  DeepSeek nicht für zeit (Kundencode). Merge, Deploy und
  Runner-Installation entscheidet Christian getrennt.
  Siehe `docs/git-review-phase-b-plan-v1.md`.

## Dateien

- `index.php` — Dashboard (Login, Übersicht, Review-Knöpfe, Import- und Runner-Endpunkte)
- `runner.py` — manueller Review-Runner für Server01, kein GitHub-Kommentar
- `sync-prs.py` — Sync auf Server01, GitHub-Token bleibt dort
- `fetch-snapshot.py` — Schnappschuss von Hand holen
- `upload-ftp.py` — Dashboard per FTP auf den Webspace laden
- `test-phase-a.py` / `test-phase-b.py` — Tests gegen eine lokale PHP-Instanz
- `test-runner.py` — Runner-Tests mit Mocks, keine echten Modellaufrufe
- `docs/` — Pläne

## Optionen

Unter `?action=options` lassen sich Läufe pro Tag, Läufe pro PR/Modell/Tag,
monatliches Budget und Diff-Länge einstellen. Defaults sind 20 Läufe/Tag,
3 pro PR/Modell/Tag, 5 USD/Monat und 60.000 Zeichen. Der manuelle Runner
lädt die Werte bei jedem Auftrag. Der Auto-Reviewer auf Server01 wird durch
dieses Panel nicht verändert.

## Geheimnisse

Keine im Repo. `config.php` (nur Hashes), Zugangsdaten, Tokens und die
Datenbank sind per `.gitignore` ausgeschlossen und liegen auf dem
Webspace, auf Server01 bzw. auf der SD-Karte.
