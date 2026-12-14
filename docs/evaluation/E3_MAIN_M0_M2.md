# E3 – Bewertung von `main` (M0–M2, 24 Pakete)

**Stand:** 14.12.2026 | **Geprüfter Commit:** `main` = `8631d5e` | **Umgebung der eigenen Tests:** PHP 8.3.37, MariaDB 10.11, WordPress 7.2 (lokal, Wegwerf-Container, nur synthetische Daten)

**Belege:**
- **L2:** CI-Lauf 49294283510 auf genau diesem Commit ist vollständig grün (Qualität, Integration mit PHP 8.3/8.4/8.5 auf MySQL 8.0 und MariaDB 10.11, Paket-Smoke-Test).
- **L3:** Zusätzlich wurden je Paket eigene Positiv- und Negativtests geschrieben und ausgeführt. Die Probetests liegen unter `docs/evaluation/probes/e3/`. Sie sind absichtlich nicht Teil der CI, weil ein Teil von ihnen Mängel nachweist und deshalb fehlschlägt.
- Nach Abschnitt 3.4 des Evaluationsplans hat eine zweite, unabhängige Prüfung denselben Code ohne Kenntnis der ersten Ergebnisse untersucht (Abschnitt „Unabhängige Zweitprüfung“).

<!-- E3-ABSCHNITT-KERN -->

## M0 und M1 – Grundlage und Datenhaltung

**Kurzurteil:** Kein kritischer Mangel, kein Paket muss neu gebaut werden. Sieben von vierzehn Paketen können übernommen werden, sieben brauchen klar umrissene Korrekturen.

**Mit eigenen Tests bestätigt:**

- **Gleichzeitige Migration:** Sechs echte Prozesse auf leerer Datenbank; genau einer migriert, fünf brechen sauber ab. Danach eine Organisation, Systemzustand „gut“.
- **Deadlock:** Ein echter InnoDB-Deadlock wird genau einmal wiederholt; die Aktion nach dem Commit läuft nur für den erfolgreichen Versuch.
- **Kennungen:** 1.590 öffentliche Kennungen einschließlich Sonderbytes überstehen Speichern und Lesen fehlerfrei.
- **Aktivierung in ungeeigneter Umgebung:** Bei falscher Tabellen-Engine und bei fehlendem `vendor/` bricht die Aktivierung ab; das Plugin bleibt inaktiv und legt keine Tabellen an.
- **Deaktivierung:** Alle 28 Tabellen und die Standardorganisation bleiben erhalten.

### Urteil je Paket

| ID | Paket | Urteil | Beleg | Aufwand | Grund |
|---|---|---|---|---|---|
| M0-01 | Plugin-Start | ÜBERNEHMEN | L3 | S | Start, Aktivierung und Deaktivierung verhalten sich wie verlangt. Kleinigkeit: F1-14. |
| M0-02 | Abhängigkeiten und Build | ÜBERARBEITEN | L2 | S | Action Scheduler wird beigelegt, aber nicht geladen (F1-03); Lizenzangabe und Kopfdaten unstimmig (F1-17, F1-18). |
| M0-03 | Umgebungsprüfung | ÜBERNEHMEN | L3 | S | Prüfung greift für Web und Kommandozeile. Sie kostet bei jedem Seitenaufruf Abfragen (F1-08) und hat eine Lücke bei Datenbank-Drop-ins (F1-11). |
| M0-04 | Container und Modulverzeichnis | ÜBERNEHMEN | L2 | S | Ohne Befund. |
| M0-05 | Stil- und Analyse-Grundlage | ÜBERNEHMEN | L2 | S | Läuft in der CI. Die Prüfungen erfassen nur `src/` (F1-16). |
| M0-06 | Testgerüst | ÜBERNEHMEN | L2 | M | Tragfähig. Es fehlen Tests für Fehlerpfade (siehe unten). |
| M1-01 | Schema-Verzeichnis | ÜBERNEHMEN | L2 | S | 28 Tabellen werden in der CI gegen das Verzeichnis geprüft. Fest verdrahtete Zahlen (F1-12). |
| M1-02 | Migrationsverwaltung | ÜBERARBEITEN | L3 | M | Sperre und Wiederaufnahme funktionieren. Fehlerfälle sind nicht betriebstauglich (F1-01, F1-02, F1-09, F1-10). |
| M1-03 | Erstmigration | ÜBERARBEITEN | L3 | S–M | Prüfung der Standardorganisation hängt an einem änderbaren Wert (F1-07); enge Bindung an WordPress-Interna (F1-13). |
| M1-04 | Kennungen, Uhr, Korrelation | ÜBERARBEITEN | L3 | S–M | Kennungen sind korrekt. Die austauschbare Uhr wird kaum benutzt (F1-06); Binärwerte scheitern in bestimmten Abfragen (F1-05). |
| M1-05 | Transaktionen | ÜBERNEHMEN | L3 | S | Verhalten bei Deadlock und Abbruch wie verlangt. |
| M1-06 | Standardorganisation und Mandantengrenze | ÜBERARBEITEN | L3 | S | Genau eine Standardorganisation entsteht. Durchsetzung der Mandantengrenze ist lückenhaft abgesichert (F1-20). |
| M1-07 | Grundvertrag Datenzugriff | ÜBERARBEITEN | L3 | M | Nur ein Repository nutzt die gemeinsame Basis (F1-20); Falle bei Binärwerten (F1-05). |
| M1-08 | Migrations- und Schematests | ÜBERARBEITEN | L3 | S–M | Die Schemaprüfung übersieht Abweichungen auf Spaltenebene (F1-04); Fehlerpfade ungetestet. |

