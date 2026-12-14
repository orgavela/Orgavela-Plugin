# E4 – Offene Pull Requests und Branches (M3–M6, P4, Betrieb, Altlasten)

**Stand:** 14.12.2026 | **Bezug:** `main` = `8631d5e`; Stapelspitze M3–M6 = `feat/m6-admin-portal-rest` @ `027af05`; Spitze der P4/O04-Kette = `test/o04-ionos-http-cron-20261104` @ `da3538b`; M3-Portierung = `integration/o09-m3-forms-events-20261105` @ `4fb50cb` (PR 62)

<!-- E4-ABSCHNITT-KERN -->

## 1. Wo der Code liegt

| Stand | Commit | PHP-Dateien in `src/` | Testdateien | CI auf diesem Commit |
|---|---|---|---|---|
| `main` (M0–M2) | `8631d5e` | 50 | 14 | grün (Lauf 49294283510) |
| M3-Portierung auf `main` (PR 62) | `4fb50cb` | 67 | 19 | grün (06.11.2026) |
| M3 alt (PR 3) | `e70597e` | 67 | 19 | grün |
| M4 | `59ec511` | 83 | 23 | grün |
| M5 | `ea8d377` | 110 | 32 | grün |
| M6 (PR 6), enthält M3–M5 | `027af05` | 138 | 54 | grün |
| P4-01 (PR 11) | `a34f419` | 144 | 55 | grün |
| P4-02 (PR 37) | `630a62c` | 145 | 57 | grün |
| Spitze P4-03/O04 (PR 44) | `da3538b` | 147 | 61 | grün |

Die CI-Ergebnisse der alten Branches sind Belege der Stufe L2 **für den damaligen Commit und die damalige CI-Definition**. Sie sagen nichts darüber, ob der Code auf dem heutigen `main` funktioniert. Diese Frage beantwortet Abschnitt 2.

Zwei Tatsachen bestimmen die Integration:

1. **Die Stapel-Branches haben keine gemeinsame Git-Historie mit `main`.** Die Historie von `main` wurde am 12.10.2026 ersetzt; M0–M2 kamen am 05.11.2026 über eigene Integrations-PRs dorthin. Der Stapel hängt noch an der alten Historie. Ein normaler Merge oder Rebase der alten Pull Requests ist nicht möglich. PR 62 hat deshalb M3 von Hand auf `main` übertragen.
2. **Das Datenbankschema ist in M3–M6 unverändert.** `schema/manifest.json` ist auf `main` und im M6-Stapel identisch (28 Tabellen). Erst P4-01 fügt eine Tabelle hinzu.

## 2. Probe-Zusammenbau: `main` plus der gesamte Code aus M3–M6

Ich habe in einem Wegwerf-Worktree den Produktcode der Stapelspitze (`src`, `assets`, `blocks`, `tests`, zwei Build-Dateien, `uop-core.php`) über `main` gelegt. Dokumente, Workflows und Skripte des Stapels blieben außen vor. Das ist ein Messaufbau, kein Integrationsvorschlag in dieser Form.

**Was sich überschneidet:** 88 Dateien in `src/` sind neu. Nur 13 vorhandene Dateien unterscheiden sich (zusammen +234/−90 Zeilen). Die Abweichungen gehen in beide Richtungen:

| Datei | Befund | Für die Integration |
|---|---|---|
| `AccountDeletionListener.php` | `main` ist neuer: Der Stapel verarbeitet nur die ersten 100 aktiven Organisationen. | Stand von `main` behalten |
| `OutboxDispatcher.php` | `main` ist neuer (Blättern über alle Organisationen). Der Stapel hat aber eine Zeile, die `main` fehlt: das Ereignis `uop_scoped_domain_event` mit vertrauenswürdiger Organisation, eingeführt als Sicherheitskorrektur für die Gastbestätigung. | Stand von `main` plus diese eine Zeile |
| `DelegationRepository.php` | Der Stapel ist strenger: Eine Vertretung gilt nur bei aktiver Person und aktiver Beziehung. | Stand des Stapels |
| `PolicyService.php` | Der Stapel korrigiert das Ansehen von Anmeldungen durch Vertretungen (Befund F2-07 in E3). | Stand des Stapels |
| `PolicyObject.php`, `OutboxRepository.php` | Der Stapel lässt zusätzliche Objektarten zu. | Stand des Stapels |
| `DelegationService.php`, `PersonService.php`, `PersonRepository.php`, `RelationshipRepository.php`, `IdentityModule.php`, `Bootstrap.php` | Reine Ergänzungen für spätere Meilensteine. | Stand des Stapels |
| `uop-core.php` | Der Stapel lädt Action Scheduler (behebt Befund F2-01 in E3). | Stand des Stapels |

