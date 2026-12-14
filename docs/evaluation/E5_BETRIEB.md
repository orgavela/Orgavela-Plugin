# E5 – Betrieb und Infrastruktur (O01–O12) neu bewertet

**Stand:** 14.12.2026 | **Geprüfter Commit:** `main` = `8631d5e` | **Belegstufe:** überwiegend L1 (Dokumente, Workflows und Skripte gelesen); Live-Belege stammen aus früheren Läufen vor dem Reset und gelten nicht mehr für den aktuellen Zustand der Seite.

## Kernaussage

Der bisherige Plan hat orgavela.com wie eine Produktivumgebung behandelt. Deshalb standen schwere Betriebsnachweise (eigenes verschlüsseltes Backup, isolierter Restore, Least-Privilege-Konto) **vor** jedem Test auf der Seite. Seit Oktober ist der größte Teil der Arbeit in diese Nachweise geflossen, nicht in das Produkt.

Drei Betreiberentscheidungen ändern das grundlegend:

1. **Backups nur über IONOS** (06.12.2026).
2. **Die Testseite darf frei genutzt und jederzeit vollständig zurückgesetzt werden** (14.12.2026). Vor öffentlicher Nutzung wird sie zurückgesetzt.
3. **Keine zusätzlichen Kosten.**

Daraus folgt eine Zweiteilung jedes Betriebspakets:

- **Testphase:** nur das, was nötig ist, um sicher und nachvollziehbar auf der rücksetzbaren Seite zu testen. Der Reset ist hier das Rollback.
- **Vor öffentlicher Nutzung:** die echten Betriebsnachweise. Sie werden Gates der Roadmap kurz vor 1.0.0, nicht mehr Voraussetzung für die Entwicklung.

## Bewertung je Paket

| ID | Bisheriger Stand | Testphase (jetzt) | Vor öffentlicher Nutzung | Urteil | Aufwand |
|---|---|---|---|---|---|
| **O01** Zugriff und Isolation | teilweise; Konto hat Zugriff auf den ganzen Webspace | Vorhandener SSH-Weg mit Prüfung der Zielidentität genügt. Jede Schreibaktion prüft zuerst `home` = `https://orgavela.com` und lehnt Dreamloud-Pfade ab. | Konto auf OrgaVela begrenzen oder das Restrisiko ausdrücklich annehmen; Secrets-Inventar bestätigen. | ÜBERARBEITEN | S, Betreiber |
| **O02** Schema und Integrität | teilweise; Live-Prüfung war grün für Alpha.2 mit 29 Tabellen | Nach dem Reset gegenstandslos. Die Schema-Prüfung (`Installer::health`) läuft künftig nach jeder Testinstallation automatisch. | Schema-Prüfung auf dem Release-Kandidaten; Upgrade von der Vorversion getestet. | ÜBERNEHMEN als wiederholbare Prüfung | S |
| **O03** Backup und Restore | teilweise; eigene Pipeline beendet | Nicht nötig, der Reset ersetzt das Backup. Skripte und Workflows der eigenen Pipeline entfernen (siehe E1). | Kurzes Runbook zum IONOS-Restore; ein vom Betreiber ausgelöster Restore-Test auf der Testseite. Bisher liegt nur die Bestätigung des Betreibers vor, kein eigener Nachweis. | ÜBERARBEITEN, stark verkleinert; eigene Pipeline STREICHEN | S, Betreiber |
| **O04** Cron und Scheduler | blockiert; WP-Cron läuft nur bei Besuchen | Für Tests ausreichend. Tests, die Warteschlangen brauchen, stoßen den Lauf gezielt per WP-CLI an. | Der Vertrag enthält keine Cronjob-Funktion. Lösung in drei Teilen, siehe „O04 ohne Cronjob des Hosters“. | ÜBERARBEITEN | M |
| **O05** Mail | nicht begonnen | Entschieden: alle Mails abfangen (E0-05). Inhalte mit Mailpit in der CI prüfen. | Versand über ein im Vertrag enthaltenes Postfach, SPF/DKIM/DMARC, Testpostfach des Betreibers, Verhalten bei Fehlzustellung. | ÜBERARBEITEN | M, Betreiber |
| **O06** Sichtbarkeit und Recht | blockiert | Suchmaschinen aussperren und Testseiten nicht verlinken; nur synthetische Daten. Einfacher Zugriffsschutz ohne Zusatzkosten ist möglich. | Datenschutzerklärung, Impressum, Verarbeitungszwecke und Aufbewahrung. Das ist eine fachliche und rechtliche Aufgabe des Betreibers; das Plugin liefert die Funktionen, keine Rechtsprüfung. | ÜBERARBEITEN; rechtlicher Teil OFFEN | S + Betreiber |
| **O07** Tests auf der Live-Seite | nicht begonnen | Wird Strang E6 und danach fester Teil jedes Meilensteins: installieren, mit synthetischen Daten prüfen, zurücksetzen. | Vollständiger Durchlauf aller Hauptabläufe auf dem Release-Kandidaten. | NEU als wiederholbarer Ablauf | M–L |
| **O08** Überwachung | teilweise; tägliches Read-only-Audit | Audit an den Reset anpassen (E0-07) und auf wenige aussagekräftige Signale verkleinern. | Benachrichtigung bei Fehlern und festgelegte Reaktion. | ÜBERARBEITEN | S |
| **O09** CI und Integration | teilweise | CI auf `main` ist grün. Die Integration des Produktcodes wird in E4 bewertet. Der Nutzen von CircleCI neben GitHub Actions wird in E1 bewertet. | Alle Pflichtprüfungen grün auf dem Release-Commit. | ÜBERNEHMEN; Umfang in E1/E4 | – |
| **O10** Update und Rollback | nicht begonnen; die Deploy-Workflows können nur erstmalig installieren, verweigern das Überschreiben **und laufen in diesem Repository gar nicht** (siehe „Kein funktionierender Installationsweg“) | Für Tests: Installationsweg neu aufsetzen, sodass er das Paket aus der CI desselben Commits nimmt und auf der Testseite eine vorhandene Version ersetzen kann, mit Prüfsumme und Zielprüfung. Rollback ist der Reset. | Normaler WordPress-Update-Weg mit ZIP; Migrationen nur vorwärts; Update von jeder veröffentlichten Vorversion getestet; vor dem Update ein Provider-Backup. | NEU | M–L |
| **O11** Dokumentation und Abnahme | nicht begonnen | – | Kurzes Handbuch für Verwalter, Abnahmeszenarien, benannte Prüfer. | NEU, spät in der Roadmap | M–L |
| **O12** Release-Prozess | nicht begonnen | Versionierung, Tags und Änderungsprotokoll einführen (siehe E1); Vorabversionen für Tests. | Freigabe-Checkliste und datierte Entscheidung. | NEU | M |

