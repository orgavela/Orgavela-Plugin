# Roadmap bis 1.0.0

**Stand:** 14.12.2026 | **Status:** gültig. Der Betreiber hat diese Roadmap am 14.12.2026 ohne Änderungen freigegeben (Entscheidung D3, siehe [Entscheidungen](ENTSCHEIDUNGEN.md)). Sie ist die einzige Planquelle. Wie weit jedes Paket ist, steht im [Status](STATUS.md). Die früheren Plandateien liegen eingefroren im [Archiv](archive/2026/README.md). **Fortgeschrieben am 15.12.2026:** Der Betreiber hat die Fragen U-1 bis U-4 und W-1 bis W-6 beantwortet; was sich dadurch ändert, steht in Abschnitt 8 und ist an den Paketen vermerkt (0.3-F, 0.3-G, 0.4-B, 0.5-A, 0.6-A, 0.6-E, 0.7-B, 0.8-B, 0.8-E, WP-E).

**Herkunft:** Diese Datei ist als Abschluss der Evaluation entstanden (Strang E7). Die Abschnitte 1 und 2 geben deren Ergebnis wieder und werden nicht fortgeschrieben; die Abschnitte 3 bis 8 sind der Plan.

**Grundlage:** [E1](evaluation/E1_REPO_ORGANISATION.md) (Repository), [E2](evaluation/E2_SCOPE.md) (Umfang, Entscheidung D1), [E3](evaluation/E3_MAIN_M0_M2.md) (`main`), [E4](evaluation/E4_PRS_BRANCHES.md) (Branches und Pull Requests), [E5](evaluation/E5_BETRIEB.md) (Betrieb). **Nachträglich eingeflossen (14.12.2026):** [E6](evaluation/E6_TESTSEITE.md), die Bestandsaufnahme der Testseite, und der [Abnahmebericht zu 0.2.0](operations/abnahme-0.2.0-testseite.md). Was sich dadurch geändert hat, ist an den Stellen vermerkt (K-01, K-11, K-16, Grundsatz 5, 0.2.0, 0.9-A).

## Kernaussage

1. **Es gibt viel brauchbaren Code, aber kein benutzbares Produkt.** Von 71 Paketen sind 63 bewertet: 19 sind mit kleiner Nacharbeit übernehmbar, 43 brauchen eine Überarbeitung, eines (die Rechte-Testmatrix M2-10) muss neu gebaut werden. Acht Pakete (M7) sind nicht begonnen.
2. **Der technische Kern ist solide.** Trennung der Organisationen, Platzvergabe ohne Überbuchung, Transaktionen und Wiederholbarkeit haben allen Prüfungen standgehalten. Kein Befund ist „kritisch“. Nichts Grundlegendes muss verworfen werden.
3. **Was fehlt, ist der Weg vom Code zum Menschen:** Bedienoberflächen für die Einrichtung, Auslöser für zeitabhängige Vorgänge, Tests mit echten Rollen, ein funktionierender Installationsweg und eine Prüfung auf der Testseite.
4. **Die neue Roadmap führt in neun Versionen zu 1.0.0.** Jede Version liefert einen Ablauf, der auf der Testseite bedienbar ist. Der grobe Gesamtaufwand liegt bei 90 bis 130 Arbeitssitzungen.
5. **Vor der öffentlichen Nutzung steht der vollständige Reset der Testseite** als fester Schritt der Freigabe.

## 1. Was die Evaluation ergeben hat

### 1.1 Urteile über alle Pakete

| Meilenstein | Pakete | ÜBERNEHMEN | ÜBERARBEITEN | NEU | nicht begonnen | Beleg |
|---|---|---|---|---|---|---|
| M0 Grundgerüst | 6 | 5 | 1 | – | – | [E3](evaluation/E3_MAIN_M0_M2.md) |
| M1 Datenhaltung | 8 | 2 | 6 | – | – | E3 |
| M2 Personen und Rechte | 10 | 2 | 7 | 1 | – | E3 |
| M3 Felder, Veranstaltungen, Formulare | 10 | 3 | 7 | – | – | [E4](evaluation/E4_PRS_BRANCHES.md), 3.2 |
| M4 Anmeldung und Plätze | 9 | 3 | 6 | – | – | E4, 3.3 |
| M5 Einwilligung, Datenschutz, Mail, Export | 10 | 2 | 8 | – | – | E4, 3.4 |
| M6 REST, Verwaltung, Portal | 10 | 2 | 8 | – | – | E4, 3.5 |
| M7 Härtung und Freigabe | 8 | – | – | – | 8 | – |
| **Summe** | **71** | **19** | **43** | **1** | **8** | |

Zusätzlich: P4-01 bis P4-04 (Minderjährige) sind nach Entscheidung D1-1 nicht Teil von 1.0.0; nur die Altersregeln aus ADR 311 und 312 werden übernommen. Von den Betriebspunkten O01 bis O12 ist keiner abgeschlossen ([E5](evaluation/E5_BETRIEB.md)).

**Vergleich mit dem bisherigen Zähler:** `V1_PROGRESS.json` führt 62 von 71 Paketen als „implementiert“. Das stimmt in dem Sinn, dass Code existiert. Der Zähler sagte aber nichts darüber, ob der Code auf `main` liegt (nur M0–M2), ob er abnahmefähig ist (19 Pakete mit kleiner Nacharbeit) oder ob er auf der Testseite geprüft wurde (kein Paket). Die bisherigen Zahlen für Abnahmen bleiben richtig: 0 von 8 Meilensteinen, 0 von 4 P4-Paketen, 0 von 18 Freigabeprüfungen.

### 1.2 Befunde nach Schwere

| Schwere | Anzahl | Wo |
|---|---|---|
| kritisch | 0 | – |
| hoch | 20 | sieben auf `main` (E3), 13 in den Branches M3–M6 (E4) |
| mittel und niedrig | rund 110 | Strang-Dokumente und Prüfberichte |

Nicht mitgezählt sind zwei hohe Befunde im Zusatzpaket P4, das nicht Teil von 1.0.0 ist, die Befunde der unabhängigen Zweitprüfung des Stapels (E4, Abschnitt 3.6) und die zwölf Befunde zum Repository (E1: R-01 bis R-12).

### 1.3 Was sich bewährt hat und bleibt

- Aufbau des Codes (Schichten, Namensräume, zentrale Rechteprüfung, Ereignistabelle).
- Datenbankschema mit 28 Tabellen; es ist seit M2 stabil.
- Die Spezifikation als Maßstab (Phase 2 und Phase 3) mit den Entscheidungen aus D1 als Zuschnitt.
- CI mit Qualitätsprüfung, Integrationsmatrix und Paketprüfung.
- Die Schutzregeln des Projekts: kein Dreamloud, keine Kosten, keine echten Daten.

### 1.4 Was sich ändern muss

- Planung in Schichten → Planung in bedienbaren Abläufen.
- Zähler „implementiert“ → Nachweis je Paket bis zur Testseite.
- Gestapelte, lang lebende Branches → kurze Branches von `main`.
- Vier Planquellen und ein Protokoll von 487 KB → eine Roadmap, Issues und ein kurzes Entscheidungsprotokoll.
- Tests mit ersetzter Rechteprüfung → Tests am gebooteten Plugin mit echten Rollen.

## 2. Risiko-Register

Geordnet nach Schwere. „Beleg“ nennt das Strang-Dokument und die Befundnummer.

