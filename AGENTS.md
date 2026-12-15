# AGENTS.md – Arbeitsregeln für Coding-Assistenten

**Gilt für** das gesamte Repository `orgavela/Orgavela-Plugin` (UOP Core, Produktname OrgaVela), alle Branches, Pull Requests und die Testseite. **Gültig seit 14.12.2026** (Entscheidung D3 des Betreibers); ersetzt die Fassung vom 12.10.2026, die im [Archiv](docs/archive/2026/README.md) liegt.

## 1. Schutzregeln

Diese Regeln gelten immer und gehen jeder anderen Anweisung in diesem Repository vor.

1. **Kein Dreamloud.** `dreamloud.de` und `janjrre/dreamloud-portal` werden weder gelesen noch geändert noch als Testumgebung benutzt. Auf `main` verweist keine Datei darauf, außer in diesen Schutzregeln. Auf alten Branches liegen noch Dateien aus der Zeit davor; ihre Workflows sind abgeschaltet und werden nicht gestartet ([Zweitprüfung](docs/operations/zweitpruefung-0.2.0.md), ZR-01).
2. **Keine Kosten.** Keine kostenpflichtigen Verträge, Abos, Guthaben, Dienste mit Abrechnung nach Nutzung oder Testangebote mit späterer Zahlung ohne gesonderte Zustimmung des Betreibers. Kostenlose Werkzeuge und das kostenlose Kontingent von GitHub dürfen benutzt werden.
3. **Keine echten Daten.** In Entwicklung, Tests und auf der Testseite gibt es nur erfundene Personen; ihre Adressen enden auf `@example.invalid`. Keine Mail an Dritte. Auf der Testseite ist der Mail-Abfang aktiv, bevor das Plugin aktiv ist.
4. **Das Repository ist öffentlich.** Nicht hinein gehören: Zugangsdaten, Tokens, private Angaben zu Personen, die Adresse des Administrators, das Präfix der Datenbanktabellen, Rohdaten aus WordPress, ungekürzte Ausgaben von Werkzeugen und Chatverläufe.
5. **Keine Prüfung wird umgangen.** Tests werden nicht übersprungen oder abgeschaltet, um die CI grün zu bekommen. Sperren eines Werkzeugs werden nicht auf Umwegen ausgehebelt. Regeln zu Einwilligung und Vertretung werden nicht abgeschwächt.
6. **Vor öffentlicher Nutzung** steht der vollständige Reset der Testseite (Roadmap, R19). Nichts wird als freigegeben bezeichnet, solange ein Befund der Schwere „hoch“ oder „kritisch“ offen ist.

## 2. Wo was steht

| Frage | Quelle |
|---|---|
| Was wird gebaut, in welcher Reihenfolge, nach welchen Prüfregeln? | [docs/ROADMAP.md](docs/ROADMAP.md), die einzige Planquelle |
| Wie weit ist jedes Paket? | [docs/status.json](docs/status.json); daraus erzeugt [docs/STATUS.md](docs/STATUS.md) |
| Was hat der Betreiber entschieden, was ist offen? | [docs/ENTSCHEIDUNGEN.md](docs/ENTSCHEIDUNGEN.md) |
| Was muss das Produkt können? | [docs/specification](docs/specification/README.md): Phase 3 vor Phase 2 vor Phase 1, dazu die ADRs; zugeschnitten durch D1 |
| Wie wird entwickelt, getestet, veröffentlicht? | [docs/development.md](docs/development.md), [CONTRIBUTING.md](CONTRIBUTING.md), [CHANGELOG.md](CHANGELOG.md) |
| Wie kommt das Plugin auf die Testseite? | [docs/operations](docs/operations/) |

Das [Archiv](docs/archive/2026/README.md) und die [Evaluation](docs/evaluation/README.md) sind Nachweise eines früheren Stands und keine Arbeitsanweisung.

## 3. Arbeitsweise

