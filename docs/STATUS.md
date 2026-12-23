# Status

<!-- Erzeugt aus docs/status.json mit: node bin/status.mjs --write. Nicht von Hand ändern. -->

**Stand:** 23.12.2026. Plan: [Roadmap](ROADMAP.md). Entscheidungen: [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md). Quelle dieser Seite: [`status.json`](status.json).

Jedes Paket der Roadmap durchläuft vier Stufen: *offen*, *auf `main`* (Pull Request gemergt, CI grün), *gegengeprüft* (unabhängige Zweitprüfung ohne hohen Befund), *auf der Testseite bestätigt*. Eine Version ist fertig, wenn alle ihre Pakete die letzte Stufe haben und der Betreiber sie abgenommen hat. Eine Ausnahme für ein Paket gibt es nur mit einer Entscheidung des Betreibers; sie steht mit Begründung bei der Version. Einen Gesamtprozentsatz gibt es nicht.

## Kurzfassung

**V1-Fortschrittscockpit, Stand 23.12.2026**
- Versionen abgenommen: 2 von 8 vor 1.0.0. In Arbeit: 0.4.0 „Anmelden“.
- Pakete von 0.4.0: 0 von 6 auf `main`, 0 gegengeprüft, 0 auf der Testseite bestätigt.
- Alle Pakete bis 1.0.0: 16 von 43 auf `main`, 16 gegengeprüft, 13 auf der Testseite bestätigt.
- Freigabeprüfungen R01–R19: 0 von 19 bestanden.
- Auf der Testseite aktiv: UOP Core 0.3.0-alpha.2.
- Blocker: Der Hoster stößt geplante Aufgaben nur unregelmäßig an (Einrichtung durch den Betreiber, spätestens 0.9-A).
- Nächster Schritt: 0.4.0 „Anmelden“ mit Paket 0.4-A. Es geht erst weiter, wenn der Betreiber es sagt; der angefangene Stand liegt zurückgestellt auf einem Branch.

## Überblick

| Version | Name | Pakete | auf `main` | gegengeprüft | auf der Testseite bestätigt | abgenommen |
|---|---|---|---|---|---|---|
| 0.2.0 | Fundament | 9 | 9 | 9 | 7 | ja |
| 0.3.0 | Einrichten | 7 | 7 | 7 | 6 | ja |
| 0.4.0 | Anmelden | 6 | 0 | 0 | 0 | nein |
| 0.5.0 | Plätze und Gäste | 3 | 0 | 0 | 0 | nein |
| 0.6.0 | Verwalten | 5 | 0 | 0 | 0 | nein |
| 0.7.0 | Datenschutz | 3 | 0 | 0 | 0 | nein |
| 0.8.0 | Härtung (Beta 1) | 5 | 0 | 0 | 0 | nein |
| 0.9.0 | Betriebsreife (Beta 2) | 5 | 0 | 0 | 0 | nein |

## 0.2.0 – Fundament

Release: v0.2.0-alpha.2 (Vorabversion) auf Commit a42f1d9; zuvor v0.2.0-alpha.1 auf 1b87639.

