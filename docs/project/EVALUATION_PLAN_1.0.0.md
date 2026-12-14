# UOP Core / OrgaVela – Evaluationsplan bis zur neuen Roadmap 1.0.0

**Version:** 0.3 | **Erstellt:** 14.12.2026 | **Status:** E0 begonnen (nur Teile ohne Testseite); Gesamtfreigabe des Plans durch den Betreiber steht aus
**Versionshistorie:** 0.1 Entwurf (14.12.2026) · 0.2 Betreiberentscheidungen aus Abschnitt 6 eingetragen, E0-03 und E0-05 entschieden (14.12.2026) · 0.3 Ergänzungen: unabhängige Zweitprüfung, Anwendungsfälle des Betreibers, Lieferkette und WordPress-Kompatibilität, Audit nach Reset, altes Repository, Zwischenberichte und Entscheidungspunkte (14.12.2026)
**Auftrag (Betreiber, 14.12.2026):** Das gesamte Projekt, alle Pull Requests und alle als „programmiert“ abgehakten Punkte erneut prüfen und bewerten, die Repository-Organisation prüfen und daraus eine neue Roadmap bis zum Release **1.0.0** erarbeiten. Dieses Dokument legt nur das **Vorgehen der Evaluation** fest; die Evaluation selbst startet erst nach Freigabe.

**Verhältnis zu den kanonischen Quellen:** Bis zur Freigabe der neuen Roadmap bleiben [V1_ACCEPTANCE_PLAN.md](../archive/2026/V1_ACCEPTANCE_PLAN.md) und [V1_PROGRESS.json](../archive/2026/V1_PROGRESS.json) die maßgeblichen Plan- und Statusquellen. Dieser Plan ersetzt sie nicht, sondern bereitet ihre Neufassung vor. Ergebnis von E7 ist eine **neue Version** des Masterplans (keine weitere parallele Planquelle). Die Evaluationsphase erhält die eigene Kennung **E** (E0–E7), weil der Betreiber ausdrücklich eine Neubewertung beauftragt hat. Bestehende IDs (M0–M7, P4-01…04, O01–O12, W0–W7, R01–R18) werden in der Bewertung weiterverwendet.

---

## 1. Rahmenbedingungen und Freigaben

| Regel | Inhalt |
|---|---|
| Handlungsfreiheit | Der Assistent darf während der Evaluation selbstständig lesen, testen, Branches/PRs anlegen, CI laufen lassen und auf der Testseite arbeiten. **Ausnahme:** nichts, was zusätzliches Geld kostet (keine kostenpflichtigen Dienste, Plugins, Tarife, Testabos, Nutzungsabrechnungen). |
| Testseite orgavela.com | Darf zum Testen genutzt werden, auch mit Installationen, Migrationen und synthetischen Daten. Sie kann laut Betreiber jederzeit **vollständig zurückgesetzt** werden. **Vor jeder öffentlichen Nutzung ist ein vollständiger Reset Pflicht**, damit keine Test- oder fehlerhaften Datenbestände übrig bleiben. Das wird ein eigenes Release-Gate der neuen Roadmap. |
| Daten | Ausschließlich synthetische Daten. Keine echten Personen-, Teilnehmer- oder Minderjährigendaten, keine E-Mails an Dritte. |
| Dreamloud | Weiterhin vollständig ausgeschlossen. Der aktuell in Claude verbundene WordPress-Connector zeigt Dreamloud-Fähigkeiten und wird **nicht** verwendet (siehe E0-02). |
| Öffentliches Repository | Keine Secrets, Zugangsdaten, Rohdaten aus WordPress oder privaten Personenangaben in Commits, Logs, PRs oder Issues. |
| Main während der Evaluation | Keine Feature-Merges nach `main` (vom Betreiber am 14.12.2026 bestätigt). Erlaubt sind nur der CI-Gesundheitsfix (E0-03) und reine Evaluations-Dokumentation, damit alle Bewertungen auf einer stabilen Basis beruhen. |
| Nachvollziehbarkeit | Jeder Arbeitsschritt wird wie bisher im [Arbeitslog](../archive/2026/ASSISTANT_WORK_LOG.md) protokolliert. Ergebnisse liegen unter `docs/evaluation/`. |

