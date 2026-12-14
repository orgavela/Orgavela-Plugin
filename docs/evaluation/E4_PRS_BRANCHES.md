# E4 – Offene Pull Requests und Branches (M3–M6, P4, Betrieb, Altlasten)

**Stand:** 14.12.2026 | **Bezug:** `main` = `8631d5e`; Stapelspitze M3–M6 = `feat/m6-admin-portal-rest` @ `027af05`; Spitze der P4/O04-Kette = `test/o04-ionos-http-cron-20261104` @ `da3538b`; M3-Portierung = `integration/o09-m3-forms-events-20261105` @ `4fb50cb` (PR 62)

## Kernaussage

1. **Der Code für M3–M6 existiert, ist statisch sauber und technisch auf `main` übertragbar.** Mein Probe-Zusammenbau lief nach einer ergänzten Zeile mit 141 von 141 Integrationstests grün (Abschnitt 2).
2. **Abnahmefähig ist davon wenig.** Von 39 Paketen können 10 mit kleiner Nacharbeit übernommen werden, 29 brauchen eine Überarbeitung, keines muss neu geschrieben werden. Kein Meilenstein erreicht sein eigenes Ziel (Abschnitt 3).
3. **Der wichtigste Mangel ist kein Fehler im Code, sondern eine Lücke im Produkt:** Mit den ausgelieferten Oberflächen lässt sich keine Veranstaltung einrichten, die Warteliste rückt nie nach, Statusmails werden nie versendet, und Aufbewahrungsfristen laufen nie. Die Tests umgehen das mit Hilfsskripten und direktem SQL (Abschnitt 3.1).
4. **Der Kern ist tragfähig.** Trennung der Organisationen, Platzvergabe ohne Überbuchung, Wiederholbarkeit und Transaktionen hielten allen Angriffen der Prüfungen stand. Kein Befund ist „kritisch“; 13 sind „hoch“. Eine unabhängige Zweitprüfung kommt zum selben Bild und ergänzt fünf Punkte (Abschnitt 3.6).
5. **Die alten Pull Requests können nicht gemergt werden.** Sie haben keine gemeinsame Historie mit `main`. PR 62 (M3 auf `main`) und der Stapel haben sich zudem auseinanderentwickelt. Ich empfehle, den Code versionsweise zu übertragen und dabei zu korrigieren (Abschnitt 6).
6. **Das Zusatzpaket P4 entfällt für 1.0.0** bis auf die Regeln zu Geburtsdatum und Alter (ADR 311, 312), die mit M3 übernommen werden (Abschnitt 4, Entscheidung D1-1).
7. **Im Stapel liegen Dateien mit Bezug zu Dreamloud.** Sie betreffen keinen Produktcode und werden nicht übernommen (F6-20).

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

## 3. Urteile je Paket (M3–M6)

Jeder Meilenstein wurde von einer eigenen Prüfung bewertet: statische Prüfungen, vorhandene Tests, dazu eigene Positiv- und Negativtests in einer Wegwerf-Umgebung (WordPress 7.2, PHP 8.3, MariaDB 10.11, nur synthetische Daten). Die hohen Befunde habe ich anschließend selbst im Code nachvollzogen; wo das geschehen ist, steht es in der Spalte „Von mir nachgeprüft“. Die vollständigen Prüfberichte liegen unter [berichte/](berichte/), die Probetests unter [probes/e4/](probes/e4/).

### 3.1 Überblick

| Urteil | M3 (10) | M4 (9) | M5 (10) | M6 (10) | Summe M3–M6 (39) |
|---|---|---|---|---|---|
| ÜBERNEHMEN | 3 | 3 | 2 | 2 | **10** |
| ÜBERARBEITEN | 7 | 6 | 8 | 8 | **29** |
| NEU | – | – | – | – | **0** |

Zusammen mit [E3](E3_MAIN_M0_M2.md) sind damit alle 63 Pakete aus M0–M6 bewertet: **19 ÜBERNEHMEN, 43 ÜBERARBEITEN, 1 NEU.** Die acht Pakete aus M7 sind nicht begonnen.

**Kein Befund ist „kritisch“.** In keiner Prüfung gelang ein Zugriff über die Grenze einer Organisation, ein Zugriff von Teilnehmenden auf fremde Personendaten, eine Überbuchung oder ein doppelter Mailversand. **13 Befunde sind „hoch“.**

Vier Muster ziehen sich durch alle vier Meilensteine:

1. **Dienste ohne Aufrufer.** Viele Funktionen sind als Dienst gebaut und getestet, aber im Produkt von nirgendwo erreichbar: Veranstaltung einrichten, Plätze anlegen, Nachrücken, Verfall, Absage, Statusmails, Aufbewahrungsfristen, Vorlagen bearbeiten (F3-02, F4-06, F5-01, F5-07, F6-02, F6-03). Die Tests rufen die Dienste direkt auf oder setzen Werte per SQL. So entstand grüner Code, mit dem niemand arbeiten kann.
2. **Tests ohne echte Rollen.** Fast alle Tests ersetzen die Rechteprüfung durch „Administrator darf alles, alle anderen nichts“. Mit echten Rollen zeigt sich: Der Viewer kann schreiben (F6-01), die Manager-Rollen können keine Veranstaltung einrichten (F3-01), der Event Manager sieht keine Liste (F6-10). Mehrere Tests bestehen zudem nur wegen eines früheren Tests (F3-05, F4-12).
3. **Zeitabhängiges ohne Auslöser.** Verfall von Angeboten, Wiederholung fehlgeschlagener Mails und Aufbewahrungsfristen haben keinen Auslöser (F4-02, F5-06, F5-01). Das wiegt doppelt, weil der Hoster keine Cronjobs bietet ([E5](E5_BETRIEB.md), O04).
4. **Der Kern hält.** Trennung der Organisationen, Sperren, Wiederholbarkeit von Befehlen, Transaktionen mit Ereignistabelle sowie Erzeugung und Einlösung der Token haben allen Angriffen der Prüfungen standgehalten. Kein Paket muss neu geschrieben werden.

### 3.2 M3 – Profilfelder, Bedingungen, Veranstaltungen, Formulare (PR 62 auf `main`, `4fb50cb`)

Bewertet wurde die Portierung auf `main` (PR 62), nicht der alte M3-Branch (PR 3). Vollständiger Prüfbericht: [berichte/E4_M3.md](berichte/E4_M3.md) (12 Befunde). Probetests: [probes/e4/M3ProbeTest.php](probes/e4/M3ProbeTest.php) (11 Integrationsproben) und [probes/e4/m3-domain-probe.php](probes/e4/m3-domain-probe.php) (75 Einzelfälle).