### Befunde

| Nr. | Schwere | Fundstelle | Befund | Vorschlag |
|---|---|---|---|---|
| F1-01 ✔ | **hoch** | `Installer.php:44,59–63`, `MigrationRunner.php:51–53,95–107` | **Verschiedene Codestände trugen dieselbe Versionsnummer.** `main` kennt nur Schema 1. Auf der Testseite lief vor dem Reset unter derselben Version 0.1.0-alpha.2 ein Stand mit Schema 2. Trifft `main` auf Schema 2, startet das Plugin nie, und jeder Seitenaufruf überschreibt den Migrationsstatus mit „fehlgeschlagen“. Durch den Reset ist der konkrete Fall entschärft; die Ursache besteht fort. | Jeder installierbare Stand bekommt eine eigene Versionsnummer. Der Fall „Datenbank ist neuer als der Code“ zeigt eine klare Meldung und verändert den Status nicht. |
| F1-02 ✔ | **hoch** | `Bootstrap.php:85–95`, `Installer.php:59–63` | **Eine fehlgeschlagene Migration wird bei jedem Seitenaufruf vollständig wiederholt,** auch für anonyme Besucher. Reproduziert: 445 Abfragen beim ersten, danach 272 Abfragen je Aufruf. | Fehlerzustand mit Zeitpunkt und Zähler speichern; Wiederholung nur in der Verwaltung, per Kommandozeile oder mit wachsendem Abstand. |
| F1-03 ✔ | **hoch** | `uop-core.php:53–57`, `composer.json:6` | **Action Scheduler wird nie geladen.** Entspricht F2-01. Beigelegt ist Version 3.9.3 (Juli 2025); aktuell ist 4.2.0, die Versionsvorgabe sperrt 4.x. | Loader einbinden und testen; über 4.x eigens entscheiden. |
| F1-04 | mittel | `SchemaInspector.php:31–36,48` | Die Schemaprüfung vergleicht den Zeichensatz nur je Tabelle. Eine einzelne Spalte in `latin1` besteht Prüfung, Migration und Systemzustand. Absteigende Indizes werden ebenfalls nicht erkannt. Reproduziert. Das ist genau der Fehlertyp, an dem die frühere WordPress.com-Testseite gescheitert ist. | Zeichensatz und Sortierung je Spalte vergleichen. |
| F1-05 | mittel | `WpdbConnection.php:129–133,165–167` | Abfragen mit einer binären Kennung scheitern, wenn die erste Tabelle der Abfrage keine Binärspalte hat. Reproduziert in 200 von 200 Fällen. Es schlägt sicher fehl, ist aber eine Falle für spätere Verknüpfungen. | Binärwerte als Hex-Literal binden und testen. |
| F1-06 | mittel | `FoundationModule.php:29` und acht Stellen in Repositories und Services | Die austauschbare Uhr ist nicht im Container registriert. Acht Stellen nutzen Datenbank- oder Systemzeit direkt. Zeitabhängige Regeln (Gültigkeit, Ablauf) sind dadurch schwer testbar. | Uhr als Dienst registrieren; Architekturtest gegen direkte Zeitaufrufe. |
| F1-07 | mittel | `InitialMigration.php:96–102` | Die Prüfung der Standardorganisation hängt am Kurznamen `default`. Wird er geändert, meldet das Plugin einen kritischen Zustand und verweigert die Aktivierung. Derzeit ohne Wirkung, weil es keine Organisationsverwaltung gibt. | Gegen die gespeicherte Kennung prüfen. |
| F1-08 | mittel | `Bootstrap.php:31–34`, `WpdbConnection.php:125` | Jeder Seitenaufruf, auch im Frontend, kostet vier Abfragen an `information_schema` und zwei ungepufferte Einstellungsabfragen; jede Datenbankabfrage sendet zusätzlich eine Prüfabfrage. | Ergebnis der Umgebungsprüfung puffern; Prüfabfrage nur vor Transaktionen und Sperren. |
| F1-09 | mittel | `MigrationRunner.php:99–106`, `Bootstrap.php:48,87` | Bei einem Fehler wird nur der Typ gespeichert, nicht der Schritt oder die Tabelle. Die Ursache wird ohne Protokolleintrag verschluckt. | Stabilen Fehlercode und betroffene Tabelle speichern und in Site Health zeigen. |
| F1-10 | mittel | `Bootstrap.php`, `Installer.php` | Tabellen können während eines Besucheraufrufs angelegt werden (reproduziert auf einer Multisite-Unterseite). Parallele Aufrufe laufen währenddessen ohne das Plugin. | Migration auf Verwaltung, Kommandozeile und Hintergrundlauf beschränken. |
| F1-11 | mittel | `WpdbConnection.php:37–39,121`, `ci.yml:62` | Datenbank-Drop-ins ohne `mysqli` bestehen die Umgebungsprüfung und scheitern erst später mit einer allgemeinen Meldung (aus dem Code abgeleitet, nicht getestet). Die CI prüft nur die Mindestversionen der Datenbanken. | Drop-in in der Umgebungsprüfung erkennen; aktuelle Datenbankversionen in die CI aufnehmen. |
| F1-12 | mittel | `SchemaManifest.php:29`, `Installer.php:60,76` | Die Zahlen „28 Tabellen“ und „Version 1“ sind an mehreren Stellen fest eingetragen. Jede weitere Migration muss diese Stellen anfassen. | Aus dem Verzeichnis und der Migrationsliste ableiten. |
| F1-13 | mittel | `WpdbConnection.php:60–93` | Das Anlegen des Schemas stützt sich auf interne Details von WordPress (unter anderem auf einen exakten Abfragetext). Ein WordPress-Update kann das brechen. | Abhängigkeit kapseln und mit einem Test gegen die jeweils aktuelle WordPress-Version absichern. |
| F1-14 | niedrig | 48 von 50 Klassendateien | Dateien haben keinen Schutz gegen direkten Aufruf; sechs enden dabei mit einem PHP-Fehler. Kein Datenabfluss, aber eine Vorgabe von WordPress.org. | Schutz ergänzen. |
| F1-15 | niedrig | `tests/packaging.php:9` | `schema/manifest.json` und `composer.lock` sind im installierten Plugin per HTTP abrufbar. Die Paketprüfung sieht nur die oberste Verzeichnisebene. | Paketprüfung vertiefen; Entwicklungsdateien nicht ausliefern. |
| F1-16 | niedrig | `.github/workflows/ci.yml`, `phpstan.neon.dist`, `phpcs.xml.dist` | Fremde Actions sind nicht auf einen Commit festgelegt; kein Scan auf Geheimnisse; statische Analyse und Stilprüfung erfassen `tests/` und `bin/` nicht. | In E1 aufgenommen. |
| F1-17 | niedrig | `uop-core.php`, `readme.txt`, `THIRD-PARTY-NOTICES.md` | Das Plugin nennt „GPL 2 oder später“. Der beigelegte Action Scheduler steht unter „GPL 3 oder später“. Das Paket ist damit insgesamt nur unter GPL 3 oder später weiterzugeben. Der Composer-Autoloader (MIT) fehlt in den Hinweisen. Das ist eine fachliche Einschätzung, keine Rechtsberatung. | Lizenzangabe auf „GPL 3 oder später“ vereinheitlichen oder die Kombination ausdrücklich erklären. |
| F1-18 | niedrig | `readme.txt:5`, Plugin-Kopf | „Getestet bis 7.1.1“, die CI testet 7.1.4, aktuell ist 7.2. Autor, Lizenzadresse, Schlagwörter und Änderungsprotokoll fehlen. Die Versionsnummer steht an fünf Stellen. | Eine Quelle für die Version; Kopfdaten vervollständigen. |
| F1-19 | niedrig | – | Es gibt keine Deinstallationsroutine. Nach dem Löschen bleiben 28 Tabellen und die Einstellungen. Das entspricht dem Standard der Spezifikation; die bewusste Vollentfernung fehlt (S-10 in E2). | Wie in E2 vorgeschlagen. |
| F1-20 | niedrig | `tests/Unit/ArchitectureTest.php:20` | Nur ein Repository nutzt die gemeinsame Basisklasse. Der Architekturtest erkennt Repositories am Dateinamen; drei Services halten eine direkte Datenbankverbindung. | Regel an der Klasse festmachen, nicht am Namen. |

