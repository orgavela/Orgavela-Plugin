# ADR 317 – Veranstaltungen: ein Beitrag für den Text, eigene Rechte, Einstellungen, Termine und Zeiten

**Status:** Angenommen mit Roadmap-Paket 0.3-B. Die Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben). Vier davon wirken auf die Bedienung und liegen dem Betreiber zur Bestätigung vor ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 3). Jede lässt sich mit einem weiteren ADR ändern.
**Datum:** 15. Dezember 2026, nach der unabhängigen Zweitprüfung am selben Tag ergänzt ([Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 2). Was die Prüfung geändert hat, ist unten mit ihrer Kennung (P-01 bis P-17) vermerkt.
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
- Ein Bild hochladen kann nur ein Konto, das in WordPress Dateien hochladen darf (`upload_files`). Die Rollen „Org Manager“ und „Event Manager“ haben dieses Recht bisher nicht. Der Betreiber hat am 15.12.2026 entschieden, dass sie es bekommen und dass das Plugin es auf jeder Website selbst vergibt; umgesetzt wird das spätestens mit Paket 0.3-G ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2; P-14). **Nachtrag vom 15.12.2026:** Umgesetzt mit Paket 0.3-G ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 2).
- Ein Beitrag, für den das Plugin Einstellungen gespeichert hat, bleibt vom Typ `uop_event`, was immer eine Änderung des Beitrags verlangt. Als Beitrag eines anderen Typs wäre er für alle Regeln hier unerreichbar (P-12).
- Alles, womit die Veranstaltung betrieben wird, speichert das Plugin in seinen Tabellen: Organisation, Zeitzone, Anmeldezeitraum, Formular, Termine. Nichts davon steht in Feldern des Beitrags.
- Eine Veranstaltung gehört zu genau einer Organisation. Die Zuordnung entsteht einmal und ändert sich nicht.
- Wird ein Beitrag dieses Typs zum ersten Mal gespeichert, richtet das Plugin die Veranstaltung in der Organisation der Website ein (Entscheidung D1-2: eine Organisation je Installation), mit der Zeitzone der Website. Hat die Website nur einen Zeitversatz statt einer benannten Zeitzone, gilt UTC, bis jemand die Zeitzone der Veranstaltung wählt. Wer keine Veranstaltungen einrichten darf, kann den Beitrag auch nicht anlegen.

### 2. Eigene Rechte für den Beitragstyp (F3-01, Z4-01)

- WordPress fragt für Beiträge dieses Typs nach eigenen Namen (`edit_uop_events`, `delete_others_uop_events` und so weiter). **Keine Rolle besitzt diese Namen.** Jede solche Frage beantwortet das Plugin: mit dem WordPress-Recht `uop_manage_events` und, sobald es um einen bestimmten Beitrag geht, mit der Berechtigungsprüfung des Plugins für genau diese Veranstaltung (Aktion `event.manage`, ADR 315).
- Eine Frage zu einem bestimmten Beitrag erkennt das Plugin am Beitrag, nicht an den Namen, in die WordPress sie übersetzt hat, und gleich, ob WordPress die Nummer oder den Beitrag selbst nennt; bei einer früheren Fassung zählt der Beitrag darüber. Für den Autor eines Beitrags verlangt WordPress sonst nur „lesen“, und Autor ist, wer den Beitrag einmal angelegt hat oder wem die Inhalte eines gelöschten Kontos übertragen wurden (P-04, P-17).
- Eine veröffentlichte Veranstaltung liest jeder. Alles andere (Entwurf, privat, geplant, ausstehend) liest, ändert, veröffentlicht und löscht nur, wer die Veranstaltung verwalten darf.
- Folge: Ein Redakteur oder Autor der Website ohne das Recht des Plugins ändert und löscht keine Veranstaltung und sieht keine, die nicht veröffentlicht ist, auch nicht die, die er selbst angelegt hat. Eine Organisationsleitung ohne Administratorrechte arbeitet mit allen Veranstaltungen ihrer Organisation, wer für eine einzelne Veranstaltung zuständig ist, mit dieser.
- Das gilt für jeden Weg, den WordPress für Beiträge mitbringt: Editor, Listen, Schnellbearbeitung, REST-Schnittstelle. Alle fragen WordPress nach Rechten, und WordPress fragt das Plugin.
- Ein Beitrag ohne Einstellungen gehört noch niemandem im Besonderen: Wer Veranstaltungen der Organisation einrichten darf, darf ihn fertigstellen oder verwerfen.
- Eine allgemeine Frage ohne bestimmten Beitrag (etwa: wird der Menüpunkt gezeigt?) folgt dem WordPress-Recht. Sie öffnet keine einzelne Veranstaltung.

