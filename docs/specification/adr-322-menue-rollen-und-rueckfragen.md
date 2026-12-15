# ADR 322 – Ein Menü, Rollen von WordPress, die den Zuständigkeiten folgen, Rückfragen vor dem Wegnehmen und Seiten, die ihre Formulare selbst entgegennehmen

**Status:** Angenommen mit Roadmap-Paket 0.3-G. Nummer 2 und 3 setzen Entscheidungen des Betreibers vom 15. Dezember 2026 um ([Entscheidungen](../ENTSCHEIDUNGEN.md), Abschnitt 2: Hochladerecht für die beiden Leitungsrollen; das Plugin vergibt und nimmt die Rolle in WordPress selbst). Die übrigen Entscheidungen hat der Assistent im Rahmen der vom Betreiber erteilten Freigabe getroffen (14. Dezember 2026: alle Stufen der Roadmap freigegeben). Keine lockert eine Regel aus ADR 311, 312 oder 315. Nummer 5 verschärft: Eine Meldung in der Adresse zählt nur noch mit einem Siegel.
**Datum:** 15. Dezember 2026
**Scope:** Menü und Übersichtsseite der Verwaltung; Zahlen über der Liste der Veranstaltungen; Rechte und Rollen von WordPress; Rückfrage vor Schritten, die etwas wegnehmen; der Weg eines Formulars der Seiten „Profilfelder“ und „Einwilligungstexte“; Meldungen nach einem Schritt. Das Datenmodell bleibt unverändert.
**Auslöser:** Roadmap 0.3-G; Entscheidungen des Betreibers vom 15. Dezember 2026; offene Punkte aus den Zweitprüfungen ([Bericht 0.3.0](../operations/zweitpruefung-0.3.0.md); Issues 121, 126, 128, 131).

## Kontext

Bis 0.3-F hatte jede Seite des Plugins einen eigenen Eintrag im Hauptmenü von WordPress: Veranstaltungen, Personen, Formulare, Profilfelder, Einwilligungstexte. Wer das Plugin zum ersten Mal öffnete, fand keine Stelle, die sagt, was wofür da ist und womit man anfängt.

Eine Zuständigkeit wirkte nur zusammen mit der gleichnamigen Rolle in WordPress (ADR 315 Nummer 3), und die Rolle vergab ein Administrator der Website von Hand (ADR 319 Nummer 5). Wer eine Zuständigkeit vergab und die Rolle vergaß, hatte ein Konto, das nichts durfte. Der Betreiber hat am 15. Dezember 2026 entschieden, dass das Plugin die Rolle selbst vergibt und nimmt, und dass die beiden Leitungsrollen Bilder hochladen dürfen.

„Entfernen“, „Entziehen“, „Beenden“ und „Verknüpfung lösen“ wirkten mit einem Klick. Die Seiten „Profilfelder“ und „Einwilligungstexte“ verloren eine abgelehnte Eingabe, bei einem langen Einwilligungstext den ganzen Text. Und eine Meldung wie „Die Person wurde angelegt“ zeigte jede Seite jedem, dessen Adresse den Namen der Meldung trug, auch wenn nichts geschehen war.

## Entscheidung

### 1. Ein Menü „OrgaVela“ mit einer Übersicht

- Alles, was das Plugin in der Verwaltung anbietet, steht unter einem Menü „OrgaVela“: Übersicht, Veranstaltungen, Anmeldung und Termine, Personen, Formulare, Profilfelder, Einwilligungstexte. Der Name des Menüs ist der Produktname und wird nicht übersetzt.
- Jede Seite trägt sich selbst ein und nennt das Recht von WordPress, das sie braucht. WordPress zeigt einem Konto nur die Einträge, für die es das Recht hat. **Ein Konto ohne eines dieser Rechte sieht kein Menü.**
- **Das Menü entscheidet nichts.** Was ein Konto auf einer Seite sieht und tun darf, entscheiden wie bisher die Dienste dahinter, wenn die Seite geöffnet wird.
- **Die Übersicht** nennt in einer Tabelle die Seiten, die das Konto öffnen kann, je mit einem Satz, wofür die Seite da ist. Wer die Organisation verwaltet und Veranstaltungen verwaltet, bekommt dazu die Reihenfolge für das erste Einrichten: Profilfelder, Einwilligungstexte, Formulare, Veranstaltungen, Personen. Die Übersicht liest nichts über die Organisation, zeigt keine Zahlen und hat kein Formular. Wer ihre Adresse ohne ein Recht öffnet, liest einen Satz, dass das Konto keine Zuständigkeit hat, und sonst nichts.
- **Die Adresse von „Anmeldung und Termine“ ändert sich:** Die Seite steht jetzt unter `admin.php?page=uop-event`. Ein Lesezeichen auf die frühere Adresse unter „Veranstaltungen“ führt nicht mehr dorthin.
- **Die Zahlen über der Liste der Veranstaltungen** („Alle“, „Entwürfe“, „Veröffentlichte“) zählen, was die Liste dem Konto zeigt. Bisher zählte WordPress jeden Beitrag des Typs; wer eine Veranstaltung leitet, las daran ab, wie viele Veranstaltungen anderer in Vorbereitung sind (Zweitprüfung von 0.3-B, offener Punkt zu P-01). Gezählt wird mit derselben Bedingung, die die Liste einschränkt, bei jeder Frage neu.