**Vom Betreiber abgenommen am 23.12.2026.** Ohne Bestätigung auf der Testseite: 0.2-A (wirkt im Repository); 0.2-H (läuft in der CI).

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.2-A | Repository absichern und aufräumen | gegengeprüft | PR 84, 89, 92; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md, Abschnitt 6 mit Nachtrag vom 15.12.2026 | main ist geschützt, Geheimnis-Scan und Dependabot sind aktiv. Die Zweitprüfung hielt das Paket für nicht vollständig geliefert, solange ZR-01 bis ZR-04 offen waren. Der Betreiber hat sie am 15.12.2026 erledigt. Nachgelesen: Im Repository gibt es nur noch main, die Regel für Versions-Tags ist aktiv, CircleCI legt für Pushes keinen Lauf mehr an. Dass das frühere Environment gelöscht und das Passwort beim Hoster geändert ist, lässt sich nicht abfragen und beruht auf der Angabe des Betreibers. |
| 0.2-B | Installationsweg und Anleitung für die Testseite | auf der Testseite bestätigt | PR 88, 95, 99; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md | Installation von Hand statt über einen Workflow (Betreiberentscheidung). Auf der Testseite am 14.12.2026 durchgespielt; Anleitungen nach der Zweitprüfung berichtigt. |
| 0.2-C | Bestandsaufnahme der Testseite | auf der Testseite bestätigt | PR 100; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md | Mindestanforderungen erfüllt. Offen: Zeitsteuerung des Hosters (ZR-05), Bestätigung zur Testmail, temporäres Verzeichnis. |
| 0.2-D | Versionierung und Release | auf der Testseite bestätigt | PR 88, 101; Release v0.2.0-alpha.1; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md | Paket des Release auf der Testseite installiert, Prüfsumme gleich. Die CI prüft jetzt, dass eine veröffentlichte Versionsnummer nicht für ein geändertes Paket weiterbenutzt wird. Offen: Schutz der Tags bei GitHub (ZR-04, Betreiber). |
| 0.2-E | Installation und Migration | auf der Testseite bestätigt | PR 90; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md | Aktivierung, Tabellen und Website-Zustand auf der Testseite bestätigt (0.2.0-alpha.1). Korrekturen zu ZD-03 und ZD-11 sind mit 0.2.0-alpha.2 seit dem 15.12.2026 auf der Testseite installiert, ZD-04 folgt mit 0.3.0. |
| 0.2-F | Warteschlange | auf der Testseite bestätigt | PR 91, 93; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md und docs/operations/abnahme-0.3.0-testseite.md, Abschnitt 4 | Bibliothek geladen und Anzeige im Website-Zustand auf der Testseite bestätigt (0.2.0). Zustellung bestätigt am 16.12.2026 mit 0.3.0-alpha.1: Sechs Ereignisse lagen in der Warteschlange und wurden in einem von Hand angestoßenen Lauf zugestellt. Der regelmäßige Anstoß durch den Hoster fehlt weiter (Blocker). |
| 0.2-G | Rechte | auf der Testseite bestätigt | PR 94; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Auf der Testseite sind die fünf Rollen nach der Aktivierung bestätigt und seit dem 16.12.2026 der Wechsel auf den Stand der Rechte 3 (Hochladerecht der beiden Leitungsrollen). Am 23.12.2026 bestätigt: Zuständigkeit vergeben und entziehen, Vertretung einrichten, eine Befugnis entziehen, Ablehnungen über der Schutzstufe. Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |
| 0.2-H | Rechte-Testmatrix | gegengeprüft | PR 96; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md | Wächst mit jeder Version. Die Matrix läuft in der CI, nicht auf der Testseite. |
| 0.2-I | Grundlagen: Sprache, Deinstallation, Hintergrundläufe | auf der Testseite bestätigt | PR 98; Zweitprüfung docs/operations/zweitpruefung-0.2.0.md; Testseite docs/operations/abnahme-0.2.0-testseite.md | Deinstallation, vollständige Entfernung und deutsche Texte auf der Testseite bestätigt (0.2.0-alpha.1). Korrekturen zu ZS-03 und ZS-12 sind mit 0.2.0-alpha.2 seit dem 15.12.2026 auf der Testseite installiert. |

**Zweitprüfung:** durchgeführt am 15.12.2026: kein Befund „hoch“ oder „kritisch“, 12 „mittel“, 36 „niedrig“ (docs/operations/zweitpruefung-0.2.0.md). Die Korrekturen aus Issue 112 sind als 0.2.0-alpha.2 veröffentlicht und seit dem 15.12.2026 auf der Testseite installiert..

**Prüfung auf der Testseite:** 5 von 5 Punkten bestätigt. Der sechste Prüfpunkt (Testereignis durch die Warteschlange) ist auf Entscheidung des Betreibers zu 0.3.0 gewandert und dort am 16.12.2026 bestätigt (docs/operations/abnahme-0.3.0-testseite.md). Beleg: [Abnahmebericht](operations/abnahme-0.2.0-testseite.md).

