# E3 – Bewertung von `main` (M0–M2, 24 Pakete)

**Stand:** 14.12.2026 | **Geprüfter Commit:** `main` = `8631d5e` | **Umgebung der eigenen Tests:** PHP 8.3.37, MariaDB 10.11, WordPress 7.2 (lokal, Wegwerf-Container, nur synthetische Daten)

**Belege:**
- **L2:** CI-Lauf 49294283510 auf genau diesem Commit ist vollständig grün (Qualität, Integration mit PHP 8.3/8.4/8.5 auf MySQL 8.0 und MariaDB 10.11, Paket-Smoke-Test).
- **L3:** Zusätzlich wurden je Paket eigene Positiv- und Negativtests geschrieben und ausgeführt. Die Probetests liegen unter `docs/evaluation/probes/e3/`. Sie sind absichtlich nicht Teil der CI, weil ein Teil von ihnen Mängel nachweist und deshalb fehlschlägt.
- Nach Abschnitt 3.4 des Evaluationsplans hat eine zweite, unabhängige Prüfung denselben Code ohne Kenntnis der ersten Ergebnisse untersucht (Abschnitt „Unabhängige Zweitprüfung“).

<!-- E3-ABSCHNITT-KERN -->

<!-- E3-ABSCHNITT-M0-M1 -->

## M2 – Identität, Berechtigungen, Protokoll, Ereignisse

**Kurzurteil:** Das Gerüst trägt. Drei von zehn Paketen können unverändert übernommen werden, sechs brauchen Korrekturen, eines (die Berechtigungs-Regressionsmatrix) fehlt in der Sache. Im bisherigen Zählstand galten alle zehn als „implementiert“.

### Urteil je Paket

| ID | Paket | Urteil | Beleg | Aufwand | Grund |
|---|---|---|---|---|---|
| M2-01 | Person und Kontoverknüpfung | ÜBERNEHMEN | L3 | S | Eindeutigkeit je Organisation greift; gleiche E-Mail verknüpft nie automatisch; ein gescheiterter Versuch hinterlässt weder Protokoll noch Ereignis. Kleinigkeiten: M2-14, M2-15. |
| M2-02 | Beziehungen und Vertretungen | ÜBERARBEITEN | L3 | M | Selbst-Vertretung möglich (M2-04); Gültigkeitszeitraum nicht setzbar; für Beziehungen fehlt ein Service (M2-12). |
| M2-03 | Zuständigkeiten | ÜBERARBEITEN | L3 | S | Erneutes Zuweisen überschreibt Obergrenze und Zeitraum stillschweigend; Protokoll nicht rekonstruierbar (M2-11, M2-12). |
| M2-04 | Rollen und Rechte | ÜBERNEHMEN | L3 | S | 16 Rechte und 5 Rollen stimmen zeilenweise mit Phase 2 überein. Das Verfahren zur Deinstallation fehlt (M2-18). |
| M2-05 | Zentrale Berechtigungsprüfung | ÜBERARBEITEN | L3 | M | Falsche Zuordnung von Aktionen zu Rechten (M2-03), Generalschlüssel (M2-10), archivierte Organisation (M2-06), weitere Logikfehler (M2-07 bis M2-09). |
| M2-06 | Feldsichtbarkeit und Projektion | ÜBERARBEITEN | L3 | M | Obergrenze für sensible Angaben lässt sich umgehen (M2-04); Schreibaktionen prüfen Leserechte (M2-08); Abfragekosten (M2-17). |
| M2-07 | Protokoll | ÜBERARBEITEN | L3 | S–M | Keine personenbezogenen Inhalte im Normalfall, aber verschachtelte Werte werden ungeprüft geschrieben; Lücken bei Widerruf und Zuständigkeiten (M2-11). |
| M2-08 | Ereignis-Ausgang (Outbox) | ÜBERARBEITEN | L3 | M–L | Schreiben in derselben Transaktion ist korrekt. Die Zustellung funktioniert in einer echten Installation nicht (M2-01, M2-02) und ist nicht robust (M2-13). |
| M2-09 | Aktionen nach dem Commit | ÜBERNEHMEN | L3 | S | Ein Fehler in einer Erweiterung ändert das Ergebnis des Kommandos nicht; das übergebene Objekt ist unveränderlich. Fehlerzähler wird nirgends angezeigt (M2-16). |
| M2-10 | Regressionsmatrix Berechtigungen | NEU | L1 | L | Es gibt drei Unit- und vier Integrationstests, keine Matrix (M2-05). |

### Befunde

„Reproduziert“ heißt: mit einem eigenen Test auf echter Datenbank oder als Unit-Test nachgewiesen. Die mit ✔ markierten Befunde habe ich zusätzlich selbst am Code oder mit einem eigenen Test nachgeprüft.