**Ergebnisse (ausgeführt, PHP 8.3, MariaDB 10.11, WordPress 7.2):**

| Prüfung | Ergebnis |
|---|---|
| Stilprüfung (phpcs) | ohne Befund |
| Statische Analyse (PHPStan) | keine Fehler |
| Unit-Tests | 33 Tests, 5.358 Prüfungen, alle grün |
| Integrationssuite, erster Lauf | 141 Tests, **1 Fehler**: der durchgängige Test der Gastanmeldung. Ursache war die oben genannte fehlende Zeile im Dispatcher. |
| Integrationssuite nach Ergänzen dieser Zeile | 141 Tests, 1.719 Prüfungen, **alle grün**; Aktivieren und Deaktivieren erfolgreich |
| Gegenprobe: die M2- und Persistenztests von `main` gegen den zusammengeführten Code | 23 Integrationstests, 199 Prüfungen, alle grün. Zwei Unit-Tests von `main` müssen angepasst werden: Sie prüfen absichtlich, dass es die Namensräume aus M3 noch nicht gibt, und erwarten die alte Regel zum Ansehen von Anmeldungen. |

**Folgerung:** Der Code aus M3–M6 lässt sich technisch mit geringem Aufwand auf `main` bringen. Das ist eine Aussage über die Übertragbarkeit, nicht über die Qualität. Die Qualität je Paket steht in den Abschnitten 3 und 4.

Außerhalb des Produktcodes enthält der Stapel Dinge, die **nicht** übernommen werden dürfen: Workflows, Skripte und Dokumente mit Bezug zu Dreamloud (unter anderem `.github/workflows/uop-staging.yml`, `scripts/staging-probe.mjs`, `staging/`, `docs/operations/ionos-staging.md`). Im Produktcode (`src`, `assets`, `blocks`) kommt Dreamloud nicht vor; betroffen sind dort nur drei Testdateien (`tests/Browser/m610-https.spec.js`, `tests/Browser/m610-live-guest.spec.js`, `tests/Fixtures/m610-https-proxy.mjs`).

<!-- E4-ABSCHNITT-PAKETE -->

## 4. Zusatzpaket P4 (Minderjährige) und die Cron-Nachweise auf demselben Stapel

Geprüft wurde die Kette oberhalb der M6-Spitze: 141 Commits, 52 Dateien, in `src/` 22 Dateien mit +1.326/−93 Zeilen. Ausgeführt: Stilprüfung und PHPStan ohne Befund, 41 Unit-Tests, 154 Integrationstests und 12 eigene Probetests, alle grün. Der vollständige Bericht liegt unter [`berichte/E4_P4.md`](berichte/E4_P4.md).

**Korrektur der bisherigen Annahme:** P4-02 (PR 37) liegt nicht auf dem Stapel. Der Branch zweigt seitlich von PR 11 ab; P4-03 baut nicht darauf auf. ADR 314 und der zugehörige Code sind an der Stapelspitze nicht enthalten.