**Listen und Suche (P-01, P-04, P-05).** Für eine Liste fragt WordPress nicht nach jedem Beitrag. Deshalb bekommt jede Abfrage von WordPress, die Veranstaltungen finden kann, eine Bedingung des Plugins: Eine Veranstaltung, die nicht veröffentlicht ist, findet nur ein Konto, das sie verwalten darf.

- Das gilt für die Liste der Veranstaltungen in der Verwaltung, die Suche, Feeds, die REST-Schnittstelle samt ihrer Angabe, wie viele Einträge es gibt, den Verweis auf den vorigen und nächsten Beitrag und den Dialog der Mediathek, der einen Beitrag sucht. Abfragen, die die Filter von WordPress abschalten, bekommen sie für Veranstaltungen wieder eingeschaltet.
- Wer nur für eine einzelne Veranstaltung zuständig ist, sieht in der Liste diese eine und die veröffentlichten. Ein Konto mit einer Rolle des Plugins, aber ohne Zuständigkeit, sieht nur die veröffentlichten.
- Ein eigenes Recht zum bloßen Ansehen von Veranstaltungen gibt es noch nicht; ein Betrachter sieht deshalb nur, was veröffentlicht ist.

Grenzen dieser Bedingung:

- Die Zahlen über der Liste der Verwaltung („Alle“, „Entwürfe“, „Privat“) zählt WordPress auf einem eigenen Weg über alle Veranstaltungen. Sie nennen keine Titel, verraten aber, wie viele es gibt.
- Ein anderes Plugin, das die Datenbank direkt liest, kommt an dieser Bedingung vorbei, wie an jeder Regel von WordPress.
- Ein Hintergrundlauf ohne angemeldetes Konto findet über WordPress nur veröffentlichte Veranstaltungen. Das Plugin selbst liest Veranstaltungen über seine Dienste, nicht über solche Listen.
- Für ein Konto mit dem WordPress-Recht kostet die Bedingung einige Nachfragen je Abfrage. Zwischengespeichert wird nichts; das ist bei den erwarteten Größen (wenige Organisationen, einige hundert Veranstaltungen) vertretbar und wird beobachtet.

### 3. Eine Veranstaltung mit Anmeldungen bleibt (Z4-01)

- Hat sich jemand für eine Veranstaltung angemeldet, wird ihr Beitrag weder in den Papierkorb gelegt noch gelöscht, von niemandem und auf keinem Weg, den WordPress kennt: nicht über „In den Papierkorb legen“ und „Endgültig löschen“, und auch nicht, indem der Beitrag mit dem Status „Papierkorb“ gespeichert wird, wie es das Formular des klassischen Editors, die Mehrfachbearbeitung und XML-RPC tun (P-02). Im letzten Fall behält der Beitrag seinen Status und seine Adresse; der Rest der Änderung wird gespeichert. Was zählt, sind die Einstellungen, die das Plugin für den Beitrag gespeichert hat, nicht der Typ, den der Beitrag gerade nennt. Das gilt für jede Anmeldung, auch für eine stornierte: Sie ist ein Nachweis und verweist auf die Veranstaltung. Die Roadmap verlangt die Sperre nur bei aktiven Anmeldungen; die strengere Fassung gilt, bis Aufbewahrung und Löschung geregelt sind (Version 0.7.0).
- Ein Termin, den eine Anmeldung nennt, lässt sich ebenso nicht entfernen.
- Wird eine Veranstaltung ohne Anmeldungen endgültig gelöscht, entfernt das Plugin ihre Einstellungen und Termine und hält das im Protokoll fest. Zuständigkeiten und Vertretungen, die für genau diese Veranstaltung erteilt waren, enden damit. Die Nummer eines Beitrags kann wiederkommen, etwa durch einen Import; eine neue Veranstaltung unter derselben Nummer erbt nichts (P-12).
- Im Papierkorb bleibt eine Veranstaltung, wie sie ist; die Seite „Anmeldung und Termine“ arbeitet dann nicht mit ihr.
- Die vollständige Entfernung des Plugins (ADR 316) löscht auch die Beiträge der Veranstaltungen mit ihren früheren Fassungen. Hochgeladene Bilder bleiben in der Mediathek.