### 2. Wer Veranstaltungen schreibt, lädt Bilder hoch

- Die Rollen „Org Manager“ und „Event Manager“ bekommen das Recht `upload_files` von WordPress. Das Plugin vergibt es selbst, bei der Aktivierung und einmal bei der Aktualisierung einer bestehenden Website (Stand der Rechte: 3).
- Wie bei den eigenen Rechten gilt: Nimmt ein Betreiber das Recht einer Rolle von Hand, bleibt es weg, bis sich der Stand der Rechte wieder ändert.
- Das Recht gilt für die Mediathek der ganzen Website, nicht für eine Veranstaltung: WordPress kennt es nur so. Keine Rolle des Plugins bekommt ein weiteres Recht von WordPress; die Rollen „Staff“, „Viewer“ und „Participant“ haben außer `read` keines.

### 3. Die Rolle in WordPress folgt den Zuständigkeiten

Diese Nummer ersetzt ADR 319 Nummer 5.

- **Mit einer Zuständigkeit bekommt das Konto die gleichnamige Rolle des Plugins in WordPress,** zusätzlich zu den Rollen, die es hat. Ein Administrator bleibt Administrator, ein Abonnent bleibt Abonnent.
- **Mit der letzten Zuständigkeit dieser Art verliert das Konto die Rolle.** Es zählen die Zuständigkeiten in jeder Organisation der Website, denn eine Rolle von WordPress gilt für die ganze Website.
- **Maßgeblich ist, was gilt:** Eine Zuständigkeit, die noch nicht begonnen hat, gibt noch keine Rolle; eine abgelaufene oder entzogene gibt keine mehr.
- **Eine Rolle wird nur einem Konto genommen, das für sie je eine Zuständigkeit hatte.** Eine Rolle, die ein Administrator von Hand vergeben hat, ohne dass es je eine Zuständigkeit dafür gab, rührt das Plugin nicht an. Hatte das Konto je eine, gehört die Rolle zu den Zuständigkeiten und geht mit der letzten, auch wenn sie ursprünglich von Hand kam.
- **Erster und letzter Tag ohne Hintergrundlauf:** Beginnt oder endet eine Zuständigkeit an einem Tag, merkt sich das Plugin den nächsten solchen Zeitpunkt am Konto. Das Erste, was eine Anfrage dieses Kontos nach dem Zeitpunkt tut, ist der Abgleich; die Rolle stimmt dann schon in derselben Anfrage. Vor dem Zeitpunkt wird nichts gelesen. Nichts hängt daran, dass ein geplanter Lauf rechtzeitig kommt (der Hoster der ersten Website hat keine Cronjobs).
- **„Rolle ändern“ in der Benutzerverwaltung von WordPress** ersetzt alle Rollen eines Kontos durch eine. Die Rollen, die zu seinen Zuständigkeiten gehören, kommen sofort zurück. Wer einem Konto die Arbeit im Plugin nehmen will, entzieht die Zuständigkeit.
- **Wird eine Veranstaltung endgültig gelöscht,** enden die Zuständigkeiten für sie (ADR 317), und die Rollen der betroffenen Konten werden abgeglichen.
- **Die Rolle entscheidet weiterhin nichts allein.** Ob ein Konto etwas darf, entscheidet die Rechteprüfung aus Recht von WordPress und Zuständigkeit (ADR 315 Nummer 3). Nimmt etwas anderes auf der Website einem Konto die Rolle einzeln weg, wirkt die Zuständigkeit nicht; die Seite „Personen“ sagt das an der Zuständigkeit und nennt den Weg: die Zuständigkeit noch einmal vergeben.
- **Der Abgleich lehnt nie ab und scheitert nie sichtbar.** Er läuft nach dem Speichern der Zuständigkeit. Kann er die Zuständigkeiten nicht lesen, bleiben die Rollen, wie sie sind.
- Die Spalte „Rolle in WordPress“ auf der Seite „Personen“ entfällt. Eine Zuständigkeit, die noch nicht begonnen hat, nennt ihren ersten Tag („Beginnt am …“; Zweitprüfung von 0.3-D, R-13).
- Die vollständige Deinstallation löscht die gemerkten Zeitpunkte mit (ADR 316).

