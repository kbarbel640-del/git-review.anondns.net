# git-review — Plan Phase B: Review-Knopf mit GLM (v1)

Stand: 24.12.2026, nachts. Nur Plan, nichts gebaut.

## Ausgangslage, geprüft auf Server01

Der GLM-Reviewer läuft schon automatisch alle 10 Minuten, Schalter
`/etc/glm-reviewer/AKTIV` ist an. Er prüft GENESIS, zeit, SayHiDashBoard_v3
und spectra mit `glm-5.3-flash:cloud`, postet seine Reviews als Kommentar
an GitHub und hat inzwischen harte Deckel: höchstens 5 Versuche pro Tag,
2 pro PR und Tag, 1 Dollar pro Monat, Diff höchstens 60.000 Zeichen.
DeepSeek ist als zweites Modell im selben Skript verdrahtet.
Bekannter Fehlerfall: spectra #1 lieferte bei GLM und DeepSeek eine leere
Antwort und wurde gesperrt. Das ist ein Testfall, kein Rätsel für später.

Konsequenz: Der Knopf darf keine zweite, parallele Review-Maschine werden.
Sonst zahlen wir doppelt, kommentieren doppelt und die Deckel stimmen nicht.

## Bauart

1. **Knopf im Dashboard**, in jeder PR-Zeile: „GLM-Review starten“.
   Deaktiviert mit Grund, wenn derselbe Head heute schon geprüft wurde,
   ein Auftrag läuft oder der Tagesdeckel voll ist.
2. **Warteschlange** in der Dashboard-Datenbank: Auftrag mit Repo, PR-Nummer,
   Head-Commit, Modell, Status (wartet, läuft, fertig, fehlgeschlagen),
   Zeitstempel und Fehlgrund.
3. **Runner auf Server01**, eigener kleiner Dienst neben dem Sync, pollt
   jede Minute die Warteschlange über denselben Token-Weg wie der Sync.
   Er übernimmt die Diff-Aufbereitung und den Ollama-Aufruf aus dem
   bestehenden Reviewer, statt sie neu zu erfinden.
4. **Gemeinsamer Deckel:** Manuelle Läufe zählen in dieselbe State-Datei
   und dieselben Limits wie die automatischen. Eine Sperrdatei verhindert,
   dass Auto-Reviewer und Runner gleichzeitig denselben PR anfassen.
5. **Ergebnis nur im Dashboard:** Rohtext des Reviews, Verdikt-Zeile,
   Dauer, Tokenverbrauch und geschätzte Kosten, anklickbar aus der PR-Zeile.
   Kein Kommentar an GitHub in Phase B, das bleibt Phase D mit Freigabe.
6. **Head-Prüfung vor dem Lauf:** Hat sich der PR seit dem Klick bewegt,
   bricht der Auftrag mit sichtbarem Grund ab, statt einen alten Stand
   zu prüfen und als frisch zu verkaufen.

## Ablauf

Klick → Auftrag wartet → Runner übernimmt, Status läuft → Diff holen,
geheimnistragende und generierte Dateien raus, 60.000-Zeichen-Grenze mit
ehrlichem Abbruch → GLM prüft → Ergebnis zurück ins Dashboard →
PR-Zeile zeigt Verdikt und Zeitpunkt, Klick öffnet den vollen Text.

Fehler werden als fehlgeschlagen mit Grund angezeigt, nie als sauber.
Leere Modellantwort zählt als Versuch gegen den Tagesdeckel, wie bisher.

## Tests vor dem Scharfschalten

1. Erster Lauf an einem Doku-PR (spectra #3), Ergebnis und Kosten prüfen.
2. Zweiter Lauf an einem Code-PR (GENESIS #128 oder SayHiDashBoard_v3 #2).
3. Doppelklick und zweiter Klick auf denselben Head: kein zweiter Lauf.
4. spectra #1 als bekannter Fehlerfall: ehrliche Fehlermeldung statt Hänger.
5. Deckel-Test: bei vollem Tageslimit ist der Knopf aus, mit Grund.

## Entscheidungen für Christian

1. **Auto-Reviewer:** weiter automatisch kommentieren lassen, oder ab
   Phase B nur noch per Knopf prüfen? Empfehlung: Auto an lassen, Knopf
   ist für gezielte Re-Reviews und neue Heads zwischendurch.
2. **Deckel:** manuelle Läufe teilen sich die bestehenden Limits
   (5 Versuche/Tag, 1 Dollar/Monat), Empfehlung ja, ein Topf, ehrliche Zahl.
3. **DeepSeek-Knopf** gleich mitbauen, wo er im Reviewer schon verdrahtet
   ist, oder erst GLM allein beweisen? Empfehlung: erst GLM, Phase C danach.

## Entscheidungen (Christian, 24.12.2026)

1. Auto-Reviewer bleibt an, Knopf zusätzlich.
2. Manuelle Läufe zählen in denselben Kostendeckel („sonst brauche ich
   doch kein Limit“): 5 Versuche/Tag, 2 pro PR/Tag, 1 Dollar/Monat.
3. DeepSeek-Knopf gleich mitbauen („Ja klar“), nicht erst GLM allein.
   Ausnahme wie im Auto-Reviewer: DeepSeek prüft zeit nicht (Kundencode).

## Gebaut (Branch feat/phase-b-review-knopf, noch nicht gemergt/deployed)

- Dashboard: Warteschlange in SQLite, GLM- und DeepSeek-Knopf je PR-Zeile,
  deaktiviert mit Grund bei laufendem Auftrag für denselben Head+Modell
  und bei DeepSeek/zeit, Ergebnis-Detailseite, Zeiten Europe/Berlin.
  Runner-Endpunkte `claim` und `job-result`, token-geschützt wie Import
  (X-Sync-Token).
- Runner (`runner.py`): holt einen Auftrag, prüft Head, Diff-Aufbereitung,
  Prompt, Preise und Deckel aus dem Auto-Reviewer übernommen, gleiche
  State-Datei und Sperrdatei, Versuch wird vor der Anfrage gezählt,
  leere Antwort = fehlgeschlagen und Sperre wie beim Auto-Reviewer.
  Kein GitHub-Kommentar.
- Optionspanel unter `?action=options`: Läufe/Tag, Läufe pro PR/Modell/Tag,
  Monatsbudget und Diff-Länge sind einstellbar. Der manuelle Runner lädt
  die Werte; der Auto-Reviewer bleibt in diesem Branch unverändert.
- Tests: `test-phase-b.py` (23 Prüfungen gegen lokale PHP-Instanz),
  `test-runner.py` (9 Tests mit Mocks, keine echten Modellaufrufe).
- Offen: Merge, Deploy aufs Webspace und Runner-Installation auf
  Server01 (Cron jede Minute) sind Christians getrennte Entscheidungen.
  Erster echter Lauf danach an einem Doku-PR, dann Code-PR.
