# E2 – Spezifikation und Umfang von 1.0.0

**Stand:** 14.12.2026 | **Geprüfter Commit:** `main` = `8631d5e`; ADR 311–314 auf den genannten Branches | **Belegstufe:** L1. Die Dokumente wurden vollständig ausgewertet; die tragenden Fundstellen habe ich danach einzeln im Original nachgeprüft.

Kürzel: **P3** = `docs/specification/phase-3-specification-freeze.md`, **P2** = `docs/specification/phase-2-v1-specification.md`, **MP** = `docs/operations/V1_ACCEPTANCE_PLAN.md`. Rangfolge laut Spezifikation: P3 vor P2 vor Phase 1.

## Kernaussage

1. **Die Spezifikation ist als Grundlage brauchbar.** Die 71 Pakete (6+8+10+10+9+10+10+8) sind in P3 vollständig beschrieben und zählbar. Die Architekturentscheidungen ADR 301–310 sind schlüssig.
2. **Der Masterplan verlangt deutlich mehr als die Spezifikation.** Über die Monate sind Anforderungen hinzugekommen, die in P2/P3 nicht stehen: das Zusatzpaket P4 für Minderjährige, Tests mit Multisite, zweisprachige Mailvorlagen, Prüfungen zu JWT und WAF, ein eigenes Backup-System. Ein Teil davon ist sinnvoll, ein Teil ist für 1.0.0 unnötig. Nichts davon wurde je als Änderung des Umfangs entschieden.
3. **Vierzehn Stellen sind widersprüchlich oder offen** (Abschnitt 2). Die meisten lassen sich mit einer kurzen Festlegung schließen. Vier davon sind echte Produktentscheidungen und gehören dem Betreiber (Abschnitt 5).
4. **ADR 311–314 liegen nicht auf `main`.** Drei sind als angenommen markiert, eines ist ein Entwurf. Alle vier ändern eingefrorene Verträge und sind in die Spezifikation nicht eingearbeitet (Abschnitt 3).

## 1. Was über die Spezifikation hinaus in den Plan geraten ist

| Anforderung im Masterplan | In P2/P3? | Bewertung für 1.0.0 |
|---|---|---|
| P4-01 bis P4-04: Altersnachweise, unabhängige Doppel-Einwilligung, Vertretungs-Claim mit Prüfer, Rechtsprüfung (MP:200–209) | Nein. P2/P3 verlangen nur: Kind ohne Konto, Vertretung über Delegation, Altersbedingungen im Formular, getrennte Protokollierung von Handelndem und Betroffenem. | Entscheidung D1-1 |
| Multisite-Subsite-Test (MP:249) | Ausgeschlossen ist nur netzwerkweites Multisite (P2:71). | Entscheidung D1-4 |
| Mailvorlagen und Dokumentation in Deutsch und Englisch (MP:147, 192) | Nur Text-Domain und `locale` an Vorlagen. | Entscheidung D1-6 |
| SMTP mit SPF/DKIM/DMARC (MP:148, 221) | Nein; Versand nur über `wp_mail()`. | Betriebsthema vor öffentlicher Nutzung (E5, O05), kein Plugin-Umfang |
| Tests zu JWT/Bearer-Replay und WAF (MP:188) | P2 schließt ein eigenes JWT-System aus (P2:1005). | STREICHEN; es gibt nichts zu testen |
| „Standardmäßig gesperrte Gast- und Angebots-Opt-ins“ (MP:164) | Nein; siehe S-03. | Als Sicherheitsvorgabe sinnvoll, braucht eine Festlegung |
| Eigenes verschlüsseltes Backup über GitHub (MP:4, 219, 283) | Nein. | Durch Betreiberentscheid vom 06.12.2026 beendet; `main` sagt noch das Gegenteil |
| Alle p95-Budgets als hartes Gate (MP:281) | P3: „gemessen und dokumentiert“ (P3:694). | Siehe S-14 |

## 2. Widersprüche und Lücken

„Vorschlag“ ist meine Empfehlung. Wo „Betreiber“ steht, entscheide ich nicht selbst.