### Fehlende Tests und unbelegte Aussagen

- Fehlerpfade ohne Test: Abweichung auf Spaltenebene, dauerhaft scheiternde Migration, echter Deadlock, echte gleichzeitige Prozesse, Wiederaufnahme mit Abweichung an einem bereits bestätigten Zwischenstand, Aktivierung über die Weboberfläche in ungeeigneter Umgebung.
- `docs/development.md` enthält Aussagen, die nicht stimmen oder nicht belegt sind: „Klassen sind beim Direktaufruf wirkungslos“ (widerlegt), „Sortierung wird geprüft“ (nur je Tabelle), „Action Scheduler ist eingebunden“ (ohne Loader), „getestet mit 7.1.1“ (veraltet).
- M1-01 verlangt maschinenlesbare Invarianten. Das Verzeichnis enthält nur Spalten und Indizes.

## M2 – Identität, Berechtigungen, Protokoll, Ereignisse

**Kurzurteil:** Das Gerüst trägt. Drei von zehn Paketen können unverändert übernommen werden, sechs brauchen Korrekturen, eines (die Berechtigungs-Regressionsmatrix) fehlt in der Sache. Im bisherigen Zählstand galten alle zehn als „implementiert“.

### Urteil je Paket

| ID | Paket | Urteil | Beleg | Aufwand | Grund |
|---|---|---|---|---|---|
| M2-01 | Person und Kontoverknüpfung | ÜBERNEHMEN | L3 | S | Eindeutigkeit je Organisation greift; gleiche E-Mail verknüpft nie automatisch; ein gescheiterter Versuch hinterlässt weder Protokoll noch Ereignis. Kleinigkeiten: F2-14, F2-15. |
| M2-02 | Beziehungen und Vertretungen | ÜBERARBEITEN | L3 | M | Selbst-Vertretung möglich (F2-04); Gültigkeitszeitraum nicht setzbar; für Beziehungen fehlt ein Service (F2-12). |
| M2-03 | Zuständigkeiten | ÜBERARBEITEN | L3 | S | Erneutes Zuweisen überschreibt Obergrenze und Zeitraum stillschweigend; Protokoll nicht rekonstruierbar (F2-11, F2-12). |
| M2-04 | Rollen und Rechte | ÜBERNEHMEN | L3 | S | 16 Rechte und 5 Rollen stimmen zeilenweise mit Phase 2 überein. Das Verfahren zur Deinstallation fehlt (F2-18). |
| M2-05 | Zentrale Berechtigungsprüfung | ÜBERARBEITEN | L3 | M | Falsche Zuordnung von Aktionen zu Rechten (F2-03), Generalschlüssel (F2-10), archivierte Organisation (F2-06), weitere Logikfehler (F2-07 bis F2-09). |
| M2-06 | Feldsichtbarkeit und Projektion | ÜBERARBEITEN | L3 | M | Obergrenze für sensible Angaben lässt sich umgehen (F2-04); Schreibaktionen prüfen Leserechte (F2-08); Abfragekosten (F2-17). |
| M2-07 | Protokoll | ÜBERARBEITEN | L3 | S–M | Keine personenbezogenen Inhalte im Normalfall, aber verschachtelte Werte werden ungeprüft geschrieben; Lücken bei Widerruf und Zuständigkeiten (F2-11). |
| M2-08 | Ereignis-Ausgang (Outbox) | ÜBERARBEITEN | L3 | M–L | Schreiben in derselben Transaktion ist korrekt. Die Zustellung funktioniert in einer echten Installation nicht (F2-01, F2-02) und ist nicht robust (F2-13). |
| M2-09 | Aktionen nach dem Commit | ÜBERNEHMEN | L3 | S | Ein Fehler in einer Erweiterung ändert das Ergebnis des Kommandos nicht; das übergebene Objekt ist unveränderlich. Fehlerzähler wird nirgends angezeigt (F2-16). |
| M2-10 | Regressionsmatrix Berechtigungen | NEU | L1 | L | Es gibt drei Unit- und vier Integrationstests, keine Matrix (F2-05). |

