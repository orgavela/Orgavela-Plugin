# Zweitprüfung von 0.3.0

**Stand:** 15.12.2026. Dieser Bericht wächst mit jedem Paket der Version 0.3.0 „Einrichten“. Bisher geprüft: Paket 0.3-A (Profilfelder, Profilwerte, Bedingungen, Formulare, ADR 311 und 312) und Paket 0.3-B (Veranstaltungen, ADR 317).

Die [Roadmap](../ROADMAP.md) verlangt in Regel 6.1 Nummer 3 für jedes Paket eine unabhängige Prüfung ohne Kenntnis der ersten Ergebnisse.

## 1. Paket 0.3-A

### 1.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Drei Befunde „mittel“, neun „niedrig“, drei Hinweise.

Die Prüfung hat keinen Weg über die Grenze einer Organisation gefunden, keinen Weg, ein Formular ohne das Recht dafür zu ändern, keine Altersregel, die bei fehlendem oder unlesbarem Geburtsdatum als erfüllt gilt, und keinen Wert im Protokoll oder in einem gespeicherten Ereignis.

Alle drei mittleren und acht der neun niedrigen Befunde sind im selben Pull Request behoben (Abschnitt 1.3). Ein niedriger Befund ist als beabsichtigt festgehalten (N-05). Aus den Hinweisen bleiben Punkte für spätere Pakete (Abschnitt 1.5).

### 1.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pull Requests 118 vor den Korrekturen (Commit `4426f6e`, Vergleich mit `main` auf `a42f1d9`, 36 Dateien) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung, den Text des Pull Requests und die übrigen Berichte kannte er nicht.

Ausgeführt hat er: die Unit-Tests (61 Tests, grün), die ganze Integrationssuite auf MariaDB 10.11 (93 Tests, grün), die Tests zu Profil und Formular auf MySQL 8.0 (14 Tests, grün), einen eigenen Integrationstest mit Proben gegen die Dienste mit echten Rollen und sechs eigene Skripte gegen die Regeln für Bedingungen, Felder und Formulare. „Nachgestellt“ heißt unten: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

Der Assistent, der das Paket umgesetzt hat, hat jeden Befund danach am Code nachvollzogen, behoben oder begründet stehen gelassen und zu jeder Korrektur einen Test geschrieben.

Nicht geprüft hat der Prüfer: einen echt gleichzeitigen Lauf auf zwei Verbindungen (der Wettlauf um einen Schlüssel wurde erzwungen), die ganze Integrationssuite auf MySQL 8.0, die Rechte-Tabelle Buchstabe für Buchstabe, die Stilprüfung, die statische Analyse und die Statusdokumente. Diese Teile laufen in der CI und liefen vor dem Commit auf dem Rechner des umsetzenden Assistenten.

