# Kurzanleitung: Veranstaltung anlegen und einrichten

**Gilt ab** Version 0.3.0 (Roadmap-Paket 0.3-B). Hintergrund und Regeln: [ADR 317](../specification/adr-317-veranstaltungen.md).

Anmelden kann man sich noch nicht. Diese Anleitung beschreibt, was die Verwaltung vorbereitet; die Anmeldung selbst kommt mit Version 0.4.0.

## Wer das darf

| Rolle | Kann |
|---|---|
| Administrator der Website, Organisationsleitung, Veranstaltungsleitung für die ganze Organisation | Veranstaltungen anlegen, einrichten, ändern und löschen |
| Veranstaltungsleitung für eine einzelne Veranstaltung | diese eine Veranstaltung ändern; ihr Formular bleibt, wie es ist |
| Redakteur, Autor und andere Rollen der Website ohne Rolle des Plugins | nichts davon |

Eine Rolle allein genügt nicht: Das Konto braucht zusätzlich die Zuständigkeit in der Organisation. Die Verwaltung dafür kommt mit Paket 0.3-D.

## Ablauf

1. **Anlegen.** Im Menü „Veranstaltungen“ → „Veranstaltung hinzufügen“. Titel und Text eingeben und speichern, als Entwurf oder veröffentlicht. Mit dem ersten Speichern ist die Veranstaltung eingerichtet, mit der Zeitzone der Website.
2. **Seite öffnen.** In der Liste der Veranstaltungen in der Zeile der Veranstaltung auf „Anmeldung und Termine“ gehen, oder im Editor auf die Schaltfläche im Kasten „Anmeldung und Termine“.
3. **Einstellungen.** Zeitzone prüfen, Beginn und Ende der Anmeldung eintragen (beide können leer bleiben), ein Anmeldeformular wählen, „Einstellungen speichern“.
4. **Termine.** Unter „Termin hinzufügen“ Beginn und Ende eintragen und speichern. Jeder Termin lässt sich in der Liste ändern oder entfernen.
5. **Veröffentlichen.** Ob Besucher die Veranstaltung sehen, entscheidet allein der Status des Beitrags im Editor: „Veröffentlicht“ ist öffentlich, „Privat“ und „Entwurf“ sind es nicht.

## Gut zu wissen

- **Zeiten** werden so eingegeben, wie die Uhr am Ort der Veranstaltung sie zeigt. Die Seite nennt die Zeitzone unter den Feldern.
- **Die Zeitzone** lässt sich nur ändern, solange die Veranstaltung keine Termine hat. Zuerst die Zeitzone festlegen, dann Termine eintragen.
- **Zeitumstellung:** Eine Uhrzeit, die im Frühjahr übersprungen wird, lehnt die Seite ab. Die doppelte Stunde im Herbst wird als die frühere gelesen.
- **Gleichzeitiges Bearbeiten:** Hat jemand anderes die Einstellungen inzwischen gespeichert, wird die eigene Eingabe abgelehnt. Seite neu laden, prüfen, erneut speichern.
- **Löschen:** Eine Veranstaltung, für die sich jemand angemeldet hat, lässt sich weder in den Papierkorb legen noch löschen. Dasselbe gilt für einen Termin, den eine Anmeldung nennt.
- **Höchstens 500 Termine** je Veranstaltung. Die Liste zeigt 100 je Seite; „Weitere Termine“ blättert weiter.

## Meldungen der Seite

| Meldung | Bedeutung |
|---|---|
| Diese Veranstaltung ist nicht verfügbar. | Es gibt sie nicht, sie liegt im Papierkorb, oder das Konto darf sie nicht verwalten. Die Seite unterscheidet das mit Absicht nicht. |
| Keine Berechtigung für diese Änderung. | Zum Beispiel: ein anderes Formular wählen ohne das Recht, die Formulare der Organisation zu verwalten. |
| Die Einstellungen wurden inzwischen von jemand anderem geändert. | Seite neu laden und erneut speichern. |
| Bitte Datum und Uhrzeit vollständig angeben. | Ein Feld ist leer, das Datum gibt es nicht, oder die Uhrzeit wird bei der Zeitumstellung übersprungen. |
| Eine Anmeldung nennt diesen Termin. | Der Termin bleibt. |
