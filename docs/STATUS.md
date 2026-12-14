# Status

<!-- Erzeugt aus docs/status.json mit: node bin/status.mjs --write. Nicht von Hand ändern. -->

**Stand:** 14.12.2026. Plan: [Roadmap](ROADMAP.md). Entscheidungen: [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md). Quelle dieser Seite: [`status.json`](status.json).

Jedes Paket der Roadmap durchläuft vier Stufen: *offen*, *auf `main`* (Pull Request gemergt, CI grün), *gegengeprüft* (unabhängige Zweitprüfung ohne hohen Befund), *auf der Testseite bestätigt*. Eine Version ist fertig, wenn alle ihre Pakete die letzte Stufe haben und der Betreiber sie abgenommen hat. Einen Gesamtprozentsatz gibt es nicht.

## Kurzfassung

**V1-Fortschrittscockpit, Stand 14.12.2026**
- Versionen abgenommen: 0 von 8 vor 1.0.0. In Arbeit: 0.2.0 „Fundament“.
- Pakete von 0.2.0: 9 von 9 auf `main`, 0 gegengeprüft, 0 auf der Testseite bestätigt.
- Prüfung von 0.2.0 auf der Testseite: 5 von 5 Punkten bestätigt.
- Alle Pakete bis 1.0.0: 9 von 42 auf `main`, 0 gegengeprüft, 0 auf der Testseite bestätigt.
- Freigabeprüfungen R01–R19: 0 von 19 bestanden.
- Auf der Testseite aktiv: UOP Core 0.2.0-alpha.1.
- Blocker: Unabhängige Zweitprüfung von 0.2.0 steht aus. Der Hoster stößt geplante Aufgaben nur unregelmäßig an (Lösung in 0.9-A). Offene Fragen an den Betreiber, zuerst U-4 und W-5 vor 0.3.0 (docs/ENTSCHEIDUNGEN.md, Abschnitt 3).
- Nächster Schritt: Zweitprüfung von 0.2.0; danach Beginn von 0.3.0 mit Paket 0.3-A.

## Überblick

| Version | Name | Pakete | auf `main` | gegengeprüft | auf der Testseite bestätigt | abgenommen |
|---|---|---|---|---|---|---|
| 0.2.0 | Fundament | 9 | 9 | 0 | 0 | nein |
| 0.3.0 | Einrichten | 7 | 0 | 0 | 0 | nein |
| 0.4.0 | Anmelden | 6 | 0 | 0 | 0 | nein |
| 0.5.0 | Plätze und Gäste | 3 | 0 | 0 | 0 | nein |
| 0.6.0 | Verwalten | 4 | 0 | 0 | 0 | nein |
| 0.7.0 | Datenschutz | 3 | 0 | 0 | 0 | nein |
| 0.8.0 | Härtung (Beta 1) | 5 | 0 | 0 | 0 | nein |
| 0.9.0 | Betriebsreife (Beta 2) | 5 | 0 | 0 | 0 | nein |

## 0.2.0 – Fundament

Release: v0.2.0-alpha.1 (Vorabversion) auf Commit 1b87639.

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.2-A | Repository absichern und aufräumen | auf `main` | PR 84, 89, 92; Einstellungen am 14.12.2026 abgelesen | Pflichtprüfungen für main, Geheimnis-Scan mit Push-Schutz und Dependabot sind eingeschaltet; 22 Branches, Archiv-Tags gesetzt. |
| 0.2-B | Installationsweg und Anleitung für die Testseite | auf `main` | PR 88, 95, 99 | Installation von Hand statt über einen Workflow (Betreiberentscheidung). Auf der Testseite durchgespielt. |
| 0.2-C | Bestandsaufnahme der Testseite | auf `main` | PR 100 | Offen bleiben temporäres Verzeichnis und echter Mailversand. |
| 0.2-D | Versionierung und Release | auf `main` | PR 88, 101; Release v0.2.0-alpha.1 |  |
| 0.2-E | Installation und Migration | auf `main` | PR 90 |  |
| 0.2-F | Warteschlange | auf `main` | PR 91, 93 | Zustellung eines Ereignisses auf der Testseite wird mit 0.3.0 geprüft. |
| 0.2-G | Rechte | auf `main` | PR 94 |  |
| 0.2-H | Rechte-Testmatrix | auf `main` | PR 96 | Wächst mit jeder Version. |
| 0.2-I | Grundlagen: Sprache, Deinstallation, Hintergrundläufe | auf `main` | PR 98 | Deinstallation und deutsche Texte auf der Testseite bestätigt. |

**Zweitprüfung:** steht aus.

**Prüfung auf der Testseite:** 5 von 5 Punkten bestätigt. Der sechste Prüfpunkt (Testereignis durch die Warteschlange) ist auf Entscheidung des Betreibers zu 0.3.0 gewandert. Beleg: [Abnahmebericht](operations/abnahme-0.2.0-testseite.md).

| Prüfung der Version | Stand | Beleg |
|---|---|---|
| VP1 | erfüllt | Tag v0.2.0-alpha.1 auf 1b87639; Paket vom Release-Workflow gebaut (Lauf 49387375430); Prüfsumme auf der Testseite gleich der des Release |
| VP2 | erfüllt | CI auf 1b87639 grün (Lauf 49380492265) |
| VP3 | gilt ab 0.3.0 |  |
| VP4 | offen | Zweitprüfung steht aus |
| VP5 | offen | wird mit der Zweitprüfung festgestellt |
| VP6 | erfüllt | Suche am 14.12.2026: Dreamloud kommt außerhalb der Dokumentation nur in den Schutzregeln vor |

## 0.3.0 – Einrichten

| Paket | Inhalt | Stufe | Beleg | Anmerkung |
|---|---|---|---|---|
| 0.3-A | M3 übertragen, Regeln für Geburtsdatum und Alter | offen |  |  |
| 0.3-B | Veranstaltungen: Rechte, Einstellungen, Termine | offen |  |  |
| 0.3-C | REST-Grundgerüst | offen |  |  |
| 0.3-D | Verwaltung Personen, Rollen, Kind und Vertretung | offen |  |  |
| 0.3-E | Profilfelder und Einwilligungstexte verwalten | offen |  |  |
| 0.3-F | Formular-Editor | offen |  |  |
| 0.3-G | Ein Menü „OrgaVela“ | offen |  |  |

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

- Unabhängige Zweitprüfung von 0.2.0 steht aus.
- Der Hoster stößt geplante Aufgaben nur unregelmäßig an (Lösung in 0.9-A).
- Offene Fragen an den Betreiber, zuerst U-4 und W-5 vor 0.3.0 (docs/ENTSCHEIDUNGEN.md, Abschnitt 3).

## Nächster Schritt

Zweitprüfung von 0.2.0; danach Beginn von 0.3.0 mit Paket 0.3-A.
