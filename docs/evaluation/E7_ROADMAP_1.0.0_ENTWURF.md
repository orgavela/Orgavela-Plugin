# E7 – Synthese und Roadmap bis 1.0.0 (Entwurf zur Freigabe)

**Stand:** 14.12.2026 | **Status:** Entwurf. Gültig wird die Roadmap erst mit der Betreiberentscheidung D3. Bis dahin bleiben `docs/operations/V1_ACCEPTANCE_PLAN.md` und `V1_PROGRESS.json` die verbindlichen Planquellen.

**Grundlage:** [E1](E1_REPO_ORGANISATION.md) (Repository), [E2](E2_SCOPE.md) (Umfang, Entscheidung D1), [E3](E3_MAIN_M0_M2.md) (`main`), [E4](E4_PRS_BRANCHES.md) (Branches und Pull Requests), [E5](E5_BETRIEB.md) (Betrieb). **Noch nicht eingeflossen:** E6 (Prüfung auf orgavela.com), weil die Seite nicht erreichbar war. Die Roadmap enthält deshalb als ersten Schritt die Prüfung auf der Testseite; ihre Ergebnisse können die Abschnitte 4 und 5 verändern.

<!-- E7-KERN -->

## 1. Was die Evaluation ergeben hat

<!-- E7-ERGEBNIS -->

## 2. Risiko-Register

Geordnet nach Schwere. „Beleg“ nennt das Strang-Dokument und die Befundnummer.

<!-- E7-RISIKEN -->

## 3. Grundsätze der neuen Roadmap

1. **Eine Basis.** Alle Arbeit geht von `main` aus. Die alten Pull Requests werden nicht gemergt. Sie haben keine gemeinsame Historie mit `main`, und ihr Code braucht Nacharbeit. Brauchbarer Code wird paketweise übertragen, dabei korrigiert und neu geprüft.
2. **Jede Version liefert einen Ablauf, der sich bedienen lässt.** Die bisherige Planung hat Schichten gebaut (Datenbank, Dienste, REST, Oberfläche). Das Ergebnis war Code, den nur Tests aufrufen. Künftig gilt eine Funktion erst als geliefert, wenn ein Mensch sie mit der passenden Rolle über die ausgelieferte Oberfläche auf der Testseite ausführen kann.
3. **Fertig heißt geprüft.** Ein Paket ist fertig, wenn alle sechs Punkte aus Abschnitt 6.1 erfüllt sind. „Code liegt im Branch“ zählt nicht mehr.
4. **Tests mit echten Rollen und echter Verdrahtung.** Viele vorhandene Tests ersetzen die Rechteprüfung durch „Administrator darf alles“ und setzen Dienste von Hand zusammen. Deshalb blieben schwere Fehler bei grüner CI unbemerkt. Jede Version bringt Tests mit, die das gebootete Plugin mit allen sechs Rollen und einer zweiten Organisation prüfen.
5. **Richtigkeit hängt nicht von pünktlichen Hintergrundaufgaben ab.** IONOS bietet im Vertrag keine Cronjobs. Fristen werden beim Zugriff geprüft; Mails, auf die jemand wartet, werden direkt nach dem Speichern angestoßen (E5, O04).
6. **Sprache und Barrierefreiheit von Anfang an.** Deutsch und Englisch sowie die Grundregeln der Barrierefreiheit gehören zu jeder Version, nicht in eine Schlussphase.
7. **Nichts, was Geld kostet.** Die Roadmap kommt ohne kostenpflichtige Dienste aus. Wo eine bezahlte Leistung sinnvoll wäre (zum Beispiel eine juristische Prüfung der Datenschutztexte), steht das als Entscheidung des Betreibers in der Roadmap und wird nicht von mir ausgelöst.

## 4. Versionen bis 1.0.0

Aufwand in Arbeitssitzungen. Eine Sitzung ist ein zusammenhängender Arbeitsauftrag mit Umsetzung, Tests, Zweitprüfung und Dokumentation. Die Zahlen sind grobe Schätzungen aus der Codelektüre; nach 0.2.0 werden sie mit den dann gemessenen Werten neu berechnet. Kalendertermine nenne ich nicht.

<!-- E7-VERSIONEN -->

## 5. Was aus den bisherigen Paketen wird

<!-- E7-PAKETE -->

## 6. Prüfregeln

### 6.1 Wann ein Paket fertig ist

