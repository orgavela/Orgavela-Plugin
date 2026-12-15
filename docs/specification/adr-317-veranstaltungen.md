# ADR 317 – Veranstaltungen: ein Beitrag für den Text, eigene Rechte, Einstellungen, Termine und Zeiten

**Status:** Angenommen mit Roadmap-Paket 0.3-B. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben). Vier davon wirken auf die Bedienung und liegen dem Betreiber zur Bestätigung vor ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 3). Jede lässt sich mit einem weiteren ADR ändern.
**Datum:** 15. Dezember 2026
**Scope:** M3-04 (Veranstaltung) und M3-05 (Termine). Das Datenmodell bleibt unverändert; die Tabellen `event_settings` und `event_occurrences` gibt es seit Schema-Version 1.
**Auslöser:** Evaluation E4: F3-01 (hoch), F3-02, F3-11, Z4-01.

## Kontext

Die Evaluation fand am früheren Stand vier Fehler, die zusammengehören:

- **F3-01 (hoch):** Die Rollen „Org Manager“ und „Event Manager“ konnten keine Veranstaltung einrichten. Jede Funktion verlangte zusätzlich ein Recht von WordPress zum Bearbeiten von Beiträgen, das diese Rollen nicht haben.
- **Z4-01:** Umgekehrt konnte ein Redakteur der Website ohne jedes Recht des Plugins Veranstaltungen ändern und endgültig löschen. Anmeldungen blieben ohne Veranstaltung zurück.
- **F3-11:** Es gab zwei Wahrheiten zu „öffentlich“: den Status des Beitrags und eine Spalte in der Tabelle des Plugins. Titel „privater“ Veranstaltungen waren ohne Anmeldung lesbar.
- **F3-02:** Anmeldefenster, Formular und Termine ließen sich nur von Tests setzen. Es gab keinen Weg durch die Oberfläche.

## Entscheidung

### 1. Der Beitrag trägt den Text, das Plugin den Betrieb

- Eine Veranstaltung ist ein Beitrag des Typs `uop_event`. Er trägt, was Besucher lesen: Titel, Text, Bild, Auszug. WordPress zeigt und bearbeitet ihn mit seinem Editor.
- Alles, womit die Veranstaltung betrieben wird, speichert das Plugin in seinen Tabellen: Organisation, Zeitzone, Anmeldezeitraum, Formular, Termine. Nichts davon steht in Feldern des Beitrags.
- Eine Veranstaltung gehört zu genau einer Organisation. Die Zuordnung entsteht einmal und ändert sich nicht.
- Wird ein Beitrag dieses Typs zum ersten Mal gespeichert, richtet das Plugin die Veranstaltung in der Organisation der Website ein (Entscheidung D1-2: eine Organisation je Installation), mit der Zeitzone der Website. Hat die Website nur einen Zeitversatz statt einer benannten Zeitzone, gilt UTC, bis jemand die Zeitzone der Veranstaltung wählt. Wer keine Veranstaltungen einrichten darf, kann den Beitrag auch nicht anlegen.

### 2. Eigene Rechte für den Beitragstyp (F3-01, Z4-01)

- WordPress fragt für Beiträge dieses Typs nach eigenen Namen (`edit_uop_events`, `delete_others_uop_events` und so weiter). **Keine Rolle besitzt diese Namen.** Jede solche Frage beantwortet das Plugin: mit dem WordPress-Recht `uop_manage_events` und, sobald es um einen bestimmten Beitrag geht, mit der Berechtigungsprüfung des Plugins für genau diese Veranstaltung (Aktion `event.manage`, ADR 315).
- Folge: Ein Redakteur oder Autor der Website ohne das Recht des Plugins sieht, ändert und löscht keine Veranstaltung. Eine Organisationsleitung ohne Administratorrechte arbeitet mit allen Veranstaltungen ihrer Organisation, wer für eine einzelne Veranstaltung zuständig ist, mit dieser.
- Das gilt für jeden Weg, den WordPress für Beiträge mitbringt: Editor, Listen, Schnellbearbeitung, REST-Schnittstelle. Alle fragen WordPress nach Rechten, und WordPress fragt das Plugin.
- Ein Beitrag ohne Einstellungen gehört noch niemandem im Besonderen: Wer Veranstaltungen der Organisation einrichten darf, darf ihn fertigstellen oder verwerfen.
- Eine allgemeine Frage ohne bestimmten Beitrag (etwa: wird der Menüpunkt gezeigt?) folgt dem WordPress-Recht. Sie öffnet keine einzelne Veranstaltung.