| ID | Thema | Befund | Vorschlag | Entscheidet |
|---|---|---|---|---|
| S-01 | Tabellenzahl | P2 definiert 26 Tabellen, P3 legt 28 fest (P3:175–177). Der Masterplan nennt 28 und 29. ADR 313 fügt eine 29. hinzu, der Entwurf ADR 314 zwei weitere. | Basis von 1.0.0 sind die 28 Tabellen auf `main`. Jede weitere Tabelle kommt als eigene Migration mit ADR. Ob es dazu kommt, hängt an D1-1. | Ich, nach D1-1 |
| S-02 | Mehrere Organisationen | Festgelegt ist genau eine Standardorganisation (P3:442). Das Schema kennt aber `parent_id` und `slug`, es gibt die Berechtigung `uop_manage_organization`, und laut P2:386 verwaltet der Site-Admin „sämtliche Organisationen“. Eine Oberfläche oder Route zum Anlegen fehlt. | Siehe D1-2. | Betreiber |
| S-03 | Gäste und Verifikation | Gast-Selbstanmeldung gehört zu V1 (P2:159). Die E-Mail-Verifikation ist pro Veranstaltung standardmäßig aus (P2:1756). Bei automatischer Annahme könnte eine unbestätigte Gastanmeldung einen Platz belegen. | Gastanmeldung pro Veranstaltung, standardmäßig aus. Wenn sie an ist, ist die E-Mail-Bestätigung für Gäste Pflicht, und ein Platz wird erst danach fest vergeben. Das ändert einen Standardwert der Spezifikation und bekommt ein kurzes ADR. | Ich; Betreiber kann widersprechen |
| S-04 | Sichtbarkeit sensibler und medizinischer Angaben | Site-Admin und Organisationsverwalter sehen sie standardmäßig. Für andere Rollen steht nur „optional explicit grant“ (P2:381), ohne Mechanismus. Der Unterschied zwischen „sensibel“ und „medizinisch“ ist nicht definiert. Der Site-Admin hat keine Obergrenze. | In E3 gegen den Code prüfen. Danach die Regel einmal eindeutig festschreiben: Wer sieht was, und wie wird die Freigabe erteilt. | Ich; Betreiber bestätigt die Rollen |
| S-05 | Einwilligungen | Drei Unstimmigkeiten: unterschiedliche Begriffe für den Zustand (P3:127 gegenüber P2:2171); `consent` ist einer der elf Feldtypen und wäre damit auch als Profilfeld möglich, obwohl ADR 304 einen einfachen Ja/Nein-Wert verbietet; Widerruf ist Pflicht (P3:127, 610), es gibt dafür aber weder Portal-Ansicht noch Route. | Begriffe `granted`/`denied`/`withdrawn` nach ADR 304. `consent` ist kein Profilfeld-Typ. Der Widerruf bekommt eine Portal-Ansicht und eine Route; das ist eine Lücke im Paketzuschnitt von M5/M6. | Ich |
| S-06 | Portal | Acht Ansichten, fünf Blöcke. Es fehlen im Vertrag: Annahme eines Wartelistenangebots im Portal, Widerruf einer Einwilligung, Anlegen eines Kindes oder einer Vertretung durch Teilnehmende. | Angebotsannahme und Widerruf gehören in 1.0.0. Das Anlegen von Kindern durch Eltern hängt an D1-1. | Ich, nach D1-1 |
| S-07 | Konto nachträglich verknüpfen | P2:158 nennt für V1 „Admin-vermitteltes Verknüpfen oder Claim mit Einmal-Token“. P2:69 stuft den Selbstbedienungs-Claim als „SHOULD“ ein, P3:89 verschiebt ihn nach V1. P4-03 baut wieder einen Claim. | 1.0.0: nur Verknüpfen durch Verwalter. Selbstbedienung später. | Ich, nach D1-1 |
| S-08 | REST | Im normativen Routenverzeichnis fehlen Routen für Einwilligungen, Vertretungen, Warteliste, Angebote und das Lesen von Profilfeldern. Eine Regel für Abkündigung und Kompatibilität fehlt. | Routenverzeichnis in E4 gegen den vorhandenen Code vervollständigen. Regel: `/uop/v1` bleibt innerhalb von 1.x abwärtskompatibel. | Ich |
| S-09 | Multisite | Siehe Abschnitt 1. | Siehe D1-4. | Betreiber |
| S-10 | Deinstallation | Deaktivieren löscht nichts (P3:357). Deinstallation löscht Nutzerdaten „nie automatisch“ (P3:479). Ob und wie Tabellen und Einstellungen entfernt werden können, ist nicht festgelegt. | Standard: Deinstallation löscht nichts. Zusätzlich eine bewusst auszulösende, bestätigte Vollentfernung (Einstellung oder WP-CLI-Befehl). | Ich |
| S-11 | Sprachen | Siehe Abschnitt 1. Beschriftungen von Feldern und Formularen sind einsprachig. | Siehe D1-6. | Betreiber |
| S-12 | E-Mail | Versand nur über `wp_mail()`, kein Zustellstatus. Absender wird bei der Einrichtung bestätigt (P3:804). | So übernehmen. SMTP und Domain-Einträge sind Betrieb (E5), nicht Plugin. | Ich |
| S-13 | Rollen | Sechs Fachrollen in P2:367. WordPress-Rollennamen fehlen, ebenso die Aussage, ob „Teilnehmende“ eine WordPress-Rolle ist. Testdaten und Masterplan verwenden abweichende Bezeichnungen. | In E3 gegen den Code auf `main` prüfen und die tatsächliche Rollenliste zur Norm machen. | Ich |
| S-14 | Leistung | Drei Formulierungen: „gemessen und dokumentiert“ (P3), „innerhalb der Budgets“ (P2), „alle Budgets“ als Sperre (MP). Die Referenzumgebung (4 Kerne, 8 GB) steht nicht kostenlos bereit. | Messung in der CI mit 10.000 Personen als Sperre für Listen, Portal und Anmeldung. 100.000 Personen und eine Messung auf IONOS als Information ohne Sperre. | Ich |