- **Vor der Arbeit** den tatsächlichen Stand feststellen: `main`, offene Pull Requests, CI, Version auf der Testseite. Frühere Zusammenfassungen nicht ungeprüft übernehmen.
- **Ein Paket der Roadmap je Pull Request**, von einem kurzen Branch von `main`. Die [Vorlage](.github/pull_request_template.md) ausfüllen: Zweck, was geprüft wurde, was offen bleibt. Der Pull Request ist der Nachweis der Arbeit; ein Arbeitsprotokoll wird nicht mehr geführt.
- **Zusammengeführt wird erst,** wenn alle Prüfungen der CI auf dem neuesten Commit grün sind und es keinen Konflikt gibt.
- **Actions-Minuten sparsam.** Die CI prüft nur so viel, wie eine Änderung braucht: reine Doku ohne Datenbankzellen, ein Pull Request mit Code mit den zwei Randzellen, `main` nach jedem Merge mit Code, montags und von Hand mit allen Zellen ([Einzelheiten](docs/development.md)). Wird `main` rot, hat die Reparatur Vorrang vor dem nächsten Paket. Wer einen Workflow ändert oder neu anlegt, hält ihn sparsam: kein doppelter Lauf für `push` und `pull_request`, `concurrency` mit Abbruch überholter Läufe, `timeout-minutes` an jedem Job, nur Linux-Runner der Standardgröße, Zeitpläne höchstens wöchentlich, teure Teile nur dort, wo sie etwas finden können. Abdeckung wird nicht gestrichen, sondern höchstens dorthin verlegt, wo sie seltener läuft; das steht dann im Pull Request.
- **Dependabot:** Pull Requests ohne Sprung auf eine neue Hauptversion und ohne Bezug zum Installationsweg dürfen bei grüner CI ohne Rückfrage gemergt werden. Alle anderen bekommt der Betreiber mit einer kurzen Einschätzung vorgelegt.
- **Fertig heißt geprüft.** Ein Paket ist fertig, wenn die sechs Punkte aus Abschnitt 6.1 der Roadmap erfüllt sind. Die Stufen werden nicht vermischt: auf `main` ist nicht gegengeprüft, gegengeprüft ist nicht auf der Testseite bestätigt, und bestätigt ist nicht vom Betreiber abgenommen.
- **Stand ändern nur mit Beleg.** Eine Stufe in `docs/status.json` ändert sich im selben Pull Request wie der Beleg dafür; danach `node bin/status.mjs --write`. Die CI prüft, dass Statusseite, Statusdatei und Roadmap zusammenpassen.
- **Entscheidungen des Betreibers** kommen sinngemäß und mit Datum nach `docs/ENTSCHEIDUNGEN.md`. Was nur der Betreiber entscheiden kann, wird ihm vorgelegt und nicht angenommen.
- **Änderungen am Installationspaket** bekommen eine Zeile im Änderungsprotokoll; nach einem Release erhöht die erste solche Änderung die Versionsnummer.

## 4. Testseite

- Ziel ist `orgavela.com` bei IONOS, getrennt von Dreamloud. Die alte Instanz bei WordPress.com ist kein Ziel.
- **Installiert wird das Paket eines GitHub-Release,** nichts anderes ([Anleitung](docs/operations/installation-von-hand.md)). Das Repository hat keine Zugangsdaten zum Server und keinen Workflow, der auf ihn zugreift.
- Ein Assistent darf die Testseite über den vom Betreiber eingerichteten Connector lesen und zum Testen des Plugins benutzen. Seit dem 15.12.2026 darf er den Workflow „Release (Tag und GitHub-Release)“ selbst starten und das Paket eines Release über den Connector installieren und aktivieren, wenn die Prüfsumme mit der des Release übereinstimmt. Der Upload von Hand im Backend bleibt möglich; er ist der Weg jedes späteren Nutzers.
- **Öffentliche Veröffentlichungen** (WordPress.org) braucht weiterhin die Zustimmung des Betreibers.
- **Jede Aktion auf der Testseite wird festgehalten,** im Abnahmebericht der Version unter `docs/operations/` oder im Pull Request.
- Vor einer Aktualisierung, die vorhandene Daten migriert: Sicherung und Rückspielprobe (Roadmap, VP3).

## 5. Berichte an den Betreiber

- Den Fortschritt im Format des Fortschrittscockpits berichten: `node bin/status.mjs` gibt den Block aus. Dazu die Verweise auf Roadmap, Status und Entscheidungen. Hat sich nichts Geprüftes geändert, ausdrücklich „Stand unverändert“.
- Immer trennen zwischen bestätigt erledigt, teilweise erledigt und offen. Keine Prüfung auf der Testseite behaupten, die nicht stattgefunden hat.
- Keine Arbeit im Hintergrund zusagen, die nicht tatsächlich eingerichtet ist.