### 1.3 Befunde und Umgang

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| N-01 | mittel | Ein Konto, das Mitarbeiter der Organisation und zugleich die Person selbst ist, konnte das eigene Geburtsdatum über seine Zuständigkeit ändern. ADR 311 Nummer 2 schließt das aus. | ja | Behoben mit einer allgemeinen Regel: Was ein Feld für die Person und für eine Vertretung schließt, ändern beide auch über eine eigene Zuständigkeit nicht ([ADR 315](../specification/adr-315-rechte-und-zugangswege.md) Nummer 15). Zwei neue Konten und 14 neue Feldzeilen in der Rechte-Tabelle. |
| N-02 | mittel | Ein Geburtsdatum mit unmöglichem Jahr (`0014-05-06`) wurde gespeichert und machte die Person für jede Altersregel zum Erwachsenen. | ja | Behoben: Als Geburtsdatum wird nur gespeichert, was höchstens 150 Jahre zurück und nicht in der Zukunft liegt. Ein Alter über 150 Jahre ergibt in der Altersregel „unbekannt“. Daten vor dem Jahr 1000 nimmt kein Datumsfeld an. |
| N-03 | mittel, noch ohne Wirkung | „Gleich“, „ungleich“, „enthalten in“ und „nicht enthalten in“ ergaben für Werte verschiedener Art falsch oder wahr statt unbekannt; die Verneinung wurde damit zu einem Ja. Noch ruft nichts die Auswertung auf. | ja | Behoben: Werte verschiedener Art und eine Auswahl aus nur leeren Einträgen sind unbekannt ([ADR 312](../specification/adr-312-dreiwertige-bedingungen.md)). |
| N-04 | niedrig | In einer archivierten Organisation ließ sich ein Profilfeld anlegen. | ja | Behoben: abgelehnt, solange die Organisation nicht aktiv ist. |
| N-05 | niedrig | Wer Profile ändern darf, bekommt für ein Feld, das er nicht ändern darf, eine andere Antwort als für ein Feld, das es nicht gibt. | ja | Beabsichtigt und in ADR 315 festgehalten: Diese Konten sehen die Felder ihrer Organisation ohnehin. Für Konten ohne das Recht bleibt die Ablehnung immer dieselbe; der Text im Änderungsprotokoll sagt das jetzt genau. |
| N-06 | niedrig | Belegten zwei Anfragen im selben Augenblick denselben Schlüssel, bekam die zweite einen Datenbankfehler statt der zugesagten Meldung. | ja, erzwungen | Behoben für Felder und Formulare; Test mit zweiter Datenbankverbindung. |
| N-07 | niedrig | Text, der kein gültiges UTF-8 ist, wurde angenommen und von der Datenbank verändert gespeichert, auf MariaDB anders als auf MySQL. | ja, auf beiden | Behoben: wird abgelehnt (Bezeichnung, Auswahlwerte, Zweck, Textwerte, Titel und Inhalt eines Formulars). |
| N-08 | niedrig | Die gültigen Auswahlwerte „1“ und „01“ galten zusammen als Doppelung. | ja | Behoben: Auswahlwerte werden als Text verglichen. |
| N-09 | niedrig | Eine Zahl mit vielen Stellen wurde stillschweigend gerundet; was angenommen wurde, hing von einer Einstellung des Servers ab. | ja | Behoben: Die Zahl wird mit allen angegebenen Stellen gespeichert oder abgelehnt. |
| N-10 | niedrig | Text, der wie eine Zahl aussieht („01234“, „1e2“), wurde als Zahl verglichen. | ja | Behoben: Als Zahl gilt nur die Form, in der das Plugin Zahlen speichert. |
| N-11 | niedrig | Beginn der Veranstaltung mit der Abweichung `+99:00` angenommen; ältere Namen von Zeitzonen machten jede Altersregel unbekannt; eine Angabe, die kein Text ist, endete in einem Programmfehler. | ja | Behoben: höchstens 14 Stunden Abweichung; jeder Name, den der Server kennt; sonst „unbekannt“. |
| N-12 | niedrig | Tests: Die beiden Zeilensperren ließen sich entfernen, ohne dass ein Test es merkte; ein Fall bestand aus einem anderen Grund als dem genannten; mehrere Regeln hatten keinen Test. | ja | Behoben: Test mit zweiter Verbindung, der beim Speichern eines Entwurfs, beim Veröffentlichen und beim Ersetzen eines Wertes prüft, dass niemand dazwischenkommt; die fehlenden Fälle sind ergänzt. Gegenprobe siehe 1.4. |
| N-13 | Hinweis | Texte, die mehr oder anderes sagten als der Code: Zahl der Ebenen und Größe der Liste in ADR 312, drei Kommentare im Code, die Größenangabe und die fehlenden Namen der fünf neuen Ereignisse im Änderungsprotokoll. | zum Teil | Texte berichtigt. Dass niemand die Formulare einer archivierten Organisation lesen kann, ist in ADR 315 festgehalten und wird mit Paket 0.3-F entschieden. |
| N-14 | Hinweis | Eingaben, die angenommen werden und es vielleicht nicht sollten (Liste in 1.5). Leere Angaben (`null`) für Bedingung, Auswahl und Einwilligung wurden gespeichert, wie sie kamen. | ja | `null` wird jetzt abgelehnt. Der Rest steht in 1.5. |
| N-15 | Hinweis | Grenzen und Sperren (Liste in 1.5). | zum Teil | Kein Fehler; für spätere Pakete vermerkt. |