### Befunde

„Reproduziert“ heißt: mit einem eigenen Test auf echter Datenbank oder als Unit-Test nachgewiesen. Die mit ✔ markierten Befunde habe ich zusätzlich selbst am Code oder mit einem eigenen Test nachgeprüft.

| Nr. | Schwere | Paket | Fundstelle | Befund | Vorschlag |
|---|---|---|---|---|---|
| F2-01 ✔ | **hoch** | M2-08 | `uop-core.php:53`, `OutboxDispatcher.php:43,57` | **Ereignisse werden in einer echten Installation nie zugestellt.** Action Scheduler ist beigelegt, wird aber nicht geladen. Eigener Test auf frischem WordPress 7.2: nach Aktivierung existiert `as_schedule_recurring_action` nicht, es gibt keine Tabellen und keinen geplanten Lauf. Die Tests bemerken das nicht, weil sie eine Ersatzfunktion einsetzen. `THIRD-PARTY-NOTICES.md:3` kündigt den Anschluss für „später“ an. | Loader einbinden (eine Zeile, im M6-Stapel bereits vorhanden); fehlende Warteschlange in Site Health als Fehler zeigen; Test ohne Ersatzfunktion. |
| F2-02 ✔ | **hoch** | M2-08 | `OutboxDispatcher.php:81` | **Je Lauf wird nur ein Ereignis eingereiht.** Der Aufruf verlangt „eindeutig“. Action Scheduler 3.9.3 prüft Eindeutigkeit nur über Hook und Gruppe, nicht über die Argumente (`ActionScheduler_DBStore.php:185–210`). Reproduziert: fünf offene Ereignisse, ein eingereihter Auftrag. Bei fünf Minuten Abstand sind das rund 288 Ereignisse am Tag für die ganze Installation. Der Fehler steckt ebenso im M3–M6-Stapel. | Ohne Eindeutigkeit einreihen (die Doppelverarbeitung verhindert bereits `find_pending`); zusätzlich direkt nach dem Commit einreihen, wie es der Vertrag verlangt. |
| F2-03 ✔ | **hoch** | M2-05 | `PolicyService.php:57,59` | **Wer Anmeldungen nur ansehen darf, darf sie anlegen und stornieren.** Beide Aktionen hängen am Recht `uop_view_registrations`. Auf `main` noch ohne Wirkung, weil es dort keine Anmeldungen gibt; mit M4 wird es wirksam. | Eigene Zuordnung; Stornieren erst ab der Rolle „Mitarbeit“. |
| F2-04 ✔ | **hoch** | M2-02, M2-06 | `DelegationService.php:69–76`, `PolicyService.php:100–116` | **Ein Verwalter kann seine Obergrenze für sensible Angaben selbst aushebeln.** Er trägt sich selbst als Vertretung einer Person ein und sieht danach ein medizinisches Feld, das seine Zuständigkeit nicht erlaubt. Reproduziert auf echter Datenbank. Ursache: Es gibt keine Sperre „Empfänger ist nicht der Handelnde“, und die Vertretung wird vor der Zuständigkeit ausgewertet. | Selbst-Vertretung verbieten, oder Feldrechte nie über die eigene Zuständigkeit hinaus erweitern. Dazu eine Betreiberentscheidung, siehe unten. |
| F2-05 | **hoch** | M2-10 | `tests/Unit/PolicyTest.php:69–73`, `tests/Integration/M2IdentityTest.php:39` | **Die verlangte Regressionsmatrix gibt es nicht.** Der „kanalübergreifende“ Test ruft viermal dieselbe Funktion auf. Der Integrationstest setzt „hat Recht“ gleich „ist Administrator“ und prüft damit nur den Administrator-Pfad. Zeitfenster bildet die Test-Attrappe nicht ab. | Matrix aus Rolle × Aktion × Objekt × Feldklasse × Zugangsweg als datengetriebenen Test aufbauen; sie wächst mit M3–M6. |
| F2-06 | mittel | M2-05 | `PolicyService.php:86–91` | Eine archivierte Organisation sperrt nichts. Der Status der Organisation wird nie geprüft; das Kennzeichen „archiviert“ setzt kein Service. Reproduziert: Person in archivierter Organisation angelegt. | Status der Organisation zentral prüfen. |
| F2-07 | mittel | M2-05 | `PolicyService.php:106–112` | Eine Vertretung mit dem Recht „Anmeldungen verwalten“ darf anlegen und stornieren, aber nicht ansehen. Im M6-Stapel ist das bereits korrigiert. | Korrektur aus dem Stapel übernehmen. |
| F2-08 | mittel | M2-06 | `PolicyService.php:147` | Als Schreiben gelten nur „Person anlegen“ und „Person ändern“. Andere Schreibaktionen prüfen das Leserecht des Feldes. | Schreibaktionen vollständig einordnen. |
| F2-09 | mittel | M2-05 | `PolicyService.php:100–116` | Wer zugleich Mitarbeit und Vertretung ist, verliert im Vertretungsmodus interne Felder. Sicher, aber falsch. | Die jeweils weitere zulässige Sicht wählen, ohne die Obergrenze zu erweitern. |
| F2-10 ✔ | mittel | M2-05 | `PolicyService.php:92–98,163` | Das Recht `uop_manage_settings` wirkt als Generalschlüssel: jede Aktion in jeder Organisation, ohne Prüfung des Aktionsrechts und ohne Prüfung, ob das Objekt existiert, mit Obergrenze „medizinisch“. Drei festgelegte Begründungscodes werden nie vergeben. | Auf den Site-Admin beschränken und ausdrücklich so benennen, oder das Aktionsrecht zusätzlich prüfen. Hängt mit S-04 in E2 zusammen. |
| F2-11 | mittel | M2-07 | `AuditWriter.php:45`, `AccountDeletionListener.php:82–86`, `AssignmentService.php:82,107` | Drei Lücken im Protokoll: verschachtelte Werte werden ungeprüft geschrieben; Widerrufe beim Löschen eines Kontos ohne verknüpfte Person werden nicht protokolliert; bei Zuständigkeiten sind Zielnutzer, Rolle und Obergrenze nicht rekonstruierbar. | Nur flache, erlaubte Schlüssel zulassen; fehlende Einträge ergänzen. |
| F2-12 | mittel | M2-02, M2-03 | `DelegationRepository.php:85`, `AssignmentRepository.php:75`, `RelationshipRepository.php:50` | Gültig-ab und Gültig-bis nimmt kein Service an; erneutes Zuweisen setzt beide zurück und überschreibt die Obergrenze. Beziehungen haben keinen Service mit Prüfung, Protokoll und Ereignis. Im M6-Stapel ist ein Teil davon ergänzt. | Mit dem Stapel abgleichen (E4), Rest nachziehen. |
| F2-13 | mittel | M2-08 | `OutboxRepository.php:69,83`, `OutboxDispatcher.php:65,106–113`, `DomainEventDto.php:19` | Zustellung ist nicht robust: nach fünf Fehlversuchen wird ein Ereignis still geparkt und nirgends angezeigt; Abbrüche durch Zeit- oder Speichergrenze zählen nicht als Versuch; eine fehlerhafte Erweiterung blockiert das Ereignis für alle; Ereignisse später archivierter Organisationen werden nie zugestellt; das Ereignisobjekt trägt weder Organisation noch Art des Objekts. | Anzeige in Site Health; Versuch vor der Verarbeitung zählen; Empfänger einzeln absichern. |
| F2-14 | niedrig | M2-01 | `PersonRepository.php:91–92` | Fehlende E-Mail wird als leere Zeichenkette gespeichert; die Adresse wird nicht geprüft. | `NULL` speichern, Format prüfen. |
| F2-15 | niedrig | M2-01 | `IdentityModule.php:157` | Wird ein Nutzer gelöscht, während das Plugin inaktiv ist, bleibt die Verknüpfung verwaist. | Abgleich als Wartungsaufgabe. |
| F2-16 | niedrig | M2-09 | `IdentityModule.php:61–69` | Der Fehlerzähler für Aktionen nach dem Commit wird geschrieben, aber nirgends gelesen. | In Site Health anzeigen. |
| F2-17 | niedrig | M2-06 | `ProjectionService.php:39–46` | Je Feld wird die gesamte Berechtigungsprüfung mit bis zu vier Abfragen ausgeführt. Bei Listen und Exporten wird das teuer. | Entscheidung je Objekt einmal berechnen. |
| F2-18 | niedrig | M2-04 | `AssignmentService.php:66`, `DelegationService.php:77` | Services enthalten direktes SQL an der Datenbankschicht vorbei; ein Verfahren zum Entfernen von Rollen und Rechten fehlt. | In Repositories verlagern; Deinstallation regeln (siehe S-10 in E2). |