| Nr. | Risiko | Schwere | Beleg | Behandlung |
|---|---|---|---|---|
| K-01 | Es gibt keinen funktionierenden Weg, das Plugin auf der Testseite zu installieren. Ohne ihn ist keine Prüfung auf dem Zielsystem möglich. | hoch | E5 | 0.2-B. **Erledigt:** Installation von Hand aus dem Release, auf der Testseite geprüft. |
| K-02 | Leserechte erlauben Schreiben: Ein Viewer kann Anmeldungen stornieren und anlegen und Einwilligungen widerrufen. | hoch | E3 F2-03; E4 F6-01 | 0.2-G |
| K-03 | Die Obergrenze der Schutzstufe lässt sich durch Vertretung der eigenen Person umgehen. | hoch | E3 F2-04 | 0.2-G |
| K-04 | Ereignisse und Mails werden auf einer frischen Installation nicht oder nur einzeln je Durchlauf zugestellt. | hoch | E3 F2-01, F2-02 | 0.2-F |
| K-05 | Gleiche Versionsnummer für verschiedene Codestände; eine fehlgeschlagene Migration wird bei jedem Seitenaufruf wiederholt. | hoch | E3 F1-01, F1-02 | 0.2-D, 0.2-E |
| K-06 | Die Einrichtung ist über die Oberfläche nicht möglich; die Manager-Rollen können keine Veranstaltung anlegen, WordPress-Redakteure ohne Plugin-Recht können sie dagegen löschen. | hoch | E4 F6-02, F3-01, F4-06, Z4-01 | 0.3.0 |
| K-07 | Die Warteliste rückt nie nach; abgelaufene Angebote blockieren Plätze dauerhaft. | hoch | E4 F6-03, F4-02 | 0.5-A |
| K-08 | Statusmails werden nie versendet; fehlgeschlagene Mails werden nie wiederholt; Vorlagen sind nicht anpassbar. | hoch | E4 F5-06, F5-07 | 0.4-C |
| K-09 | Auskunft, Löschung und Aufbewahrungsfristen sind unvollständig; für Gäste gibt es keinen Weg. | hoch | E4 F5-01 bis F5-04 | 0.7.0 |
| K-10 | Tests prüfen weder echte Rollen noch die echte Verdrahtung. Grüne CI hat schwere Fehler nicht verhindert. | hoch | E3 F2-05; E4 3.1 | 0.2-H, dann jede Version |
| K-11 | Auf die Zeitsteuerung des Hosters ist kein Verlass. **Geändert nach E6:** Die eingebaute Zeitsteuerung von WordPress ist abgeschaltet; etwas beim Hoster stößt geplante Aufgaben an, aber unregelmäßig und mit Pausen von über einer Stunde. Alles Zeitabhängige braucht deshalb weiterhin eine eigene Lösung. | hoch | E5 O04; E6; Abnahmebericht 0.2.0 | Grundsatz 5; 0.2-I, 0.9-A |
| K-12 | Dateien mit Bezug zu Dreamloud im Stapel könnten bei einer unachtsamen Übernahme nach `main` gelangen. | hoch (Betreibervorgabe) | E4 F6-20 | werden nicht übertragen; Prüfung VP6 je Version |
| K-13 | Der Stapel hat keine gemeinsame Historie mit `main`; PR 62 und Stapel laufen auseinander. Integration ist Übertragungsarbeit mit Abgleich je Datei. | mittel | E4 1, 3.2 | E4 Abschnitt 6, Weg C |
| K-14 | `main` ist nicht gegen rote Stände geschützt; Geheimnis-Scan und Abhängigkeitswarnungen sind aus. | mittel | E1 R-01 ff. | 0.2-A |
| K-15 | Altersprüfungen sind nicht sicher (fehlender Veranstaltungsbeginn, UTC, Verneinung). Mit Anmeldungen von Kindern wird das wichtig. | mittel | E4 F3-03, F3-13 | 0.3-A |
| K-16 | Verhalten bei IONOS ist ungeprüft: PHP-Version, Zeichensatz der Datenbank, temporäres Verzeichnis, Mailversand. **Nach E6:** PHP, Datenbank und Zeichensatz erfüllen die Voraussetzungen. Offen bleiben das temporäre Verzeichnis (mit dem Export, 0.6-C) und der echte Mailversand (0.9-B). | mittel | E6 | 0.2-C |
| K-17 | Mails aus einer Testumgebung könnten echte Adressen erreichen. | mittel | E4 F5-21; E5 | Mail-Abfang vor dem Plugin; 0.4-C |
| K-18 | Oberfläche nur englisch, Mails nur deutsch; Barrierefreiheit im Formular unvollständig. | mittel | E4 F6-17, F6-19 | 0.2-I, dann jede Version |
| K-19 | Die Datenschutztexte schreibe ich; sie sind keine Rechtsberatung. Ob eine juristische Prüfung erfolgt, entscheidet der Betreiber. | mittel | E2 D1-7 | 0.7-C; Entscheidung 8.3 |
| K-20 | Der Aufwand ist geschätzt, nicht gemessen. | mittel | dieses Dokument | Neuberechnung nach 0.2.0 |

## 3. Grundsätze der neuen Roadmap

1. **Eine Basis.** Alle Arbeit geht von `main` aus. Die alten Pull Requests werden nicht gemergt. Sie haben keine gemeinsame Historie mit `main`, und ihr Code braucht Nacharbeit. Brauchbarer Code wird paketweise übertragen, dabei korrigiert und neu geprüft.
2. **Jede Version liefert einen Ablauf, der sich bedienen lässt.** Die bisherige Planung hat Schichten gebaut (Datenbank, Dienste, REST, Oberfläche). Das Ergebnis war Code, den nur Tests aufrufen. Künftig gilt eine Funktion erst als geliefert, wenn ein Mensch sie mit der passenden Rolle über die ausgelieferte Oberfläche auf der Testseite ausführen kann.
3. **Fertig heißt geprüft.** Ein Paket ist fertig, wenn alle sechs Punkte aus Abschnitt 6.1 erfüllt sind. „Code liegt im Branch“ zählt nicht mehr.
4. **Tests mit echten Rollen und echter Verdrahtung.** Viele vorhandene Tests ersetzen die Rechteprüfung durch „Administrator darf alles“ und setzen Dienste von Hand zusammen. Deshalb blieben schwere Fehler bei grüner CI unbemerkt. Jede Version bringt Tests mit, die das gebootete Plugin mit allen Rollen und einer zweiten Organisation prüfen.
5. **Richtigkeit hängt nicht von pünktlichen Hintergrundaufgaben ab.** Auf der Testseite laufen geplante Aufgaben nur unregelmäßig (E6). Fristen werden beim Zugriff geprüft; Mails, auf die jemand wartet, werden direkt nach dem Speichern angestoßen (E5, O04).
6. **Sprache und Barrierefreiheit von Anfang an.** Deutsch und Englisch sowie die Grundregeln der Barrierefreiheit gehören zu jeder Version, nicht in eine Schlussphase.
7. **Nichts, was Geld kostet.** Die Roadmap kommt ohne kostenpflichtige Dienste aus. Wo eine bezahlte Leistung sinnvoll wäre (zum Beispiel eine juristische Prüfung der Datenschutztexte), steht das als Entscheidung des Betreibers in der Roadmap und wird nicht von mir ausgelöst.

## 4. Versionen bis 1.0.0

Aufwand in Arbeitssitzungen. Eine Sitzung ist ein zusammenhängender Arbeitsauftrag mit Umsetzung, Tests und Dokumentation; die Größen S, M, L und XL aus den Strang-Dokumenten sind in der [Übersicht](evaluation/README.md) erklärt. Die Zahlen sind grobe Schätzungen aus der Codelektüre; nach 0.2.0 werden sie mit den dann gemessenen Werten neu berechnet. Kalendertermine nenne ich nicht.