| Prüfung der Version | Stand | Beleg |
|---|---|---|
| VP1 | erfüllt | Tag v0.2.0-alpha.2 auf a42f1d9; Paket vom Release-Workflow gebaut (Lauf 49502625474); Prüfsumme auf der Testseite gleich der des Release. Zuvor v0.2.0-alpha.1 auf 1b87639 (Lauf 49387375430) |
| VP2 | erfüllt | CI auf a42f1d9 grün, vor dem Start des Release abgelesen; zuvor auf 1b87639 (Lauf 49380492265) |
| VP3 | gilt ab 0.3.0 |  |
| VP4 | erfüllt mit Ausnahme | Abnahme durch den Betreiber am 23.12.2026 (docs/ENTSCHEIDUNGEN.md). Sieben Pakete sind auf der Testseite bestätigt. Ausnahme: 0.2-A und 0.2-H wirken im Repository und in der CI; für sie gibt es auf einer Website nichts zu prüfen |
| VP5 | erfüllt | Zweitprüfung vom 15.12.2026 ohne Befund „hoch“ oder „kritisch“ (docs/operations/zweitpruefung-0.2.0.md) |
| VP6 | erfüllt | Suche am 14.12.2026: Dreamloud kommt außerhalb der Dokumentation nur in den Schutzregeln vor |

## 0.3.0 – Einrichten

Release: v0.3.0-alpha.2 (Vorabversion) auf Commit 5a33a74; zuvor v0.3.0-alpha.1 auf 1145b95.

