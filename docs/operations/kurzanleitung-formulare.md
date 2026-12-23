# Kurzanleitung: Formulare

**Gilt ab** Version 0.3.0 (Roadmap-Paket 0.3-F). Hintergrund und Regeln: [ADR 321](../specification/adr-321-formular-editor.md), [ADR 311](../specification/adr-311-altersregeln-sicher-ablehnen.md) und [ADR 312](../specification/adr-312-dreiwertige-bedingungen.md).

Ein Formular ist das, was jemand bei einer Anmeldung ausfüllt. Auf der Seite **„Formulare“** im Menü „OrgaVela“ der Verwaltung ([Kurzanleitung Übersicht](kurzanleitung-uebersicht.md)) wird es angelegt, Feld für Feld zusammengestellt und veröffentlicht. Welches Formular eine Veranstaltung verwendet, steht auf der Seite „Anmeldung und Termine“ der Veranstaltung ([Kurzanleitung Veranstaltungen](kurzanleitung-veranstaltungen.md)). Ausgefüllt wird ein Formular erst mit der Anmeldung (Version 0.4.0).

Die Seite kommt ohne Skripte aus. Jeder Schritt ist eine Schaltfläche, alles ist mit der Tastatur erreichbar, und nach einem Schritt steht die Seite an der Stelle, um die es ging.

## Wer das darf

| Wer | Formulare |
|---|---|
| Administrator der Website | alles |
| Organisationsleitung | alles |
| Veranstaltungsleitung | alles |
| Mitarbeit, Lesezugriff | nichts; die Seite steht nicht im Menü |
| Konto, dem jemand die WordPress-Rolle einer Leitung von Hand gegeben hat, ohne gültige Zuständigkeit im Plugin | nichts; die Seite steht im Menü und zeigt kein Formular |

Das Konto braucht die Zuständigkeit im Plugin (Seite „Personen“). Die gleichnamige Rolle in WordPress bekommt es mit der Zuständigkeit von selbst. Wer ein Formular nicht verwalten darf, bekommt für jedes Formular dieselbe Antwort: „Dieses Formular ist nicht verfügbar.“

## Ein Formular anlegen

1. „Formulare“ öffnen. Unter der Liste steht „Formular anlegen“.
2. **Titel** eingeben, zum Beispiel „Anmeldung Sommerfreizeit“. Der Titel ist eine Zeile mit höchstens 191 Zeichen.
3. **Verwendung** wählen: „Anmeldung zu einer Veranstaltung“ oder „Die Organisation, ohne Veranstaltung“. Nur ein Formular für Veranstaltungen kann ein Feld abhängig vom Alter zu Beginn der Veranstaltung zeigen. Die Verwendung lässt sich später nicht ändern.
4. **Schlüssel** nur eintragen, wenn ein Programm das Formular unter einem bestimmten Namen ansprechen soll. Bleibt er leer, bildet die Seite ihn aus dem Titel. Er lässt sich später nicht ändern.
5. „Formular jetzt anlegen“. Das Formular hat danach einen leeren Entwurf.

## Felder hinzufügen

Auf der Seite des Formulars steht unter der Liste der Felder „Feld hinzufügen“.

| Typ | Wofür |
|---|---|
| Eine Zeile Text, Mehrere Zeilen Text | freie Antworten |
| E-Mail-Adresse, Telefonnummer | Kontaktangaben |
| Zahl, Datum | Angaben, mit denen sich vergleichen lässt |
| Auswahl aus einer Liste, Auswahl einer Möglichkeit | genau eine von mehreren Möglichkeiten |
| Auswahl mehrerer Möglichkeiten | beliebig viele von mehreren Möglichkeiten |
| Ja oder nein | ein Kästchen zum Ankreuzen |
| Einwilligung | Zustimmung zu einem Einwilligungstext der Organisation |