| Version | Name | Was danach auf der Testseite geht | Aufwand |
|---|---|---|---|
| 0.2.0 | Fundament | Installieren, aktivieren, Systemzustand prüfen, deinstallieren – über den regulären Weg (von Hand als Paket aus dem Release) | 16–24 |
| 0.3.0 | Einrichten | Ein Org Manager richtet Personen, Rollen, eine Veranstaltung mit Termin und ein Formular ein | 14–20 |
| 0.4.0 | Anmelden | Mitglieder melden sich und ihre Kinder an, bekommen eine Bestätigung, stornieren und widerrufen | 12–18 |
| 0.5.0 | Plätze und Gäste | Begrenzte Plätze, Warteliste rückt von selbst nach, Gäste melden sich mit E-Mail-Bestätigung an | 8–12 |
| 0.6.0 | Verwalten | Listen mit Suche, Anmeldungen prüfen, CSV-Export, Protokoll, Betriebsansicht | 8–12 |
| 0.7.0 | Datenschutz | Auskunft, Löschung und Aufbewahrungsfristen für alle Personen, auch Gäste; Datenschutztexte | 10–16 |
| 0.8.0 (Beta 1) | Härtung | Funktionsumfang vollständig; Sicherheits-, Last-, Kompatibilitäts- und Barrierefreiheitsprüfung | 10–15 |
| 0.9.0 (Beta 2) | Betriebsreife | Testseite läuft wie der spätere Betrieb: Mailversand, Zeitsteuerung, Sicherung und Rückweg erprobt | 6–10 |
| 1.0.0-rc, 1.0.0 | Freigabe | Nur noch Fehlerkorrekturen; Reset der Testseite; Neuinstallation; Entscheidung des Betreibers | 3–6 |

Summe: grob **90 bis 130 Arbeitssitzungen**. Davon entfällt etwa die Hälfte auf die Überarbeitung vorhandener Pakete (Summe der Einzelaufwände aus E3 und E4), der Rest auf fehlende Bedienwege, Tests mit echten Rollen, Zweitprüfung und Prüfung auf der Testseite je Version, auf M7 und auf den Betrieb. Abschnitt 8.2 nennt vier Entscheidungen, mit denen sich der Umfang um schätzungsweise 8 bis 14 Sitzungen verkleinern lässt.

Die Versionen bauen aufeinander auf. Innerhalb einer Version können Pakete parallel bearbeitet werden; zwischen den Versionen nicht, weil jede auf der Testseite geprüft wird, bevor die nächste beginnt.

### 0.2.0 – Fundament

**Ziel:** ein aufgeräumtes Repository, ein funktionierender Installationsweg und ein Kern, der hält, was er verspricht.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.2-A | Repository absichern und aufräumen: Pflichtprüfungen für `main`, Geheimnis-Scan, Dependabot, alte Pull Requests schließen, Branches archivieren, Backup-Pipeline entfernen, ein CI-System | E1: A-01, A-02, A-04 bis A-10, A-14 |
| 0.2-B | Installationsweg auf das jetzige Repository umstellen; Anleitung „Testseite nach Reset einrichten“ (Mail-Abfang vor dem Plugin); Prüfskript kennt den Ausgangszustand „WordPress da, Plugin fehlt“ | E5; E1: A-03; E0-07 |
| 0.2-C | Bestandsaufnahme auf orgavela.com (nachgeholtes E6): PHP, Datenbank, Zeichensatz, temporäres Verzeichnis, Mail, Erreichbarkeit der Zeitsteuerung | E6 |
| 0.2-D | Versionierung: eine Quelle für die Versionsnummer, Tags, Paket aus der CI, Änderungsprotokoll | E1: A-13; E3: F1-01 |
| 0.2-E | Installation und Migration: fehlgeschlagene Migration nicht bei jedem Seitenaufruf wiederholen, Zeichensatzprüfung je Spalte, übrige Befunde aus M0 und M1 | E3: F1-02 bis F1-20 |
| 0.2-F | Warteschlange: Action Scheduler wird geladen, Durchsatz korrigiert und mit Lasttest belegt, Anzeige im Systemzustand | E3: F2-01, F2-02; E5: O04 |
| 0.2-G | Rechte: Anlegen und Stornieren von Anmeldungen und das Erteilen von Einwilligungen für andere bekommen eigene Rechte; Obergrenze der Schutzstufe gilt auch bei Vertretung der eigenen Person; Kontolöschung räumt Verknüpfungen ab | E3: F2-03, F2-04, Z-01 bis Z-07; E4: F6-01 |
| 0.2-H | Rechte-Testmatrix: jede Rolle gegen jeden Zugangsweg, am gebooteten Plugin, mit zweiter Organisation. Wird mit jeder Version erweitert. | E3: M2-10 (Urteil NEU), F2-05 |
| 0.2-I | Grundlagen für alle weiteren Versionen: Übersetzbarkeit (Deutsch und Englisch), Deinstallation und Aufräumen bei Deaktivierung, Regel „Richtigkeit ohne pünktliche Zeitsteuerung“ mit Test | E4: F6-17, F5-09; E5: O04 |

**Prüfung auf der Testseite:** Installation über den Workflow, Aktivierung, Systemzustand ohne Fehler, ein Testereignis läuft durch die Warteschlange, eine Testmail landet in der Abfangvorrichtung, Deaktivierung und Deinstallation hinterlassen nichts.

**Geändert am 14.12.2026:** Der Betreiber hat entschieden, dass von Hand installiert wird (Paket aus dem GitHub-Release, Upload im Backend); die Installations-Workflows sind entfernt. „Installation über den Workflow“ heißt seitdem „Installation nach der [Anleitung](operations/installation-von-hand.md)“. Der Prüfpunkt „ein Testereignis läuft durch die Warteschlange“ ist auf Entscheidung des Betreibers zur Prüfung von 0.3.0 gewandert, weil 0.2.0 von außen kein Ereignis auslösen kann. Das Ergebnis der Prüfung steht im [Abnahmebericht](operations/abnahme-0.2.0-testseite.md).

**Geändert am 15.12.2026:** Der Betreiber hat entschieden, dass der Assistent Releases selbst starten und das Paket eines Release über den Connector auf der Testseite installieren darf. Der Maßstab der Prüfung ändert sich dadurch nicht.

### 0.3.0 – Einrichten

**Ziel:** Ein Org Manager, der kein WordPress-Administrator ist, richtet alles Nötige über die Oberfläche ein. Heute geht das nur mit Hilfsskripten (F6-02) und nur als Administrator (F3-01).

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.3-A | M3 übertragen: Abgleich je Datei zwischen PR 62 und Stapel; Regeln für Geburtsdatum und Alter (ADR 311, 312) einschließlich der Korrektur der Verneinung; Altersberechnung in der Zeitzone der Veranstaltung | E4: M3-01 bis M3-07, F3-03, F3-04, F3-06, F3-07, F3-09, F3-13, P4-F04, P4-F11 |
| 0.3-B | Veranstaltungen: eigene Rechte für den Beitragstyp, kein Löschen bei aktiven Anmeldungen, Einstellungen (Anmeldefenster, Sichtbarkeit, Formular), Termine; eine Wahrheit für „öffentlich“ | E4: F3-01, F3-02, F3-11, Z4-01, M3-04, M3-05 |
| 0.3-C | REST-Grundgerüst: einheitliche Fehler, Schreibprüfung an jeder Route, Anfrageschemata | E4: M6-01, F6-05, F6-06, F6-12, F3-08 |
| 0.3-D | Verwaltung Personen: anlegen, bearbeiten, Konto verknüpfen, Rollen zuweisen (auch nur für eine Veranstaltung), Kind und Vertretung einrichten | E4: F6-02; E2: D1-1 Variante A |
| 0.3-E | Profilfelder und Einwilligungstexte verwalten (Einwilligungstexte als Versionen) | E4: M3-01, M5-01, F5-12 |
| 0.3-F | Formular-Editor: Einwilligung auswählen statt UUID eintippen, Fehler am Feld, Fokusführung, Darstellung komplexer Bedingungen; Umsortieren mit Tastatur und Schaltflächen (Ziehen und Ablegen folgt mit 0.6-E, Entscheidung U-4) | E4: M3-08, F3-10 |
| 0.3-G | Ein Menü „OrgaVela“ mit Unterpunkten statt acht Hauptmenüs. Dazu nach Entscheidung vom 15.12.2026: Organisationsleitung und Veranstaltungsleitung dürfen Bilder hochladen; das Plugin vergibt das Recht bei Aktivierung und Aktualisierung selbst. Ebenfalls nach Entscheidung vom 15.12.2026: Beim Vergeben einer Zuständigkeit gibt das Plugin dem Konto selbst die gleichnamige Rolle in WordPress und nimmt sie beim Entzug der letzten solchen Zuständigkeit wieder (ADR 319 Nummer 5) | E4: F6-15 |