### 4. „Öffentlich“ ist der Status des Beitrags, sonst nichts (F3-11)

- Ob Besucher eine Veranstaltung sehen, entscheidet allein der Status des Beitrags in WordPress: veröffentlicht, privat, Entwurf, geplant.
- Die Spalte `visibility` der Tabelle wird beim Einrichten einmal geschrieben, weil das Schema sie verlangt, und danach nie gelesen. Ein Test stellt sicher, dass kein Code sie auswertet. Mit einer späteren Schema-Version kann sie entfallen.
- Ob man sich anmelden kann, ist eine andere Frage: Das entscheiden Anmeldezeitraum und Formular, ab Version 0.4.0.

### 5. Einstellungen

- **Zeitzone:** ein Name aus der Zeitzonen-Datenbank (zum Beispiel `Europe/Berlin`). Sie lässt sich nur ändern, solange die Veranstaltung keine Termine hat: Ein Termin trägt die Zeitzone, in der er eingegeben wurde, und ein Wechsel darunter würde keinen Termin verschieben und über alle täuschen.
- **Anmeldezeitraum:** Beginn und Ende, jeweils freiwillig. Das Ende muss nach dem Beginn liegen. Beide Zeiten werden wie die Zeiten eines Termins gegen die Zeitzone geprüft (Nummer 6; P-10).
- **Formular:** ein nicht archiviertes Formular derselben Organisation für Veranstaltungen, oder keines. Formulare gehören der Organisation als Ganzes (ADR 315 Nummer 14). Wer nur für diese eine Veranstaltung zuständig ist, behält ihr Formular, wie es ist; ein anderes wählen kann nur, wer die Formulare der Organisation verwaltet.
- Speichern verlangt die Versionsnummer, die beim Lesen galt. Hat inzwischen jemand anderes gespeichert, wird abgelehnt und nichts überschrieben.

### 6. Termine und Zeiten

- Ein Termin hat Beginn und Ende. Gespeichert wird in UTC, zusammen mit der Zeitzone der Veranstaltung.
- Die Dienste nehmen Ortszeit mit ausdrücklichem Versatz entgegen (`2026-10-25T02:30:00+02:00`) und prüfen, dass es diese Zeit in der Zeitzone genau so gibt. Ein 31. Februar, eine Stunde, die die Uhr überspringt, und ein Versatz, den die Zeitzone in diesem Moment nicht hat, werden abgelehnt. Die doppelte Stunde im Herbst ist durch den Versatz eindeutig.
- Dieselbe Prüfung gilt für Beginn und Ende des Anmeldezeitraums (P-10).
- Die Seite der Verwaltung nimmt Ortszeit ohne Versatz entgegen, wie sie ein Feld für Datum und Uhrzeit liefert, und ergänzt den Versatz der Zeitzone. Eine übersprungene Stunde wird abgelehnt. Eine Uhrzeit, die es zweimal gibt, wird in jeder Zeitzone als die frühere gelesen, auch dort, wo die Uhr um eine halbe Stunde oder zu einer anderen Uhrzeit zurückgestellt wird (P-09). Die spätere lässt sich über die Oberfläche vorerst nicht neu eingeben.
- Speichert jemand ein Formular so, wie die Seite es gezeigt hat, verschiebt sich keine Zeit, auch keine in der doppelten Stunde: Das Formular trägt zu jedem Feld den Zeitpunkt mit, den die Seite angezeigt hat, und ein unverändertes Feld behält ihn. Diese Angabe wird wie jede Zeit gegen die Zeitzone geprüft; eine gefälschte ändert nichts (P-08).
- Die Zeitzone einer neuen Veranstaltung ist die der Website, wenn deren Name ein heutiger Name der Zeitzonen-Datenbank ist. Bei einem Zeitversatz statt eines Namens und bei einem älteren Namen (zum Beispiel `Europe/Kiev`) gilt UTC, bis jemand die Zeitzone wählt. Welche älteren Namen ein Server kennt, hängt von seinen Zeitzonendaten ab.
- Zeiten liegen zwischen den Jahren 2000 und 2199. Eine Veranstaltung hat höchstens 500 Termine. Listen von Terminen kommen in Seiten zu 100.
- Eine Änderung sperrt die Zeile der Veranstaltung und die des Termins, bis sie fertig ist. Eine zweite Anfrage im selben Augenblick wartet; sie schiebt weder eine zweite Fassung der Einstellungen noch einen Termin über die Grenze dazwischen (Test mit zweiter Datenbankverbindung, P-15).