## 2. Ausgangslage (geprüft am 14.12.2026)

| Bereich | Befund |
|---|---|
| `main` | `3281adf`; enthält nur M0–M2 (50 PHP-Dateien, 3.784 Zeilen). Alpha.2 auf orgavela.com aktiv (Read-only-Audit vom 13.12.2026). |
| Produktcode außerhalb von `main` | M3 in PR #62 (neu auf `main` aufgesetzt, Entwurf); M4, M5, M6 und P4 auf alten gestapelten Branches (bis 19.314 Zeilen), die auf einer veralteten Basis liegen und nicht direkt gemergt werden können. |
| Bekannte Risiken | CI ist durch die kritische `cross-spawn`-Lücke blockiert; Dreamloud-Artefakte im M6-Branch; der alte Stack würde M2-Sicherheitsfixes zurückdrehen; Branchschutz ohne Pflicht-Checks; ADR 311–314 fehlen auf `main`. |
| Repository | 86 Branches, 25 offene und 45 geschlossene PRs, 9 offene Issues, 10 Labels, **0 Milestones, 0 Releases, 0 Tags**. Dokumentation 1,5 MB gegenüber 134 KB Quellcode; `scripts/` 468 KB, davon 39 Dateien der durch den IONOS-only-Entscheid beendeten Backup-Pipeline. Es fehlen CHANGELOG, SECURITY, CONTRIBUTING, CODEOWNERS, Dependabot und Issue-Templates. |
| Statuszähler | 62/71 „technisch implementiert“ beruht auf historischen PR-Angaben (Belegstufe L0, siehe Abschnitt 3) und wird in E3/E4 neu geprüft. |

## 3. Bewertungsmaßstab

### 3.1 Belegstufen

| Stufe | Bedeutung |
|---|---|
| **L0** | Nur behauptet (Dokument, PR-Text, Issue). |
| **L1** | Code gelesen und gegen die Spezifikation geprüft. |
| **L2** | CI grün auf dem **exakten** bewerteten SHA. |
| **L3** | Eigene Positiv- und Negativtests reproduziert (lokal, Wegwerf-WordPress oder CI). |
| **L4** | Auf orgavela.com mit synthetischen Daten verifiziert. |

### 3.2 Kriterien je Paket

1. **Spezifikationskonformität:** Phase-3-DoD, Stop Conditions, ADRs.
2. **Sicherheit:** OrgScope, Policy/Projection in allen Kanälen, Nonces/Capabilities, Escaping, SQL, keine Rohdatenlecks.
3. **Datenintegrität:** Transaktionen, Locks, Migrationen, Idempotenz, Outbox.
4. **Tests:** Abdeckung, Negativ- und Cross-Org-Fälle, Nebenläufigkeit.
5. **Integrierbarkeit:** Abstand zu `main`, Konflikte, Regressionen gegenüber `main`, Fremdartefakte (z. B. Dreamloud).
6. **UX/A11y:** Bildschirmzustände, Tastatur, WCAG-2.2-AA-Baseline (soweit vorhanden).
7. **Wartbarkeit:** Komplexität, Duplikate, Dokumentation am Code.

### 3.3 Urteil je Paket

| Urteil | Bedeutung |
|---|---|
| **ÜBERNEHMEN** | Code ist tragfähig; nur kleine Nacharbeiten. |
| **ÜBERARBEITEN** | Übernahme mit definierten Fixes (Liste im Befund). |
| **NEU** | Bestehender Code dient nur als Referenz; Neuumsetzung auf aktuellem `main`. |
| **STREICHEN** | Nicht Teil von 1.0.0 oder überholt. |
| **OFFEN** | Bewertung ohne Betreiberentscheidung nicht möglich. |

Jedes Urteil nennt den geprüften SHA, die erreichte Belegstufe, Befunde nach Schwere (kritisch/hoch/mittel/niedrig) und den geschätzten Restaufwand (S/M/L/XL).

### 3.4 Unabhängige Zweitprüfung