### 4. Rückfrage, bevor etwas weggenommen wird

- Diese Schritte sind nicht mehr einen Klick entfernt: einen Termin entfernen; ein Feld aus dem Entwurf eines Formulars entfernen; eine Zuständigkeit entziehen; eine Beziehung beenden; eine Vertretung entziehen; die Verknüpfung von Person und Konto lösen.
- **Die Schaltfläche ist ein Verweis auf dieselbe Seite mit einer Frage.** Die Frage nennt, worum es geht, sagt „Bisher wurde nichts geändert“ und hat zwei Antworten: „Ja, …“ sendet das signierte Formular; „Abbrechen“ führt zurück. Die Frage ist als Gruppe mit eigener Überschrift ausgezeichnet und über einen Anker erreichbar, sodass Tastatur und Vorleseprogramm dort ankommen.
- **Die Seiten bleiben ohne Skripte.** Eine Rückfrage des Browsers per Skript wäre mit der Tastatur schlechter zu bedienen und fiele ohne Skripte weg.
- **Die Adresse nennt nur, wonach gefragt wird.** Die Seite sucht es in dem, was das Konto über die Person, die Veranstaltung oder das Formular lesen darf. Was es nicht mehr gibt und was das Konto nicht sieht, bekommt dieselbe Antwort („Das gibt es nicht mehr“) und kein Formular. Ob der Schritt dann geschieht, entscheidet wie bisher der Dienst.
- Keine Rückfrage haben Schritte, die nichts wegnehmen oder sich mit einem Klick zurücknehmen lassen: archivieren und zurückholen, umsortieren.

### 5. Seiten nehmen ihre Formulare selbst entgegen; eine Meldung zählt nur mit Siegel

- **„Profilfelder“ und „Einwilligungstexte“ nehmen ihre Formulare jetzt selbst entgegen,** bevor WordPress etwas ausgibt, wie die Seite „Formulare“ seit ADR 321. Der Weg über `admin-post.php` entfällt für diese beiden Seiten.
- **Eine abgelehnte Eingabe bleibt stehen** (Zweitprüfung von 0.3-E, R-12; ersetzt ADR 320 Nummer 10, letzter Punkt): Die Seite antwortet in derselben Anfrage mit der Meldung und mit allem, was eingegeben war, in dem Formular, aus dem es kam. Nichts davon steht in einer Adresse oder wird gespeichert. Ein Schritt, der gelungen ist, führt wie bisher weiter; ebenso ein veraltetes Formular und eine Seite, die es für das Konto nicht gibt: Dort zeigt die Seite den gespeicherten Stand.
- **Eine Meldung in der Adresse zählt nur mit dem Siegel,** das die Seite beim Weiterleiten dazuschreibt (Zweitprüfung von 0.3-F, S-09). Das Siegel ist die Signatur von WordPress für dieses Konto, diese Seite und genau diese Meldung. Ohne Siegel, mit dem Siegel einer anderen Meldung, einer anderen Seite oder eines anderen Kontos zeigt die Seite nichts. Niemand bekommt mit einem zugeschickten Verweis eine Meldung über etwas gezeigt, das nicht geschehen ist. Das gilt für alle fünf Seiten.
- WordPress nimmt Meldung und Siegel aus der Adresse, sobald die Seite gezeigt ist; neu laden wiederholt die Meldung nicht.
- Auf der Seite eines Profilfeldes steht ein Hinweis, wenn es den Schlüssel eines vorbereiteten Feldes trägt und eine niedrigere Schutzstufe hat als dieses (Zweitprüfung von 0.3-E, R-07). Die Meldung zur zweiten Verwaltung (ADR 320 Nummer 9) sagt jetzt dazu, dass eine Vertretung zählt, bis sie entzogen ist (S-18).

