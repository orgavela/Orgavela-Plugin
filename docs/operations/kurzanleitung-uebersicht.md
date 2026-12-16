# Kurzanleitung: Das Menü „OrgaVela“ und der erste Einstieg

**Stand:** Paket 0.3-G (noch nicht in einem Release). Grundlage: [ADR 322](../specification/adr-322-menue-rollen-und-rueckfragen.md).

Alles, was das Plugin in der Verwaltung anbietet, steht unter einem Menü: **„OrgaVela“**. Diese Seite erklärt, was dort steht, wer es sieht und in welcher Reihenfolge man beim ersten Mal vorgeht.

## Was im Menü steht

| Eintrag | Wofür | Wer ihn sieht | Anleitung |
|---|---|---|---|
| Übersicht | Nennt die Seiten, die das eigene Konto öffnen kann, und die Reihenfolge für das erste Einrichten | jedes Konto, das mindestens einen der anderen Einträge sieht | diese Seite |
| Veranstaltungen | Titel, Text und Bild jeder Veranstaltung, und ob Besucher sie sehen | Organisationsleitung, Veranstaltungsleitung, Administrator | [Veranstaltungen](kurzanleitung-veranstaltungen.md) |
| Veranstaltung hinzufügen | Eine neue Veranstaltung schreiben | Organisationsleitung, Veranstaltungsleitung für die ganze Organisation, Administrator | [Veranstaltungen](kurzanleitung-veranstaltungen.md) |
| Anmeldung und Termine | Anmeldezeitraum, Formular und Termine einer Veranstaltung | Organisationsleitung, Veranstaltungsleitung, Administrator | [Veranstaltungen](kurzanleitung-veranstaltungen.md) |
| Personen | Personen, ihre Konten, Zuständigkeiten und Vertretungen | Organisationsleitung, Veranstaltungsleitung, Mitarbeit, Lesezugriff, Administrator | [Personen](kurzanleitung-personen.md) |
| Formulare | Anmelde- und Profilformulare | Organisationsleitung, Veranstaltungsleitung, Administrator | [Formulare](kurzanleitung-formulare.md) |
| Profilfelder | Wonach die Organisation bei jeder Person fragt | Organisationsleitung, Administrator | [Profilfelder und Einwilligungstexte](kurzanleitung-profilfelder-einwilligungen.md) |
| Einwilligungstexte | Die Texte, in die jemand einwilligt | Organisationsleitung, Administrator | [Profilfelder und Einwilligungstexte](kurzanleitung-profilfelder-einwilligungen.md) |

Ein Konto ohne Zuständigkeit im Plugin sieht das Menü nicht. Öffnet es die Adresse der Übersicht trotzdem, etwa mit einem alten Lesezeichen, liest es dort, dass es keine Zuständigkeit hat. Das Menü zeigt nur, welche Seiten sich öffnen lassen. Was ein Konto auf einer Seite sieht und ändern darf, hängt von seinen Zuständigkeiten ab: Wer eine einzelne Veranstaltung leitet, sieht den Eintrag „Veranstaltungen“ und dort diese eine und die veröffentlichten.

## Zum ersten Mal einrichten

Diese Reihenfolge erspart das Hin und Her, weil jeder Schritt verwendet, was der vorige angelegt hat. Die Übersicht zeigt sie Konten, die die Organisation verwalten.

1. **Profilfelder:** festlegen, wonach bei jeder Person gefragt wird.
2. **Einwilligungstexte:** die Texte schreiben und veröffentlichen, in die jemand einwilligen muss.
3. **Formulare:** das Anmeldeformular aus Feldern und Einwilligungstexten zusammenstellen und veröffentlichen.
4. **Veranstaltungen:** die Veranstaltung schreiben, dann unter „Anmeldung und Termine“ Anmeldezeitraum, Formular und Termine festlegen.
5. **Personen:** das Team eintragen, Konten verknüpfen und Zuständigkeiten vergeben.

Den ersten Schritt macht der Administrator der Website: Er gibt der ersten Person die Zuständigkeit „Organisationsleitung“ (Seite „Personen“). Alles Weitere kann diese Person selbst.

## Gut zu wissen

- **Rollen in WordPress** vergibt und nimmt das Plugin selbst, passend zu den Zuständigkeiten. Unter „Benutzer“ ist dafür nichts zu tun ([Personen](kurzanleitung-personen.md), „Gut zu wissen“).
- **Bevor etwas weggenommen wird, fragt die Seite nach:** Termin entfernen, Feld aus einem Entwurf entfernen, Zuständigkeit entziehen, Beziehung beenden, Vertretung entziehen, Verknüpfung lösen. Bis zur Antwort „Ja, …“ ist nichts geändert.
- **Eine abgelehnte Eingabe bleibt im Formular stehen** und kann berichtigt werden.
- **Alte Lesezeichen:** Die Seite „Anmeldung und Termine“ hat mit dem Menü eine neue Adresse bekommen. Ein Lesezeichen auf die frühere Adresse führt nicht mehr dorthin; die Seite über das Menü öffnen und das Lesezeichen neu setzen.
- **Die Meldung nach einem Schritt** („… wurde gespeichert“) erscheint einmal. Beim Neuladen der Seite steht sie nicht mehr da.

## Was die Übersicht noch nicht kann

- Zahlen oder offene Aufgaben zeigen (zum Beispiel neue Anmeldungen). Das kommt mit der Anmeldung (Version 0.4.0) und der Verwaltung der Anmeldungen.