- Die **Bezeichnung** ist die Frage, die die Person am Feld sieht.
- Ein Typ mit Auswahl braucht **Auswahlmöglichkeiten**, eine je Zeile, höchstens 100.
- Ein Feld vom Typ **Einwilligung** nennt den Einwilligungstext, dem die Person zustimmt. Zur Wahl stehen die aktiven Einwilligungstexte mit einer veröffentlichten Version; angelegt werden sie auf der Seite „Einwilligungstexte“ ([Kurzanleitung](kurzanleitung-profilfelder-einwilligungen.md)). Ein Formular fragt jeden Einwilligungstext einmal ab.
- Der **Typ** und der **Schlüssel** eines Feldes lassen sich später nicht ändern. Für einen anderen Typ wird das Feld entfernt und neu hinzugefügt.
- Ein neues Feld steht am Ende. Ein Formular hat höchstens 100 Felder.

Die Felder eines Formulars sind eigene Fragen des Formulars. Eine Verbindung zu den Profilfeldern der Organisation gibt es in dieser Version nicht; ob und wie eine Antwort ins Profil der Person übernommen wird, wird mit der Anmeldung (Version 0.4.0) festgelegt.

## Reihenfolge ändern

- In der Liste der Felder verschieben „Nach oben“ und „Nach unten“ ein Feld um eine Stelle. Danach sagt die Seite, an welcher Position das Feld jetzt steht, und bleibt bei diesem Feld.
- Auf der Seite eines Feldes bringt „Feld verschieben an Position“ es in einem Schritt an eine gewählte Stelle.

Ziehen mit der Maus oder dem Finger gibt es noch nicht; es kommt mit einem späteren Paket (Roadmap 0.6-E) zusätzlich zu diesen Schaltflächen.

## Ein Feld nur unter einer Bedingung zeigen

Auf der Seite eines Feldes steht „Wann das Feld gezeigt wird“:

- **Immer.**
- **Abhängig von der Antwort auf ein anderes Feld dieses Formulars**, zum Beispiel „Welche Allergien?“ nur, wenn „Hat Allergien“ angekreuzt ist. Die Vergleiche stehen in Gruppen nach dem Typ, für den sie gedacht sind: „ist kleiner als“ gibt es nur für eine Zahl, „liegt vor“ nur für ein Datum. Ein Datum wird als `2031-07-15` oder `15.07.2031` eingegeben, eine Zahl ohne Tausendertrennzeichen (`1200` oder `12,5`), eine Auswahlmöglichkeit genau so, wie sie im Feld steht. Wird eine Auswahlmöglichkeit später umbenannt, muss die Bedingung, die sie nennt, von Hand angepasst werden.
- **Für ein Alter zu Beginn der Veranstaltung** (nur in einem Formular für Veranstaltungen), zum Beispiel „Einverständnis der Eltern“ nur für Personen unter 18 Jahren.

### Altersgrenzen

Das Alter wird aus dem Geburtsdatum berechnet, das im Profil der Person steht (Profilfeld `date_of_birth`), für den Tag, an dem die Veranstaltung beginnt. Damit sich niemand jünger oder älter machen kann, lässt sich ein Formular mit einer Altersregel nur veröffentlichen, wenn dieses Profilfeld ein Datum ist, das weder die Person noch eine Vertretung ändern darf. Fehlt das Geburtsdatum einer Person, gilt die Regel als nicht erfüllt.

Ein Geburtsdatum, das jemand in das Formular tippt, zählt dafür nicht. Für eine Altersgrenze deshalb immer die Altersregel verwenden und keinen Vergleich mit einem Datumsfeld des Formulars.

### Bedingungen mit mehreren Teilen

Ein Programm kann über die REST-Schnittstelle Bedingungen mit mehreren Teilen speichern („alles davon trifft zu“, „mindestens eines davon“, „das trifft nicht zu“) und solche, die andere Profilfelder lesen. Die Seite zeigt eine solche Bedingung in Worten und behält sie, solange „Diese Bedingung behalten“ gewählt ist. Wer eine der anderen Möglichkeiten wählt, ersetzt sie als Ganzes. Dasselbe gilt für jede Bedingung, die die Seite selbst anders schreiben würde, etwa eine Zahl, die als Text gespeichert ist: Sie wird nie stillschweigend umgeschrieben.