**Vom Betreiber abgenommen am 23.12.2026.** Ohne Bestätigung auf der Testseite: 0.3-A (Profilwerte und ausgewertete Altersregeln haben erst mit 0.4.0 einen Bedienweg; die Prüfung wird dort nachgeholt).

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.3-A | M3 übertragen, Regeln für Geburtsdatum und Alter | gegengeprüft | PR 118; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitt 12 | Profilfelder, Profilwerte, Bedingungen und Formulare mit ADR 311 und 312. Veranstaltungen und Termine (M3-04, M3-05) kommen mit 0.3-B, die REST-Routen mit 0.3-C, der Editor mit 0.3-F. Zweitprüfung ohne hohen oder kritischen Befund; die mittleren und niedrigen Befunde sind im selben Pull Request behoben, offene Hinweise stehen in Issue 119. Auf der Testseite bis zum 23.12.2026: Formulare, Profilfelder, Bedingungen und eine Altersregel angelegt. Profilwerte und das Auswerten einer Altersregel haben dort noch keinen Bedienweg; er kommt mit der Anmeldung (0.4.0), bis dahin prüfen das die Tests der CI. |
| 0.3-B | Veranstaltungen: Rechte, Einstellungen, Termine | auf der Testseite bestätigt | PR 122; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Eigene Rechte für den Beitragstyp, Einstellungen und Termine einer Veranstaltung, Seite „Anmeldung und Termine“ auf Deutsch und Englisch (ADR 317). Zweitprüfung ohne hohen oder kritischen Befund; alle mittleren und zehn niedrige Befunde sind im selben Pull Request behoben, offene Punkte stehen in Issue 121. Auf der Testseite seit dem 16.12.2026 (0.3.0-alpha.1): Einstellungen und Termine sind dort über die REST-Schnittstelle ausgeführt, ein Entwurf ist für Besucher unsichtbar, und die Adresse einer veröffentlichten Veranstaltung führt ans Ziel. Am 23.12.2026 im Browser bestätigt: Veranstaltung im Editor schreiben, Seite „Anmeldung und Termine“ mit Einstellungen, Terminen und Ablehnungen; eine abgelehnte Eingabe bleibt seit 0.3.0-alpha.2 stehen (PR 141). TS-01 ist behoben (PR 138) und auf der Testseite bestätigt. Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |
| 0.3-C | REST-Grundgerüst | auf der Testseite bestätigt | PR 124; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitt 4 | REST-Schnittstelle unter /wp-json/uop/v1/ mit Rechteprüfung an jeder Adresse, strengem Lesen der Anfrage und einem Fehlervertrag; erste Adressen für Veranstaltungen und Formulare (ADR 318). Zweitprüfung ohne hohen oder kritischen Befund; beide mittleren und sechs niedrige Befunde sind im selben Pull Request behoben, offene Punkte stehen in Issue 123. Auf der Testseite bestätigt am 16.12.2026 (0.3.0-alpha.1): alle zwölf Adressen mit erfundenen Daten, dazu Ablehnungen mit 400, 409 und 422 und 401 ohne Anmeldung. Ausgeführt als Administrator über den Connector, der Anfragen innerhalb der Website zustellt; über das Netz lief nur der Aufruf ohne Anmeldung. Die Rechte an jeder Adresse prüft die CI. |
| 0.3-D | Verwaltung Personen, Rollen, Kind und Vertretung | auf der Testseite bestätigt | PR 127; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Seite „Personen“ in der Verwaltung: Personen anlegen und ändern, Konto verknüpfen, Zuständigkeiten vergeben, Beziehungen und Vertretung einrichten (ADR 319). Die Zweitprüfung fand einen hohen Befund (Schutzstufe mit einem zweiten Konto umgehbar); er ist behoben und von einem Unbeteiligten nachgeprüft, dazu die neuen Regeln 17 bis 19 in ADR 315. Die Nachprüfung fand nichts Hohes oder Kritisches; ihre Befunde sind eingearbeitet, offene Punkte stehen in Issue 126. Am 23.12.2026 auf der Testseite im Browser bestätigt: Personen, Konto, Zuständigkeit für eine Veranstaltung, Vertretung, Rückfragen und Ablehnungen; eine abgelehnte Eingabe bleibt seit 0.3.0-alpha.2 stehen (PR 141). Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |
| 0.3-E | Profilfelder und Einwilligungstexte verwalten | auf der Testseite bestätigt | PR 129; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Seiten „Profilfelder“ und „Einwilligungstexte“ in der Verwaltung: Felder festlegen, ändern und archivieren, Einwilligungstexte mit Versionen, die sich nie ändern, eine vorbereitete Auswahl (ADR 320). Zweitprüfung ohne hohen oder kritischen Befund; alle 17 Befunde sind im selben Pull Request eingearbeitet, dazu die neue Regel „niemand öffnet ein Feld für das eigene Konto“. Die Änderungen nach der Prüfung hat kein Unbeteiligter gesehen; offene Punkte stehen in Issue 128. Am 23.12.2026 auf der Testseite im Browser bestätigt: eigene und vorbereitete Felder, Archiv, Einwilligungstext mit drei Versionen, Ablehnungen. Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |
| 0.3-F | Formular-Editor | auf der Testseite bestätigt | PR 132; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Seite „Formulare“ in der Verwaltung: Formular anlegen, Felder hinzufügen, ändern, entfernen und umsortieren, Einwilligung auswählen, Bedingungen, veröffentlichen; ohne Skripte, mit der Tastatur bedienbar, Meldungen an der Eingabe (ADR 321). Zweitprüfung ohne hohen oder kritischen Befund; alle 18 Befunde sind im selben Pull Request eingearbeitet oder als Grenze beschrieben, darunter genauer gefasste Regeln für Zeilen und Einwilligungstexte. Die Korrekturen nach der Prüfung hat kein Unbeteiligter gesehen; offene Punkte stehen in Issue 131. Am 23.12.2026 auf der Testseite im Browser bestätigt: Formular mit fünf Feldern, Umsortieren, Bedingung und Altersregel, Fehler am Feld mit Fokus, zwei Versionen. Seit 0.3.0-alpha.2 nennt die Seite unveröffentlichte Änderungen. Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |
| 0.3-G | Ein Menü „OrgaVela“ | auf der Testseite bestätigt | PR 134; Zweitprüfung docs/operations/zweitpruefung-0.3.0.md; Testseite docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 9 bis 11 | Alle Seiten des Plugins unter einem Menü „OrgaVela“ mit einer Übersicht; die Rolle in WordPress folgt den Zuständigkeiten, ohne Handgriff unter „Benutzer“ und ohne Hintergrundlauf; Leitungen laden Bilder hoch und ändern und löschen ihre eigenen; Rückfrage, bevor etwas weggenommen wird; eine Meldung zählt nur mit Siegel; abgelehnte Eingaben bleiben stehen (ADR 322). Die Zweitprüfung fand einen hohen Befund (Leitungen konnten keine Veranstaltung mehr anlegen; der Fehler war nie auf main). Er ist behoben und von einem zweiten Unbeteiligten nachgeprüft; kein hoher oder kritischer Befund ist offen. Alle weiteren Befunde beider Prüfungen sind im selben Pull Request eingearbeitet oder als Grenze beschrieben. Die Änderungen nach der Nachprüfung hat kein Unbeteiligter gesehen. Am 23.12.2026 auf der Testseite im Browser bestätigt: Menü, Übersicht, Rückfragen, Rolle aus einer Zuständigkeit und ihr Entzug. Das Hochladen eines Bildes durch eine Leitung lief in einer eigenen Installation. Mit den Rollen des Plugins lief der Ablauf in einer eigenen Installation mit dem Release-Paket, auf der Testseite als Administrator. |