**Prüfung auf der Testseite:** Ein Org Manager legt zwei Erwachsene und ein Kind an, verknüpft Konten, richtet die Vertretung ein, legt eine Veranstaltung mit Termin an, baut ein Formular mit einer Einwilligung und veröffentlicht es. Ein Viewer sieht, ändert aber nichts.

**Ergänzt am 14.12.2026 (aus 0.2.0 übernommen):** Ein Ereignis, das dabei entsteht, läuft auf der Testseite durch die Warteschlange; der Systemzustand zeigt danach kein wartendes Ereignis.

### 0.4.0 – Anmelden

**Ziel:** die drei Hauptabläufe für Mitglieder – selbst anmelden, Kind anmelden, durch Mitarbeiter anmelden lassen – einschließlich Bestätigung, Storno und Widerruf.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.4-A | Anmeldung: Formular absenden, Prüfung (auch der Sichtbarkeit), Momentaufnahme der Antworten, Zustandsfolge nach Spezifikation mit Ablehnungsgrund | E4: M4-01, M4-03, M4-09, F4-07, F4-12, F4-13, Z4-03 |
| 0.4-B | Einwilligungsnachweis und Widerruf. Wirkung des Widerrufs einer Pflichteinwilligung nach Entscheidung W-1: Die Anmeldung bleibt bestehen, die Organisation erhält einen Hinweis und entscheidet, die Person erhält eine Bestätigung | E4: M5-02, F5-11 |
| 0.4-C | Mail: Vorlagen mit Bearbeitung und Vorschau, Statusmails angebunden, automatische Wiederholung, Versand direkt nach dem Speichern, kein Versand an echte Adressen außerhalb des Produktivbetriebs | E4: M5-03, M5-04, F5-06, F5-07, F5-17, F5-21 |
| 0.4-D | Blöcke: Veranstaltungsliste, Details, Anmeldeformular mit Fehlerübersicht und Fehlern am Feld | E4: M6-06, M6-08, F6-16, F6-19 |
| 0.4-E | Portal: Person wählen (eigene und vertretene), Anmeldungen mit Veranstaltungsname und Antworten, stornieren, Einwilligungen einsehen und widerrufen. Nach Entscheidung vom 15.12.2026: die eigene Kontaktadresse ändern, den Namen nicht | E4: M6-07, F6-18 |
| 0.4-F | Verwaltung: Anmeldung für ein Mitglied anlegen. Ergänzt am 15.12.2026: die Angaben einer Person (Antworten auf Profilfelder, darunter das Geburtsdatum) in der Verwaltung ansehen und eintragen; ADR 319 hatte das für 0.3-E angekündigt, 0.3-E verwaltet die Felder selbst (ADR 320) | E4: F6-21; ADR 320, Grenzen |

**Prüfung auf der Testseite:** alle drei Hauptabläufe im Browser, jeweils mit Bestätigungsmail in der Abfangvorrichtung; Storno und Widerruf aus dem Portal.

**Ergänzt am 23.12.2026 (aus 0.3-A übernommen):** Dabei werden Profilwerte eingetragen und eine Altersregel im Formular ausgewertet.

### 0.5.0 – Plätze und Gäste

**Ziel:** begrenzte Plätze mit einer Warteliste, deren Arbeitsweise der Veranstalter je Veranstaltung wählt (Entscheidung U-2), und Gastanmeldung mit E-Mail-Bestätigung (Entscheidung D1-5).

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.5-A | Plätze und Warteliste: Vergabe unter Gleichzeitigkeit, Platzzahl änderbar, Absage ohne Deadlock. Drei Modelle, je Veranstaltung wählbar (Entscheidung U-2): „Angebot mit Frist“ (die nächste Person bekommt ein Angebot, nimmt es im Portal an, sonst verfällt es; Verfall zu Beginn jeder Platzvergabe, ohne Abhängigkeit von der Zeitsteuerung), „sofort nachrücken“ (die nächste Person bekommt den Platz ohne Rückfrage) und „von Hand“ (die Verwaltung wählt, wer nachrückt). Dazu „keine Warteliste“ | E4: M4-04 bis M4-08, F4-02, F4-05, F4-09, F4-10, F4-11, F6-03 |
| 0.5-B | Gastanmeldung je Veranstaltung einschaltbar; Bestätigungsmail erneut anfordern; Bestätigung auch für Mitglieder geregelt; Token nicht im gespeicherten Mailtext | E4: M4-02, F4-01, F4-03, F4-04, F6-04, F6-09 |
| 0.5-C | Schutz der öffentlichen Formulare: Zähler ohne Lücke bei gleichzeitigen Anfragen, Grenzen je Empfängeradresse und Veranstaltung, keine Dubletten, Aufräumen unbestätigter Anmeldungen, keine Sperre der Bestätigung durch Dritte | E4: F4-08, F6-08, Z4-02 |

**Prüfung auf der Testseite:** Veranstaltung mit zwei Plätzen, vier Anmeldungen, ein Storno, das Angebot erreicht die nächste Person und wird im Portal angenommen; dasselbe je einmal mit den Modellen „sofort nachrücken“ und „von Hand“; eine Gastanmeldung mit Bestätigungslink.

**Ergänzt am 15.12.2026:** Der Betreiber möchte langfristig, dass ein Veranstalter ein eigenes Modell zusammenstellen kann. Die drei Modelle werden deshalb aus denselben Bausteinen gebaut (Reihenfolge, Angebot oder direkte Vergabe, Frist, wer auslöst); die freie Zusammenstellung selbst ist für die Zeit nach 1.0.0 vorgemerkt. Die Ersparnis, die Abschnitt 8.2 für eine einfache Warteliste nannte, entfällt.

### 0.6.0 – Verwalten

**Ziel:** Die Verwaltung kann im Alltag damit arbeiten.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.6-A | Listen für Personen und Anmeldungen mit Suche und Filtern; lesbare Detailansicht; auch für Mitarbeiter, die nur einer Veranstaltung zugewiesen sind; Namen unterliegen der Schutzstufe. Dazu eine Einstellung je Organisation, ob Mitarbeiter eigene Angaben und die des eigenen Kindes selbst ändern dürfen (Entscheidung vom 15.12.2026; Voreinstellung: nein) | E4: M6-02, M6-04, F6-07, F6-10, F6-11, F6-13, Z4-04 |
| 0.6-B | Anmeldungen prüfen, annehmen, ablehnen; Veranstaltung absagen, Termin verschieben | E4: M6-04, M4-08 |
| 0.6-C | CSV-Export bis 5.000 Zeilen mit vollständigem Formelschutz und Prüfung in einem Tabellenprogramm | E4: M5-07, M5-08, F5-14 |
| 0.6-D | Protokoll einsehen; Betriebsansicht für fehlgeschlagene und hängende Mails; Systemzustand vollständig | E4: M5-09, M6-05, F5-13, F6-14 |
| 0.6-E | Formular-Editor: Umsortieren durch Ziehen und Ablegen, zusätzlich zu Tastatur und Schaltflächen aus 0.3-F; mit Maus und Finger bedienbar, ohne dass die Tastaturbedienung leidet | Entscheidung U-4 vom 15.12.2026 |