## Kein funktionierender Installationsweg

Beide Deploy-Workflows auf `main` (`deploy-orgavela-ssh.yml`, `deploy-orgavela-sftp.yml`) sind an den früheren Repository-Namen gebunden:

- Zeile 34 beider Dateien lässt den Lauf nur zu, wenn das Repository `janjrre/Projekt-Wordpress-Plugin` heißt. Im jetzigen Repository `orgavela/Orgavela-Plugin` wird der Job übersprungen.
- Das Installationspaket wird nicht aus der CI des aktuellen Commits genommen, sondern von einem Branch `staging/uop-plugin-package` des früheren Repositorys heruntergeladen (Zeilen 128 und 153).
- Das Hilfsskript `bin/dispatch-orgavela-workflow.sh` verweist ebenfalls dreimal auf den früheren Namen.
- Die Auslöserdateien unter `.github/deploy-requests/`, die `AGENTS.md` als Weg nennt, gibt es auf `main` nicht.

Folge: Aus diesem Repository lässt sich derzeit **keine** Version auf orgavela.com installieren. Auf welchem Weg Alpha.2 seinerzeit installiert wurde, habe ich nicht nachgeprüft; vermutlich vor dem Umzug des Repositorys. `AGENTS.md` beschreibt den Weg noch als gültig.

Das ist für die Testphase der wichtigste Betriebsbefund, denn E6 und jede spätere Prüfung auf der Testseite hängen daran. Die Korrektur ist klein (Aufwand S–M) und gehört an den Anfang der Roadmap: Paket in der CI bauen, Prüfsumme desselben Laufs verwenden, Zielidentität prüfen, vorhandene Version auf der Testseite ersetzen dürfen.

## Was wegfällt

- **Die gesamte eigene Backup-Pipeline:** Capture, Verschlüsselung, TLS-Brücke, Release-Transport, Restore-Proben. Betroffen sind die Workflows und Skripte unter `scripts/ci/` einschließlich `production_backup` sowie die zugehörigen Dokumente. Die genaue Liste steht in E1.
- **Die Nachweise „isolierter Restore echter Daten“ und „Least Privilege vor jedem Test“** als Voraussetzung für Tests. Sie bleiben, verkleinert, Gates vor der öffentlichen Nutzung.
- **Die automatische Sperre gegen Falschfreigaben** (`orgavela-operations-closeout-check.py` mit eigenem Workflow) ist an das bisherige Zählmodell gebunden. Sie wird mit der neuen Roadmap ersetzt oder entfernt (Entscheidung in E7).

## Was neu dazukommt