Bekannte Grenze: Wer nur für eine einzelne Veranstaltung zuständig ist, sieht in der Liste der Veranstaltungen auch die Titel der übrigen privaten Veranstaltungen der Organisation, kann sie aber nicht öffnen. WordPress prüft für die Liste nur das allgemeine Recht. Ein eigenes Recht zum bloßen Ansehen von Veranstaltungen gibt es noch nicht; ein Betrachter sieht deshalb nur, was veröffentlicht ist.

### 3. Eine Veranstaltung mit Anmeldungen bleibt (Z4-01)

- Hat sich jemand für eine Veranstaltung angemeldet, wird ihr Beitrag weder in den Papierkorb gelegt noch gelöscht, von niemandem und auf keinem Weg. Das gilt für jede Anmeldung, auch für eine stornierte: Sie ist ein Nachweis und verweist auf die Veranstaltung. Die Roadmap verlangt die Sperre nur bei aktiven Anmeldungen; die strengere Fassung gilt, bis Aufbewahrung und Löschung geregelt sind (Version 0.7.0).
- Ein Termin, den eine Anmeldung nennt, lässt sich ebenso nicht entfernen.
- Wird eine Veranstaltung ohne Anmeldungen endgültig gelöscht, entfernt das Plugin ihre Einstellungen und Termine und hält das im Protokoll fest.
- Die vollständige Entfernung des Plugins (ADR 316) löscht auch die Beiträge der Veranstaltungen mit ihren früheren Fassungen. Hochgeladene Bilder bleiben in der Mediathek.

### 4. „Öffentlich“ ist der Status des Beitrags, sonst nichts (F3-11)

- Ob Besucher eine Veranstaltung sehen, entscheidet allein der Status des Beitrags in WordPress: veröffentlicht, privat, Entwurf, geplant.
- Die Spalte `visibility` der Tabelle wird beim Einrichten einmal geschrieben, weil das Schema sie verlangt, und danach nie gelesen. Ein Test stellt sicher, dass kein Code sie auswertet. Mit einer späteren Schema-Version kann sie entfallen.
- Ob man sich anmelden kann, ist eine andere Frage: Das entscheiden Anmeldezeitraum und Formular, ab Version 0.4.0.

### 5. Einstellungen

- **Zeitzone:** ein Name aus der Zeitzonen-Datenbank (zum Beispiel `Europe/Berlin`). Sie lässt sich nur ändern, solange die Veranstaltung keine Termine hat: Ein Termin trägt die Zeitzone, in der er eingegeben wurde, und ein Wechsel darunter würde keinen Termin verschieben und über alle täuschen.
- **Anmeldezeitraum:** Beginn und Ende, jeweils freiwillig. Das Ende muss nach dem Beginn liegen.
- **Formular:** ein nicht archiviertes Formular derselben Organisation für Veranstaltungen, oder keines. Formulare gehören der Organisation als Ganzes (ADR 315 Nummer 14). Wer nur für diese eine Veranstaltung zuständig ist, behält ihr Formular, wie es ist; ein anderes wählen kann nur, wer die Formulare der Organisation verwaltet.
- Speichern verlangt die Versionsnummer, die beim Lesen galt. Hat inzwischen jemand anderes gespeichert, wird abgelehnt und nichts überschrieben.

### 6. Termine und Zeiten