### 1.4 Prüfungen nach den Korrekturen

Auf dem Stand mit den Korrekturen liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request 118.

Gegenproben:

- Mit entfernten Zeilensperren schlägt der neue Sperrtest in allen drei Fällen fehl; mit Sperren besteht er.
- Die Rechte-Tabelle wurde neu erzeugt und mit einem Skript gegen die vorige verglichen: 525 Zeilen für Aktionen und 42 Zeilen für Felder sind bis auf die beiden neuen Spalten buchstabengleich, 14 Feldzeilen für Person 2 sind neu, die Tabelle der Rechte je Rolle ist unverändert.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst, darunter die neue Regel in ADR 315 Nummer 15. Sie sind getestet und stehen in der Rechte-Tabelle; einen zweiten Blick eines unbeteiligten Prüfers bekommen sie mit der Zweitprüfung des nächsten Pakets, das auf ihnen aufbaut.

### 1.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 119](https://github.com/orgavela/Orgavela-Plugin/issues/119):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Bezeichnungen und Werte dürfen Markup und Steuerzeichen enthalten. Das ist beim Speichern richtig; jede Ausgabe muss maskieren. | N-14 | 0.3-D, 0.3-E, 0.3-F (jede Seite, die sie anzeigt) |
| Eine Bedingung darf einen Operator verwenden, der zum Feld nicht passt („kleiner als“ auf einem Textfeld). Ein solches Feld wird nie angezeigt. Beim Veröffentlichen sind die Typen bekannt; dort ließe es sich ablehnen. | N-14 | 0.3-F |
| Eine Altersgrenze lässt sich auch ohne Altersregel schreiben, als Datumsvergleich auf ein Feld, das die Person ändern darf. ADR 311 schützt nur die beiden Altersoperatoren. Der Editor soll zur Altersregel führen. | N-14 | 0.3-F |
| Die Schutzstufe „intern“ behält die Voreinstellung „die Person darf sehen und ändern“. Wer nur die Stufe setzt, zeigt der Person eine interne Notiz. | N-14 | 0.3-E, Frage an den Betreiber in [Entscheidungen](../ENTSCHEIDUNGEN.md) |
| Formulare einer archivierten Organisation kann niemand lesen. | N-13 | 0.3-F |
| Das Ersetzen eines Wertes sperrt die Zeile der Person und die des Feldes; alle Änderungen eines Feldes in einer Organisation warten aufeinander. Bei einem Import spürbar. | N-15 | 0.6.0 (Import) |
| Ein Formular, dessen Bedingungen mehr als 100 verschiedene Profilfelder lesen, wird beim Veröffentlichen abgelehnt. Ein Profil mit mehr als 10.000 Wertezeilen kann niemand lesen. Beides lehnt ab, statt etwas preiszugeben. | N-15 | 0.3-E, 0.3-F (Grenzen in der Bedienung nennen) |
| Auswertung im ungünstigsten Fall: etwa 0,4 Sekunden je Person bei 100 Feldern mit langen Listen. | N-15 | 0.5.0 (Warteliste prüft viele Anmeldungen neu) |
| Die Dienste bekommen die Uhrzeit vom Aufrufer. Ein Zugang von außen darf keinen Wert des Aufrufers durchreichen. | N-15 | 0.3-C |

### 1.6 Was das für die Stufe heißt

Paket 0.3-A hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald der Pull Request 118 gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das Paket hat noch keine Bedienoberfläche und kommt erst mit einem Release von 0.3.0 auf die Testseite.