| Thema | Grund |
|---|---|
| **Reset-Runbook und Gate „vollständiger Reset vor öffentlicher Nutzung“** | Vorgabe des Betreibers; verhindert, dass Testdaten oder fehlerhafte Tabellen in den öffentlichen Betrieb gelangen. |
| **Testinstallation mit Ersetzen** | Ohne sie lässt sich auf der Testseite jede Version nur einmal installieren. |
| **Mail-Abfang als fester Bestandteil der Testseite** | Verhindert Versand an Dritte während aller Tests. |
| **Deinstallation mit Datenlöschung** | Für einen sauberen Zustand ohne vollständigen Reset; außerdem eine übliche Erwartung an WordPress-Plugins. Ob und wie Daten gelöscht werden, ist eine Scope-Frage (siehe E2). |

## Fragen an den Betreiber (fließen in D1 und die Roadmap ein)

1. Enthält der IONOS-Vertrag von orgavela.com eine **Cronjob-Funktion** ohne Aufpreis?
2. Enthält er ein **Postfach** mit SMTP-Zugang, das später für den Versand genutzt werden kann?
3. Wie wird der **Reset** ausgelöst, und welcher Zustand gilt danach?
4. Teilt sich orgavela.com den Webspace oder das SSH-Konto mit anderen Seiten? Falls ja, bleibt die Zielprüfung vor jeder Aktion zwingend.

## Antworten des Betreibers (14.12.2026) und Folgen

| Frage | Antwort | Folge |
|---|---|---|
| Cronjob-Funktion im IONOS-Vertrag? | Nein | Siehe „O04 ohne Cronjob des Hosters“. |
| Postfach mit SMTP? | Kann eingerichtet werden | O05 ist ohne Mehrkosten lösbar. Einrichtung erst vor der öffentlichen Nutzung; bis dahin bleibt der Mail-Abfang aktiv. |
| Wie wird zurückgesetzt? | Der Betreiber deinstalliert die Website selbst und setzt sie neu auf | Siehe „Reset durch Neuaufsetzen“. |
| Teilt sich orgavela.com den Webspace? | Nein | O01 wird einfacher. Die Prüfung der Zielidentität vor jeder Schreibaktion bleibt trotzdem, weil sie nichts kostet. |

### O04 ohne Cronjob des Hosters

Urteil für O04: **ÜBERARBEITEN**, Aufwand M. Drei Maßnahmen, alle kostenlos:

1. **Regel für den Code:** Die Richtigkeit darf nie davon abhängen, dass ein Hintergrundlauf pünktlich kommt. Fristen (Ablauf eines Angebots, eines Bestätigungslinks, einer Vertretung) werden beim Zugriff geprüft, nicht erst durch einen Aufräumlauf. Mails, auf die jemand wartet (Bestätigung, Angebot), werden unmittelbar nach dem Speichern angestoßen; der Hintergrundlauf ist nur die Absicherung. Ob der vorhandene Code das schon so hält, prüft E4.
2. **Taktgeber:** Ein geplanter Lauf in GitHub Actions ruft in festem Abstand die Cron-Adresse von WordPress auf. Das ist für öffentliche Repositories kostenlos, aber nicht minutengenau; wegen Maßnahme 1 reicht das. Eingerichtet wird er erst zur öffentlichen Nutzung. Ein fremder Cron-Dienst wäre die Alternative, bringt aber einen weiteren Anbieter ins Spiel.
3. **Anzeige:** Site Health meldet, wenn Aufgaben überfällig sind oder die Warteschlange nicht läuft (deckt auch F2-01 und F2-13 aus E3 ab).

### Reset durch Neuaufsetzen

Der Reset entfernt die gesamte WordPress-Installation, also auch Einstellungen, den Mail-Abfang und meinen Zugang. Daraus folgt:

- Es braucht eine kurze, wiederholbare Anleitung „Testseite nach Reset einrichten“ (Teil von E0-04): Suchmaschinen aussperren, Mail-Abfang installieren, Zugang für die Tests anlegen, erst danach das Plugin installieren.
- **Reihenfolge ist Pflicht:** Der Mail-Abfang wird vor dem Plugin installiert und geprüft. Ohne aktiven Abfang wird auf der Testseite nichts ausgelöst, was Mails versenden kann.
- Das tägliche Audit muss den Zustand „WordPress vorhanden, Plugin nicht installiert“ als erwarteten Grundzustand kennen (E0-07).
- Der letzte Reset vor der öffentlichen Nutzung ist ein Gate der Roadmap. Danach wird nur noch der freigegebene Stand installiert.

## Grenzen dieser Bewertung

- Der aktuelle Zustand von orgavela.com ist wegen der IONOS-Störung und ohne eigenen Zugang nicht geprüft.
- Vertragsinhalte bei IONOS (Cron, Postfach, Backup-Aufbewahrung) sind nicht eingesehen.
- GitHub-Environments und Secrets sind über die Schnittstelle dieser Sitzung nicht lesbar.