Bei sicherheits- und integritätskritischen Bereichen prüft ein separater Review-Agent den Code noch einmal. Dazu gehören OrgScope/Policy/Projection, Kapazität und Warteliste, Consent, Privacy-Export und -Löschung sowie Migrationen. Der Review-Agent sieht den Code und die Spezifikation, aber **nicht** das Erst-Urteil, damit er nicht in dieselbe Richtung gelenkt wird. Abweichungen zwischen beiden Prüfungen werden im Befund dokumentiert und aufgelöst, nicht übergangen. Das ersetzt kein externes Sicherheits-Review vor 1.0.0; ob ein solches nötig ist, wird in E7 als Roadmap-Punkt bewertet.

## 4. Arbeitsstränge

### E0 – Vorbereitung (Voraussetzung für alles Weitere)

| ID | Aufgabe | Ergebnis / Done |
|---|---|---|
| E0-01 | **Testumgebung lokal und in CI:** Composer-Installation im Arbeitscontainer reparieren (scheitert derzeit an der GitHub-Authentifizierung) oder PHP-Prüfungen über einen Docker-Container mit WordPress, MySQL 8.0/MariaDB 10.11 und Mailpit ausführen. | phpcs, PHPStan, Unit- und Integrationstests lassen sich für einen beliebigen SHA reproduzierbar starten. |
| E0-02 | **Zugriff auf orgavela.com klären:** eigener, von Dreamloud getrennter Zugang (eigener WordPress-Connector für OrgaVela oder Erweiterung des bestehenden SSH-Workflows um freigegebene WP-CLI-Testoperationen). Identität der Zielseite vor jeder Schreibaktion prüfen. | Dokumentierter Zugriffsweg mit Zielprüfung; Dreamloud-Connector bleibt unbenutzt. |
| E0-03 | **CI-Grundgesundheit:** Lockfile-Fix für `cross-spawn` (7.0.6 → 7.1.2) als eigener PR, ohne Audit-Schwelle zu senken. | `main`-CI wieder vollständig grün. **Stand 14.12.2026:** Fix lokal geprüft (`npm ci`, 0 Schwachstellen, ESLint, Schema-Prüfung, Build grün); PR gegen `main` folgt. |
| E0-04 | **Reset-Verfahren für orgavela.com festlegen und einmal erproben:** Was wird zurückgesetzt (Datenbank, `wp-content`, Uploads), wer löst aus (Betreiber im IONOS-Panel oder Assistent per Workflow), welcher Ausgangszustand gilt (WordPress-Version, Theme, Plugins). | Schriftliches Reset-Runbook, ein erfolgreicher Probelauf mit Vorher/Nachher-Prüfung (ohne Rohdaten). |
| E0-05 | **Mail auf der Testseite absichern:** alle ausgehenden Mails per eigenem Must-Use-Plugin abfangen (entschieden, siehe Abschnitt 6). | Kein Versand möglich; Nachweis per Testmail im Abfang, bevor mailauslösende Tests laufen. |
| E0-06 | **Evaluationsablage anlegen:** `docs/evaluation/` mit Vorlagen für Paketbefund, PR-Befund und Repo-Befund sowie eine maschinenlesbare Urteilstabelle. | Vorlagen vorhanden, im Log verlinkt. |
| E0-07 | **Read-only-Audit an den Reset anpassen:** Das tägliche Audit erwartet derzeit Alpha.2 und wird nach dem Reset dauerhaft rot. Den erwarteten Zielzustand ausdrücklich festlegen (z. B. „frisch zurückgesetzt, UOP nicht installiert“ bzw. die jeweils installierte Testversion), damit rote Läufe wieder etwas aussagen. Die Zielidentitätsprüfung und der reine Lesemodus bleiben unverändert. | Audit grün auf dem erwarteten Zustand; ein abweichender Zustand wird weiterhin rot. |

### E1 – Repository-Organisation und Prozess

Prüfpunkte:

- **Branches und PRs:** 86 Branches und 25 offene PRs klassifizieren als aktiv, ersetzt (z. B. #1, #3), Altlast der beendeten Backup-Pipeline (#17, #19–#28, #32) oder Stack (#6, #11, #37–#44). Pro PR eine Empfehlung: weiterführen, neu aufsetzen, schließen oder archivieren.
- **Dokumentation:** fünf sich überschneidende Plan- und Statusquellen (Acceptance Plan, PROGRESS.json, Master Plan, Status, Matrix), Arbeitslog mit 472 KB, 41 Operations-Dokumente mit überwiegend historischem O03-Inhalt. Außerdem veraltete Links auf `janjrre/Projekt-Wordpress-Plugin` (über 80 Fundstellen). Zielbild: eine Roadmap, ein Status, ein Archiv.
- **AGENTS.md:** prüfen, welche Regeln Sicherheit und Nachvollziehbarkeit tragen und welche nur Aufwand erzeugen. Vorschlag für eine schlankere, weiterhin verbindliche Fassung.
- **Branch-Strategie:** lange gestapelte PRs auf veralteter Basis haben zur aktuellen Divergenz geführt. Zielmodell festlegen, z. B. kurze Feature-Branches direkt gegen `main` mit Pflicht-CI.
- **Schutz und Qualität:** Branchschutz mit Pflicht-Checks und ohne Admin-Umgehung, CODEOWNERS, Dependabot, SECURITY.md, Issue- und PR-Templates, Labels, GitHub-Milestones, Projektboard.
- **CI und Workflows:** 9 GitHub-Workflows und CircleCI auf Nutzen prüfen; Workflows und 39 Skripte der beendeten Backup-Pipeline stilllegen bzw. archivieren; die Kosten (kostenlose Kontingente) im Blick behalten.
- **Release-Prozess:** Versionierung (SemVer, Tags, Releases, CHANGELOG), reproduzierbares Paket, SBOM, Lizenzhinweise.
- **Secrets und Environments:** Inventar der GitHub-Environments und Secrets. Über die API dieser Sitzung nicht lesbar, daher per Betreiberbestätigung.
- **Altes Repository `janjrre/Projekt-Wordpress-Plugin`:** klären, ob es noch existiert und ob dort Inhalte liegen, die hier fehlen, etwa PR-Diskussionen oder ADR-Texte. In dieser Sitzung nicht lesbar, daher per Betreiberauskunft. Danach alle Links umstellen.

**Ergebnis:** `docs/evaluation/E1_REPO_ORGANISATION.md` mit Ist-Analyse, Zielstruktur und einer priorisierten Aufräumliste. Die Liste wird erst in der Roadmap-Phase umgesetzt.

### E2 – Spezifikation und Scope 1.0.0

- Phase 1–3 auf Widersprüche und offene Punkte prüfen. ADR 311–314 lokalisieren (Branches von #11 und #37) und auf Vollständigkeit prüfen.
- Scope für 1.0.0 vorschlagen als MUSS, SOLL und SPÄTER, besonders:
  - Minderjährige/P4 in 1.0.0 oder in eine spätere Version;
  - Mehrorganisationsbetrieb;
  - Veröffentlichung auf WordPress.org.
- Prüfen, ob die normative Paketliste (71 + P4) zum gewünschten 1.0.0 passt oder gekürzt bzw. umgeschnitten werden sollte.
- **Anwendungsfälle des Betreibers erfragen:** eine kurze, strukturierte Abfrage, damit die Roadmap am tatsächlichen Bedarf ausgerichtet ist und nicht nur an der Spezifikation. Inhalte: Zielgruppe und Organisationstyp, erwartete Mengen (Personen, Events, Anmeldungen), Minderjährige ja/nein, Sprachen, gewünschter Zeitpunkt der öffentlichen Nutzung, unverzichtbare Funktionen.

**Ergebnis:** `docs/evaluation/E2_SCOPE.md` mit den Entscheidungsfragen an den Betreiber.

### E3 – Bewertung von `main` (M0–M2, 24 Pakete)

- Volle Testmatrix (PHP 8.3/8.4/8.5 × MySQL 8.0/MariaDB 10.11) auf dem exakten SHA.
- Code-Review jedes Pakets gegen die DoD aus Phase 3.
- Gezielte Sicherheitsprüfung, u. a.:
  - Reichweite von `uop_manage_settings` über Organisationen hinweg;
  - Widerruf bei Kontolöschung;
  - Outbox-Zustellung bei archivierten Organisationen;
  - Lock- und Migrationspfade.
- Schema-Manifest gegen die echte Datenbank prüfen (28 Tabellen).
- **Lieferkette und Lizenzen:** `composer audit` und `npm audit`, Lizenzverträglichkeit mit GPL-2.0-or-later, Version und Pflege des gebündelten Action Scheduler.
- **WordPress-Kompatibilität:** Die CI testet 6.9 und 7.1.1, die Live-Seite lief zuletzt mit 7.1.4. Die Matrix wird auf die aktuelle Version gebracht, und das deklarierte „Tested up to“ wird geprüft.

**Ergebnis:** Urteile mit Belegstufe L2/L3 für M0-01…M2-10.

### E4 – Bewertung aller offenen PRs und Branches (M3–M6, P4, Ops-PRs)

Vorgehen je Branch:

1. Diff gegen die eigene Merge-Basis und gegen `main` erstellen.
2. In einem Wegwerf-Worktree auf das aktuelle `main` übertragen und Konflikte sowie Regressionen gegenüber `main` feststellen, besonders die M2-Fixes aus `d21976b`.
3. CI auf einem Wegwerf-Branch laufen lassen (kostenlos, öffentliches Repo).
4. Paketweise bewerten nach Abschnitt 3.

| Gruppe | Umfang | Besondere Prüfpunkte |
|---|---|---|
| M3 (#62, Quelle #3) | 10 Pakete | REST-Routen prüfen Schreibrechte erst im Service; React-Builder, A11y, Konditionen-AST. |
| M4 (`feat/m4-registration-capacity`) | 9 Pakete | Kapazitätssperre, 50-Worker-Nebenläufigkeit, Wartelisten-Offers, E-Mail-Verifikation. |
| M5 (`feat/m5-consent-privacy-communications`) | 10 Pakete | Consent-Wahrheit, Privacy-Exporter/-Eraser, Retention, private Exportdateien, CSV-Injektion. |
| M6 (#6) | 10 Pakete | **Dreamloud-Artefakte entfernen**; REST-Fehlervertrag, Admin/Portal/Blöcke, M6-10 E2E. |
| P4 (#11, #37–#42) | P4-01…03 (P4-04 ohne PR) | Tabelle 29 `age_attestations` mit Migrationsgates, ADR 312–314, `contents: write`-Workflow aus #11, eigene AGENTS.md in #11. |
| Ops-PRs (#43, #44, #47, #35, #63, #81) | – | Nutzen unter den neuen Rahmenbedingungen (IONOS-only, rücksetzbare Testseite). |
| Altlasten (#1, #3, #17, #19–#28, #32) | – | Schließen oder archivieren, mit Begründung. |

**Ergebnis:**
- Urteilstabelle für alle 71 M-Pakete und P4.
- Neuer, belegter Zähler „technisch tragfähig“, der die historischen 62/71 ersetzt oder bestätigt.
- Eine Integrationsstrategie je Gruppe (übernehmen, neu aufsetzen wie #62, oder neu umsetzen).

### E5 – Betrieb und Infrastruktur (O01–O12)

- Alle O-Pakete unter den neuen Bedingungen neu bewerten:
  - Backups nur über IONOS;
  - Testseite darf zurückgesetzt werden;
  - Kostenverbot.
- Deploy-Wege SSH und SFTP: Sie können bisher nur erstmalig installieren. Bewerten, wie Updates und Rollbacks auf der Testseite sicher gehen; ein Reset ersetzt keinen späteren produktiven Rollback.
- Weitere Betriebsthemen:
  - Cron (O04) und Mail (O05);
  - Sichtbarkeit der Testseite (O06, Noindex/Passwortschutz);
  - Monitoring (O08);
  - Stilllegung der alten Backup-Workflows und -Skripte.

**Ergebnis:** O-Tabelle mit neuen Urteilen und Abhängigkeiten.

### E6 – Live-Evaluation auf orgavela.com

Voraussetzung: E0-02, E0-04 und E0-05 sind erledigt.

| ID | Schritt |
|---|---|
| E6-01 | Ausgangszustand erfassen (Versionen, Plugins, UOP-Site-Health von Alpha.2), ohne Rohdaten zu veröffentlichen. |
| E6-02 | Reset durchführen und den sauberen Zustand prüfen. |
| E6-03 | Frischen Build von `main` (M0–M2) installieren und aktivieren; Schema-Health und Migrationsstatus prüfen; Deaktivierung und Reaktivierung testen. |
| E6-04 | Optional Kandidaten-Builds (z. B. M3 aus #62 oder neu aufgesetzte Stände) mit synthetischen Daten testen: Admin-, REST- und Portalpfade, Cron, Mail-Abfang. |
| E6-05 | Reset zurück auf den sauberen Ausgangszustand; Ergebnis protokollieren. |

Jede Schreibaktion gilt nur nach erfolgreicher Prüfung der Zielidentität (orgavela.com, niemals Dreamloud). Keine kostenpflichtigen Plugins. Kein Versand an Dritte.

### E7 – Synthese und neue Roadmap 1.0.0

1. **Befunde zusammenführen:** Risiko-Register, Urteilstabelle und Aufwandsschätzung (S/M/L/XL bzw. Arbeitssitzungen statt erfundener Kalendertermine).
2. **Roadmap-Entwurf:**
   - neu geschnittene Meilensteine mit klaren Lieferobjekten;
   - Integrationsreihenfolge auf `main`;
   - Release-Zug mit Vorabversionen bis 1.0.0, z. B. 0.2.0 … 0.9.x Beta/RC, Zuordnung nach E7;
   - Gates je Release, darunter das neue Gate „vollständiger Reset der Testseite vor öffentlicher Nutzung“;
   - die Zuordnung zu R01–R18 (übernehmen, schärfen oder ersetzen).
3. **Prozess- und Repo-Zielbild aus E1** mit Umsetzungsreihenfolge.
4. **Betreiberentscheidungen** einholen (Abschnitt 6) und die Roadmap freigeben lassen.
5. **Nach der Freigabe:**
   - neue Version des kanonischen Masterplans;
   - `V1_PROGRESS.json` mit neuem Zählmodell;
   - Status und Matrix anpassen;
   - GitHub-Milestones und Issues anlegen;
   - AGENTS.md aktualisieren.

## 4a. Zwischenberichte und Entscheidungspunkte

Nach jedem abgeschlossenen Strang gibt es einen kurzen Zwischenbericht. Er enthält Ergebnisse, neue Risiken und offene Fragen und wird im Log und in der Chat-Antwort festgehalten. Zwischen den Entscheidungspunkten arbeitet der Assistent selbstständig weiter.

| Punkt | Zeitpunkt | Betreiberentscheidung |
|---|---|---|
| **D1** | nach E2 | Scope 1.0.0 (MUSS/SOLL/SPÄTER), insbesondere Minderjährige, Mehrorganisationsbetrieb, WordPress.org |
| **D2** | nach E4 | Integrationsstrategie je Gruppe (übernehmen, neu aufsetzen, neu umsetzen), Schließen und Archivieren alter PRs und Branches, Umsetzung der Aufräumliste aus E1 |
| **D3** | nach E7 | Freigabe der neuen Roadmap 1.0.0 und Ablösung der bisherigen Planquellen |

## 5. Reihenfolge, Abhängigkeiten und Umfang

```
E0 (Vorbereitung) ──┬─> E1 (Repo/Prozess) ─────────────┐
                    ├─> E2 (Spezifikation/Scope) ──────┤
                    └─> E3 (main M0–M2) ─> E4 (PRs) ───┼─> E7 (Synthese/Roadmap)
                         E0-02/04/05 ─> E6 (Live) ─────┤
                                        E5 (Betrieb) ──┘
```

| Strang | Grobe Schätzung (Arbeitssitzungen) |
|---|---|
| E0 | 1–2 (E0-02/E0-04 hängen teilweise vom Betreiber ab) |
| E1 | 1 |
| E2 | 1 |
| E3 | 1–2 |
| E4 | 3–5 (größter Block: rund 15.500 Zeilen Code außerhalb von `main`) |
| E5 | 1 |
| E6 | 1–2 |
| E7 | 1–2 |
| **Summe** | **ca. 10–16 Sitzungen** |

Das ist eine grobe Schätzung ohne Kalenderzusage. Fortschritt entsteht nur in tatsächlich beauftragten Sitzungen.

## 6. Betreiberentscheidungen (geklärt am 14.12.2026)

| Nr. | Frage | Entscheidung |
|---|---|---|
| 1 | Reset der Testseite | Der Betreiber hat orgavela.com am 14.12.2026 selbst zurückgesetzt. Zeitgleich besteht eine IONOS-Störung, die orgavela.com betrifft. Der Reset-Zustand ist deshalb **noch nicht unabhängig geprüft** und wird in E0-04 geprüft, sobald die Seite wieder erreichbar ist. Das tägliche Read-only-Audit erwartet noch Alpha.2 und wird nach dem Reset voraussichtlich rot; das ist erwartet und wird in E0 angepasst. |
| 2 | Zugang zu orgavela.com | Der Betreiber stellt einen eigenen OrgaVela-Zugang bereit, sobald die Seite wieder online ist. Bis dahin keine Schreibaktionen; der Dreamloud-Connector bleibt unbenutzt. |
| 3 | Mail | Dem Assistenten freigestellt. Entscheidung siehe E0-05 unten. |
| 4 | Scope-Vorentscheidungen | Werden in E2 vorbereitet und dem Betreiber vorgelegt. |
| 5 | Merge-Freeze | Zugestimmt. Bis zum Abschluss der Evaluation nach `main` nur der CI-Fix (E0-03) und Evaluations-Dokumentation. |
| 6 | AGENTS.md | Darf vom Assistenten geändert werden. Änderungsvorschläge entstehen in E1 und werden begründet, versioniert und im Log dokumentiert umgesetzt. |

### Entscheidung E0-05: Mail auf der Testseite

- **Auf orgavela.com wird während der Evaluation jede ausgehende Mail abgefangen und nicht versendet.** Dafür kommt ein eigenes, kleines Must-Use-Plugin aus diesem Repository zum Einsatz. Es setzt am WordPress-Hook `pre_wp_mail` an und braucht keine Fremd- oder Bezahl-Plugins.
- Abgefangene Mails werden nur für Administratoren sichtbar, begrenzt und automatisch bereinigt gespeichert. Der nächste Reset entfernt sie vollständig. Es gibt keine Weiterleitung und keinen externen Dienst.
- **Fail-closed:** Ist der Abfang nicht nachweislich aktiv (Testmail landet im Abfang, kein Versand), finden auf der Testseite keine Tests statt, die Mails auslösen.
- Vollständige Mail-Inhalte und Zustellabläufe werden lokal bzw. in CI mit **Mailpit** geprüft, wie bereits im Projekt vorgesehen.
- Echte Zustellung (O05: SMTP, SPF/DKIM/DMARC, tatsächlich empfangene Links) ist nicht Teil der Evaluation. Sie kommt als eigener Punkt in die Roadmap, später mit einem Testpostfach unter Kontrolle des Betreibers.

## 7. Abbruch- und Sicherheitsregeln während der Evaluation

- Sofortiger Stopp jeder Schreibaktion, wenn die Zielidentität nicht eindeutig orgavela.com ist oder ein Dreamloud-Bezug auftaucht.
- Keine Aktion, die Kosten verursacht oder ein Abo, einen Tarif oder einen Testzeitraum mit späterer Zahlung startet.
- Keine echten Daten. Keine Secrets in Logs oder Commits. Befunde mit Sicherheitsrelevanz, die einen Angriff erleichtern würden, nur zusammengefasst veröffentlichen.
- Ergebnisse auf alten SHAs gelten nicht für neue Stände; jede Belegstufe nennt ihren SHA.
- Bei Abweichung vom Plan einen neuen Logeintrag schreiben und diesen Plan versionieren, statt stillschweigend umzuplanen.