**Zweitprüfung:** je Paket durchgeführt, zuletzt am 16.12.2026 für 0.3-G (docs/operations/zweitpruefung-0.3.0.md) und am 23.12.2026 für die Korrekturen in 0.3.0-alpha.2 (docs/operations/abnahme-0.3.0-testseite.md, Abschnitt 9): kein Befund „hoch“ oder „kritisch“ offen..

| Prüfung der Version | Stand | Beleg |
|---|---|---|
| VP1 | erfüllt | Tag v0.3.0-alpha.2 auf 5a33a74; Paket vom Release-Workflow gebaut (Lauf 51325324398); Prüfsumme auf der Testseite gleich der des Release. Zuvor v0.3.0-alpha.1 auf 1145b95 (Lauf 49703735793) |
| VP2 | erfüllt | CI auf main für 5a33a74 in allen acht Datenbankzellen grün (Lauf 51320476234), vor dem Start des Release abgelesen |
| VP3 | erfüllt | Aktualisierung von 0.2.0-alpha.2 auf 0.3.0-alpha.1 (16.12.2026) und auf 0.3.0-alpha.2 (23.12.2026) auf der Testseite bei aktivem Plugin; beide Pakete haben keine Migration, deshalb ohne Sicherung (docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 3 und 10) |
| VP4 | erfüllt mit Ausnahme | Abnahme durch den Betreiber am 23.12.2026 (docs/ENTSCHEIDUNGEN.md). Sechs Pakete sind auf der Testseite bestätigt, dort als Administrator. Ausnahmen: Der Ablauf als Organisationsleitung und als Lesezugriff lief in einer eigenen Installation mit dem Release-Paket, und für 0.3-A werden Profilwerte und ausgewertete Altersregeln mit 0.4.0 nachgeholt (docs/operations/abnahme-0.3.0-testseite.md, Abschnitte 11 bis 13) |
| VP5 | erfüllt | Kein Befund „hoch“ oder „kritisch“ offen (docs/operations/zweitpruefung-0.3.0.md). Auf der Testseite gefunden und dort behoben: TS-01 und G-1 (mittel) bis G-6; offen ist G-7 (niedrig, 0.8-E) |
| VP6 | erfüllt | Suche am 23.12.2026: Dreamloud kommt außerhalb der Dokumentation nur in den Schutzregeln (AGENTS.md, README.md, Vorlage für Pull Requests) vor |

## 0.4.0 – Anmelden

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.4-A | Anmeldung | offen |  |  |
| 0.4-B | Einwilligungsnachweis und Widerruf | offen |  |  |
| 0.4-C | Mail: Vorlagen, Statusmails, Wiederholung | offen |  |  |
| 0.4-D | Blöcke: Liste, Details, Anmeldeformular | offen |  |  |
| 0.4-E | Portal | offen |  |  |
| 0.4-F | Anmeldung durch die Verwaltung | offen |  |  |

## 0.5.0 – Plätze und Gäste

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.5-A | Plätze und Warteliste | offen |  |  |
| 0.5-B | Gastanmeldung | offen |  |  |
| 0.5-C | Schutz der öffentlichen Formulare | offen |  |  |