## 3. ADR 311–314

| ADR | Liegt auf | Status dort | Inhalt | Vorschlag |
|---|---|---|---|---|
| 311 Altersprüfung härten | allen M6- und P4-Branches | angenommen | Altersbedingungen nur auf Geburtsdatum und Veranstaltungsbeginn; das Feld ist weder für Betroffene noch für Vertretungen änderbar; fehlendes Datum führt zur Ablehnung. Keine Schemaänderung. | ÜBERNEHMEN, zusammen mit dem Code aus M6 (Prüfung in E4) |
| 312 Dreiwertige Alterslogik | P4-Branches | angenommen | Ergebnis „wahr“, „falsch“ oder „unbekannt“. Ändert die Bedeutung der eingefrorenen Bedingungen. Keine Schemaänderung. | ÜBERNEHMEN, wenn die Prüfung in E4 besteht; ist eine reine Sicherheitskorrektur |
| 313 Altersnachweis | P4-Branches | angenommen, Umsetzung in Phasen | Mitarbeitende erfassen ein Prüfergebnis mit Ablauf und Widerruf. Neue 29. Tabelle über Migration V2, kein Zurück. | Abhängig von D1-1 |
| 314 Unabhängige Einwilligung | nur `feat/p4-02-…` | **Entwurf, nicht angenommen** | Einwilligung von Betroffenen, Vertretung oder beiden mit getrennten Konten; neuer Zustand in der Anmeldung; zwei weitere Tabellen. | Abhängig von D1-1; in der jetzigen Form nicht freigabereif |

Unabhängig von D1-1 gilt: Angenommene ADRs gehören nach `main` in `docs/specification/` und in das Verzeichnis der Spezifikation. Dass geltende Architekturentscheidungen nur auf Feature-Branches liegen, ist ein Ordnungsmangel (siehe E1).

## 4. Vorschlag für den Umfang von 1.0.0

Die Liste ist vorläufig. Wie viel davon schon gebaut und tragfähig ist, klärt E4; danach wird sie in D2 bestätigt oder angepasst.

**MUSS** (entspricht den Sperrkriterien in P3:66–82)

- Installation, Umgebungsprüfung, Migrationen
- Eine Standardorganisation mit durchgängiger Mandantentrennung im Code
- Personen, Kontoverknüpfung, Beziehungen, Vertretungen, Zuständigkeiten
- Zentrale Berechtigungsprüfung mit Feldsichtbarkeit
- Profilfelder, Bedingungen, Veranstaltungen mit Terminen
- Formulare mit Entwurf und unveränderlichen Versionen
- Anmeldung mit Bestätigung, Momentaufnahme und Zustandsfolge
- Kapazität, Warteliste, Angebote
- Einwilligungen mit Versionen, Nachweis und Widerruf
- Mailvorlagen und Versandwarteschlange
- Portal für Teilnehmende und die nötigen Verwaltungsansichten
- Nötige REST-Routen, CSV-Export bis 5.000 Zeilen
- Datenschutz-Export und -Löschung über die WordPress-Werkzeuge
- Aufbewahrungsregeln, Protokoll, Systemzustand
- Tests: Berechtigungen über alle Zugangswege, Migration, Gleichzeitigkeit, Hauptabläufe im Browser
- Barrierefreiheit nach WCAG 2.2 AA als Grundniveau