| Paket | Inhalt | Urteil | Aufwand | Befunde |
|---|---|---|---|---|
| M3-01 | Elf Feldtypen mit Schutzstufe und Zweck | ÜBERARBEITEN | S | F3-09 |
| M3-02 | Typisierte Werte, Mehrfachauswahl | ÜBERNEHMEN | – | – |
| M3-03 | Bedingungen (Prüfer und Auswerter) | ÜBERARBEITEN | M | F3-03, F3-09, F3-13 |
| M3-04 | Veranstaltung: Inhalt als Beitrag, Einstellungen in Tabellen | ÜBERARBEITEN | L | F3-01, F3-02, F3-11 |
| M3-05 | Termine in UTC mit Zeitzone und Sommerzeit | ÜBERNEHMEN | S | – |
| M3-06 | Formularentwurf mit Versionsschutz | ÜBERNEHMEN | S | F3-06 |
| M3-07 | Veröffentlichen erzeugt unveränderliche Version | ÜBERARBEITEN | S | F3-04, F3-09 |
| M3-08 | Formular-Editor | ÜBERARBEITEN | M | F3-10, F3-12 |
| M3-09 | REST-Lesemodelle | ÜBERARBEITEN | M | F3-01, F3-07, F3-08 |
| M3-10 | Tests | ÜBERARBEITEN | M | F3-05 |

**Ergebnis M3: 3 ÜBERNEHMEN, 7 ÜBERARBEITEN, kein kritischer Befund.** Das Ziel des Meilensteins („ein Manager kann eine Veranstaltung mit Termin und geprüfter Formularversion einrichten“) ist nicht erreicht: Der Formularteil funktioniert über REST und Editor, der Veranstaltungsteil ist für die Manager-Rollen gesperrt und hat keinen Bedienweg.

**Was gehalten hat (beobachtet):** Die Rechteprüfung der Formularrouten schließt für alle geprüften Rollen und hinterlässt bei Ablehnung keine Änderung. Zusätzliche Felder im Anfragerumpf (`status`, `organization_id`, eingeschleuste Einwilligungsversion) werden abgelehnt. Versionsschutz und Zeilensperre wirken auch mit zweiter Datenbankverbindung. Werte werden typgerecht gespeichert. Sommerzeit: nicht existierende Ortszeit wird abgelehnt, die doppelte Stunde im Herbst richtig gespeichert. Antworten enthalten keine internen Nummern.

**Befunde**

| Nr. | Schwere | Befund | Beleg |
|---|---|---|---|
| F3-01 | hoch | **Die Manager-Rollen können Veranstaltungen weder einrichten noch sehen.** Die Rollen „Org Manager“ und „Event Manager“ haben das Plugin-Recht `uop_manage_events`, aber kein WordPress-Recht zum Bearbeiten von Beiträgen. Jede Veranstaltungsfunktion verlangt beides. Nur Administratoren kommen durch. Gilt unverändert auch im M6-Stapel. | `EventModule.php:45–46`, `EventService.php:62,101`, `M3ReadService.php:359`, `CapabilityRegistry.php:68`; von mir in beiden Ständen im Code bestätigt |
| F3-02 | mittel | Anmeldefenster, Sichtbarkeit, Status und Standardformular lassen sich nicht setzen; für Veranstaltungen, Termine und Profilfelder gibt es weder Schreibroute noch Admin-Seite. (Im Stapel setzt ein späterer Dienst einen Teil davon, aber ebenfalls ohne Bedienweg: F6-02.) | `EventService.php:59,94`; `EventRepository.php:30–77` |
| F3-03 | mittel | **Altersprüfung schließt nicht sicher.** Fehlt der Veranstaltungsbeginn, wird gegen „jetzt“ gerechnet statt abzulehnen. Alter wird in UTC verglichen: Wer am örtlichen Veranstaltungstag 18 wird, gilt bei Beginn kurz nach Mitternacht als noch nicht 18. | `ConditionEngine.php:160,215–216` |
| F3-13 | mittel | **Verneinung umgeht die Altersprüfung.** `not(jünger als 18)` ergibt ohne Geburtsdatum „wahr“. Der Fehler steht im P4-Prüfbericht und ist im Code nachvollziehbar; die Korrektur liegt als ADR-312-Änderung im Stapel und muss zusammen mit M3 übernommen werden (Abschnitt 4). | `ConditionEngine.php` (Auswertung von `not`); von mir gelesen |
| F3-04 | mittel | Die Speicherfunktion für veröffentlichte Formularversionen prüft weder die Organisation noch das Schema selbst. Über REST und Dienst nicht erreichbar; es fehlt die zweite Verteidigungslinie. | `FormRepository.php:104–131` |
| F3-05 | mittel | **Die REST-Tests bestehen nur wegen eines früheren Tests.** Einzeln ausgeführt schlagen 3 von 5 und 1 von 4 Tests fehl; in der Gesamtsuite sind sie grün. Die CI belegt hier weniger, als sie anzeigt. | `M3ReadTest.php:160,284,348`; `M3PersistenceTest.php:215` |
| F3-06 | mittel | Keine Obergrenze für die Größe eines Formularentwurfs: 9,7 MB lassen sich speichern, das Veröffentlichen bricht danach wegen Speichermangel ab. Nur für berechtigte Formular-Manager auslösbar. | `FormSchema.php:23–59` |
| F3-07 | mittel | Ein beschädigter gespeicherter Entwurf führt in der Berechtigungsprüfung zu einer unbehandelten Ausnahme; der Entwurf ist dann weder lesbar noch reparierbar. Wird akut, sobald Schemaregeln verschärft werden. | `M3ReadService.php:130–131` |
| F3-10 | mittel | Formular-Editor: keine Fehler am Feld, keine Gruppierung, Fokus geht nach „Entfernen“ verloren, komplexe Bedingungen werden nicht dargestellt und können überschrieben werden, Einwilligung muss als UUID eingetippt werden, nicht übersetzbar. Nur aus dem Code gelesen. | `assets/m3-form-builder.js` |
| F3-11 | niedrig bis mittel | Zwei Wahrheiten zur Sichtbarkeit: Der Beitragstyp ist öffentlich und über die WordPress-REST-Schnittstelle abrufbar, obwohl die Veranstaltung in der Tabelle als „privat“ steht. Anonym sind so Titel privater Veranstaltungen lesbar. | `EventModule.php:41–42`; `EventRepository.php:49` |
| F3-08, F3-09, F3-12 | niedrig | Fehlercodes ungenau; Sammelbefund kleiner Validierungslücken (Aufbewahrungsklasse ungeprüft, Veröffentlichen nicht idempotent, doppelte Termine möglich); Build-Manifest ohne Aussage. | Prüfbericht |

**PR 62 und der alte Stapel laufen auseinander.** Von 28 M3-Dateien unterscheiden sich 17 zwischen der Portierung und dem M6-Stapel. Die Portierung ist der besser gehärtete Stand (Blättern, Archiv, Editor-Fokus, Konfliktbehandlung, Tests); diese Härtung ist nie in M4–M6 angekommen. Umgekehrt fehlen der Portierung spätere Änderungen des Stapels (Sperren für Terminänderungen, Verbot doppelter Einwilligungen je Formular, einheitlicher Fehlervertrag). Ein probeweiser Dreiwege-Abgleich der elf überlappenden Dateien ergab neun ohne Textkonflikt und zwei mit je einem kleinen Konflikt. Für die Integration heißt das: je Datei bewusst abgleichen, weder „Portierung gewinnt“ noch „Stapel gewinnt“. Mein Probe-Zusammenbau in Abschnitt 2 hat die Stapelfassung genommen und enthält die Härtung aus PR 62 deshalb nicht.