Zwei Felder können nicht voneinander abhängen. Ein Feld, von dessen Antwort ein anderes abhängt, lässt sich erst entfernen, wenn die Bedingung des anderen geändert ist; die Seite nennt die Felder. Vor dem Entfernen fragt die Seite nach: „Feld aus dem Entwurf entfernen“ führt zu einer Frage, und erst „Ja, Feld entfernen“ entfernt es.

## Veröffentlichen

„Entwurf veröffentlichen“ speichert den Entwurf als nächste Version des Formulars.

- Eine veröffentlichte Version ändert sich nie. Wer danach am Entwurf weiterarbeitet, ändert nichts an ihr; erst erneutes Veröffentlichen legt die nächste Version an. Solange der Entwurf Änderungen enthält, die noch nicht veröffentlicht sind, sagt die Seite des Formulars das oben.
- Jedes Einwilligungsfeld wird beim Veröffentlichen an den Wortlaut gebunden, den sein Einwilligungstext in diesem Augenblick hat. Veröffentlicht die Organisation später eine neue Fassung des Textes, zeigt die Seite „Einwilligungstexte“, welche Formulare noch die ältere nennen; das Formular erneut zu veröffentlichen, übernimmt die neue.
- Veröffentlichen ohne Änderung legt keine weitere Version an.
- Ein Formular ohne Felder lässt sich nicht veröffentlichen.

## Wenn etwas abgelehnt wird

- Die Meldung steht an dem Eingabefeld, das sie betrifft. Die Eingabe bleibt stehen und lässt sich berichtigen.
- „Jemand anderes hat das Formular inzwischen geändert“: Zwei Konten haben am selben Entwurf gearbeitet. Die Seite zeigt das Formular, wie es jetzt ist, und die eigene Eingabe steht noch da. Prüfen und erneut absenden.
- „Ein anderes Feld des Entwurfs verstößt gegen eine Regel“: Die Liste der Felder markiert es. Zuerst dieses Feld berichtigen oder entfernen. Das kommt vor, wenn ein Entwurf älter ist als eine Regel oder an den Regeln vorbei geschrieben wurde.
- Sind mehrere Felder markiert und lässt sich keines einzeln berichtigen, weil das jeweils andere im Weg steht, entfernt „Alle markierten Felder aus dem Entwurf entfernen“ sie in einem Schritt. Vorher fragt die Seite nach und nennt jedes Feld, das dabei geht: die markierten und jedes Feld, das eine Regel verletzt, sobald sie entfernt sind, zum Beispiel weil seine Bedingung eines von ihnen liest. Erst „Ja, diese Felder entfernen“ entfernt sie. Veröffentlichte Versionen behalten ihre Felder.
- „Nicht veröffentlicht“ mit einem Grund: Ein Einwilligungstext ist archiviert oder hat keine veröffentlichte Version, ein Profilfeld fehlt oder ist archiviert, oder das Geburtsdatum ist nicht geschützt. Die Meldung nennt, was zu tun ist.
- Lässt sich ein gespeicherter Entwurf gar nicht mehr Feld für Feld anzeigen (beschädigt, eine andere Schemaversion oder mit Angaben, die diese Seite nicht kennt), bietet die Seite „Mit einem leeren Entwurf neu beginnen“ an. Auch hier fragt sie vorher nach: Der gespeicherte Entwurf lässt sich danach nicht zurückholen. Veröffentlichte Versionen bleiben.

## Was noch nicht geht

- Ein Formular umbenennen, kopieren, archivieren oder löschen.
- Felder durch Ziehen umsortieren (Roadmap 0.6-E).
- Bedingungen mit mehreren Teilen auf der Seite schreiben; die Seite zeigt und behält sie.
- Eine Vorschau, wie das Formular für die Person aussieht. Zu sehen ist es erst mit dem Anmeldeformular auf der Website (Roadmap 0.4-D).
- Die Bedingungen eines Formulars lesen höchstens 100 verschiedene Profilfelder.