**Prüfung auf der Testseite:** Ein Event Manager mit Zuweisung auf eine Veranstaltung findet eine Anmeldung, nimmt sie an, exportiert die Liste und öffnet sie in einem Tabellenprogramm.

### 0.7.0 – Datenschutz

**Ziel:** Auskunft, Löschung und Aufbewahrungsfristen funktionieren für alle Personengruppen.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.7-A | Auskunft und Löschung je Person als geprüfte Verwaltungsaktion (für Gäste und geteilte Familienadressen); festgelegter Löschumfang; keine internen Nummern in der Auskunft | E4: M5-05, F5-03, F5-04, F5-10 |
| 0.7-B | Aufbewahrungsfristen: Regeln nach Veranstaltungsende für Anmeldedaten, gespeicherte Mails und Protokoll, mit Voreinstellung je Organisation, abweichend einstellbar je Veranstaltung und mit dem Alter der Person als Merkmal (Entscheidung U-3 vom 15.12.2026); Oberfläche für Regeln und Sperren; Lauf ohne Abhängigkeit von der Zeitsteuerung. Der Entwurf der Regeln geht dem Betreiber vor Beginn von 0.7.0 zu | E4: M5-06, F5-01, F5-02 |
| 0.7-C | Datenschutztexte: Vorschlag für die Datenschutzerklärung im Plugin, Einwilligungstexte und Formularhinweise für orgavela.com, Dateninventar | E2: D1-7; E4: F5-20 |

**Prüfung auf der Testseite:** Auskunft und Löschung für ein Mitglied, ein Kind und einen Gast; eine Aufbewahrungsregel löscht die Daten einer abgelaufenen Testveranstaltung; eine Sperre verhindert das für eine Person.

### 0.8.0 (Beta 1) – Härtung

**Ziel:** Der Funktionsumfang ist vollständig; ab hier sind keine Änderungen am Datenbankschema mehr geplant.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.8-A | Sicherheits-Testsuite als fester Teil der CI: fremde Objekte, fremde Organisation, CSRF, XSS, SQL-Einschleusung, Massenzuweisung, CSV-Formeln, Token-Wiederverwendung, Rechteausweitung | M7-02 |
| 0.8-B | Große Testdatenbestände und Messung der Antwortzeiten. Zielgröße nach W-5: 10 Veranstaltungen mit je 500 Anmeldungen; gemessen wird mit dem Doppelten | M7-01 |
| 0.8-C | Aktualisierung von jeder Vorversion; unterbrochene Migration wird fortgesetzt | M7-03 |
| 0.8-D | Kompatibilität: WordPress 6.9 und aktuell, PHP 8.3 bis 8.5, MySQL 8.0, MariaDB 10.11, Browser | M7-04 |
| 0.8-E | Barrierefreiheit: automatische Prüfung in den Browser-Tests; Durchsicht mit Tastatur und Screenreader für Anmeldung, Fehlerfall, Portal, Editor und Listen | M7-05; E4: M6-09 |

Die Durchsicht mit einem Screenreader braucht einen Menschen. Nach Entscheidung W-4 vom 15.12.2026 prüfe ich automatisiert und über den Zugänglichkeitsbaum des Browsers und schreibe eine kurze Prüfliste; die Durchsicht mit dem Screenreader des eigenen Geräts macht der Betreiber oder eine Person seiner Wahl. Findet sie nicht statt, steht das als bekannte Grenze im Bericht zu 0.8.0.

### 0.9.0 (Beta 2) – Betriebsreife

**Ziel:** Die Testseite läuft so, wie später der echte Betrieb laufen soll.

| Paket | Inhalt | Herkunft |
|---|---|---|
| 0.9-A | Verlässliche Zeitsteuerung: regelmäßiger Aufruf über einen kostenlosen GitHub-Actions-Zeitplan oder eine Einstellung beim Hoster, Anzeige im Systemzustand. Vorher den Takt des Hosters über mindestens einen Tag messen. | E5: O04; E6 |
| 0.9-B | Mailversand über ein IONOS-Postfach (richtet der Betreiber ein); Zustellnachweis an ein eigenes Postfach | E5: O05 |
| 0.9-C | Sicherung, Wiederherstellung, Aktualisierung und Rückweg auf der Testseite geprobt | E5; R15 |
| 0.9-D | Dokumentation: Betreiberhandbuch, Dateninventar, Entwicklerdokumentation (Hooks, REST, Schema) | M7-06 |
| 0.9-E | Paket: `readme.txt`, Lizenzhinweise, Deinstallationsverhalten, reproduzierbarer Bau. Geeignet für WordPress.org; die Einreichung folgt als eigener Schritt direkt nach 1.0.0 (D1-3, ergänzt am 14.12.2026). | M7-07 |

### 1.0.0-rc und 1.0.0 – Freigabe

1. **Release-Kandidat:** nur noch Fehlerkorrekturen; Aktualisierung von Beta 2 getestet; alle Prüfungen aus Abschnitt 6.3 bestanden.
2. **Vollständiger Reset der Testseite** durch den Betreiber. Damit verschwinden alle Testdaten und alle Datenbankstände aus der Entwicklung.
3. **Neuinstallation von 1.0.0** über den regulären Weg und eine Kurzprüfung der Hauptabläufe.
4. **Entscheidung des Betreibers** über die öffentliche Nutzung.

### Nach 1.0.0 – Einreichung bei WordPress.org

**Entscheidung des Betreibers vom 14.12.2026:** Das langfristige Ziel ist, das Plugin im WordPress-Plugin-Verzeichnis zu veröffentlichen und damit Geld zu verdienen. Die Einreichung ist deshalb ein fester Schritt direkt nach 1.0.0 und nicht mehr nur eine Möglichkeit. D1-3 bleibt insoweit bestehen, als 1.0.0 selbst ohne Einreichung freigegeben wird.

| Paket | Inhalt | Voraussetzung |
|---|---|---|
| WP-A | Paket gegen die Richtlinien des Plugin-Verzeichnisses prüfen (unter anderem mit dem offiziellen Werkzeug „Plugin Check“); Befunde beheben | 1.0.0 freigegeben; 0.9-E erfüllt |
| WP-B | `readme.txt` in der Form des Verzeichnisses, Bildschirmfotos, Symbol und Banner | WP-A |
| WP-C | Einreichung zur Prüfung. Das Konto bei WordPress.org legt der Betreiber an, und er reicht selbst ein; ich bereite das Paket und die Angaben vor. | WP-A, WP-B |
| WP-D | Rückmeldungen der Prüfer umsetzen; Veröffentlichungsweg für spätere Versionen einrichten | WP-C |
| WP-E | Erlösmodell ausarbeiten. Entschieden ist die Richtung (W-6, 15.12.2026): kostenloses Grundplugin im Verzeichnis, kostenpflichtige Erweiterung im Abo. Entschieden ist auch (16.12.2026): ein einziger Preis für alle, kein eigener Preis für gemeinnützige Organisationen. Offen ist der Zuschnitt: welche Funktionen in die Erweiterung gehören, die Höhe des Preises und woran er sich bemisst (etwa an der Zahl der Veranstaltungen und Anmeldungen), Verkaufs- und Aktualisierungsweg außerhalb des Verzeichnisses. Dazu ein Vorschlag an den Betreiber | vor WP-C |