**Testqualität:** Echte Datenbank, Sommerzeitfälle und Blättern über mehr als 100 Einträge sind gut abgedeckt. Es fehlen Negativtests je Rolle für Schreibwege (deshalb fiel F3-01 nicht auf) und ein Test mit einer zweiten, echt angelegten Organisation. Der Editor hat einen einzigen Browser-Test und keine automatische Barrierefreiheitsprüfung.

### 3.3 M4 – Anmeldung, Bestätigung, Plätze, Warteliste (PR 4, ohne Merge geschlossen; bewertet am Stand `027af05`)

Vollständiger Prüfbericht: [berichte/E4_M4.md](berichte/E4_M4.md) (14 Befunde). Probetests: [probes/e4/M4ProbeTest.php](probes/e4/M4ProbeTest.php), [probes/e4/M4Probe2Test.php](probes/e4/M4Probe2Test.php) (zusammen 14 Tests, 372 Zusicherungen) und [probes/e4/m4-parallel/](probes/e4/m4-parallel/) (15 Szenarien mit echten parallelen Prozessen).

| Paket | Inhalt | Urteil | Aufwand | Befunde |
|---|---|---|---|---|
| M4-01 | Anmeldung einreichen, Momentaufnahme, Wiederholung ohne Doppelwirkung | ÜBERNEHMEN | S | F4-08 |
| M4-02 | Bestätigung per E-Mail-Token | ÜBERARBEITEN | M | F4-01, F4-03, F4-04 |
| M4-03 | Zustandsfolge der Anmeldung | ÜBERARBEITEN | S | F4-07, F4-13 |
| M4-04 | Platzvergabe unter Sperre | ÜBERARBEITEN | M | F4-06, F4-11 |
| M4-05 | Warteliste und Angebote | ÜBERARBEITEN | M | F4-02, F4-09 |
| M4-06 | Storno gibt Platz frei und löst das nächste Angebot aus | ÜBERARBEITEN | M | F4-02, F4-10 |
| M4-07 | 50 gleichzeitige Anfragen auf den letzten Platz | ÜBERNEHMEN | S | – |
| M4-08 | Terminverschiebung und Absage | ÜBERARBEITEN | S | F4-05 |
| M4-09 | Abläufe laufen ohne Oberfläche über die Dienste | ÜBERNEHMEN | S | F4-12 |

**Ergebnis M4: 3 ÜBERNEHMEN, 6 ÜBERARBEITEN, kein kritischer Befund.** Der Kern ist der stärkste Teil des Stapels. Kein Paket muss neu geschrieben werden.

**Was gehalten hat (beobachtet):** **In keinem Lauf gab es eine Überbuchung.** Der vorhandene Test mit 50 Prozessen lief viermal mit demselben Ergebnis (genau ein Platz, 49 auf der Warteliste, 50 verschiedene Ereignisse); 15 eigene Parallelszenarien (gleiche Anfrage doppelt, gleichzeitige Annahme, Annahme gegen Storno, Verfall gegen Annahme) fanden ebenfalls nichts. Wird die Ereignistabelle entfernt, scheitern alle 13 geprüften Befehle vollständig und hinterlassen keinen Teilzustand. Token sind zufällig, befristet und auch unter 20 gleichzeitigen Einlösungen nur einmal gültig. Eine unbestätigte Gastanmeldung belegt weder Platz noch Wartelistenplatz. Momentaufnahmen bleiben nach Formular- und Personenänderung unverändert; eine Manipulation fällt über die Prüfsumme auf. Mit einer echten zweiten Organisation wurden über 20 Zugriffe mit gemischten Kennungen abgelehnt.

**Hohe Befunde**

| Nr. | Befund | Beleg | Von mir nachgeprüft |
|---|---|---|---|
| F4-02 | **Angebote verfallen nie von selbst; ein abgelaufenes Angebot blockiert den Platz unbegrenzt.** Die Belegung zählt gehaltene Plätze ohne Blick auf die Frist; die Verfallsfunktion hat keinen Aufrufer. Folge: keine Überbuchung, aber dauerhaft freie Plätze bei stehender Warteliste. Die Spezifikation verlangt den Verfall zu Beginn jeder Platzvergabe. | `CapacityRepository.php:107–111`; `CapacityLifecycleService.php:373` | Abfrage im Code gelesen: zählt `held` ohne Fristprüfung |
| F4-06 | **Die Abläufe sind im Produkt nur teilweise erreichbar und nicht einstellbar.** Kein Aufrufer für Formularbindung, Platzkontingent anlegen, Nachrücken, Verfall, Absage, Terminverschiebung. Für Sichtbarkeit, Bestätigungspflicht, Anmeldefenster und Teilnahmebedingungen gibt es keinen Befehl; die Tests setzen diese Werte per SQL. Deckt sich mit F6-02 und F6-03. | `EventRepository.php:64–65`; `M4Module.php:74`; `CapacityLifecycleService.php:133,164,373` | Suche nach Aufrufern wiederholt (siehe 3.5) |

**Abweichung zwischen zwei Prüfungen, aufgelöst:** Der gültige Token steht im Klartext im gespeicherten Mailtext und bleibt dort auch nach dem Versand (`GuestVerificationDeliveryService.php:102–109`, `EmailMessageRepository.php:72–84,132–137`; von mir im Code bestätigt). Die M4-Prüfung stuft das als „hoch“ ein, weil M4-02 ausdrücklich „nur als Hash gespeichert“ verlangt. Die M5-Prüfung stuft dasselbe als „niedrig“ ein, weil ein Angreifer Lesezugriff auf Datenbank oder Sicherung braucht und der Token nach 24 oder 48 Stunden und nach einmaliger Nutzung wertlos ist. **Ich führe den Befund als F4-01 mit „mittel“:** Das Abnahmekriterium ist verletzt und muss erfüllt werden; der mögliche Schaden ist begrenzt. Korrektur: Mailtext nach der Übergabe an den Versand schwärzen.

**Mittlere Befunde**

- **F4-03:** Gäste bekommen nach Ablauf der 24 Stunden keinen neuen Bestätigungslink. Die Anmeldung bleibt für immer unbestätigt; wer sich neu anmeldet, erzeugt eine zweite Person.
- **F4-04:** Verlangt eine Veranstaltung die E-Mail-Bestätigung, können Anmeldungen von Mitgliedern mit Konto nie angenommen werden, weil für sie keine Bestätigung ausgelöst wird. Da die Gastanmeldung genau diese Einstellung voraussetzt, träfe das jede für Gäste geöffnete Veranstaltung.
- **F4-05:** Eine Absage scheitert unter gleichzeitigen Platzentscheidungen mit einem Deadlock (in 3 von 3 Läufen; bei zehn gleichzeitigen Entscheidungen in 4 von 4). Ursache ist die entgegengesetzte Sperrreihenfolge in zwei Diensten. Die Daten blieben konsistent.
- **F4-07:** Die Zustandsfolge enthält zwei Übergänge, die in der Spezifikation nicht vorkommen (ADR 310 friert sie ein); eine Ablehnung speichert keinen Grund.
- **F4-08:** Gäste können sich mit derselben Adresse beliebig oft anmelden (wie F6-08).
- **F4-09:** Ist die erste Person auf der Warteliste nicht teilnahmeberechtigt, blockiert sie alle dahinter; ein Storno durch die Verwaltung wird dann sogar zurückgerollt.
- **F4-10:** Storniert jemand selbst, entsteht kein Angebot, nur ein Ereignis ohne Abnehmer. Die Warteliste lässt sich dadurch nicht umgehen, aber auch niemand rückt nach.
- **F4-11:** Je Veranstaltung gibt es nur ein Kontingent, die Platzzahl lässt sich nicht ändern, und die Teilnahmeberechtigung wird aus den aktuellen Profilwerten statt aus der Momentaufnahme gelesen.
- **F4-12:** Zwei Tests bestehen nur wegen eines früheren Tests (wie F3-05).