## 2. Paket 0.3-B

### 2.1 Ergebnis

**Kein Befund der Schwere „kritisch“ oder „hoch“.** Vier Befunde „mittel“, elf „niedrig“, zwei Hinweise.

Die Prüfung hat keinen Weg gefunden, auf dem ein Konto ohne das Recht dafür eine Veranstaltung, ihre Einstellungen oder ihre Termine ändert oder endgültig löscht, keinen Schreibzugriff über die Grenze einer Organisation, keine ungeschützte Ausgabe auf der Seite, kein Formular ohne Signatur und keine offene Weiterleitung.

Gefunden hat sie vor allem Lesewege an der Rechteprüfung vorbei: Texte nicht veröffentlichter Veranstaltungen in Listen von WordPress (P-01, P-04, P-05). Dazu eine Lücke in der Regel „eine Veranstaltung mit Anmeldungen kommt nicht in den Papierkorb“ (P-02) und einen Fehler bei den Adressen nach Aus- und Einschalten des Plugins (P-03).

Alle vier mittleren und zehn der elf niedrigen Befunde sind im selben Pull Request behoben (Abschnitt 2.3). Ein niedriger Befund ist eine Frage an den Betreiber (P-14). Aus den Hinweisen bleiben Punkte für spätere Pakete (Abschnitt 2.5).

### 2.2 Wie geprüft wurde

Ein eigener Prüfer (KI-Assistent in frischer Sitzung) bekam eine Arbeitskopie mit dem Stand des Pakets vor den Korrekturen (32 Dateien gegenüber dem Stand von Paket 0.3-A) und den Auftrag, nur zu berichten, was er selbst gelesen oder ausgeführt hat. Die Ergebnisse der ersten Prüfung und die übrigen Berichte kannte er nicht.

Er hat den ganzen Unterschied gelesen und ausgeführt: die Unit-Tests (72 Tests, grün), Stilprüfung und statische Analyse (ohne Meldung), die ganze Integrationssuite auf MariaDB 10.11 zusammen mit einem eigenen Integrationstest (131 Tests, grün), seine Proben auf MariaDB 10.11 und MySQL 8.0 mit gleichem Ergebnis, Skripte gegen die Zeitrechnung in allen Zeitzonen, Proben mit WP-CLI in einem Wegwerf-WordPress (WordPress 7.2, PHP 8.3) und acht Gegenproben, bei denen er eine Regel aus dem Code nahm und nachsah, ob ein Test es merkt.

Der Assistent, der das Paket umgesetzt hat, hat jeden Befund danach am Code nachvollzogen, behoben oder begründet stehen gelassen und zu jeder Korrektur einen Test geschrieben.

Nicht geprüft hat der Prüfer: die Seite in einem Browser, die Hauptabfrage von WordPress über HTTP mit einem Theme (er hat die Abfrage als das Konto direkt ausgeführt), einen echt gleichzeitigen Lauf auf zwei Verbindungen und die Statusdokumente.

### 2.3 Befunde und Umgang

„Nachgestellt“ heißt: Der Prüfer hat Code ausgeführt und die Ausgabe zitiert.

