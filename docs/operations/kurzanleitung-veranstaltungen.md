# Kurzanleitung: Veranstaltung anlegen und einrichten

**Gilt ab** Version 0.3.0 (Roadmap-Paket 0.3-B). Hintergrund und Regeln: [ADR 317](../specification/adr-317-veranstaltungen.md).

Anmelden kann man sich noch nicht. Diese Anleitung beschreibt, was die Verwaltung vorbereitet; die Anmeldung selbst kommt mit Version 0.4.0.

## Wer das darf

| Rolle | Kann |
|---|---|
| Administrator der Website, Organisationsleitung, Veranstaltungsleitung für die ganze Organisation | Veranstaltungen anlegen, einrichten, ändern und löschen |
| Veranstaltungsleitung für eine einzelne Veranstaltung | diese eine Veranstaltung ändern, in den Papierkorb legen und löschen; ihr Formular bleibt, wie es ist; keine weitere anlegen |
| Redakteur, Autor und andere Rollen der Website ohne Rolle des Plugins | nichts davon; sie sehen nur veröffentlichte Veranstaltungen |

Maßgeblich ist die Zuständigkeit in der Organisation. Sie wird auf der Seite „Personen“ vergeben ([Kurzanleitung](kurzanleitung-personen.md)); die Rolle in WordPress kommt mit ihr von selbst. Ein Konto, dem jemand nur die Rolle von Hand gegeben hat, sieht den Menüpunkt und nur veröffentlichte Veranstaltungen.

In den Listen von WordPress und auf der Seite „Anmeldung und Termine“ sieht jedes Konto die Veranstaltungen, die es verwaltet, und die veröffentlichten. Die Zahlen über der Liste („Alle“, „Entwürfe“) zählen dieselben Veranstaltungen wie die Liste.

## Ablauf

1. **Anlegen.** Im Menü „OrgaVela“ → „Veranstaltung hinzufügen“, oder über die gleichnamige Schaltfläche über der Liste „Veranstaltungen“ ([Kurzanleitung Übersicht](kurzanleitung-uebersicht.md)). Den Eintrag sieht, wer die Organisation oder alle ihre Veranstaltungen leitet; wer nur eine einzelne Veranstaltung leitet, legt keine neue an. Titel und Text eingeben und speichern, als Entwurf oder veröffentlicht. Mit dem ersten Speichern ist die Veranstaltung eingerichtet, mit der Zeitzone der Website.
2. **Seite öffnen.** In der Liste der Veranstaltungen in der Zeile der Veranstaltung auf „Anmeldung und Termine“ gehen, oder im Editor auf die Schaltfläche im Kasten „Anmeldung und Termine“, oder im Menü „OrgaVela“ → „Anmeldung und Termine“ und dort die Veranstaltung wählen.
3. **Einstellungen.** Zeitzone prüfen, Beginn und Ende der Anmeldung eintragen (beide können leer bleiben), ein Anmeldeformular wählen, „Einstellungen speichern“.
4. **Termine.** Unter „Termin hinzufügen“ Beginn und Ende eintragen und speichern. Jeder Termin lässt sich in der Liste ändern oder entfernen.
5. **Veröffentlichen.** Ob Besucher die Veranstaltung sehen, entscheidet allein der Status des Beitrags im Editor: „Veröffentlicht“ ist öffentlich, „Privat“ und „Entwurf“ sind es nicht.

## Gut zu wissen

- **Zeiten** werden so eingegeben, wie die Uhr am Ort der Veranstaltung sie zeigt. Die Seite nennt die Zeitzone unter den Feldern.
- **Die Zeitzone** lässt sich nur ändern, solange die Veranstaltung keine Termine hat. Zuerst die Zeitzone festlegen, dann Termine eintragen.
- **Zeitumstellung:** Eine Uhrzeit, die im Frühjahr übersprungen wird, lehnt die Seite ab. Eine Uhrzeit in der doppelten Stunde im Herbst wird als die frühere gelesen. Wer ein Formular unverändert noch einmal speichert, verschiebt nichts.
- **Bild:** Organisationsleitung und Veranstaltungsleitung dürfen Bilder hochladen und damit ein Beitragsbild setzen. Das Recht gilt in WordPress für die Mediathek der ganzen Website; wer hochladen darf, sieht dort alle Dateien der Website. Die eigenen Dateien kann eine Leitung beschriften (Alternativtext, Titel) und wieder löschen, auch ein falsch hochgeladenes Bild. Dateien anderer ändert oder löscht nur ein Administrator oder Redakteur der Website.
- **„Meine“ über der Liste** gibt es bei Veranstaltungen nicht: Die Liste zeigt jedem Konto ohnehin nur, was es verwaltet, und was jeder Besucher sieht.
- **Gleichzeitiges Bearbeiten:** Hat jemand anderes die Einstellungen inzwischen gespeichert, wird die eigene Eingabe abgelehnt. Die Seite zeigt den neuen Stand; prüfen, die eigene Änderung noch einmal eintragen und speichern. Für Termine gilt das nicht: Ändern zwei Konten denselben Termin, zählt die spätere Änderung.
- **Löschen:** Eine Veranstaltung, für die sich jemand angemeldet hat, lässt sich weder in den Papierkorb legen noch löschen. Dasselbe gilt für einen Termin, den eine Anmeldung nennt. Wird eine Veranstaltung endgültig gelöscht, enden die Zuständigkeiten, die nur für sie galten.
- **Termin entfernen:** „Entfernen“ führt zu einer Frage auf derselben Seite. Erst „Ja, Termin entfernen“ entfernt ihn; „Abbrechen“ führt zurück.
- **Höchstens 500 Termine** je Veranstaltung. Die Liste zeigt 100 je Seite; „Weitere Termine“ blättert weiter. Die Liste der Veranstaltungen auf der Seite zeigt 50 je Seite.
- **Adressen:** Führt die Adresse einer Veranstaltung ins Leere, genügt es, die Verwaltung einmal aufzurufen; das Plugin erneuert die Adressregeln dann selbst.

- **Eine abgelehnte Eingabe bleibt stehen.** Die Meldung oben sagt, was nicht passt; berichtigen und erneut speichern. Drei Fälle führen stattdessen auf eine frische Seite: Jemand anderes hat die Einstellungen inzwischen geändert, den Termin gibt es nicht mehr, oder die Veranstaltung ist nicht verfügbar.

## Meldungen der Seite

Eine Meldung, die auf „Es wurde nichts geändert.“ endet, heißt: Gespeichert ist der Stand von vorher.

| Meldung | Bedeutung |
|---|---|
| Diese Veranstaltung ist nicht verfügbar. | Es gibt sie nicht, sie liegt im Papierkorb, oder das Konto darf sie nicht verwalten. Die Seite unterscheidet das mit Absicht nicht, bei keinem Schritt. |
| Keine Berechtigung für diese Änderung. | Das Konto verwaltet die Veranstaltung, verlangt aber etwas darüber hinaus. Zum Beispiel: ein anderes Formular wählen ohne das Recht, die Formulare der Organisation zu verwalten. |
| Die Einstellungen wurden inzwischen von jemand anderem geändert. | Die Seite zeigt den neuen Stand. Die eigene Änderung noch einmal eintragen und speichern. |
| Bitte Datum und Uhrzeit vollständig angeben. | Ein Feld ist leer, das Datum gibt es nicht, oder die Uhrzeit wird bei der Zeitumstellung übersprungen. |
| Eine Anmeldung nennt diesen Termin. | Der Termin bleibt. |