Niedrig: **F4-13** (Ereignisnamen und öffentliche Hooks weichen vom Katalog ab), **F4-14** (Sammelpunkt, unter anderem Priorität immer 0, globale Eindeutigkeit von Befehlskennungen).

**Testqualität:** 33 Integrationstests gegen eine echte Datenbank und ein echter Test mit 50 Prozessen. Nicht abgedeckt sind Fristen und Verfall, die vollständige Zustandsmatrix, Einstellungen (per SQL gesetzt) und echte WordPress-Rollen.

### 3.4 M5 – Einwilligungen, Datenschutz, Mail, Export (PR 5, ohne Merge geschlossen; bewertet am Stand `027af05`)

Vollständiger Prüfbericht: [berichte/E4_M5.md](berichte/E4_M5.md) (21 Befunde). Probetests: [probes/e4/M5ProbeTest.php](probes/e4/M5ProbeTest.php) (15 Tests, 256 Zusicherungen) und [probes/e4/m5-concurrency.php](probes/e4/m5-concurrency.php) (zwölf parallele Prozesse).

| Paket | Inhalt | Urteil | Aufwand | Befunde |
|---|---|---|---|---|
| M5-01 | Einwilligungstexte als unveränderliche Versionen | ÜBERNEHMEN | S | F5-12 (Hinweis) |
| M5-02 | Einwilligungsnachweis und Widerruf (ADR 304) | ÜBERARBEITEN (Kern bleibt) | M | F5-11, F5-16 |
| M5-03 | Mailvorlagen mit Anpassung je Organisation | ÜBERARBEITEN | M | F5-07 |
| M5-04 | Mailversand über Warteschlange, kein Doppelversand | ÜBERARBEITEN | M | F5-06, F5-07, F5-17, F5-21 |
| M5-05 | Auskunft und Löschung über die WordPress-Datenschutzwerkzeuge | ÜBERARBEITEN | L | F5-03, F5-04, F5-10, F5-20 |
| M5-06 | Aufbewahrungsfristen (Probelauf, Sperre, Löschen, Anonymisieren) | ÜBERARBEITEN | L–XL | F5-01, F5-02 |
| M5-07 | Exportaufträge mit geschützter Ablage | ÜBERARBEITEN | M | F5-05, F5-08, F5-09, F5-15, F5-18 |
| M5-08 | CSV-Erzeugung mit Formelschutz | ÜBERARBEITEN | S–M | F5-05, F5-14 |
| M5-09 | Betriebsansicht für Fehler und Klärungsfälle | ÜBERARBEITEN | L | F5-01, F5-04, F5-13 |
| M5-10 | Fehlerfall-Tests | ÜBERNEHMEN | S–M | Tests nach Nacharbeit ergänzen |

**Ergebnis M5: 2 ÜBERNEHMEN, 8 ÜBERARBEITEN, kein kritischer Befund.** Die Bausteine sind handwerklich solide. Das Ziel des Meilensteins („der Datenschutz-Lebenszyklus funktioniert“) ist aber nicht erreicht.

**Was gehalten hat (beobachtet):** Einwilligungen liegen nur an einer Stelle, als nur-anfügbarer Datensatz mit Textversion, handelnder und betroffener Person; es gibt keinen zweiten Ja/Nein-Wert daneben. Ein Widerruf wird unter zwölf parallelen Prozessen genau einmal wirksam. Vorlagen wehren Header- und HTML-Einschleusung ab. `wp_mail()` wird nur an einer Stelle aufgerufen; kein Doppelversand. Exportdateien liegen außerhalb des Webverzeichnisses (Verzeichnis 0700, Datei 0600), sind an den Auftraggeber gebunden und werden per Prüfsumme kontrolliert. Das Audit enthält keine personenbezogenen Inhalte. Mit einer zweiten, echt angelegten Organisation gab es keinen Durchgriff. Alle 87 Mailadressen in den Tests enden auf `@example.invalid`.

**Hohe Befunde**

| Nr. | Befund | Beleg | Von mir nachgeprüft |
|---|---|---|---|
| F5-01 | **Aufbewahrungsfristen sind nicht betreibbar.** Regeln anlegen, Sperren setzen und der eigentliche Lauf haben im Produkt keinen Aufrufer; es gibt keinen geplanten Lauf. Die Betriebsansicht bietet nur einen Probelauf über die ersten 25 Kandidaten. Auf einer echten Installation wird nie etwas gelöscht. | `RetentionService.php:79,115,182`; `M5OperationsScreen.php:137–138` | Suche nach Aufrufern wiederholt: nur `dry_run` wird aufgerufen |
| F5-02 | **Die Fristenlogik erfasst die wichtigsten Daten nicht.** Es gibt drei feste Kombinationen. Personen mit einer angenommenen Anmeldung werden nie erfasst; Auslöser „Veranstaltungsende“, gespeicherte Mails, Audit und Einwilligungsnachweise fehlen. Anonymisieren lässt die Kontaktadresse der Anmeldung stehen. | `RetentionService.php:32–45`; `RetentionRepository.php:71,128,153–181` | nur Prüfbericht |
| F5-03 | **Löschung lässt wesentliche personenbezogene Daten stehen:** Kontaktadresse der Anmeldung, Formularantworten, gespeicherte Mails mit Empfänger und Text, Kontoverknüpfung, Vertretungen. Das Plugin meldet das WordPress ehrlich als „Daten zurückbehalten“, bietet aber kein Mittel für den Rest. | `PrivacyAccountGateway.php:202–241` | nur Prüfbericht |
| F5-04 | **Für die „manuelle Klärung“ gibt es kein Werkzeug.** Bei Gästen ohne Konto und bei geteilten Familienadressen endet Auskunft und Löschung mit „manuelle Klärung nötig“. Danach kann niemand eine bestimmte Person gezielt exportieren oder löschen. | `PrivacyAccountGateway.php:29–67`; `M5OperationsScreen.php:129–136` | nur Prüfbericht |
| F5-06 | **Fehlgeschlagene Mails werden nie automatisch erneut versucht.** Eine nach einem Absturz „in Zustellung“ hängende Mail bleibt für immer liegen. Betroffen sind zeitkritische Mails (Gastbestätigung, Platzangebot mit Frist). | `EmailMessageRepository.php:100–172`; `EmailDeliveryWorker.php:49–60` | nur Prüfbericht |
| F5-07 | **Vorlagenanpassungen wirken nicht; vier von sechs Vorlagen werden nie versendet.** Die beiden sendenden Dienste nehmen fest die eingebaute deutsche Vorlage. Der Dienst für Statusmails (Anmeldung eingegangen, storniert, Veranstaltung abgesagt, Widerruf) hat keinen Aufrufer. Einen Vorlageneditor gibt es nicht. | `GuestVerificationDeliveryService.php:112–129`; `WaitlistOfferDeliveryService.php:74–92`; `EmailMessageService.php:66` | Suche nach Aufrufern wiederholt, gleiches Ergebnis |