| Kennung | Schwere | Was falsch war | Nachgestellt | Umgang |
|---|---|---|---|---|
| P-01 | mittel | Jedes Konto mit dem WordPress-Recht für Veranstaltungen las in Listen den vollen Text privater Veranstaltungen, auch der anderen Organisation. Die REST-Liste verriet über ihren Zähler, ob ein Wort in fremden Entwürfen steht. | ja | Behoben: Jede Abfrage von WordPress, die Veranstaltungen finden kann, zeigt eine nicht veröffentlichte Veranstaltung nur dem, der sie verwalten darf; der Zähler der REST-Liste zählt nur diese ([ADR 317](../specification/adr-317-veranstaltungen.md) Nummer 2). Offen bleiben die Zahlen über der Liste der Verwaltung (Abschnitt 2.5). |
| P-02 | mittel | Eine Veranstaltung mit Anmeldungen kam auf vier Wegen in den Papierkorb, weil nur „In den Papierkorb legen“ gesperrt war, nicht das Speichern mit dem Status „Papierkorb“. | ja | Behoben: Auch beim Speichern behält der Beitrag seinen Status und seine Adresse. |
| P-03 | mittel | Nach Ausschalten, Erneuern der Adressregeln und Einschalten führte keine Adresse einer Veranstaltung mehr ans Ziel. | ja, mit WP-CLI | Behoben: Ausschalten löscht den Vermerk und die gespeicherten Regeln, Einschalten erneuert sie, die Verwaltung repariert sie und versucht es nicht endlos. |
| P-04 | mittel | Wer als Autor eines Veranstaltungsbeitrags eingetragen war, las Entwurf und privaten Text ohne jedes Recht des Plugins, auch ein Redakteur nach „Inhalte zuordnen“. | ja | Behoben: Eine Frage zu einem Beitrag wird am Beitrag erkannt, nicht an den Namen der Rechte. Die Rechte-Matrix fragt jetzt in jedem Status und mit dem fragenden Konto als Autor. |
| P-05 | niedrig | Autoren und Redakteure sahen über den Dialog „Beiträge finden“ der Mediathek Titel aller Entwürfe und privaten Veranstaltungen und konnten deren Text durchsuchen. | ja | Behoben mit P-01: Die Bedingung gilt auch für Abfragen, die die Filter von WordPress abschalten. |
| P-06 | niedrig | Lief die vollständige Entfernung im selben Aufruf wie das Ausschalten, blieben Veranstaltungen mit Anmeldungen stehen, und die Entfernung meldete Erfolg. | ja | Behoben: Während der Entfernung treten die Regeln des Plugins zurück. |
| P-07 | niedrig | Verweigerte etwas anderes auf der Website das Löschen eines Beitrags, endete die Entfernung nie. | ja | Behoben: Jeder Beitrag wird genau einmal versucht. |
| P-08 | niedrig | Unverändert erneut gespeichert, verschob die Seite eine Zeit aus der zweiten doppelten Stunde um eine Stunde und meldete Erfolg. | ja | Behoben: Ein unverändertes Feld behält den Zeitpunkt, den die Seite gezeigt hat; diese Angabe wird wie jede Zeit geprüft. |
| P-09 | niedrig | Die doppelte Stunde wurde in über 40 Zeitzonen als die spätere gelesen, nicht als die frühere. | ja | Behoben: neu gerechnet, mit einem Test über alle Zeitzonen und fünf Jahre. |
| P-10 | niedrig | Der Anmeldezeitraum wurde nicht gegen die Zeitzone geprüft: Jeder Versatz und die übersprungene Stunde wurden angenommen. | ja | Behoben: dieselbe Prüfung wie bei Terminen. |
| P-11 | niedrig | Die Seite antwortete für eine vorhandene fremde Veranstaltung anders als für eine, die es nicht gibt; nur die Signatur des Formulars verdeckte das. | ja | Behoben: eine Antwort für jedes Konto ohne das Recht, bei jedem Schritt. Die Tests prüfen genau diese eine Antwort. |
| P-12 | niedrig | Nach dem Löschen einer Veranstaltung blieb die Zuständigkeit für sie aktiv und galt für einen neuen Beitrag mit derselben Nummer. Nach einem Wechsel des Beitragstyps blieben Einstellungen, Termine und Anmeldungen ohne Veranstaltung zurück. | ja | Behoben: Zuständigkeiten und Vertretungen für die Veranstaltung enden mit ihr; ein Beitrag mit Einstellungen bleibt eine Veranstaltung, und die Regeln richten sich nach den Einstellungen, nicht nach dem Typ. |
| P-13 | niedrig | Die Liste der Seite zeigte höchstens 100 Veranstaltungen ohne Blättern und sagte sonst fälschlich „Es gibt noch keine Veranstaltung“. Jede Rechtefrage kostet mehrere Datenbankabfragen ohne Zwischenspeicher. | ja | Liste behoben: genau die Veranstaltungen des Kontos, 50 je Seite, mit eigener Meldung. Die Kosten bleiben und sind in ADR 317 als Grenze genannt (Abschnitt 2.5). |
| P-14 | niedrig | Organisations- und Veranstaltungsleitung können kein Bild hochladen und die Mediathek nicht öffnen. | ja | Nicht geändert: Das Recht zum Hochladen öffnet die ganze Mediathek. Frage an den Betreiber in den [Entscheidungen](../ENTSCHEIDUNGEN.md), mit Empfehlung. Texte berichtigt. |
| P-15 | niedrig | Tests bewiesen weniger, als ihr Name sagte: Vier von acht Gegenproben blieben grün (Zeilensperren, Löschen trotz Anmeldung im Dienst, zwei Stellen ohne Wirkung); der Test der Entfernung hing an Resten eines anderen Tests. | ja | Behoben: Test mit zweiter Datenbankverbindung für die Sperren, der Dienst wird direkt gefragt, jeder Test beginnt ohne Veranstaltungen, die Entfernung bringt ihre eigenen Fälle mit. Eine der beiden Stellen ohne Wirkung ist entfernt, die andere als Absicherung geblieben. Gegenproben siehe 2.4. |
| P-16 | Hinweis | Elf Sätze in ADR 315, 316 und 317, im Änderungsprotokoll, in der Kurzanleitung und in den Entwicklerhinweisen sagten mehr als der Code. | wie bei den Befunden | Texte berichtigt; wo der Code geändert wurde, stimmt der Satz jetzt. |
| P-17 | Hinweis | 17 kleinere Beobachtungen. | zum Teil | Behoben: Frage mit dem Beitrag statt seiner Nummer; fremde Datenbanktransaktion beim Speichern; Veranstaltung im Papierkorb auf der Seite; Sekunden im Zeitfeld; Liste der Termine nach einem entfernten Termin; Meldung bleibt nicht in der Adresse; Kasten im Editor; Reste der Entfernung. Der Rest steht in 2.5. |