### 7. Der Weg durch die Oberfläche (F3-02)

- Unter „Veranstaltungen“ gibt es die Seite „Anmeldung und Termine“. Dorthin führen ein Verweis in jeder Zeile der Veranstaltungsliste und ein Kasten im Editor des Textes.
- Die Seite besteht aus einfachen Formularen ohne Skripte: Einstellungen speichern, Termin hinzufügen, ändern, entfernen. Jedes Formular ist für das Konto und die Veranstaltung signiert. Nach jedem Schritt wird die Seite neu geladen und sagt, was geschehen ist.
- Die Seite entscheidet nichts über Rechte. Jeden Schritt reicht sie an die Dienste weiter, die für genau dieses Konto und diese Veranstaltung prüfen. Die Signatur zeigt nur, dass die Anfrage von dieser Seite kommt.
- Wer die Veranstaltung nicht verwalten darf, bekommt eine einzige Antwort, „nicht verfügbar“: für jeden Schritt, für eine fremde Veranstaltung, für einen Beitrag ohne Einstellungen, für eine Veranstaltung im Papierkorb und für eine Nummer, hinter der nichts steht (ADR 315 Nummer 13; P-11). „Keine Berechtigung für diese Änderung“ bekommt nur, wer die Veranstaltung verwaltet und etwas darüber hinaus verlangt, etwa ein anderes Formular.
- Die Liste der Seite zeigt genau die Veranstaltungen, die das Konto verwaltet, 50 je Seite, die zuletzt geänderte zuerst (P-13).
- Die Meldung nach einem Schritt steht einmal da: Ihr Name wird aus der Adresse genommen, sobald die Seite angezeigt ist. Die Liste der Termine beginnt von vorn, wenn der Termin, nach dem sie weitergehen sollte, inzwischen entfernt ist (P-17).
- Alle Texte sind englisch im Code und deutsch übersetzt. Jedes Feld hat eine Beschriftung, jede Schaltfläche ist mit der Tastatur erreichbar, und Schaltflächen in der Terminliste nennen den Termin, auf den sie wirken.

## Grenzen

- Es gibt noch keine Anmeldung. Anmeldezeitraum und Formular werden gespeichert und angezeigt; wirksam werden sie mit Version 0.4.0.
- Absage, Verschieben mit Benachrichtigung, Plätze und Kontingente kommen mit späteren Versionen.
- Die REST-Routen des Plugins für Veranstaltungen kommen mit Paket 0.3-C. Bis dahin gibt es die Seite der Verwaltung und die REST-Schnittstelle von WordPress für den Text.
- Das Lesen der Einstellungen und Termine einer archivierten Organisation ist für alle gesperrt, auch für die, die sonst lesen dürften. Das ist strenger als „archiviert heißt: nur lesen“ und wird mit dem Recht zum Ansehen von Veranstaltungen gelöst. Veröffentlichte Veranstaltungen einer archivierten Organisation bleiben öffentlich, und niemand kann sie ändern oder löschen, auch der Administrator nicht.
- „Entfernen“ in der Liste der Termine entfernt sofort, ohne Rückfrage. Ein Termin, den eine Anmeldung nennt, bleibt ohnehin. **Nachtrag vom 15.12.2026:** Seit Paket 0.3-G führt „Entfernen“ zu einer Rückfrage ([ADR 322](adr-322-menue-rollen-und-rueckfragen.md) Nummer 4). Die Seite steht seitdem im Menü „OrgaVela“ unter `admin.php?page=uop-event`, und die Zahlen über der Liste der Veranstaltungen zählen, was die Liste dem Konto zeigt (ADR 322 Nummer 1).
- Bis Paket 0.3-D gibt es keine Oberfläche für Zuständigkeiten. Ein Konto mit einer Rolle des Plugins, aber ohne Zuständigkeit, sieht bis dahin den Menüpunkt und nur veröffentlichte Veranstaltungen; mit Veranstaltungen arbeitet praktisch der Administrator.
- In einem Netzwerk mehrerer Websites (Multisite) sind die Tabellen an die Website gebunden, auf der die Anfrage begann. Code, der mitten in einer Anfrage zu einer anderen Website wechselt und dort nach einer Veranstaltung fragt, bekommt die Antwort der ersten. Multisite ist für V1 nicht vorgesehen.
- Einen Test im Browser gibt es für die Seite noch nicht; geprüft sind ihre Ausgabe und jeder Schritt ihrer Formulare.