**SOLL** (in 1.0.0, wenn der Aufwand nach E4 vertretbar ist)

- Formular-Editor mit Ziehen und Ablegen. Die Tastaturbedienung ist Pflicht, das Ziehen ist Komfort.
- Asynchrone Exporte über 5.000 Zeilen. P3:157–159 erlaubt ausdrücklich, sie abzuschalten.
- Altersnachweis nach ADR 313, falls D1-1 das verlangt.

**SPÄTER** (nach 1.0.0)

- Oberfläche für mehrere Organisationen
- Multisite
- Selbstbedienungs-Claim für Konten und Vertretungen
- Unabhängige Doppel-Einwilligung nach ADR 314
- Zusammenführen von Personen, CSV-Import, gespeicherte Filter, Auswertungen
- Einreichung bei WordPress.org (das Paket wird aber von Anfang an dafür geeignet gebaut)
- Alles, was P3:84–92 schon ausschließt: Dokumente, Zahlungen, Unterschriften, Check-in, weitere Nachrichtenkanäle

## 5. Entscheidungspunkt D1: Fragen an den Betreiber

Jede Frage hat eine Empfehlung. Wenn keine Antwort kommt, plane ich mit der Empfehlung und kennzeichne das in der Roadmap als Annahme.

**D1-1 Minderjährige.** Wie sollen Minderjährige in 1.0.0 angemeldet werden können?

- **A – Empfehlung:** Eltern melden ihre Kinder über das eigene Konto an. Die Vertretung richtet ein Verwalter ein oder bestätigt sie. Altersregeln greifen streng (ADR 311/312). Kein Altersnachweis, keine Doppel-Einwilligung, kein Selbstbedienungs-Claim. Das ist der Umfang der Spezifikation.
- **B:** Wie A, zusätzlich erfassen Mitarbeitende einen Altersnachweis (ADR 313, eine weitere Tabelle).
- **C:** Voller Umfang P4 mit Doppel-Einwilligung und Claim. Das ist der größte offene Block des Projekts und verlangt eine Rechtsprüfung, die ich nicht leisten kann.
- **D:** 1.0.0 ausdrücklich nur für Erwachsene; Minderjährige später.

**D1-2 Organisationen.** Reicht in 1.0.0 genau eine Organisation je WordPress-Installation? **Empfehlung: ja.** Name und Angaben sind änderbar; weitere Organisationen kommen später, ohne dass Daten umgebaut werden müssen.

**D1-3 WordPress.org.** Soll 1.0.0 bei WordPress.org eingereicht werden? **Empfehlung: nein, zunächst Verteilung als ZIP über GitHub.** Das Paket wird so gebaut, dass eine spätere Einreichung möglich bleibt. Beides ist kostenlos.

**D1-4 Multisite.** **Empfehlung: nicht in 1.0.0.** Die Netzwerkaktivierung wird mit einer klaren Meldung abgelehnt.

**D1-5 Gäste.** Sollen sich Personen ohne Konto anmelden können? **Empfehlung: ja, aber pro Veranstaltung einzuschalten und nur mit E-Mail-Bestätigung** (S-03).

**D1-6 Sprachen.** **Empfehlung:** Oberfläche in Deutsch und Englisch (technisch ohnehin üblich), mitgelieferte Mailvorlagen zuerst nur in Deutsch.

**D1-7 Rechtstexte.** Datenschutzerklärung, Einwilligungstexte und die rechtliche Prüfung liegen beim Betreiber. Das Plugin liefert die Funktionen und keine angeblich rechtssicheren Mustertexte (so auch P3:803). Bitte bestätigen.

### Entscheidung des Betreibers zu D1 (14.12.2026)

Der Betreiber hat die Empfehlungen angenommen, mit einer Änderung bei D1-7.