- Ein Termin hat Beginn und Ende. Gespeichert wird in UTC, zusammen mit der Zeitzone der Veranstaltung.
- Die Dienste nehmen Ortszeit mit ausdrücklichem Versatz entgegen (`2026-10-25T02:30:00+02:00`) und prüfen, dass es diese Zeit in der Zeitzone genau so gibt. Ein 31. Februar, eine Stunde, die die Uhr überspringt, und ein Versatz, den die Zeitzone in diesem Moment nicht hat, werden abgelehnt. Die doppelte Stunde im Herbst ist durch den Versatz eindeutig.
- Die Seite der Verwaltung nimmt Ortszeit ohne Versatz entgegen, wie sie ein Feld für Datum und Uhrzeit liefert, und ergänzt den Versatz der Zeitzone. Eine übersprungene Stunde wird abgelehnt. Die doppelte Stunde im Herbst wird als die frühere gelesen; die spätere lässt sich über die Oberfläche vorerst nicht eingeben.
- Zeiten liegen zwischen den Jahren 2000 und 2199. Eine Veranstaltung hat höchstens 500 Termine. Listen kommen in Seiten zu 100.

### 7. Der Weg durch die Oberfläche (F3-02)

- Unter „Veranstaltungen“ gibt es die Seite „Anmeldung und Termine“. Dorthin führen ein Verweis in jeder Zeile der Veranstaltungsliste und ein Kasten im Editor des Textes.
- Die Seite besteht aus einfachen Formularen ohne Skripte: Einstellungen speichern, Termin hinzufügen, ändern, entfernen. Jedes Formular ist für das Konto und die Veranstaltung signiert. Nach jedem Schritt wird die Seite neu geladen und sagt, was geschehen ist.
- Die Seite entscheidet nichts über Rechte. Jeden Schritt reicht sie an die Dienste weiter, die für genau dieses Konto und diese Veranstaltung prüfen. Die Signatur zeigt nur, dass die Anfrage von dieser Seite kommt.
- Wer die Veranstaltung nicht verwalten darf, bekommt für jede Veranstaltung, für eine fremde und für eine, die es nicht gibt, dieselbe Antwort (ADR 315 Nummer 13).
- Alle Texte sind englisch im Code und deutsch übersetzt. Jedes Feld hat eine Beschriftung, jede Schaltfläche ist mit der Tastatur erreichbar, und Schaltflächen in der Terminliste nennen den Termin, auf den sie wirken.

## Grenzen

- Es gibt noch keine Anmeldung. Anmeldezeitraum und Formular werden gespeichert und angezeigt; wirksam werden sie mit Version 0.4.0.
- Absage, Verschieben mit Benachrichtigung, Plätze und Kontingente kommen mit späteren Versionen.
- Die REST-Routen des Plugins für Veranstaltungen kommen mit Paket 0.3-C. Bis dahin gibt es die Seite der Verwaltung und die REST-Schnittstelle von WordPress für den Text.
- Das Lesen der Einstellungen und Termine einer archivierten Organisation ist für alle gesperrt, auch für die, die sonst lesen dürften. Das ist strenger als „archiviert heißt: nur lesen“ und wird mit dem Recht zum Ansehen von Veranstaltungen gelöst.

## Kompatibilität, Migration, Abnahme

- Keine Migration. Die Adresse einer Veranstaltung ist `/event/<Name>/`; die Adressregeln der Website werden einmal je Installation erneuert, vermerkt in der Einstellung `uop_rewrite_version`.
- Neue Ereignisse über den Hook `uop_domain_event`: `event.configured`, `event.settings_saved`, `event.occurrence_created`, `event.occurrence_rescheduled` und `event.occurrence_removed`. Sie tragen öffentliche Kennungen, keine Inhalte. Das endgültige Löschen einer Veranstaltung steht als `event.removed` im Protokoll und löst kein Ereignis aus.
- Abnahme: `tests/Integration/M3EventTest.php` (Dienste, Beitragstyp und Seite am gestarteten Plugin mit echten Rollen und einer zweiten Organisation), `tests/Unit/EventDomainTest.php` (Zeiten), die Rechte-Matrix (`tests/Integration/PermissionMatrixTest.php`: jeder Dienst, jede Frage von WordPress zu einem Beitrag und jeder Schritt der Seite als jede Art von Konto) und `tests/Integration/RemovalTest.php` (vollständige Entfernung).

## Umkehr

- Löschen trotz stornierter Anmeldungen erlauben: die Prüfung in `EventRepository::has_registrations` auf aktive Status begrenzen.
- Eine Sichtbarkeit unabhängig vom Status des Beitrags einführen: nur mit einem neuen ADR, der sagt, welche der beiden Angaben wann gilt.