**Mittlere Befunde (Auswahl)**

- **F5-05:** Ein Export mit mehr als 5.000 Zeilen scheitert vollständig, auch als Hintergrundauftrag.
- **F5-08, F5-09:** Fehlt ein sicherer Ablageort, wird der Export trotzdem angenommen und scheitert erst später ohne Hinweis im Systemzustand. Bei Deaktivierung bleiben fertige Exportdateien und geplante Aufgaben liegen. Wie sich das temporäre Verzeichnis bei IONOS verhält, ist ungeprüft (E6).
- **F5-10:** Die Auskunft enthält interne Nummern und Felder, die für Betroffene ausgeblendet sein sollen; die Löschung wird ohne auslösenden Benutzer protokolliert.
- **F5-11:** Ein Widerruf wird nur dokumentiert. Er ändert nichts an der Anmeldung, benachrichtigt niemanden und ist für Gäste nicht möglich. Die Spezifikation legt die Wirkung nicht fest – das ist eine Fachentscheidung des Betreibers.
- **F5-12:** Ein neuer Einwilligungstext erreicht bereits veröffentlichte Formulare nicht, und nichts weist darauf hin.
- **F5-14:** Der Formelschutz der CSV-Datei hat Lücken (Semikolon, Vollbreitenzeichen). Die Wirkung in Excel ist nicht geprüft.

Niedrige Befunde (F5-15 bis F5-21) stehen im Prüfbericht. Zwei davon berühren Vorgaben des Betreibers: **F5-20** (kein Textbaustein für die Datenschutzerklärung – gehört zum neuen Paket „Datenschutztexte“ aus D1-7) und **F5-21** (kein Schutz gegen Mailversand aus einer Testumgebung – wichtig für die Testseite, siehe [E5](E5_BETRIEB.md)).

**Eigene Ergänzung (gelesen, nicht gemessen):** Mail- und Exportwarteschlange reihen ihre Aufträge mit demselben Muster ein, das auf `main` nur einen Auftrag je Durchlauf zulässt (F2-02): `EmailDeliveryWorker.php:60`, `ExportJobWorker.php:73`. Der Durchsatz der Mailzustellung ist deshalb zusammen mit F2-02 zu korrigieren und mit einem Lasttest zu belegen.

**Testqualität:** 49 Integrationstests mit guten Negativfällen. Schwächen: Die Tests zur Trennung der Organisationen arbeiten mit erfundenen Organisationsnummern statt mit einer zweiten angelegten Organisation, echte Parallelität fehlt, und mehrere Tests schreiben die Lücken als Sollverhalten fest (Löschrückstände, übersprungene aktive Anmeldungen).

### 3.5 M6 – REST, Verwaltung, Portal, Blöcke (PR 6, `027af05`)

Vollständiger Prüfbericht: [berichte/E4_M6.md](berichte/E4_M6.md) (22 Befunde, Routeninventar mit 40 Handlern). Probetest: [probes/e4/M6ProbeTest.php](probes/e4/M6ProbeTest.php) (164 REST-Aufrufe gegen das gebootete Plugin mit echten WordPress-Rollen).

| Paket | Inhalt | Urteil | Aufwand | Befunde |
|---|---|---|---|---|
| M6-01 | REST-Grundgerüst, Fehlervertrag | ÜBERARBEITEN | S | F6-05, F6-06, F6-12 |
| M6-02 | Personen- und Anmelde-Endpunkte | ÜBERARBEITEN | M | F6-01, F6-07, F6-10, F6-11 |
| M6-03 | Endpunkte für Veranstaltung, Formular, Kapazität, Einwilligung, Export | ÜBERARBEITEN | L | F6-02, F6-03, F6-04, F6-08, F6-09 |
| M6-04 | Admin-Listen Personen und Anmeldungen | ÜBERARBEITEN | M | F6-01, F6-05, F6-10, F6-13 |
| M6-05 | Admin für Formulare, Kommunikation, Datenschutz, Systemzustand | ÜBERARBEITEN | L | F6-02, F6-14, F6-15 |
| M6-06 | Fünf Blöcke | ÜBERNEHMEN | S | F6-16, F6-17 (Nacharbeit) |
| M6-07 | Portal für eigene und vertretene Personen | ÜBERARBEITEN | L | F6-18 |
| M6-08 | Progressive Verbesserung im Formular | ÜBERNEHMEN | S | – |
| M6-09 | Barrierefreiheit | ÜBERARBEITEN | M | F6-17, F6-19 |
| M6-10 | Drei Hauptabläufe von Anfang bis Ende | ÜBERARBEITEN | M | F6-02, F6-03, F6-20, F6-21 |

**Ergebnis M6: 2 ÜBERNEHMEN, 8 ÜBERARBEITEN.** Der vorhandene Code ist sauber und statisch fehlerfrei. Der hohe Aufwand bei M6-03, M6-05 und M6-07 entsteht, weil Funktionen fehlen, nicht weil der vorhandene Code schlecht wäre.

**Was gehalten hat (beobachtet):** Die Trennung nach Organisation und Person hielt in allen Negativtests: anonym (401 auf allen geschützten Routen), angemeldet ohne Recht, fremde Person (zehn Objektrouten, Antwort identisch zu „nicht vorhanden“), Administrator einer anderen Organisation. Massenzuweisung (`status` im Anfragerumpf) wird abgelehnt. Die Token für Gastbestätigung und Wartelistenangebot sind 256 Bit lang, nur als Hash gespeichert, einmal verwendbar und verraten nicht, ob eine Adresse bekannt ist. Blockausgaben maskieren Markup im Veranstaltungstitel.

**Hohe Befunde**