| Nr. | Schwere | Paket | Fundstelle | Befund | Vorschlag |
|---|---|---|---|---|---|
| M2-01 ✔ | **hoch** | M2-08 | `uop-core.php:53`, `OutboxDispatcher.php:43,57` | **Ereignisse werden in einer echten Installation nie zugestellt.** Action Scheduler ist beigelegt, wird aber nicht geladen. Eigener Test auf frischem WordPress 7.2: nach Aktivierung existiert `as_schedule_recurring_action` nicht, es gibt keine Tabellen und keinen geplanten Lauf. Die Tests bemerken das nicht, weil sie eine Ersatzfunktion einsetzen. `THIRD-PARTY-NOTICES.md:3` kündigt den Anschluss für „später“ an. | Loader einbinden (eine Zeile, im M6-Stapel bereits vorhanden); fehlende Warteschlange in Site Health als Fehler zeigen; Test ohne Ersatzfunktion. |
| M2-02 ✔ | **hoch** | M2-08 | `OutboxDispatcher.php:81` | **Je Lauf wird nur ein Ereignis eingereiht.** Der Aufruf verlangt „eindeutig“. Action Scheduler 3.9.3 prüft Eindeutigkeit nur über Hook und Gruppe, nicht über die Argumente (`ActionScheduler_DBStore.php:185–210`). Reproduziert: fünf offene Ereignisse, ein eingereihter Auftrag. Bei fünf Minuten Abstand sind das rund 288 Ereignisse am Tag für die ganze Installation. Der Fehler steckt ebenso im M3–M6-Stapel. | Ohne Eindeutigkeit einreihen (die Doppelverarbeitung verhindert bereits `find_pending`); zusätzlich direkt nach dem Commit einreihen, wie es der Vertrag verlangt. |
| M2-03 ✔ | **hoch** | M2-05 | `PolicyService.php:57,59` | **Wer Anmeldungen nur ansehen darf, darf sie anlegen und stornieren.** Beide Aktionen hängen am Recht `uop_view_registrations`. Auf `main` noch ohne Wirkung, weil es dort keine Anmeldungen gibt; mit M4 wird es wirksam. | Eigene Zuordnung; Stornieren erst ab der Rolle „Mitarbeit“. |
| M2-04 ✔ | **hoch** | M2-02, M2-06 | `DelegationService.php:69–76`, `PolicyService.php:100–116` | **Ein Verwalter kann seine Obergrenze für sensible Angaben selbst aushebeln.** Er trägt sich selbst als Vertretung einer Person ein und sieht danach ein medizinisches Feld, das seine Zuständigkeit nicht erlaubt. Reproduziert auf echter Datenbank. Ursache: Es gibt keine Sperre „Empfänger ist nicht der Handelnde“, und die Vertretung wird vor der Zuständigkeit ausgewertet. | Selbst-Vertretung verbieten, oder Feldrechte nie über die eigene Zuständigkeit hinaus erweitern. Dazu eine Betreiberentscheidung, siehe unten. |
| M2-05 | **hoch** | M2-10 | `tests/Unit/PolicyTest.php:69–73`, `tests/Integration/M2IdentityTest.php:39` | **Die verlangte Regressionsmatrix gibt es nicht.** Der „kanalübergreifende“ Test ruft viermal dieselbe Funktion auf. Der Integrationstest setzt „hat Recht“ gleich „ist Administrator“ und prüft damit nur den Administrator-Pfad. Zeitfenster bildet die Test-Attrappe nicht ab. | Matrix aus Rolle × Aktion × Objekt × Feldklasse × Zugangsweg als datengetriebenen Test aufbauen; sie wächst mit M3–M6. |
| M2-06 | mittel | M2-05 | `PolicyService.php:86–91` | Eine archivierte Organisation sperrt nichts. Der Status der Organisation wird nie geprüft; das Kennzeichen „archiviert“ setzt kein Service. Reproduziert: Person in archivierter Organisation angelegt. | Status der Organisation zentral prüfen. |
| M2-07 | mittel | M2-05 | `PolicyService.php:106–112` | Eine Vertretung mit dem Recht „Anmeldungen verwalten“ darf anlegen und stornieren, aber nicht ansehen. Im M6-Stapel ist das bereits korrigiert. | Korrektur aus dem Stapel übernehmen. |
| M2-08 | mittel | M2-06 | `PolicyService.php:147` | Als Schreiben gelten nur „Person anlegen“ und „Person ändern“. Andere Schreibaktionen prüfen das Leserecht des Feldes. | Schreibaktionen vollständig einordnen. |
| M2-09 | mittel | M2-05 | `PolicyService.php:100–116` | Wer zugleich Mitarbeit und Vertretung ist, verliert im Vertretungsmodus interne Felder. Sicher, aber falsch. | Die jeweils weitere zulässige Sicht wählen, ohne die Obergrenze zu erweitern. |
| M2-10 ✔ | mittel | M2-05 | `PolicyService.php:92–98,163` | Das Recht `uop_manage_settings` wirkt als Generalschlüssel: jede Aktion in jeder Organisation, ohne Prüfung des Aktionsrechts und ohne Prüfung, ob das Objekt existiert, mit Obergrenze „medizinisch“. Drei festgelegte Begründungscodes werden nie vergeben. | Auf den Site-Admin beschränken und ausdrücklich so benennen, oder das Aktionsrecht zusätzlich prüfen. Hängt mit S-04 in E2 zusammen. |
| M2-11 | mittel | M2-07 | `AuditWriter.php:45`, `AccountDeletionListener.php:82–86`, `AssignmentService.php:82,107` | Drei Lücken im Protokoll: verschachtelte Werte werden ungeprüft geschrieben; Widerrufe beim Löschen eines Kontos ohne verknüpfte Person werden nicht protokolliert; bei Zuständigkeiten sind Zielnutzer, Rolle und Obergrenze nicht rekonstruierbar. | Nur flache, erlaubte Schlüssel zulassen; fehlende Einträge ergänzen. |
| M2-12 | mittel | M2-02, M2-03 | `DelegationRepository.php:85`, `AssignmentRepository.php:75`, `RelationshipRepository.php:50` | Gültig-ab und Gültig-bis nimmt kein Service an; erneutes Zuweisen setzt beide zurück und überschreibt die Obergrenze. Beziehungen haben keinen Service mit Prüfung, Protokoll und Ereignis. Im M6-Stapel ist ein Teil davon ergänzt. | Mit dem Stapel abgleichen (E4), Rest nachziehen. |
| M2-13 | mittel | M2-08 | `OutboxRepository.php:69,83`, `OutboxDispatcher.php:65,106–113`, `DomainEventDto.php:19` | Zustellung ist nicht robust: nach fünf Fehlversuchen wird ein Ereignis still geparkt und nirgends angezeigt; Abbrüche durch Zeit- oder Speichergrenze zählen nicht als Versuch; eine fehlerhafte Erweiterung blockiert das Ereignis für alle; Ereignisse später archivierter Organisationen werden nie zugestellt; das Ereignisobjekt trägt weder Organisation noch Art des Objekts. | Anzeige in Site Health; Versuch vor der Verarbeitung zählen; Empfänger einzeln absichern. |
| M2-14 | niedrig | M2-01 | `PersonRepository.php:91–92` | Fehlende E-Mail wird als leere Zeichenkette gespeichert; die Adresse wird nicht geprüft. | `NULL` speichern, Format prüfen. |
| M2-15 | niedrig | M2-01 | `IdentityModule.php:157` | Wird ein Nutzer gelöscht, während das Plugin inaktiv ist, bleibt die Verknüpfung verwaist. | Abgleich als Wartungsaufgabe. |
| M2-16 | niedrig | M2-09 | `IdentityModule.php:61–69` | Der Fehlerzähler für Aktionen nach dem Commit wird geschrieben, aber nirgends gelesen. | In Site Health anzeigen. |
| M2-17 | niedrig | M2-06 | `ProjectionService.php:39–46` | Je Feld wird die gesamte Berechtigungsprüfung mit bis zu vier Abfragen ausgeführt. Bei Listen und Exporten wird das teuer. | Entscheidung je Objekt einmal berechnen. |
| M2-18 | niedrig | M2-04 | `AssignmentService.php:66`, `DelegationService.php:77` | Services enthalten direktes SQL an der Datenbankschicht vorbei; ein Verfahren zum Entfernen von Rollen und Rechten fehlt. | In Repositories verlagern; Deinstallation regeln (siehe S-10 in E2). |