| Teil | Was vorhanden ist | Beleg | Urteil | Aufwand | Nach D1-1 |
|---|---|---|---|---|---|
| ADR 311/312: strenge, dreiwertige Altersregeln | Zwei Quelldateien, +42/−17 Zeilen, mit Tests. ADR 311 steckt bereits im M4-Code. | L3 | ÜBERNEHMEN mit zwei kleinen Korrekturen (P4-F04, P4-F11) | S | **Teil von 1.0.0, zusammen mit M3.** Ohne ADR 312 lässt sich eine Altersgrenze in M3 durch Verneinung umgehen. |
| P4-01: Altersnachweis nach ADR 313 | Vollständig: 29. Tabelle über Migration 2, Service, REST, Verwaltungsansicht, Export und Löschung. Rund 990 Zeilen. | L3 | ÜBERARBEITEN (P4-F01, F03, F07, F09, F10, F12) | M | SPÄTER |
| P4-02: unabhängige Einwilligung nach ADR 314 | Nur ein Prototyp von 113 Zeilen auf dem Seitenast, nirgends eingebunden. Alles Übrige fehlt. | L3 für den Prototyp | NEU | XL | SPÄTER |
| P4-03: Vertretungs-Antrag mit Prüfung | Die Grundstrecke (Antrag im Portal, Prüfung in der Verwaltung) liegt schon in M6. Die Kette ergänzt Kontingente gegen Massenanfragen und die Trennung von Prüfer und Betroffenen. Einladungen gibt es nicht. | L3 | ÜBERARBEITEN (P4-F02, F05, F06, F13) | L | SPÄTER; siehe Folge für M6 unten |
| P4-04: Gesamtabnahme | Kein Code, kein Pull Request. | L1 | NEU | L | SPÄTER |
| O04 auf dem Stapel (PR 43, 44) | Kein Produktcode. Nur CI-Schritte, zwei Testdateien, zwei Dokumente. Die Proben hängen an der Aufräumaufgabe aus P4-03. | L1 | ÜBERARBEITEN: Proben auf die Ereigniszustellung umstellen; Dokumente nicht übernehmen | S | Betriebsfrage ist in E5 gelöst |
| Beifang: Site Health erkennt eine fehlende Standardorganisation | `Installer.php:89–96` mit Test | L2 | ÜBERNEHMEN, unabhängig von P4 | S | Teil von 1.0.0 |

### Wichtigste Befunde

| Nr. | Schwere | Fundstelle | Befund |
|---|---|---|---|
| P4-F01 | hoch | `RegistrationFactsService.php:66–69`, `RegistrationService.php:213–224` | Jede im Regelbaum vorkommende geprüfte Altersangabe muss positiv belegt sein, sonst bricht die Anmeldung ab, bevor die dreiwertige Logik rechnet. „Volljährig **oder** minderjährig geprüft“ und Felder, die nur für Minderjährige sichtbar sind, sind damit unmöglich. Reproduziert. Betrifft nur den Altersnachweis (ADR 313). |
| P4-F02 | hoch | `GuardianReviewService.php:93–103`, `schema/manifest.json:57` | Je Paar aus antragstellender und betroffener Person ist nur ein Antrag auf Lebenszeit möglich. Nach Ablehnung, nach Ablauf oder für eine zweite Veranstaltung geht nichts mehr; die Schnittstelle antwortet trotzdem mit „angenommen“. Reproduziert. **Das betrifft auch die Grundstrecke in M6.** |
| P4-F04 | mittel | `FieldRules.php:53`, `FormSchema.php:37–38` | Die Sperre für das Geburtsdatum greift auch für Formularfelder. Ein Formular kann kein Feld mit dem Schlüssel `date_of_birth` mehr enthalten, und ein alter Entwurf mit diesem Feld ließe sich nicht mehr öffnen. Reproduziert. Muss mit der Übernahme von ADR 312 korrigiert werden. |
| P4-F05 | mittel | `M6Blocks.php:267–268`, `GuardianReviewController.php:67–91` | Der „Einladungscode“ ist die dauerhafte Kennung der Person. Er ist nicht geheim, läuft nicht ab und lässt sich nicht zurückziehen. |
| P4-F06 | mittel | `GuardianReviewService.php:160,221` | Die „externe Prüfung“ ist ein Ja/Nein eines einzelnen Prüfers ohne Angabe der Methode. |
| P4-F07 | mittel | `Bootstrap.php:85–95`, `Installer.php:60–64` | Die Migration auf Schema 2 läuft ungefragt beim ersten Seitenaufruf. Scheitert sie, startet das Plugin nicht mehr und versucht es bei jedem Aufruf erneut (entspricht F1-02 in E3). |
| P4-F08 | mittel | `.github/workflows/uop-wpcom-stage-package.yml`, `AGENTS.md` der Kette | Workflow mit Schreibrecht auf das Repository und erzwungenem Push; abweichende Regeldatei; zweites Arbeitsprotokoll. Beim Übertragen nur `src/` und `tests/` mitnehmen. |