### Weitere Lücken gegenüber der „Definition of Done“

- `docs/development.md:3` sagt noch, M2 sei nicht umzusetzen. Verträge, Hooks und der Betrieb der Ereigniszustellung sind nicht beschrieben.
- Kommandos haben keine Kennung für wiederholte Ausführung; für Empfänger von Ereignissen gibt es keine Hilfe gegen Doppelverarbeitung.
- Von elf Architekturregeln aus Phase 2, Anhang I, ist nur eine automatisiert geprüft (jeder Datenzugriff verlangt eine Organisation). „Berechtigung vor Datenzugriff“ wird nicht erzwungen.
- Ob Berechtigungen über alle Zugangswege gleich wirken, lässt sich auf `main` nicht belegen: REST, Verwaltung, Portal und Export gibt es dort noch nicht.

### Fragen an den Betreiber aus M2

1. Darf ein Verwalter sich selbst als Vertretung einer Person eintragen (zum Beispiel für das eigene Kind)? Wenn ja, sieht er dann nur das, was Vertretungen sehen dürfen, und nie mehr als seine Zuständigkeit erlaubt. **Empfehlung:** erlaubt, aber ohne Erweiterung der Feldrechte.
2. Sind archivierte Organisationen und Objekte nur lesbar oder vollständig gesperrt? **Empfehlung:** nur lesbar.

