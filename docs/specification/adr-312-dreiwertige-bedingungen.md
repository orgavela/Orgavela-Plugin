# ADR 312 – Bedingungen kennen „unbekannt“; das Geburtsdatum ist ein geschütztes Profilfeld

**Status:** Angenommen am 12. Oktober 2026 für Altersregeln; mit Roadmap-Paket 0.3-A am 15. Dezember 2026 nach `main` übernommen und dabei auf alle Bedingungen ausgedehnt (Abschnitt „Stand der Übernahme“).
**Datum dieser Fassung:** 15. Dezember 2026, nach der Zweitprüfung des Pakets ergänzt
**Vorgänger:** Phase 3 (ADR 310), [ADR 311](adr-311-altersregeln-sicher-ablehnen.md)
**Scope:** Die Auswertung von Bedingungen (M3-03) und die Definition des Profilfelds `date_of_birth` (M3-01). Das Datenmodell bleibt unverändert.
**Auslöser:** Prüfbericht zu P4 und Evaluation E4 (F3-09, F3-13, P4-F04, P4-F11).

## Kontext

Bedingungen lassen sich mit „alle“, „eines von“ und „nicht“ verknüpfen. Eine Bedingung über einen Wert, den es nicht gibt, ist weder wahr noch falsch: Sie ist unbekannt. Die frühere Auswertung kannte nur wahr und falsch und machte aus „nicht (falsch)“ ein „wahr“. So wurde aus einer fehlenden Angabe eine erfüllte Bedingung.

Das Geburtsdatum ist dabei ein besonderes Feld: Altersregeln verlassen sich darauf. Es darf nicht wie ein gewöhnliches Profilfeld mit den üblichen Voreinstellungen angelegt werden.

## Entscheidung

1. Die Auswertung einer Bedingung hat drei Ergebnisse: wahr, falsch, unbekannt. Nach außen gilt eine Bedingung nur dann als erfüllt, wenn sie gesichert wahr ist. Unbekannt zählt wie nicht erfüllt.
2. „Nicht (unbekannt)“ bleibt unbekannt. „Alle“ ist falsch, sobald ein Teil falsch ist, und sonst unbekannt, sobald ein Teil unbekannt ist. „Eines von“ ist wahr, sobald ein Teil wahr ist, und sonst unbekannt, sobald ein Teil unbekannt ist. Eine fehlende Angabe kann durch Verneinen nicht zu einer erfüllten Bedingung werden.
3. `age_lt_at` und `age_gte_at` sind nur für das Profilfeld `date_of_birth` und den Beginn der Veranstaltung zulässig. Alles andere wird beim Prüfen der Bedingung abgelehnt, also vor dem Speichern und Veröffentlichen.
4. Das Profilfeld mit dem Schlüssel `date_of_birth` ist ein Datum, das weder die Person noch eine Vertretung ändern darf. Beim Anlegen müssen beide Einstellungen ausdrücklich auf „nein“ stehen; die Voreinstellung, nach der eine Person ihre Felder ändern darf, genügt nicht. Für alle anderen Profilfelder bleibt es bei den Voreinstellungen.
5. Der Dienst, der eine Altersregel verwendet, prüft zusätzlich das tatsächlich gespeicherte Feld: Schlüssel, Typ und die beiden Einstellungen (ADR 311 Nummer 2).
6. Es gibt keine eingebaute Altersgrenze und keine automatisch erteilten Vertretungsrechte. Gleiche E-Mail-Adressen belegen keine Verwandtschaft.

## Stand der Übernahme nach `main` (Paket 0.3-A)

Umgesetzt und getestet sind die Nummern 1 bis 4 und 6. Nummer 5 ist für das Veröffentlichen eines Formulars umgesetzt; die Prüfung bei jeder Auswertung für eine Anmeldung folgt mit Version 0.4.0.

Gegenüber der Fassung vom Oktober geändert:

- **„Unbekannt“ gilt für jede Bedingung, nicht nur für das Alter.** Fehlt der Wert, den eine Bedingung vergleicht (kein Eintrag, leerer Text, leere Auswahl), ist jeder Vergleich unbekannt: gleich, ungleich, größer, kleiner, enthalten, nicht enthalten, vor und nach einem Datum. Bisher ergab „ungleich“ auf einen fehlenden Wert „falsch“ und „nicht gleich“ dagegen „wahr“. Nur die beiden Fragen „ist vorhanden“ und „ist leer“ bleiben zweiwertig; mit ihnen sagt eine Regel ausdrücklich, was bei einer fehlenden Angabe gelten soll (F3-09).
- **Werte, die sich nicht vergleichen lassen, sind unbekannt.** Ein Größenvergleich mit einem gespeicherten Wert, der keine Zahl ist, und ein Datumsvergleich mit einem gespeicherten Wert, der kein gültiges Datum ist, ergeben nicht mehr „falsch“. Zahlen werden nach ihrem Betrag verglichen: Das gespeicherte „12,500000“ ist gleich 12,5.
- **Der Vergleichswert muss zum Operator passen.** „Kleiner als“ braucht eine Zahl, „vor dem“ ein gültiges Datum, eine Altersregel eine ganze Zahl von 0 bis 150, „enthalten in“ eine Liste mit höchstens 100 Einträgen. Jeder Vergleichswert darf, als JSON geschrieben, höchstens 1000 Byte lang sein; eine lange Liste langer Texte stößt deshalb früher an diese Grenze als an die 100 Einträge. Eine Bedingung, die dagegen verstößt, wird nicht gespeichert.
- **Eine Bedingung darf aus einem einzelnen Vergleich bestehen.** Sie muss nicht in eine Gruppe verpackt werden.
- **„Enthalten in“ arbeitet mit Mehrfachauswahlen.** Hat die Person mehrere Werte gewählt, ist die Bedingung erfüllt, wenn einer davon in der Liste steht.
- **Die Sperre aus Nummer 4 gilt für das Profilfeld, nicht für ein Feld eines Formulars.** Ein Anmeldeformular darf ein eigenes Feld mit dem Schlüssel `date_of_birth` haben, das die anmeldende Person ausfüllt. Dieses Feld ist nicht das Geburtsdatum des Profils, und keine Altersregel liest es (P4-F04).
- **Fehlende Einstellungen zählen nicht als „nein“.** Wer `date_of_birth` anlegt und eine der beiden Einstellungen weglässt, bekommt eine Ablehnung und kein stillschweigend geschütztes oder ungeschütztes Feld (P4-F11).

Grenzen, die für jede Bedingung gelten: höchstens 8 Verschachtelungen (also neun Ebenen von der äußersten Gruppe bis zum innersten Vergleich), 100 Knoten, 25 Teile je Gruppe.

Nach der unabhängigen Zweitprüfung des Pakets geschärft (Bericht: [`docs/operations/zweitpruefung-0.3.0.md`](../operations/zweitpruefung-0.3.0.md), Befunde N-03 und N-10):

- **Werte verschiedener Art sind nicht „ungleich“, sondern unbekannt.** Vergleicht eine Bedingung einen gespeicherten Text mit einer Zahl oder ein Ja/Nein mit etwas anderem, sind „gleich“, „ungleich“, „enthalten in“ und „nicht enthalten in“ unbekannt. Vorher war „gleich“ falsch und die Verneinung damit wahr. Dasselbe gilt für eine Auswahl, die nur aus leeren Einträgen besteht: Sie zählt als fehlend.
- **Als Zahl gilt nur, was wie eine Zahl geschrieben ist.** Verglichen wird als Zahl nur eine Zahl selbst oder ein Text in der Form, in der das Plugin Zahlen speichert: Ziffern, höchstens 13 vor und 6 nach dem Punkt. Texte wie „01234“, „1e2“ oder „ 12“ sind keine Zahlen und werden nicht mehr mit 1234, 100 oder 12 gleichgesetzt.

Eine Auswahl, in der derselbe Wert zweimal vorkommt, wird weiterhin abgelehnt; „1“ und „01“ sind dabei jetzt zwei verschiedene Werte (N-08). Eine Zahl wird mit allen angegebenen Stellen gespeichert oder abgelehnt, nicht mehr stillschweigend gerundet (N-09).

## Kompatibilität

Eine Migration gibt es nicht. Auf `main` gab es vor diesem Paket weder Formulare noch Profilfelder.

## Nachweise

- `tests/Unit/M3DomainTest.php`: fehlende und ungültige Geburtsdaten unter „nicht“, „alle“ und „eines von“; Altersgrenzen am Tag der Veranstaltung in drei Zeitzonen und am 29. Februar; fehlender oder ungültiger Beginn und fehlende Zeitzone; alle Operatoren auf fehlende Werte; Typen der Vergleichswerte; Grenzen für Tiefe und Umfang; die Regeln für `date_of_birth`; Werte verschiedener Art; unmögliche Geburtsjahre; Beginn und Zeitzone an ihren Grenzen.
- `tests/Integration/M3ProfileFormTest.php`: Anlegen von `date_of_birth` über den Dienst mit echten Rollen; Veröffentlichen eines Formulars mit Altersregel bei fehlendem, ungeschütztem, stillgelegtem und fremdem Feld; ein mögliches und ein unmögliches Geburtsdatum; ein Mitarbeiter, der die Person selbst oder ihre Vertretung ist.

## Was diese Entscheidung nicht leistet

Sie prüft keine Altersnachweise, speichert keinen Prüfstatus und kennt keine Altersklassen. Das sind die Funktionen aus ADR 313 und 314 des alten Entwicklungszweigs; sie gehören nach der Betreiberentscheidung D1-1 nicht zu 1.0.0.

## Umkehr

Die Entscheidung lässt sich mit einem weiteren ADR ändern. Die Regel, dass „unbekannt“ nie Zugang gibt, schützt Minderjährige; eine Lockerung braucht die Zustimmung des Betreibers (AGENTS.md, Schutzregel 5).