| Nr. | Befund | Beleg | Von mir nachgeprüft |
|---|---|---|---|
| F6-01 | **Die Rolle „Viewer“ kann schreiben.** Über REST: Anmeldung stornieren (200), Einwilligung widerrufen (201), Anmeldung für eine beliebige Person anlegen (201). Die Admin-Oberfläche zeigt dem Viewer die Stornoschaltfläche. Ursache ist die Rechtezuordnung aus M2 (F2-03 in [E3](E3_MAIN_M0_M2.md)); mit M6 wird sie von außen erreichbar. | `PolicyService.php:57–59`, `CapabilityRegistry.php:48`, `RegistrationController.php:51,56` | Zuordnung im Code gelesen; Verhalten vom Prüfer beobachtet |
| F6-02 | **Mit den ausgelieferten Oberflächen lässt sich nichts einrichten.** Es gibt keinen Weg, eine Veranstaltung öffentlich zu schalten, Termine oder Plätze anzulegen, ein Formular zu binden, Personen anzulegen, Konten zu verknüpfen oder Rollen zuzuweisen. Die Tests erledigen das mit Hilfsskripten und direktem SQL. Die Blöcke zeigen deshalb dauerhaft „No public events are available.“ | kein Aufrufer für `EventService::configure`, `add_occurrence`, `create_general_bucket`, `PersonService::create`, `AssignmentService`, `DelegationService::grant` in `src/`; `tests/Fixtures/m610-live-seed.php:75` | Suche nach Aufrufern wiederholt, gleiches Ergebnis |
| F6-03 | **Die Warteliste rückt nie nach.** Die Methoden zum Anbieten, Nachrücken und Verfallenlassen eines Platzes haben im Produkt keinen Aufrufer; das Ereignis `capacity.promotion_requested` hat keinen Abnehmer. Angemeldete Mitglieder können ein Angebot nicht annehmen (nur Gäste über Link). | `CapacityLifecycleService.php:133,164,281,373,431`; `M610EndToEndTest.php:446` löst das Angebot von Hand aus | Suche nach Aufrufern wiederholt, gleiches Ergebnis |
| F6-20 | **Verweise auf Dreamloud im Branch.** Ein Workflow, ein Skript, ein MU-Plugin und Betriebsdokumente zeigen fest auf eine Subdomain von `dreamloud.de`; drei Browser-Testdateien nennen sie ebenfalls. Im Produktcode gibt es keinen Treffer. Nichts davon wurde ausgeführt. | `.github/workflows/uop-staging.yml:96,148`, `scripts/staging-probe.mjs`, `staging/mu-plugins/uop-staging-guard.php`, zehn Dateien insgesamt | Dateiliste per Suche bestätigt |

**Mittlere Befunde (Auswahl)**

- **F6-04:** Gastanmeldung und Wartelistenangebot sind ab Werk aus und nur über einen Code-Filter einschaltbar. Nach der Entscheidung D1-5 (Gäste je Veranstaltung mit E-Mail-Bestätigung) braucht 1.0.0 dafür eine Einstellung je Veranstaltung mit Rechteprüfung und Audit.
- **F6-05:** Eine verweigerte Berechtigung wird als 409 „Konflikt“ gemeldet; die Oberfläche sagt dann „Datensatz wurde geändert“. Ein vorhandener Test schreibt das sogar fest.
- **F6-06:** Schreibrouten prüfen an der Route nur das Leserecht oder gar nichts (`__return_true`); die Schreibprüfung sitzt allein im Dienst. Anfrageschemata fehlen an den Routen.
- **F6-08:** Der Schutz gegen Massenanfragen zählt nur je IP-Adresse und ist nicht atomar. Jede Gasteinsendung legt eine neue Person „Guest“ an; gleiche Adresse und Veranstaltung ergeben Dubletten; unbestätigte Datensätze werden nicht aufgeräumt.
- **F6-10:** Ein Event Manager, der nur einer Veranstaltung zugewiesen ist, bekommt in allen Admin-Listen 403.
- **F6-14:** „Systemzustand“ zeigt nur den Schemastand, nicht Warteschlange, Cron, Mailtest und letzte Fehler.
- **F6-17:** Oberflächentexte sind fest englisch und nicht übersetzbar (kein `load_plugin_textdomain`, keine Skriptübersetzungen), Mails fest deutsch. Nach D1-6 (Deutsch und Englisch) ist das für 1.0.0 nachzuholen.
- **F6-18:** Das Portal kann Person wählen, Namen ändern, stornieren und Zugriff auf ein Kind beantragen. Es fehlen: Einwilligungen einsehen und widerrufen, Angebot annehmen, Anmeldedetail mit Antworten, Profil, Datenschutzbereich.
- **F6-19:** Im Anmeldeformular fehlen Fehlerzusammenfassung und Feldfehler; der Server liefert bei ungültigen Eingaben keinen Feldbezug.
- **F6-21:** Der dritte Hauptablauf „Mitarbeiter meldet Mitglied an“ hat keine Oberfläche und keinen Browser-Nachweis.

Niedrige Befunde (F6-07, F6-09, F6-11, F6-12, F6-15, F6-16, F6-22) stehen im Prüfbericht.

**Testqualität:** 141 Integrationstests sind grün, aber alle M6-Tests ersetzen die Rechteprüfung durch „Administrator darf alles, alle anderen nichts“ und setzen die Dienste von Hand zusammen. Eingeschränkte Rollen und die echte Verdrahtung des Plugins kommen nicht vor. Deshalb konnten F6-01, F6-02, F6-03 und F6-10 bei grüner Suite bestehen. Die Browser-Tests wurden in der Evaluation nicht ausgeführt; alle Aussagen zu Darstellung und Tastaturbedienung beruhen auf Code und CSS (L1).

**Folgen aus D1 für M6:** Der Selbstbedienungsweg „Zugriff auf ein Kind beantragen“ entfällt in 1.0.0 (Abschnitt 4). Dafür braucht die Verwaltung eine Oberfläche, mit der ein Administrator Personen anlegt, Konten verknüpft und Vertretungen einrichtet – das ist Teil des fehlenden Einrichtungswegs (F6-02).

### 3.6 Unabhängige Zweitprüfung des zusammengeführten Stands

Nach Abschnitt 3.4 des Evaluationsplans hat eine weitere Prüfung den zusammengeführten Stand aus Abschnitt 2 (`main` plus Produktcode M3–M6) auf Sicherheit und Datenintegrität untersucht, ohne die Ergebnisse der vier Paketprüfungen zu kennen. Bericht: [berichte/E4_SEC.md](berichte/E4_SEC.md). Probetests: [probes/e4/SecProbeTest.php](probes/e4/SecProbeTest.php) (9 Tests, 102 Zusicherungen) und [probes/e4/sec/](probes/e4/sec/). Ergebnis: **11 Befunde (1 hoch, 3 mittel, 7 niedrig), keiner kritisch.**

**Was beide Prüfungen unabhängig voneinander gefunden haben**

| Zweitprüfung | Paketprüfung | Abgleich |
|---|---|---|
| Viewer kann Anmeldungen anlegen und stornieren und Einwilligungen widerrufen (hoch) | F6-01, F2-03 | **Bestätigt**, zusätzlich mit der vollständigen Verdrahtung des Plugins wiederholt. Neu dabei: Die Einwilligung für die fremde Person wird als „erteilt“ im Namen der Verwaltung gespeichert, ohne Erklärung. Dasselbe gilt für die Rolle „Staff“. |
| Gastanmeldung: Begrenzung umgehbar, keine Dublettenprüfung, kein Aufräumen (mittel) | F6-08, F4-08 | **Bestätigt und gemessen:** 30 gleichzeitige Anfragen von einer Adresse wurden alle angenommen; die Grenze im Code ist 6. |
| Warteliste ohne Automatik, abgelaufene Angebote halten Plätze (mittel) | F6-03, F4-02 | **Bestätigt.** Die Zweitprüfung stuft „mittel“ ein, weil kein Angriff nötig ist; als Mangel am Kernablauf bleibt es in dieser Bewertung „hoch“. |
| Token im Klartext in der Mailtabelle (niedrig) | F4-01, F5-17 | **Bestätigt.** Dritte Einstufung desselben Sachverhalts; es bleibt bei „mittel“ (Abschnitt 3.3). |
| Existenz einer Personen-ID prüfbar (niedrig) | F6-07 | Bestätigt. |
| „Einladungscode“ ist die normale Personen-ID (niedrig) | P4-F05 | Bestätigt; entfällt mit dem Abschalten des Selbstbedienungs-Antrags. |
| Löschung und Aufbewahrung lassen Inhalte stehen (niedrig) | F5-02, F5-03 | Bestätigt. Die Zweitprüfung stuft „niedrig“ ein, weil es kein Angriffsweg ist; gemessen am Ziel des Meilensteins (Datenschutz-Lebenszyklus) bleibt es „hoch“. |

