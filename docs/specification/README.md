# Spezifikationsquellen

Diese Dokumente bilden gemeinsam die Grundlage für UOP Core.

## Verbindliche Rangfolge

1. **Phase 3 – Specification Freeze und Implementierungsplan**
2. **Phase 2 – Implementierungsreife V1-Spezifikation**
3. **Phase 1 – Produkt-, Technik- und Entwicklungsstrategie**

Bei Widersprüchen gilt immer das Dokument mit der höheren Priorität.

- Phase 1 liefert Produkt-, Markt- und Architekturhintergrund.
- Phase 2 definiert die ausführliche technische V1-Spezifikation.
- Phase 3 korrigiert und ergänzt Phase 2 verbindlich und enthält Milestones, Issues und Release-Gates.

## Implementierungsgrenze

Die Entwicklung beginnt ausschließlich mit Milestone 0 und Milestone 1. Alte Phase-1-Vorschläge dürfen den in Phase 2 und Phase 3 reduzierten Core-V1-Scope nicht wieder erweitern.

Tasks, Payments, Documents, Signatures, Check-in, Offline, SMS, WhatsApp und der Automation Builder gehören nicht zu Core V1.

## Ergänzende Entscheidungen (ADR)

Änderungen an Datenmodell, Berechtigungsprüfung, Ereignisvertrag und den übrigen in Phase 3 (ADR 310) eingefrorenen Punkten werden als eigenes Dokument festgehalten.

- [ADR 311 – Altersregeln lehnen im Zweifel ab](adr-311-altersregeln-sicher-ablehnen.md)
- [ADR 312 – Bedingungen kennen „unbekannt“; das Geburtsdatum ist ein geschütztes Profilfeld](adr-312-dreiwertige-bedingungen.md)
- [ADR 315 – Eigene Rechte für das Ändern von Anmeldungen und für Einwilligungen; Regeln der Berechtigungsprüfung](adr-315-rechte-und-zugangswege.md)
- [ADR 316 – Sprache, Aufräumen beim Deaktivieren, Löschen des Plugins und die Regel „richtig ohne pünktliche Hintergrundläufe“](adr-316-sprache-deinstallation-hintergrundlaeufe.md)
- [ADR 317 – Veranstaltungen: ein Beitrag für den Text, eigene Rechte, Einstellungen, Termine und Zeiten](adr-317-veranstaltungen.md)
- [ADR 318 – REST-Schnittstelle: eine Stelle für alle Adressen, ein Fehlervertrag, strenge Anfragen](adr-318-rest-schnittstelle.md)
- [ADR 319 – Verwaltung von Personen: eine Seite, Name und Adresse als Felder, Konten, Zuständigkeiten und Vertretung](adr-319-verwaltung-von-personen.md)
- [ADR 320 – Profilfelder und Einwilligungstexte verwalten: zwei Seiten, Schutzstufe als Grenze, Versionen, die sich nie ändern, und eine vorbereitete Auswahl](adr-320-profilfelder-und-einwilligungstexte.md)
- [ADR 321 – Formular-Editor: eine Seite ohne Skripte, leerer Entwurf, Vergleiche, die zum Typ passen, Meldungen an der Eingabe und Umsortieren mit der Tastatur](adr-321-formular-editor.md)
- [ADR 322 – Ein Menü mit Übersicht, Rollen von WordPress, die den Zuständigkeiten folgen, Rückfragen vor dem Wegnehmen, Meldungen mit Siegel](adr-322-menue-rollen-und-rueckfragen.md)

ADR 313 und 314 (Altersnachweise und Vertretung Minderjähriger) liegen auf alten Entwicklungszweigen. Sie gehören nach der Betreiberentscheidung D1-1 nicht zu 1.0.0 und sind nicht nach `main` übernommen.