## Querschnitt: Abhängigkeiten, Lizenzen, WordPress-Kompatibilität

| Thema | Stand | Bewertung |
|---|---|---|
| Bekannte Schwachstellen | `composer audit`: keine. `npm audit` ab Stufe „hoch“: keine (seit PR 82). | in Ordnung |
| Automatische Aktualisierung | Kein Dependabot oder Vergleichbares. Die Warnung zu `cross-spawn` hat die CI unbemerkt rot gemacht. | In E1 aufgenommen |
| Veraltete Laufzeit-Abhängigkeit | Action Scheduler 3.9.3; aktuell 4.2.0 | Entscheidung mit kurzem ADR, vor 1.0.0 |
| Veraltete Entwicklungswerkzeuge | PHPStan 2.2.14 (aktuell 2.4.0), PHPUnit 11.5.56 (aktuell 12.5.48), ESLint 9.39.5 (Reihe 9 ohne Pflege, aktuell 10), Playwright 1.63.0 (aktuell 1.66.0) | Routinepflege, kein Hindernis |
| Lizenzen | siehe F1-17 | vor einer Veröffentlichung klären |
| WordPress-Version | CI testet 6.9 und 7.1.4. Meine lokalen Läufe auf **7.2** sind grün (23 Integrationstests, Aktivieren und Deaktivieren). | CI auf „Mindestversion und jeweils aktuelle Version“ umstellen |
| PHP und Datenbank | CI: PHP 8.3, 8.4, 8.5 mit MySQL 8.0 und MariaDB 10.11 | Mindestversionen sind abgedeckt; aktuelle Datenbankversionen fehlen (F1-11) |

<!-- E3-ABSCHNITT-ZWEITPRUEFUNG -->

<!-- E3-ABSCHNITT-GRENZEN -->