### 2.4 Prüfungen nach den Korrekturen

Auf dem Stand mit den Korrekturen liefen: Stilprüfung und statische Analyse ohne Befund, die Unit-Tests, die ganze Integrationssuite auf MariaDB 10.11 und auf MySQL 8.0, die Prüfungen für Status, Version, Schema-Manifest und Release-Notizen. Die genauen Zahlen stehen im Pull Request des Pakets.

Gegenproben: 19 Korrekturen wurden einzeln wieder aus dem Code genommen. Jedes Mal schlug mindestens ein Test fehl:

- die Bedingung für Listen, das Wiedereinschalten der Filter, die Bedingung für den vorigen und nächsten Beitrag, das Erkennen der Frage am Beitrag;
- der Status beim Speichern, die Adresse des Beitrags, der Beitragstyp, das Ende der Zuständigkeiten;
- der Vermerk beim Ausschalten, die Reparatur in der Verwaltung;
- der gezeigte Zeitpunkt beim erneuten Speichern, das Blättern der Liste;
- die Sperre der Veranstaltungszeile, die Sperre der Terminzeile, die Prüfung auf Anmeldungen im Dienst, die Prüfung des Anmeldezeitraums gegen die Zeitzone;
- das Zurücktreten während der Entfernung, das Löschen nie gespeicherter Beiträge, das Entfernen der gemerkten Bildschirmeinstellungen und der Adressregeln.

Die Rechte-Tabelle (`tests/Integration/permission-matrix.txt`) ist durch das Paket und durch die Korrekturen unverändert: Die Regeln sind dieselben, neu ist nur, auf wie vielen Wegen sie gelten.