**Was nur die Zweitprüfung gefunden hat**

| Nr. | Schwere | Befund | Beleg |
|---|---|---|---|
| Z4-01 | mittel | **WordPress-Redakteure ohne jedes Plugin-Recht können Veranstaltungen sperren und endgültig löschen.** Der Beitragstyp nutzt die normalen Beitragsrechte. Nach dem Löschen bleiben Anmeldungen und vergebene Plätze ohne Veranstaltung zurück. Das ist die Kehrseite von F3-01 und wird mit derselben Korrektur behoben (eigene Rechte für den Beitragstyp, Löschen bei aktiven Anmeldungen sperren). | `EventModule.php:42,45`; beobachtet: Entwurf setzen 200, endgültig löschen 200, 2 Anmeldungen und 1 Platz bleiben |
| Z4-02 | niedrig | Die Bestätigung einer Gastanmeldung lässt sich von Dritten sperren: zehn falsche Token, und der richtige wird abgewiesen. Der Angreifer braucht die Kennung aus dem Mail-Link. | `RegistrationController.php:363–369` |
| Z4-03 | niedrig | Für angemeldete Nutzer wird die Sichtbarkeit der Veranstaltung nicht geprüft: Wer die Kennung einer nicht öffentlichen Veranstaltung kennt, kann sich anmelden. | `RegistrationService.php:162,165` |
| Z4-04 | niedrig | Die Obergrenze der Schutzstufe gilt nicht für den Namen: Eine Zuweisung mit Grenze „öffentlich“ sieht trotzdem alle Namen, auch die von Kindern. | `M6ReadService.php:167–177` |
| Z4-05 | Hinweis | Bei einer Vertretung, die nur für eine Veranstaltung gilt, sieht der Elternteil das Kind weder im Portal noch als Person, kann es aber anmelden. | Zweitprüfung, Abschnitt 5 |

**Was die Paketprüfungen gefunden haben und die Zweitprüfung nicht:** vor allem die funktionalen Lücken, die kein Angriffsweg sind – Manager-Rollen ohne Zugriff auf Veranstaltungen (F3-01), Statusmails ohne Auslöser (F5-07), keine Wiederholung von Mails (F5-06), Deadlock bei Absage (F4-05), reihenfolgeabhängige Tests (F3-05, F4-12). Das war bei einem Auftrag mit Schwerpunkt Sicherheit zu erwarten und ist kein Widerspruch.

**Was die Zweitprüfung als solide bestätigt (ausgeführt):** kein Fremdzugriff zwischen Teilnehmenden; Teilnehmende können eigene Anmeldungen nicht selbst annehmen; Vertretung nur im vereinbarten Umfang, Einwilligung durch Vertreter nur mit eigener Erklärung; genau eine Zusage bei 50 gleichzeitigen Entscheidungen; Admin-Formulare verwerfen ungültige Nonces; gleichlautende Antwort auf gültige, falsche, abgelaufene und unbekannte Token. Gelesen: SQL durchgehend mit Platzhaltern; die Organisation kommt ausschließlich aus einer serverseitigen Einstellung, keine Anfrage kann sie wählen; Ausgaben durchgehend maskiert.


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

Bewertet sind alle 25 offenen Pull Requests. Geschlossen oder gemergt wird erst nach Entscheidung D2. Archiv-Tags halten die Commits dauerhaft erreichbar (Abschnitt 6.3).

| PR | Inhalt | Lage | Empfehlung |
|---|---|---|---|
| 1 | M0/M1, erste Fassung (nicht als Entwurf markiert) | keine gemeinsame Historie mit `main`; Inhalt ist seit `2846109` auf `main` | **Schließen** (ersetzt) |
| 3 | M3, alte Fassung | Basis-Branch gibt es nur noch im alten Stapel; ersetzt durch PR 62 | **Schließen** (ersetzt) |
| 6 | M6 mit M3–M5 | Quelle für die Integration (Abschnitt 6) | **Schließen** nach Archiv-Tag `archive/stack-m6` |
| 11, 37–42 | P4-01 bis P4-03 | nach D1-1 nicht Teil von 1.0.0 (Abschnitt 4) | **Schließen** nach Archiv-Tags `archive/p4-chain` und `archive/p4-02` |
| 43, 44 | O04 Cron-Nachweise, auf dem P4-Stapel | Zeitsteuerung wird nach E5 neu gelöst (Abschnitt 4) | **Schließen**; im Archiv-Tag `archive/p4-chain` enthalten |
| 62 | M3 auf `main` portiert | Quelle für die Integration von M3 (Abschnitte 3.2 und 6) | **Schließen** nach Archiv-Tag `archive/m3-port` |
| 17, 19, 20, 21, 25, 26, 28, 32 | Eigene Backup-Pipeline: CircleCI-Pilot, GitHub-Releases, Verschlüsselung mit age und OpenPGP, SSH-Metadaten | durch den Betreiberentscheid „nur IONOS“ vom 06.12.2026 gegenstandslos; PR 20 und 32 nennen Dreamloud als Vorlage | **Schließen**, Branches nach D2 löschen |
| 35 | Live-Baseline vom 04.11.2026 und dauerhafte Freigaben des Betreibers für kostenlose Werkzeuge; ändert `AGENTS.md` | 336 Commits hinter `main`; die Baseline ist seit dem Reset der Testseite überholt | **Schließen.** Die Freigaben und die korrigierte Repository-Adresse wandern in die neue `AGENTS.md` (E1) |
| 47 | Workflow zur Lese-Prüfung der GitHub-App und Diagnose für CircleCI | 336 Commits hinter `main`; Nutzen entfällt mit der Vereinfachung der CI (E1) | **Schließen** |
| 63 | Masterplan 2.12 mit Zuständigkeiten je Paket (nicht als Entwurf markiert) | 320 Commits hinter `main`; wird durch die neue Roadmap abgelöst | **Schließen** nach D3 |
| 81 | Betreiberentscheid „nur IONOS“ in den Plandokumenten (PR des Betreibers) | aktuell, sechs Commits hinter `main`; war nur wegen der inzwischen behobenen Abhängigkeitswarnung rot | **Übernehmen:** `main` hineinmergen, CI abwarten, mergen. Der Inhalt ist geltende Entscheidung und fehlt auf `main` |

## 6. Integrationsstrategie (Vorschlag für D2)

### 6.1 Drei Wege