1. **Code auf `main`**, über einen Pull Request mit grüner Pflicht-CI auf genau diesem Commit.
2. **Tests:** Positiv- und Negativfälle; Rechte mit echten WordPress-Rollen am gebooteten Plugin; Trennung der Organisationen mit einer zweiten, echt angelegten Organisation; kein Test, der nur wegen eines früheren Tests besteht.
3. **Zweitprüfung:** Eine unabhängige Prüfung ohne Kenntnis der ersten Ergebnisse hat keinen offenen Befund der Schwere „hoch“ oder „kritisch“ hinterlassen.
4. **Bedienweg:** Die Funktion ist über die ausgelieferte Oberfläche erreichbar, in Deutsch und Englisch, mit Tastatur bedienbar.
5. **Testseite:** Die Version ist über den regulären Installationsweg auf orgavela.com installiert und der Ablauf dort mit synthetischen Daten ausgeführt (Belegstufe L4). Mails gehen ausschließlich in die Abfangvorrichtung.
6. **Dokumentation:** Änderungsprotokoll, Kurzanleitung für den Ablauf, Eintrag im Entscheidungsprotokoll, falls etwas entschieden wurde.

### 6.2 Prüfungen je Version

| Nr. | Prüfung | Gilt ab |
|---|---|---|
| P1 | Versionsnummer, Tag und Paket stammen aus demselben Commit auf `main`; das Paket baut die CI | 0.2.0 |
| P2 | CI vollständig grün auf diesem Commit (PHP 8.3–8.5, MySQL 8.0, MariaDB 10.11) | 0.2.0 |
| P3 | Aktualisierung von der Vorversion getestet; vor jeder Migration auf der Testseite Sicherung und Rückspielprobe | 0.3.0 |
| P4 | Alle Pakete der Version erfüllen 6.1 | 0.2.0 |
| P5 | Keine offenen Befunde „hoch“ oder „kritisch“ in den gelieferten Abläufen | 0.2.0 |
| P6 | Kein Verweis auf Dreamloud, keine echten Personendaten, keine Zugangsdaten im Repository und im Paket | 0.2.0 |

### 6.3 Zusätzliche Prüfungen vor 1.0.0

<!-- E7-GATES -->

## 7. Repository und Arbeitsweise

<!-- E7-REPO -->

## 8. Entscheidungen des Betreibers

<!-- E7-ENTSCHEIDUNGEN -->

## 9. Was nach der Freigabe geschieht

1. Neue Fassung des Masterplans auf Grundlage dieser Roadmap; die bisherigen Plandateien und das Arbeitsprotokoll wandern nach `docs/archive/2026/` (Aufräumliste A-11).
2. `V1_PROGRESS.json` mit dem neuen Zählmodell aus Abschnitt 5 (Pakete je Version mit Belegstufe statt „62 von 71 implementiert“).
3. Status und Abnahmematrix auf die Prüfregeln aus Abschnitt 6 umstellen.
4. GitHub-Meilensteine je Version und ein Issue je Paket anlegen; die Befunde der Evaluation als Issues mit Verweis auf die Befundnummer.
5. `AGENTS.md` neu fassen (A-12): kurz, mit den weiter geltenden Schutzregeln (kein Dreamloud, keine Kosten, keine echten Daten, Installationsweg nur über die abgesicherten Workflows) und der neuen Berichtsform.

## Grenzen dieses Entwurfs

- **E6 fehlt.** Verhalten bei IONOS (PHP-Version, Datenbank-Zeichensatz, temporäres Verzeichnis, Mailversand, Erreichbarkeit des WordPress-Cron von außen) ist ungeprüft.
- **Aufwände sind Schätzungen** aus Codelektüre und Probe-Zusammenbau, keine Messwerte.
- **Browser-Tests wurden in der Evaluation nicht ausgeführt.** Aussagen zu Oberfläche und Barrierefreiheit beruhen auf Code und CSS.
- **Die zehn Fragen zum tatsächlichen Einsatz** ([E2](E2_SCOPE.md), Abschnitt 6) sind noch offen. Die Antworten können Reihenfolge und Umfang verschieben, vor allem bei Warteliste, Gesundheitsangaben und Zahl der Verwaltungsrollen.
- **Rechtliche Fragen** (Einwilligungen, Minderjährige, Aufbewahrungsfristen) kann ich fachlich einordnen und in Texte fassen, aber nicht rechtsverbindlich beantworten.