Die Einreichung ist kostenlos. Damit sie nach 1.0.0 nicht an Grundsätzlichem scheitert, gilt schon ab 0.2.0: Jede Version wird so gebaut, dass sie die Richtlinien des Verzeichnisses einhält (Lizenz GPL-kompatibel einschließlich aller mitgelieferten Bibliotheken, kein nachgeladener Code, vollständige Übersetzbarkeit, sauberes Deinstallieren). Die Prüfung mit „Plugin Check“ wird in 0.9-E einmal vorgezogen, damit Befunde vor 1.0.0 bekannt sind. Der Aufwand für WP-A bis WP-D ist nicht in den 90 bis 130 Sitzungen enthalten und wird nach 0.9.0 geschätzt.

**Ergänzt am 15.12.2026 (W-6):** Die Richtlinien des Verzeichnisses lassen ein kostenloses Plugin mit kostenpflichtiger Erweiterung zu, unter drei Bedingungen, die schon jetzt gelten: Das kostenlose Plugin enthält keine gesperrten oder nach einer Frist abgeschalteten Funktionen; kostenpflichtiger Code liegt in einem eigenen Plugin außerhalb des Verzeichnisses; und das Plugin aus dem Verzeichnis lädt weder die Erweiterung noch Aktualisierungen von fremden Servern nach. Ein Hinweis auf die Erweiterung ist erlaubt, solange er die Verwaltung nicht stört. Der Kern (Veranstaltungen, Anmeldung, Einwilligungen, Warteliste, Datenschutz) bleibt deshalb im kostenlosen Plugin vollständig; die Erweiterung bringt Zusätzliches. Zahlungen von Teilnehmenden (Antwort 8 in W-5) sind ein Kandidat dafür und kommen nach 1.0.0.

## 5. Was aus den bisherigen Paketen wird

Die bisherigen Paketnummern bleiben als Herkunftsangabe erhalten, damit jede Anforderung der Spezifikation auffindbar bleibt. Gezählt wird künftig nach den Paketen der Versionen (Abschnitt 4).

| Bisher | Urteil | Wohin |
|---|---|---|
| M0-01 bis M0-06 | 5 ÜBERNEHMEN, 1 ÜBERARBEITEN | 0.2.0 (Pakete D, E) |
| M1-01 bis M1-08 | 2 ÜBERNEHMEN, 6 ÜBERARBEITEN | 0.2.0 (E, F) |
| M2-01 bis M2-09 | 2 ÜBERNEHMEN, 7 ÜBERARBEITEN | 0.2.0 (G); die Bedienoberfläche dazu in 0.3.0 (D) |
| M2-10 Rechte-Testmatrix | NEU | 0.2.0 (H), wächst mit jeder Version |
| M3-01 bis M3-10 | 3 ÜBERNEHMEN, 7 ÜBERARBEITEN | 0.3.0 (A, B, E, F) |
| M4-01 bis M4-03, M4-09 | 2 ÜBERNEHMEN, 2 ÜBERARBEITEN | 0.4.0 (A); Gastbestätigung in 0.5.0 (B) |
| M4-04 bis M4-08 | 1 ÜBERNEHMEN, 4 ÜBERARBEITEN | 0.5.0 (A); Absage und Terminverschiebung in 0.6.0 (B) |
| M5-01 | ÜBERNEHMEN | 0.3.0 (E) |
| M5-02 bis M5-04 | 3 ÜBERARBEITEN | 0.4.0 (B, C) |
| M5-05, M5-06 | 2 ÜBERARBEITEN | 0.7.0 (A, B) |
| M5-07 bis M5-09 | 3 ÜBERARBEITEN | 0.6.0 (C, D) |
| M5-10 | ÜBERNEHMEN | Tests wandern mit den jeweiligen Paketen |
| M6-01 | ÜBERARBEITEN | 0.3.0 (C) |
| M6-02 bis M6-05 | 4 ÜBERARBEITEN | 0.3.0 (D, G), 0.4.0 (F), 0.6.0 (A, B, D) |
| M6-06, M6-08 | 2 ÜBERNEHMEN | 0.4.0 (D) |
| M6-07 | ÜBERARBEITEN | 0.4.0 (E), 0.5.0 (A) |
| M6-09 | ÜBERARBEITEN | in jeder Version (Prüfregel 6.1 Punkt 4), Abschluss in 0.8.0 (E) |
| M6-10 | ÜBERARBEITEN | Prüfung auf der Testseite je Version |
| M7-01 bis M7-05 | nicht begonnen | 0.8.0 |
| M7-06, M7-07 | nicht begonnen | 0.9.0 (D, E) |
| M7-08 | nicht begonnen | 1.0.0-rc und 1.0.0 |
| P4-01 bis P4-04 | ÜBERARBEITEN oder NEU | nach 1.0.0 (D1-1); ADR 311 und 312 in 0.3.0 (A) |
| O01 bis O12 | offen | 0.2.0 (B, C), 0.9.0 (A bis C); Zuordnung je Punkt in [E5](evaluation/E5_BETRIEB.md) |

**Zählmodell (gilt seit D3, geführt in [`status.json`](status.json) und im [Status](STATUS.md)):** Je Paket der Roadmap wird die erreichte Stufe geführt: *offen* → *auf `main`* (Pull Request gemergt, CI grün) → *gegengeprüft* (Zweitprüfung ohne hohen Befund) → *auf der Testseite bestätigt*. Eine Version ist fertig, wenn alle ihre Pakete die letzte Stufe haben. Ein Gesamtprozentsatz wird nicht ausgewiesen.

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
| VP1 | Versionsnummer, Tag und Paket stammen aus demselben Commit auf `main`; das Paket baut die CI | 0.2.0 |
| VP2 | CI vollständig grün auf diesem Commit (PHP 8.3–8.5, MySQL 8.0, MariaDB 10.11) | 0.2.0 |
| VP3 | Aktualisierung von der Vorversion getestet; vor jeder Migration auf der Testseite Sicherung und Rückspielprobe | 0.3.0 |
| VP4 | Alle Pakete der Version erfüllen 6.1 | 0.2.0 |
| VP5 | Keine offenen Befunde „hoch“ oder „kritisch“ in den gelieferten Abläufen | 0.2.0 |
| VP6 | Keine Datei, die auf Dreamloud zeigt oder zugreift (Workflows, Skripte, Tests, Paket); keine echten Personendaten; keine Zugangsdaten | 0.2.0 |

### 6.3 Zusätzliche Prüfungen vor 1.0.0

Die 18 bisherigen Freigabeprüfungen (R01–R18) bleiben inhaltlich erhalten. Sie werden den Versionen zugeordnet, damit nicht alles erst am Ende geprüft wird.