| Weg | Beschreibung | Bewertung |
|---|---|---|
| A | Die alten Pull Requests der Reihe nach mergen | **Nicht möglich.** Keine gemeinsame Historie mit `main`; die Basis-Branches der PRs 3 und 6 gehören zu geschlossenen PRs. |
| B | Den ganzen Produktcode des Stapels in einem Schritt auf `main` legen und danach korrigieren | Technisch machbar (Abschnitt 2). Aber: `main` enthielte dann 88 neue Dateien mit 13 hohen Befunden und Abläufen, die niemand bedienen kann; die Härtung aus PR 62 ginge verloren; eine Prüfung in überschaubaren Teilen wäre nicht mehr möglich. Der bisherige Fehler – viel Code, wenig Nachweis – würde wiederholt. |
| C | **Versionsweise übertragen:** Für jede Version der Roadmap werden die zugehörigen Dateien aus dem Stapel (bei M3 zusätzlich aus PR 62) auf einen frischen Branch von `main` geholt, abgeglichen, korrigiert, mit Tests für echte Rollen versehen, unabhängig gegengeprüft und auf der Testseite ausprobiert. | **Empfehlung.** `main` bleibt jederzeit lauffähig und geprüft. Der vorhandene Code wird genutzt, aber nichts kommt ungeprüft hinein. |

Weg C ist möglich, weil das Datenbankschema in M3–M6 unverändert ist (28 Tabellen, identisch mit `main`) und sich nur 13 vorhandene Dateien überschneiden.

### 6.2 Vorgehen je Gruppe

| Gruppe | Quelle | Vorgehen | Version der Roadmap ([E7](E7_ROADMAP_1.0.0_ENTWURF.md)) |
|---|---|---|---|
| M3 | PR 62 und Stapel | Abgleich je Datei (17 von 28 Dateien unterscheiden sich); Korrekturen F3-01 bis F3-13 | 0.3.0 |
| ADR 311, 312 | P4-Kette | zusammen mit M3 übernehmen; die ADR-Texte kommen in die Spezifikation auf `main` | 0.3.0 |
| M4 | Stapel | übertragen und korrigieren; Anmeldung zuerst, Plätze und Warteliste danach | 0.4.0, 0.5.0 |
| M5 | Stapel | aufteilen: Einwilligungstexte, Nachweis und Mail früh; Export, Auskunft, Löschung, Fristen später | 0.3.0 bis 0.7.0 |
| M6 | Stapel | aufteilen nach Abläufen: REST-Grundgerüst, Einrichtung, Blöcke und Portal, Verwaltungslisten. Die fehlenden Bedienwege werden neu gebaut. | 0.3.0 bis 0.6.0 |
| 13 überlappende Dateien | `main` und Stapel | wie in Abschnitt 2 (je Datei festgelegt) | 0.2.0, 0.3.0 |
| Selbstbedienungs-Antrag für Vertretungen (Teil von M6) | Stapel | nicht ausliefern; Archiv-Tag | nach 1.0.0 |
| P4-01, P4-02, P4-03 | P4-Kette, PR 37 | nicht übernehmen; Archiv-Tags | nach 1.0.0 |
| Cron-Nachweise (PR 43, 44) | P4-Kette | nicht übernehmen; die Zeitsteuerung wird nach [E5](E5_BETRIEB.md) neu gelöst. Die Prüfung der Standardorganisation im Systemzustand wird übernommen. | 0.2.0, 0.9.0 |
| Dateien mit Bezug zu Dreamloud | Stapel | **nicht übernehmen** | – |
| Dokumente, Workflows und Skripte des Stapels | Stapel | nicht übernehmen; was gebraucht wird, entsteht neu auf `main` | – |

### 6.3 Was mit den Pull Requests und Branches geschieht

Die Empfehlung je Pull Request steht in Abschnitt 5. Zusammengefasst, nach Zustimmung in D2:

1. **PR 81 übernehmen** (Betreiberentscheid „nur IONOS“).
2. **Sichern, dann schließen:** Für die Stände, aus denen noch Code geholt wird, setze ich vor dem Schließen Archiv-Tags: `archive/stack-m6` (`027af05`), `archive/m3-port` (`4fb50cb`), `archive/p4-chain` (`da3538b`), `archive/p4-02` (`630a62c`). Die Commits bleiben damit dauerhaft erreichbar, auch wenn die Branches gelöscht sind.
3. **Schließen mit kurzer Begründung und Verweis auf dieses Dokument:** PR 1, 3, 6, 11, 17, 19, 20, 21, 25, 26, 28, 32, 35, 37–44, 47, 62; PR 63 nach D3.
4. **Branches** nach der Aufräumliste in [E1](E1_REPO_ORGANISATION.md) (A-08).

Die Übertragung arbeitet danach gegen die Tags. Die Liste der offenen Pull Requests zeigt dann nur noch laufende Arbeit.

### 6.4 Fragen an den Betreiber (D2)

1. Einverstanden mit Weg C (versionsweise übertragen statt mergen)?
2. Darf ich die Archiv-Tags setzen, PR 81 mergen und die übrigen genannten Pull Requests mit Begründung schließen?
3. Darf ich die Aufräumliste aus [E1](E1_REPO_ORGANISATION.md) umsetzen (A-01 bis A-10, A-13, A-14)? A-11 und A-12 folgen erst nach D3.
4. Die vier Fragen aus [E1](E1_REPO_ORGANISATION.md), Abschnitt 5 (altes Repository, CircleCI, Zugangsdaten im jetzigen Repository, Löschen der Backup-Dateien).

## 7. Grenzen dieser Bewertung

- **Eine Umgebung:** Alle eigenen Tests liefen mit WordPress 7.2, PHP 8.3 und MariaDB 10.11. MySQL 8.0, PHP 8.4 und 8.5 sind nur über die damaligen CI-Läufe der Branches belegt.
- **Keine Browser-Tests:** Playwright wurde nicht ausgeführt. Alle Aussagen zu Darstellung, Tastaturbedienung und Barrierefreiheit beruhen auf Code und CSS (Belegstufe L1).
- **REST im Prozess:** Die Prüfungen riefen die REST-Schnittstelle innerhalb von PHP auf. Anmeldung über Cookies, Nonces und echtes HTTPS wurden nicht über echte Anfragen geprüft.
- **Keine Prüfung auf orgavela.com (L4):** Die Seite war nicht erreichbar, und es gibt derzeit keinen funktionierenden Installationsweg ([E5](E5_BETRIEB.md)).
- **Aufrufersuche:** Die Aussage „hat keinen Aufrufer“ beruht auf einer Textsuche im Quelltext. Aufrufe über dynamisch zusammengesetzte Namen sind damit nicht völlig ausgeschlossen; gefunden wurde keiner.
- **Der Probe-Zusammenbau** in Abschnitt 2 ist ein Messaufbau mit der Stapelfassung der M3-Dateien. Er ist kein geprüfter Integrationsstand.
- **Aufwände** sind Schätzungen aus der Codelektüre.
- **Die alten Betriebs-PRs** (Backup-Pipeline) wurden nach Inhalt und Lage bewertet, nicht Zeile für Zeile geprüft, weil sie durch den Betreiberentscheid gegenstandslos sind.