## Kompatibilität, Migration, Abnahme

- Keine Migration. Die Adresse einer Veranstaltung ist `/event/<Name>/`. Damit sie funktioniert, müssen die Adressregeln der Website den Beitragstyp kennen (P-03):
  - Das Plugin erneuert die Regeln, wenn der Vermerk `uop_rewrite_version` fehlt, also nach der Installation und nach jedem Einschalten.
  - Beim Ausschalten löscht es den Vermerk und die gespeicherten Regeln; WordPress baut sie beim nächsten Aufruf ohne Veranstaltungen neu.
  - In der Verwaltung sieht das Plugin zusätzlich nach, ob die gespeicherten Regeln zu Veranstaltungen führen, und erneuert sie, wenn etwas anderes sie in einem Moment ohne den Beitragstyp neu gebaut hat.
  - WordPress erneuert die Regeln erst am Ende seines Starts, wenn es davor darum gebeten wird, und der Beitragstyp entsteht davor. Das Plugin schreibt den Vermerk deshalb erst nach der Erneuerung (TS-01 von der Testseite: `0.3.0-alpha.1` sah sofort nach und vermerkte auf jeder Website „unbekannt“; ein solcher Vermerk wird einmal neu geprüft).
  - Fehlen die Veranstaltungen auch nach einer Erneuerung, vermerkt das Plugin das und versucht es nicht bei jedem Aufruf erneut, bis es aus- und wieder eingeschaltet wird. Eine Website ohne Adressregeln („Einfach“ unter Permalinks) braucht keine.
- Neue Ereignisse über den Hook `uop_domain_event`: `event.configured`, `event.settings_saved`, `event.occurrence_created`, `event.occurrence_rescheduled` und `event.occurrence_removed`. Sie tragen öffentliche Kennungen, keine Inhalte. Das endgültige Löschen einer Veranstaltung steht als `event.removed` im Protokoll und löst kein Ereignis aus.
- Abnahme: `tests/Integration/M3EventTest.php` (Dienste, Beitragstyp, Listen und Seite am gestarteten Plugin mit echten Rollen und einer zweiten Organisation), `tests/Unit/EventDomainTest.php` (Zeiten, die doppelte Stunde in jeder Zeitzone), die Rechte-Matrix (`tests/Integration/PermissionMatrixTest.php`: jeder Dienst, jede Frage von WordPress zu einem Beitrag in jedem Status und mit dem fragenden Konto als Autor, die Listen von WordPress und jeder Schritt der Seite als jede Art von Konto) und `tests/Integration/RemovalTest.php` (vollständige Entfernung). Die unabhängige Zweitprüfung und der Umgang mit ihren Befunden stehen im [Bericht](../operations/zweitpruefung-0.3.0.md), Abschnitt 2.

## Umkehr

- Löschen trotz stornierter Anmeldungen erlauben: die Prüfung in `EventRepository::has_registrations` auf aktive Status begrenzen.
- Eine Sichtbarkeit unabhängig vom Status des Beitrags einführen: nur mit einem neuen ADR, der sagt, welche der beiden Angaben wann gilt.