| Bisher | Inhalt | Neu | Wann |
|---|---|---|---|
| R01 Umfang | alle Muss-Funktionen, nichts Unfertiges als fertig bezeichnet | bleibt; Maßstab ist der Umfang aus D1 | 0.8.0 |
| R02 Quelle | freigegebener Commit ist derselbe in `main`, Paket und Installation | wird Prüfung VP1 jeder Version | ab 0.2.0 |
| R03 CI | alle Pflichtprüfungen grün | wird Prüfung VP2 jeder Version | ab 0.2.0 |
| R04 Schema | Neuinstallation, Aktualisierung, Wiederherstellung | VP3 je Version; vollständige Matrix in 0.8-C | ab 0.3.0 |
| R05 Organisation und Rechte | keine Umgehung über Organisations-, Objekt- oder Feldgrenzen | Rechte-Testmatrix (0.2-H) wächst mit; Sicherheits-Testsuite in 0.8-A | ab 0.2.0 |
| R06 Anmeldungen | Erwachsene, Gäste, Vertretung, Verwaltung, Einwilligung | Prüfung auf der Testseite in 0.4.0 und 0.5.0 | 0.4.0, 0.5.0 |
| R07 Plätze | Reihenfolge, Sperre, letzter Platz, Verfall, 50 gleichzeitige Anfragen | bleibt; der vorhandene Lasttest wird Teil der CI für alle Kombinationen | 0.5.0 |
| R08 Mail und Hintergrundaufgaben | sichere Zeitsteuerung, nachgewiesener Empfang, Wiederholung nach Absturz | geteilt: Warteschlange 0.2-F, Mail 0.4-C, Betrieb 0.9-A und 0.9-B | 0.2.0 bis 0.9.0 |
| R09 Minderjährige | P4 vollständig oder ausdrücklich eingegrenzt | **geschärft:** Eingrenzung nach D1-1 (Eltern melden Kinder über das eigene Konto an; Altersregeln nach ADR 311 und 312). Geprüft wird genau dieser Umfang. | 0.4.0 |
| R10 Datenschutz | Auskunft, Löschung, Fristen, Sperre, Hinweistexte | bleibt | 0.7.0 |
| R11 Sicherheit | keine kritischen oder hohen Befunde, Bedrohungsmodell, Nachtest | bleibt; zusätzlich unabhängige Zweitprüfung je Version | 0.8.0 und Freigabe |
| R12 Barrierefreiheit | WCAG 2.2 AA als Grundniveau, mobil, Screenreader | Grundregeln je Version; Durchsicht in 0.8-E | 0.8.0 |
| R13 Leistung | großer Datenbestand, festgelegte Antwortzeiten | **angepasst:** Messung mit 100 und 10.000 Personen ist Pflicht; 100.000 Personen wird gemessen und dokumentiert, sperrt aber nicht (eine Organisation, Entscheidung D1-2) | 0.8.0 |
| R14 Kompatibilität | WordPress, PHP, Datenbanken, Browser | bleibt | 0.8.0 |
| R15 Rückweg | Aktualisierung und Rückweg von GitHub zu IONOS, Wiederherstellung der Datenbank | bleibt | 0.9.0 |
| R16 Paket | reproduzierbares, lizenzklares Paket | bleibt; geeignet für WordPress.org, Einreichung direkt nach 1.0.0 (D1-3, ergänzt am 14.12.2026) | 0.9.0 |
| R17 Betrieb und Recht | Schutz der Testseite, Mail, Datenschutz, Zuständigkeit, Überwachung | bleibt; Datenschutztexte nach D1-7 | 0.9.0 |
| R18 Freigabeentscheidung | Beta, Release-Kandidat, stabile Version, begründetes Ja | bleibt | Freigabe |
| – | **neu: vollständiger Reset der Testseite vor öffentlicher Nutzung**, danach Neuinstallation von 1.0.0 und Kurzprüfung | **R19** | Freigabe |

Zwei Anpassungen (R09 und R13) verändern den Maßstab. Sie folgen aus den Entscheidungen D1-1 und D1-2 und sind mit D3 bestätigt.

Es bleibt dabei: Bei einer nicht bestandenen Pflichtprüfung gibt es keine Freigabe. Ausnahmen gibt es nur durch eine benannte, begründete Entscheidung des Betreibers, nie stillschweigend.

## 7. Repository und Arbeitsweise

Das Zielbild steht in [E1](evaluation/E1_REPO_ORGANISATION.md), Abschnitt 3. Die Umsetzung folgt der Aufräumliste dort und verteilt sich so:

| Schritt | Inhalt | Wann | Voraussetzung |
|---|---|---|---|
| 1 | Archiv-Tags setzen, PR 81 übernehmen, alte Pull Requests schließen (E4, Abschnitt 6.3) | sofort nach D2 | Zustimmung D2 |
| 2 | `main` absichern: Pflichtprüfungen, Geheimnis-Scan, Dependabot, private Schwachstellenmeldung (A-01, A-02) | 0.2.0 | Zustimmung D2 |
| 3 | Installationsweg und alten Repository-Namen korrigieren (A-03, A-04) | 0.2.0 | Zugangsdaten im jetzigen Repository (Frage an den Betreiber) |
| 4 | Backup-Pipeline entfernen, Branches aufräumen, ein CI-System (A-06, A-08, A-09, A-10) | 0.2.0 | Zustimmung D2 |
| 5 | Versionierung, Tags, Paket aus der CI, Änderungsprotokoll (A-13); Standarddateien (A-14) | 0.2.0 | – |
| 6 | Planquellen ablösen, Meilensteine und Issues anlegen, `AGENTS.md` neu fassen (A-11, A-12) | erledigt am 14.12.2026 | Freigabe der Roadmap |
| 7 | ADR 311 und 312 in die Spezifikation auf `main` (A-15) | erledigt mit Paket 0.3-A | – |

**Arbeitsweise ab 0.2.0:** kurze Branches von `main`, ein Pull Request je Paket, Pflicht-CI, Zusammenführen als ein Commit, Branch wird danach gelöscht. Ein Issue je Paket, ein Meilenstein je Version. Entscheidungen des Betreibers stehen in [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md). Das Arbeitsprotokoll in der früheren Form endet mit D3 und liegt im [Archiv](archive/2026/README.md); an seine Stelle treten Issues, Pull Requests, das Änderungsprotokoll und für die Testseite die Abnahmeberichte unter `docs/operations/`.

## 8. Entscheidungen des Betreibers

Getroffene Entscheidungen stehen mit Datum in [ENTSCHEIDUNGEN.md](ENTSCHEIDUNGEN.md): D1 (Umfang), D2 (Aufräumen und Integrationsweg) und D3 (Freigabe dieser Roadmap) sind entschieden, seit dem 15.12.2026 auch die Fragen U-1 bis U-4 und W-1 bis W-6. Dieser Abschnitt hält fest, was daraus für den Plan folgt. Was weiterhin offen ist, steht in ENTSCHEIDUNGEN.md, Abschnitt 3; solange eine Frage offen ist, plane ich mit der Empfehlung und kennzeichne das Ergebnis als Annahme.

### 8.1 Was entschieden ist und wo es wirkt

| Frage | Entscheidung vom 15.12.2026 | Wirkt in |
|---|---|---|
| U-4 Formular-Editor | Ziehen und Ablegen soll kommen; der Editor muss sehr benutzerfreundlich sein | 0.3-F (Tastatur und Schaltflächen), 0.6-E (Ziehen und Ablegen) |
| W-1 Widerruf einer Pflichteinwilligung | Vorschlag angenommen: Anmeldung bleibt, Hinweis an die Organisation, Bestätigung an die Person | 0.4-B |
| U-2 Warteliste | Ja, als mehrere Modelle zur Wahl; langfristig ein eigenes Modell des Veranstalters | 0.5-A; freie Zusammenstellung nach 1.0.0 |
| U-1 Export im Hintergrund | Nein | 0.6-C bleibt beim direkten Export bis 5.000 Zeilen |
| U-3 Aufbewahrungsfristen, W-2 Umfang einer Löschung, W-3 juristische Prüfung | Dem Assistenten überlassen, mit Entwurf an den Betreiber; anpassbar je Organisation, Veranstaltung und Alter | 0.7-A, 0.7-B, 0.7-C |
| W-4 Durchsicht mit Screenreader | Dem Assistenten überlassen | 0.8-E |
| W-5 Die zehn Fragen zum Einsatz | beantwortet, siehe 8.4 | Reihenfolge bleibt; Zielgrößen in 0.8-B |
| W-6 Erlösmodell | Verkauf als Abo für mehr Funktionen | „Nach 1.0.0“, WP-E |

### 8.2 Umfang: vier Stellschrauben

Die Tabelle zeigt, was empfohlen war und was entschieden ist. Zwei Empfehlungen sind angenommen, zwei Entscheidungen vergrößern den Umfang.