## 0.6.0 – Verwalten

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.6-A | Listen mit Suche und Detailansicht | offen |  |  |
| 0.6-B | Anmeldungen prüfen, Absage, Terminverschiebung | offen |  |  |
| 0.6-C | CSV-Export | offen |  |  |
| 0.6-D | Protokoll und Betriebsansicht | offen |  |  |
| 0.6-E | Formular-Editor: Ziehen und Ablegen | offen |  | Am 15.12.2026 ergänzt (Entscheidung U-4). |

## 0.7.0 – Datenschutz

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.7-A | Auskunft und Löschung | offen |  |  |
| 0.7-B | Aufbewahrungsfristen | offen |  |  |
| 0.7-C | Datenschutztexte | offen |  |  |

## 0.8.0 – Härtung (Beta 1)

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.8-A | Sicherheits-Testsuite | offen |  |  |
| 0.8-B | Große Datenbestände und Antwortzeiten | offen |  |  |
| 0.8-C | Aktualisierung von jeder Vorversion | offen |  |  |
| 0.8-D | Kompatibilität | offen |  |  |
| 0.8-E | Barrierefreiheit | offen |  |  |

## 0.9.0 – Betriebsreife (Beta 2)

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.9-A | Verlässliche Zeitsteuerung | offen |  |  |
| 0.9-B | Mailversand über ein Postfach | offen |  |  |
| 0.9-C | Sicherung, Wiederherstellung, Rückweg | offen |  |  |
| 0.9-D | Dokumentation | offen |  |  |
| 0.9-E | Paket, geeignet für WordPress.org | offen |  |  |

## Freigabe von 1.0.0

| Schritt | erledigt |
|---|---|
| Release-Kandidat: nur noch Fehlerkorrekturen, alle Prüfungen bestanden | nein |
| Vollständiger Reset der Testseite durch den Betreiber | nein |
| Neuinstallation von 1.0.0 und Kurzprüfung der Hauptabläufe | nein |
| Entscheidung des Betreibers über die öffentliche Nutzung | nein |

Die Freigabeprüfungen entsprechen der Roadmap, Abschnitt 6.3. Eine Prüfung gilt erst als bestanden, wenn sie für den Stand gilt, der freigegeben werden soll.

| Nr. | Prüfung | Wann | Stand |
|---|---|---|---|
| R01 | Umfang | 0.8.0 | offen |
| R02 | Quelle (Prüfung VP1 jeder Version) | ab 0.2.0 | offen |
| R03 | CI (Prüfung VP2 jeder Version) | ab 0.2.0 | offen |
| R04 | Schema: Neuinstallation, Aktualisierung, Wiederherstellung | ab 0.3.0 | offen |
| R05 | Organisation und Rechte | ab 0.2.0 | offen |
| R06 | Anmeldungen | 0.4.0, 0.5.0 | offen |
| R07 | Plätze | 0.5.0 | offen |
| R08 | Mail und Hintergrundaufgaben | 0.2.0 bis 0.9.0 | offen |
| R09 | Minderjährige im Umfang von D1-1 | 0.4.0 | offen |
| R10 | Datenschutz | 0.7.0 | offen |
| R11 | Sicherheit | 0.8.0 und Freigabe | offen |
| R12 | Barrierefreiheit | 0.8.0 | offen |
| R13 | Leistung | 0.8.0 | offen |
| R14 | Kompatibilität | 0.8.0 | offen |
| R15 | Rückweg | 0.9.0 | offen |
| R16 | Paket | 0.9.0 | offen |
| R17 | Betrieb und Recht | 0.9.0 | offen |
| R18 | Freigabeentscheidung | Freigabe | offen |
| R19 | Vollständiger Reset der Testseite vor öffentlicher Nutzung | Freigabe | offen |

## Blocker

- Der Hoster stößt geplante Aufgaben nur unregelmäßig an (Einrichtung durch den Betreiber, spätestens 0.9-A).

## Nächster Schritt

0.4.0 „Anmelden“ mit Paket 0.4-A. Es geht erst weiter, wenn der Betreiber es sagt; der angefangene Stand liegt zurückgestellt auf einem Branch.
