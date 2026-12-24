# Finaler Plan: Modell-Registry und Ping-Pong im manuellen Runner

Status: zur Freigabe. Dieser PR legt nur den Plan ab; Code-Umsetzung und Deploy beginnen erst nach Christians ausdrücklicher Freigabe.

Grundlage: `origin/main` `916afb6`.

## Umfang

- Bestehendes PHP-Dashboard und Python-Runner anpassen.
- Nur der manuelle Runner ist Teil dieses Plans.
- `/opt/glm-reviewer/glm_reviewer.py` ist ein separater späterer Schritt und liegt noch nicht im Repo.
- Die Kette verwendet GLM und DeepSeek.
- Mistral kommt erst nach geklärtem Zugang hinzu; der alte Key ist verbrannt.

## Modell-Registry

- Modelldefinitionen bleiben als Code im Repo und werden nicht aus SQLite geladen.
- Für Modell-Optionen speichert das Dashboard nur An/Aus und Limits.
- Der vorhandene `runner-options`-Endpunkt liefert ausschließlich diese Werte.
- Der Runner übernimmt keine Modelldefinitionen vom Webspace.

## Limits

- Höchstens 20 Versuche pro Tag.
- Höchstens 3 Versuche pro PR, Modell und Tag.
- Das Monatsbudget ist im Panel einstellbar.
- Der zuletzt eingestellte Wert von 2 USD bleibt erhalten; 5 USD sind nur Fallback.
- Jeder Schritt der Ping-Pong-Kette zählt gegen den gemeinsamen Topf.

## Ping-Pong-Kette

1. GLM und DeepSeek führen unabhängige Reviews auf demselben Head aus.
2. Danach folgt ein eigener Gegenprüfungs-/Synthese-Schritt.
3. Kein Verdikt wird als Input weitergereicht.
4. Vor jedem Schritt wird der Head erneut geprüft.
5. Jeder Schritt zählt gegen den gemeinsamen Kostendeckel.
6. Ein Fehler stoppt die Kette.

## Sicherheit und Projektregeln

- DeepSeek prüft niemals das Repo `zeit`.
- Keine Geheimnisse im Repo, Chat oder Logs; Zugangsdaten bleiben auf Server01.
- ZEIT, GENESIS und Occasio werden nicht ohne ausdrückliche Freigabe geändert.
- Leere Modellantworten sind Fehler mit Grund, nie saubere Ergebnisse.
- Sperren im State werden nur mit Christians Wort aufgehoben.
- Zeiten werden in Europe/Berlin geführt.
- Kein direkter Commit auf `main`; Merge und Deploy nur mit Christians Freigabe.

## Tests und spätere Umsetzung

- `test-runner.py` mit Mocks und `test-phase-b.py` für Dashboard und Enqueue.
- Keine echten Modellaufrufe in Tests.
- Die spätere Umsetzung erfolgt als `vibe/`-Branch mit Draft-PR.
- Automatisches Code-Schreiben und PR-Erstellen durch Modelle ist nicht Teil dieses Plans; dafür wären separate Freigabe und ein Write-Token nötig.

## Abgrenzung dieses PR

- Nur diese Markdown-Datei.
- Kein Code, keine Dashboard- oder Runner-Änderung und kein Deploy.