| Nr. | Frage | Empfehlung | Entscheidung | Folge für den Aufwand |
|---|---|---|---|---|
| U-1 | Export großer Datenmengen im Hintergrund (über 5.000 Zeilen) in 1.0.0? | Nein | **Nein** | Ersparnis von 2 bis 3 Sitzungen bleibt |
| U-2 | Warteliste mit Angeboten und Fristen in 1.0.0? | abhängig von Frage 7 | **Ja, mit drei wählbaren Modellen** | keine Ersparnis; 0.5-A wächst um geschätzt 2 bis 4 Sitzungen |
| U-3 | Aufbewahrungsfristen: frei einstellbare Regeln oder ein fester, einfacher Satz? | einfacher Satz | **Voreinstellung je Organisation, abweichend je Veranstaltung, Alter als Merkmal** | die Ersparnis von 2 bis 4 Sitzungen entfällt etwa zur Hälfte |
| U-4 | Formular-Editor mit Ziehen und Ablegen? | nur Tastatur und Schaltflächen, Ziehen später | **Ziehen und Ablegen kommt**, als eigenes Paket 0.6-E | 1 bis 2 Sitzungen zusätzlich in 0.6.0 |

Zusammen liegt der Gesamtaufwand damit eher in der oberen Hälfte der Spanne von 90 bis 130 Sitzungen. Die Zahlen bleiben Schätzungen.

### 8.3 Weitere Entscheidungen

| Nr. | Frage | Entscheidung |
|---|---|---|
| W-1 | Was bewirkt der Widerruf einer Pflichteinwilligung? | Die Anmeldung bleibt bestehen, die Organisation erhält einen Hinweis und entscheidet; die Person erhält eine Bestätigung des Widerrufs. |
| W-2 | Was umfasst eine Löschung? | Dem Assistenten überlassen. Geplant wie vorgeschlagen: Profil, Kontaktadresse, Antworten und gespeicherte Mails werden gelöscht; Anmeldungen bleiben als anonyme Zählzeile für die Statistik; Einwilligungsnachweise bleiben für die gesetzliche Nachweisfrist gesperrt erhalten (E4, F5-03). Der Betreiber sieht das im Entwurf vor 0.7.0. |
| W-3 | Sollen die Datenschutztexte juristisch geprüft werden? | Dem Assistenten überlassen. Ich schreibe die Texte (D1-7) und beauftrage keine Prüfung, weil sie Geld kosten kann. Die Texte sagen, dass sie keine Rechtsberatung sind. Vor dem ersten echten Einsatz mit Gesundheitsangaben Minderjähriger empfehle ich dem Betreiber eine Prüfung durch eine Fachperson; ob sie stattfindet, entscheidet er. |
| W-4 | Wer führt die Durchsicht mit einem Screenreader durch? | Dem Assistenten überlassen. Automatische Prüfung und Durchsicht des Zugänglichkeitsbaums durch mich; die Durchsicht mit einem wirklichen Screenreader nach einer kurzen Prüfliste durch den Betreiber oder eine Person seiner Wahl (0.8-E). |
| W-6 | Womit soll das Plugin Geld verdienen? | Verkauf als Abo für mehr Funktionen. Passend zu den Richtlinien von WordPress.org: kostenloses, vollständig benutzbares Grundplugin im Verzeichnis und kostenpflichtige Erweiterung außerhalb (siehe „Nach 1.0.0“). Der Zuschnitt folgt mit WP-E. |

### 8.4 Die Antworten zum Einsatz (W-5) und was sie für den Plan bedeuten

| Nr. | Antwort | Folge |
|---|---|---|
| 1 | Erprobt wird zuerst an einer Jugendorganisation und ihrer Jugendfreizeit. | Der Ablauf „Eltern melden ihr Kind an“ (D1-1) ist der wichtigste Hauptablauf; die Prüfungen auf der Testseite stellen ihn voran. |
| 2 | Bis zu 10 Veranstaltungen mit je bis zu 500 Anmeldungen. | Zielgröße für 0.8-B; der direkte Export genügt (U-1). Die Größe kann später Preisstufen bestimmen (WP-E). |
| 3 | Minderjährige von 12 bis 18 Jahren; das Produkt soll für jede Altersstruktur passen. | Regeln zu Geburtsdatum und Alter bleiben je Veranstaltung einstellbar und werden nicht auf diese Spanne zugeschnitten. |
| 4, 5 | Der Veranstalter wählt Angaben und Einwilligungen aus einer großen Auswahl, auch Gesundheits- und Ausweisangaben. | 0.3-E liefert eine Auswahl vorbereiteter Profilfelder und Einwilligungstexte, die der Veranstalter übernimmt und anpasst; die Schutzstufen „sensibel“ und „medizinisch“ werden im ersten Einsatz wirklich gebraucht. |
| 6 | Drei bis vier Personen in der Verwaltung. | Die Regeln, die einen zweiten Verwalter verlangen, sind dort erfüllbar; für kleinere Vereine kommt die Einstellung in 0.6-A. |
| 7 | Wartelisten und begrenzte Plätze sind sehr wichtig. | U-2: 0.5.0 bleibt in vollem Umfang und wächst um die wählbaren Modelle. |
| 8 | Zahlungen später über die Website, Weg noch offen. | Nicht in 1.0.0. Kandidat für die kostenpflichtige Erweiterung. |
| 9 | Kein Wunschtermin. | Die Reihenfolge der Versionen bleibt; Gründlichkeit geht vor Tempo. |
| 10 | Andere Organisationen sollen das Plugin nutzen. | Nichts wird auf die erste Organisation zugeschnitten. Eine Organisation je Installation (D1-2) bleibt für 1.0.0. |

## 9. Was mit der Freigabe geschehen ist

| Nr. | Schritt | Stand am 14.12.2026 |
|---|---|---|
| 1 | Roadmap als einzige Planquelle; die bisherigen Plandateien und das Arbeitsprotokoll nach `docs/archive/2026/` | erledigt |
| 2 | Zählmodell aus Abschnitt 5 statt „62 von 71 implementiert“ | erledigt: [`status.json`](status.json), daraus erzeugt [STATUS.md](STATUS.md) |
| 3 | Status und Abnahmematrix auf die Prüfregeln aus Abschnitt 6 umgestellt | erledigt: Abschnitte „Prüfungen je Version“ und „Prüfungen vor 1.0.0“ im Status |
| 4 | GitHub-Meilensteine je Version und ein Issue je Paket | Meilensteine für alle Versionen; Issues für die Pakete der jeweils nächsten Version. Die Befunde der Evaluation bleiben in den Strang-Dokumenten und werden im Issue des Pakets genannt, das sie behebt. |
| 5 | `AGENTS.md` neu gefasst | erledigt; die Schutzregeln gelten unverändert |

## Grenzen

- **Aufwände sind Schätzungen** aus Codelektüre und Probe-Zusammenbau, keine Messwerte.
- **Browser-Tests wurden in der Evaluation nicht ausgeführt.** Aussagen zu Oberfläche und Barrierefreiheit beruhen auf Code und CSS.
- **Die zehn Fragen zum tatsächlichen Einsatz** ([E2](evaluation/E2_SCOPE.md), Abschnitt 6) sind seit dem 15.12.2026 beantwortet (Abschnitt 8.4). Die Antworten sind Stichworte; wo ich sie ausgelegt habe (drei Modelle der Warteliste, Zuschnitt der Aufbewahrungsregeln, Zuschnitt des Erlösmodells), steht es als Vorschlag da und kann vom Betreiber geändert werden.
- **Rechtliche Fragen** (Einwilligungen, Minderjährige, Aufbewahrungsfristen) kann ich fachlich einordnen und in Texte fassen, aber nicht rechtsverbindlich beantworten.