Die übrigen neun Befunde sind niedrig und stehen im Bericht.

### Folge für M6

Die Entscheidung D1-1 schließt den Selbstbedienungs-Antrag für 1.0.0 aus. Die Grundstrecke dafür ist aber Teil von M6 (Portalformular, REST-Route, Prüfliste) und hat die Mängel P4-F02 und P4-F05. Empfehlung: In 1.0.0 wird diese Strecke **abgeschaltet und nicht ausgeliefert**; Vertretungen legt ein Verwalter in der Verwaltung an. Der Code bleibt als Ausgangspunkt für eine spätere Version auf einem Archiv-Tag erhalten. So entfällt eine öffentliche Angriffsfläche, und der Umfang entspricht der Entscheidung.

## 5. Betriebs-PRs und Altlasten

Bewertet sind alle 25 offenen Pull Requests. Geschlossen oder gemergt wird erst nach Entscheidung D2.

| PR | Inhalt | Lage | Empfehlung |
|---|---|---|---|
| 1 | M0/M1, erste Fassung (nicht als Entwurf markiert) | keine gemeinsame Historie mit `main`; Inhalt ist seit `2846109` auf `main` | **Schließen** (ersetzt) |
| 3 | M3, alte Fassung | Basis-Branch gibt es nur noch im alten Stapel; ersetzt durch PR 62 | **Schließen** (ersetzt) |
| 6 | M6 mit M3–M5 | Quelle für die Integration | Offen lassen, bis der Code auf `main` ist; dann schließen |
| 11, 37–42 | P4-01 bis P4-03 | siehe Abschnitt 4 | abhängig von D1-1 |
| 43, 44 | O04 Cron-Nachweise, auf dem P4-Stapel | siehe Abschnitt 4 | abhängig von Abschnitt 4 und E5 (O04) |
| 62 | M3 auf `main` portiert | siehe Abschnitt 3 | siehe Integrationsstrategie |
| 17, 19, 20, 21, 25, 26, 28, 32 | Eigene Backup-Pipeline: CircleCI-Pilot, GitHub-Releases, Verschlüsselung mit age und OpenPGP, SSH-Metadaten | durch den Betreiberentscheid „nur IONOS“ vom 06.12.2026 gegenstandslos; PR 20 und 32 nennen Dreamloud als Vorlage | **Schließen**, Branches nach D2 löschen |
| 35 | Live-Baseline vom 04.11.2026 und dauerhafte Freigaben des Betreibers für kostenlose Werkzeuge; ändert `AGENTS.md` | 336 Commits hinter `main`; die Baseline ist seit dem Reset der Testseite überholt | **Schließen.** Die Freigaben und die korrigierte Repository-Adresse wandern in die neue `AGENTS.md` (E1) |
| 47 | Workflow zur Lese-Prüfung der GitHub-App und Diagnose für CircleCI | 336 Commits hinter `main`; Nutzen entfällt mit der Vereinfachung der CI (E1) | **Schließen** |
| 63 | Masterplan 2.12 mit Zuständigkeiten je Paket (nicht als Entwurf markiert) | 320 Commits hinter `main`; wird durch die neue Roadmap abgelöst | **Schließen** nach D3 |
| 81 | Betreiberentscheid „nur IONOS“ in den Plandokumenten (PR des Betreibers) | aktuell, sechs Commits hinter `main`; war nur wegen der inzwischen behobenen Abhängigkeitswarnung rot | **Übernehmen:** `main` hineinmergen, CI abwarten, mergen. Der Inhalt ist geltende Entscheidung und fehlt auf `main` |

<!-- E4-ABSCHNITT-STRATEGIE -->

<!-- E4-ABSCHNITT-GRENZEN -->