| Nr. | Entscheidung |
|---|---|
| D1-1 | Variante A: Eltern melden Kinder über das eigene Konto an; ein Verwalter richtet die Vertretung ein oder bestätigt sie. Altersregeln nach ADR 311/312. Altersnachweis (ADR 313), Doppel-Einwilligung (ADR 314) und Selbstbedienungs-Claim sind nicht Teil von 1.0.0. |
| D1-2 | Eine Organisation je Installation. |
| D1-3 | Keine Einreichung bei WordPress.org für 1.0.0; Verteilung als ZIP über GitHub. Das Paket bleibt dafür geeignet. **Ergänzt am 14.12.2026:** Die Einreichung ist ein fester Schritt direkt nach 1.0.0 ([Roadmap-Entwurf](E7_ROADMAP_1.0.0_ENTWURF.md), Abschnitt 4). |
| D1-4 | Kein Multisite in 1.0.0; die Netzwerkaktivierung wird abgelehnt. |
| D1-5 | Gastanmeldung je Veranstaltung einschaltbar, nur mit E-Mail-Bestätigung. |
| D1-6 | Oberfläche Deutsch und Englisch; mitgelieferte Mailvorlagen zuerst nur Deutsch. |
| D1-7 | **Geändert:** Die Datenschutztexte schreibe ich. Das umfasst den Textvorschlag des Plugins für die Datenschutzerklärung, die Einwilligungstexte für den Einsatz auf orgavela.com und die Hinweise in den Formularen. |

**Was D1-7 bedeutet und was nicht:** Ich schreibe die Texte passend zu dem, was das Plugin tatsächlich verarbeitet, und halte sie mit dem Code aktuell. Eine Rechtsberatung ist das nicht. Ob die Texte vor dem öffentlichen Einsatz von einer fachkundigen Stelle geprüft werden, bleibt die Entscheidung des Betreibers; eine solche Prüfung kann Geld kosten und wird deshalb nicht von mir ausgelöst. Das Plugin selbst liefert weiterhin keine „rechtssicheren Universaltexte“ aus (P3:803), sondern Vorschläge, die der jeweilige Betreiber übernimmt und anpasst.

**Folgen für den Umfang:**
- P4-01 (Altersnachweis), P4-02 und P4-03 wandern nach „SPÄTER“. Aus der P4-Kette werden nur die Sicherheitskorrekturen übernommen, die unabhängig davon sinnvoll sind (Bewertung in E4).
- Die Multisite-Befunde aus E3 (Z-01 in der Multisite-Ausprägung, Z-03) verlieren ihre Dringlichkeit. Nötig bleibt eine saubere Ablehnung der Netzwerkaktivierung.
- Neu im Umfang: ein Paket „Datenschutztexte“ in der Roadmap, vor der öffentlichen Nutzung.

Die Fragen zum tatsächlichen Einsatz (Abschnitt 6) sind noch offen.

## 6. Fragen zum tatsächlichen Einsatz

Die Antworten bestimmen Reihenfolge und Zuschnitt der Roadmap stärker als jede technische Bewertung. Stichworte genügen.

1. Wofür wird OrgaVela zuerst eingesetzt (Art der Organisation, Art der Veranstaltungen)?
2. Wie viele Veranstaltungen im Jahr und wie viele Anmeldungen je Veranstaltung ungefähr?
3. Sind Minderjährige dabei? In welchem Alter, und wer meldet sie an?
4. Welche Angaben werden erhoben? Gibt es Gesundheitsangaben wie Allergien oder Medikamente?
5. Welche Einwilligungen werden gebraucht (zum Beispiel Fotos, Teilnahmebedingungen)?
6. Wer arbeitet in der Verwaltung, und wie viele Personen mit welchen Aufgaben?
7. Werden Wartelisten und begrenzte Plätze wirklich gebraucht?
8. Wird Geld kassiert? Zahlungen sind in 1.0.0 nicht vorgesehen.
9. Gibt es einen Wunschtermin für den ersten echten Einsatz?
10. Soll das Plugin später auch von anderen Organisationen genutzt werden?

## Grenzen dieser Bewertung

- Bewertet sind Dokumente, nicht deren Umsetzung. Ob der Code die Spezifikation erfüllt, steht in E3 (für `main`) und E4 (für die Branches).
- Die Aufwände für P4 und den Formular-Editor sind erst nach E4 belastbar.
- Rechtliche Fragen zu Minderjährigen und Einwilligungen kann ich fachlich einordnen, aber nicht rechtsverbindlich beantworten.