### Weitere Lücken gegenüber der „Definition of Done“

- `docs/development.md:3` sagt noch, M2 sei nicht umzusetzen. Verträge, Hooks und der Betrieb der Ereigniszustellung sind nicht beschrieben.
- Kommandos haben keine Kennung für wiederholte Ausführung; für Empfänger von Ereignissen gibt es keine Hilfe gegen Doppelverarbeitung.
- Von elf Architekturregeln aus Phase 2, Anhang I, ist nur eine automatisiert geprüft (jeder Datenzugriff verlangt eine Organisation). „Berechtigung vor Datenzugriff“ wird nicht erzwungen.
- Ob Berechtigungen über alle Zugangswege gleich wirken, lässt sich auf `main` nicht belegen: REST, Verwaltung, Portal und Export gibt es dort noch nicht.

### Fragen an den Betreiber aus M2

1. Darf ein Verwalter sich selbst als Vertretung einer Person eintragen (zum Beispiel für das eigene Kind)? Wenn ja, sieht er dann nur das, was Vertretungen sehen dürfen, und nie mehr als seine Zuständigkeit erlaubt. **Empfehlung:** erlaubt, aber ohne Erweiterung der Feldrechte.
2. Sind archivierte Organisationen und Objekte nur lesbar oder vollständig gesperrt? **Empfehlung:** nur lesbar.

<!-- E3-ABSCHNITT-QUER -->

<!-- E3-ABSCHNITT-ZWEITPRUEFUNG -->

<!-- E3-ABSCHNITT-GRENZEN -->