## Folgen

- Ein neuer Nutzer findet einen Einstieg und eine Reihenfolge. Das Hauptmenü von WordPress hat einen Eintrag des Plugins statt fünf.
- Eine Zuständigkeit vergeben reicht; der Umweg über die Benutzerverwaltung entfällt. Auf einer fremden Website funktioniert das Plugin damit ohne Handgriffe außerhalb seiner Seiten.
- Vier Tests der Rechtematrix beschreiben ihre Konten jetzt so, wie sie nur noch von Hand entstehen (Rolle ohne Zuständigkeit, Zuständigkeit ohne Rolle). Die Matrix prüft weiterhin beide Hälften getrennt.
- Wer bisher eine Rolle des Plugins von Hand vergeben und dem Konto später eine Zuständigkeit dafür gegeben hat, verliert die Rolle mit der letzten Zuständigkeit. Wirkung hatte die Rolle ohne Zuständigkeit ohnehin keine.

## Grenzen

- Eine Leitung mit der Schutzstufe „intern“ sieht den Abschnitt „Vertretung“ weiterhin nicht und kann dort deshalb nichts entziehen oder beenden, obwohl die Dienste es ihr erlauben (Nachprüfung von 0.3-D, N-08). Das bleibt so: Wer wen vertritt, gehört zu den persönlichen Angaben, und die sieht ein Konto erst ab der Stufe „persönlich“. Entziehen und beenden kann eine Leitung mit dieser Stufe oder der Administrator der Website.
- Eine eigene Meldung, wenn die Person, die vertreten soll, archiviert ist (Zweitprüfung von 0.3-D, R-13, zweiter Teil), kommt mit dem Archivieren von Personen (0.7.0).
- Der Dienst kann einem Konto ohne Person eine Zuständigkeit geben; die Seite „Personen“ zeigt sie dann nirgends (N-07). Die Seite selbst lässt das nicht zu, und kein anderer Eingang vergibt Zuständigkeiten. Der Punkt bleibt für den nächsten Eingang, der es tut. Die Rolle in WordPress bekommt ein solches Konto wie jedes andere.
- Eine REST-Antwort 201 nennt weiterhin keine `Location`, und ein einzelner Termin lässt sich über REST nicht lesen (Zweitprüfung von 0.3-C, Q-15); beides kommt mit der ersten Oberfläche, die es braucht.
- Die Rolle folgt einem ersten oder letzten Tag erst, wenn das Konto wiederkommt. Bis dahin steht sie noch in der Benutzerliste von WordPress. Die Rechteprüfung liest die Zuständigkeit bei jeder Frage und lässt schon vorher nichts mehr zu.
- Das Aufräumen eines beschädigten Entwurfs auf der Seite „Formulare“ hat keine Rückfrage: Es entfernt nur, was die Regeln ohnehin ablehnen.

## Prüfung

- `tests/Integration/MenuAndRolesTest.php`: Rollen folgen den Zuständigkeiten über zwei Organisationen; erster und letzter Tag beim Wiederkommen; „Rolle ändern“; gelöschte Veranstaltung; Menü und Übersicht je Rolle, auf Deutsch und Englisch; Zahlen über der Liste.
- `tests/Integration/M2RightsTest.php`: Hochladerecht einmal bei der Aktualisierung, für keine andere Rolle, von Hand genommen bleibt es weg.
- `tests/Integration/PeopleTest.php`, `M3EventTest.php`, `FormScreenTest.php`: jede Rückfrage, die Antwort auf etwas, das es nicht mehr gibt, und dass die Seite selbst kein Formular für den Schritt hat.
- `tests/Integration/FieldsConsentsTest.php`: abgelehnte Eingabe bleibt stehen; Siegel; Hinweis auf die Schutzstufe.
- `tests/Integration/PermissionMatrixTest.php`: die neuen Zugänge sind erfasst; Recht und Zuständigkeit werden weiterhin getrennt geprüft.
- `tests/Integration/RemovalTest.php`: die Deinstallation lässt keinen gemerkten Zeitpunkt zurück.