**Nicht erneut unabhängig geprüft** sind die Korrekturen selbst, vor allem die Bedingung für Listen. Sie sind getestet; einen zweiten Blick eines unbeteiligten Prüfers bekommen sie mit der Zweitprüfung des nächsten Pakets, das auf ihnen aufbaut (0.3-C, die REST-Routen für Veranstaltungen).

### 2.5 Was für spätere Pakete bleibt

Gesammelt in [Issue 121](https://github.com/orgavela/Orgavela-Plugin/issues/121):

| Punkt | Woher | Gehört zu |
|---|---|---|
| Die Zahlen über der Liste der Verwaltung („Alle“, „Entwürfe“, „Privat“) zählen alle Veranstaltungen, auch die, die das Konto nicht sieht. | P-01 | 0.3-G (Menü), Frage in den Entscheidungen |
| Die Bedingung für Listen kostet für ein Konto mit dem WordPress-Recht einige Abfragen je Liste, jede Rechtefrage drei bis vier. Nichts wird zwischengespeichert. | P-13 | 0.9.0 (Last), früher, wenn eine Liste spürbar langsam wird |
| Bilder: Organisations- und Veranstaltungsleitung dürfen keine Dateien hochladen. | P-14 | Entscheidung des Betreibers, dann 0.3-G |
| „Entfernen“ eines Termins wirkt sofort, ohne Rückfrage. | P-17 | 0.3-G |
| Die Zeitzonenliste hat 419 Einträge ohne Gruppen und ohne Übersetzung. | P-17 | 0.8.0 (Bedienbarkeit) |
| Ein Jahr weit außerhalb der Grenzen (1800) meldet „Zeit gibt es nicht“ statt „außerhalb der Jahre 2000 bis 2199“. Abgelehnt wird es in beiden Fällen. | P-17 | 0.8.0 |
| Eine Veranstaltung, deren Zeitzone der Server nach einer Aktualisierung seiner Zeitzonendaten nicht mehr kennt, nimmt keine Termine mehr an und kann die Zone nicht wechseln, solange sie Termine hat. | P-17 | 0.9.0 (Betrieb) |
| Zeilen des Plugins ohne Beitrag, falls ein Beitrag an WordPress vorbei aus der Datenbank verschwindet: Es gibt keinen Abgleich beim Start. | P-12 | 0.7.0 (Aufbewahrung und Löschung) |
| Multisite: Wechselt Code mitten in einer Anfrage die Website, antwortet das Plugin mit den Tabellen der ersten. | P-17 | nicht in V1 |
| Ein Test im Browser fehlt. Die Liste älterer Zeitzonennamen im Unit-Test ist leer, wo der Server keine älteren Namen kennt. | P-15 | Testseite ab dem ersten Release von 0.3.0 |

### 2.6 Was das für die Stufe heißt

Paket 0.3-B hat nach dem Zählmodell der Roadmap die Stufe „gegengeprüft“, sobald sein Pull Request gemergt ist: Die Zweitprüfung hat keinen hohen oder kritischen Befund hinterlassen. „Auf der Testseite bestätigt“ ist es nicht; das kommt mit dem ersten Release von 0.3.0 auf der Testseite.

## Grenzen

Dieser Bericht fasst zusammen. Die Prüfer haben ausführlich berichtet (zu 0.3-A auf Englisch, zu 0.3-B auf Deutsch) und ihre Proben als Skripte hinterlassen; beides liegt nicht im Repository, weil es Pfade und Ausgaben der Arbeitsumgebung enthält. Was aus den Proben dauerhaft gebraucht wird, steht als Test in `tests/Unit/M3DomainTest.php`, `tests/Unit/EventDomainTest.php`, `tests/Integration/M3ProfileFormTest.php`, `tests/Integration/M3EventTest.php`, `tests/Integration/RemovalTest.php` und `tests/Integration/PermissionMatrixTest.php`.
